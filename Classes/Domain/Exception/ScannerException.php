<?php
declare(strict_types=1);

namespace ISP\Lanyard\Domain\Exception;

/**
 * Abgewiesene Anfrage der Scan-App. Trägt den Fehlerschlüssel und den
 * HTTP-Status, mit dem die Schnittstelle antwortet.
 */
class ScannerException extends LanyardException
{
    /**
     * $statusCode ist die Eigenschaft der Flow-Exception, sie darf nicht
     * neu deklariert werden.
     *
     * @param array<string, mixed> $details zusätzliche Felder der Antwort
     */
    public function __construct(
        protected string $errorKey,
        int $statusCode,
        string $message = '',
        protected array $details = []
    ) {
        parent::__construct($message !== '' ? $message : $errorKey, 1764200001);
        $this->statusCode = $statusCode;
    }

    public function getErrorKey(): string
    {
        return $this->errorKey;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDetails(): array
    {
        return $this->details;
    }
}
