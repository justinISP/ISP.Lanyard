<?php
declare(strict_types=1);

namespace ISP\Lanyard\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use ISP\Lanyard\Domain\Exception\ScannerException;
use ISP\Lanyard\Domain\Model\CheckIn;
use ISP\Lanyard\Domain\Model\Event;
use ISP\Lanyard\Domain\Model\EventDay;
use ISP\Lanyard\Domain\Model\ScannerDevice;
use ISP\Lanyard\Domain\Model\Ticket;
use ISP\Lanyard\Domain\Repository\CheckInRepository;
use ISP\Lanyard\Domain\Repository\EventDayRepository;
use ISP\Lanyard\Domain\Repository\EventRepository;
use ISP\Lanyard\Domain\Repository\ScannerAccessRepository;
use ISP\Lanyard\Domain\Repository\ScannerDeviceRepository;
use ISP\Lanyard\Domain\Repository\TicketRepository;
use Neos\Cache\Frontend\VariableFrontend;
use Neos\Flow\Annotations as Flow;

/**
 * Fachlogik der Scan-App: Geräte anmelden und erkennen, Tickets
 * nachschlagen, Einlässe buchen.
 *
 * Die App entscheidet über den Einlass selbst. Der Server prüft beim
 * Buchen trotzdem alles noch einmal – eine veraltete oder fehlerhafte
 * App soll keine ungültigen Einlässe speichern – und verhindert den
 * doppelten Einlass, den die App bei zwei gleichzeitigen Scans an
 * verschiedenen Eingängen nicht verhindern kann.
 */
#[Flow\Scope('singleton')]
class ScannerService
{
    /**
     * Präfix der Geräte-Tokens, damit sie in Logs und Konfigurationen
     * erkennbar sind.
     */
    protected const TOKEN_PREFIX = 'lyd_';

    #[Flow\Inject]
    protected EntityManagerInterface $entityManager;

    #[Flow\Inject]
    protected ScannerAccessRepository $accessRepository;

    #[Flow\Inject]
    protected ScannerDeviceRepository $deviceRepository;

    #[Flow\Inject]
    protected CheckInRepository $checkInRepository;

    #[Flow\Inject]
    protected TicketRepository $ticketRepository;

    #[Flow\Inject]
    protected EventRepository $eventRepository;

    #[Flow\Inject]
    protected EventDayRepository $eventDayRepository;

    /**
     * Fehlversuche bei der Anmeldung je IP-Hash.
     *
     * @var VariableFrontend
     */
    protected $loginCache;

    #[Flow\InjectConfiguration(path: 'scanner', package: 'ISP.Lanyard')]
    protected array $settings = [];

    #[Flow\InjectConfiguration(path: 'tickets.code.alphabet', package: 'ISP.Lanyard')]
    protected string $codeAlphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    #
    # Geräte
    #

    /**
     * Tauscht das Passwort eines Zugangs gegen ein Geräte-Token. Das
     * Token wird nur hier im Klartext zurückgegeben.
     *
     * @return array{0: ScannerDevice, 1: string} Gerät, Token
     * @throws ScannerException
     */
    public function registerDevice(string $password, string $name, string $clientIpHash): array
    {
        $name = trim($name);

        if ($password === '' || $name === '' || mb_strlen($name) > 100) {
            throw new ScannerException('invalidRequest', 422, 'password and name (1–100 characters) are required.');
        }

        if ($this->isLoginBlocked($clientIpHash)) {
            throw new ScannerException('tooManyAttempts', 429, 'Too many failed attempts, try again later.');
        }

        foreach ($this->accessRepository->findOpenForRegistration() as $access) {
            if ($access->verifyPassword($password)) {
                $token = self::TOKEN_PREFIX . bin2hex(random_bytes(32));
                $device = new ScannerDevice($access, $name, $this->hashToken($token));
                $this->deviceRepository->add($device);
                $this->entityManager->flush();

                return [$device, $token];
            }
        }

        $this->registerFailedLogin($clientIpHash);

        throw new ScannerException('invalidPassword', 401, 'The password is not valid.');
    }

    /**
     * Gerät zum Token. Null bei unbekanntem Token, gesperrtem Gerät
     * oder inaktivem Zugang.
     */
    public function authenticate(string $token): ?ScannerDevice
    {
        if (!str_starts_with($token, self::TOKEN_PREFIX)) {
            return null;
        }

        $device = $this->deviceRepository->findOneByTokenHash($this->hashToken($token));

        if ($device === null || !$device->isUsable()) {
            return null;
        }

        $this->deviceRepository->touch($device);

        return $device;
    }

    #
    # Veranstaltungen und Tickets
    #

    /**
     * Veranstaltungen, die das Gerät sehen darf – auch solche, deren
     * Verkauf beendet ist: Eingelassen wird nach dem Verkauf.
     *
     * @return array<int, Event>
     */
    public function findEventsFor(ScannerDevice $device): array
    {
        return array_values(array_filter(
            $this->eventRepository->findAll()->toArray(),
            static fn(Event $event): bool => $device->getAccess()->allows($event)
        ));
    }

    /**
     * Ticket zum Code, nur aus Veranstaltungen des Geräts – fremde
     * Tickets gelten als unbekannt.
     */
    public function findTicket(ScannerDevice $device, string $code): ?Ticket
    {
        if (!$this->isWellFormedCode($code)) {
            return null;
        }

        $ticket = $this->ticketRepository->findOneByCode($code);

        if ($ticket === null || !$device->getAccess()->allows($ticket->getOrder()->getEvent())) {
            return null;
        }

        return $ticket;
    }

