<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#ffffff">
  <meta name="robots" content="noindex,nofollow">
  <title>Заявка № <?= h($order['number']) ?> · Кабинет покупателя</title>
  <link rel="icon" type="image/svg+xml" href="assets/mark.svg">
  <link rel="preload" href="assets/fonts/golos-cyrillic.woff2" as="font" type="font/woff2" crossorigin>
  <link rel="stylesheet" href="assets/portal.css">
  <script defer src="assets/portal.js"></script>
</head>
<body>
<a class="skip" href="#main">К содержанию</a>
<header class="top">
  <div class="wrap bar">
    <a class="brand" href="./">
      <img src="assets/mark.svg" alt="" width="34" height="34">
      <span>Кабинет покупателя</span>
    </a>
      <nav class="demo" aria-label="Демонстрация этапов">
        <details class="stage-selector">
          <summary class="stage-button"><?= icon('history') ?><span><span class="wide">Демо · </span>Этапы<span class="wide"> заявки</span></span><?= icon('down', 15) ?></summary>
          <div class="stage-menu">
            <div class="menu-title">Демонстрация этапов</div>
            <?php foreach (Portal\Order::STAGES as $slug=>$label): ?>
              <a href="<?= $slug === 'issued' ? './' : '?stage='.$slug ?>" <?= $active === $slug ? 'aria-current="page"' : '' ?>>
                <span><?= $label ?><small><?= ['received'=>'Только исходная заявка','matching'=>'Подобрано 3 из 10','issued'=>'Счёт на 9 позиций'][$slug] ?></small></span>
                <?= $active === $slug ? icon('done') : '' ?>
              </a>
            <?php endforeach; ?>
          </div>
        </details>
      </nav>
  </div>
</header>
