<?php
declare(strict_types=1);

require __DIR__.'/../src/http.php';
require __DIR__.'/../src/ui.php';

methods('GET', 'HEAD');
$order = buyerView();
$filter = $_GET['view'] ?? 'all';
$eta = $_GET['eta'] ?? '';
if (!is_string($filter) || !is_string($eta)) {
    fail(404, 'Нет такой выборки.');
}

$rows = array_filter($order['items'], static function (array $item) use ($order, $filter, $eta): bool {
    $group = lineGroup($item, $order['invoice'] !== null);
    return match ($filter) {
        'all' => true,
        'shipment' => $group === 'invoiced' && $eta !== '' && $eta === $item['shippingEta'],
        'invoiced', 'pending', 'matched', 'extra' => $filter === $group,
        default => false,
    };
});
if (!$rows) {
    fail(404, 'В этой выборке нет товаров.');
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="order-'.$order['number'].'-'.$order['stage'].'-'.$filter.'.csv"');
if ($_SERVER['REQUEST_METHOD'] === 'HEAD') {
    exit;
}

// Keep units separate and use the decimal comma for Russian spreadsheet settings.
function csvPrice(?int $kopecks): string
{
    return $kopecks === null ? '' : intdiv($kopecks, 100).','.sprintf('%02d', $kopecks % 100);
}
function csvCell(string|int $value): string
{
    $text = (string)$value;
    // Do not turn a supplier's product name into a formula in a spreadsheet.
    return preg_match('/^\s*[=+@-]|^[\r\n\t]/u', $text) ? "'".$text : $text;
}

$out = fopen('php://output', 'wb');
fwrite($out, "\xEF\xBB\xBF");
$write = static fn(array $fields) => fputcsv($out, array_map('csvCell', $fields), ';', '"', '', "\r\n");
$write(['Заявка', '№ строки', 'Вы запросили', 'Предложение поставщика', 'Артикул',
    'Количество', 'Ед.', 'Цена, ₽', 'Сумма, ₽', 'Отгрузка', 'Подбор', 'Номер счёта']);
foreach ($rows as $item) {
    $write([$order['number'], $item['id'], $item['clientName'], $item['supplierName'] ?? '',
        $item['supplierSku'] ?? '', $item['quantity'], $item['unit'],
        csvPrice($item['unitPriceKopecks']), csvPrice($item['lineTotalKopecks']),
        $item['shippingEta'] ?? '', $item['status'] === 'matched' ? 'Подобрано' : 'В подборе',
        $item['inInvoice'] ? $order['invoice']['number'] : '']);
}
fclose($out);
