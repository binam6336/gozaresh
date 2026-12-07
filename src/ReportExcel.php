<?php
declare(strict_types=1);

namespace Tapin;

final class ReportExcel
{
    private const SHEET = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const PACKAGE = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const HEADERS = [
        'ردیف Excel', 'بارکد', 'تاریخ ثبت', 'روش پرداخت', 'وضعیت',
        'مبلغ کسرشده (ریال)', 'هزینه ارسال (ریال)', 'کارمزد تاپین (ریال)', 'مبلغ خالص کالا (ریال)',
        'تخفیف (ریال)', 'پیش‌پرداخت (ریال)', 'بسته‌بندی (ریال)', 'کسورات (ریال)',
        'مبالغ مثبت (ریال)', 'اثر خالص (ریال)', 'رویدادها و مبالغ (ریال)', 'خطاها', 'هشدارها',
    ];

    public static function write(iterable $orders, string $output): void
    {
        self::writeWorkbook(self::detailRows($orders), self::HEADERS, 'ریز سفارش‌ها', 'R', $output);
    }

    public static function writeSummary(array $summary, string $output): void
    {
        $totals = $summary['totals'];
        if (!isset($totals['postalReceivable'], $totals['settledCod'], $totals['settledFree'])) {
            throw new \RuntimeException('برای دریافت خلاصهٔ جدید، گزارش را دوباره محاسبه کنید.');
        }
        $rows = [
            ['کل شارژ انجام‌شده', $totals['recharge']],
            ['شارژ واریزی نقدی', $totals['positive']],
            ['سایر هزینه‌ها', $totals['expense']],
            ['کل هزینهٔ کسرشده بابت بارکدها', Values::add($totals['deduction'], $totals['unused'])],
            ['کل هزینهٔ بسته‌بندی ثبت‌شده', $totals['registeredPackaging']],
            ['هزینهٔ بسته‌بندی تسویه‌شده', $totals['packaging']],
            ['کل بستانکاری از پست', $totals['postalReceivable']],
            ['کل مبلغ تسویه‌شده COD', $totals['settledCod']],
            ['کل مبلغ تسویه‌شده ارسال رایگان', $totals['settledFree']],
            ['کل مبلغ تسویه‌شده', Values::add($totals['settledCod'], $totals['settledFree'])],
        ];
        if (!$summary['complete']) {
            $rows[] = ['گزارش دارای خطای داده است. مبالغ بر اساس ردیف‌های قابل محاسبه‌اند.', null];
        }
        self::writeWorkbook($rows, ['شرح', 'مبلغ به ریال'], 'خلاصه مالی', 'B', $output);
    }

    private static function writeWorkbook(
        iterable $rows, array $headers, string $title, string $lastColumn, string $output,
    ): void {
        $sheetFile = tempnam(sys_get_temp_dir(), 'tapin-export-');
        if ($sheetFile === false) {
            throw new \RuntimeException('فضای موقت خروجی اکسل در دسترس نیست.');
        }

        try {
            self::writeSheet($rows, $headers, $lastColumn, $sheetFile);
            self::archive($sheetFile, $output, $title);
        } finally {
            @unlink($sheetFile);
        }
    }

