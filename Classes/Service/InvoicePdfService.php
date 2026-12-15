<?php
declare(strict_types=1);

namespace ISP\Lanyard\Service;

use ISP\Lanyard\Domain\Exception\LanyardException;
use ISP\Lanyard\Domain\Model\Invoice;
use Neos\Flow\Annotations as Flow;
use Neos\FluidAdaptor\View\StandaloneView;

/**
 * Erzeugt das PDF einer Rechnung oder Stornorechnung.
 *
 * Gerendert wird allein aus dem eingefrorenen Inhalt der Rechnung
 * (Invoice::getData()), nie aus der Bestellung – so sieht eine
 * Rechnung beim erneuten Herunterladen aus wie beim Ausstellen.
 * Formatiert wird hier: Beträge, Daten, Steuersatz.
 *
 * Das Aussehen bestimmt ein Fluid-Template (invoices.pdf.template),
 * das das Sitepackage ersetzt.
 */
#[Flow\Scope('singleton')]
class InvoicePdfService
{
    #[Flow\Inject]
    protected PriceFormatter $priceFormatter;

    #[Flow\Inject]
    protected PdfRenderer $pdfRenderer;

    #[Flow\InjectConfiguration(path: 'invoices.pdf', package: 'ISP.Lanyard')]
    protected array $settings = [];

    /**
     * @return array{0: string, 1: string} Dateiname, PDF
     * @throws LanyardException ohne Template
     */
    public function render(Invoice $invoice): array
    {
        $templatePath = (string)($this->settings['template'] ?? '');

        if ($templatePath === '') {
            throw new LanyardException('ISP.Lanyard.invoices.pdf.template is not configured.', 1765800201);
        }

        $view = new StandaloneView();
        $view->setTemplatePathAndFilename($templatePath);
        $view->assignMultiple($this->buildVariables($invoice));

        return [$this->getFilename($invoice), $this->pdfRenderer->render((string)$view->render(), $this->settings)];
    }

    public function getFilename(Invoice $invoice): string
    {
        $data = $invoice->getData();

        return str_replace(
            ['{number}', '{bookingNumber}'],
            [$this->safe($invoice->getNumber()), $this->safe((string)($data['bookingNumber'] ?? ''))],
            $invoice->isCancellation()
                ? (string)($this->settings['cancellationFilename'] ?? 'Stornorechnung-{number}.pdf')
                : (string)($this->settings['filename'] ?? 'Rechnung-{number}.pdf')
        );
    }

    /**
     * Flache, fertig formatierte Daten für das Template.
     *
     * @return array<string, mixed>
     */
    protected function buildVariables(Invoice $invoice): array
    {
        $data = $invoice->getData();
        $language = (string)($data['language'] ?? 'de');
        $period = (array)($data['servicePeriod'] ?? []);
        $from = $this->date($period['from'] ?? null, $language);
        $to = $this->date($period['to'] ?? null, $language);

        return [
            'language' => $language,
            'number' => $invoice->getNumber(),
            'isCancellation' => $invoice->isCancellation(),
            'cancelledNumber' => (string)($data['cancelledNumber'] ?? ''),
            'cancelledIssuedAt' => $this->date($data['cancelledIssuedAt'] ?? null, $language),
            'issuedAt' => $this->date($invoice->getIssuedAt()->format('Y-m-d'), $language),
            'bookingNumber' => (string)($data['bookingNumber'] ?? ''),
            'orderDate' => $this->date($data['orderDate'] ?? null, $language),
            'eventTitle' => (string)($data['eventTitle'] ?? ''),
            'servicePeriod' => $from === $to ? $from : $from . ' – ' . $to,
            'seller' => (array)($data['seller'] ?? []),
            'recipient' => (array)($data['recipient'] ?? []),
            'items' => array_map(fn(array $item): array => [
                'title' => (string)($item['title'] ?? ''),
                'days' => (string)($item['days'] ?? ''),
                'quantity' => (int)($item['quantity'] ?? 0),
                'unitPrice' => $this->priceFormatter->format((int)($item['unitPrice'] ?? 0), $language),
                'total' => $this->priceFormatter->format((int)($item['total'] ?? 0), $language),
            ], (array)($data['items'] ?? [])),
            'totalGross' => $this->priceFormatter->format($invoice->getTotalGross(), $language),
            'totalNet' => $this->priceFormatter->format($invoice->getTotalNet(), $language),
            'totalTax' => $this->priceFormatter->format($invoice->getTotalTax(), $language),
            'hasTax' => $invoice->getTaxRate() > 0,
            'taxRate' => $this->rate($invoice->getTaxRate(), $language),
            'taxNote' => (string)($data['taxNote'] ?? ''),
            'paymentMethod' => (string)($data['paymentMethod'] ?? ''),
            'isPaid' => ($data['paid'] ?? false) === true,
            'paymentDate' => $this->date($data['paymentDate'] ?? null, $language),
            'dueDate' => $this->date($data['dueDate'] ?? null, $language),
        ];
    }

    protected function date(mixed $value, string $language): string
    {
        if (!is_string($value) || $value === '') {
            return '';
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date === false ? '' : $date->format($language === 'de' ? 'd.m.Y' : 'j M Y');
    }

    /**
     * 1900 → "19", 750 → "7,5" bzw. "7.5"
     */
    protected function rate(int $basisPoints, string $language): string
    {
        $rate = rtrim(rtrim(number_format($basisPoints / 100, 2, '.', ''), '0'), '.');

        return $language === 'de' ? str_replace('.', ',', $rate) : $rate;
    }

    /**
     * Für Dateinamen: keine Pfadtrenner, keine Anführungszeichen.
     */
    protected function safe(string $value): string
    {
        return (string)preg_replace('/[^A-Za-z0-9._-]+/', '-', $value);
    }
}
