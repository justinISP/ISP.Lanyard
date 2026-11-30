<?php
declare(strict_types=1);

namespace ISP\Lanyard\Domain\Model;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Neos\Flow\Annotations as Flow;

/**
 * Ein Zugang für die Scan-App, angelegt im Backend.
 *
 * Mit dem Passwort meldet sich ein Gerät einmal an und bekommt dafür ein
 * eigenes Token (ScannerDevice). Danach geht das Passwort nicht mehr über
 * die Leitung. Der Zugang legt fest, welche Veranstaltungen seine Geräte
 * sehen – ohne Auswahl alle.
 *
 * @Flow\Entity
 */
class ScannerAccess
{
    /**
     * @var string
     *
     * @Flow\Validate(type="NotEmpty")
     * @Flow\Validate(type="StringLength", options={"maximum"=100})
     */
    protected string $name = '';

    /**
     * password_hash(), nie im Klartext. Leer: Anmeldung neuer Geräte
     * nicht möglich.
     *
     * @var string
     */
    protected string $passwordHash = '';

    /**
     * Inaktiv: keine neuen Geräte, und angemeldete Geräte werden
     * abgewiesen.
     *
     * @var bool
     */
    protected bool $active = true;

    /**
     * Leer: alle Veranstaltungen.
     *
     * @var Collection<\ISP\Lanyard\Domain\Model\Event>
     *
     * @ORM\ManyToMany
     * @ORM\JoinTable(
     *     joinColumns={@ORM\JoinColumn(onDelete="CASCADE")},
     *     inverseJoinColumns={@ORM\JoinColumn(onDelete="CASCADE")}
     * )
     */
    protected Collection $events;

    /**
     * @var \DateTimeImmutable
     */
    protected \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->events = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function hasPassword(): bool
    {
        return $this->passwordHash !== '';
    }

    public function setPassword(string $password): void
    {
        $this->passwordHash = password_hash($password, PASSWORD_DEFAULT);
    }

    public function removePassword(): void
    {
        $this->passwordHash = '';
    }

    public function verifyPassword(string $password): bool
    {
        return $this->passwordHash !== '' && password_verify($password, $this->passwordHash);
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): void
    {
        $this->active = $active;
    }

    /**
     * @return Collection<\ISP\Lanyard\Domain\Model\Event>
     */
    public function getEvents(): Collection
    {
        return $this->events;
    }

    /**
     * @param array<int, Event> $events
     */
    public function setEvents(array $events): void
    {
        $this->events = new ArrayCollection(array_values($events));
    }

    /**
     * Darf ein Gerät dieses Zugangs die Veranstaltung sehen?
     */
    public function allows(Event $event): bool
    {
        return $this->events->isEmpty() || $this->events->contains($event);
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
