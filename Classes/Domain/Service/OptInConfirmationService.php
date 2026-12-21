<?php
declare(strict_types=1);

namespace ISP\Lanyard\Domain\Service;

use ISP\Lanyard\Domain\Exception\CapacityExceededException;
use ISP\Lanyard\Domain\Model\Order;
use ISP\Lanyard\Domain\Model\OrderStatus;
use ISP\Lanyard\Domain\Repository\OrderRepository;
use Neos\Flow\Annotations as Flow;

/**
 * Bestätigung der Mailadresse über den Link aus der Opt-in-Mail.
 *
 * Gemeinsam für die Lanyard-eigene Seite (OptInController) und das
 * Inhaltselement "Ticketbestellung bestätigen" auf einer Neos-Seite.
 * Beide sind zweistufig: inspect() beim Aufruf des Links ändert nichts,
 * erst confirm() nach dem Klick auf den Button bucht die Plätze –
 * Mail-Scanner rufen Links oft automatisch auf.
 */
#[Flow\Scope('singleton')]
class OptInConfirmationService
{
    public const STATE_PENDING = 'pending';
    public const STATE_CONFIRMED = 'confirmed';
    public const STATE_ALREADY_CONFIRMED = 'alreadyConfirmed';
    public const STATE_EXPIRED = 'expired';
    public const STATE_SOLD_OUT = 'soldOut';
    public const STATE_INVALID = 'invalid';

    #[Flow\Inject]
    protected OrderRepository $orderRepository;

    #[Flow\Inject]
    protected OrderService $orderService;

    #[Flow\Inject]
    protected OptInTokenService $optInTokenService;

    /**
     * Stand der Bestellung zum Token, ohne etwas zu ändern.
     *
     * @return array{state: string, order: Order|null}
     */
    public function inspect(string $token): array
    {
        $order = $this->findOrder($token);

        return ['state' => $this->determineState($order), 'order' => $order];
    }

    /**
     * Bestätigt die Bestellung zum Token. Abgelaufene verfallen gleich,
     * statt auf das Aufräum-Kommando zu warten.
     *
     * @return array{state: string, order: Order|null}
     */
    public function confirm(string $token): array
    {
        $order = $this->findOrder($token);
        $state = $this->determineState($order);

        if ($order !== null && $state === self::STATE_EXPIRED && $order->getStatus() === OrderStatus::RECEIVED) {
            $this->orderService->expire($order);
        }

        if ($order !== null && $state === self::STATE_PENDING) {
            try {
                $this->orderService->confirmOptIn($order);
                $state = self::STATE_CONFIRMED;
            } catch (CapacityExceededException) {
                // Die Bestellung bleibt RECEIVED und verfällt regulär.
                $state = self::STATE_SOLD_OUT;
            }
        }

        return ['state' => $state, 'order' => $order];
    }

    protected function findOrder(string $token): ?Order
    {
        if ($token === '') {
            return null;
        }

        $order = $this->orderRepository->findOneByOptInToken($token);

        if (!$order instanceof Order || !$this->optInTokenService->matches((string)$order->getOptInToken(), $token)) {
            return null;
        }

        return $order;
    }

    /**
     * Nach dem Opt-in wird der Token gelöscht. Ein zweiter Klick auf
     * denselben Link landet deshalb bei STATE_INVALID, nicht bei
     * STATE_ALREADY_CONFIRMED – der Fall tritt nur auf, wenn der Token
     * noch steht, die Bestellung aber schon weiter ist.
     */
    protected function determineState(?Order $order): string
    {
        if ($order === null) {
            return self::STATE_INVALID;
        }

        if ($order->getStatus() !== OrderStatus::RECEIVED) {
            return $order->isBlockingCapacity() ? self::STATE_ALREADY_CONFIRMED : self::STATE_INVALID;
        }

        if ($order->isOptInExpired($this->orderService->getOptInLifetime())) {
            return self::STATE_EXPIRED;
        }

        return self::STATE_PENDING;
    }
}
