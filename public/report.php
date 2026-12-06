<?php
declare(strict_types=1);

use Tapin\ReportRows;
use Tapin\Values;
use Tapin\Workbook;

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/views/format.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        throw new RuntimeException('روش ارسال درخواست معتبر نیست.');
    }
    $data = json_decode(file_get_contents('php://input', length: 65536), true, flags: JSON_THROW_ON_ERROR);
    $token = $data['report'] ?? null;
    $page = $data['page'] ?? null;
    $barcode = $data['barcode'] ?? '';
    $filters = $data['filters'] ?? [];
    if (!is_string($token) || !is_int($page) || $page < 1 || $page > (int) ceil(Workbook::MAX_ROWS / ReportRows::PAGE_SIZE)
        || !is_string($barcode) || !is_array($filters)) {
        throw new RuntimeException('درخواست فیلتر معتبر نیست.');
    }
    $result = ReportRows::page($token, $page, Values::asciiDigits(trim($barcode)), $filters);
    $reportPage = $result['rows'];
    ob_start();
    require dirname(__DIR__) . '/views/order-rows.php';
    $html = ob_get_clean();
    echo json_encode(['html'=>$html, 'matches'=>$result['matches'], 'pageSize'=>ReportRows::PAGE_SIZE], JSON_THROW_ON_ERROR);
} catch (RuntimeException | JsonException $exception) {
    if (http_response_code() === 200) {
        http_response_code(400);
    }
    echo json_encode(['error'=>$exception->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
}
