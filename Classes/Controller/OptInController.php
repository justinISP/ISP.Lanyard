<?php
declare(strict_types=1);

namespace ISP\Lanyard\Controller;

use ISP\Lanyard\Domain\Model\Order;
use ISP\Lanyard\Domain\Service\OptInConfirmationService;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Controller\ActionController;
use Neos\Flow\Mvc\View\ViewInterface;
use Neos\Fusion\View\FusionView;

/**
 * Bestätigungslink aus der Opt-in-Mail.
 *
 * Zweistufig: Der Link (GET) zeigt nur eine Seite mit Button, erst das
 * Absenden (POST) bucht die Plätze. Mail-Scanner rufen Links oft
 * automatisch auf und würden sonst Bestellungen ohne Zutun des
 * Bestellers bestätigen.
 *
 * Rückfall, wenn am Element "Ticketbestellung" keine Bestätigungsseite
 * verlinkt ist – sonst übernimmt das Inhaltselement "Ticketbestellung
 * bestätigen" auf dieser Seite. Die Logik steckt für beide im
 * OptInConfirmationService.
 *
 * Gerendert wird über Fusion, Pfad 'lanyardOptIn'. Welche Dateien
 * geladen werden, steht in ISP.Lanyard.optIn.fusionPathPatterns –
 * das Sitepackage hängt dort seine eigene Fassung an.
 */
class OptInController extends ActionController
{
    public const STATE_PENDING = OptInConfirmationService::STATE_PENDING;
    public const STATE_CONFIRMED = OptInConfirmationService::STATE_CONFIRMED;
    public const STATE_ALREADY_CONFIRMED = OptInConfirmationService::STATE_ALREADY_CONFIRMED;
    public const STATE_EXPIRED = OptInConfirmationService::STATE_EXPIRED;
    public const STATE_SOLD_OUT = OptInConfirmationService::STATE_SOLD_OUT;
    public const STATE_INVALID = OptInConfirmationService::STATE_INVALID;

    /**
     * @var string
     */
    protected $defaultViewObjectName = FusionView::class;

    #[Flow\Inject]
    protected OptInConfirmationService $confirmationService;

    #[Flow\InjectConfiguration(path: 'optIn.fusionPathPatterns', package: 'ISP.Lanyard')]
    protected array $fusionPathPatterns = [];

    protected function initializeView(ViewInterface $view): void
    {
        if ($view instanceof FusionView) {
            $view->setFusionPathPatterns(array_values(array_filter($this->fusionPathPatterns)));
            $view->setFusionPath('lanyardOptIn');
        }
    }

    /**
     * Seite hinter dem Link: zeigt den Button, ändert nichts.
     */
    public function showAction(string $token = ''): void
    {
        ['state' => $state, 'order' => $order] = $this->confirmationService->inspect($token);

        $this->assignState($order, $state, $token);
    }

    /**
     * Der Token selbst ist das Geheimnis, ein CSRF-Token bringt hier
     * nichts – und angemeldete Redakteure würden sonst abgewiesen.
     */
    #[Flow\SkipCsrfProtection]
    public function confirmAction(string $token = ''): void
    {
        ['state' => $state, 'order' => $order] = $this->confirmationService->confirm($token);

        $this->assignState($order, $state, $token);
    }

    protected function assignState(?Order $order, string $state, string $token): void
    {
        $this->view->assignMultiple([
            'lanyardLanguage' => $order !== null ? $order->getLanguage() : 'de',
            'state' => $state,
            'token' => $state === self::STATE_PENDING ? $token : '',
            'bookingNumber' => $order !== null ? (string)$order->getBookingNumber() : '',
            // Kostenlos: Tickets kommen nach der Bestätigung, keine Prüfung
            'free' => $order !== null && $order->isFree(),
            'confirmUri' => $this->uriBuilder->reset()->uriFor('confirm'),
        ]);
    }
}
