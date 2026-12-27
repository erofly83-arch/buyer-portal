<?php
declare(strict_types=1);

namespace Portal;

use DomainException;

/** Rebuild a buyer's working copy without changing the imported document. */
final class Workflow
{
    public const UNITS = ['шт.', 'уп.', 'компл.', 'м', 'кг'];

    public const REASONS = [
        'need'=>'Товар больше не нужен', 'price'=>'Не устраивает цена',
        'time'=>'Не подходят сроки', 'mistake'=>'Ошибка в заказе', 'other'=>'Другая причина',
    ];

    public static function apply(array $order, array $events): array
    {
        $order['revision'] = $events ? end($events)['revision'] : 0;
        if (!$order['archived'] && $order['invoice'] && $order['stage'] !== 'issued') {
            $order['invoice']['url'] = 'invoice.php?stage='.$order['stage'];
        }
        $order['events'] = [];
        $items = array_column($order['items'], null, 'id');
        $active = [];
        $order['undo'] = null;
        foreach ($events as $entry) {
            if ($entry['kind'] === 'reset') {
                $active = $order['events'] = [];
                continue;
            }
            // Older journal rows predate the price snapshot. Reconstruct them from the paid invoice.
            if ($entry['kind'] === 'return' && !isset($entry['totalKopecks'])) {
                $entry = self::pricedReturn($entry, $items);
            }
            $order['events'][] = $entry;
            if ($entry['kind'] === 'undo') {
                unset($active[$entry['target']]);
            } elseif ($entry['kind'] !== 'message') {
                $active[$entry['revision']] = $entry;
            }
        }
        if ($active) {
            $last = end($active);
            $order['undo'] = ['kind'=>$last['kind'], 'revision'=>$last['revision']];
        }
        $order['previousInvoice'] = null;
        $order['cancellation'] = null;
        $order['lastId'] = max(array_keys($items));
        $order['returns'] = [];
        if ($order['stage'] === 'delivered') {
            foreach ($items as $id=>$item) {
                $items[$id]['returnable'] = $item['invoiceLine']['quantity'] ?? 0;
            }
        }
        foreach ($order['events'] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $order['lastId'] = max($order['lastId'], $change['id']);
            }
        }
        // Compare with the supplier's original quote, never with the previous edit.
        $original = $items;
        $changedInvoiceLines = [];
        foreach ($active as $event) {
            if ($event['kind'] === 'return') {
                $order['returns'][] = $event;
                foreach ($event['lines'] as $line) {
                    $items[$line['id']]['returnable'] -= $line['quantity'];
                }
            }
            if (in_array($event['kind'], ['cancel', 'cancel_request'], true)) {
                $order['cancellation'] = $event;
                if ($event['kind'] === 'cancel') {
                    self::invalidate($order, $items, $event['at']);
                }
            }
            if ($event['kind'] === 'edit') {
                $order['lastEditRevision'] = $event['revision'];
                foreach ($event['changes'] as $change) {
                    $id = $change['id'];
                    if ($change['type'] === 'add') {
                        $items[$id] = [
                            'id'=>$id, 'clientName'=>$change['name'], 'quantity'=>$change['quantity'], 'added'=>true,
                            'unit'=>$change['unit'], 'status'=>'pending', 'supplierName'=>null,
                            'supplierSku'=>null, 'unitPriceKopecks'=>null, 'lineTotalKopecks'=>null,
                            'shippingEta'=>null, 'inInvoice'=>false, 'invoiceLine'=>null, 'shippedAt'=>null,
                        ];
                        $original[$id] = $items[$id];
                        continue;
                    }
                    $item = $items[$id];
                    $base = $original[$id];
                    $agreed = $base['invoiceLine']['quantity'] ?? $base['quantity'];
                    if ($change['type'] === 'quantity' && $change['quantity'] === $agreed) {
                        $items[$id] = array_replace($base, $base['invoiceLine'] ?? []);
                        unset($changedInvoiceLines[$id]);
                        continue;
                    }
                    if ($base['inInvoice']) {
                        $changedInvoiceLines[$id] ??= $event['at'];
                    }
                    if ($change['type'] === 'remove') {
                        unset($items[$id]);
                        continue;
                    }
                    $items[$id]['previousQuantity'] = $item['quantity'];
                    $items[$id]['quantity'] = $change['quantity'];
                    if ($item['status'] === 'matched') {
                        $items[$id]['status'] = 'review';
                        $items[$id]['approvedQuantity'] = $agreed;
                        foreach (['unitPriceKopecks','lineTotalKopecks','shippingEta'] as $field) {
                            $items[$id][$field] = null;
                        }
                    }
                }
            }
        }
        // A removed billed line stays outstanding even if a new line has the same name.
        if ($changedInvoiceLines && $order['invoice']) {
            self::invalidate($order, $items, reset($changedInvoiceLines));
        }
        $order['items'] = array_values($items);
        $order['totalCount'] = count($items);
        $totals = array_filter(array_column($items, 'lineTotalKopecks'), 'is_int');
        $order['processedCount'] = count($totals);
        $order['totalKopecks'] = $totals ? array_sum($totals) : null;
        $order['canEdit'] = !$order['archived'] && in_array($order['stage'], ['received','matching','issued'], true);
        $order['state'] = $order['previousInvoice'] ? 'reissue' : $order['stage'];
        if ($order['state'] === 'issued' && count($order['invoice']['lines']) < $order['totalCount']) {
            $order['state'] = 'partial_invoice';
        }
        $order['returnTotalKopecks'] = array_sum(array_column($order['returns'], 'totalKopecks'));
        $order['canReturn'] = array_sum(array_column($items, 'returnable')) > 0;
        $order['canCancel'] = $order['canEdit'] || $order['stage'] === 'packing';
        if ($order['cancellation']) {
            $order['state'] = $order['cancellation']['kind'] === 'cancel' ? 'cancelled' : 'cancel_requested';
            $order['canEdit'] = $order['canCancel'] = false;
        }
        return $order;
    }

    private static function invalidate(array &$order, array &$items, string $at): void
    {
        if (!$order['invoice']) {
            return;
        }
        $order['previousInvoice'] = [
            'number'=>$order['invoice']['number'], 'amount'=>$order['invoice']['amount'], 'at'=>$at,
            'lineCount'=>count($order['invoice']['lines']),
        ];
        $order['invoice'] = null;
        foreach ($items as $key => $line) {
            if ($line['inInvoice']) {
                $items[$key]['billedQuantity'] = $line['invoiceLine']['quantity'];
            }
            $items[$key]['inInvoice'] = false;
            $items[$key]['invoiceLine'] = null;
        }
    }

    /** Accept only buyer input. Prices, line identities and earlier values come from the server. */
    public static function event(array $order, array $input): array
    {
        $items = array_column($order['items'], null, 'id');
        if ($input['action'] === 'message') {
            return ['kind'=>'message', 'text'=>self::shortText($input['text'] ?? null, 1000, 'Введите сообщение до 1 000 символов.')];
        }
        if ($input['action'] === 'undo') {
            if (!$order['undo']) {
                throw new DomainException('Нет действий для отмены.');
            }
            return ['kind'=>'undo', 'target'=>$order['undo']['revision'], 'was'=>$order['undo']['kind']];
        }
        if ($input['action'] === 'reset' && $order['events']) {
            return ['kind'=>'reset'];
        }
        if ($input['action'] === 'return') {
            return self::claim($order, $input, $items);
        }
        if ($input['action'] === 'cancel') {
            if (!$order['canCancel']) {
                throw new DomainException('Отмена на этом этапе недоступна. Напишите менеджеру.');
            }
            $reason = $input['reason'] ?? '';
            if (!is_string($reason) || !isset(self::REASONS[$reason])) {
                throw new DomainException('Выберите причину отмены.');
            }
            return [
                'kind'=>$order['stage'] === 'packing' ? 'cancel_request' : 'cancel',
                'reason'=>self::REASONS[$reason],
                'comment'=>self::shortText($input['comment'] ?? '', 500, 'Опишите причину в пределах 500 символов.', $reason !== 'other'),
            ];
        }
        if (($input['action'] ?? '') !== 'edit' || !$order['canEdit']) {
            throw new DomainException('На этом этапе изменить состав нельзя.');
        }
        $batch = $input['changes'] ?? null;
        if (!is_array($batch) || !array_is_list($batch) || !$batch || count($batch) > 80) {
            throw new DomainException('Проверьте список изменений.');
        }
        $changes = $seen = [];
        $lastId = $order['lastId'];
        $size = count($items);
        foreach ($batch as $line) {
            if (!is_array($line)) {
                throw new DomainException('Проверьте позицию.');
            }
            if (!array_key_exists('id', $line)) {
                $name = self::shortText($line['name'] ?? '', 160, 'Укажите название товара до 160 символов.');
                $unit = $line['unit'] ?? 'шт.';
                if (!in_array($unit, self::UNITS, true)) {
                    throw new DomainException('Выберите единицу измерения.');
                }
                $changes[] = ['type'=>'add', 'id'=>++$lastId, 'name'=>$name, 'unit'=>$unit,
                    'quantity'=>self::quantity($line['quantity'] ?? null)];
                ++$size;
                continue;
            }
            $id = $line['id'] ?? null;
            if (!is_int($id) || !isset($items[$id]) || isset($seen[$id])) {
                throw new DomainException('Проверьте номер позиции.');
            }
            $seen[$id] = true;
            $item = $items[$id];
            if (($line['remove'] ?? false) === true) {
                $changes[] = ['type'=>'remove', 'id'=>$id, 'name'=>$item['clientName'], 'unit'=>$item['unit'],
                    'before'=>$item['quantity']];
                --$size;
                continue;
            }
            $qty = self::quantity($line['quantity'] ?? null);
            if ($qty !== $item['quantity']) {
                $changes[] = ['type'=>'quantity', 'id'=>$id, 'name'=>$item['clientName'], 'unit'=>$item['unit'],
                    'before'=>$item['quantity'], 'quantity'=>$qty];
            }
        }
        if ($size === 0) {
            throw new DomainException('Оставьте хотя бы одну позицию или отмените заказ.');
        }
        if ($size > 40) {
            throw new DomainException('В демо можно сохранить до 40 позиций.');
        }
        if (!$changes) {
            throw new DomainException('Состав заявки не изменился.');
        }
        return ['kind'=>'edit', 'changes'=>array_values($changes)];
    }

    /** Copy received products. An obsolete quote cannot set a price on a new order. */
    public static function repeatLines(array $received, mixed $changes = []): array
    {
        if ($received['stage'] !== 'delivered' || !$received['invoice'] || !is_array($changes)) {
            throw new DomainException('Повторить можно только полученный заказ.');
        }
        $items = [];
        foreach ($received['items'] as $item) {
            $bill = $item['invoiceLine'];
            if (!$bill) continue;
            $items[] = [
                'id'=>$item['id'], 'clientName'=>$bill['supplierName'], 'unit'=>$item['unit'],
                'quantity'=>$bill['quantity'], 'status'=>'pending', 'supplierName'=>null,
                'supplierSku'=>null, 'unitPriceKopecks'=>null, 'lineTotalKopecks'=>null,
                'shippingEta'=>null, 'inInvoice'=>false, 'invoiceLine'=>null, 'shippedAt'=>null,
            ];
        }
        if ($changes) {
            $seed = ['items'=>$items, 'stage'=>'received', 'archived'=>false, 'invoice'=>null];
            $draft = self::apply($seed, []);
            $event = self::event($draft, ['action'=>'edit', 'changes'=>$changes]);
            $items = self::apply($seed, [$event + ['revision'=>1]])['items'];
        }
        foreach ($items as $index=>$item) {
            $items[$index]['id'] = $index + 1;
            unset($items[$index]['added'], $items[$index]['previousQuantity']);
        }
        return $items;
    }

    private static function claim(array $order, array $input, array $items): array
    {
        $picked = $input['lines'] ?? null;
        if (!$order['canReturn'] || !is_array($picked) || !array_is_list($picked) || !$picked || count($picked) > count($items)) {
            throw new DomainException('Выберите полученные товары для возврата.');
        }
        $lines = [];
        foreach ($picked as $row) {
            $id = $row['id'] ?? null;
            $qty = self::quantity($row['quantity'] ?? null);
            if (!is_int($id) || !isset($items[$id]) || isset($lines[$id]) || $qty > $items[$id]['returnable']) {
                throw new DomainException('Проверьте товары и количество с учётом оформленных возвратов.');
            }
            $item = $items[$id];
            $lines[$id] = ['id'=>$id, 'name'=>$item['clientName'], 'product'=>$item['invoiceLine']['supplierName'],
                'quantity'=>$qty, 'unit'=>$item['unit']];
        }
        return self::pricedReturn([
            'kind'=>'return', 'number'=>sprintf('В-%s-%02d', $order['number'], $order['revision'] + 1),
            'lines'=>array_values($lines),
            'comment'=>self::shortText($input['comment'] ?? '', 1000, 'Сократите комментарий до 1 000 символов.', true),
        ], $items);
    }

    /** The requested refund is independent of payment and of any later catalogue price. */
    private static function pricedReturn(array $event, array $items): array
    {
        $event['totalKopecks'] = 0;
        foreach ($event['lines'] as $i=>$line) {
            $price = $items[$line['id']]['invoiceLine']['unitPriceKopecks'];
            $sum = $price * $line['quantity'];
            $event['lines'][$i]['unitPriceKopecks'] = $price;
            $event['lines'][$i]['lineTotalKopecks'] = $sum;
            $event['totalKopecks'] += $sum;
        }
        return $event;
    }

    private static function shortText(mixed $value, int $max, string $error, bool $optional = false): string
    {
        if (!is_string($value)) {
            throw new DomainException($error);
        }
        $value = trim(preg_replace('/[\s\p{C}]+/u', ' ', $value));
        if ((!$optional && $value === '') || preg_match_all('/./us', $value) > $max) {
            throw new DomainException($error);
        }
        return $value;
    }

    private static function quantity(mixed $value): int
    {
        if (!is_int($value) || $value < 1 || $value > 9999) {
            throw new DomainException('Количество должно быть целым числом от 1 до 9 999.');
        }
        return $value;
    }
}
