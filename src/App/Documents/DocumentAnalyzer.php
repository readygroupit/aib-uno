<?php

declare(strict_types=1);

namespace App\Documents;

use App\Core\Container;
use App\Model\Document;
use App\Repository\CustomerRepository;
use App\Repository\WorkOrderRepository;
use App\Service\AiService;

/**
 * Legge un file dei Documenti una volta e ne scrive "Cosa contiene" e le
 * parole chiave, cosi' ricerca e assistente lavorano sul database e il
 * Drive si apre solo per prendere il file giusto.
 *
 * - Immagine: ridotta a 1280 px (Imagick, se c'e'; altrimenti cosi' com'e'
 *   fino a 5 MB) e data all'IA.
 * - PDF: il testo (pdftotext, se c'e' sul server); senza testo, la prima
 *   pagina come immagine (Imagick).
 * - Word, Excel, PowerPoint, OpenDocument: il testo dentro il file.
 * - Testo, CSV, JSON: il testo.
 * Altri tipi (video, archivi, file di Illustrator...) non si leggono:
 * restano con nome, cartella e progetto.
 *
 * Non final: le prove lo sostituiscono con uno finto (nessuna chiamata all'IA).
 */
class DocumentAnalyzer
{
    public const MAX_BYTES = 25 * 1024 * 1024;
    private const MAX_TEXT = 12000;
    private const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    public function __construct(private readonly Container $container)
    {
    }

    /** Vero se c'e' l'IA per leggere i file. */
    public function isAvailable(): bool
    {
        return $this->container->get(AiService::class)->isConfigured();
    }

    /** Vero se il tipo di file si sa leggere (gli altri si saltano senza chiamare l'IA). */
    public static function canRead(?string $mime, ?string $name): bool
    {
        return self::kind((string) $mime, (string) $name) !== null;
    }

    /**
     * @param string $file il file sul disco (appena caricato o scaricato dal Drive)
     * @return array{description: string, tags: string}|null null se il file non dice niente di leggibile
     */
    public function analyze(Document $document, string $file): ?array
    {
        $kind = self::kind((string) $document->mimeType, (string) $document->name);
        if ($kind === null || !is_file($file) || filesize($file) === 0) {
            return null;
        }
        $context = $this->context($document);
        $system = "Descrivi i file di un'agenzia di comunicazione italiana (preventivi, bozze, loghi, foto, brief, contratti...), "
            . 'per poterli ritrovare con una ricerca a parole. Sii concreto: che documento e\', di chi, cosa contiene, '
            . 'importi, date e nomi utili se si leggono, testi e marchi visibili. Non inventare quello che non si vede. '
            . 'Parole chiave in italiano, al singolare, comprese quelle che userebbe chi cerca (es. "preventivo", "logo", '
            . '"bozza", "palette", "firmato", "foto prodotto"). Rispondi solo con JSON: {"descrizione": "1-3 frasi", "tag": ["..."]}.';
        $ai = $this->container->get(AiService::class);

        if ($kind === 'image') {
            $image = $this->imageFor($file, (string) $document->mimeType);
            if ($image === null) {
                return null;
            }
            $result = $ai->jsonWithImages($system, $context, [$image], 1200);
        } else {
            $text = $kind === 'pdf' ? $this->pdfText($file) : ($kind === 'office' ? $this->officeText($file) : (string) file_get_contents($file, false, null, 0, self::MAX_TEXT * 2));
            $text = trim((string) preg_replace('/\s+/u', ' ', mb_convert_encoding($text, 'UTF-8', 'UTF-8')));
            if (mb_strlen($text) < 20) {
                // Un PDF fatto di immagini (es. una scansione): si guarda la prima pagina.
                $page = $kind === 'pdf' ? $this->pdfFirstPage($file) : null;
                if ($page === null) {
                    return null;
                }
                $result = $ai->jsonWithImages($system, $context . "\nE' la prima pagina del PDF.", [$page], 1200);
            } else {
                $result = $ai->json($system, $context . "\n\nTesto del file:\n" . mb_substr($text, 0, self::MAX_TEXT), 1200);
            }
        }

        $description = trim((string) ($result['descrizione'] ?? ''));
        $tags = array_slice(array_values(array_unique(array_filter(array_map(static fn ($t) => mb_strtolower(trim((string) $t)), (array) ($result['tag'] ?? []))))), 0, 20);

        return $description === '' && $tags === [] ? null : [
            'description' => mb_substr($description, 0, 2000),
            'tags' => mb_substr(implode(', ', $tags), 0, 500),
        ];
    }

