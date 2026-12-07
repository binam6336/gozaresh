<?php
declare(strict_types=1);

use Tapin\ReportExcel;
use Tapin\ReportRows;

require dirname(__DIR__) . '/vendor/autoload.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

$path = null;
try {
    $token = is_string($_POST['report'] ?? null) ? $_POST['report'] : '';
    $path = tempnam(sys_get_temp_dir(), 'tapin-download-');
    if ($path === false) {
        throw new RuntimeException('فضای موقت خروجی اکسل در دسترس نیست.');
    }
    if (($_POST['format'] ?? '') === 'summary') {
        ReportExcel::writeSummary(ReportRows::summary($token), $path);
        $filename = 'tapin-financial-summary.xlsx';
    } elseif (($_POST['format'] ?? '') === 'filtered') {
        $barcode = $_POST['barcode'] ?? '';
        $encodedFilters = $_POST['filters'] ?? '';
        if (!is_string($barcode) || !is_string($encodedFilters)) {
            throw new RuntimeException('فیلترهای خروجی اکسل معتبر نیستند.');
        }
        try {
            $filters = json_decode($encodedFilters, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('فیلترهای خروجی اکسل معتبر نیستند.');
        }
        if (!is_array($filters)) {
            throw new RuntimeException('فیلترهای خروجی اکسل معتبر نیستند.');
        }
        ReportExcel::write(ReportRows::filtered($token, $barcode, $filters), $path);
        $filename = 'tapin-filtered-orders.xlsx';
    } else {
        ReportExcel::write(ReportRows::all($token), $path);
        $filename = 'tapin-order-details.xlsx';
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
} catch (RuntimeException $exception) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo $exception->getMessage();
} catch (Throwable $exception) {
    error_log((string) $exception);
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'خروجی اکسل آماده نشد. دوباره تلاش کنید.';
} finally {
    if (is_string($path)) {
        @unlink($path);
    }
}
