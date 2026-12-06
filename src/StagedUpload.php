<?php
declare(strict_types=1);

namespace Tapin;

final class StagedUpload
{
    private const PREFIX = 'tapin-batch-';
    private const MAX_SIZE = 150 * 1024 * 1024;
    private const CHUNK_SIZE = 2 * 1024 * 1024;
    private const LIFETIME = 3600;

    public static function begin(array $sizes): string
    {
        foreach ($sizes as $size) {
            if ($size < 1 || $size > self::MAX_SIZE) {
                throw new \RuntimeException('اندازهٔ هر فایل باید بین ۱ بایت و ۱۵۰ مگابایت باشد.');
            }
        }

        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . self::PREFIX;
        foreach (new \FilesystemIterator(sys_get_temp_dir()) as $entry) {
            if ($entry->isLink() || !$entry->isDir()
                || !preg_match('/\A' . self::PREFIX . '[0-9a-f]{48}(?:-processing)?\z/', $entry->getFilename())
                || $entry->getMTime() >= time() - self::LIFETIME) {
                continue;
            }
            self::remove($entry->getPathname());
        }

        $token = bin2hex(random_bytes(24));
        $directory = $root . $token;
        if (!@mkdir($directory, 0700)) {
            throw new \RuntimeException('فضای موقت آپلود در دسترس نیست.');
        }

        if (@file_put_contents($directory . '/sizes.json', json_encode($sizes, JSON_THROW_ON_ERROR)) === false) {
            self::remove($directory);
            throw new \RuntimeException('ذخیرهٔ اطلاعات آپلود ممکن نیست.');
        }
        return $token;
    }

    public static function append(string $token, string $file, int $offset, array $chunk): void
    {
        if (!in_array($file, ['orders', 'charges'], true)) {
            throw new \RuntimeException('نوع گزارش معتبر نیست.');
        }
        $directory = self::directory($token);
        $sizes = self::sizes($directory);
        $source = Workbook::upload($chunk);
        $length = filesize($source);
        $expected = $sizes[$file];

        if ($length === false || $length < 1 || $length > self::CHUNK_SIZE
            || $offset < 0 || $offset + $length > $expected) {
            throw new \RuntimeException('اندازه یا ترتیب قطعهٔ فایل معتبر نیست.');
        }
        $target = @fopen($directory . '/' . $file, 'c+b');
        if ($target === false) {
            throw new \RuntimeException('نوشتن فایل موقت ممکن نیست.');
        }
        try {
            if (!flock($target, LOCK_EX) || fseek($target, 0, SEEK_END) !== 0 || ftell($target) !== $offset) {
                throw new \RuntimeException('ترتیب قطعه‌ها به هم خورده است. آپلود را دوباره شروع کنید.');
            }
            $input = @fopen($source, 'rb');
            if ($input === false) {
                throw new \RuntimeException('خواندن قطعهٔ آپلودشده ممکن نیست.');
            }
            try {
                if (@stream_copy_to_stream($input, $target) !== $length || !fflush($target)) {
                    @ftruncate($target, $offset);
                    throw new \RuntimeException('ذخیرهٔ قطعه کامل نشد. فضای موقت سرور را بررسی کنید.');
                }
            } finally {
                fclose($input);
            }
            @touch($directory);
        } finally {
            fclose($target);
        }
    }

    public static function claim(string $token, bool $retain = false): string
    {
        $directory = self::directory($token);
        $claimed = $directory . '-processing';
        if ($retain && is_dir($claimed)) {
            @touch($claimed);
            return $claimed;
        }
        $sizes = self::sizes($directory);
        foreach ($sizes as $file => $size) {
            if (@filesize($directory . '/' . $file) !== $size) {
                throw new \RuntimeException('هر دو گزارش باید به‌طور کامل آپلود شوند.');
            }
        }

        if (!@rename($directory, $claimed)) {
            throw new \RuntimeException('فایل‌های موقت در دسترس نیستند یا درخواست قبلاً پردازش شده است.');
        }
        @touch($claimed);
        if (!$retain) {
            register_shutdown_function(static fn () => self::remove($claimed));
        }
        return $claimed;
    }

    public static function finish(string $token): void
    {
        self::remove(self::directory($token) . '-processing');
    }

    public static function discard(string $token): void
    {
        self::remove(self::directory($token));
    }

    private static function directory(string $token): string
    {
        if (!preg_match('/\A[0-9a-f]{48}\z/', $token)) {
            throw new \RuntimeException('شناسهٔ آپلود معتبر نیست.');
        }
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . self::PREFIX . $token;
    }

    private static function sizes(string $directory): array
    {
        $manifest = @file_get_contents($directory . '/sizes.json');
        if ($manifest === false) {
            throw new \RuntimeException('آپلود موقت پیدا نشد. فایل‌ها را دوباره ارسال کنید.');
        }
        return json_decode($manifest, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function remove(string $directory): void
    {
        foreach (['orders', 'charges'] as $file) {
            foreach (['', '-compact', '-base', '-active'] as $suffix) {
                @unlink($directory . '/' . $file . $suffix);
            }
            foreach (glob($directory . '/' . $file . '-part-*.xml') ?: [] as $part) {
                @unlink($part);
            }
        }
        @unlink($directory . '/sizes.json');
        @rmdir($directory);
    }
}
