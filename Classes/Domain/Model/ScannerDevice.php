<?php
declare(strict_types=1);

namespace ISP\Lanyard\Domain\Model;

use Doctrine\ORM\Mapping as ORM;
use Neos\Flow\Annotations as Flow;

/**
 * Ein Gerät mit der Scan-App, angemeldet über einen ScannerAccess.
 *
 * Gespeichert wird nur der SHA-256-Hash des Tokens – das Token selbst
 * kennt nach der Anmeldung nur das Gerät.
 *
 * @Flow\Entity
 * @ORM\Table(
 *     uniqueConstraints={
 *         @ORM\UniqueConstraint(name="tokenhash_unique", columns={"tokenhash"})
 *     }
 * )
 */
class ScannerDevice
{
    /**
     * @var \ISP\Lanyard\Domain\Model\ScannerAccess
     *
     * @ORM\ManyToOne
     * @ORM\JoinColumn(nullable=false, onDelete="CASCADE")
     */
    protected ScannerAccess $access;

    /**
     * Vom Gerät bei der Anmeldung angegeben, z. B. "Eingang Nord 1".
     *
     * @var string
     *
     * @ORM\Column(length=100)
     */
    protected string $name = '';

    /**
     * @var string
     *
     * @ORM\Column(length=64)
     */
    protected string $tokenHash = '';

    /**
     * @var \DateTimeImmutable
     */
    protected \DateTimeImmutable $createdAt;

    /**
     * @var \DateTimeImmutable|null
     *
     * @ORM\Column(nullable=true)
     */
    protected ?\DateTimeImmutable $lastSeenAt = null;

    /**
     * Gesperrt, z. B. bei Verlust. Gesperrte Geräte bekommen 401.
     *
     * @var \DateTimeImmutable|null
     *
     * @ORM\Column(nullable=true)
     */
    protected ?\DateTimeImmutable $blockedAt = null;

    public function __construct(ScannerAccess $access, string $name, string $tokenHash)
    {
        $this->access = $access;
        $this->name = $name;
        $this->tokenHash = $tokenHash;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getAccess(): ScannerAccess
    {
        return $this->access;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastSeenAt(): ?\DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function isBlocked(): bool
    {
        return $this->blockedAt !== null;
    }

    public function getBlockedAt(): ?\DateTimeImmutable
    {
        return $this->blockedAt;
    }

    public function block(): void
    {
        $this->blockedAt = new \DateTimeImmutable();
    }

    public function unblock(): void
    {
        $this->blockedAt = null;
    }

    /**
     * Darf das Gerät gerade die Schnittstelle nutzen?
     */
    public function isUsable(): bool
    {
        return !$this->isBlocked() && $this->access->isActive();
    }
}
