<?php
declare(strict_types=1);

use Portal\{Order, Store, InputError};

require_once __DIR__.'/start.php';

ini_set('display_errors', '0');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:");

function isApi(): bool
{
    return basename($_SERVER['SCRIPT_NAME']) === 'api.php';
}

function sendData(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

function fail(int $status, string $message): never
{
    if (isApi()) {
        sendData(['error'=>$message], $status);
    }
    http_response_code($status);
    require __DIR__.'/../views/error.php';
    exit;
}

set_exception_handler(static function (Throwable $e): void {
    if ($e instanceof InputError) {
        fail(404, $e->getMessage());
    }
    error_log('[portal] '.$e::class.' in '.basename($e->getFile()).':'.$e->getLine());
    fail(503, 'Сервис временно недоступен. Попробуйте ещё раз позже.');
});

function methods(string ...$allowed): void
{
    if (!in_array($_SERVER['REQUEST_METHOD'], $allowed, true)) {
        header('Allow: '.implode(', ', $allowed));
        fail(405, 'Такое действие недоступно.');
    }
}

function orderModel(): Order
{
    $root = dirname(__DIR__);
    return new Order(Store::open($root));
}

function requestedStage(): string
{
    $stage = $_GET['stage'] ?? 'issued';
    if (!is_string($stage) || !isset(Order::STAGES[$stage])) {
        fail(404, 'Такого этапа нет. Откройте текущую заявку.');
    }
    return $stage;
}

function buyerView(): array
{
    return orderModel()->view(requestedStage());
}
