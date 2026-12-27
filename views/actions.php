<?php
declare(strict_types=1);

use Portal\Workflow;

function dialogHead(string $id, string $title, string $size = ''): void
{
    ?>
  <dialog class="sheet <?= h($size) ?>" id="dialog-<?= $id ?>" aria-labelledby="heading-<?= $id ?>">
    <form data-action="<?= $id ?>">
      <header class="sheet-head">
        <h2 tabindex="-1" id="heading-<?= $id ?>"><?= h($title) ?></h2>
        <button type="button" class="close" aria-label="Закрыть" data-close><?= icon('close',20) ?></button>
      </header>
      <div class="sheet-main">
    <?php
}

function dialogFoot(string $submit = '', string $back = 'Назад', string $class = '', bool $returnTotal = false): void
{
    ?>
      </div>
      <footer class="sheet-foot">
        <?php if ($returnTotal): ?>
          <div class="return-total" aria-live="polite" aria-atomic="true"><span>Сумма возврата</span><strong>—</strong></div>
        <?php endif; ?>
        <p class="form-error error" role="alert" hidden></p>
        <a class="reload" href="" hidden>Обновить заявку</a>
        <div class="actions-row">
          <button class="action-link" type="button" data-close><?= h($back) ?></button>
          <?php if ($submit !== ''): ?>
            <button type="submit" class="button <?= h($class) ?>"><?= h($submit) ?></button>
          <?php endif; ?>
        </div>
      </footer>
    </form>
  </dialog>
    <?php
}

function quantityControl(string $name, int $value, int $max = 9999, bool $disabled = false): void
{
    ?>
    <div class="quantity-control">
      <button type="button" data-step="-1" aria-label="Уменьшить количество"<?= $disabled ? ' disabled' : '' ?>><?= icon('minus',16) ?></button>
      <input type="text" inputmode="numeric" pattern="[1-9][0-9]{0,3}" required maxlength="4" data-max="<?= $max ?>"
          value="<?= $value ?>" aria-label="Количество, <?= h($name) ?>" title="Целое число от 1 до <?= $max ?>"<?= $disabled ? ' disabled' : '' ?>>
      <button type="button" data-step="1" aria-label="Увеличить количество"<?= $disabled ? ' disabled' : '' ?>><?= icon('add',16) ?></button>
    </div>
    <?php
}

function eventDetails(array $event): void
{
    if ($event['kind'] === 'edit') {
        foreach ($event['changes'] as $line) {
            $quantity = match ($line['type']) {
                'quantity'=>$line['before'].' → '.$line['quantity'],
                'remove'=>'Убрано '.$line['before'],
                'add'=>'Добавлено '.$line['quantity'],
            };
            echo '<p>'.productName($line['name']).' · <b>'.h($quantity).'&nbsp;'.h($line['unit']).'</b></p>';
        }
    }
    foreach ($event['lines'] ?? [] as $line) {
        echo '<p>'.productName($line['product']).' · '.h($line['quantity']).'&nbsp;'.h($line['unit'])
            .' × '.money($line['unitPriceKopecks']).' = <b>'.money($line['lineTotalKopecks']).'</b></p>';
    }
    if ($event['kind'] === 'return') {
        echo '<p><b>Сумма возврата '.money($event['totalKopecks']).'</b></p>';
    }
    foreach (['reason', 'text', 'comment'] as $key) {
        if (isset($event[$key]) && $event[$key] !== '') {
            echo '<p>'.h($event[$key]).'</p>';
        }
    }
}

$messages = array_filter($events, static fn($e) => $e['kind'] === 'message');
if ($order['canEdit'] || $canRepeat):
    $editRows = $canRepeat ? array_filter($rows, static fn($i) => $i['inInvoice']) : $rows;
    $offerLabel = $canRepeat ? 'Вы получили' : 'Предложение поставщика';
    dialogHead($canRepeat ? 'repeat' : 'edit', $canRepeat ? 'Повторить заказ' : 'Изменить состав заявки', 'large order-editor');
