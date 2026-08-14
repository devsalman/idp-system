<?php

declare(strict_types=1);

namespace App\Service;

use Firebase\JWT\JWT;

class VcIssuer
{
    public const CREDENTIAL_STUDENT = 'StudentCredential';
    public const CREDENTIAL_EMPLOYEE = 'EmployeeCredential';

    private const CODE_TTL_SECONDS = 600;
    private const ACCESS_TOKEN_TTL_SECONDS = 600;
    private const VC_TTL_SECONDS = 31536000;

    public function __construct(
        private readonly string $issuerUrl,
        private readonly string $signingKey,
        private readonly string $keyId = 'key-1',
    ) {
    }

    public function getIssuerUrl(): string
    {
        return $this->issuerUrl;
    }

    public function generatePreAuthorizedCode(): string
    {
        return self::urlsafeB64Encode(random_bytes(32));
    }

    public function hash(string $value): string
    {
        return hash('sha256', $value);
    }

    public function buildOffer(string $credentialId, string $preAuthorizedCode): array
    {
        return [
            'credential_issuer' => $this->issuerUrl,
            'credential_configuration_ids' => [$credentialId],
            'grants' => [
                'urn:ietf:params:oauth:grant-type:pre-authorized_code' => [
                    'pre-authorized_code' => $preAuthorizedCode,
                ],
            ],
        ];
    }

    public function deepLink(array $offer): string
    {
        return 'openid-credential-offer://?credential_offer=' . urlencode((string) json_encode($offer, JSON_UNESCAPED_SLASHES));
    }

    public function claimLink(array $offer): string
    {
        return $this->deepLink($offer);
    }

    public function issueAccessToken(): array
    {
        $token = self::urlsafeB64Encode(random_bytes(32));
        $expiresAt = (new \DateTimeImmutable())->modify(sprintf('+%d seconds', self::ACCESS_TOKEN_TTL_SECONDS));

        return [
            'token' => $token,
            'hash' => $this->hash($token),
            'expiresAt' => $expiresAt,
        ];
    }

    /**
     * @param array<string, mixed> $subjectClaims
     */
    public function signVc(
        array $holderJwk,
        string $subjectDid,
        string $credentialType,
        array $subjectClaims,
        ?string $jti = null,
    ): string {
        $now = time();
        $jti ??= self::urlsafeB64Encode(random_bytes(16));

        $payload = [
            'iss' => $this->issuerUrl,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + self::VC_TTL_SECONDS,
            'jti' => $jti,
            'sub' => $subjectDid,
            'cnf' => ['jwk' => $holderJwk],
            'vc' => [
                'id' => 'urn:uuid:' . $jti,
                'type' => ['VerifiableCredential', $credentialType],
                'issuer' => $this->issuerUrl,
                'validFrom' => gmdate(DATE_ATOM, $now),
                'validUntil' => gmdate(DATE_ATOM, $now + self::VC_TTL_SECONDS),
                'credentialSubject' => array_merge(['id' => $subjectDid], $subjectClaims),
            ],
        ];

        return JWT::encode($payload, $this->signingKey, 'RS256', $this->keyId);
    }

    public function issuerJwks(): array
    {
        $details = openssl_pkey_get_details(openssl_pkey_get_private($this->signingKey));
        if (false === $details) {
            throw new \RuntimeException('Unable to read issuer signing key.');
        }

        $rsa = $details['rsa'];
        $e = self::urlsafeB64Encode(ltrim($rsa['e'], "\x00"));
        $n = self::urlsafeB64Encode(ltrim($rsa['n'], "\x00"));

        return [
            'keys' => [[
                'kty' => 'RSA',
                'use' => 'sig',
                'alg' => 'RS256',
                'kid' => $this->keyId,
                'n' => $n,
                'e' => $e,
            ]],
        ];
    }

    public function credentialConfiguration(): array
    {
        return [
            self::CREDENTIAL_STUDENT => $this->credentialEntry('StudentCredential', 'Student Identity Credential'),
            self::CREDENTIAL_EMPLOYEE => $this->credentialEntry('EmployeeCredential', 'Employee Identity Credential'),
        ];
    }

    /**
     * @return array{header: array, payload: array, signingInput: string, signature: string}
     */
    public function parseProof(string $proofJwt): array
    {
        $parts = explode('.', $proofJwt);
        if (3 !== count($parts)) {
            throw new \InvalidArgumentException('Proof JWS must be a compact JWS.');
        }

        [$headerB64, $payloadB64, $signatureB64] = $parts;

        $header = json_decode((string) JWT::urlsafeB64Decode($headerB64), true);
        $payload = json_decode((string) JWT::urlsafeB64Decode($payloadB64), true);
        if (!is_array($header) || !is_array($payload)) {
            throw new \InvalidArgumentException('Proof JWS header or payload is not valid JSON.');
        }

        return [
            'header' => $header,
            'payload' => $payload,
            'signingInput' => $headerB64 . '.' . $payloadB64,
            'signature' => JWT::urlsafeB64Decode($signatureB64),
        ];
    }

    /**
     * @return array{did: string, jwk: array, alg: string}
     */
    public function resolveProofKey(string $proofJwt, DidKeyResolver $resolver): array
    {
        $parsed = $this->parseProof($proofJwt);
        $kid = $parsed['header']['kid'] ?? $parsed['header']['jwk']['kid'] ?? null;
        if (!is_string($kid) || '' === $kid) {
            throw new \InvalidArgumentException('Proof JWS is missing a kid that references a did:key.');
        }

        $did = explode('#', $kid, 2)[0];
        if (!str_starts_with($did, 'did:key:')) {
            throw new \InvalidArgumentException('Proof kid must reference a did:key identifier.');
        }

        $resolved = $resolver->resolve($did);
        $alg = $parsed['header']['alg'] ?? null;
        if (!is_string($alg) || '' === $alg) {
            throw new \InvalidArgumentException('Proof JWS is missing an alg header.');
        }
        $resolver->assertAlgMatches($resolved, $alg);

        if (!$resolver->verifySignature($resolved, $alg, $parsed['signingInput'], $parsed['signature'])) {
            throw new \RuntimeException('Proof signature verification failed.');
        }

        $payload = $parsed['payload'];
        if (($payload['aud'] ?? null) !== $this->issuerUrl) {
            throw new \RuntimeException('Proof aud must match the credential issuer URL.');
        }

        return [
            'did' => $did,
            'jwk' => $resolved['jwk'],
            'alg' => $resolved['alg'],
        ];
    }

    private function credentialEntry(string $type, string $name): array
    {
        return [
            'format' => 'jwt_vc_json',
            'scope' => $type,
            'cryptographic_binding_methods_supported' => ['did:key'],
            'credential_signing_alg_values_supported' => ['RS256'],
            'proof_types_supported' => ['jwt'],
            'credential_definition' => [
                'type' => ['VerifiableCredential', $type],
            ],
        ];
    }

    private static function urlsafeB64Encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
