<?php
declare(strict_types=1);

use Portal\{Order,Store};

require __DIR__.'/../src/start.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$file = $argv[1] ?? __DIR__.'/../var/orders.sqlite';
if (file_exists($file)) {
    fwrite(STDERR, "Файл уже существует. Выберите новое имя, чтобы сохранить старую базу.\n");
    exit(1);
}
if (!is_dir(dirname($file))) {
    mkdir(dirname($file), 0700, true);
}
$db = Store::connect($file);
$dir = __DIR__.'/../data';
Store::seed($db, $dir);
$model = new Order($db);
if (!$model->verifiedPdf()) {
    throw new RuntimeException('Проверьте оригинал PDF.');
}
$view = $model->view('issued');
printf("Создана учебная база. Заявка № %s, строк %d, из них в счёте %d.\n",
    $view['number'], $view['totalCount'], count($view['invoice']['lines']));
