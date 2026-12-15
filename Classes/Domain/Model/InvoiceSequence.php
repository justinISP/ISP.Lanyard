<?php
declare(strict_types=1);

namespace ISP\Lanyard\Domain\Model;

use Doctrine\ORM\Mapping as ORM;
use Neos\Flow\Annotations as Flow;

/**
 * Zähler eines Rechnungsnummernkreises, einer je Präfix.
 *
 * Nur ein Zähler in der Datenbank lässt sich sperren – so bekommen
 * zwei gleichzeitige Rechnungen nie dieselbe Nummer. Weil er in der
 * Transaktion des Statuswechsels hochzählt, nimmt ein Rollback die
 * Nummer mit zurück: Es entstehen keine Lücken.
 *
 * @Flow\Entity
 * @ORM\Table(
 *     uniqueConstraints={
 *         @ORM\UniqueConstraint(name="prefix_unique", columns={"prefix"})
 *     }
 * )
 */
class InvoiceSequence
{
    /**
     * @var string
     *
     * @ORM\Column(length=40)
     */
    protected string $prefix = '';

    /**
     * Zuletzt vergebene Zahl, 0 = noch keine.
     *
     * @var int
     */
    protected int $lastNumber = 0;

    public function __construct(string $prefix, int $lastNumber)
    {
        $this->prefix = $prefix;
        $this->lastNumber = $lastNumber;
    }

    public function getPrefix(): string
    {
        return $this->prefix;
    }

    public function next(): int
    {
        return ++$this->lastNumber;
    }

    public function getLastNumber(): int
    {
        return $this->lastNumber;
    }
}
