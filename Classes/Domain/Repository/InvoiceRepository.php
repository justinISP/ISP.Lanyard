<?php
declare(strict_types=1);

namespace ISP\Lanyard\Domain\Repository;

use ISP\Lanyard\Domain\Model\Invoice;
use ISP\Lanyard\Domain\Model\Order;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\Doctrine\Repository;
use Neos\Flow\Persistence\QueryInterface;

/**
 * @method Invoice|null findOneByNumber(string $number)
 */
#[Flow\Scope('singleton')]
class InvoiceRepository extends Repository
{
    protected const ENTITY_CLASSNAME = Invoice::class;

    /**
     * Rechnungen und Stornorechnungen einer Bestellung, älteste zuerst.
     *
     * @return array<int, Invoice>
     */
    public function findByOrderInOrder(Order $order): array
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->equals('order', $order))
            ->setOrderings(['issuedAt' => QueryInterface::ORDER_ASCENDING, 'number' => QueryInterface::ORDER_ASCENDING])
            ->execute()
            ->toArray();
    }
}
