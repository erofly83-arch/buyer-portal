<?php
declare(strict_types=1);

require __DIR__.'/../src/http.php';

methods('GET', 'HEAD');
$model = orderModel();
$order = buyerView($model);
if ($order['previousInvoice'] || $order['state'] === 'cancelled') {
    fail(410, 'Счёт больше не действует. Откройте заявку, чтобы проверить её статус.');
}
$invoice = $order['invoice'];
if (!$invoice) {
    fail(404, 'На этом этапе счёт ещё не выставлен.');
}
$pdf = $model->verifiedPdf();
if (!$pdf) {
    fail(503, 'Счёт пока недоступен. Попробуйте скачать его позже.');
}
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="'.$invoice['number'].'.pdf"');
header('Content-Length: '.strlen($pdf));
if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    echo $pdf;
}
