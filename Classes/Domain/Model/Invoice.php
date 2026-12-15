<?php
declare(strict_types=1);

namespace ISP\Lanyard\Domain\Model;

use Doctrine\ORM\Mapping as ORM;
use Neos\Flow\Annotations as Flow;

/**
 * Eine Rechnung oder Stornorechnung zu einer Bestellung.
 *
 * Unveränderlich: Alles, was auf der Rechnung steht – Rechnungssteller,
 * Empfänger, Positionen, Steuer –, wird beim Ausstellen in $data
 * eingefroren. Spätere Änderungen an Bestellung oder Einstellungen
 * ändern eine ausgestellte Rechnung nicht. Korrigiert wird über eine
 * Stornorechnung.
 *
 * Beträge in Cent, brutto. Bei einer Stornorechnung negativ.
 *
 * @Flow\Entity
 * @ORM\Table(
 *     uniqueConstraints={
 *         @ORM\UniqueConstraint(name="number_unique", columns={"number"})
 *     }
 * )
 */
class Invoice
{
    public const TYPE_INVOICE = 'invoice';
    public const TYPE_CANCELLATION = 'cancellation';

    /**
     * Nullbar: Die Rechnung bleibt, auch wenn die Bestellung gelöscht
     * wird.
     *
     * @var \ISP\Lanyard\Domain\Model\Order|null
     *
     * @ORM\ManyToOne
     * @ORM\JoinColumn(name="lanyard_order", nullable=true, onDelete="SET NULL")
     */
    protected ?Order $order = null;

    /**
     * @var string
     *
     * @ORM\Column(length=50)
     */
    protected string $number = '';

    /**
     * @var string
     *
     * @ORM\Column(length=20)
     */
    protected string $type = self::TYPE_INVOICE;

    /**
     * Bei einer Stornorechnung die stornierte Rechnung.
     *
     * @var \ISP\Lanyard\Domain\Model\Invoice|null
     *
     * @ORM\ManyToOne
     * @ORM\JoinColumn(nullable=true, onDelete="SET NULL")
     */
    protected ?Invoice $cancelledInvoice = null;

    /**
     * @var \DateTimeImmutable
     */
    protected \DateTimeImmutable $issuedAt;

    /**
     * @var string
     *
     * @ORM\Column(length=3)
     */
    protected string $currency = 'EUR';

    /**
     * @var int
     */
    protected int $totalGross = 0;

    /**
     * @var int
     */
    protected int $totalNet = 0;

    /**
     * @var int
     */
    protected int $totalTax = 0;

    /**
     * Steuersatz in Hundertstel Prozent: 1900 = 19 %.
     *
     * @var int
     */
    protected int $taxRate = 0;

    /**
     * Eingefrorener Inhalt der Rechnung, siehe InvoiceService::snapshot().
     *
     * @var array
     *
     * @ORM\Column(type="json")
     */
    protected array $data = [];

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Order $order,
        string $number,
        string $type,
        string $currency,
        int $totalGross,
        int $totalNet,
        int $taxRate,
        array $data,
        ?Invoice $cancelledInvoice = null
    ) {
        $this->order = $order;
        $this->number = $number;
        $this->type = $type;
        $this->currency = $currency;
        $this->totalGross = $totalGross;
        $this->totalNet = $totalNet;
        $this->totalTax = $totalGross - $totalNet;
        $this->taxRate = $taxRate;
        $this->data = $data;
        $this->cancelledInvoice = $cancelledInvoice;
        $this->issuedAt = new \DateTimeImmutable();
    }

    public function getOrder(): ?Order
    {
        return $this->order;
    }

    public function getNumber(): string
    {
        return $this->number;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function isCancellation(): bool
    {
        return $this->type === self::TYPE_CANCELLATION;
    }

    public function getCancelledInvoice(): ?Invoice
    {
        return $this->cancelledInvoice;
    }

    public function getIssuedAt(): \DateTimeImmutable
    {
        return $this->issuedAt;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getTotalGross(): int
    {
        return $this->totalGross;
    }

    public function getTotalNet(): int
    {
        return $this->totalNet;
    }

    public function getTotalTax(): int
    {
        return $this->totalTax;
    }

    public function getTaxRate(): int
    {
        return $this->taxRate;
    }

    /**
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return $this->data;
    }
}
