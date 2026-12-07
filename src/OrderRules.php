<?php
declare(strict_types=1);

namespace Tapin;

final class OrderRules
{
    public const POD = 33000;
    private const POD_CUTOFF = 14050215;
    public const UNUSED_FEE = 38500;
    private const METHODS = ['آنلاین', 'پس کرایه', 'ارسال رایگان', 'پرداخت در محل'];
    private const STATUSES = [
        'استفاده نشده', 'برگشتی', 'پیش برگشتی', 'تسویه مدیر مالی', 'تحت بررسی', 'حذف شده',
        'آماده به پرینت', 'آماده به ارسال', 'تحویل شده', 'ارسال شده', 'توزیع شده',
        'تایید مدیر مالی', 'قبول شد', 'استان توزیع', 'توزیع شد', 'مراجعه اول', 'مراجعه دوم', 'نامه رسان',
        'باجه معطل', 'عدم قبول (مبدا)',
    ];

    public function evaluate(array $order): array
    {
        $method = str_replace('-', ' ', Values::label($order['I']));
        if (in_array($method, ['پرداخت آنلاین', 'پرداخت آنلاین (با اعتبار پنل)'], true)) {
            $method = 'آنلاین';
        }
        $status = str_replace('-', ' ', Values::label($order['X']));
        $status = match ($status) {
            'برگشت خورده' => 'برگشتی',
            'پیش عودتی' => 'پیش برگشتی',
            'تأیید مدیر مالی' => 'تایید مدیر مالی',
            'عدم قبول ( مبدا)', 'عدم قبول (مبدأ)', 'عدم قبول ( مبدأ)' => 'عدم قبول (مبدا)',
            default => $status,
        };
        $warnings = [];
        $errors = [];
        $events = [];
        $metrics = [];
        if ($status === 'عودتی') {
            return compact('metrics', 'warnings', 'errors', 'events') + [
                'credit'=>0, 'debit'=>0, 'net'=>0, 'note'=>'عودتی؛ اثر مالی صفر و خارج از جمع مبالغ',
            ];
        }
        $unused = $status === 'استفاده نشده';
        $returned = in_array($status, ['برگشتی', 'پیش برگشتی'], true);
        $settled = $status === 'تسویه مدیر مالی';
        foreach (['R', 'S', 'T', 'U', 'V', 'W'] as $column) {
            try {
                $metrics[$column] = Values::money($order[$column]);
            } catch (\InvalidArgumentException $exception) {
                $message = "ستون {$column}، " . $exception->getMessage();
                if ($unused || ($returned && $column !== 'T')) {
                    $warnings[] = $message;
                } else {
                    $errors[] = $message;
                }
            }
        }

        if (!in_array($method, self::METHODS, true)) {
            $message = 'روش پرداخت ناشناخته: ' . $method;
            if ($unused || $returned) {
                $warnings[] = $message;
            } else {
                $errors[] = $message;
            }
        }
        if (!in_array($status, self::STATUSES, true)) {
            $errors[] = 'وضعیت ناشناخته: ' . $status;
        }

        if (isset($metrics['T'])) {
            $metrics['deducted'] = abs($metrics['T']);
            if ($metrics['T'] > 0) {
                $warnings[] = 'ستون T مثبت است و قدر مطلق آن در فرمول اعمال شد.';
            }
        }
        if (isset($metrics['deducted'], $metrics['S'])) {
            $date = Values::jalaliDateKey($order['E'] ?? null);
            if ($date === null) {
                $warnings[] = 'تاریخ ثبت قابل تشخیص نیست. هزینه POD از کارمزد کسر نشد.';
            }
            $pod = $date !== null && $date > self::POD_CUTOFF ? self::POD : 0;
            $metrics['tapin'] = $metrics['deducted'] - $metrics['S'] - $pod;
        }
        if (isset($metrics['R'], $metrics['tapin'])) {
            $metrics['goods'] = $metrics['R'] - $metrics['tapin'];
        }
        if (isset($metrics['V'], $metrics['goods'])) {
            $packaging = $metrics['V'] - $metrics['deducted'] - $metrics['goods'];
            if ($method === 'پس کرایه') {
                $packaging = max(0, $packaging);
            }
            $metrics['packaging'] = $packaging === -33000 ? 0 : $packaging;
        }
        foreach (['tapin'=>'کارمزد تاپین', 'goods'=>'مبلغ کالا', 'packaging'=>'هزینه بسته‌بندی'] as $key => $label) {
            if (($metrics[$key] ?? 0) < 0) {
                $warnings[] = "مقدار محاسبه‌شدهٔ {$label} منفی است.";
            }
        }
        foreach (['R', 'S', 'U', 'V', 'W'] as $column) {
            if (($metrics[$column] ?? 0) < 0) {
                $warnings[] = "مبلغ ستون {$column} منفی است.";
            }
        }

        $financialSummary = [];
        if ($errors === []) {
            if ($unused) {
                $events[] = self::event('unused', -1, self::UNUSED_FEE, 'کسر ثابت وضعیت استفاده نشده');
            } elseif ($returned) {
                $events[] = self::event('deduction', -1, $metrics['deducted'], 'کسر هزینهٔ برگشتی یا پیش‌برگشتی');
            } else {
                $cod = $method === 'پرداخت در محل';
                $free = $method === 'ارسال رایگان';
                $zeroPrepayment = $cod && $metrics['W'] === 0;
                if ($method === 'آنلاین' || $free || $zeroPrepayment) {
                    $events[] = self::event('deduction', -1, $metrics['deducted'], $settled && $zeroPrepayment
                        ? 'کسر اولیهٔ هزینهٔ پرداخت در محل با پیش‌پرداخت صفر'
                        : 'کسر هزینه مطابق روش پرداخت');
                }
                if ($settled && $zeroPrepayment) {
                    $events[] = self::event('refund', 1, $metrics['deducted'], 'برگشت کسر اولیه هنگام تسویه');
                }
                $goods = $cod || $free ? $metrics['goods'] - ($cod ? $metrics['U'] : 0) : 0;
                if ($settled && ($cod || $free)) {
                    $financialSummary[$cod ? 'settledCod' : 'settledFree'] = $goods;
                    $events[] = self::event('goods', 1, $goods, $cod
                        ? 'تسویهٔ کالا پس از کسر کارمزد و تخفیف'
                        : 'تسویهٔ کالا پس از کسر کارمزد');
                    if ($goods < 0) {
                        $warnings[] = 'مبلغ تسویهٔ کالا منفی است و با همان علامت منظور شد.';
                    }
                }
                if ($settled && $method !== 'آنلاین') {
                    $events[] = self::event('packaging', 1, $metrics['packaging'], 'تسویهٔ بسته‌بندی در روش غیرآنلاین');
                }
                if ($method !== 'آنلاین' && in_array($status, ['توزیع شد', 'تایید مدیر مالی'], true)) {
                    $financialSummary['postalReceivable'] = $goods + $metrics['packaging']
                        + ($zeroPrepayment ? $metrics['deducted'] : 0);
                }
            }
        }

        $credit = $debit = 0;
        foreach ($events as &$event) {
            $event += array_intersect_key($order, array_flip(['row', 'barcode', 'date', 'method', 'status']));
            if ($event['direction'] === 1) {
                $credit += $event['amount'];
            } else {
                $debit += $event['amount'];
            }
        }
        unset($event);
        $registeredPackaging = $errors === [] && !$unused && in_array($method, ['پس کرایه', 'ارسال رایگان', 'پرداخت در محل'], true)
            ? ($metrics['packaging'] ?? 0)
            : 0;
        return compact('metrics', 'warnings', 'errors', 'events', 'credit', 'debit', 'registeredPackaging', 'financialSummary')
            + ['net' => $credit - $debit];
    }

    private static function event(string $type, int $direction, int $amount, string $reason): array
    {
        return compact('type', 'direction', 'amount', 'reason');
    }
}
