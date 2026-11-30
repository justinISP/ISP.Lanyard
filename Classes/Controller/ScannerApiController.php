<?php
declare(strict_types=1);

namespace ISP\Lanyard\Controller;

use ISP\Lanyard\Domain\Exception\ScannerException;
use ISP\Lanyard\Domain\Model\CheckIn;
use ISP\Lanyard\Domain\Model\EventDay;
use ISP\Lanyard\Domain\Model\ScannerDevice;
use ISP\Lanyard\Domain\Model\Ticket;
use ISP\Lanyard\Domain\Repository\TicketRepository;
use ISP\Lanyard\Service\ScannerService;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Http\ServerRequestAttributes;
use Neos\Flow\Mvc\Controller\ActionController;
use Neos\Flow\Security\Cryptography\HashService;

/**
 * JSON-Schnittstelle der Scan-App, Basis /lanyard/api/v1/.
 *
 * Anmeldung über ein Geräte-Token (Authorization: Bearer …), das ein
 * Gerät einmal gegen das Passwort eines Scanner-Zugangs tauscht. Flow
 * selbst kennt das Token nicht – die Actions sind für alle freigegeben
 * und prüfen es hier. Deshalb auch kein CSRF-Schutz: Es gibt keine
 * Sitzung, die ein fremder Browser mitbenutzen könnte.
 *
 * Antworten sind immer JSON. Fehler: {"error": "<schlüssel>",
 * "message": "…"} mit passendem HTTP-Status.
 */
class ScannerApiController extends ActionController
{
    public const API_VERSION = 1;

    #[Flow\Inject]
    protected ScannerService $scannerService;

    #[Flow\Inject]
    protected TicketRepository $ticketRepository;

    #[Flow\Inject]
    protected HashService $hashService;

    #[Flow\InjectConfiguration(path: 'scanner.name', package: 'ISP.Lanyard')]
    protected string $installationName = '';

    #[Flow\InjectConfiguration(path: 'tickets.qr.prefix', package: 'ISP.Lanyard')]
    protected string $qrPrefix = '';

    /**
     * GET /info – ohne Anmeldung. Die App prüft damit nach Eingabe der
     * URL, ob sie mit einer Lanyard-Installation spricht.
     */
    public function infoAction(): string
    {
        return $this->json(200, [
            'name' => $this->installationName,
            'api' => self::API_VERSION,
            'qrPrefix' => $this->qrPrefix,
        ]);
    }

    /**
     * Jeder andere Pfad unter /lanyard/api/v1/ – als JSON, damit die App
     * keine HTML-Seite von Neos auswerten muss.
     */
    public function notFoundAction(): string
    {
        return $this->json(404, ['error' => 'notFound', 'message' => 'No such endpoint. Endpoints: GET /info, POST /devices, GET /events, POST /tickets/lookup, POST /checkins.']);
    }

    /**
     * POST /devices {password, name} – ohne Anmeldung. Liefert das
     * Geräte-Token, nur dieses eine Mal.
     */
    #[Flow\SkipCsrfProtection]
    public function registerDeviceAction(): string
    {
        $payload = $this->payload();

        try {
            [$device, $token] = $this->scannerService->registerDevice(
                (string)($payload['password'] ?? ''),
                (string)($payload['name'] ?? ''),
                $this->clientIpHash()
            );
        } catch (ScannerException $exception) {
            return $this->error($exception);
        }

        return $this->json(201, [
            'token' => $token,
            'device' => ['name' => $device->getName()],
            'access' => ['name' => $device->getAccess()->getName()],
        ]);
    }

    /**
     * GET /events – Veranstaltungen des Geräts mit ihren Tagen.
     */
    public function eventsAction(): string
    {
        $device = $this->authenticate();

        if ($device === null) {
            return $this->unauthorized();
        }

        $events = [];

        foreach ($this->scannerService->findEventsFor($device) as $event) {
            $days = $event->getDays()->toArray();
            usort($days, static fn(EventDay $a, EventDay $b): int => $a->getDate() <=> $b->getDate());

            $events[] = [
                'id' => $this->identifierOf($event),
                'name' => $event->getTitle(),
                'days' => array_map(fn(EventDay $day): array => $this->dayData($day), $days),
            ];
        }

        return $this->json(200, $events);
    }

    /**
     * POST /tickets/lookup {code} – alles, was die App zum Entscheiden
     * braucht. Der Code steht im Body, nicht in der URL: Der Code allein
     * gewährt Einlass und soll nicht in Server-Logs landen.
     */
    #[Flow\SkipCsrfProtection]
    public function lookupAction(): string
    {
        $device = $this->authenticate();

        if ($device === null) {
            return $this->unauthorized();
        }

        $ticket = $this->scannerService->findTicket($device, (string)($this->payload()['code'] ?? ''));

        if ($ticket === null) {
            return $this->json(404, ['error' => 'unknownTicket', 'message' => 'No ticket with this code.']);
        }

        return $this->json(200, $this->ticketData($ticket));
    }

