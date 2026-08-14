<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Employee;
use App\Entity\SsiAccessToken;
use App\Entity\Student;
use App\Repository\EmployeeRepository;
use App\Repository\SsiAccessTokenRepository;
use App\Repository\StudentRepository;
use App\Service\DidKeyResolver;
use App\Service\VcIssuer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class VciController extends AbstractController
{
    public function __construct(
        private readonly VcIssuer $vcIssuer,
        private readonly DidKeyResolver $didKeyResolver,
        private readonly StudentRepository $studentRepository,
        private readonly EmployeeRepository $employeeRepository,
        private readonly SsiAccessTokenRepository $tokenRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/.well-known/openid-credential-issuer', name: 'vci_metadata', methods: ['GET'])]
    public function metadata(): JsonResponse
    {
        $issuerUrl = $this->vcIssuer->getIssuerUrl();

        return $this->json([
            'credential_issuer' => $issuerUrl,
            'authorization_servers' => [$issuerUrl],
            'credential_endpoint' => $issuerUrl . '/credential',
            'token_endpoint' => $issuerUrl . '/token',
            'credentials_supported' => $this->vcIssuer->credentialConfiguration(),
            'jwks' => $this->vcIssuer->issuerJwks(),
        ]);
    }

    #[Route('/token', name: 'vci_token', methods: ['POST'])]
    public function token(Request $request): JsonResponse
    {
        $params = json_decode((string) $request->getContent(), true);
        if (!is_array($params)) {
            $params = $request->request->all();
        }

        $grantType = $params['grant_type'] ?? null;
        if ('urn:ietf:params:oauth:grant-type:pre-authorized_code' !== $grantType) {
            return $this->tokenError('unsupported_grant_type', 'Only pre-authorized code grants are supported.');
        }

        $code = $params['pre-authorized_code'] ?? null;
        if (!is_string($code) || '' === $code) {
            return $this->tokenError('invalid_request', 'Missing pre-authorized_code parameter.');
        }

        $subject = $this->findSubjectByTokenHash($this->vcIssuer->hash($code));
        if (null === $subject || !$this->isPreAuthorizedCodeValid($subject)) {
            return $this->tokenError('invalid_grant', 'The pre-authorized code is invalid, expired, or already used.');
        }

        $accessToken = $this->vcIssuer->issueAccessToken();

        $token = new SsiAccessToken();
        $token->setSubjectType($this->subjectType($subject))
            ->setSubjectId($this->subjectId($subject))
            ->setTokenHash($accessToken['hash'])
            ->setExpiresAt($accessToken['expiresAt']);
        $this->entityManager->persist($token);

        $subject->setTokenStatus($subject::TOKEN_STATUS_CLAIMED);
        $subject->setTokenHash(null);
        $subject->setTokenExpiresAt(null);
        $this->entityManager->flush();

        return $this->json([
            'access_token' => $accessToken['token'],
            'token_type' => 'Bearer',
            'expires_in' => 600,
            'c_nonce' => $this->vcIssuer->hash($accessToken['token']),
        ]);
    }

    #[Route('/credential', name: 'vci_credential', methods: ['POST'])]
    public function credential(Request $request): JsonResponse
    {
        $auth = $request->headers->get('Authorization', '');
        if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
            return $this->json(['error' => 'invalid_token', 'error_description' => 'Missing bearer access token.'], 401);
        }

        $accessToken = $this->tokenRepository->findByTokenHash($this->vcIssuer->hash($m[1]));
        if (null === $accessToken) {
            return $this->json(['error' => 'invalid_token', 'error_description' => 'Unknown access token.'], 401);
        }
        if (null !== $accessToken->getConsumedAt()) {
            return $this->json(['error' => 'invalid_token', 'error_description' => 'Access token has already been used.'], 401);
        }
        if ($accessToken->getExpiresAt() < new \DateTimeImmutable()) {
            return $this->json(['error' => 'invalid_token', 'error_description' => 'Access token has expired.'], 401);
        }

        $body = json_decode((string) $request->getContent(), true);
        if (!is_array($body)) {
            return $this->json(['error' => 'invalid_request', 'error_description' => 'Request body must be JSON.'], 400);
        }

        $credentialId = $body['credential_identifier'] ?? $body['credential_configuration_id'] ?? null;
        if (!is_string($credentialId)) {
            return $this->json(['error' => 'invalid_request', 'error_description' => 'Missing credential identifier.'], 400);
        }

        $subject = $this->findSubject($accessToken->getSubjectType(), (int) $accessToken->getSubjectId());
        if (null === $subject) {
            return $this->json(['error' => 'invalid_token', 'error_description' => 'Subject no longer exists.'], 401);
        }

        $proof = $body['proof'] ?? null;
        if (!is_array($proof) || !is_string($proof['jwt'] ?? null)) {
            return $this->json(['error' => 'invalid_request', 'error_description' => 'A JWT proof is required.'], 400);
        }

        try {
            $keyInfo = $this->vcIssuer->resolveProofKey($proof['jwt'], $this->didKeyResolver);
        } catch (\Throwable $e) {
            return $this->json(['error' => 'invalid_proof', 'error_description' => $e->getMessage()], 400);
        }

        $this->backfillDid($subject, $keyInfo['did']);
        $this->entityManager->flush();

        $credentialType = $this->credentialTypeFor($accessToken->getSubjectType(), $credentialId);

        $jwt = $this->vcIssuer->signVc(
            $keyInfo['jwk'],
            $keyInfo['did'],
            $credentialType,
            $this->subjectClaims($subject),
        );

        $this->consumeToken($accessToken);

        return $this->json([
            'format' => 'jwt_vc_json',
            'credential' => $jwt,
        ]);
    }

    private function tokenError(string $error, string $description): JsonResponse
    {
        return $this->json(['error' => $error, 'error_description' => $description], 400);
    }

    private function findSubjectByTokenHash(string $hash): Student|Employee|null
    {
        return $this->studentRepository->findOneBy(['tokenHash' => $hash])
            ?? $this->employeeRepository->findOneBy(['tokenHash' => $hash]);
    }

    private function isPreAuthorizedCodeValid(Student|Employee $subject): bool
    {
        if (null === $subject->getTokenHash()) {
            return false;
        }

        $expiresAt = $subject->getTokenExpiresAt();

        return null !== $expiresAt && $expiresAt > new \DateTimeImmutable();
    }

    private function findSubject(string $subjectType, int $subjectId): Student|Employee|null
    {
        return match ($subjectType) {
            SsiAccessToken::SUBJECT_STUDENT => $this->studentRepository->find($subjectId),
            SsiAccessToken::SUBJECT_EMPLOYEE => $this->employeeRepository->find($subjectId),
            default => null,
        };
    }

    private function subjectType(Student|Employee $subject): string
    {
        return $subject instanceof Student ? SsiAccessToken::SUBJECT_STUDENT : SsiAccessToken::SUBJECT_EMPLOYEE;
    }

    private function subjectId(Student|Employee $subject): int
    {
        return (int) $subject->getId();
    }

    private function credentialTypeFor(string $subjectType, string $credentialId): string
    {
        $expected = SsiAccessToken::SUBJECT_EMPLOYEE === $subjectType
            ? VcIssuer::CREDENTIAL_EMPLOYEE
            : VcIssuer::CREDENTIAL_STUDENT;

        if ($credentialId !== $expected) {
            throw new \InvalidArgumentException('Requested credential does not match the subject type.');
        }

        return $expected;
    }

    /**
     * @return array<string, mixed>
     */
    private function subjectClaims(Student|Employee $subject): array
    {
        if ($subject instanceof Student) {
            return [
                'fullname' => $subject->getFullname(),
                'email' => $subject->getEmail(),
                'nim' => $subject->getNim(),
                'entryYear' => $subject->getEntryYear(),
                'unit' => $subject->getUnit()?->getName(),
                'status' => $subject->getStatus(),
            ];
        }

        return [
            'fullname' => $subject->getFullname(),
            'email' => $subject->getEmail(),
            'nip' => $subject->getNip(),
            'role' => $subject->getRole(),
            'unit' => $subject->getUnit()?->getName(),
            'status' => $subject->getStatus(),
        ];
    }

    private function backfillDid(Student|Employee $subject, string $did): void
    {
        if ($subject->getDid() !== $did) {
            $subject->setDid($did);
        }
    }

    private function consumeToken(SsiAccessToken $accessToken): void
    {
        $accessToken->setConsumedAt(new \DateTimeImmutable());
        $this->entityManager->flush();
    }
}
