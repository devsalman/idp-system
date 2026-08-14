<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SsiAccessToken;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SsiAccessToken>
 */
class SsiAccessTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SsiAccessToken::class);
    }

    public function findByTokenHash(string $tokenHash): ?SsiAccessToken
    {
        return $this->createQueryBuilder('t')
            ->where('t.tokenHash = :hash')
            ->setParameter('hash', $tokenHash)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
