<?php
declare(strict_types=1);

namespace Tapin;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

final class Workbook
{
    private const ORDER_HEADERS = [
        'E'=>['تاریخ ثبت'], 'H'=>['بارکد', 'بارکد پستی'], 'I'=>['روش پرداخت'],
        'R'=>['مبلغ کالا، خدمات و حق ثبت'], 'S'=>['هزینه ارسال'],
        'T'=>['مبلغ کسر شده از اعتبار پنل'], 'U'=>['تخفیف'], 'V'=>['مبلغ نهایی فاکتور'],
        'W'=>['مبلغ پیش پرداخت'], 'X'=>['وضعیت'],
    ];
    private const CHARGE_HEADERS = ['D'=>['مبلغ', 'مبلغ شارژ', 'مبلغ (ریال)']];

    public static function upload(?array $upload): string
    {
        if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'] ?? '')) {
            throw new \RuntimeException('فایل دریافت نشد یا اندازهٔ آن از حد مجاز بیشتر است.');
        }
        if (($upload['size'] ?? 0) <= 0 || $upload['size'] > 150 * 1024 * 1024) {
            throw new \RuntimeException('اندازهٔ فایل باید بین ۱ بایت و ۱۵۰ مگابایت باشد.');
        }
        return $upload['tmp_name'];
    }

    public function rows(string $path, bool $orders): \Generator
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        $signature = @file_get_contents($path, false, null, 0, 8);
        if ($signature === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"
            && $limit > 0 && filesize($path) > $limit - memory_get_usage(true)) {
            throw new \RuntimeException('حافظهٔ PHP برای باز کردن این فایل XLS کافی نیست. گزارش را به XLSX تبدیل کنید یا بازهٔ کوچک‌تری بگیرید.');
        }

        try {
            $type = IOFactory::identify($path, [IOFactory::READER_XLS, IOFactory::READER_XLSX]);
        } catch (\PhpOffice\PhpSpreadsheet\Exception $exception) {
            throw new \RuntimeException('خواندن فایل Excel ممکن نیست. فایل XLS یا XLSX سالم انتخاب کنید.', 0, $exception);
        }
        $columns = array_keys($orders ? self::ORDER_HEADERS : self::CHARGE_HEADERS);
        $compact = $type === IOFactory::READER_XLSX
            ? CompactXlsx::prepare($path, $orders ? [...$columns, 'F'] : $columns, 50001)
            : null;
        try {
            yield from $this->readRows($compact ?? $path, $type, $orders);
        } finally {
            if ($compact !== null) {
                @unlink($compact);
            }
        }
    }

    private function readRows(string $path, string $type, bool $orders): \Generator
    {
        try {
            $reader = IOFactory::createReader($type);
            $info = $reader->listWorksheetInfo($path);
            if ($info === [] || $info[0]['totalRows'] < 1) {
                throw new \RuntimeException('فایل فاقد کاربرگِ دارای داده است.');
            }
            $last = $info[0]['totalRows'];
            if ($last > 50001) {
                throw new \RuntimeException('کاربرگ اول بیش از ۵۰٬۰۰۰ ردیف داده دارد.');
            }
            $headers = $orders ? self::ORDER_HEADERS : self::CHARGE_HEADERS;
            $reader->setReadEmptyCells(false);
            $reader->setLoadSheetsOnly($info[0]['worksheetName']);
        } catch (\PhpOffice\PhpSpreadsheet\Exception $exception) {
            throw new \RuntimeException('خواندن فایل Excel ممکن نیست. فایل XLS یا XLSX سالم انتخاب کنید.', 0, $exception);
        }

        $columns = array_keys($headers);
        $filter = new class($orders ? [...$columns, 'F'] : $columns) implements IReadFilter {
            public int $first = 2;
            public int $last = 1;

            public function __construct(private array $columns) {}

            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return ($row === 1 || ($row >= $this->first && $row <= $this->last))
                    && in_array($columnAddress, $this->columns, true);
            }
        };
        $reader->setReadFilter($filter);
        $found = false;
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        $batchSize = ($limit < 0 || $limit >= 384 * 1024 * 1024) && filesize($path) <= 64 * 1024 * 1024
            ? 17000
            : 8000;
        for ($first = 2; $first <= $last || $first === 2; $first += $batchSize) {
            $filter->first = $first;
            $filter->last = min($last, $first + $batchSize - 1);
            try {
                $book = $reader->load($path);
            } catch (\PhpOffice\PhpSpreadsheet\Exception $exception) {
                throw new \RuntimeException('خواندن فایل Excel ممکن نیست. فایل XLS یا XLSX سالم انتخاب کنید.', 0, $exception);
            }

            try {
                $sheet = $book->getSheet(0);
                if ($first === 2) {
                    foreach ($headers as $column => $labels) {
                        if ($orders && $column === 'E') {
                            continue;
                        }
                        $header = Values::label($sheet->getCell($column . '1')->getValue());
                        if (!in_array($header, $labels, true)) {
                            $report = $orders ? 'گزارش سفارشات' : 'گزارش شارژ پنل';
                            $expected = implode('» یا «', $labels);
                            $actual = $header === '' ? 'خالی' : "«{$header}»";
                            throw new \RuntimeException("در {$report}، عنوان ستون {$column} در ردیف ۱ {$actual} است. عنوان مورد انتظار «{$expected}» است.");
                        }
                    }
                }

                for ($row = $first; $row <= $filter->last; $row++) {
                    $data = [];
                    foreach ($columns as $column) {
                        $address = $column . $row;
                        $value = null;
                        if ($sheet->cellExists($address)) {
                            $cell = $sheet->getCell($address);
                            $value = $cell->getValue();
                            if ($cell->getDataType() !== DataType::TYPE_FORMULA && $value !== null
                                && ($column === 'H' || $column === 'E')) {
                                $value = $cell->getFormattedValue();
                            }
                        }
                        $data[$column] = $value;
                    }
                    $id = $orders && $sheet->cellExists('F' . $row) ? $sheet->getCell('F' . $row)->getValue() : null;
                    if (($id === null || $id === '') && array_filter($data, static fn ($value) => $value !== null && $value !== '') === []) {
                        continue;
                    }
                    $found = true;
                    yield $row => $data;
                }
            } finally {
                $book->disconnectWorksheets();
                unset($book, $sheet);
            }
        }
        if (!$found) {
            throw new \RuntimeException('کاربرگ فقط عنوان دارد و فاقد ردیف داده است.');
        }
    }
}
