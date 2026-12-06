<?php
declare(strict_types=1);

use Tapin\StagedUpload;

require dirname(__DIR__) . '/vendor/autoload.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        throw new RuntimeException('روش ارسال درخواست معتبر نیست.');
    }
    $integer = static function (string $field): int {
        $value = filter_var($_POST[$field] ?? null, FILTER_VALIDATE_INT);
        if (!is_int($value)) {
            throw new RuntimeException('اندازه یا ترتیب فایل معتبر نیست.');
        }
        return $value;
    };
    $token = is_string($_POST['batch'] ?? null) ? $_POST['batch'] : '';
    $result = ['ok' => true];
    switch ($_POST['action'] ?? '') {
        case 'begin':
            $result['batch'] = StagedUpload::begin([
                'orders' => $integer('orders_size'),
                'charges' => $integer('charges_size'),
            ]);
            break;
        case 'append':
            $file = is_string($_POST['file'] ?? null) ? $_POST['file'] : '';
            StagedUpload::append($token, $file, $integer('offset'), $_FILES['chunk'] ?? []);
            break;
        case 'discard':
            StagedUpload::discard($token);
            break;
        default:
            throw new RuntimeException('درخواست آپلود معتبر نیست.');
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (RuntimeException $exception) {
    if (http_response_code() === 200) {
        http_response_code(400);
    }
    echo json_encode(['error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    error_log((string) $exception);
    http_response_code(503);
    echo json_encode(['error' => 'آپلود موقت در دسترس نیست. دوباره تلاش کنید.'], JSON_UNESCAPED_UNICODE);
}
