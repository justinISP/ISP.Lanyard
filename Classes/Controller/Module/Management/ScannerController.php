<?php
declare(strict_types=1);

namespace ISP\Lanyard\Controller\Module\Management;

use ISP\Lanyard\Domain\Model\Event;
use ISP\Lanyard\Domain\Model\ScannerAccess;
use ISP\Lanyard\Domain\Model\ScannerDevice;
use ISP\Lanyard\Domain\Repository\EventRepository;
use ISP\Lanyard\Domain\Repository\ScannerAccessRepository;
use ISP\Lanyard\Domain\Repository\ScannerDeviceRepository;
use Neos\Flow\Annotations as Flow;

/**
 * Zugänge und Geräte der Scan-App.
 *
 * Untermodul management/lanyard/scanner, abgesichert über das
 * MethodPrivilege ISP.Lanyard:ManageScanners (ModulePrivilege kann nur
 * zwei Ebenen).
 *
 * Ein Zugang hat ein Passwort und optional eine Auswahl an
 * Veranstaltungen. Geräte melden sich mit dem Passwort an und bekommen
 * ein eigenes Token; hier lassen sie sich sperren und löschen.
 */
class ScannerController extends AbstractTicketModuleController
{
    protected const FUSION_PATH = 'ISP/Lanyard/Module/Management/ScannerController/';

    protected const MIN_PASSWORD_LENGTH = 10;

    #[Flow\Inject]
    protected ScannerAccessRepository $accessRepository;

    #[Flow\Inject]
    protected ScannerDeviceRepository $deviceRepository;

    #[Flow\Inject]
    protected EventRepository $eventRepository;

    public function indexAction(): void
    {
        $accesses = [];

        foreach ($this->accessRepository->findAll() as $access) {
            $accesses[] = [
                'identifier' => $this->identifierOf($access),
                'name' => $access->getName(),
                'active' => $access->isActive(),
                'hasPassword' => $access->hasPassword(),
                'events' => $this->eventNames($access),
                'deviceCount' => $this->deviceRepository->countByAccess($access),
            ];
        }

        $this->view->assign('accesses', $accesses);
    }

    public function editAccessAction(?ScannerAccess $access = null): void
    {
        $values = $access !== null
            ? [
                'name' => $access->getName(),
                'active' => $access->isActive() ? '1' : '',
                'events' => array_map(fn(Event $event): string => $this->identifierOf($event), $access->getEvents()->toArray()),
            ]
            : ['active' => '1', 'events' => []];

        $this->renderAccessForm($access, $values, []);
    }

    /**
     * Passwort leer lassen: bisheriges bleibt. "Ohne Passwort" schaltet
     * die Anmeldung neuer Geräte ab, angemeldete arbeiten weiter.
     *
     * @param array<string, mixed> $input
     */
    public function saveAccessAction(array $input = [], ?ScannerAccess $access = null): void
    {
        $values = [
            'name' => trim((string)($input['name'] ?? '')),
            'password' => (string)($input['password'] ?? ''),
            'removePassword' => !empty($input['removePassword']) ? '1' : '',
            'active' => !empty($input['active']) ? '1' : '',
            'events' => array_values(array_filter((array)($input['events'] ?? []), 'is_string')),
        ];
        $errors = [];

        if ($values['name'] === '' || mb_strlen($values['name']) > 100) {
            $errors['name'] = 'Bitte einen Namen mit höchstens 100 Zeichen angeben.';
        }

        if ($values['password'] !== '' && mb_strlen($values['password']) < self::MIN_PASSWORD_LENGTH) {
            $errors['password'] = sprintf('Das Passwort braucht mindestens %d Zeichen.', self::MIN_PASSWORD_LENGTH);
        }

        if ($access === null && $values['password'] === '') {
            $errors['password'] = 'Ein neuer Zugang braucht ein Passwort.';
        }

        $events = [];

        foreach ($values['events'] as $identifier) {
            $event = $this->eventRepository->findByIdentifier($identifier);

            if ($event instanceof Event) {
                $events[] = $event;
            }
        }

        if ($errors !== []) {
            $values['password'] = '';
            $this->renderAccessForm($access, $values, $errors);
            return;
        }

        $isNew = $access === null;
        $access ??= new ScannerAccess();
        $access->setName($values['name']);
        $access->setActive($values['active'] === '1');
        $access->setEvents($events);

        if ($values['password'] !== '') {
            $access->setPassword($values['password']);
        } elseif ($values['removePassword'] === '1') {
            $access->removePassword();
        }

        $isNew ? $this->accessRepository->add($access) : $this->accessRepository->update($access);

        $this->addFlashMessage('Der Zugang ist gespeichert.');
        $this->redirect('editAccess', null, null, ['access' => $access]);
    }

