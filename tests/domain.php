<?php
declare(strict_types=1);

use Portal\{Order, Store, InputError};

require __DIR__.'/../src/start.php';

$count = 0;
function check(bool $result, string $test): void
{
    global $count;
    if (!$result) {
        throw new RuntimeException("Не прошла проверка: $test");
    }
    ++$count;
}
function rejects(string $class, callable $fn, string $test): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        check($e instanceof $class, $test.' → '.$e::class);
        return;
    }
    check(false, $test);
}

$dir = __DIR__.'/../data';
$db = Store::connect(':memory:');
Store::seed($db, $dir);
$order = new Order($db);
$base = $order->view('issued');
check($base['number'] === '853933', 'Номер');
check($base['payer']['inn'] === '0000000000' && $base['payer']['kpp'] === '000000000', 'Ведущие нули');
check($base['totalKopecks'] === 13178600 && $base['invoice']['amount'] === 13178600, 'Сумма в копейках');
check($base['invoice']['payment'] === 'unpaid', 'Статус оплаты');
check(count($base['items']) === 10 && $base['processedCount'] === 9, 'Девять из десяти');
check($base['items'][4]['lineTotalKopecks'] === 588000, 'Первый тройник');
check(!$base['items'][9]['inInvoice'] && $base['items'][9]['quantity'] === 4, 'Второй тройник');
check($base['items'][9]['unitPriceKopecks'] === null && $base['items'][9]['shippingEta'] === null, 'Цена и срок неизвестны');
$csv = fopen(__DIR__.'/../data/positions.csv', 'rb');
if (fread($csv, 3) !== "\xEF\xBB\xBF") {
    rewind($csv);
}
$fields = fgetcsv($csv, null, ',', '"', '');
foreach ($base['items'] as $i => $item) {
    $expected = array_combine($fields, fgetcsv($csv, null, ',', '"', ''));
    foreach ($expected as $key => $value) {
        check(array_key_exists($key, $item) && (string)$item[$key] === $value, 'CSV #'.($i + 1).' '.$key);
    }
}
check(fgetcsv($csv, null, ',', '"', '') === false, 'Конец CSV');
fclose($csv);
check($order->verifiedPdf() === file_get_contents($dir.'/invoice-demo.pdf'), 'Содержимое PDF');
foreach (['received'=>[0,null], 'matching'=>[3,5018400], 'issued'=>[9,13178600]] as $stage=>[$n,$sum]) {
    $state = $order->view($stage);
    check($state['processedCount'] === $n, 'Готовность '.$stage);
    check($state['totalKopecks'] === $sum, 'Итог '.$stage);
    check(($state['invoice'] !== null) === ($stage === 'issued'), 'Счёт '.$stage);
    foreach ($state['items'] as $item) {
        if ($item['status'] === 'pending') {
            foreach (['supplierName','supplierSku','unitPriceKopecks','lineTotalKopecks','shippingEta'] as $key) {
                check($item[$key] === null, 'Не раскрывать будущее '.$key);
            }
        }
        check($item['inInvoice'] === ($stage === 'issued' && $item['id'] < 10), 'Привязка документа');
    }
}
rejects(InputError::class, fn()=> $order->view('bad'), 'Проверка этапа');

check((new Order(Store::open(dirname(__DIR__))))->view('issued') === $base, 'База и исходные данные');
check($base['invoice']['lines'] === range(1,9), 'Номера строк в PDF');
check($base['invoice']['number'] === 'DEMO-853933', 'Номер документа');
check($base['invoice']['training'] === true && $base['payer']['isFictional'] === true, 'Учебный режим');
check(array_sum(array_column($base['items'], 'quantity')) === 106, 'Число единиц');
foreach (['2-3'=>[7,6584400], '5-7'=>[2,6594200]] as $days=>[$n,$sum]) {
    $items = array_filter($base['items'], fn($it)=>str_starts_with($it['shippingEta'] ?? '', $days));
    check(count($items) === $n, 'Строк в интервале '.$days);
    check(array_sum(array_column($items, 'lineTotalKopecks')) === $sum, 'Сумма по интервалу '.$days);
}
$readonly = Store::open(dirname(__DIR__));
rejects(PDOException::class, fn()=> $readonly->exec("UPDATE orders SET email='test@example.com' WHERE 0"), 'Только чтение');

// Demonstrate a supplier update in an isolated memory database, never on the published order.
$db->exec("INSERT INTO offers VALUES ('853933',10,'EXAMPLE','Тестовый тройник',124505,NULL,3)");
$updated = $order->view('issued');
check($updated['processedCount'] === 10 && $updated['totalKopecks'] === 13676620, 'Предложение по строке 10');
check(!$updated['items'][9]['inInvoice'] && $updated['invoice'] === $base['invoice'], 'Снимок счёта');
check($order->view('matching')['processedCount'] === 3, 'Ранний этап не изменился');
$db->exec('UPDATE offers SET price=1 WHERE line_no=1');
check($order->view('issued')['items'][0]['lineTotalKopecks'] === 8, 'Копейки без округления');
check((int)$db->query('SELECT SUM(quantity*price) FROM invoice_lines')->fetchColumn() === 13178600, 'Сумма по снимку');
rejects(PDOException::class, fn()=> $db->exec("INSERT INTO offers VALUES ('853933',11,'EXAMPLE','Товар',10,NULL,3)"), 'Неизвестный номер строки');
$db->exec("UPDATE invoices SET pdf=CAST('broken' AS BLOB)");
check($order->verifiedPdf() === null, 'Повреждённый PDF недоступен для скачивания');
echo "OK: $count проверок\n";
