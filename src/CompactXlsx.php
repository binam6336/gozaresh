<?php
declare(strict_types=1);

namespace Tapin;

final class CompactXlsx
{
    private const STREAM_THRESHOLD = 32 * 1024 * 1024;

    public static function prepare(string $path, array $columns, int $lastRow): ?string
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return null;
        }
        try {
            $sheet = self::firstSheet($zip);
            $stat = $sheet !== null ? $zip->statName($sheet) : false;
            if ($stat === false || $stat['size'] <= self::STREAM_THRESHOLD) {
                return null;
            }
        } finally {
            $zip->close();
        }

        $xml = tempnam(sys_get_temp_dir(), 'tapin-sheet-');
        $copy = tempnam(sys_get_temp_dir(), 'tapin-xlsx-');
        if ($xml === false || $copy === false) {
            if ($xml !== false) @unlink($xml);
            if ($copy !== false) @unlink($copy);
            throw new \RuntimeException('فضای موقت کاربرگ بزرگ در دسترس نیست.');
        }

        try {
            self::copySelectedCells('zip://' . realpath($path) . '#' . $sheet, $xml, $columns, $lastRow);
            if (!@copy($path, $copy) || $zip->open($copy) !== true) {
                throw new \RuntimeException('آماده‌سازی نسخهٔ موقت فایل اکسل ممکن نیست.');
            }
            $added = $zip->addFile($xml, $sheet);
            if (!$zip->close() || !$added) {
                throw new \RuntimeException('ذخیرهٔ کاربرگ موقت ممکن نیست.');
            }
            return $copy;
        } catch (\Throwable $exception) {
            @unlink($copy);
            throw $exception;
        } finally {
            @unlink($xml);
        }
    }

    private static function firstSheet(\ZipArchive $zip): ?string
    {
        $book = self::metadata($zip, 'xl/workbook.xml');
        $rels = self::metadata($zip, 'xl/_rels/workbook.xml.rels');
        if ($book === null || $rels === null) {
            return null;
        }

        $sheets = new \DOMXPath($book);
        $id = $sheets->evaluate('string((//*[local-name()="sheets"]/*[local-name()="sheet"])[1]/@*[local-name()="id"])');
        foreach ($rels->documentElement->childNodes as $relation) {
            if ($id === '' || !($relation instanceof \DOMElement) || $relation->getAttribute('Id') !== $id) {
                continue;
            }
            $target = $relation->getAttribute('Target');
            $member = str_starts_with($target, '/') ? substr($target, 1) : 'xl/' . $target;
            return preg_match('~\Axl/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_.-]+\.xml\z~', $member) ? $member : null;
        }
        return null;
    }

    private static function metadata(\ZipArchive $zip, string $member): ?\DOMDocument
    {
        $stat = $zip->statName($member);
        if ($stat === false || $stat['size'] === 0 || $stat['size'] > 1024 * 1024) {
            return null;
        }
        $text = $zip->getFromName($member);
        $doc = new \DOMDocument();
        return is_string($text) && @$doc->loadXML($text, LIBXML_NONET) && $doc->doctype === null ? $doc : null;
    }

    private static function copySelectedCells(string $source, string $target, array $columns, int $lastRow): void
    {
        $reader = new \XMLReader();
        $writer = new \XMLWriter();
        $previousErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            if (!$reader->open($source, null, LIBXML_NONET) || !$writer->openUri($target)) {
                throw new \RuntimeException('خواندن جریانی کاربرگ بزرگ ممکن نیست.');
            }
            $writer->startDocument('1.0', 'UTF-8');
            $started = false;
            while ($reader->read()) {
                if ($reader->nodeType === \XMLReader::DOC_TYPE) {
                    throw new \RuntimeException('ساختار XML کاربرگ معتبر نیست.');
                }
                if ($reader->nodeType !== \XMLReader::ELEMENT) {
                    continue;
                }
                if ($reader->localName === 'worksheet' && $reader->depth === 0) {
                    $writer->startElementNS(null, 'worksheet', $reader->namespaceURI);
                    $writer->startElement('sheetData');
                    $started = true;
                }
                if (!$started || $reader->localName !== 'row' || $reader->depth !== 2) {
                    continue;
                }

                $rowNumber = (int) $reader->getAttribute('r');
                if ($rowNumber > $lastRow) {
                    throw new \RuntimeException('کاربرگ اول بیش از ۵۰٬۰۰۰ ردیف داده دارد.');
                }
                $doc = new \DOMDocument();
                if (!$doc->loadXML($reader->readOuterXml(), LIBXML_NONET)) {
                    throw new \RuntimeException('خواندن یکی از ردیف‌های کاربرگ ممکن نیست.');
                }
                $row = $doc->documentElement;
                for ($child = $row->firstChild; $child !== null; $child = $next) {
                    $next = $child->nextSibling;
                    if (!$child instanceof \DOMElement || $child->localName !== 'c'
                        || !preg_match('/\A([A-Z]+)[0-9]+\z/', $child->getAttribute('r'), $coordinate)
                        || !in_array($coordinate[1], $columns, true)) {
                        $row->removeChild($child);
                    }
                }
                if ($row->hasChildNodes() && !$writer->writeRaw($doc->saveXML($row))) {
                    throw new \RuntimeException('نوشتن کاربرگ موقت ممکن نیست.');
                }
            }

            if (!$started || libxml_get_last_error() !== false) {
                throw new \RuntimeException('ساختار کاربرگ بزرگ معتبر نیست.');
            }
            if (!$writer->endDocument() || $writer->flush() === -1) {
                throw new \RuntimeException('ذخیرهٔ کاربرگ موقت کامل نشد.');
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }
    }
}
