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
            $sheet = self::firstSheet($zip)['member'] ?? null;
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

    private static function firstSheet(\ZipArchive $zip): ?array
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
            $name = $sheets->evaluate('string((//*[local-name()="sheets"]/*[local-name()="sheet"])[1]/@name)');
            return preg_match('~\Axl/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_.-]+\.xml\z~', $member)
                ? ['member'=>$member, 'sheet'=>$name] : null;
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

    public const ROWS_PER_PART = 5000;

    public static function prepareParts(string $path, array $columns, int $lastRow): ?array
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return null;
        }
        try {
            $first = self::firstSheet($zip);
            $stat = $first === null ? false : $zip->statName($first['member']);
            if ($stat === false || $stat['size'] <= 4 * 1024 * 1024) {
                return null;
            }
        } finally {
            $zip->close();
        }

        $last = 1;
        $header = '';
        $part = -1;
        $writer = null;
        $namespace = '';
        foreach (self::selectedRows('zip://' . realpath($path) . '#' . $first['member'], $columns, $lastRow) as [$row, $xml, $namespace]) {
            if ($row === 1) {
                $header = $xml;
                continue;
            }
            $last = max($last, $row);
            if ($xml === '') {
                continue;
            }
            $number = intdiv($row - 2, self::ROWS_PER_PART);
            if ($number !== $part) {
                if ($writer !== null) {
                    self::finishSheet($writer);
                }
                $part = $number;
                $writer = self::openSheet($path . '-part-' . $part . '.xml', $namespace);
                $writer->writeRaw($header);
            }
            if (!$writer->writeRaw($xml)) {
                throw new \RuntimeException('نوشتن قطعهٔ کاربرگ ممکن نیست.');
            }
        }
        if ($writer !== null) {
            self::finishSheet($writer);
        }
        if ($header === '') {
            throw new \RuntimeException('ردیف عنوان کاربرگ خالی است.');
        }
        $empty = self::openSheet($path . '-part-empty.xml', $namespace);
        $empty->writeRaw($header);
        self::finishSheet($empty);

        $base = $path . '-base';
        if (!@copy($path, $base) || $zip->open($base) !== true) {
            throw new \RuntimeException('آماده‌سازی قالب کاربرگ ممکن نیست.');
        }
        $deleted = $zip->deleteName($first['member']);
        if (!$zip->close() || !$deleted) {
            throw new \RuntimeException('ذخیرهٔ قالب کاربرگ ممکن نیست.');
        }
        return $first + ['path'=>$path, 'base'=>$base, 'last'=>$last];
    }

    public static function partFile(array $source, int $row): string
    {
        $part = intdiv($row - 2, self::ROWS_PER_PART);
        $stem = $source['path'] . '-part-';
        $xml = $stem . $part . '.xml';
        $copy = $source['path'] . '-active';
        $zip = new \ZipArchive();
        if (!@copy($source['base'], $copy) || $zip->open($copy) !== true) {
            throw new \RuntimeException('آماده‌سازی قطعهٔ کاربرگ ممکن نیست.');
        }
        $added = $zip->addFile(is_file($xml) ? $xml : $stem . 'empty.xml', $source['member']);
        if (!$zip->close() || !$added) {
            throw new \RuntimeException('ذخیرهٔ قطعهٔ کاربرگ ممکن نیست.');
        }
        return $copy;
    }

    private static function openSheet(string $target, string $namespace): \XMLWriter
    {
        $writer = new \XMLWriter();
        if (!$writer->openUri($target)) {
            throw new \RuntimeException('نوشتن کاربرگ موقت ممکن نیست.');
        }
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElementNS(null, 'worksheet', $namespace);
        $writer->startElement('sheetData');
        return $writer;
    }

    private static function finishSheet(\XMLWriter $writer): void
    {
        if (!$writer->endDocument() || $writer->flush() === -1) {
            throw new \RuntimeException('ذخیرهٔ کاربرگ موقت کامل نشد.');
        }
    }

    private static function copySelectedCells(string $source, string $target, array $columns, int $lastRow): void
    {
        $writer = null;
        foreach (self::selectedRows($source, $columns, $lastRow) as [, $xml, $namespace]) {
            $writer ??= self::openSheet($target, $namespace);
            if ($xml !== '' && !$writer->writeRaw($xml)) {
                throw new \RuntimeException('نوشتن کاربرگ موقت ممکن نیست.');
            }
        }
        if ($writer === null) {
            throw new \RuntimeException('کاربرگ فاقد ردیف داده است.');
        }
        self::finishSheet($writer);
    }

    private static function selectedRows(string $source, array $columns, int $lastRow): \Generator
    {
        $reader = new \XMLReader();
        $previousErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            if (!$reader->open($source, null, LIBXML_NONET)) {
                throw new \RuntimeException('خواندن جریانی کاربرگ بزرگ ممکن نیست.');
            }
            $namespace = null;
            $previousRow = 0;
            while ($reader->read()) {
                if ($reader->nodeType === \XMLReader::DOC_TYPE) {
                    throw new \RuntimeException('ساختار XML کاربرگ معتبر نیست.');
                }
                if ($reader->nodeType !== \XMLReader::ELEMENT) {
                    continue;
                }
                if ($reader->localName === 'worksheet' && $reader->depth === 0) {
                    $namespace = $reader->namespaceURI;
                }
                if ($namespace === null || $reader->localName !== 'row' || $reader->depth !== 2) {
                    continue;
                }

                $number = (int) $reader->getAttribute('r');
                if ($number <= $previousRow || $number > $lastRow) {
                    throw new \RuntimeException('شمارهٔ ردیف کاربرگ معتبر نیست یا از سقف ۱۰۰٬۰۰۰ ردیف گذشته است.');
                }
                $previousRow = $number;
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
                yield [$number, $row->hasChildNodes() ? $doc->saveXML($row) : '', $namespace];
            }

            if ($namespace === null || libxml_get_last_error() !== false) {
                throw new \RuntimeException('ساختار کاربرگ بزرگ معتبر نیست.');
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }
    }
}
