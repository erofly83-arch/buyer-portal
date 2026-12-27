<?php if ($reissue): ?>
  <button type="button" class="button download" aria-disabled="true" aria-describedby="invoice-reason">
    <?= icon('download',20) ?><span>Скачать счёт</span><span class="format">PDF</span>
  </button>
  <p class="download-note" id="invoice-reason" role="status" hidden>Счёт № <?= h($order['previousInvoice']['number']) ?> больше не действует. Новый появится здесь.</p>
  <?php return; ?>
<?php endif; ?>
<a class="button download" href="<?= h($invoice['url']) ?>" download="<?= h($invoice['number']) ?>.pdf">
  <?= icon('download',20) ?><span>Скачать счёт</span><span class="format">PDF</span>
</a>
<?php if ($pending || $paid): ?>
  <p class="download-note" role="status" hidden>
    <?php if ($pending === 1): ?>
      «<?= productName($waiting['clientName']) ?>» (<?= $waiting['quantity'] ?>&nbsp;<?= h($waiting['unit']) ?>) ещё в подборе и в этот счёт не входит.
    <?php elseif ($pending > 1): ?>
      В счёт вошло <?= $invoiced ?> из <?= posCount($total, 'of') ?>. Остальные позиции ещё в подборе.
    <?php endif; ?>
    <?php if ($paid): ?>В PDF указан статус на момент выставления счёта.<?php endif; ?>
    <?php if ($pending): ?>
    <a class="show-pending" href="<?= $isList ? h(portalUrl($stage)) : '' ?>#item-<?= $waiting['id'] ?>">Показать в заявке</a>
    <?php endif; ?>
  </p>
<?php endif; ?>
<p class="error download-error" role="alert" hidden>Не удалось скачать счёт. Попробуйте ещё раз.</p>
