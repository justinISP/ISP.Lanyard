<?php
declare(strict_types=1);

namespace ISP\Lanyard\Domain\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use ISP\Lanyard\Domain\Model\EventDay;
use ISP\Lanyard\Domain\Model\Invoice;
use ISP\Lanyard\Domain\Model\InvoiceSequence;
use ISP\Lanyard\Domain\Model\Order;
use ISP\Lanyard\Domain\Model\OrderStatus;
use ISP\Lanyard\Domain\Repository\InvoiceRepository;
use ISP\Lanyard\Domain\Repository\InvoiceSequenceRepository;
use ISP\Lanyard\Payment\PaymentService;
use Neos\Flow\Annotations as Flow;
use Psr\Log\LoggerInterface;

/**
 * Stellt Rechnungen und Stornorechnungen aus.
 *
 * Wird nur vom OrderService aufgerufen, innerhalb der Transaktion des
 * Statuswechsels – flush() und Commit erledigt der Aufrufer. Scheitert
 * der Statuswechsel, gibt es auch keine Rechnung und keine verbrauchte
 * Nummer.
 *
 * Alles Konkrete steht in ISP.Lanyard.invoices: Rechnungssteller,
 * Steuersatz, Nummernkreis, Zeitpunkt. Fehlt Pflichtiges, stellt der
 * Dienst nichts aus und meldet es über getConfigurationProblems().
 */
#[Flow\Scope('singleton')]
class InvoiceService
{
    public const TRIGGER_CONFIRMED = 'confirmed';
    public const TRIGGER_PAID = 'paid';

    #[Flow\Inject]
    protected InvoiceRepository $invoiceRepository;

    #[Flow\Inject]
    protected InvoiceSequenceRepository $sequenceRepository;

    #[Flow\Inject]
    protected EntityManagerInterface $entityManager;

    #[Flow\Inject]
    protected PaymentService $paymentService;

    #[Flow\Inject(name: 'Neos.Flow:SystemLogger', lazy: false)]
    protected LoggerInterface $logger;

    #[Flow\InjectConfiguration(path: 'invoices', package: 'ISP.Lanyard')]
    protected array $settings = [];

    #[Flow\InjectConfiguration(path: 'order.currency', package: 'ISP.Lanyard')]
    protected string $currency = 'EUR';

    public function isEnabled(): bool
    {
        return ($this->settings['enabled'] ?? false) === true;
    }

    /**
     * Was fehlt, damit Rechnungen ausgestellt werden – als Klartext
     * fürs Backend. Leer, wenn Rechnungen aus sind oder alles passt.
     *
     * @return array<int, string>
     */
    public function getConfigurationProblems(): array
    {
        if (!$this->isEnabled()) {
            return [];
        }

        $problems = [];
        $seller = (array)($this->settings['seller'] ?? []);

        if (trim((string)($seller['name'] ?? '')) === '') {
            $problems[] = 'Der Rechnungssteller fehlt (invoices.seller.name).';
        }

        if (array_filter((array)($seller['address'] ?? [])) === []) {
            $problems[] = 'Die Anschrift des Rechnungsstellers fehlt (invoices.seller.address).';
        }

        // Pflicht nur, wo Umsatzsteuer ausgewiesen wird. Ohne Steuer (z. B.
        // ein Verein ohne Steuernummer) steht stattdessen der Grund in
        // tax.note – das prüft der Steuersatz unten.
        $hasTaxId = trim((string)($seller['taxNumber'] ?? '')) !== '' || trim((string)($seller['vatId'] ?? '')) !== '';

        if (!$hasTaxId && (int)$this->taxRate() > 0) {
            $problems[] = 'Mit Umsatzsteuer gehört Steuernummer oder USt-IdNr. auf die Rechnung (invoices.seller.taxNumber, invoices.seller.vatId).';
        }

        if ($this->taxRate() === null) {
            $problems[] = 'Der Steuersatz fehlt oder ist ungültig (invoices.tax.rate, z. B. 19, 7 oder 0).';
        } elseif ($this->taxRate() === 0 && trim((string)($this->settings['tax']['note']['de'] ?? '')) === '') {
            $problems[] = 'Bei 0 % Steuer gehört der Grund auf die Rechnung (invoices.tax.note).';
        }

        if ((string)($this->settings['pdf']['template'] ?? '') === '') {
            $problems[] = 'Kein Template (invoices.pdf.template).';
        }

        if ($problems !== []) {
            array_unshift($problems, 'Rechnungen sind eingeschaltet, werden aber nicht ausgestellt:');
        }

        return $problems;
    }

