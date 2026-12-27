<?php
declare(strict_types=1);

$stage = $order['stage'];
$count = $order['processedCount'];
$total = $order['totalCount'];
$invoice = $order['invoice'];
$complete = $count === $total;
$active = $stage;
$payer = $order['payer'];
$pending = $total - $count;
$invoiced = count($invoice['lines'] ?? []);
$steps = ['received'=>'Принята', 'matching'=>$invoice ? 'Предложение' : 'Подбор', 'issued'=>$invoice ? 'Счёт готов' : 'Счёт'];
$currentStep = array_search($stage, array_keys($steps), true);
$shipping = shippingGroups($order['items']);
$filters = ['all'=>['Все', $total]];
if ($invoice) {
    $filters['invoiced'] = ['В счёте', $invoiced];
} elseif ($count) {
    $filters['matched'] = ['Подобрано', $count];
}
if ($pending > 0 && $count) {
    $filters['pending'] = ['В подборе', $pending];
} elseif ($invoice && $invoiced < $count) {
    $filters['extra'] = ['Вне счёта', $total - $invoiced];
}
require __DIR__.'/header.php';
?>
<main class="wrap main" id="main">
  <?php if ($stage !== 'issued'): ?>
    <div class="notice demo-notice">
      <span>Демо · <?= h(Portal\Order::STAGES[$stage]) ?></span>
      <a href="./">К текущей заявке <?= icon('next',16) ?></a>
    </div>
  <?php endif; ?>
  <div class="title-row">
    <h1>Заявка №&nbsp;<?= h($order['number']) ?></h1>
    <details class="payer">
      <summary><?= icon('business',19) ?><span><?= h($payer['name']) ?></span><span class="requisites">Реквизиты <?= icon('down',15) ?></span></summary>
      <section class="payer-detail" aria-label="Реквизиты плательщика">
        <h2>Плательщик</h2>
        <p><?= h($payer['name']) ?></p>
        <dl>
          <?php foreach (['inn'=>'ИНН','kpp'=>'КПП','address'=>'Адрес','email'=>'Почта'] as $key=>$name): ?>
            <div><dt><?= $name ?></dt><dd><?= h($payer[$key]) ?></dd></div>
          <?php endforeach; ?>
        </dl>
        <small>Учебные реквизиты. Не для платежей.</small>
      </section>
    </details>
  </div>

  <div class="overview<?= $invoice ? '' : ' preliminary' ?>">
    <ol class="steps" aria-label="Обработка заявки">
      <?php foreach (array_values($steps) as $index => $label):
          $past = $index < $currentStep;
          $activeStep = $index === $currentStep;
      ?>
        <li class="<?= $past ? 'passed' : ($activeStep ? 'now' : 'later') ?>"<?= $activeStep ? ' aria-current="step"' : '' ?>>
          <span class="step-marker" aria-hidden="true"><?= $past ? icon('done', 14) : $index+1 ?></span>
          <?php if ($past): ?><span class="sr">Пройдено. </span><?php endif; ?><?= h($label) ?>
        </li>
      <?php endforeach; ?>
    </ol>
    <section class="progress" aria-labelledby="status">
      <?php if (!$count): ?>
        <h2 id="status">Получили вашу заявку</h2>
        <p>Проверим <?= posCount($total) ?> и подберём товары. Пока от вас ничего не требуется.</p>
      <?php elseif (!$invoice): ?>
        <h2 id="status">Подобрано <?= $count ?> из <?= $total ?> позиций</h2>
        <p>Можно сверить первые предложения. Остальные товары ещё подбираем, затем подготовим счёт.</p>
      <?php else: ?>
        <h2 id="status">Отгрузка после оплаты</h2>
        <div class="shipments">
          <?php foreach ($shipping as $when => $group): ?>
            <a class="shipment" href="#item-<?= $group['first'] ?>" data-eta="<?= h($when) ?>">
              <strong><?= h(eta($when)) ?></strong>
              <span><?= posCount($group['count']) ?> <?= icon('next',16) ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
    <section class="invoice" aria-label="Сведения о счёте">
      <?php if ($invoice): ?>
        <div class="invoice-top">
          <h2>Счёт № <?= h($invoice['number']) ?></h2>
          <span class="payment <?= $invoice['payment'] === 'paid' ? 'paid' : '' ?>"><?= $invoice['payment'] === 'paid' ? 'Оплачен' : 'Не оплачен' ?></span>
        </div>
        <div class="invoice-core">
          <div class="amount">
            <strong><?= money($invoice['amount']) ?></strong>
            <span>За <?= posCount($invoiced) ?></span>
          </div>
          <a class="button download" href="<?= h($invoice['url']) ?>" download="<?= h($invoice['number']) ?>.pdf">
            <?= icon('download',20) ?><span>Скачать счёт</span><span class="format">PDF</span>
          </a>
        </div>
        <p class="hint">Сверьте товары и цены. Учебный счёт оплачивать не нужно.</p>
        <p class="error download-error" role="alert" hidden>Не удалось скачать счёт. Попробуйте ещё раз.</p>
      <?php else: ?>
        <h2><?= $count ? 'Предварительная сумма' : 'Счёт пока не выставлен' ?></h2>
        <?php if ($count): ?>
          <div class="amount"><strong><?= money($order['totalKopecks']) ?></strong><span>За <?= posCount($count) ?></span></div>
          <p class="hint">Сумма изменится по мере подбора. Счёта пока нет.</p>
        <?php else: ?>
          <p class="muted">Здесь появятся сумма предложения и ссылка для скачивания PDF.</p>
        <?php endif; ?>
      <?php endif; ?>
    </section>
  </div>

  <section class="products" aria-labelledby="positions">
    <div class="list-tools">
      <div>
        <h2 id="positions"><?= $invoice ? 'Позиции заявки' : 'Позиции заявки' ?></h2>
        <?php if ($invoice && $pending): ?>
          <p class="list-note">Подобрано <?= $count ?> из <?= $total ?> позиций. Сумма заявки ещё может измениться.</p>
        <?php elseif ($invoice && $invoiced < $count): ?>
          <p class="list-note">В счёте <?= $invoiced ?> из <?= posCount($total) ?>. Сумма выставленного счёта не изменилась.</p>
        <?php endif; ?>
      </div>
      <?php if (count($filters) > 1): ?>
        <div class="filters" role="group" aria-label="Показать позиции" hidden>
          <?php foreach ($filters as $key=>[$label,$n]): ?>
            <button type="button" class="filter" data-filter="<?= $key ?>" aria-pressed="<?= $key === 'all' ? 'true' : 'false' ?>"><?= $label ?> <span><?= $n ?></span></button>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
    <div class="eta-selection" hidden>
      <span></span><button type="button">Показать все</button>
    </div>
    <span class="sr" id="filter-info" role="status"></span>
    <div class="table-wrap">
      <table class="items" aria-labelledby="positions">
        <colgroup><col class="c-num"><col class="c-client"><col class="c-supplier"><col class="c-qty"><col class="c-price"><col class="c-sum"><col class="c-eta"></colgroup>
        <thead>
          <tr>
            <th scope="col">№</th><th scope="col">Вы запросили</th><th scope="col">Предложение поставщика</th>
            <th scope="col" class="number">Кол-во</th><th scope="col" class="number">Цена за шт.</th>
            <th scope="col" class="number">Сумма</th><th scope="col" class="eta">Отгрузка<br><span>после оплаты</span></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($order['items'] as $row):
            $ready = $row['status'] === 'matched';
            $group = lineGroup($row, $invoice !== null);
            $id = $row['id'];
        ?>
          <tr id="item-<?= $id ?>" data-group="<?= $group ?>" data-eta="<?= h($row['shippingEta'] ?? '') ?>" data-sum="<?= $row['lineTotalKopecks'] ?? '' ?>">
            <td class="num"><span class="mobile">№ </span><?= $id ?></td>
            <th scope="row" class="client"><span class="sr mobile">Вы запросили </span><?= productName($row['clientName']) ?></th>
            <?php if ($ready): ?>
              <td class="offer">
                <span class="mobile label"><?= icon('pair',16) ?> Предложение поставщика</span>
                <?= productName($row['supplierName']) ?>
                <small>Арт. <?= h($row['supplierSku']) ?><?php if ($group === 'extra'): ?> <b>Вне счёта</b><?php endif; ?></small>
              </td>
            <?php else: ?>
              <td class="offer">
                <span class="waiting"><?= icon('clock',16) ?> <?= $count === 0 ? 'Ожидает подбора' : 'Подбираем товар' ?></span>
                <small><?= $invoice ? 'В счёт не входит' : 'Предложения пока нет' ?></small>
              </td>
            <?php endif; ?>
            <td class="qty number"><?= $row['quantity'] ?>&nbsp;<?= h($row['unit']) ?></td>
            <?php if ($ready): ?>
              <td class="price number"><span class="mobile" aria-hidden="true">× </span><?= money($row['unitPriceKopecks']) ?></td>
              <td class="sum number"><?= money($row['lineTotalKopecks']) ?></td>
              <td class="eta"><span class="mobile">Отгрузка </span><?= $row['shippingEta'] ? h(eta($row['shippingEta'])) : 'Срок уточняется' ?><?php if ($row['shippingEta']): ?><span class="mobile"> после оплаты</span><?php endif; ?></td>
            <?php else: ?>
              <td class="unknown" colspan="3"><?= $count === 0 ? 'Цена и срок появятся после подбора' : 'Уточняем цену и срок отгрузки' ?></td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <div class="list-total" data-summary="all">
        <span><?= $complete ? 'Итого по заявке' : ($count ? 'Итого за '.posCount($count) : 'Ожидаем цены') ?></span>
        <?php if ($count): ?><strong><?= money($order['totalKopecks']) ?></strong><?php endif; ?>
      </div>
      <div class="list-total" data-summary="filtered" hidden><span></span><strong></strong></div>
    </div>
    <div class="below">
      <a href="#main">К началу заявки ↑</a>
      <a class="table-download" href="table.php?stage=<?= h($stage) ?>" download><?= icon('download',17) ?> <span>Скачать таблицу</span> <small>CSV</small></a>
    </div>
  </section>
</main>
</body>
</html>
