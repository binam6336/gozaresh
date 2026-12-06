<?php
declare(strict_types=1);

namespace Tapin;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

final class Workbook
{
    public const MAX_ROWS = 100000;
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
        $source = $this->prepare($path, $orders);
        try {
            yield from $this->readPrepared($source, $orders);
        } finally {
            if ($source['path'] !== $path) {
                @unlink($source['path']);
            }
        }
    }

    public function prepare(string $path, bool $orders, bool $staged = false): array
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        $signature = @file_get_contents($path, false, null, 0, 8);
        if ($signature === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"
            && $limit > 0 && filesize($path) > $limit - memory_get_usage(true)) {
            throw new \RuntimeException('حافظهٔ PHP برای باز کردن این فایل XLS کافی نیست. گزارش را به XLSX تبدیل کنید یا بازهٔ کوچک‌تری بگیرید.');
        }

        $compact = null;
        try {
            $type = IOFactory::identify($path, [IOFactory::READER_XLS, IOFactory::READER_XLSX]);
            $columns = array_keys($orders ? self::ORDER_HEADERS : self::CHARGE_HEADERS);
            if ($type === IOFactory::READER_XLSX) {
                $columns = $orders ? [...$columns, 'F'] : $columns;
                if ($staged && ($parts = CompactXlsx::prepareParts($path, $columns, self::MAX_ROWS + 1)) !== null) {
                    return $parts + ['type'=>$type];
                }
                $compact = CompactXlsx::prepare($path, $columns, self::MAX_ROWS + 1);
            }
            $info = IOFactory::createReader($type)->listWorksheetInfo($compact ?? $path);
            $last = $info[0]['totalRows'] ?? 0;
            if ($last < 1) {
                throw new \RuntimeException('فایل فاقد کاربرگِ دارای داده است.');
            }
            if ($last > self::MAX_ROWS + 1) {
                throw new \RuntimeException('کاربرگ اول بیش از ۱۰۰٬۰۰۰ ردیف داده دارد.');
            }
            return ['path'=>$compact ?? $path, 'type'=>$type, 'sheet'=>$info[0]['worksheetName'], 'last'=>$last];
        } catch (\Throwable $exception) {
            if ($compact !== null) {
                @unlink($compact);
            }
            if ($exception instanceof \PhpOffice\PhpSpreadsheet\Exception) {
                throw new \RuntimeException('خواندن فایل Excel ممکن نیست. فایل XLS یا XLSX سالم انتخاب کنید.', 0, $exception);
            }
            throw $exception;
        }
    }

    public function readPrepared(
        array $source, bool $orders, int $start = 2, ?int $end = null, bool $allowEmpty = false,
    ): \Generator {
        $path = $source['path'];
        $last = min($source['last'], $end ?? $source['last']);
        $headers = $orders ? self::ORDER_HEADERS : self::CHARGE_HEADERS;
        $reader = IOFactory::createReader($source['type']);
        $reader->setReadEmptyCells(false);
        $reader->setLoadSheetsOnly($source['sheet']);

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
        for ($first = $start; $first <= $last || ($first === 2 && $start === 2); $first += $batchSize) {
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
        if (!$found && !$allowEmpty) {
            throw new \RuntimeException('کاربرگ فقط عنوان دارد و فاقد ردیف داده است.');
        }
    }
}
