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
    $visibleStages = array_slice(array_keys(Order::STAGES), 0, array_search($stage, array_keys(Order::STAGES), true) + 1);
    check(array_keys($state['demoDates'] ?? []) === $visibleStages, 'Даты только достигнутых этапов '.$stage);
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
        check(isset($item['invoiceLine']) === $item['inInvoice'], 'Снимок только для строк документа');
    }
}
foreach (['packing'=>0, 'partial'=>7, 'shipped'=>9, 'delivered'=>9] as $stage=>$sent) {
    $state = $order->view($stage);
    check($state['invoice']['payment'] === 'paid' && $state['invoice']['demoPaidAt'] !== null, 'Демо оплаты '.$stage);
    check($state['invoice']['amount'] === 13178600 && $state['invoice']['lines'] === range(1,9), 'Неизменяемый счёт '.$stage);
    check($state['shippedCount'] === $sent, 'Число отгруженных позиций '.$stage);
    check($state['totalCount'] === 9 && $state['processedCount'] === 9 && count($state['items']) === 9, 'Только оплаченные строки '.$stage);
    check(array_column($state['items'], 'id') === $state['invoice']['lines'], 'Позиции из счёта '.$stage);
    check($state['transfer']['items'] === [$base['items'][9]], 'Не потеряли позицию вне счёта '.$stage);
    check($state['transfer']['at'] === $state['invoice']['demoPaidAt'], 'Перенос в момент оплаты '.$stage);
    check(array_key_last($state['demoDates']) === $stage, 'Нет будущих дат '.$stage);
    foreach ($state['items'] as $item) {
        check((bool)$item['shippedAt'] === ($item['id'] <= $sent), 'Состав партии '.$stage.' №'.$item['id']);
        if ($item['shippedAt']) {
            check($item['shippedAt'] > $state['invoice']['demoPaidAt'], 'Отгрузка после оплаты');
        }
    }
}
$continuation = new Order($db, '853933-1');
$separate = $continuation->view('matching');
check($separate['parentNumber'] === $base['number'] && $separate['invoice'] === null, 'Связь с исходной заявкой без переноса счёта');
check($separate['items'] === [$base['items'][9]] && $separate['totalKopecks'] === null, 'Отдельный подбор');
rejects(InputError::class, fn()=> $continuation->view('delivered'), 'Нельзя получить позицию до подбора');
$legacy = [
    'kind'=>'return','revision'=>1,'at'=>'2026-12-24T11:00:00+03:00','number'=>'В-853933-01',
    'lines'=>[['id'=>1,'quantity'=>2,'unit'=>'шт.','name'=>'Труба','product'=>'Труба']], 'comment'=>'',
];
$prior = Portal\Workflow::apply($order->view('delivered'), [$legacy]);
check($prior['returnTotalKopecks'] === 407600, 'Прежняя запись с количеством без сохранённой цены');
check($prior['events'][0]['totalKopecks'] === 407600, 'Та же сумма в истории');
check($order->view('issued') === $base, 'Просмотр демонстрации ничего не меняет в исходной заявке');
check($base['invoice']['demoPaidAt'] === null && $base['shippedCount'] === 0, 'Счёт не оплачен и не отгружен');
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

// Each received order has its own paid document. The original order remains untouched.
$history = $order->history();
check(array_column($history, 'number') === ['852617','850942','848235'], 'История от новых к старым');
foreach ($history as $past) {
    $old = new Order($db, $past['number']);
    $closed = $old->view('delivered');
    check($closed['archived'] && $closed['invoice']['payment'] === 'paid', 'Оплаченный архивный заказ');
    check($closed['shippedCount'] === $closed['totalCount'] && $closed['totalCount'] === $past['count'], 'Все строки получены');
    check($closed['totalKopecks'] === $closed['invoice']['amount'] && $closed['totalKopecks'] === $past['amount'], 'Итог из архива');
    check($closed['demoDates']['delivered'] > $closed['demoDates']['shipped'], 'Получение после отправки');
    check($old->verifiedPdf() === file_get_contents($dir.'/history/'.$past['invoice'].'.pdf'), 'Свой документ');
    check($old->verifiedPdf() !== $order->verifiedPdf(), 'Отдельный файл от исходной заявки');
    rejects(InputError::class, fn()=> $old->view('issued'), 'Историю нельзя перевести на этап без оплаты');
}
rejects(InputError::class, fn()=> (new Order($db, '000000'))->view('delivered'), 'Неизвестный заказ');
check($order->view('issued') === $base, 'Архив не меняет текущую заявку');

