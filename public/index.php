<?php
declare(strict_types=1);

require __DIR__.'/../src/http.php';
require __DIR__.'/../src/ui.php';

methods('GET', 'HEAD');
$order = buyerView();
require __DIR__.'/../views/buyer.php';
