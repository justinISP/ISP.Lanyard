<?php
declare(strict_types=1);

namespace ISP\Lanyard\Domain\Repository;

use ISP\Lanyard\Domain\Model\InvoiceSequence;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\Doctrine\Repository;

/**
 * @method InvoiceSequence|null findOneByPrefix(string $prefix)
 */
#[Flow\Scope('singleton')]
class InvoiceSequenceRepository extends Repository
{
    protected const ENTITY_CLASSNAME = InvoiceSequence::class;
}
