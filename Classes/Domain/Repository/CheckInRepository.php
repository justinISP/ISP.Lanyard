<?php
declare(strict_types=1);

namespace ISP\Lanyard\Domain\Repository;

use ISP\Lanyard\Domain\Model\CheckIn;
use ISP\Lanyard\Domain\Model\EventDay;
use ISP\Lanyard\Domain\Model\Order;
use ISP\Lanyard\Domain\Model\Ticket;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\Doctrine\Repository;
use Neos\Flow\Persistence\QueryInterface;

/**
 * @method CheckIn|null findOneByScanId(string $scanId)
 */
#[Flow\Scope('singleton')]
class CheckInRepository extends Repository
{
    protected const ENTITY_CLASSNAME = CheckIn::class;

    public function findOneByTicketAndDay(Ticket $ticket, EventDay $eventDay): ?CheckIn
    {
        $query = $this->createQuery();

        $result = $query
            ->matching($query->logicalAnd(
                $query->equals('ticket', $ticket),
                $query->equals('eventDay', $eventDay)
            ))
            ->execute()
            ->getFirst();

        return $result instanceof CheckIn ? $result : null;
    }

    /**
     * @return array<int, CheckIn>
     */
    public function findByTicketInOrder(Ticket $ticket): array
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->equals('ticket', $ticket))
            ->setOrderings(['scannedAt' => QueryInterface::ORDER_ASCENDING])
            ->execute()
            ->toArray();
    }

    /**
     * Einlässe aller Tickets einer Bestellung, für die Detailansicht.
     *
     * @return array<int, CheckIn>
     */
    public function findByOrder(Order $order): array
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->equals('ticket.order', $order))
            ->setOrderings(['scannedAt' => QueryInterface::ORDER_ASCENDING])
            ->execute()
            ->toArray();
    }

    public function countByEventDay(EventDay $eventDay): int
    {
        $query = $this->createQuery();

        return $query->matching($query->equals('eventDay', $eventDay))->count();
    }
}