    private static function writeSheet(iterable $rows, array $headers, string $lastColumn, string $path): void
    {
        $xml = new \XMLWriter();
        if (!$xml->openUri($path)) {
            throw new \RuntimeException('ساخت کاربرگ اکسل ممکن نیست.');
        }

        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElementNS(null, 'worksheet', self::SHEET);
        $xml->startElement('sheetViews');
        $xml->startElement('sheetView');
        $xml->writeAttribute('workbookViewId', '0');
        $xml->writeAttribute('rightToLeft', '1');
        $xml->startElement('pane');
        foreach (['ySplit'=>'1', 'topLeftCell'=>'A2', 'activePane'=>'bottomLeft', 'state'=>'frozen'] as $name => $value) {
            $xml->writeAttribute($name, $value);
        }
        $xml->endElement();
        $xml->endElement();
        $xml->endElement();

        if ($lastColumn === 'B') {
            $xml->startElement('cols');
            foreach ([1 => 68, 2 => 22] as $column => $width) {
                $xml->startElement('col');
                $xml->writeAttribute('min', (string) $column);
                $xml->writeAttribute('max', (string) $column);
                $xml->writeAttribute('width', (string) $width);
                $xml->writeAttribute('customWidth', '1');
                $xml->endElement();
            }
            $xml->endElement();
        }
        $xml->startElement('sheetData');
        $row = 1;
        self::writeRow($xml, $row, $headers);
        foreach ($rows as $values) {
            self::writeRow($xml, ++$row, $values);
        }
        $xml->endElement();
        $xml->startElement('autoFilter');
        $xml->writeAttribute('ref', 'A1:' . $lastColumn . $row);
        $xml->endElement();
        if (!$xml->endDocument() || $xml->flush() === -1) {
            throw new \RuntimeException('نوشتن کاربرگ اکسل کامل نشد.');
        }
    }

    private static function detailRows(iterable $orders): \Generator
    {
        foreach ($orders as $order) {
            $values = [$order['row'], $order['barcode'], $order['date'], $order['method'], $order['status']];
            foreach (['T', 'S', 'tapin', 'goods', 'U', 'W', 'packaging'] as $key) {
                $values[] = $order['metrics'][$key] ?? null;
            }
            $errors = $order['errors'];
            foreach (['debit', 'credit', 'net'] as $key) {
                $values[] = $errors === [] ? $order[$key] : null;
            }
            $events = array_map(static fn (array $event): string =>
                $event['reason'] . ' (' . ($event['direction'] * $event['amount']) . ')', $order['events']);
            $values[] = $events === [] ? ($order['note'] ?? '') : implode("\n", $events);
            $values[] = implode("\n", $errors);
            $values[] = implode("\n", $order['warnings']);
            yield $values;
        }
    }

    private static function writeRow(\XMLWriter $xml, int $row, array $values): void
    {
        $xml->startElement('row');
        $xml->writeAttribute('r', (string) $row);
        foreach ($values as $column => $value) {
            if ($value === null) {
                continue;
            }
            $xml->startElement('c');
            $xml->writeAttribute('r', chr(65 + $column) . $row);
            if (is_int($value)) {
                $xml->writeElement('v', (string) $value);
            } else {
                $xml->writeAttribute('t', 'inlineStr');
                $xml->startElement('is');
                $xml->startElement('t');
                $xml->writeAttribute('xml:space', 'preserve');
                $xml->text(preg_replace('/[^\x{0009}\x{000A}\x{000D}\x{0020}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '');
                $xml->endElement();
                $xml->endElement();
            }
            $xml->endElement();
        }
        if (!$xml->endElement()) {
            throw new \RuntimeException('نوشتن ردیف اکسل ممکن نیست.');
        }
    }

    private static function archive(string $sheet, string $output, string $title): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($output, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('ساخت فایل اکسل ممکن نیست.');
        }

        $entries = [
            '[Content_Types].xml' =>
                '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '</Types>',
            '_rels/.rels' => '<Relationships xmlns="' . self::PACKAGE . '"><Relationship Id="rId1" Type="'
                . self::REL . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<workbook xmlns="' . self::SHEET . '" xmlns:r="' . self::REL . '">'
                . '<bookViews><workbookView/></bookViews><sheets><sheet name="' . $title . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="' . self::PACKAGE . '"><Relationship Id="rId1" Type="'
                . self::REL . '/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
        ];

        $added = true;
        foreach ($entries as $name => $contents) {
            $added = $zip->addFromString($name, '<?xml version="1.0" encoding="UTF-8"?>' . $contents) && $added;
        }
        $added = $zip->addFile($sheet, 'xl/worksheets/sheet1.xml') && $added;
        if (!$zip->close() || !$added) {
            throw new \RuntimeException('ذخیرهٔ فایل اکسل کامل نشد.');
        }
    }
}
