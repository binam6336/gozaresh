<?php
declare(strict_types=1);

use Tapin\Reconciliation;
use Tapin\Workbook;
use Tapin\StagedUpload;

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function rial(?int $amount): string
{
    if ($amount === null) {
        return '—';
    }
    $text = (string) $amount;
    return preg_replace('/\B(?=(\d{3})+(?!\d))/', '٬', $text) . ' ریال';
}

$manualLabels = ['expense'=>'هزینه دستی', 'positive'=>'مثبت دستی', 'subscription'=>'حق اشتراک'];
$manual = array_fill_keys(array_keys($manualLabels), '0');
$error = null;
$result = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['batch'])) {
        ini_set('display_errors', '0');
        header('Content-Type: text/plain; charset=utf-8');
        $bufferLevel = ob_get_level();
        ob_start();
        $reserve = str_repeat(' ', 262144);
        register_shutdown_function(static function () use (&$reserve, $bufferLevel): void {
            $reserve = '';
            $fatal = error_get_last();
            if ($fatal === null || !in_array($fatal['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                return;
            }
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            $message = $fatal['message'];
            echo str_contains($message, 'Allowed memory size') || str_contains($message, 'Maximum execution time')
                ? 'پردازش به محدودیت حافظه یا زمان سرور رسید. گزارش را در بازه‌های کوچک‌تر دریافت کنید.'
                : 'پردازش گزارش در سرور متوقف شد. دوباره تلاش کنید.';
        });
        if (function_exists('set_time_limit')) {
            set_time_limit(120);
        }
    }

    try {
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            throw new RuntimeException('پوشهٔ وابستگی‌های پروژه موجود نیست. نسخهٔ کامل پروژه را از GitHub دریافت کنید.');
        }
        require $autoload;
        foreach ($manual as $key => $default) {
            $input = $_POST[$key] ?? $default;
            if (!is_string($input)) {
                throw new InvalidArgumentException('ورودی مبلغ دستی نامعتبر است.');
            }
            $manual[$key] = $input;
        }
        $book = new Workbook();
        if (isset($_POST['batch'])) {
            $batch = is_string($_POST['batch']) ? $_POST['batch'] : '';
            $directory = StagedUpload::claim($batch);
            $ordersPath = $directory . '/orders';
            $chargesPath = $directory . '/charges';
        } else {
            $ordersPath = Workbook::upload($_FILES['orders'] ?? null);
            $chargesPath = Workbook::upload($_FILES['charges'] ?? null);
        }
        $orders = $book->rows($ordersPath, true);
        $charges = $book->rows($chargesPath, false);
        $result = (new Reconciliation())->calculate($orders, $charges, $manual);
    } catch (RuntimeException | InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log((string) $exception);
        $error = 'پردازش فایل‌ها کامل نشد. ساختار فایل و تنظیمات PHP را بررسی کنید.';
    }
}
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>مغایرت‌گیری کیف پول تاپین</title>
  <link rel="stylesheet" href="style.css">
  <script src="filter.js" defer></script>
  <script src="upload.js" defer></script>