    public function isReady(): bool
    {
        return $this->isEnabled() && $this->getConfigurationProblems() === [];
    }

    /**
     * Stellt die Rechnung aus, wenn sie jetzt fällig ist und es noch
     * keine gültige gibt.
     *
     * Mit der Freigabe nur, wo invoices.issueOn das für die Zahlungsart
     * vorsieht. Mit der Zahlung immer – auch wenn die Freigabe sie
     * hätte bringen sollen, aber übersprungen wurde.
     */
    public function issueFor(Order $order, string $trigger): ?Invoice
    {
        if (!$this->isEnabled()) {
            return null;
        }

        if ($trigger === self::TRIGGER_CONFIRMED && $this->issueOn($order) !== self::TRIGGER_CONFIRMED) {
            return null;
        }

        if ($this->findCurrentInvoice($order) !== null) {
            return null;
        }

        if ($order->getTotalAmount() === 0 && ($this->settings['skipZeroAmount'] ?? true) !== false) {
            return null;
        }

        if (!$this->isReady()) {
            $this->logger->error(sprintf(
                'ISP.Lanyard: Keine Rechnung für Bestellung %s – %s',
                $order->getBookingNumber(),
                implode(' ', $this->getConfigurationProblems())
            ));
            return null;
        }

        $gross = $order->getTotalAmount();
        $taxRate = (int)$this->taxRate();

        $invoice = new Invoice(
            $order,
            $this->nextNumber(),
            Invoice::TYPE_INVOICE,
            $this->currency,
            $gross,
            $this->net($gross, $taxRate),
            $taxRate,
            $this->snapshot($order)
        );
        $this->invoiceRepository->add($invoice);

        return $invoice;
    }

    /**
     * Storniert die gültige Rechnung der Bestellung mit einer
     * Stornorechnung über den negativen Betrag. Ohne Rechnung nichts zu
     * tun. Geht auch, wenn Rechnungen inzwischen ausgeschaltet sind –
     * eine ausgestellte Rechnung muss sich stornieren lassen.
     */
    public function cancel(Order $order): ?Invoice
    {
        $invoice = $this->findCurrentInvoice($order);

        if ($invoice === null) {
            return null;
        }

        $data = $invoice->getData();
        $data['items'] = array_map(static function (array $item): array {
            $item['total'] = -(int)$item['total'];
            return $item;
        }, (array)($data['items'] ?? []));
        $data['cancelledNumber'] = $invoice->getNumber();
        $data['cancelledIssuedAt'] = $invoice->getIssuedAt()->format('Y-m-d');
        $data['paid'] = false;
        $data['dueDate'] = null;

        $cancellation = new Invoice(
            $order,
            $this->nextNumber(),
            Invoice::TYPE_CANCELLATION,
            $invoice->getCurrency(),
            -$invoice->getTotalGross(),
            -$invoice->getTotalNet(),
            $invoice->getTaxRate(),
            $data,
            $invoice
        );
        $this->invoiceRepository->add($cancellation);

        return $cancellation;
    }

    /**
     * Die gültige Rechnung: die letzte, die nicht storniert ist.
     */
    public function findCurrentInvoice(Order $order): ?Invoice
    {
        $invoices = $this->invoiceRepository->findByOrderInOrder($order);
        $cancelled = [];

        foreach ($invoices as $invoice) {
            if ($invoice->isCancellation() && $invoice->getCancelledInvoice() !== null) {
                $cancelled[] = $invoice->getCancelledInvoice()->getNumber();
            }
        }

        foreach (array_reverse($invoices) as $invoice) {
            if (!$invoice->isCancellation() && !in_array($invoice->getNumber(), $cancelled, true)) {
                return $invoice;
            }
        }

        return null;
    }

    /**
     * Die zuletzt ausgestellte Stornorechnung.
     */
    public function findLatestCancellation(Order $order): ?Invoice
    {
        foreach (array_reverse($this->invoiceRepository->findByOrderInOrder($order)) as $invoice) {
            if ($invoice->isCancellation()) {
                return $invoice;
            }
        }

        return null;
    }

    /**
     * Ob eine Bestellung im Status $status eine Rechnung haben müsste –
     * für das Nachstellen per Kommando.
     */
    public function isDue(Order $order): bool
    {
        return match ($order->getStatus()) {
            OrderStatus::PAID => true,
            OrderStatus::CONFIRMED => $this->issueOn($order) === self::TRIGGER_CONFIRMED,
            default => false,
        };
    }

