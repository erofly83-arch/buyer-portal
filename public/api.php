<?php
declare(strict_types=1);

require __DIR__.'/../src/http.php';

methods('GET', 'HEAD');
sendData(buyerView());
