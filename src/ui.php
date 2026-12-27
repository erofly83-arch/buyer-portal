<?php
declare(strict_types=1);

function h(string|int $text): string
{
    return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function money(int $value): string
{
    $rubles = number_format(intdiv($value, 100), 0, ',', ' ');
    $fraction = $value % 100 ? ','.sprintf('%02d', $value % 100) : '';
    return $rubles.$fraction.' ₽';
}

function eta(string $value): string
{
    $short = str_replace(' после оплаты', '', $value);
    return preg_replace('/(\d)-(\d)/u', '$1–$2', $short);
}

function posCount(int $n): string
{
    return $n.' '.match (true) {
        ($n % 100 >= 11 && $n % 100 <= 14) => 'позиций',
        ($n % 10 === 1) => 'позиция',
        in_array($n % 10, [2,3,4], true) => 'позиции',
        default => 'позиций',
    };
}

function icon(string $name, int $size = 18): string
{
    static $path = [
        'down'=>'M6 9l6 6 6-6',
        'next'=>'M5 12h14m-6-6 6 6-6 6',
        'download'=>'M12 3v12m-5-5 5 5 5-5M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4',
        'business'=>'M2 21h20M4 21V4a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v17m0-12h5v12M8 7h3m-3 4h3m-3 4h3m-2 6v-2',
        'history'=>'M3 11a9 9 0 1 1 2.2 7M3 5v6h6m3-4v5l3 2',
        'done'=>'m5 12 4.5 4.5L19 7',
        'clock'=>'M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9-5v5l3 2',
        'pair'=>'M4 4v7c0 2.2 1.8 4 4 4h12m-5-5 5 5-5 5',
    ];
    return '<svg class="icon" width="'.$size.'" height="'.$size.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'.$path[$name].'"/></svg>';
}

function productName(string $text): string
{
    // Keep unit labels with their measurements when a long name wraps.
    return preg_replace('/(?<=\d) (?=(?:мм|м|см)\b)/u', '&nbsp;', h($text));
}


/** Keep the exact shipping interval as the key. It is not a delivery date. */
function shippingGroups(array $items): array
{
    $groups = [];
    foreach ($items as $item) {
        $when = $item['shippingEta'];
        if (!$item['inInvoice'] || !$when) {
            continue;
        }
        $groups[$when] ??= ['count'=>0, 'first'=>$item['id']];
        $groups[$when]['count']++;
    }
    return $groups;
}

function lineGroup(array $item, bool $hasInvoice): string
{
    if ($item['status'] === 'pending') {
        return 'pending';
    }
    if ($item['inInvoice']) {
        return 'invoiced';
    }
    return $hasInvoice ? 'extra' : 'matched';
}
