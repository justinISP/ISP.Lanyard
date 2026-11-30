<?php
declare(strict_types=1);

namespace ISP\Lanyard\Domain\Model;

use Doctrine\ORM\Mapping as ORM;
use Neos\Flow\Annotations as Flow;

/**
 * Ein Einlass: ein Ticket an einem Veranstaltungstag.
 *
 * Je Ticket und Tag gibt es höchstens einen – der Unique-Index stellt
 * das auch bei gleichzeitigen Scans an zwei Eingängen sicher. Ein
 * Kombiticket hat an jedem seiner Tage einen eigenen Einlass.
 *
 * @Flow\Entity
 * @ORM\Table(
 *     uniqueConstraints={
 *         @ORM\UniqueConstraint(name="ticket_day_unique", columns={"ticket", "eventday"}),
 *         @ORM\UniqueConstraint(name="scanid_unique", columns={"scanid"})
 *     }
 * )
 */
class CheckIn
{
    /**
     * @var \ISP\Lanyard\Domain\Model\Ticket
     *
     * @ORM\ManyToOne(cascade={})
     * @ORM\JoinColumn(nullable=false, onDelete="CASCADE")
     */
    protected Ticket $ticket;

    /**
     * @var \ISP\Lanyard\Domain\Model\EventDay
     *
     * @ORM\ManyToOne(cascade={})
     * @ORM\JoinColumn(nullable=false, onDelete="CASCADE")
     */
    protected EventDay $eventDay;

    /**
     * Leer, wenn das Gerät oder sein Zugang gelöscht wurde – der Name
     * bleibt in $deviceName erhalten.
     *
     * @var \ISP\Lanyard\Domain\Model\ScannerDevice|null
     *
     * @ORM\ManyToOne(cascade={})
     * @ORM\JoinColumn(nullable=true, onDelete="SET NULL")
     */
    protected ?ScannerDevice $device = null;

    /**
     * @var string
     *
     * @ORM\Column(length=100)
     */
    protected string $deviceName = '';

    /**
     * Vom Gerät vergeben, eine je Scan. Eine wiederholte Anfrage mit
     * derselben scanId bucht nichts doppelt.
     *
     * @var string
     *
     * @ORM\Column(length=64)
     */
    protected string $scanId = '';

    /**
     * Zeitpunkt des Scans laut Gerät.
     *
     * @var \DateTimeImmutable
     */
    protected \DateTimeImmutable $scannedAt;

    /**
     * Zeitpunkt, zu dem der Server den Einlass gespeichert hat.
     *
     * @var \DateTimeImmutable
     */
    protected \DateTimeImmutable $recordedAt;

    public function __construct(Ticket $ticket, EventDay $eventDay, ScannerDevice $device, string $scanId, \DateTimeImmutable $scannedAt)
    {
        $this->ticket = $ticket;
        $this->eventDay = $eventDay;
        $this->device = $device;
        $this->deviceName = $device->getName();
        $this->scanId = $scanId;
        $this->scannedAt = $scannedAt;
        $this->recordedAt = new \DateTimeImmutable();
    }

    public function getTicket(): Ticket
    {
        return $this->ticket;
    }

    public function getEventDay(): EventDay
    {
        return $this->eventDay;
    }

    public function getDevice(): ?ScannerDevice
    {
        return $this->device;
    }

    public function getDeviceName(): string
    {
        return $this->deviceName;
    }

    public function getScanId(): string
    {
        return $this->scanId;
    }

    public function getScannedAt(): \DateTimeImmutable
    {
        return $this->scannedAt;
    }

    public function getRecordedAt(): \DateTimeImmutable
    {
        return $this->recordedAt;
    }
}
