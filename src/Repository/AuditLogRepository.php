<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AuditLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AuditLog>
 */
class AuditLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AuditLog::class);
    }

    /**
     * @return AuditLog[]
     */
    public function findRecentWithRelations(int $limit = 150): array
    {
        return $this->createQueryBuilder('a')
            ->leftJoin('a.user', 'u')
            ->leftJoin('a.tenant', 't')
            ->addSelect('u', 't')
            ->orderBy('a.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return array{
     *     total: int,
     *     creations: int,
     *     updates: int,
     *     deletions: int,
     *     critical: int
     * }
     */
    public function getStatistics(): array
    {
        $all = $this->createQueryBuilder('a')
            ->select('a.action')
            ->getQuery()
            ->getScalarResult();

        $total = count($all);
        $creations = 0;
        $updates = 0;
        $deletions = 0;
        $critical = 0;

        foreach ($all as $item) {
            $action = strtoupper((string) ($item['action'] ?? ''));
            if (str_starts_with($action, 'CREATE')) {
                $creations++;
            } elseif (str_starts_with($action, 'UPDATE')) {
                $updates++;
            } elseif (str_starts_with($action, 'DELETE')) {
                $deletions++;
                $critical++;
            } elseif (str_contains($action, 'SECURITY') || str_contains($action, 'FAIL') || str_contains($action, 'BREACH')) {
                $critical++;
            }
        }

        return [
            'total' => $total,
            'creations' => $creations,
            'updates' => $updates,
            'deletions' => $deletions,
            'critical' => $critical,
        ];
    }
}
