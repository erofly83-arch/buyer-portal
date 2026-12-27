<?php
$received = $stage === 'delivered';
$mainGroup = $cancelled ? 'cancelled' : ($received && !$order['returns'] ? 'received' : 'current');
$followUpGroup = $followUp ? ($followUp['state'] === 'cancelled' ? 'cancelled' : 'current') : null;
$labels = ['current'=>'В работе', 'received'=>'Полученные заказы', 'cancelled'=>'Отменённые'];
$groups = array_fill_keys(array_keys($labels), []);
foreach ($history as $past) {
    $groups[empty($past['hasReturn']) ? 'received' : 'current'][] = $past;
}
foreach ($labels as $key=>$label):
    $groupRows = $groups[$key];
    $copies = array_filter($repeats, static fn($copy) => ($copy['state'] === 'cancelled' ? 'cancelled' : 'current') === $key);
    if ($mainGroup !== $key && $followUpGroup !== $key && !$groupRows && !$copies) continue;
?>
<section data-list="<?= $key ?>" class="requests-group<?= $key === 'received' ? ' history' : '' ?>" aria-labelledby="group-<?= $key ?>">
  <h2 class="group-title" id="group-<?= $key ?>"><?= $label ?></h2>
  <?php foreach ($copies as $copy):
      $copyUrl = '?'.http_build_query(['order'=>$copy['number'], 'from'=>$stage]);
  ?>
    <div class="followup-entry repeat-entry">
      <div class="request-data">
        <a class="open-followup" href="<?= h($copyUrl) ?>">Заявка №&nbsp;<?= h($copy['number']) ?> <?= icon('next',16) ?></a>
        <p>Повтор заказа № <?= h($copy['repeatedFrom']) ?></p>
      </div>
      <div class="request-data">
        <strong><?= h(orderStatus($copy)) ?></strong>
        <p><?= h(stageTime($copy['cancellation']['at'] ?? $copy['demoDates']['received'])) ?></p>
      </div>
      <div class="request-data">
        <strong><?= posCount($copy['totalCount']) ?></strong>
        <p><?= $copy['cancellation'] ? h($copy['cancellation']['reason']) : (singlePosition($copy['totalCount']) ? 'Ожидает подбора' : 'Ожидают подбора') ?></p>
      </div>
      <a class="view-order" href="<?= h($copyUrl) ?>">Открыть заявку <?= icon('next',17) ?></a>
    </div>
  <?php endforeach; ?>
  <?php if ($mainGroup === $key): ?>
  <section class="request-entry" aria-labelledby="request-number">
    <div class="request-data">
      <h3 id="request-number"><a class="open-order" href="<?= h(portalUrl($stage)) ?>">Заявка №&nbsp;<?= h($order['number']) ?> <?= icon('next',18) ?></a></h3>
      <p>Принята <time datetime="<?= h($order['demoDates']['received']) ?>"><?= h(stageTime($order['demoDates']['received'])) ?></time></p>
      <?php if ($canRepeat): ?><a class="repeat-order" href="<?= h(portalUrl($stage)) ?>#repeat">Повторить заказ</a><?php endif; ?>
    </div>
    <div class="request-data">
      <strong><?= h($statusName) ?></strong>
      <?php if ($order['cancellation']): ?>
        <p><?= h($order['cancellation']['reason']) ?> · <?= h(stageTime($order['cancellation']['at'])) ?></p>
      <?php elseif ($order['returns']): ?>
        <p>К возврату <?= money($order['returnTotalKopecks']) ?></p>
      <?php elseif ($received): ?>
        <p><?= h(stageTime($order['demoDates']['delivered'])) ?></p>
      <?php elseif ($stage === 'partial'): ?>
        <p>Отправлено <?= $sent ?> из <?= posCount($invoiced, 'of') ?> счёта</p>
      <?php elseif ($review): ?>
        <p>На согласовании <?= posCount($review) ?></p>
      <?php elseif ($pending && ($count || $stage === 'matching')): ?>
        <p>В подборе <?= posCount($pending) ?></p>
      <?php else: ?>
        <p><?= posCount($total) ?> в заявке</p>
      <?php endif; ?>
    </div>
    <div class="request-data">
      <?php if ($cancelled): ?>
        <strong>Оплата не требуется</strong>
        <?php if ($order['previousInvoice']): ?><p>Счёт аннулирован</p><?php endif; ?>
      <?php elseif ($invoice): ?>
        <strong><?= money($invoice['amount']) ?></strong>
        <p>Счёт <span class="payment"><?= $paymentText ?></span></p>
      <?php elseif ($count): ?>
        <strong><?= money($order['totalKopecks']) ?></strong>
        <p>Предварительно</p>
      <?php else: ?>
        <strong>Цен пока нет</strong>
        <p>Ожидаем подбор</p>
      <?php endif; ?>
    </div>
    <?php if ($invoice || $reissue): ?>
      <?php require __DIR__.'/download.php'; ?>
    <?php else: ?>
      <a class="view-order" href="<?= h(portalUrl($stage)) ?>">Открыть заявку <?= icon('next',17) ?></a>
    <?php endif; ?>
  </section>
  <?php endif; ?>
  <?php if ($followUpGroup === $key): ?>
    <div class="followup-entry">
      <div class="request-data">
        <a class="open-followup" href="<?= h($followUpUrl) ?>">Заявка №&nbsp;<?= h($followUp['number']) ?> <?= icon('next',16) ?></a>
        <p>Из заявки № <?= h($order['number']) ?></p>
      </div>
      <div class="request-data">
        <strong><?= $key === 'cancelled' ? 'Заказ отменён' : 'В подборе' ?></strong>
        <p><?= $key === 'cancelled' ? h($followUp['cancellation']['reason']) : posCount($followUp['totalCount']) ?></p>
      </div>
      <div class="request-data">
        <?php $first = $followUp['items'][0]; ?>
        <strong><?= productName($first['clientName']) ?></strong>
        <p><?= $first['quantity'] ?>&nbsp;<?= h($first['unit']) ?><?= $followUp['totalCount'] > 1 ? ' и ещё '.posCount($followUp['totalCount'] - 1) : '' ?></p>
      </div>
      <a class="view-order" href="<?= h($followUpUrl) ?>">Открыть заявку <?= icon('next',17) ?></a>
    </div>
  <?php endif; ?>
  <?php if ($groupRows): ?>
    <ul class="past-orders">
      <?php foreach ($groupRows as $past):
          $no = h($past['number']);
          $hasReturn = !empty($past['hasReturn']);
          $pastUrl = '?order='.$no.($stage === 'issued' ? '' : '&amp;from='.h($stage));
      ?>
        <li class="past-order">
          <div class="request-data">
            <a class="open-past" href="<?= $pastUrl ?>">Заявка №&nbsp;<?= $no ?> <?= icon('next',16) ?></a>
            <p>Принята <time datetime="<?= h($past['acceptedAt']) ?>"><?= h(stageTime($past['acceptedAt'])) ?></time></p>
            <a class="repeat-order" href="<?= $pastUrl ?>#repeat">Повторить заказ</a>
          </div>
          <div class="request-data">
            <strong><?= $hasReturn ? 'Возврат на рассмотрении' : 'Товар получен' ?></strong>
            <?php if ($hasReturn): ?>
              <p>К возврату <?= money($past['returnTotalKopecks']) ?></p>
            <?php else: ?>
              <p><time datetime="<?= h($past['deliveredAt']) ?>"><?= h(stageTime($past['deliveredAt'])) ?></time></p>
            <?php endif; ?>
          </div>
          <div class="request-data">
            <strong><?= money($past['amount']) ?></strong>
            <p>Счёт оплачен</p>
          </div>
          <div class="past-actions">
            <a class="past-file" href="invoice.php?order=<?= $no ?>" download="<?= h($past['invoice']) ?>.pdf"
               aria-label="Скачать счёт PDF по заявке № <?= $no ?>"><?= icon('download',16) ?><span>Скачать счёт PDF</span></a>
            <?php if (!$hasReturn && ($past['canReturn'] ?? true)): ?>
              <a class="start-return" href="<?= $pastUrl ?>#return">Оформить возврат</a>
            <?php else: ?>
              <a class="start-return" href="<?= $pastUrl ?>#history">Детали возврата</a>
            <?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
<?php endforeach; ?>
