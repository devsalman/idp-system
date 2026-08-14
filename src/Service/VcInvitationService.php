<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Employee;
use App\Entity\Student;
use Doctrine\ORM\EntityManagerInterface;
use Endroid\QrCode\Color\Color;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;

class VcInvitationService
{
    public function __construct(
        private readonly VcIssuer $vcIssuer,
        private readonly MailerInterface $mailer,
        private readonly EntityManagerInterface $entityManager,
        private readonly string $fromEmail,
    ) {
    }

    public function send(Student|Employee $subject): string
    {
        $credentialId = $subject instanceof Student
            ? VcIssuer::CREDENTIAL_STUDENT
            : VcIssuer::CREDENTIAL_EMPLOYEE;

        $code = $this->vcIssuer->generatePreAuthorizedCode();
        $subject->setTokenHash($this->vcIssuer->hash($code));
        $subject->setTokenStatus($subject::TOKEN_STATUS_SENT);
        $subject->setTokenExpiresAt((new \DateTimeImmutable())->modify('+600 seconds'));
        $this->entityManager->flush();

        $offer = $this->vcIssuer->buildOffer($credentialId, $code);
        $claimLink = $this->vcIssuer->claimLink($offer);

        $qrCode = new QrCode(
            $claimLink,
            new Encoding('UTF-8'),
            ErrorCorrectionLevel::Medium,
            240,
            8,
            RoundBlockSizeMode::Margin,
            new Color(0, 0, 0),
            new Color(255, 255, 255),
        );
        $qrDataUri = (new PngWriter())->write($qrCode)->getDataUri();

        $email = (new TemplatedEmail())
            ->from($this->fromEmail)
            ->to($subject->getEmail())
            ->subject('Undangan Verifiable Credential')
            ->htmlTemplate('email/vc_offer.html.twig')
            ->context([
                'subject' => $subject,
                'claimLink' => $claimLink,
                'qrDataUri' => $qrDataUri,
                'expiresAt' => $subject->getTokenExpiresAt(),
            ]);

        $this->mailer->send($email);

        return $claimLink;
    }
}
