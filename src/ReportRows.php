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

    public static function create(): self
    {
        foreach (new \FilesystemIterator(sys_get_temp_dir()) as $entry) {
            if (!$entry->isLink() && $entry->isDir()
                && preg_match('/\A' . self::PREFIX . '[0-9a-f]{48}\z/', $entry->getFilename())
                && $entry->getMTime() < time() - self::LIFETIME) {
                @unlink($entry->getPathname() . '/rows');
                @rmdir($entry->getPathname());
            }
        }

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
        @rmdir($directory);
    }

    public static function page(string $token, int $page, string $barcode, array $filters): array
    {
        $directory = self::directory($token);
        $input = @fopen($directory . '/rows', 'rb');
        if ($input === false) {
            throw new \RuntimeException('ریز گزارش دیگر در دسترس نیست. گزارش را دوباره محاسبه کنید.');
        }
        @touch($directory);

        $offset = ($page - 1) * self::PAGE_SIZE;
        $matches = 0;
        $rows = [];
        try {
            while (($line = fgets($input)) !== false) {
                $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (($barcode !== '' && !str_contains(Values::asciiDigits($row['barcode']), $barcode))
                    || !self::matches($row, $filters)) {
                    continue;
                }
                if ($matches >= $offset && count($rows) < self::PAGE_SIZE) {
                    $rows[] = $row;
                }
                $matches++;
            }
        } finally {
            fclose($input);
        }

        return compact('rows', 'matches');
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

    private static function directory(string $token): string
    {
        if (!preg_match('/\A[0-9a-f]{48}\z/', $token)) {
            throw new \RuntimeException('شناسهٔ گزارش معتبر نیست.');
        }
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . self::PREFIX . $token;
    }
}