    /**
     * POST /checkins {scanId, code, day, scannedAt} – bucht den Einlass.
     *
     * 201 neu gebucht, 200 dieselbe scanId schon gebucht, 409 Ticket an
     * diesem Tag schon eingelassen (mit dem vorhandenen Einlass), 404
     * unbekanntes Ticket, 422 storniert, falscher Tag, fehlerhafte
     * Anfrage.
     */
    #[Flow\SkipCsrfProtection]
    public function checkInAction(): string
    {
        $device = $this->authenticate();

        if ($device === null) {
            return $this->unauthorized();
        }

        $payload = $this->payload();

        try {
            [$checkIn, $created] = $this->scannerService->checkIn(
                $device,
                (string)($payload['scanId'] ?? ''),
                (string)($payload['code'] ?? ''),
                (string)($payload['day'] ?? ''),
                (string)($payload['scannedAt'] ?? '')
            );
        } catch (ScannerException $exception) {
            return $this->error($exception);
        }

        return $this->json($created ? 201 : 200, ['checkIn' => $this->checkInData($checkIn)]);
    }

    #
    # Anmeldung
    #

    protected function authenticate(): ?ScannerDevice
    {
        $httpRequest = $this->request->getHttpRequest();
        $server = $httpRequest->getServerParams();

        // Manche Apache/FPM-Kombinationen reichen Authorization nur über
        // die Server-Variablen weiter, Proxys verwerfen ihn mitunter –
        // dafür gibt es X-Lanyard-Token.
        $header = $httpRequest->getHeaderLine('Authorization')
            ?: (string)($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');

        $token = preg_match('/^Bearer\s+(\S+)$/i', trim($header), $matches) === 1
            ? $matches[1]
            : trim($httpRequest->getHeaderLine('X-Lanyard-Token'));

        return $token !== '' ? $this->scannerService->authenticate($token) : null;
    }

    protected function unauthorized(): string
    {
        $this->response->setHttpHeader('WWW-Authenticate', 'Bearer');

        return $this->json(401, ['error' => 'unauthorized', 'message' => 'Missing, unknown or blocked device token.']);
    }

    #
    # Daten
    #

    /**
     * @return array<string, mixed>
     */
    protected function ticketData(Ticket $ticket): array
    {
        $order = $ticket->getOrder();

        return [
            'status' => $ticket->getStatus(),
            'type' => $ticket->getOrderItem()->getTicketTypeTitle(),
            'validDays' => array_map(fn(EventDay $day): string => $this->identifierOf($day), $this->scannerService->getValidDays($ticket)),
            'number' => $ticket->getNumber(),
            'count' => count($this->ticketRepository->findByOrderInOrder($order)),
            'bookingNumber' => (string)$order->getBookingNumber(),
            'checkIns' => array_map(fn(CheckIn $checkIn): array => $this->checkInData($checkIn), $this->scannerService->getCheckIns($ticket)),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function dayData(EventDay $day): array
    {
        return [
            'id' => $this->identifierOf($day),
            'date' => $day->getDate()->format('Y-m-d'),
            'label' => $day->getLabel('de'),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function checkInData(CheckIn $checkIn): array
    {
        return [
            'day' => $this->identifierOf($checkIn->getEventDay()),
            'at' => $checkIn->getScannedAt()->format(\DateTimeInterface::ATOM),
            'device' => $checkIn->getDeviceName(),
        ];
    }

    protected function identifierOf(object $object): string
    {
        return (string)$this->persistenceManager->getIdentifierByObject($object);
    }

    #
    # Anfrage und Antwort
    #

    /**
     * JSON-Body der Anfrage. Flow parst ihn bei Content-Type
     * application/json selbst; sonst wird der Body hier gelesen.
     *
     * @return array<string, mixed>
     */
    protected function payload(): array
    {
        $httpRequest = $this->request->getHttpRequest();
        $parsed = $httpRequest->getParsedBody();

        if (is_array($parsed) && $parsed !== []) {
            return $parsed;
        }

        $body = $httpRequest->getBody();
        $body->rewind();
        $decoded = json_decode($body->getContents(), true);

        return is_array($decoded) ? $decoded : [];
    }

    protected function clientIpHash(): string
    {
        $clientIp = (string)$this->request->getHttpRequest()->getAttribute(ServerRequestAttributes::CLIENT_IP);

        return $clientIp !== '' ? $this->hashService->generateHmac($clientIp) : '';
    }

    protected function error(ScannerException $exception): string
    {
        $data = ['error' => $exception->getErrorKey(), 'message' => $exception->getMessage()];

        foreach ($exception->getDetails() as $key => $value) {
            $data[$key] = $value instanceof CheckIn ? $this->checkInData($value) : $value;
        }

        return $this->json($exception->getStatusCode(), $data);
    }

    /**
     * @param array<mixed> $data
     */
    protected function json(int $statusCode, array $data): string
    {
        $this->response->setStatusCode($statusCode);
        $this->response->setContentType('application/json');
        $this->response->setHttpHeader('Cache-Control', 'no-store');

        return (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