?>
        <div class="edit-top">
          <button type="button" class="action-link add" data-add><?= icon('add',18) ?>Добавить позицию</button>
          <span class="muted">Заявка № <?= h($order['number']) ?></span>
        </div>
        <template id="new-line">
          <div class="edit-line new-line">
            <label class="line-name"><span class="sr">Название нового товара</span>
              <input type="text" class="new-name" maxlength="160" placeholder="Например, муфта DN160" required>
            </label>
            <div class="line-actions">
              <?php quantityControl('новый товар', 1); ?>
              <select aria-label="Единица измерения">
                <?php foreach (Workflow::UNITS as $unit): ?><option><?= h($unit) ?></option><?php endforeach; ?>
              </select>
              <button type="button" class="remove" data-remove aria-label="Убрать новый товар"><?= icon('remove',18) ?></button>
            </div>
          </div>
        </template>
        <div class="edit-headings" aria-hidden="true">
          <span>Вы запросили</span><span><?= $offerLabel ?></span><span>Количество</span>
        </div>
        <div class="edit-lines" data-billed-count="<?= $order['previousInvoice']['lineCount'] ?? 0 ?>">
          <?php foreach ($editRows as $item):
              $note = changeNote($item);
              $product = $canRepeat ? $item['invoiceLine']['supplierName'] : $item['supplierName'];
              $quantity = $canRepeat ? $item['invoiceLine']['quantity'] : $item['quantity'];
          ?>
            <div class="edit-line<?= $note ? ' changed' : '' ?>" data-note="<?= h($note) ?>" data-id="<?= $item['id'] ?>"
                 data-invoice="<?= (int)($item['inInvoice'] && !$canRepeat) ?>"
                 data-billed="<?= $item['billedQuantity'] ?? '' ?>" data-approved="<?= $item['approvedQuantity'] ?? '' ?>">
              <div class="line-name">
                <span class="sr pair-label">Вы запросили</span>
                <?= productName($item['clientName']) ?>
                <small class="change-note"><?= h($note) ?></small>
              </div>
              <div class="line-offer">
                <span class="sr pair-label"><?= $offerLabel ?></span>
                <?php if ($product): ?>
                  <?= productName($product) ?>
                  <small>Арт. <?= h($item['supplierSku'] ?? '') ?><?php if (!$canRepeat): ?> · <?= $item['inInvoice'] ? 'В счёте' : ($item['status'] === 'review' ? 'На согласовании' : 'Подобрано') ?><?php endif; ?></small>
                <?php else: ?>
                  <span class="waiting"><?= $stage === 'received' ? 'Ожидает подбора' : 'В подборе' ?></span>
                <?php endif; ?>
              </div>
              <div class="line-actions">
                <?php quantityControl($item['clientName'], $quantity); ?>
                <span class="unit"><?= h($item['unit']) ?></span>
                <button type="button" class="remove" data-remove aria-label="Убрать из заявки. <?= h($item['clientName']) ?>" title="Убрать из заявки"><?= icon('remove',18) ?></button>
              </div>
              <button class="action-link restore" type="button" data-restore hidden><?= icon('undo',16) ?>Вернуть</button>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      <footer class="sheet-foot">
        <p class="impact" role="status">Измените количество, уберите товар или добавьте новый.</p>
        <p class="form-error error" role="alert" hidden></p>
        <a class="reload" href="" hidden>Обновить заявку</a>
        <div class="actions-row">
          <button type="button" class="action-link" data-close><?= $canRepeat ? 'Назад' : 'Не сохранять' ?></button>
          <button type="submit" class="button"<?= $canRepeat ? '' : ' disabled' ?>><?= $canRepeat ? 'Создать заявку' : 'Сохранить' ?></button>
        </div>
      </footer>
    </form>
  </dialog>
<?php endif; ?>

