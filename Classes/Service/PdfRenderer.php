<?php
declare(strict_types=1);

namespace ISP\Lanyard\Service;

use Dompdf\Dompdf;
use Dompdf\Options;
use Neos\Flow\Annotations as Flow;
use Neos\Utility\Files;

/**
 * HTML zu PDF mit dompdf, für Tickets und Rechnungen.
 *
 * dompdf kann kein Flexbox und kein Grid und lädt nichts aus dem Netz.
 * Bilder und Schriften gehören als data-URI ins Template (ViewHelper
 * lanyard:dataUri) oder liegen unter dem Wurzelverzeichnis der
 * Installation.
 */
#[Flow\Scope('singleton')]
class PdfRenderer
{
    /**
     * @param array<string, mixed> $settings paper, orientation, defaultFont
     */
    public function render(string $html, array $settings = []): string
    {
        $fontDirectory = FLOW_PATH_DATA . 'Temporary/Lanyard/Fonts/';
        Files::createDirectoryRecursively($fontDirectory);

        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setChroot([FLOW_PATH_ROOT]);
        $options->setFontDir($fontDirectory);
        $options->setFontCache($fontDirectory);
        $options->setTempDir($fontDirectory);
        $options->setDefaultFont((string)($settings['defaultFont'] ?? 'DejaVu Sans'));
        $options->setDpi(96);
        // Nur die verwendeten Zeichen einbetten: ohne das trägt jedes PDF
        // die ganze Schrift mit (Rechnung 250 KB statt rund 40 KB)
        $options->setIsFontSubsettingEnabled(true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper((string)($settings['paper'] ?? 'A4'), (string)($settings['orientation'] ?? 'portrait'));
        $dompdf->render();

        return (string)$dompdf->output();
    }
}
