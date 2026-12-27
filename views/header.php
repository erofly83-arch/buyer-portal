<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#ffffff">
  <meta name="robots" content="noindex,nofollow">
  <title><?= $isList ? 'Мои заявки' : 'Заявка № '.h($order['number']) ?> · Кабинет покупателя</title>
  <link rel="icon" type="image/svg+xml" href="assets/mark.svg">
  <link rel="preload" href="assets/fonts/golos-cyrillic.woff2" as="font" type="font/woff2" crossorigin>
  <link rel="stylesheet" href="assets/portal.css?v=<?= h($cssVersion) ?>">
  <script defer src="assets/portal.js?v=<?= h($jsVersion) ?>"></script>
  <?php if (!$isList): ?><script defer src="assets/actions.js?v=<?= h($actionsVersion) ?>"></script><?php endif; ?>
</head>
<body data-revision="<?= $order['revision'] ?>" data-source-revision="<?= $order['sourceRevision'] ?? 0 ?>" data-list-stage="<?= h($listStage) ?>" data-order="<?= h($order['number']) ?>" data-stage="<?= h($stage) ?>">
<a class="skip" href="#main">К содержанию</a>
<header class="top">
  <div class="wrap bar">
    <a class="brand" href="<?= h(portalUrl($listStage, true)) ?>">
      <img src="assets/mark.svg" alt="" width="34" height="34">
      <span>Кабинет покупателя</span>
    </a>
    <?php if (!$archived && !$isFollowUp && !$isRepeat): ?>
    <nav class="demo" aria-label="Демонстрация этапов">
      <details class="stage-selector">
        <summary class="stage-button"><?= icon('layers') ?><span>Демо · Этапы<span class="wide"> заявки</span></span><?= icon('down', 15) ?></summary>
        <div class="stage-menu">
          <div class="menu-title">До оплаты</div>
          <?php foreach (Portal\Order::STAGES as $slug=>$label): ?>
            <?php if ($slug === 'packing'): ?><div class="menu-title">После оплаты</div><?php endif; ?>
            <a href="<?= h(portalUrl($slug, $isList)) ?>" <?= $stage === $slug ? 'aria-current="page"' : '' ?>>
              <span><?= h($slug === 'issued' ? 'Выставлен счёт' : $label) ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      </details>
    </nav>
    <?php endif; ?>
  </div>
</header>
