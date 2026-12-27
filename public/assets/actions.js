'use strict';

(() => {
  if (!window.HTMLDialogElement || !window.fetch) return;
  const root = document.body;
  const one = (scope, sel) => scope.querySelector(sel);
  const all = (scope, sel) => Array.from(scope.querySelectorAll(sel));
  const orderUrl = new URL(location.href);
  orderUrl.hash = '';
  const endpoint = new URL('api.php', location.href);
  endpoint.searchParams.set('order', root.dataset.order);
  endpoint.searchParams.set('stage', root.dataset.stage);
  const version = Number(root.dataset.revision);
  root.classList.add('interactive');

  // Refresh after browser Back to avoid a previous tab's invoice being shown as current.
  window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });

  function show(key) {
    const next = document.getElementById('dialog-' + key);
    if (!next) return;
    one(document, 'dialog[open]')?.close();
    const form = one(next, 'form');
    form.reset();
    for (const error of all(form, '.form-error,.reload')) error.hidden = true;
    if (key === 'repeat') form.dataset.requestId = crypto.randomUUID();
    if (key === 'edit' || key === 'repeat') {
      all(form,'.new-line').forEach(line => line.remove());
      for (const line of all(form,'.edit-line')) markRemoved(line, false);
    }
    for (const field of all(form, 'input,textarea')) field.setCustomValidity('');
    onInput(form);
    next.showModal();
    const messages = one(form, '.messages');
    if (messages) messages.scrollTop = messages.scrollHeight;
    one(form,'.sheet-main').scrollTop = 0;
    one(form,'h2').focus({preventScroll:true});
  }

  function markRemoved(line, value) {
    line.classList.toggle('removed', value);
    one(line, '.line-actions').hidden = value;
    one(line, '[data-restore]').hidden = !value;
    one(line, 'input').disabled = value;
  }

  function changes(form) {
    const result = [];
    let invalidates = false;
    for (const line of all(form, '.edit-line')) {
      const field = one(line, '.quantity-control input');
      const quantity = Number(field.value);
      if (line.classList.contains('new-line')) {
        result.push({name:one(line, '.new-name').value.trim(), unit:one(line, 'select').value, quantity});
      } else {
        const id = Number(line.dataset.id);
        if (line.classList.contains('removed')) result.push({id, remove:true});
        else if (quantity !== Number(field.defaultValue)) result.push({id, quantity});
        else continue;
        invalidates ||= line.dataset.invoice === '1';
      }
    }
    return {result, invalidates};
  }

  const whole = new Intl.NumberFormat('ru-RU');
  const cents = new Intl.NumberFormat('ru-RU',{minimumFractionDigits:2,maximumFractionDigits:2});
  const money = value => (value % 100 ? cents : whole).format(value / 100) + ' ₽';

  function onInput(form) {
    const key = form.dataset.action;
    const submit = one(form,'button[type="submit"]');
    if (!submit) return;
    if (key === 'return') {
      let total = 0;
      let valid = true;
      for (const line of all(form, '.return-line')) {
        const chosen = one(line, '[type="checkbox"]').checked;
        const field = one(line, '.quantity-control input');
        one(line, '.line-actions').hidden = !chosen;
        field.disabled = !chosen;
        if (!chosen) continue;
        const qty = Number(field.value);
        const allowed = /^[1-9][0-9]{0,3}$/.test(field.value) && qty <= Number(field.dataset.max);
        const sum = allowed ? qty * Number(line.dataset.price) : 0;
        valid &&= allowed;
        total += sum;
        one(line, '.return-sum').textContent = allowed ? money(sum) : '—';
      }
      submit.disabled = !valid || !total;
      one(form, '.return-total strong').textContent = valid && total ? money(total) : '—';
    }
    if (key === 'cancel') {
      const other = form.elements.reason.value === 'other';
      form.elements.comment.required = other;
      one(form, '[data-explanation]').textContent = other ? 'Укажите причину' : 'Комментарий по желанию';
    }
    if (key === 'edit' || key === 'repeat') {
      const {result, invalidates} = changes(form);
      const billedCount = Number(one(form, '.edit-lines').dataset.billedCount);
      let matchingLines = 0;
      let restoresOffer = false;
      for (const row of all(form, '.edit-line[data-id]')) {
        const input = one(row, '.quantity-control input');
        if (!row.classList.contains('removed') && input.value) {
          if (input.value === row.dataset.billed) matchingLines++;
          if (input.value === row.dataset.approved) restoresOffer = true;
        }
        const differs = input.value !== input.defaultValue;
        const note = differs ? 'Было ' + input.defaultValue + ' ' + one(row, '.unit').textContent : row.dataset.note;
        row.classList.toggle('changed', Boolean(note) && !row.classList.contains('removed'));
        one(row, '.change-note').textContent = note;
      }
      const n = all(form, '.edit-line:not(.removed)').length;
      const impact = one(form,'.impact');
      submit.disabled = (key === 'edit' && !result.length) || n === 0 || n > 40;
      one(form, '[data-add]').disabled = n >= 40;
      impact.classList.toggle('warning', invalidates || !n);
      impact.textContent = !n ? 'Оставьте хотя бы один товар.' :
        n > 40 ? 'В демо можно сохранить до 40 позиций.' :
        key === 'repeat' ? 'Цены и сроки уточним для новой заявки.' :
        !result.length ? '' :
        invalidates ? 'Прежний счёт перестанет действовать. Подготовим новый.' :
        billedCount && matchingLines === billedCount ? 'После сохранения счёт снова можно будет скачать.' :
        restoresOffer ? 'Для прежнего количества восстановятся цена и срок отгрузки.' :
        one(document, '.invoice a.download') ? 'Счёт останется прежним. Изменения касаются позиций вне счёта.' :
        'После сохранения менеджер проверит изменения.';
      impact.hidden = !impact.textContent;
    }
    for (const field of all(form, '.quantity-control input')) {
      const qty = Number(field.value);
      const max = Number(field.dataset.max);
      field.setCustomValidity(!Number.isInteger(qty) || qty < 1 || qty > max ? 'Введите целое число от 1 до ' + max : '');
      const picker = field.parentElement;
      one(picker, '[data-step="-1"]').disabled = field.disabled || qty <= 1;
      one(picker, '[data-step="1"]').disabled = field.disabled || qty >= max;
    }
  }

  function data(form) {
    const action = form.dataset.action;
    const payload = {action,revision:version};
    if (root.dataset.sourceRevision) payload.sourceRevision = Number(root.dataset.sourceRevision);
    if (action === 'edit' || action === 'repeat') payload.changes = changes(form).result;
    if (action === 'repeat') payload.requestId = form.dataset.requestId;
    if (action === 'cancel') {
      payload.reason = form.elements.reason.value;
      payload.comment = form.elements.comment.value;
    }
    if (action === 'return') {
      payload.lines = all(form, '.return-line').filter(line=>one(line,'[type="checkbox"]').checked)
        .map(line=>({id:Number(line.dataset.id),quantity:Number(one(line, '.quantity-control input').value)}));
      payload.comment = form.elements.comment.value;
    }
    if (action === 'manager') {
      payload.action = 'message';
      payload.text = form.elements.text.value;
    }
    return payload;
  }

  document.addEventListener('click', event => {
    const button = event.target.closest('button');
    if (!button) return;
    if (button.dataset.open) return show(button.dataset.open);
    const form = button.closest('dialog form');
    if (!form || form.hasAttribute('aria-busy')) return;
    if (button.hasAttribute('data-close')) return form.closest('dialog').close();
    if (button.hasAttribute('data-add')) {
      const copy = document.getElementById('new-line').content.cloneNode(true);
      const field = one(copy, '.new-name');
      one(form, '.edit-lines').prepend(copy);
      field.focus();
      one(form,'.sheet-main').scrollTop = 0;
    } else if (button.dataset.step) {
      const field = one(button.parentElement, 'input');
      const next = (Number(field.value) || 0) + Number(button.dataset.step);
      field.value = Math.max(1, Math.min(Number(field.dataset.max),next));
    } else if (button.hasAttribute('data-remove')) {
      const line = button.closest('.edit-line');
      if (line.classList.contains('new-line')) {
        line.remove();
        one(form,'[data-add]').focus({preventScroll:true});
      } else {
        markRemoved(line, true);
        one(line, '[data-restore]').focus({preventScroll:true});
      }
    } else if (button.hasAttribute('data-restore')) {
      const line = button.closest('.edit-line');
      markRemoved(line, false);
      one(line, '[data-remove]').focus({preventScroll:true});
    }
    onInput(form);
  });

  for (const sheet of all(document, 'dialog.sheet')) {
    const form = one(sheet, 'form');
    form.addEventListener('input', () => onInput(form));
    form.addEventListener('change', () => onInput(form));
    sheet.addEventListener('cancel', event => {
      if (form.hasAttribute('aria-busy')) event.preventDefault();
    });
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const submit = one(form, '[type="submit"]');
      if (!submit || submit.disabled || form.hasAttribute('aria-busy')) return;
      const error = one(form,'.form-error');
      const reload = one(form,'.reload');
      error.hidden = reload.hidden = true;
      const payload = data(form);
      const controller = new AbortController();
      const timeout = setTimeout(()=>controller.abort(), 15000);
      form.setAttribute('aria-busy','true');
      submit.disabled = true;
      try {
        const response = await fetch(endpoint, {
          method:'POST', headers:{'Content-Type':'application/json','X-Portal-Action':'1'},
          body:JSON.stringify(payload), signal:controller.signal,
        });
        const result = await response.json();
        if (!response.ok) {
          error.textContent = result.error || 'Не удалось сохранить. Попробуйте ещё раз.';
          error.hidden = false;
          reload.hidden = ![403,409].includes(response.status);
          form.removeAttribute('aria-busy');
          submit.disabled = !reload.hidden;
          return;
        }
        if (payload.action === 'repeat') {
          const next = new URL(location.pathname, location.origin);
          next.searchParams.set('order', result.number);
          if (root.dataset.listStage !== 'issued') next.searchParams.set('from',root.dataset.listStage);
          location.assign(next);
        } else if (payload.action === 'message') {
          history.replaceState(null, '', orderUrl.href + '#manager');
          location.reload();
        } else {
          location.replace(orderUrl.href);
        }
      } catch {
        form.removeAttribute('aria-busy');
        error.textContent = 'Не удалось подтвердить сохранение. Обновите заявку и проверьте историю.';
        error.hidden = reload.hidden = false;
        submit.disabled = false;
      } finally {
        clearTimeout(timeout);
      }
    });
  }
  if (['#return','#repeat','#history','#manager'].includes(location.hash)) {
    const key = location.hash.slice(1);
    history.replaceState(null, '', orderUrl.href);
    show(key);
  }
})();
