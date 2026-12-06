<?php
declare(strict_types=1);

use Tapin\ProcessingJob;

require dirname(__DIR__) . '/vendor/autoload.php';

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        throw new RuntimeException('روش ارسال درخواست معتبر نیست.');
    }
    $data = json_decode(file_get_contents('php://input', length: 16384), true, flags: JSON_THROW_ON_ERROR);
    $token = $data['batch'] ?? null;
    $version = $data['version'] ?? null;
    $size = $data['size'] ?? null;
    $manual = $data['manual'] ?? [];
    if (!is_string($token) || !is_int($version) || $version < 0 || !is_int($size) || !is_array($manual)) {
        throw new RuntimeException('درخواست پردازش معتبر نیست.');
    }
    echo json_encode(ProcessingJob::step($token, $version, $size, $manual), JSON_THROW_ON_ERROR);
} catch (RuntimeException | InvalidArgumentException | JsonException $exception) {
    if (http_response_code() === 200) {
        http_response_code(400);
    }
    echo json_encode(['error'=>$exception->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $exception) {
    error_log((string) $exception);
    http_response_code(503);
    echo json_encode(['error'=>'پردازش این مرحله کامل نشد. دوباره تلاش کنید.'], JSON_UNESCAPED_UNICODE);
}
