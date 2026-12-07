<?php
declare(strict_types=1);

namespace Tapin;

final class Reconciliation
{
    public function calculate(iterable $orders, iterable $charges, array $manual, ?callable $saveDetail = null): array
    {
        $rules = new OrderRules();
        $details = $skipped = $warnings = $errors = [];
        $count = $credit = $debit = $chargeCount = 0;
        $totals = array_fill_keys(['recharge', 'deduction', 'unused', 'refund', 'goods', 'packaging', 'registeredPackaging', 'postalReceivable', 'settledCod', 'settledFree', 'expense', 'positive', 'subscription'], 0);

        foreach (['expense', 'positive', 'subscription'] as $field) {
            $amount = Values::money($manual[$field] ?? '0');
            if ($amount < 0) {
                throw new \InvalidArgumentException('ورودی‌های دستی باید صفر یا مثبت باشند.');
            }
            $totals[$field] = $amount;
        }
        $credit = $totals['positive'];
        $debit = Values::add($totals['expense'], $totals['subscription']);

        foreach ($orders as $row => $data) {
            $count++;
            $barcode = trim((string) $data['H']);
            $order = ['row'=>$row, 'barcode'=>$barcode, 'date'=>(string) $data['E'],
                'method'=>(string) $data['I'], 'status'=>(string) $data['X']];
            if ($barcode === '') {
                $skipped[] = $order;
                continue;
            }

            $result = $rules->evaluate($order + $data);
            $detail = $order + $result;
            if ($saveDetail === null || count($details) < ReportRows::PAGE_SIZE) {
                $details[] = $detail;
            }
            if ($saveDetail !== null) {
                $saveDetail($detail);
            }
            foreach ($result['errors'] as $message) {
                $errors[] = "سفارش، ردیف {$row}: {$message}";
            }
            foreach ($result['warnings'] as $message) {
                $warnings[] = "سفارش، ردیف {$row}: {$message}";
            }
            foreach ($result['events'] as $event) {
                $type = $event['type'];
                $totals[$type] = Values::add($totals[$type], $event['amount']);
            }
            $totals['registeredPackaging'] = Values::add($totals['registeredPackaging'], $result['registeredPackaging'] ?? 0);
            foreach ($result['financialSummary'] ?? [] as $key => $amount) {
                $totals[$key] = Values::add($totals[$key], $amount);
            }
            $credit = Values::add($credit, $result['credit']);
            $debit = Values::add($debit, $result['debit']);
        }

        foreach ($charges as $row => $data) {
            if ($data['D'] === null || trim((string) $data['D']) === '') {
                continue;
            }
            try {
                $amount = Values::money($data['D']);
            } catch (\InvalidArgumentException $exception) {
                $message = "شارژ، ردیف {$row}، ستون D: " . $exception->getMessage();
                if (preg_match('/\p{N}|^=/u', (string) $data['D'])) {
                    $errors[] = $message;
                } else {
                    $warnings[] = $message;
                }
                continue;
            }
            if ($amount < 0) {
                $errors[] = "شارژ، ردیف {$row}، ستون D: مبلغ شارژ منفی است.";
                continue;
            }
            $chargeCount++;
            $totals['recharge'] = Values::add($totals['recharge'], $amount);
            $credit = Values::add($credit, $amount);
        }

        $balance = $errors === [] ? Values::add($credit, -$debit) : null;
        return compact('count', 'details', 'skipped', 'warnings', 'errors', 'totals', 'credit', 'debit', 'balance', 'chargeCount');
    }
}
