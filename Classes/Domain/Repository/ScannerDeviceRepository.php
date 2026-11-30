<?php
declare(strict_types=1);

namespace ISP\Lanyard\Domain\Repository;

use ISP\Lanyard\Domain\Model\ScannerAccess;
use ISP\Lanyard\Domain\Model\ScannerDevice;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\Doctrine\Repository;
use Neos\Flow\Persistence\QueryInterface;

/**
 * @method ScannerDevice|null findOneByTokenHash(string $tokenHash)
 */
#[Flow\Scope('singleton')]
class ScannerDeviceRepository extends Repository
{
    protected const ENTITY_CLASSNAME = ScannerDevice::class;

    /**
     * @return array<int, ScannerDevice>
     */
    public function findByAccessInOrder(ScannerAccess $access): array
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->equals('access', $access))
            ->setOrderings(['name' => QueryInterface::ORDER_ASCENDING])
            ->execute()
            ->toArray();
    }

    public function countByAccess(ScannerAccess $access): int
    {
        $query = $this->createQuery();

        return $query->matching($query->equals('access', $access))->count();
    }

    /**
     * Letzte Aktivität direkt in der Datenbank setzen, ohne die Entity zu
     * ändern – sonst verweigert Flow bei GET-Anfragen das Speichern.
     */
    public function touch(ScannerDevice $device): void
    {
        $this->entityManager->createQuery(
            'UPDATE ' . ScannerDevice::class . ' d SET d.lastSeenAt = :now WHERE d = :device'
        )
            ->setParameter('now', new \DateTimeImmutable(), 'datetime_immutable')
            ->setParameter('device', $device)
            ->execute();
    }
}
