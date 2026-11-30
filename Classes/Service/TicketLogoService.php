<?php
declare(strict_types=1);

namespace ISP\Lanyard\Service;

use ISP\Lanyard\Domain\Model\Event;
use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Service\ContentDimensionPresetSourceInterface;
use Neos\Eel\FlowQuery\FlowQuery;
use Neos\Flow\Annotations as Flow;
use Neos\Media\Domain\Model\ImageInterface;
use Neos\Media\Domain\Model\ThumbnailConfiguration;
use Neos\Media\Domain\Service\ThumbnailService;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\ContentContextFactory;
use Psr\Log\LoggerInterface;

/**
 * Logos für das Ticket-PDF, gepflegt am Element "Ticketbestellung"
 * (Eigenschaft ticketLogos).
 *
 * Das PDF entsteht ohne Seitenkontext – beim Webhook, im Backend, auf
 * der Kommandozeile. Deshalb wird das Element über die Veranstaltung
 * gesucht: das erste veröffentlichte Element der Website mit ihrem
 * Kurzschlüssel, in den Standard-Dimensionen. Bestellungen ohne
 * Formular (im Backend angelegt) bekommen so dieselben Logos.
 */
#[Flow\Scope('singleton')]
class TicketLogoService
{
    protected const NODE_TYPE = 'ISP.Lanyard:Content.OrderForm';

    #[Flow\Inject]
    protected ContentContextFactory $contextFactory;

    #[Flow\Inject]
    protected SiteRepository $siteRepository;

    #[Flow\Inject]
    protected ContentDimensionPresetSourceInterface $dimensionPresetSource;

    #[Flow\Inject]
    protected ThumbnailService $thumbnailService;

    #[Flow\Inject(name: 'Neos.Flow:SystemLogger', lazy: false)]
    protected LoggerInterface $logger;

    #[Flow\InjectConfiguration(path: 'tickets.logos', package: 'ISP.Lanyard')]
    protected array $settings = [];

    /**
     * @var array<string, array<int, string>> Kurzschlüssel => data-URIs
     */
    protected array $cache = [];

    /**
     * Logos als data-URIs (PNG), in der Reihenfolge am Element.
     *
     * @return array<int, string>
     */
    public function getLogos(Event $event): array
    {
        $identifier = (string)$event->getIdentifier();

        if ($identifier === '') {
            return [];
        }

        if (!isset($this->cache[$identifier])) {
            $this->cache[$identifier] = $this->loadLogos($identifier);
        }

        return $this->cache[$identifier];
    }

    /**
     * @return array<int, string>
     */
    protected function loadLogos(string $eventIdentifier): array
    {
        $formNode = $this->findOrderForm($eventIdentifier);
        $logos = [];

        foreach ((array)($formNode?->getProperty('ticketLogos') ?? []) as $image) {
            if (!$image instanceof ImageInterface) {
                continue;
            }

            try {
                $logos[] = $this->toDataUri($image);
            } catch (\Throwable $exception) {
                $this->logger->warning(sprintf('ISP.Lanyard: Ticket-Logo nicht lesbar: %s', $exception->getMessage()));
            }
        }

        return array_values(array_filter($logos));
    }

    protected function findOrderForm(string $eventIdentifier): ?NodeInterface
    {
        $site = $this->siteRepository->findDefault() ?? $this->siteRepository->findFirstOnline();

        if ($site === null) {
            return null;
        }

        $dimensions = [];
        $targetDimensions = [];

        foreach (array_keys($this->dimensionPresetSource->getAllPresets()) as $dimensionName) {
            $preset = $this->dimensionPresetSource->getDefaultPreset($dimensionName);
            $dimensions[$dimensionName] = $preset['values'] ?? [];
            $targetDimensions[$dimensionName] = reset($dimensions[$dimensionName]) ?: null;
        }

        $context = $this->contextFactory->create([
            'workspaceName' => 'live',
            'currentSite' => $site,
            'dimensions' => $dimensions,
            'targetDimensions' => array_filter($targetDimensions),
            'invisibleContentShown' => false,
        ]);

        $siteNode = $context->getNode('/sites/' . $site->getNodeName());

        if ($siteNode === null) {
            return null;
        }

        $formNode = (new FlowQuery([$siteNode]))
            ->find(sprintf('[instanceof %s][eventIdentifier = "%s"]', self::NODE_TYPE, addcslashes($eventIdentifier, '"\\')))
            ->get(0);

        return $formNode instanceof NodeInterface ? $formNode : null;
    }

    /**
     * Vorschaubild als PNG: dompdf kann kein WebP, und die Originale
     * wären unnötig groß. SVG bleibt SVG.
     */
    protected function toDataUri(ImageInterface $image): string
    {
        $resource = $image->getResource();

        if ($resource->getMediaType() !== 'image/svg+xml') {
            $thumbnail = $this->thumbnailService->getThumbnail($image, new ThumbnailConfiguration(
                null,
                (int)($this->settings['maximumWidth'] ?? 600),
                null,
                (int)($this->settings['maximumHeight'] ?? 240),
                false,
                false,
                false,
                null,
                'png'
            ));
            $resource = $thumbnail?->getResource() ?? $resource;
        }

        $stream = $resource->getStream();

        if (!is_resource($stream)) {
            return '';
        }

        $content = stream_get_contents($stream);
        fclose($stream);

        return 'data:' . $resource->getMediaType() . ';base64,' . base64_encode((string)$content);
    }
}