<?php
$dates = $order['demoDates'];
if ($invoice && $invoice['demoPaidAt']) {
    $dates['paid'] = $invoice['demoPaidAt'];
}
arsort($dates);
$journey = [
    'received'=>'Заявка принята', 'matching'=>'Начат подбор товаров',
    'issued'=>'Выставлен счёт № '.($invoice['number'] ?? $order['previousInvoice']['number'] ?? ''),
    'paid'=>'Получена оплата', 'packing'=>'Начата комплектация',
    'partial'=>'Отгружена первая партия', 'shipped'=>'Отгружены все позиции счёта',
    'delivered'=>'Товар получен',
];
dialogHead('history', 'История заявки № '.$order['number']);
?>
        <ol class="log">
          <?php foreach (array_reverse($events) as $entry): ?>
            <li>
              <time datetime="<?= h($entry['at']) ?>"><?= h(stageTime($entry['at'])) ?></time>
              <strong><?= h(eventTitle($entry)) ?></strong>
              <?php eventDetails($entry); ?>
            </li>
          <?php endforeach; ?>
          <?php foreach ($dates as $key=>$iso): ?>
            <li>
              <time datetime="<?= h($iso) ?>"><?= h(stageTime($iso)) ?></time>
              <strong><?= h($journey[$key]) ?></strong>
              <?php if ($key === 'issued'): ?>
                <p><?= money($invoice['amount'] ?? $order['previousInvoice']['amount']) ?></p>
              <?php elseif ($key === 'paid' && $transfer): ?>
                <p>Оплачено <?= $invoiced ?> из <?= posCount($issuedCount, 'of') ?>. Подбор продолжен в <a href="<?= h($followUpUrl) ?>">заявке № <?= h($transfer['number']) ?></a>.</p>
                <?php foreach ($transfer['items'] as $moved): ?>
                  <p><?= productName($moved['clientName']) ?> · <?= $moved['quantity'] ?>&nbsp;<?= h($moved['unit']) ?></p>
                <?php endforeach; ?>
              <?php elseif ($key === 'received' && $isRepeat): ?>
                <p>Повтор <a href="<?= h($sourceUrl) ?>">заказа № <?= h($order['repeatedFrom']) ?></a></p>
              <?php elseif ($key === 'received' && $isFollowUp): ?>
                <p>Из <a href="<?= h(portalUrl($listStage)) ?>">заявки № <?= h($order['parentNumber']) ?></a></p>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ol>
        <?php if ($events): ?>
          <button type="button" class="action-link secondary" data-open="reset">Вернуть исходные данные демо</button>
        <?php endif; ?>
<?php dialogFoot('', 'Закрыть'); ?>

<?php if ($undo):
    $lastAction = array_column($events, null, 'revision')[$undo['revision']];
    $undoTitle = undoTitle($undo['kind']);
    dialogHead('undo', $undoTitle.'?');
?>
        <p class="explain"><?= match ($undo['kind']) {
            'cancel'=>'Заказ вернётся в работу в прежнем состоянии.',
            'cancel_request'=>'Заказ останется на комплектации.',
            'return'=>'Выбранные товары снова станут доступны для возврата.',
            default=>'Вернём состав заявки до этой правки.',
        } ?></p>
        <div class="recap">
          <strong><?= h(eventTitle($lastAction)) ?> · <?= h(stageTime($lastAction['at'])) ?></strong>
          <?php eventDetails($lastAction); ?>
        </div>
<?php dialogFoot(match ($undo['kind']) {
    'cancel'=>'Восстановить', 'cancel_request', 'return'=>'Отозвать', default=>'Отменить правку',
}, 'Оставить как есть'); endif; ?>

<?php if ($events):
    dialogHead('reset', 'Вернуть исходные данные?'); ?>
        <p>Ваши изменения и переписка в этом примере исчезнут из кабинета. Другие заказы и этапы останутся прежними.</p>