    private static function kind(string $mime, string $name): ?string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return match (true) {
            in_array($mime, self::IMAGE_MIMES, true) || in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true) => 'image',
            str_starts_with($mime, 'image/') && class_exists(\Imagick::class) => 'image',
            $mime === 'application/pdf' || $ext === 'pdf' => 'pdf',
            in_array($ext, ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'], true) => 'office',
            str_starts_with($mime, 'text/') || in_array($ext, ['txt', 'csv', 'md', 'json'], true) => 'text',
            default => null,
        };
    }

    /** Il testo che dice all'IA di chi e' il file e dove sta. */
    private function context(Document $document): string
    {
        $lines = ['File: ' . $document->name];
        $path = $this->container->get(DocumentService::class)->pathOf($document);
        if ($path !== '') {
            $lines[] = 'Cartella: ' . $path;
        }
        $customer = $document->customerId !== null ? $this->container->get(CustomerRepository::class)->find((int) $document->customerId) : null;
        if ($customer !== null) {
            $lines[] = 'Cliente: ' . $customer->displayName() . ($customer->sector ? " ({$customer->sector})" : '');
        }
        $order = $document->workOrderId !== null ? $this->container->get(WorkOrderRepository::class)->find((int) $document->workOrderId) : null;
        if ($order !== null) {
            $lines[] = 'Progetto: ' . $order->title;
        }

        return implode("\n", $lines);
    }

    /** @return array{mime: string, data: string}|null */
    private function imageFor(string $file, string $mime): ?array
    {
        if (class_exists(\Imagick::class)) {
            try {
                $image = new \Imagick($file);
                $image = $image->coalesceImages()->getImage();
                $image->autoOrient();
                if (max($image->getImageWidth(), $image->getImageHeight()) > 1280) {
                    $image->thumbnailImage($image->getImageWidth() >= $image->getImageHeight() ? 1280 : 0, $image->getImageHeight() > $image->getImageWidth() ? 1280 : 0);
                }
                $image->setImageFormat('jpeg');
                $image->setImageCompressionQuality(82);
                $image->stripImage();

                return ['mime' => 'image/jpeg', 'data' => $image->getImageBlob()];
            } catch (\Throwable) {
                // Si prova con il file cosi' com'e'.
            }
        }
        $detected = function_exists('mime_content_type') ? (mime_content_type($file) ?: $mime) : $mime;
        if (!in_array($detected, self::IMAGE_MIMES, true) || filesize($file) > 5 * 1024 * 1024) {
            return null;
        }

        return ['mime' => $detected, 'data' => (string) file_get_contents($file)];
    }

    private function pdfText(string $file): string
    {
        if (!function_exists('shell_exec') || trim((string) shell_exec('command -v pdftotext 2>/dev/null')) === '') {
            return '';
        }

        return (string) shell_exec('pdftotext -l 8 -enc UTF-8 ' . escapeshellarg($file) . ' - 2>/dev/null');
    }

    /** @return array{mime: string, data: string}|null */
    private function pdfFirstPage(string $file): ?array
    {
        if (!class_exists(\Imagick::class)) {
            return null;
        }
        try {
            $image = new \Imagick();
            $image->setResolution(110, 110);
            $image->readImage($file . '[0]');
            $image->setImageBackgroundColor('white');
            $image = $image->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
            $image->setImageFormat('jpeg');
            $image->setImageCompressionQuality(80);

            return ['mime' => 'image/jpeg', 'data' => $image->getImageBlob()];
        } catch (\Throwable) {
            return null;
        }
    }

    /** Il testo dentro un file Office/OpenDocument (sono archivi zip di XML). */
    private function officeText(string $file): string
    {
        if (!class_exists(\ZipArchive::class)) {
            return '';
        }
        $zip = new \ZipArchive();
        if ($zip->open($file) !== true) {
            return '';
        }
        $text = '';
        for ($i = 0; $i < $zip->numFiles && mb_strlen($text) < self::MAX_TEXT; $i++) {
            $entry = (string) $zip->getNameIndex($i);
            if (preg_match('#^(word/document|word/header\d*|xl/sharedStrings|ppt/slides/slide\d+|content)\.xml$#', $entry)) {
                $xml = (string) $zip->getFromIndex($i);
                $text .= ' ' . html_entity_decode(strip_tags(str_replace(['</w:p>', '</a:p>', '</si>', '</text:p>'], "\n", $xml)), ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
        }
        $zip->close();

        return $text;
    }
}