</head>
<body>
<main>
  <header><span class="brand">گزارش مالی</span><h1>مغایرت‌گیری کیف پول تاپین</h1></header>
  <form method="post" enctype="multipart/form-data" class="panel" id="reconciliation-form">
    <div class="grid uploads">
      <label>گزارش سفارشات<input name="orders" type="file" accept=".xls,.xlsx" required></label>
      <label>گزارش شارژ پنل<input name="charges" type="file" accept=".xls,.xlsx" required></label>
    </div>
    <p class="hint">فرمت XLS یا XLSX، حداکثر ۱۵۰ مگابایت برای هر فایل</p>
    <div class="grid">
      <?php foreach ($manualLabels as $key => $label): ?>
        <label><?= h($label) ?> <small>ریال</small>
          <input name="<?= h($key) ?>" inputmode="numeric" dir="ltr" value="<?= h($manual[$key]) ?>">
        </label>
      <?php endforeach; ?>
    </div>
    <button type="submit">محاسبه</button>
    <p id="upload-status" role="status" hidden></p>
    <progress id="upload-progress" max="1" value="0" aria-label="پیشرفت آپلود" hidden></progress>
    <p id="upload-error" class="alert" role="alert" hidden></p>
  </form>

  <div id="reconciliation-result">
  <?php if ($error !== null): ?><p role="alert" class="alert"><?= h($error) ?></p><?php endif; ?>
  <?php if ($result !== null): $totals = $result['totals']; ?>
    <section class="balance" aria-labelledby="balance-label">
      <h2 id="balance-label">ماندهٔ محاسبه‌شدهٔ کیف پول</h2>
      <?php if ($result['balance'] === null): ?>
        <p>مانده قابل محاسبه نیست. خطاهای داده را در پایین صفحه بررسی کنید.</p>
      <?php else: ?>
        <strong><bdi><?= h(rial($result['balance'])) ?></bdi></strong>
      <?php endif; ?>
    </section>
    <section class="panel">
      <h2><?= $result['errors'] === [] ? 'خلاصه مالی' : 'خلاصهٔ ردیف‌های قابل محاسبه' ?></h2>
      <dl class="grid summary">
        <?php foreach ([
            'مجموع مبالغ مثبت'=>$result['credit'], 'مجموع کسورات'=>$result['debit'],
            'شارژهای کیف پول'=>$totals['recharge'], 'کسورات سفارش‌ها'=>$totals['deduction'] + $totals['unused'],
            'تسویه کالا'=>$totals['goods'], 'تسویه بسته‌بندی'=>$totals['packaging'],
            'برگشت هزینه'=>$totals['refund'], 'هزینه دستی'=>$totals['expense'],
            'مثبت دستی'=>$totals['positive'], 'حق اشتراک'=>$totals['subscription'],
        ] as $label => $amount): ?>
          <div><dt><?= h($label) ?></dt><dd><bdi><?= h(rial($amount)) ?></bdi></dd></div>
        <?php endforeach; ?>
      </dl>
      <p class="hint"><?= h($result['count']) ?> سفارش، <?= count($result['details']) ?> بارکددار، <?= count($result['skipped']) ?> بدون بارکد، <?= h($result['chargeCount']) ?> ردیف شارژ</p>
    </section>

    <?php foreach (['errors'=>'خطاهای داده', 'warnings'=>'هشدارهای محاسباتی'] as $key => $label): ?>
      <?php if ($result[$key] !== []): ?>
        <details class="panel" <?= $key === 'errors' ? 'open' : '' ?>>
          <summary><?= h($label) ?> (<?= count($result[$key]) ?>)</summary>
          <ul><?php foreach ($result[$key] as $message): ?><li><?= h($message) ?></li><?php endforeach; ?></ul>
        </details>
      <?php endif; ?>
    <?php endforeach; ?>

    <section class="panel">
      <h2>ریز سفارش‌های بارکددار</h2>
      <div id="order-filters" hidden>
        <label class="barcode-filter">جست‌وجوی بارکد<input type="search" dir="ltr" id="barcode-filter"></label>
        <div id="filter-rules"></div>
        <div class="filter-actions">
          <button type="button" id="add-filter">افزودن شرط</button>
          <button type="button" id="clear-filters">پاک کردن فیلترها</button>
          <span id="filter-count" role="status"></span>
        </div>
      </div>
      <template id="filter-rule">
        <div class="filter-rule">
          <label>معیار
            <select class="filter-field">
              <option value="method">روش پرداخت</option>
              <option value="status">وضعیت</option>
              <option value="before">قبل از تاریخ</option>
              <option value="after">بعد از تاریخ</option>
              <option value="on">در تاریخ</option>
            </select>
          </label>
          <label>مقدار <select class="filter-value"></select></label>
          <label hidden>تاریخ شمسی <input class="filter-date" dir="ltr" placeholder="۱۴۰۵/۰۲/۱۵" autocomplete="off"></label>
          <button type="button" class="remove-filter">حذف شرط</button>
        </div>
      </template>
      <div class="scroll" tabindex="0" aria-label="جدول ریز سفارش‌ها">
        <table>
          <thead><tr>
            <?php foreach (['ردیف Excel', 'بارکد', 'تاریخ ثبت', 'روش پرداخت', 'وضعیت', 'مبلغ T', 'هزینه ارسال', 'کارمزد تاپین',
                'مبلغ کالا', 'تخفیف', 'پیش‌پرداخت', 'بسته‌بندی', 'کسورات', 'مبالغ مثبت', 'اثر خالص', 'رویدادها و قانون مالی'] as $label): ?>
              <th scope="col"><?= h($label) ?></th>
            <?php endforeach; ?>
          </tr></thead>
          <tbody id="order-rows">
          <?php foreach ($result['details'] as $order): ?>
            <tr data-barcode="<?= h($order['barcode']) ?>"
                data-method="<?= h(\Tapin\Values::label($order['method'])) ?>"
                data-status="<?= h(\Tapin\Values::label($order['status'])) ?>"
                data-date="<?= h(\Tapin\Values::jalaliDateKey($order['date'])) ?>">
              <td><?= h($order['row']) ?></td><td dir="ltr"><?= h($order['barcode']) ?></td>
              <td dir="ltr"><?= h($order['date']) ?></td><td><?= h($order['method']) ?></td><td><?= h($order['status']) ?></td>
              <?php foreach (['T', 'S', 'tapin', 'goods', 'U', 'W', 'packaging'] as $key): ?>
                <td><bdi><?= h(rial($order['metrics'][$key] ?? null)) ?></bdi></td>
              <?php endforeach; ?>
              <?php foreach (['debit','credit','net'] as $key): ?>
                <td><bdi><?= h(rial($order['errors'] === [] ? $order[$key] : null)) ?></bdi></td>
              <?php endforeach; ?>
              <td class="events">
                <?php if ($order['errors'] !== []): ?>
                  <?= h(implode('، ', $order['errors'])) ?>
                <?php elseif ($order['events'] === []): ?>
                  <?= h($order['note'] ?? 'رویداد مالی ندارد.') ?>
                <?php else: ?>
                  <ul><?php foreach ($order['events'] as $event): ?>
                    <li><?= h($event['reason']) ?> <bdi><?= h(rial($event['direction'] * $event['amount'])) ?></bdi></li>
                  <?php endforeach; ?></ul>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>

    <details class="panel">
      <summary>سفارش‌های کنارگذاشته‌شدهٔ بدون بارکد (<?= count($result['skipped']) ?>)</summary>
      <?php if ($result['skipped'] !== []): ?>
        <div class="scroll"><table>
          <thead><tr><th>ردیف Excel</th><th>تاریخ</th><th>روش پرداخت</th><th>وضعیت</th></tr></thead>
          <tbody><?php foreach ($result['skipped'] as $order): ?>
            <tr><td><?= h($order['row']) ?></td><td dir="ltr"><?= h($order['date']) ?></td>
              <td><?= h($order['method']) ?></td><td><?= h($order['status']) ?></td></tr>
          <?php endforeach; ?></tbody>
        </table></div>
      <?php endif; ?>
    </details>
  <?php endif; ?>
  </div>
</main>
</body>
</html>
