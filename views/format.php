<?php
declare(strict_types=1);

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
