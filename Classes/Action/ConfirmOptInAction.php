<?php
declare(strict_types=1);

namespace ISP\Lanyard\Action;

use ISP\Lanyard\Domain\Service\OptInConfirmationService;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\ActionResponse;
use Neos\Fusion\Form\Runtime\Action\AbstractAction;

/**
 * Bestätigt die Mailadresse – der Klick auf den Button im Element
 * "Ticketbestellung bestätigen".
 *
 * Ansprechbar als 'ISP.Lanyard:ConfirmOptIn'.
 *
 * Optionen:
 * - token: aus dem Link der Opt-in-Mail
 * - messages: fertiges Markup je Ergebnis (confirmed, confirmedFree,
 *   alreadyConfirmed, expired, soldOut, invalid). {bookingNumber} wird
 *   ersetzt – die Nummer steht erst nach der Bestätigung fest.
 */
class ConfirmOptInAction extends AbstractAction
{
    #[Flow\Inject]
    protected OptInConfirmationService $confirmationService;

    public function perform(): ?ActionResponse
    {
        ['state' => $state, 'order' => $order] = $this->confirmationService->confirm((string)($this->options['token'] ?? ''));

        if ($state === OptInConfirmationService::STATE_CONFIRMED && $order !== null && $order->isFree()) {
            $state .= 'Free';
        }

        $messages = (array)($this->options['messages'] ?? []);
        $message = (string)($messages[$state] ?? $messages[OptInConfirmationService::STATE_INVALID] ?? '');

        $response = new ActionResponse();
        $response->setContent(str_replace(
            '{bookingNumber}',
            htmlspecialchars((string)$order?->getBookingNumber(), ENT_QUOTES),
            $message
        ));

        return $response;
    }
}