// Demonstrate a supplier update in an isolated memory database, never on the published order.
$db->exec("INSERT INTO offers VALUES ('853933',10,'EXAMPLE','Тестовый тройник',124505,NULL,3)");
$updated = $order->view('issued');
check($updated['processedCount'] === 10 && $updated['totalKopecks'] === 13676620, 'Предложение по строке 10');
check(!$updated['items'][9]['inInvoice'] && $updated['invoice'] === $base['invoice'], 'Снимок счёта');
check($order->view('matching')['processedCount'] === 3, 'Ранний этап не изменился');
$db->exec('UPDATE offers SET price=1 WHERE order_no=853933 AND line_no=1');
check($order->view('issued')['items'][0]['lineTotalKopecks'] === 8, 'Копейки без округления');
$db->exec("UPDATE offers SET product='Новое название' WHERE order_no=853933 AND line_no=1");
$db->exec('UPDATE request_lines SET quantity=7 WHERE order_no=853933 AND line_no=1');
$changed = $order->view('issued');
$bill = array_filter(array_column($changed['items'], 'invoiceLine'));
check($changed['items'][0]['lineTotalKopecks'] === 7, 'Актуальная заявка учитывает новое количество');
check($bill[0]['quantity'] === 8 && $bill[0]['unitPriceKopecks'] === 203800, 'Счёт сохраняет количество и цену');
check($bill[0]['supplierName'] === $base['items'][0]['supplierName'], 'Название из счёта');
check(array_sum(array_column($bill, 'lineTotalKopecks')) === 13178600, 'Сумма по снимку');
check($changed['invoice'] === $base['invoice'], 'Документ не изменился вслед за предложением');
$revisions = [];
foreach ([9, 7, 8] as $i=>$qty) {
    $revisions[] = ['kind'=>'edit', 'revision'=>$i+1, 'at'=>'2026-12-27T18:00:00+03:00',
        'changes'=>[['type'=>'quantity', 'id'=>1, 'quantity'=>$qty]]];
    $replayed = Portal\Workflow::apply($changed, $revisions);
    check((bool)$replayed['invoice'] === ($qty === 8), 'Количество для согласования берётся из снимка счёта');
}
check($replayed['items'][0]['unitPriceKopecks'] === 203800, 'Согласованная цена восстановлена из счёта');
check($replayed['items'][0]['supplierName'] === $bill[0]['supplierName'], 'Восстановлено предложение на момент выставления счёта');
$paid = $order->view('delivered');
check($paid['totalKopecks'] === 13178600 && $paid['items'][0]['quantity'] === 8, 'Полученный товар соответствует оплате');
check($paid['items'][0]['unitPriceKopecks'] === 203800, 'Старая цена выдаётся по оплаченному документу');
check($paid['transfer']['items'][0]['unitPriceKopecks'] === 124505, 'Позднее предложение после отделения');
$db->exec('UPDATE invoice_lines SET price=1 WHERE order_no=853933 AND line_no=1');
rejects(RuntimeException::class, fn()=> $order->view('issued'), 'Сумма снимка должна совпадать с документом');
rejects(PDOException::class, fn()=> $db->exec("INSERT INTO offers VALUES ('853933',11,'EXAMPLE','Товар',10,NULL,3)"), 'Неизвестный номер строки');
$db->exec("UPDATE invoices SET pdf=CAST('broken' AS BLOB) WHERE order_no=853933");
check($order->verifiedPdf() === null, 'Повреждённый PDF недоступен для скачивания');
echo "OK: $count проверок\n";
