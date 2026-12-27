<?php
declare(strict_types=1);

require __DIR__.'/../src/http.php';

methods('GET', 'HEAD', 'POST');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    submitAction();
}
sendData(buyerView());
