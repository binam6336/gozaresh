<?php
declare(strict_types=1);

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tapin\OrderRules;
use Tapin\Reconciliation;
use Tapin\Values;
use Tapin\Workbook;

require dirname(__DIR__) . '/vendor/autoload.php';

$checks = $failures = 0;
function check(string $label, mixed $input, mixed $expected, mixed $actual): void
{
    global $checks, $failures;
    $checks++;
    $pass = $actual === $expected;
    $failures += (int) !$pass;
    echo json_encode([$pass ? 'PASS' : 'FAIL', $label, 'input'=>$input, 'expected'=>$expected, 'actual'=>$actual],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
}

function throws(callable $run): bool
{
    try {
        $run();
        return false;
    } catch (RuntimeException | InvalidArgumentException) {
        return true;
    }
}

function order(string $method, string $status, int $prepaid = 0, array $changes = []): array
{
    return $changes + [
        'E'=>'1405-09-11', 'H'=>'00123', 'I'=>$method, 'R'=>450000, 'S'=>100000,
        'T'=>-150000, 'U'=>3000, 'V'=>630000, 'W'=>$prepaid, 'X'=>$status,
    ];
}

$normal = 'آماده به ارسال';
$settled = 'تسویه مدیر مالی';
$returned = 'برگشتی';
$cod = 'پرداخت در محل';
$free = 'ارسال رایگان';
$postpaid = 'پس کرایه';
$online = 'آنلاین';
$fixture = [
    [$online, $normal, 0, [0,150000,['deduction']]],
    [$online, $returned, 0, [0,150000,['deduction']]],
    [$online, $settled, 0, [0,150000,['deduction']]],
    [$postpaid, $normal, 0, [0,0,[]]],
    [$postpaid, $returned, 0, [0,150000,['deduction']]],
    [$postpaid, $settled, 0, [47000,0,['packaging']]],
    [$free, $normal, 0, [0,150000,['deduction']]],
    [$free, 'تسویه  مدیر مالی', 0, [480000,150000,['deduction','goods','packaging']]],
    [$cod, $normal, 0, [0,150000,['deduction']]],
    [$cod, $normal, 900, [0,0,[]]],
    [$cod, $settled, 0, [627000,150000,['deduction','refund','goods','packaging']]],
    [$cod, $settled, 900, [477000,0,['goods','packaging']]],
    [$cod, $returned, 0, [0,150000,['deduction']]],
    [$cod, $returned, 900, [0,150000,['deduction']]],
    [$cod, 'پیش‌برگشتی', 900, [0,150000,['deduction']]],
];
foreach ([$online, $postpaid, $free, $cod] as $method) {
    $fixture[] = [$method, 'استفاده نشده', 900, [0,38500,['unused']]];
    $fixture[] = [$method, 'عودتی', 900, [0,0,[]]];
}
$reconciliation = new Reconciliation();
foreach ($fixture as [$method, $status, $prepaid, $expected]) {
    $input = order($method, $status, $prepaid);
    $report = $reconciliation->calculate([2=>$input], [], []);
    $result = $report['details'][0];
    check('قانون سفارش', $input, $expected, [$result['credit'], $result['debit'], array_column($result['events'], 'type')]);
}

$panelOnline = 'پرداخت آنلاین (با اعتبار پنل)';
$orders = [
    2=>order($panelOnline, $normal, 0, ['T'=>-1618980, 'S'=>1514480, 'R'=>7571500, 'V'=>9118980]),
    20=>order($panelOnline, $settled, 0, ['T'=>-520300, 'S'=>520300, 'R'=>400000, 'V'=>920300]),
];
$report = $reconciliation->calculate($orders, [], []);
check('عنوان آنلاین در خروجی تاپین', $orders, [[], 2139280, 0, -2139280, [0, 0]],
    [$report['errors'], $report['debit'], $report['credit'], $report['balance'],
        array_column(array_column($report['details'], 'metrics'), 'packaging')]);

foreach (['تایید مدیر مالی', 'تأیید مدیر مالی', 'قبول شد', 'استان توزیع', 'توزیع شد', 'مراجعه اول', 'مراجعه دوم', 'نامه‌رسان',
    'باجه معطل', 'عدم قبول ( مبدا)', 'عدم قبول (مبدا)', 'عدم قبول (مبدأ)',
] as $status) {
    $input = order($free, $status);
    $report = $reconciliation->calculate([2=>$input], [], []);
    check('شناخت وضعیت بدون تسویه', $input, [[], -150000, ['deduction']],
        [$report['errors'], $report['balance'], array_column($report['details'][0]['events'], 'type')]);
}

$summaryOrders = [
    2=>order($online, 'توزیع شد'),
    3=>order($cod, 'تأیید مدیر مالی'),
    4=>order($cod, $settled, 900),
    5=>order($free, 'توزیع شد'),
    6=>order($free, $settled),
    7=>order($postpaid, 'تایید مدیر مالی'),
    8=>order($cod, 'توزیع شد', 0, ['H'=>'']),
];
$summary = $reconciliation->calculate($summaryOrders, [2=>['D'=>1200000]], ['positive'=>'20000', 'expense'=>'35000']);
$summaryAmounts = array_intersect_key($summary['totals'], array_flip([
    'recharge', 'deduction', 'packaging', 'registeredPackaging', 'postalReceivable', 'settledCod', 'settledFree', 'expense', 'positive',
]));
check('خلاصه مالی به تفکیک و بستانکاری', [], [
    'recharge'=>1200000, 'deduction'=>600000, 'packaging'=>94000, 'registeredPackaging'=>235000,
    'postalReceivable'=>1154000, 'settledCod'=>430000, 'settledFree'=>433000, 'expense'=>35000, 'positive'=>20000,
], $summaryAmounts);

$rules = new OrderRules();
foreach ([
    ['1404-12-29', 50000, 0],
    ['1405-02-14 08-15-00', 50000, 0],
    ['1405-02-15 23-59-59', 50000, 0],
    ['۱۴۰۵/۲/۱۶', 17000, 0],
    ['1405-03-01', 17000, 0],
    ['', 50000, 1],
] as [$date, $fee, $warningCount]) {
    $dated = order($free, $normal, 0, ['E'=>$date]);
    $datedResult = $rules->evaluate($dated);
    check('تاریخ شروع هزینه POD', $date, [$fee,$warningCount],
        [$datedResult['metrics']['tapin'], count($datedResult['warnings'])]);
}

$input = order($free, $normal);
$result = $rules->evaluate($input);
check('کارمزد و کالا و بسته‌بندی', $input, [-150000,150000,17000,433000,47000],
    array_values(array_intersect_key($result['metrics'], array_flip(['T','deducted','tapin','goods','packaging']))));

$input = order($postpaid, $settled, 1000000, ['R'=>1071500, 'S'=>979786, 'T'=>-1084286, 'U'=>0, 'V'=>3084286]);
$report = $reconciliation->calculate([2=>$input], [], []);
check('بسته‌بندی بر مبنای مبلغ خالص کالا', $input, [71500,1000000,1000000,1000000],
    [$report['details'][0]['metrics']['tapin'], $report['details'][0]['metrics']['goods'],
        $report['totals']['packaging'], $report['balance']]);

foreach ([-33001, -33000, -32999] as $calculated) {
    $input = order($free, $settled, 0, ['V'=>583000 + $calculated]);
    $report = $reconciliation->calculate([2=>$input], [], []);
    $expected = $calculated === -33000 ? 0 : $calculated;
    check('صفر شدن فقط بسته‌بندی منفی ۳۳٬۰۰۰ ریال', $input, [$expected,283000 + $expected,$expected < 0],
        [$report['details'][0]['metrics']['packaging'], $report['balance'], $report['warnings'] !== []]);
}

$input = order('پس‌کرایه', $settled, 0, ['V'=>580000]);
$report = $reconciliation->calculate([2=>$input], [], []);
check('بسته‌بندی منفی پس‌کرایه صفر می‌شود', $input, [0,0,[]],
    [$report['details'][0]['metrics']['packaging'], $report['balance'], $report['warnings']]);

$input = order($free, $settled, 0, ['V'=>580000]);
$result = $rules->evaluate($input);
check('بسته‌بندی منفی با هشدار', $input, [-3000,430000,true],
    [$result['metrics']['packaging'], $result['credit'], $result['warnings'] !== []]);

$input = order('نامعتبر', 'استفاده نشده', 0, ['T'=>'ناخوانا']);
$result = $rules->evaluate($input);
check('اولویت استفاده نشده', $input, [38500,0,true], [$result['debit'], count($result['errors']), $result['warnings'] !== []]);
$input = order($online, 'عودتی', 0, ['T'=>'ناخوانا']);
$result = $rules->evaluate($input);
check('عودتی بدون نیاز به T', $input, [0,0,[]], [$result['credit'], $result['debit'], $result['errors']]);

$input = order($online, $normal, 0, ['H'=>'', 'T'=>'ناخوانا']);
$report = $reconciliation->calculate([3=>$input], [], []);
check('ردیف بدون بارکد', $input, [1,0,0], [count($report['skipped']), count($report['details']), $report['balance']]);

$orders = [2=>order($online, $normal), 3=>order($cod, $settled), 4=>order($postpaid, 'استفاده نشده')];
$charges = [2=>['D'=>'۱٬۰۰۰٬۰۰۰'], 3=>['D'=>200000], 4=>['D'=>'متن'], 5=>['D'=>null]];
$manual = ['expense'=>'۲۰٬۰۰۰', 'positive'=>'15,000', 'subscription'=>'5,000'];
$report = $reconciliation->calculate($orders, $charges, $manual);
check('کنترل دستی مجموع‌ها', [$orders,$charges,$manual], [1200000,20000,15000,5000,1842000,363500,1478500],
    [$report['totals']['recharge'],$report['totals']['expense'],$report['totals']['positive'],$report['totals']['subscription'],
        $report['credit'],$report['debit'],$report['balance']]);
foreach ([order('نامعتبر', $normal), order($online, 'نامعتبر'), order($online, $normal, 0, ['T'=>''])] as $input) {
    $report = $reconciliation->calculate([19=>$input], [], []);
    check('مانده نامعتبر و شماره ردیف', $input, [null,true], [$report['balance'], str_contains($report['errors'][0], '19')]);
}
foreach (['۱٬۵۰۰'=>1500, '١ ٥٠٠'=>1500, '−00001'=>-1, '999999999999999'=>999999999999999] as $input => $expected) {
    check('نرمال‌سازی مبلغ', $input, $expected, Values::money($input));
}
foreach (['1,00', '10.5', '12e4', '1000000000000000'] as $input) {
    check('رد کردن عدد نامعتبر', $input, true, throws(fn () => Values::money($input)));
}
check('رد هزینه دستی منفی', '-100', true, throws(fn () => $reconciliation->calculate([], [], ['expense'=>'-100'])));

$book = new Workbook();
foreach ([Xls::class, Xlsx::class] as $writer) {
    $file = tempnam(sys_get_temp_dir(), 'tapin-test-');
    try {
        $sheet = new Spreadsheet();
        $tab = $sheet->getActiveSheet();
        $headers = ['E'=>'تاریخ ثبت', 'H'=>'بارکد', 'I'=>'روش پرداخت', 'R'=>'مبلغ کالا، خدمات و حق ثبت', 'S'=>'هزینه ارسال',
            'T'=>'مبلغ کسر شده از اعتبار پنل', 'U'=>'تخفیف', 'V'=>'مبلغ نهایی فاکتور', 'W'=>'مبلغ پیش پرداخت', 'X'=>'وضعیت'];
        foreach ($headers as $column => $text) {
            $tab->setCellValue($column . '1', $text);
        }
        foreach (order($free, $settled) as $column => $value) {
            $tab->setCellValue($column . '2', $value);
        }
        $tab->setCellValueExplicit('H2', '00123', DataType::TYPE_STRING);
        $tab->setCellValue('H3', 456)->getStyle('H3')->getNumberFormat()->setFormatCode('00000');
        (new $writer($sheet))->save($file);
        $report = $reconciliation->calculate($book->rows($file, true), [], []);
        check('خواندن سفارش و حفظ بارکد', $writer, ['00123','00456',null],
            [$report['details'][0]['barcode'],$report['details'][1]['barcode'],$report['balance']]);

        $tab->setCellValue('E1', 'تاریخ سفارش');
        (new $writer($sheet))->save($file);
        $rows = iterator_to_array($book->rows($file, true));
        check('عنوان متفاوت ستون تاریخ', $writer, '1405-09-11', $rows[2]['E']);
        $tab->setCellValue('T1', 'عنوان اشتباه');
        (new $writer($sheet))->save($file);
        check('عنوان اشتباه ستون مالی همراه با تاریخ', $writer, true,
            throws(fn () => iterator_to_array($book->rows($file, true))));

        $sheet = new Spreadsheet();
        $sheet->getActiveSheet()->fromArray([['تاریخ', 'شماره فاکتور', 'نوع پرداخت', 'مبلغ'], [null,null,null,250]]);
        (new $writer($sheet))->save($file);
        $report = $reconciliation->calculate([], $book->rows($file, false), []);
        check('خواندن مبلغ ستون D', $writer, 250, $report['balance']);
        check('رد ساختار اکسل اشتباه', $writer, true, throws(fn () => iterator_to_array($book->rows($file, true))));
        file_put_contents($file, 'invalid');
        check('رد فایل خراب', $writer, true, throws(fn () => iterator_to_array($book->rows($file, false))));
    } finally {
        unlink($file);
    }
}

if ($argc === 3) {
    $report = $reconciliation->calculate($book->rows($argv[1], true), $book->rows($argv[2], false), []);
    $ignored = count(array_filter($report['details'], static fn ($row) => isset($row['note'])));
    check('کنترل مستقل نمونه‌های تاپین', 'دو فایل نمونه و مقادیر دستی صفر',
        [167,135,32,110,29,20101646,0,20101646,539000,19562646,[]],
        [$report['count'],count($report['details']),count($report['skipped']),$ignored,$report['chargeCount'],
            $report['totals']['recharge'],$report['totals']['packaging'],$report['credit'],$report['debit'],$report['balance'],$report['errors']]);
}
echo "Checks: {$checks}; failures: {$failures}", PHP_EOL;
exit($failures === 0 ? 0 : 1);
