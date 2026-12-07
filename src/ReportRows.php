<?php
declare(strict_types=1);

namespace Tapin;

final class ReportRows
{
    public const PAGE_SIZE = 100;
    private const PREFIX = 'tapin-report-';
    private const LIFETIME = 3600;

    private array $choices = ['method'=>[], 'status'=>[]];
    private function __construct(private $output, public readonly string $token) {}

    public static function cleanup(): void
    {
        foreach (new \FilesystemIterator(sys_get_temp_dir()) as $entry) {
            if (!$entry->isLink() && $entry->isDir()
                && preg_match('/\A' . self::PREFIX . '[0-9a-f]{48}\z/', $entry->getFilename())
                && $entry->getMTime() < time() - self::LIFETIME) {
                foreach (['rows', 'state.json', 'state-next.json', 'lock', 'summary.json'] as $name) {
                    @unlink($entry->getPathname() . '/' . $name);
                }
                @rmdir($entry->getPathname());
            }
        }
    }

    public static function create(): self
    {
        self::cleanup();
        $token = bin2hex(random_bytes(24));
        $directory = self::directory($token);
        if (!@mkdir($directory, 0700)) {
            throw new \RuntimeException('فضای موقت گزارش در دسترس نیست.');
        }

        $output = @fopen($directory . '/rows', 'xb');
        if ($output === false) {
            @rmdir($directory);
            throw new \RuntimeException('ذخیرهٔ ریز سفارش‌ها ممکن نیست.');
        }
        return new self($output, $token);
    }

    public static function resume(string $token, int $offset, array $choices): self
    {
        $output = @fopen(self::directory($token) . '/rows', 'c+b');
        if ($output === false) {
            throw new \RuntimeException('باز کردن ریز سفارش‌ها ممکن نیست.');
        }

        if (fstat($output)['size'] < $offset || !ftruncate($output, $offset) || fseek($output, $offset) !== 0) {
            fclose($output);
            throw new \RuntimeException('بازیابی ریز سفارش‌ها ممکن نیست.');
        }
        $report = new self($output, $token);
        $report->choices = array_map(static fn (array $values): array => array_fill_keys($values, true), $choices);
        return $report;
    }

    public function offset(): int
    {
        if (!fflush($this->output) || ($offset = ftell($this->output)) === false) {
            throw new \RuntimeException('ذخیرهٔ مرحلهٔ گزارش ممکن نیست.');
        }
        return $offset;
    }

    public function append(array $row): void
    {
        foreach (['method', 'status'] as $field) {
            $value = Values::label($row[$field]);
            if ($value !== '') {
                $this->choices[$field][$value] = true;
            }
        }

        $line = json_encode($row, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        if (@fwrite($this->output, $line) !== strlen($line)) {
            throw new \RuntimeException('فضای موقت برای ذخیرهٔ ریز سفارش‌ها کافی نیست.');
        }
    }

    public function finish(): array
    {
        fclose($this->output);
        return array_map(static function (array $choices): array {
            $values = array_map('strval', array_keys($choices));
            sort($values, SORT_STRING);
            return $values;
        }, $this->choices);
    }

    public function discard(): void
    {
        if (is_resource($this->output)) {
            fclose($this->output);
        }
        $directory = self::directory($this->token);
        @unlink($directory . '/rows');
        @unlink($directory . '/summary.json');
        @rmdir($directory);
    }

    public static function saveSummary(string $token, array $totals, bool $complete): void
    {
        $path = self::directory($token);
        $json = json_encode(compact('totals', 'complete'), JSON_THROW_ON_ERROR);
        if (@file_put_contents($path . '/summary.json', $json, LOCK_EX) !== strlen($json)) {
            throw new \RuntimeException('ذخیرهٔ خلاصهٔ مالی ممکن نیست.');
        }
    }

    public static function summary(string $token): array
    {
        $path = self::directory($token);
        $file = @fopen($path . '/summary.json', 'rb');
        if ($file === false) {
            throw new \RuntimeException('خلاصهٔ مالی در دسترس نیست. گزارش را دوباره محاسبه کنید.');
        }
        try {
            if (!flock($file, LOCK_SH) || ($json = stream_get_contents($file)) === false) {
                throw new \RuntimeException('خواندن خلاصهٔ مالی ممکن نیست.');
            }
            @touch($path);
            return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } finally {
            fclose($file);
        }
    }

    public static function page(string $token, int $page, string $barcode, array $filters): array
    {
        $offset = ($page - 1) * self::PAGE_SIZE;
        $matches = 0;
        $rows = [];
        foreach (self::filtered($token, $barcode, $filters) as $row) {
            if ($matches >= $offset && count($rows) < self::PAGE_SIZE) {
                $rows[] = $row;
            }
            $matches++;
        }

        return compact('rows', 'matches');
    }

    public static function filtered(string $token, string $barcode, array $filters): \Generator
    {
        $barcode = Values::asciiDigits(trim($barcode));
        foreach (self::all($token) as $row) {
            if (($barcode === '' || str_contains(Values::asciiDigits($row['barcode']), $barcode))
                && self::matches($row, $filters)) {
                yield $row;
            }
        }
    }

    public static function all(string $token): \Generator
    {
        $directory = self::directory($token);
        $input = @fopen($directory . '/rows', 'rb');
        if ($input === false) {
            throw new \RuntimeException('ریز گزارش دیگر در دسترس نیست. گزارش را دوباره محاسبه کنید.');
        }
        @touch($directory);

        try {
            while (($line = fgets($input)) !== false) {
                yield json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
            if (!feof($input)) {
                throw new \RuntimeException('خواندن ریز گزارش کامل نشد.');
            }
        } finally {
            fclose($input);
        }
    }

    private static function matches(array $row, array $filters): bool
    {
        foreach ($filters as $filter) {
            $field = $filter['field'] ?? '';
            $value = $filter['value'] ?? null;
            if ($field === 'method' || $field === 'status') {
                if (Values::label($row[$field]) !== $value) {
                    return false;
                }
                continue;
            }

            $date = Values::jalaliDateKey($row['date']);
            if ($date === null || !is_int($value) || !match ($field) {
                'before' => $date < $value,
                'after' => $date > $value,
                'on' => $date === $value,
                default => false,
            }) {
                return false;
            }
        }

        return true;
    }

    public static function directory(string $token): string
    {
        if (!preg_match('/\A[0-9a-f]{48}\z/', $token)) {
            throw new \RuntimeException('شناسهٔ گزارش معتبر نیست.');
        }
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . self::PREFIX . $token;
    }
}
