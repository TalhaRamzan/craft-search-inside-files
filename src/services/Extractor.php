<?php

namespace talharamzan\searchinsidefiles\services;

use craft\base\Component;
use craft\helpers\App;
use Normalizer;
use RuntimeException;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Symfony\Component\Process\Process;
use Throwable;
use XMLReader;
use ZipArchive;

/**
 * Gets the text out of a file.
 */
class Extractor extends Component
{
    public const EXTENSIONS = ['pdf', 'docx'];

    /** Text after this many bytes is ignored */
    private const MAX_TEXT_BYTES = 5_000_000;
    /** A Word file that unpacks to more than this is not a normal document */
    private const MAX_UNPACKED_BYTES = 200_000_000;

    public function extract(string $path, string $extension): string
    {
        $text = match (strtolower($extension)) {
            'pdf' => $this->pdf($path),
            'docx' => $this->docx($path),
            default => throw new RuntimeException("$extension files are not supported."),
        };

        $text = mb_strcut(mb_scrub($text, 'UTF-8'), 0, self::MAX_TEXT_BYTES);
        // PDFs often store "fi" and Arabic letter shapes as special characters nobody types
        $text = Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text;
        // Postgres rejects null bytes. Soft hyphens and invisible direction marks split words.
        $text = preg_replace('/[\0\x{AD}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $text);
        $text = preg_replace('/[^\S\n]+/u', ' ', $text);
        $text = preg_replace('/ ?\n\s*/u', "\n", $text);

        return trim($text);
    }

    private function pdf(string $path): string
    {
        $binary = App::env('SEARCH_INSIDE_FILES_PDFTOTEXT');
        if ($binary) {
            $process = new Process([$binary, '-enc', 'UTF-8', '-q', $path, '-']);
            $process->setTimeout(120);
            $process->run();
            if (!$process->isSuccessful()) {
                throw new RuntimeException('pdftotext could not read this file: ' . (trim($process->getErrorOutput()) ?: 'no details given'));
            }
            return $process->getOutput();
        }

        $config = new Config();
        $config->setRetainImageContent(false);
        $config->setIgnoreEncryption(false);

        try {
            return (new Parser([], $config))->parseFile($path)->getText();
        } catch (Throwable $e) {
            if (stripos($e->getMessage(), 'secured') !== false) {
                throw new RuntimeException('The PDF is encrypted or password-protected.', 0, $e);
            }
            throw new RuntimeException('The PDF could not be read: ' . $e->getMessage(), 0, $e);
        }
    }

    private function docx(string $path): string
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('This is not a valid Word file, or it is password-protected.');
        }

        $parts = [];
        $unpacked = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (preg_match('~^word/(document|header|footer|footnotes|endnotes)\d*\.xml$~', $stat['name'])) {
                $parts[] = $stat['name'];
                $unpacked += $stat['size'];
            }
        }
        $zip->close();

        if (!$parts) {
            throw new RuntimeException('This is not a valid Word file.');
        }
        if ($unpacked > self::MAX_UNPACKED_BYTES) {
            throw new RuntimeException('The Word file unpacks to more than 200 MB.');
        }

        // The body first, since the start of the text matters most
        usort($parts, fn($a, $b) => (int)str_contains($b, 'document') <=> (int)str_contains($a, 'document'));

        $text = '';
        foreach ($parts as $part) {
            $text .= $this->wordXml("zip://$path#$part") . "\n";
            if (strlen($text) > self::MAX_TEXT_BYTES) {
                break;
            }
        }

        return $text;
    }

    private function wordXml(string $uri): string
    {
        $previous = libxml_use_internal_errors(true);
        $reader = new XMLReader();
        try {
            if (!$reader->open($uri, null, LIBXML_NONET | LIBXML_COMPACT)) {
                throw new RuntimeException('The Word file is damaged.');
            }
            $text = '';
            $more = $reader->read();
            while ($more) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    throw new RuntimeException('The Word file has an unexpected structure.');
                }
                if ($reader->nodeType === XMLReader::ELEMENT) {
                    // Text boxes are stored twice, the second time for old versions of Word
                    if ($reader->localName === 'Fallback') {
                        $more = $reader->next();
                        continue;
                    }
                    if (str_contains($reader->namespaceURI, 'wordprocessingml')) {
                        $text .= match ($reader->localName) {
                            't' => $reader->readString(),
                            'tab' => ' ',
                            'br', 'cr' => "\n",
                            'noBreakHyphen' => '-',
                            default => '',
                        };
                    }
                } elseif ($reader->nodeType === XMLReader::END_ELEMENT && in_array($reader->localName, ['p', 'tc'], true)) {
                    $text .= "\n";
                }
                if (strlen($text) > self::MAX_TEXT_BYTES) {
                    break;
                }
                $more = $reader->read();
            }
            if (!$more && libxml_get_last_error()) {
                throw new RuntimeException('The Word file is damaged.');
            }
            return $text;
        } finally {
            @$reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
