<?php
declare(strict_types=1);

namespace ISP\Lanyard\Domain\Repository;

use ISP\Lanyard\Domain\Model\ScannerAccess;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\Doctrine\Repository;
use Neos\Flow\Persistence\QueryInterface;

#[Flow\Scope('singleton')]
class ScannerAccessRepository extends Repository
{
    protected const ENTITY_CLASSNAME = ScannerAccess::class;

    /**
     * @var array<string, string>
     */
    protected $defaultOrderings = ['name' => QueryInterface::ORDER_ASCENDING];

    /**
     * Aktive Zugänge mit Passwort – nur über die kann sich ein Gerät
     * anmelden.
     *
     * @return array<int, ScannerAccess>
     */
    public function findOpenForRegistration(): array
    {
        $query = $this->createQuery();

        return array_values(array_filter(
            $query->matching($query->equals('active', true))->execute()->toArray(),
            static fn(ScannerAccess $access): bool => $access->hasPassword()
        ));
    }
}