    /**
     * @return array<int, EventDay>
     */
    public function getValidDays(Ticket $ticket): array
    {
        return $ticket->getOrderItem()->getAffectedDays();
    }

    /**
     * @return array<int, CheckIn>
     */
    public function getCheckIns(Ticket $ticket): array
    {
        return $this->checkInRepository->findByTicketInOrder($ticket);
    }

    #
    # Einlass
    #

    /**
     * Bucht den Einlass eines Tickets an einem Tag.
     *
     * Kommt dieselbe scanId noch einmal (die App wiederholt nach einem
     * Netzwerkfehler), gibt es den schon gespeicherten Einlass zurück –
     * $created ist dann false.
     *
     * @return array{0: CheckIn, 1: bool} Einlass, neu angelegt
     * @throws ScannerException
     */
    public function checkIn(ScannerDevice $device, string $scanId, string $code, string $dayIdentifier, string $scannedAt): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{8,64}$/', $scanId) !== 1) {
            throw new ScannerException('invalidRequest', 422, 'scanId must be 8–64 characters [A-Za-z0-9_-], e.g. a UUID.');
        }

        $scannedAtDate = $this->parseDate($scannedAt);

        $ticket = $this->findTicket($device, $code);

        if ($ticket === null) {
            throw new ScannerException('unknownTicket', 404, 'No ticket with this code.');
        }

        $day = $this->eventDayRepository->findByIdentifier($dayIdentifier);

        if (!$day instanceof EventDay || !$device->getAccess()->allows($day->getEvent())) {
            throw new ScannerException('unknownDay', 422, 'No event day with this id.');
        }

        $result = null;
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            // Sperrt das Ticket bis zum Commit: Ein zweiter Scan desselben
            // Tickets wartet hier und findet danach den ersten Einlass.
            $this->entityManager->lock($ticket, LockMode::PESSIMISTIC_WRITE);
            $result = $this->bookCheckIn($device, $ticket, $day, $scanId, $scannedAtDate);
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }

        return $result;
    }

    /**
     * @return array{0: CheckIn, 1: bool}
     * @throws ScannerException
     */
    protected function bookCheckIn(ScannerDevice $device, Ticket $ticket, EventDay $day, string $scanId, \DateTimeImmutable $scannedAt): array
    {
        $previous = $this->checkInRepository->findOneByScanId($scanId);

        if ($previous !== null) {
            if ($previous->getTicket() === $ticket && $previous->getEventDay() === $day) {
                return [$previous, false];
            }

            throw new ScannerException('scanIdReused', 422, 'This scanId was already used for another ticket or day.');
        }

        if (!$ticket->isValid()) {
            throw new ScannerException('ticketCancelled', 422, 'The ticket is cancelled.');
        }

        if (!in_array($day, $this->getValidDays($ticket), true)) {
            throw new ScannerException('wrongDay', 422, 'The ticket is not valid on this day.');
        }

        $existing = $this->checkInRepository->findOneByTicketAndDay($ticket, $day);

        if ($existing !== null) {
            throw new ScannerException('alreadyCheckedIn', 409, 'The ticket was already checked in on this day.', ['checkIn' => $existing]);
        }

        $checkIn = new CheckIn($ticket, $day, $device, $scanId, $scannedAt);
        $this->checkInRepository->add($checkIn);

        return [$checkIn, true];
    }

    #
    # Hilfen
    #

    public function isWellFormedCode(string $code): bool
    {
        $alphabet = preg_quote($this->codeAlphabet, '/');

        return preg_match('/^[' . $alphabet . ']{8,64}$/', $code) === 1;
    }

    /**
     * @throws ScannerException
     */
    protected function parseDate(string $value): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $value)
            ?: \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.vP', $value);

        if ($date === false) {
            throw new ScannerException('invalidRequest', 422, 'scannedAt must be ISO 8601 with time zone, e.g. 2027-05-22T09:41:07+02:00.');
        }

        // Die Datenbank speichert ohne Zeitzone – in der des Servers
        // ablegen, sonst verschiebt sich der Zeitpunkt beim Lesen
        return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    protected function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    protected function isLoginBlocked(string $clientIpHash): bool
    {
        $maxAttempts = (int)($this->settings['registration']['maxAttempts'] ?? 5);

        return $clientIpHash !== '' && $maxAttempts > 0 && count($this->recentFailedLogins($clientIpHash)) >= $maxAttempts;
    }

    protected function registerFailedLogin(string $clientIpHash): void
    {
        if ($clientIpHash === '') {
            return;
        }

        $attempts = $this->recentFailedLogins($clientIpHash);
        $attempts[] = time();
        $this->loginCache->set($clientIpHash, $attempts, [], $this->loginInterval());
    }

    /**
     * @return array<int, int>
     */
    protected function recentFailedLogins(string $clientIpHash): array
    {
        $attempts = $this->loginCache->get($clientIpHash);
        $threshold = time() - $this->loginInterval();

        return is_array($attempts)
            ? array_values(array_filter($attempts, static fn($timestamp): bool => (int)$timestamp > $threshold))
            : [];
    }

    protected function loginInterval(): int
    {
        return max(1, (int)($this->settings['registration']['interval'] ?? 900));
    }
}
