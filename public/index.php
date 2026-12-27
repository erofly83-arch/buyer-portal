<?php
declare(strict_types=1);

require __DIR__.'/../src/http.php';
require __DIR__.'/../src/ui.php';

methods('GET', 'HEAD');
$page = $_GET['page'] ?? 'order';
if (!in_array($page, ['order', 'requests'], true)) {
    fail(404, 'Такой страницы нет. Откройте текущую заявку.');
}
$isList = $page === 'requests';
if ($isList && isset($_GET['order'])) {
    fail(404, 'Откройте список заявок без номера.');
}
$model = orderModel();
$order = buyerView($model);
$history = $isList ? buyerHistory($model) : [];
$repeats = $isList ? buyerRepeats($model) : [];
$followUp = !empty($order['transfer'])
    ? buyerView(orderModel($order['transfer']['number']), 'matching')
    : null;
$cssVersion = substr(hash_file('sha256', __DIR__.'/assets/portal.css'), 0, 12);
$jsVersion = substr(hash_file('sha256', __DIR__.'/assets/portal.js'), 0, 12);
$actionsVersion = substr(hash_file('sha256', __DIR__.'/assets/actions.js'), 0, 12);
require __DIR__.'/../views/buyer.php';
