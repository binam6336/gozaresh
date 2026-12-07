<?php
declare(strict_types=1);

namespace Tapin;

final class ProcessingJob
{
    private const MAX_BATCH = 5000;

    public static function step(string $token, int $version, int $size, array $manual): array
    {
        $path = ReportRows::directory($token);
        if (!is_dir($path) && $version === 0) {
            ReportRows::cleanup();
            @mkdir($path, 0700);
        }
        $lock = @fopen($path . '/lock', 'c+b');
        if ($lock === false) {
            throw new \RuntimeException('پردازش موقت پیدا نشد. گزارش‌ها را دوباره آپلود کنید.');
        }

        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return ['version'=>$version, 'stage'=>'busy'];
            }

            $state = self::load($path);
            if ($state === null) {
                if ($version !== 0) {
                    throw new \RuntimeException('مرحلهٔ پردازش پیدا نشد. گزارش‌ها را دوباره آپلود کنید.');
                }
                $result = (new Reconciliation())->calculate([], [], $manual);
                $state = [
                    'version'=>0, 'stage'=>'prepareOrders', 'next'=>2, 'processed'=>0,
                    'workbooks'=>[], 'offset'=>0, 'choices'=>['method'=>[], 'status'=>[]],
                    'result'=>$result + ['warningsCount'=>0, 'errorsCount'=>0, 'skippedCount'=>0],
                    'chargeRows'=>0,
                ];
            }
            if ($state['version'] !== $version || $state['stage'] === 'done') {
                return self::progress($state);
            }

            if (!isset($state['result']['totals']['postalReceivable'])) {
                throw new \RuntimeException('قواعد گزارش به‌روزرسانی شده‌اند. لطفاً گزارش‌ها را دوباره آپلود کنید.');
            }

            $sourcePath = StagedUpload::claim($token, retain: true);
            $book = new Workbook();
            switch ($state['stage']) {
                case 'prepareOrders':
                case 'prepareCharges':
                    $orders = $state['stage'] === 'prepareOrders';
                    $file = $orders ? 'orders' : 'charges';
                    $source = $book->prepare($sourcePath . '/' . $file, $orders, staged: true);
                    if ($source['path'] !== $sourcePath . '/' . $file) {
                        $target = $sourcePath . '/' . $file . '-compact';
                        if (!@rename($source['path'], $target)) {
                            @unlink($source['path']);
                            throw new \RuntimeException('ذخیرهٔ کاربرگ آماده‌شده ممکن نیست.');
                        }
                        $source['path'] = $target;
                    }
                    $state['workbooks'][$file] = $source;
                    $state['stage'] = $orders ? 'prepareCharges' : 'orders';
                    break;

                case 'orders':
                case 'charges':
                    $orders = $state['stage'] === 'orders';
                    $source = $state['workbooks'][$state['stage']];
                    $first = $state['next'];
                    $last = min($source['last'], $first + max(1, min($size, self::MAX_BATCH)) - 1);
                    if (isset($source['base'])) {
                        $partEnd = (intdiv($first - 2, CompactXlsx::ROWS_PER_PART) + 1) * CompactXlsx::ROWS_PER_PART + 1;
                        $last = min($last, $partEnd);
                        $source['path'] = CompactXlsx::partFile($source, $first);
                    }
                    $rows = $book->readPrepared($source, $orders, $first, $last, allowEmpty: true);
                    $report = ReportRows::resume($token, $state['offset'], $state['choices']);
                    $calculator = new Reconciliation();
                    if ($orders) {
                        $batch = $calculator->calculate($rows, [], [], $report->append(...));
                    } else {
                        $observed = (static function () use ($rows, &$state): \Generator {
                            foreach ($rows as $key => $row) {
                                $state['chargeRows']++;
                                yield $key => $row;
                            }
                        })();
                        $batch = $calculator->calculate([], $observed, []);
                    }
                    self::merge($state['result'], $batch);
                    $state['offset'] = $report->offset();
                    $state['choices'] = $report->finish();
                    $state['processed'] += max(0, $last - $first + 1);
                    $state['next'] = $last + 1;
                    if ($last >= $source['last']) {
                        if (($orders && $state['result']['count'] === 0) || (!$orders && $state['chargeRows'] === 0)) {
                            throw new \RuntimeException('یکی از کاربرگ‌ها فقط عنوان دارد و فاقد ردیف داده است.');
                        }
                        $state['stage'] = $orders ? 'charges' : 'done';
                        $state['next'] = 2;
                    }
                    break;
            }

            $state['version']++;
            self::save($path, $state);
            if ($state['stage'] === 'done') {
                StagedUpload::finish($token);
            }
            return self::progress($state);
        } finally {
            fclose($lock);
        }
    }

    public static function completed(string $token): array
    {
        $path = ReportRows::directory($token);
        $state = self::load($path);
        if (($state['stage'] ?? null) !== 'done') {
            throw new \RuntimeException('محاسبهٔ گزارش هنوز کامل نشده است.');
        }
        @touch($path);
        StagedUpload::finish($token);
        return [$state['result'], $state['choices']];
    }

    private static function merge(array &$result, array $batch): void
    {
        foreach (['count', 'chargeCount', 'credit', 'debit'] as $key) {
            $result[$key] = Values::add($result[$key], $batch[$key]);
        }
        foreach ($batch['totals'] as $key => $amount) {
            $result['totals'][$key] = Values::add($result['totals'][$key], $amount);
        }
        foreach (['warnings', 'errors', 'skipped'] as $key) {
            $result[$key . 'Count'] += count($batch[$key]);
        }
        foreach (['details', 'warnings', 'errors', 'skipped'] as $key) {
            $result[$key] = array_slice([...$result[$key], ...$batch[$key]], 0, ReportRows::PAGE_SIZE);
        }
        $result['balance'] = $result['errorsCount'] > 0 ? null : Values::add($result['credit'], -$result['debit']);
    }

    private static function progress(array $state): array
    {
        $total = 0;
        foreach ($state['workbooks'] as $workbook) {
            $total += $workbook['last'] - 1;
        }
        return array_intersect_key($state, array_flip(['version', 'stage', 'processed'])) + ['total'=>$total];
    }

    private static function load(string $directory): ?array
    {
        $json = @file_get_contents($directory . '/state.json');
        return $json === false ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function save(string $directory, array $state): void
    {
        $encoded = json_encode($state, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $next = $directory . '/state-next.json';
        if (@file_put_contents($next, $encoded) !== strlen($encoded) || !@rename($next, $directory . '/state.json')) {
            throw new \RuntimeException('ثبت مرحلهٔ پردازش کامل نشد. فضای موقت سرور را بررسی کنید.');
        }
        @touch($directory);
    }
}
