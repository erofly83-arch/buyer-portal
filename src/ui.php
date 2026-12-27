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

function singlePosition(int $n): bool
{
    return $n % 10 === 1 && $n % 100 !== 11;
}

function posCount(int $n, string $case = 'subject'): string
{
    if ($case === 'of') {
        return $n.(singlePosition($n) ? ' позиции' : ' позиций');
    }
    return $n.' '.match (true) {
        ($n % 100 >= 11 && $n % 100 <= 14) => 'позиций',
        singlePosition($n) => $case === 'object' ? 'позицию' : 'позиция',
        in_array($n % 10, [2,3,4], true) => 'позиции',
        default => 'позиций',
    };
}

function icon(string $name, int $size = 18): string
{
    static $path = [
        'message'=>'M20 14a3 3 0 0 1-3 3H9l-5 4V6a3 3 0 0 1 3-3h10a3 3 0 0 1 3 3zM8 8h8m-8 4h5',
        'phone'=>'M6 3H4a2 2 0 0 0-2 2c1 9 8 16 17 17a2 2 0 0 0 2-2v-3l-5-2-2 2a16 16 0 0 1-7-7l2-2-2-5z',
        'pencil'=>'M4 16 16.4 3.6a2.1 2.1 0 0 1 3 0l1 1a2.1 2.1 0 0 1 0 3L8 20l-5 1zM14 6l4 4',
        'remove'=>'M4 7h16M9 7V4h6v3m-9 0 1 14h10l1-14m-8 4v6m4-6v6',
        'close'=>'M5 5l14 14m0-14L5 19',
        'add'=>'M5 12h14M12 5v14',
        'minus'=>'M5 12h14',
        'undo'=>'M9 4 3 10l6 6M3 10h10a7 7 0 0 1 7 7v2',
        'repeat'=>'M17 2l4 4-4 4M21 6H8a5 5 0 0 0-5 5M7 22l-4-4 4-4M3 18h13a5 5 0 0 0 5-5',
        'layers'=>'m3 7 9-4 9 4-9 4zM3 12l9 4 9-4M3 17l9 4 9-4',
        'down'=>'M6 9l6 6 6-6',
        'next'=>'M5 12h14m-6-6 6 6-6 6',
        'download'=>'M12 3v12m-5-5 5 5 5-5M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4',
        'business'=>'M2 21h20M4 21V4a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v17m0-12h5v12M8 7h3m-3 4h3m-3 4h3m-2 6v-2',
        'history'=>'M3 11a9 9 0 1 1 2.2 7M3 5v6h6m3-4v5l3 2',
        'back'=>'M19 12H5m6-6-6 6 6 6',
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


/** Use the issued values only for the invoice and its shipment groups. */
function lineValue(array $item, string $key): string
{
    $format = static fn(string|int $v): string => match ($key) {
        'supplierName' => productName($v),
        'quantity' => h($v),
        default => money($v),
    };
    $current = $item[$key];
    $billed = $item['invoiceLine'][$key] ?? $current;
    if ($billed === $current) {
        return $format($current);
    }
    return '<span class="current-value">'.$format($current).'</span>'
         . '<span class="billed-value">'.$format($billed).'</span>';
}

function stageTime(string $iso): string
{
    $months = ['янв','фев','мар','апр','мая','июн','июл','авг','сен','окт','ноя','дек'];
    $date = new DateTimeImmutable($iso);
    return $date->format('j').' '.$months[(int)$date->format('n') - 1].', '.$date->format('H:i');
}

function portalUrl(string $stage, bool $list = false): string
{
    $query = [];
    if ($list) {
        $query['page'] = 'requests';
    }
    if ($stage !== 'issued') {
        $query['stage'] = $stage;
    }
    return $query ? '?'.http_build_query($query) : './';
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
        $groups[$when] ??= ['count'=>0, 'first'=>$item['id'], 'shippedAt'=>$item['shippedAt']];
        $groups[$when]['count']++;
    }
    return $groups;
}

function lineGroup(array $item, bool $hasInvoice): string
{
    if ($item['status'] !== 'matched') {
        return $item['status'];
    }
    if ($item['inInvoice']) {
        return 'invoiced';
    }
    return $hasInvoice ? 'extra' : 'matched';
}

function changeNote(array $item): string
{
    if (isset($item['previousQuantity'])) {
        return 'Было '.$item['previousQuantity'].' '.$item['unit'];
    }
    return !empty($item['added']) ? 'Добавлено' : '';
}

function orderStatus(array $order): string
{
    return match ($order['state']) {
        'partial_invoice'=>'Счёт на '.count($order['invoice']['lines']).' из '.$order['totalCount'],
        'reissue'=>'Готовим новый счёт',
        'cancelled'=>'Заказ отменён',
        'cancel_requested'=>'Запрошена отмена',
        'delivered'=>$order['returns'] ? 'Возврат на рассмотрении' : 'Товар получен',
        default => Portal\Order::STAGES[$order['stage']],
    };
}

function undoTitle(string $kind): string
{
    return match ($kind) {
        'cancel'=>'Восстановить заказ',
        'cancel_request'=>'Отозвать запрос на отмену',
        'return'=>'Отозвать возврат',
        default=>'Отменить последнее изменение',
    };
}

function eventTitle(array $event): string
{
    return match ($event['kind']) {
        'edit'=>'Изменён состав заявки',
        'message'=>'Сообщение менеджеру',
        'cancel'=>'Заказ отменён',
        'cancel_request'=>'Запрошена отмена заказа',
        'return'=>'Заявка на возврат № '.$event['number'],
        'undo'=>match ($event['was']) {
            'return'=>'Заявка на возврат отозвана',
            'cancel'=>'Заказ восстановлен',
            'cancel_request'=>'Запрос на отмену отозван',
            default=>'Изменения отменены',
        },
    };
}
