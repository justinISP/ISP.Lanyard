<?php
declare(strict_types=1);

namespace ISP\Lanyard\ViewHelpers;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Package\PackageManager;
use Neos\FluidAdaptor\Core\ViewHelper\AbstractViewHelper;

/**
 * Lokaler Pfad einer Datei aus einem Package, für Bilder im PDF.
 *
 * Anders als lanyard:dataUri steht das Bild dann nicht im HTML,
 * sondern dompdf lädt es einmal – wichtig für Bilder, die auf jeder
 * Seite stehen, z. B. ein Logo auf jedem Ticket. Für Mails taugt es
 * nicht, dort bleibt lanyard:dataUri.
 *
 *   {namespace lanyard=ISP\Lanyard\ViewHelpers}
 *   <img src="{lanyard:filePath(path: 'resource://ISP.KegelWM/Public/Images/logo.png')}" />
 */
class FilePathViewHelper extends AbstractViewHelper
{
    /**
     * @var bool
     */
    protected $escapeOutput = false;

    #[Flow\Inject]
    protected PackageManager $packageManager;

    public function initializeArguments(): void
    {
        $this->registerArgument('path', 'string', 'resource://Paket/… oder absoluter Pfad', true);
    }

    public function render(): string
    {
        $path = (string)$this->arguments['path'];

        if (preg_match('#^resource://([^/]+)/(.+)$#', $path, $matches) === 1) {
            if (!$this->packageManager->isPackageAvailable($matches[1])) {
                return '';
            }

            $path = $this->packageManager->getPackage($matches[1])->getResourcesPath() . $matches[2];
        }

        return is_file($path) ? $path : '';
    }
}
