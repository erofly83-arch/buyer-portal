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

function orderNumber(): string
{
    $number = $_GET['order'] ?? Order::ORDER_NO;
    if (!is_string($number) || ($number !== Order::FOLLOW_UP && !preg_match('/^[0-9]{6}$/D', $number))) {
        throw new InputError('Такой заявки нет.');
    }
    return $number;
}

function orderModel(?string $number = null): Order
{
    $root = dirname(__DIR__);
    return new Order(Store::open($root), $number ?? orderNumber());
}

function requestedStage(): string
{
    $stage = $_GET['stage'] ?? match (orderNumber()) {
        Order::ORDER_NO=>'issued', Order::FOLLOW_UP=>'matching',
        default=>Order::isRepeat(orderNumber()) ? 'received' : 'delivered',
    };
    if (!is_string($stage) || !isset(Order::STAGES[$stage])) {
        fail(404, 'Такого этапа нет. Откройте текущую заявку.');
    }
    return $stage;
}


// The cookie is scoped to this application. No identifier goes into a shareable URL.
function buyerKey(bool $create = false): ?string
{
    static $key;
    if ($key !== null) {
        return $key;
    }
    $name = 'buyer_portal_demo';
    $cookie = $_COOKIE[$name] ?? '';
    if (!is_string($cookie) || !preg_match('/^[a-f0-9]{48}$/D', $cookie)) {
        if (!$create || $_SERVER['REQUEST_METHOD'] !== 'GET') {
            return null;
        }
        $cookie = bin2hex(random_bytes(24));
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/').'/';
        setcookie($name, $cookie, [
            'expires'=>time() + 604800, 'path'=>$dir, 'httponly'=>true, 'samesite'=>'Lax',
            'secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ]);
    }
    return $key = hash('sha256', $cookie);
}

function buyerView(?Order $model = null, ?string $stage = null): array
{
    $model ??= orderModel();
    $stage ??= requestedStage();
    $key = buyerKey(basename($_SERVER['SCRIPT_NAME']) === 'index.php' || isApi());
    $journal = $key ? Portal\Journal::open(dirname(__DIR__), $key) : null;
    $base = $journal ? $journal->base($model, $stage) : $model->view($stage);
    return Portal\Workflow::apply($base, $journal?->read($base) ?? []);
}

function submitAction(): never
{
    // Same-origin JSON only. No CORS preflight or cross-site form submission is supported.
    $key = buyerKey();
    if (!$key) {
        fail(403, 'Разрешите cookie для этой страницы и обновите её.');
    }
    if (($_SERVER['HTTP_X_PORTAL_ACTION'] ?? '') !== '1'
        || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin'
        || strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        fail(403, 'Откройте заявку и повторите действие.');
    }
    $raw = file_get_contents('php://input', false, null, 0, 32769);
    if (strlen($raw) > 32768) {
        fail(413, 'Слишком большой запрос.');
    }
    $input = json_decode($raw, true, 12);
    if (!is_array($input) || !is_string($input['action'] ?? null)) {
        fail(400, 'Не удалось прочитать действие.');
    }
    $model = orderModel();
    $stage = requestedStage();
    try {
        $journal = Portal\Journal::open(dirname(__DIR__), $key, true);
        sendData($journal->submit($model, $stage, $input));
    } catch (Portal\StaleOrder $e) {
        fail(409, $e->getMessage());
    } catch (DomainException $e) {
        fail(422, $e->getMessage());
    }
}

function buyerRepeats(Order $model): array
{
    $key = buyerKey();
    if (!$key) {
        return [];
    }
    return Portal\Journal::open(dirname(__DIR__), $key)?->repeats($model) ?? [];
}

function buyerHistory(Order $model): array
{
    $history = $model->history();
    $key = buyerKey();
    $journal = $key ? Portal\Journal::open(dirname(__DIR__), $key) : null;
    if (!$journal) {
        return $history;
    }
    foreach ($history as $i=>$past) {
        $events = $journal->read(['number'=>$past['number'], 'stage'=>'delivered']);
        if (!$events) {
            continue;
        }
        $old = new Order(Store::open(dirname(__DIR__)), $past['number']);
        $view = Portal\Workflow::apply($old->view('delivered'), $events);
        $history[$i]['hasReturn'] = (bool)$view['returns'];
        $history[$i]['returnTotalKopecks'] = $view['returnTotalKopecks'];
        $history[$i]['canReturn'] = $view['canReturn'];
    }
    return $history;
}