    /**
     * Löscht den Zugang mit seinen Geräten. Einlässe bleiben erhalten,
     * mit dem Namen des Geräts.
     */
    public function deleteAccessAction(ScannerAccess $access): void
    {
        $this->accessRepository->remove($access);
        $this->addFlashMessage('Der Zugang und seine Geräte sind gelöscht.');
        $this->redirect('index');
    }

    public function blockDeviceAction(ScannerDevice $device): void
    {
        $device->block();
        $this->deviceRepository->update($device);
        $this->addFlashMessage(sprintf('Das Gerät „%s“ ist gesperrt.', $device->getName()));
        $this->redirect('editAccess', null, null, ['access' => $device->getAccess()]);
    }

    public function unblockDeviceAction(ScannerDevice $device): void
    {
        $device->unblock();
        $this->deviceRepository->update($device);
        $this->addFlashMessage(sprintf('Das Gerät „%s“ ist wieder freigegeben.', $device->getName()));
        $this->redirect('editAccess', null, null, ['access' => $device->getAccess()]);
    }

    public function deleteDeviceAction(ScannerDevice $device): void
    {
        $access = $device->getAccess();
        $this->deviceRepository->remove($device);
        $this->addFlashMessage(sprintf('Das Gerät „%s“ ist gelöscht. Es muss sich neu anmelden.', $device->getName()));
        $this->redirect('editAccess', null, null, ['access' => $access]);
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, string> $errors
     */
    protected function renderAccessForm(?ScannerAccess $access, array $values, array $errors): void
    {
        $events = [];

        foreach ($this->eventRepository->findAll() as $event) {
            $events[] = ['identifier' => $this->identifierOf($event), 'title' => $event->getTitle()];
        }

        $devices = [];

        foreach ($access !== null ? $this->deviceRepository->findByAccessInOrder($access) : [] as $device) {
            $devices[] = [
                'identifier' => $this->identifierOf($device),
                'name' => $device->getName(),
                'createdAt' => $device->getCreatedAt()->format('d.m.Y H:i'),
                'lastSeenAt' => $device->getLastSeenAt()?->format('d.m.Y H:i'),
                'blocked' => $device->isBlocked(),
            ];
        }

        $this->view->setFusionPath(self::FUSION_PATH . 'editAccess');
        $this->view->assignMultiple([
            'access' => $access !== null
                ? ['identifier' => $this->identifierOf($access), 'name' => $access->getName(), 'hasPassword' => $access->hasPassword()]
                : null,
            'values' => $values,
            'errors' => $errors,
            'events' => $events,
            'devices' => $devices,
            'apiUri' => rtrim((string)$this->request->getHttpRequest()->getUri()->withPath('/')->withQuery('')->withFragment(''), '/') . '/lanyard/api/v1',
        ]);
    }

    protected function eventNames(ScannerAccess $access): string
    {
        return implode(', ', array_map(static fn(Event $event): string => $event->getTitle(), $access->getEvents()->toArray()));
    }

    protected function identifierOf(object $object): string
    {
        return (string)$this->persistenceManager->getIdentifierByObject($object);
    }
}