    /**
     * Steuersatz in Hundertstel Prozent (1900 = 19 %), null wenn nicht
     * oder ungültig gesetzt.
     */
    public function taxRate(): ?int
    {
        $rate = $this->settings['tax']['rate'] ?? null;

        if ($rate === null || $rate === '') {
            return null;
        }

        $rate = str_replace(',', '.', (string)$rate);

        if (!is_numeric($rate) || (float)$rate < 0 || (float)$rate >= 100) {
            return null;
        }

        return (int)round((float)$rate * 100);
    }

    protected function issueOn(Order $order): string
    {
        $issueOn = (array)($this->settings['issueOn'] ?? []);

        return (string)($issueOn['paymentMethods'][(string)$order->getPaymentMethod()] ?? $issueOn['default'] ?? self::TRIGGER_PAID);
    }

    /**
     * Netto aus brutto, kaufmännisch gerundet. Die Steuer ist der Rest,
     * damit netto + Steuer immer genau brutto ergibt.
     */
    protected function net(int $gross, int $taxRate): int
    {
        return (int)round($gross * 10000 / (10000 + $taxRate));
    }

    /**
     * Nächste Rechnungsnummer, unter Sperre des Zählers.
     */
    protected function nextNumber(): string
    {
        $prefix = (string)($this->settings['number']['prefix'] ?? '');
        $sequence = $this->sequenceRepository->findOneByPrefix($prefix);

        if ($sequence === null) {
            $sequence = new InvoiceSequence($prefix, max(0, (int)($this->settings['number']['start'] ?? 1) - 1));
            $this->sequenceRepository->add($sequence);
        } else {
            $this->entityManager->lock($sequence, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($sequence);
        }

        $number = $sequence->next();
        $this->sequenceRepository->update($sequence);

        return $prefix . str_pad((string)$number, max(1, (int)($this->settings['number']['padding'] ?? 5)), '0', STR_PAD_LEFT);
    }

    /**
     * Alles, was auf der Rechnung steht, in der Sprache der Bestellung.
     *
     * @return array<string, mixed>
     */
    protected function snapshot(Order $order): array
    {
        $language = $order->getLanguage();
        $items = [];
        $days = [];

        foreach ($order->getItems() as $item) {
            $ticketType = $item->getTicketType();
            $affectedDays = $item->getAffectedDays();

            foreach ($affectedDays as $day) {
                $days[] = $day->getDate()->format('Y-m-d');
            }

            $items[] = [
                'title' => $ticketType !== null && $language !== 'de'
                    ? $ticketType->getLocalisedTitle($language)
                    : $item->getTicketTypeTitle(),
                'days' => implode(', ', array_map(static fn(EventDay $day): string => $day->getLabel($language), $affectedDays)),
                'quantity' => $item->getQuantity(),
                'unitPrice' => $item->getUnitPrice(),
                'total' => $item->getSubtotal(),
            ];
        }

        sort($days);
        $paid = $order->getStatus() === OrderStatus::PAID;
        $note = (array)($this->settings['tax']['note'] ?? []);

        return [
            'language' => $language,
            'bookingNumber' => (string)$order->getBookingNumber(),
            'orderDate' => $order->getCreatedAt()->format('Y-m-d'),
            'eventTitle' => $order->getEvent()->getLocalisedTitle($language),
            'servicePeriod' => $days !== [] ? ['from' => $days[0], 'to' => end($days)] : null,
            'seller' => (array)($this->settings['seller'] ?? []),
            'recipient' => [
                'organisation' => $order->isGroupOrder() ? (string)$order->getOrganisation() : '',
                'name' => $order->getFullName(),
                'addressLines' => $order->getAddressLines(),
                'email' => $order->getEmail(),
            ],
            'items' => $items,
            'paymentMethod' => $this->paymentService->getMethodLabel($order->getPaymentMethod(), $language),
            'paid' => $paid,
            'paymentDate' => $paid ? $order->getPaymentDate()?->format('Y-m-d') : null,
            'dueDate' => $paid ? null : (new \DateTimeImmutable())->modify('+' . max(0, (int)($this->settings['paymentTermDays'] ?? 14)) . ' days')->format('Y-m-d'),
            'taxNote' => trim((string)($note[$language] ?? '')) !== '' ? (string)$note[$language] : (string)($note['de'] ?? ''),
        ];
    }
}