<?php dialogFoot('Вернуть', 'Назад'); endif; ?>

<?php
if ($order['canCancel']):
    dialogHead('cancel', $paid ? 'Запросить отмену заказа?' : 'Отменить заказ № '.$order['number'].'?');
?>
        <p><?= $paid ? 'Счёт уже оплачен. Менеджер проверит, можно ли остановить комплектацию и вернуть деньги.'
            : ($invoice ? 'Счёт перестанет действовать. Товары по этому заказу не отгрузят.' : 'Обработка всех позиций этой заявки остановится.') ?></p>
        <label class="field">Причина отмены
          <select name="reason" required>
            <option value="">Выберите причину</option>
            <?php foreach (Workflow::REASONS as $key=>$name): ?>
              <option value="<?= h($key) ?>"><?= h($name) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="field"><span data-explanation>Комментарий <small>по желанию</small></span>
          <textarea name="comment" rows="3" maxlength="500" placeholder="Что нам стоит учесть?"></textarea>
        </label>
<?php dialogFoot($paid ? 'Отправить запрос' : 'Отменить заказ', 'Оставить заказ', 'destructive'); endif; ?>

<?php
if ($order['canReturn']):
    dialogHead('return', 'Возврат по заказу № '.$order['number'], 'large');
?>
        <div class="return-lines">
          <?php foreach ($order['items'] as $item):
              if (!$item['inInvoice']) continue;
              $max = $item['returnable'];
              $name = $item['invoiceLine']['supplierName'];
          ?>
            <div class="return-line" data-id="<?= $item['id'] ?>" data-price="<?= $item['invoiceLine']['unitPriceKopecks'] ?>">
              <label class="return-pick">
                <input type="checkbox"<?= $max ? '' : ' disabled' ?>>
                <span class="line-name">
                  <?= productName($name) ?>
                  <small><span class="unit-price"><?= money($item['invoiceLine']['unitPriceKopecks']) ?>/<?= h($item['unit']) ?></span> · <?= $max ? 'Доступно '.$max.' '.h($item['unit']) : 'Всё количество уже заявлено к возврату' ?></small>
                </span>
              </label>
              <div class="line-actions" hidden>
                <?php quantityControl($name, 1, $max, true); ?>
                <strong class="return-sum">—</strong>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
        <label class="field">Комментарий к возврату <small>по желанию</small>
          <textarea name="comment" rows="3" maxlength="1000" placeholder="Например, что не подошло или повреждено"></textarea>
        </label>
<?php dialogFoot('Оформить возврат', returnTotal:true); endif; ?>

<?php
$phone = getenv('PORTAL_MANAGER_PHONE') ?: '';
$demoPhone = !preg_match('/^\+7[0-9]{10}$/D', $phone);
if ($demoPhone) {
    $phone = '+70000000000';
}
$phoneText = preg_replace('/^(\+7)(\d{3})(\d{3})(\d{2})(\d{2})$/D', '$1 $2 $3-$4-$5', $phone);
dialogHead('manager', 'Менеджер по заявке № '.$order['number']);
?>
        <a class="call" href="tel:<?= h($phone) ?>"><?= icon('phone',18) ?>
          <span>Позвонить менеджеру</span><strong><?= h($phoneText) ?></strong>
        </a>
        <?php if ($messages): ?>
          <ol class="messages">
            <?php foreach ($messages as $entry): ?>
              <li><small>Вы · <time datetime="<?= h($entry['at']) ?>"><?= h(stageTime($entry['at'])) ?></time></small>
                <p><?= h($entry['text']) ?></p>
              </li>
            <?php endforeach; ?>
          </ol>
        <?php endif; ?>
        <label class="field">Написать менеджеру
          <textarea name="text" required maxlength="1000" rows="4" placeholder="Например, когда будет известно время отгрузки?"></textarea>
        </label>
<?php dialogFoot('Отправить', 'Закрыть'); ?>
