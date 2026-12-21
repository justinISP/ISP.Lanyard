<?php
declare(strict_types=1);

namespace ISP\Lanyard\Eel;

use ISP\Lanyard\Domain\Service\OptInConfirmationService;
use Neos\Eel\ProtectedContextAwareInterface;
use Neos\Flow\Annotations as Flow;

/**
 * Eel-Helper ISP.Lanyard.OptIn für das Element "Ticketbestellung
 * bestätigen": der Stand zum Token aus dem Link, ohne etwas zu ändern.
 */
class OptInHelper implements ProtectedContextAwareInterface
{
    #[Flow\Inject]
    protected OptInConfirmationService $confirmationService;

    /**
     * @return array{state: string, bookingNumber: string, free: bool, language: string|null}
     */
    public function inspect(?string $token): array
    {
        ['state' => $state, 'order' => $order] = $this->confirmationService->inspect((string)$token);

        return [
            'state' => $state,
            'bookingNumber' => (string)$order?->getBookingNumber(),
            'free' => $order !== null && $order->isFree(),
            'language' => $order?->getLanguage(),
        ];
    }

    /**
     * @param string $methodName
     */
    public function allowsCallOfMethod($methodName): bool
    {
        return true;
    }
}
