<?php
declare(strict_types=1);

$stage = $order['stage'];
$archived = $order['archived'];
$isFollowUp = isset($order['parentNumber']);
$isRepeat = isset($order['repeatedFrom']);
$canRepeat = $stage === 'delivered';
$origin = $_GET['from'] ?? null;
$fromParent = is_string($origin) && isset(Portal\Order::STAGES[$origin]) ? $origin : 'issued';
$listStage = $archived || $isRepeat ? $fromParent : $stage;
if ($isFollowUp) {
    $listStage = in_array($fromParent, ['packing','partial','shipped','delivered'], true) ? $fromParent : 'packing';
}
$sourceUrl = $isRepeat ? ($order['repeatedFrom'] === Portal\Order::ORDER_NO ? portalUrl('delivered')
    : '?'.http_build_query(['order'=>$order['repeatedFrom'],'from'=>$listStage])) : null;
$transfer = $order['transfer'] ?? null;
$followUpUrl = $transfer ? '?'.http_build_query(['order'=>$transfer['number'],'from'=>$stage]) : null;
$count = $order['processedCount'];
$total = $order['totalCount'];
$invoice = $order['invoice'];
$complete = $count === $total;
$paid = ($invoice['payment'] ?? null) === 'paid';
$paymentText = $paid ? 'Оплачен' : 'Не оплачен';
$sent = $order['shippedCount'];
$payer = $order['payer'];
$pending = $total - $count;
$invoiced = count($invoice['lines'] ?? []);
// One dispatch step covers both partial and complete shipment of the invoiced items.
$dispatchKey = $stage === 'partial' ? 'partial' : 'shipped';
$statusName = orderStatus($order);
$cancelled = $order['state'] === 'cancelled';
$cancelRequested = $order['state'] === 'cancel_requested';
$reissue = $order['state'] === 'reissue';
$undo = $order['undo'];
$events = $order['events'];
$issuedCount = $total + count($transfer['items'] ?? []);
$invoiceStage = $invoiced && $invoiced < $issuedCount ? "Счёт на $invoiced из $issuedCount" : 'Счёт готов';
$steps = [
    'received'=>'Принята',
    'matching'=>Portal\Order::STAGES['matching'],
    'issued'=>$reissue ? 'Пересчёт' : ($invoice ? $invoiceStage : 'Счёт'),
    'packing'=>'Комплектация',
    $dispatchKey=>$sent && $sent === $invoiced ? 'Отгружено' : 'Отгрузка',
    'delivered'=>$stage === 'delivered' ? 'Получено' : 'Получение',
];
$upcoming = ['matching'=>'Далее', 'issued'=>'После подбора', 'packing'=>'После оплаты', $dispatchKey=>'После сборки', 'delivered'=>'После отгрузки'];
// Display numbers follow the visible sort. Permanent IDs still point to the source items.
$rows = $order['items'];
$priority = ['review'=>0, 'pending'=>1, 'matched'=>2];
usort($rows, static fn($a, $b) => $priority[$a['status']] <=> $priority[$b['status']]);
$waiting = $pending ? $rows[0] : null;
$currentStep = array_search($stage, array_keys($steps), true);
$shipping = shippingGroups($order['items']);
$review = count(array_filter($rows, static fn($i) => $i['status'] === 'review'));
$filters = ['all'=>['Все', $total]];
if ($invoice && $invoiced < $total) {
    $filters['invoiced'] = ['В счёте', $invoiced];
} elseif (!$invoice && $count && $pending) {
    $filters['matched'] = ['Подобрано', $count];
}
if ($pending > $review && ($count || $review)) {
    $filters['pending'] = ['В подборе', $pending - $review];
}
if ($review && $review < $total) {
    $filters['review'] = ['На согласовании', $review];
}
if ($invoice && $invoiced < $count) {
    $filters['extra'] = ['Вне счёта', $count - $invoiced];
}
if ($cancelled) {
    $filters = [];
}
require __DIR__.'/header.php';
?>
<main class="wrap main" id="main">
  <?php if (!$isList || $stage !== 'issued'): ?>
    <nav class="order-links" aria-label="Навигация по заявкам">
      <?php if (!$isList): ?>
        <a class="back-link" href="<?= h(portalUrl($listStage, true)) ?>"><?= icon('back',16) ?> Мои заявки</a>
      <?php endif; ?>
      <?php if (!$isList): ?>
        <span class="nav-actions">
          <button type="button" class="action-link" data-open="history"><?= icon('history',17) ?>История</button>
          <button type="button" class="action-link" data-open="manager"><?= icon('message',17) ?>Менеджер</button>
        </span>
      <?php endif; ?>
      <?php if ($isRepeat): ?>
        <a class="latest" href="<?= h($sourceUrl) ?>">Из заказа № <?= h($order['repeatedFrom']) ?> <?= icon('next',16) ?></a>
      <?php elseif ($isFollowUp): ?>
        <a class="latest" href="<?= h(portalUrl($listStage)) ?>">К заявке № <?= h($order['parentNumber']) ?> <?= icon('next',16) ?></a>
      <?php elseif ($stage !== 'issued'): ?>
        <a class="latest" href="<?= h(portalUrl('issued', $isList)) ?>"><?= $isList ? 'Текущие заявки' : 'К текущей заявке' ?> <?= icon('next',16) ?></a>
      <?php endif; ?>
    </nav>
  <?php endif; ?>
  <div class="title-row">
    <h1><?= $isList ? 'Мои заявки' : 'Заявка №&nbsp;'.h($order['number']) ?></h1>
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
      </section>
    </details>
  </div>

  <?php if ($isList): ?>
    <?php require __DIR__.'/requests.php'; ?>
  <?php else: ?>
    <?php if ($undo || $cancelRequested || $order['returns']): ?>
      <div class="status-line <?= h($undo['kind'] ?? '') ?>">
        <span><?php if ($order['returns']): ?>
          <?php if (count($order['returns']) === 1): ?>Возврат № <?= h($order['returns'][0]['number']) ?> на рассмотрении<?php else: ?>Возвраты на рассмотрении<?php endif; ?> · <?= money($order['returnTotalKopecks']) ?>
        <?php elseif ($cancelRequested): ?>
          Запрос на отмену у менеджера. Оплата пока не изменилась.
        <?php elseif ($cancelled): ?>
          <?= h(stageTime($order['cancellation']['at'])) ?>
        <?php else: ?>
          Изменения сохранены
        <?php endif; ?></span>
        <?php if ($undo): ?>
          <button type="button" class="action-link" data-open="undo"><?= icon('undo',16) ?><?= h(undoTitle($undo['kind'])) ?></button>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php if ($cancelled): ?>
      <section class="closed-note" aria-labelledby="status">
        <h2 id="status">Заказ отменён</h2>
        <p><?= h($order['cancellation']['reason'] === 'Другая причина' ? $order['cancellation']['comment'] : $order['cancellation']['reason'].($order['cancellation']['comment'] ? '. '.$order['cancellation']['comment'] : '')) ?></p>
        <p class="muted"><?= $order['previousInvoice'] ? 'Прежний счёт не действует. ' : '' ?>Отгрузки не будет.</p>
      </section>
    <?php else: ?>
    <div class="overview<?= $invoice || $reissue ? '' : ' preliminary' ?>">
      <ol class="steps" aria-label="Обработка заявки">
        <?php foreach (array_keys($steps) as $index => $key):
            $past = $index < $currentStep;
            $activeStep = $index === $currentStep;
            $date = $reissue && $key === 'issued' ? $order['previousInvoice']['at'] : ($order['demoDates'][$key] ?? null);
        ?>
          <li class="<?= $past ? 'passed' : ($activeStep ? 'now' : 'later') ?>"<?= $activeStep ? ' aria-current="step"' : '' ?>>
            <span class="step-name"><?php if ($past): ?><span class="sr">Пройдено. </span><?php endif; ?><?= h($steps[$key]) ?></span>
            <?php if ($date): ?>
              <time datetime="<?= h($date) ?>"><?= h(stageTime($date)) ?></time>
            <?php else: ?>
              <span class="upcoming"><?= $upcoming[$key] ?></span>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ol>
      <section class="progress" aria-labelledby="status">
        <?php if ($reissue || $review): ?>
          <h2 id="status"><?= $review ? 'Проверяем количество' : 'Обновляем состав заказа' ?></h2>
          <p><?= $review ? 'Уточним цену и срок для изменённых позиций.' : 'Учтём оставшиеся позиции в новом счёте.' ?></p>
        <?php elseif ($isFollowUp && !$count): ?>
          <h2 id="status">Подбираем <?= posCount($total, 'object') ?></h2>
        <?php elseif (!$count && $stage === 'received'): ?>
          <h2 id="status">Получили вашу заявку</h2>
          <p>Проверим <?= posCount($total, 'object') ?> и подберём товары.</p>
        <?php elseif (!$invoice): ?>
          <h2 id="status"><?= $count ? 'Подобрано '.$count.' из '.posCount($total, 'of') : 'Подбираем товары' ?></h2>
          <p><?= $complete ? 'Проверьте предложения. Готовим счёт.' : 'Уточняем цены и сроки.' ?></p>
        <?php elseif ($archived): ?>
          <h2 id="status">Товар получен</h2>
          <p><?= $order['returns'] ? 'Менеджер проверит заявку на возврат. Решение появится в истории.' : 'Все позиции оплачены и получены.' ?></p>
        <?php else: ?>
          <h2 id="status"><?= match ($stage) {
              'packing'=>'Собираем '.posCount($invoiced, 'object').' по счёту',
              'partial'=>"Отгружено $sent из $invoiced позиций счёта",
              'shipped'=>'Все позиции счёта отгружены',
              'delivered'=>'Получены все '.posCount($invoiced).' по счёту',
              default=>'Отгрузка после оплаты',
          } ?></h2>
          <div class="shipments">
            <?php foreach ($shipping as $when => $group):
                $shippedAt = $group['shippedAt'];
                $label = $shippedAt ? 'Отгружено '.stageTime($shippedAt) : 'Отгрузка через '.eta($when);
            ?>
              <a class="shipment" href="#item-<?= $group['first'] ?>" data-eta="<?= h($when) ?>" data-label="<?= h($label) ?>">
                <?php if ($paid): ?><small><?= $shippedAt ? 'Отгружено' : 'Срок после оплаты' ?></small><?php endif; ?>
                <strong><?= $shippedAt ? h(stageTime($shippedAt)) : h(eta($when)) ?></strong>
                <span><?= posCount($group['count']) ?> <?= icon('next',16) ?></span>
              </a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>
      <section class="invoice" aria-label="Сведения о счёте">
        <?php if ($reissue): ?>
          <h2>Готовим новый счёт</h2>
          <div class="invoice-core">
            <?php if ($count): ?>
              <div class="amount"><strong><?= money($order['totalKopecks']) ?></strong><span>За <?= posCount($count, 'object') ?> с ценой</span></div>
            <?php else: ?>
              <span class="muted">Уточняем сумму</span>
            <?php endif; ?>
            <?php require __DIR__.'/download.php'; ?>
          </div>
        <?php elseif ($invoice): ?>
          <div class="invoice-top">
            <h2>Счёт № <?= h($invoice['number']) ?></h2>
            <div class="payment-state">
              <span class="payment"><?= $paymentText ?></span>
              <?php if ($invoice['demoPaidAt']): ?><time datetime="<?= h($invoice['demoPaidAt']) ?>"><?= h(stageTime($invoice['demoPaidAt'])) ?></time><?php endif; ?>
            </div>
          </div>
          <div class="invoice-core">
            <div class="amount">
              <strong><?= money($invoice['amount']) ?></strong>
              <span>За <?= $invoiced === $total ? posCount($invoiced, 'object') : $invoiced.' из '.posCount($total, 'of') ?></span>
            </div>
            <?php require __DIR__.'/download.php'; ?>
          </div>
        <?php else: ?>
          <h2><?= $count ? 'Предварительная сумма' : 'Счёт пока не выставлен' ?></h2>
          <?php if ($count): ?>
            <div class="amount"><strong><?= money($order['totalKopecks']) ?></strong><span>За <?= posCount($count, 'object') ?></span></div>
            <p class="hint">Сумма изменится по мере подбора. Счёта пока нет.</p>
          <?php else: ?>
            <?php if (!$isFollowUp): ?><p class="muted">Выставим после подбора товаров.</p><?php endif; ?>
          <?php endif; ?>
        <?php endif; ?>
      </section>
    </div>
    <?php endif; ?>

    <section class="products" aria-labelledby="positions">
      <div class="list-tools">
        <div>
          <div class="item-head<?= $canRepeat ? ' received-head' : '' ?>">
            <h2 id="positions"><?= $cancelled ? 'Состав на момент отмены' : 'Позиции заявки' ?></h2>
            <?php if ($canRepeat): ?>
              <button type="button" class="action-link change" data-open="repeat"><?= icon('repeat',16) ?>Повторить заказ</button>
            <?php endif; ?>
            <?php if ($order['canEdit']): ?>
              <button type="button" class="action-link change" data-open="edit" aria-label="Изменить состав заявки"><?= icon('pencil',16) ?>Изменить</button>
            <?php elseif ($order['canReturn']): ?>
              <button type="button" class="action-link change" data-open="return"><?= icon('undo',16) ?>Оформить возврат</button>
            <?php endif; ?>
          </div>
          <?php if ($review && !$cancelled): ?>
            <p class="list-note">На согласовании <?= posCount($review) ?>. В сумме учтены только подтверждённые товары.</p>
          <?php elseif ($transfer): ?>
            <p class="list-note"><?= posCount(count($transfer['items'])) ?> вне счёта · <a class="transfer-link" href="<?= h($followUpUrl) ?>">Заявка № <?= h($transfer['number']) ?></a> · <?= $followUp['state'] === 'cancelled' ? 'Отменена' : 'В подборе' ?></p>
          <?php elseif ($invoice && $pending): ?>
            <p class="list-note"><?= posCount($pending) ?> в подборе. <?= singlePosition($pending) ? 'В счёт она не входит.' : 'В счёт они не входят.' ?> После оплаты продолжим подбор отдельно.</p>
          <?php elseif ($invoice && $invoiced < $count): ?>
            <p class="list-note">В счёте <?= $invoiced ?> из <?= posCount($total, 'of') ?>. Сумма выставленного счёта не изменилась.</p>
          <?php endif; ?>
        </div>
        <?php if (count($filters) > 1 || count($shipping) > 1): ?>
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
              <th scope="col" title="Номер в списке">№</th><th scope="col">Вы запросили</th><th scope="col">Предложение поставщика</th>
              <th scope="col" class="number">Кол-во</th><th scope="col" class="number">Цена за шт.</th>
              <th scope="col" class="number">Сумма</th><th scope="col" class="eta">Отгрузка<?php if (!$sent): ?><br><span>после оплаты</span><?php endif; ?></th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($rows as $rowIndex => $row):
              $ready = $row['status'] === 'matched';
              $group = lineGroup($row, $invoice !== null);
              $id = $row['id'];
              $note = changeNote($row);
          ?>
            <tr id="item-<?= $id ?>"<?= $note ? ' class="changed"' : '' ?> data-group="<?= $group ?>" data-eta="<?= h($row['shippingEta'] ?? '') ?>" data-sum="<?= $row['lineTotalKopecks'] ?? '' ?>"
                data-billed-sum="<?= $row['invoiceLine']['lineTotalKopecks'] ?? '' ?>">
              <td class="num"><span class="mobile">№ </span><span class="ordinal"><?= $rowIndex + 1 ?></span></td>
              <th scope="row" class="client"><span class="sr mobile">Вы запросили </span><?= productName($row['clientName']) ?><?php if ($note): ?><small class="change-note"><?= h($note) ?></small><?php endif; ?></th>
              <?php if ($ready): ?>
                <td class="offer">
                  <span class="mobile label"><?= icon('pair',16) ?> Предложение поставщика</span>
                  <?= lineValue($row, 'supplierName') ?>
                  <small>Арт. <?= h($row['supplierSku']) ?><?php if ($group === 'extra'): ?> <b>Вне счёта</b><?php endif; ?></small>
                  <?php if (isset($row['returnable']) && $row['returnable'] < ($row['invoiceLine']['quantity'] ?? 0)): ?>
                    <small>К возврату <?= $row['invoiceLine']['quantity'] - $row['returnable'] ?>&nbsp;<?= h($row['unit']) ?></small>
                  <?php endif; ?>
                </td>
              <?php elseif ($group === 'review'): ?>
                <td class="offer">
                  <span class="waiting"><?= icon('clock',16) ?> <?= $cancelled ? 'Было на согласовании' : 'На согласовании' ?></span>
                  <small><?= productName($row['supplierName']) ?> · <?= h($row['supplierSku']) ?></small>
                </td>
              <?php else: ?>
                <td class="offer">
                  <span class="waiting"><?= icon('clock',16) ?> <?= $cancelled ? 'Без предложения' : ($stage === 'received' ? 'Ожидает подбора' : 'В подборе') ?></span>
                  <?php if (!$cancelled && $invoice): ?><small>В счёт не входит</small><?php endif; ?>
                </td>
              <?php endif; ?>
              <td class="qty number"><?= lineValue($row, 'quantity') ?> <?= h($row['unit']) ?></td>
              <?php if ($ready): ?>
                <td class="price number"><span class="mobile" aria-hidden="true">× </span><?= lineValue($row, 'unitPriceKopecks') ?></td>
                <td class="sum number"><?= lineValue($row, 'lineTotalKopecks') ?></td>
                <td class="eta">
                  <?php if ($cancelled): ?>
                    Отгрузка отменена
                  <?php elseif ($row['shippedAt']): ?>
                    <span class="dispatch-date">Отгружено <time datetime="<?= h($row['shippedAt']) ?>"><?= h(stageTime($row['shippedAt'])) ?></time></span>
                  <?php elseif ($row['shippingEta']): ?>
                    <span class="mobile">Отгрузка </span><?= h(eta($row['shippingEta'])) ?><span class="mobile"> после оплаты</span>
                  <?php else: ?>
                    Срок уточняется
                  <?php endif; ?>
                </td>
              <?php else: ?>
                <td class="unknown" colspan="3"><?= $cancelled ? 'Цена не определена' : ($group === 'review' ? 'Проверяем цену и срок для нового количества' : ($count === 0 ? 'Цена и срок появятся после подбора' : 'Уточняем цену и срок отгрузки')) ?></td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <div class="list-total" data-summary="all"<?= $count ? '' : ' hidden' ?>>
          <span><?= $cancelled ? 'Сумма до отмены' : ($complete ? 'Итого по заявке' : ($count ? 'Итого за '.posCount($count, 'object') : 'Ожидаем цены')) ?><?php if (!$cancelled && !$complete && $count): ?><small>Итог может измениться после подбора</small><?php endif; ?></span>
          <?php if ($count): ?><strong><?= money($order['totalKopecks']) ?></strong><?php endif; ?>
        </div>
        <div class="list-total" data-summary="filtered" hidden><span></span><strong></strong></div>
      </div>
      <div class="below">
        <a href="#main">К началу заявки ↑</a>
        <?php if ($order['canCancel']): ?>
          <button type="button" class="action-link danger" data-open="cancel"><?= $paid ? 'Запросить отмену' : 'Отменить заказ' ?></button>
        <?php endif; ?>
      </div>
    </section>
    <?php require __DIR__.'/actions.php'; ?>
  <?php endif; ?>
</main>
</body>
</html>
