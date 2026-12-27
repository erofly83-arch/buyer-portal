'use strict';

// The page, stages and PDF also work without JavaScript.
const panels = Array.from(document.querySelectorAll('details'));
function closePanels(outside) {
  for (const panel of panels) {
    if (panel.matches('.payer') && matchMedia('(max-width: 940px)').matches && !outside.closest('.demo')) continue;
    if (panel.open && !panel.contains(outside)) panel.open = false;
  }
}
document.addEventListener('click', event => closePanels(event.target));
document.addEventListener('focusin', event => closePanels(event.target));
document.addEventListener('keydown', event => {
  if (event.key !== 'Escape') return;
  const panel = panels.find(item => item.open);
  if (panel) {
    panel.open = false;
    panel.querySelector('summary').focus();
  }
});

const controls = document.querySelector('.filters');
if (controls) {
  const buttons = controls.querySelectorAll('button');
  const rows = document.querySelectorAll('tr[data-group]');
  const total = document.querySelector('[data-summary="all"]');
  const filtered = document.querySelector('[data-summary="filtered"]');
  const status = document.getElementById('filter-info');
  const selected = document.querySelector('.eta-selection');
  const intervals = document.querySelectorAll('.shipment');
  const table = document.querySelector('.items');
  const products = document.querySelector('.products');
  const rubles = new Intl.NumberFormat('ru-RU');
  const withKopecks = new Intl.NumberFormat('ru-RU', {minimumFractionDigits:2, maximumFractionDigits:2});

  function select(group, eta = '', label = '') {
    const billed = group === 'invoiced' || group === 'shipment';
    table.classList.toggle('show-invoice', billed);
    let count = 0;
    let sum = 0;
    for (const button of buttons) {
      button.setAttribute('aria-pressed', String(button.dataset.filter === group));
    }
    for (const link of intervals) {
      if (eta === link.dataset.eta) link.setAttribute('aria-current','true');
      else link.removeAttribute('aria-current');
    }
    for (const row of rows) {
      row.hidden = eta ? row.dataset.eta !== eta || row.dataset.group !== 'invoiced'
                       : group !== 'all' && row.dataset.group !== group;
      if (!row.hidden) {
        count++;
        row.querySelector('.ordinal').textContent = String(count);
        sum += Number(billed ? row.dataset.billedSum : row.dataset.sum);
      }
    }
    total.hidden = group !== 'all';
    filtered.hidden = group === 'all' || group === 'pending' || group === 'review';
    if (!filtered.hidden) {
      filtered.querySelector('span').textContent = group === 'invoiced' ? 'Итого по счёту' : 'Итого по выбранным позициям';
      const format = sum % 100 ? withKopecks : rubles;
      filtered.querySelector('strong').textContent = format.format(sum / 100) + ' ₽';
    }
    selected.hidden = !eta;
    selected.querySelector('span').textContent = label;
    status.textContent = (eta ? label + '. ' : '') + 'Показано ' + count + ' из ' + rows.length;
  }

  for (const button of buttons) {
    button.addEventListener('click', () => {
      select(button.dataset.filter);
      if (controls.getBoundingClientRect().top < 0) controls.scrollIntoView({block:'start'});
    });
  }
  controls.hidden = buttons.length < 2;
  document.querySelector('.show-pending')?.addEventListener('click', event => {
    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    select('pending');
    controls.querySelector('[data-filter="pending"]').focus({preventScroll:true});
    products.scrollIntoView({block:'start'});
  });
  for (const link of intervals) {
    link.addEventListener('click', event => {
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      select('shipment', link.dataset.eta, link.dataset.label);
      selected.querySelector('button').focus({preventScroll:true});
      if (products.getBoundingClientRect().top < 0 || products.getBoundingClientRect().bottom > innerHeight) {
        products.scrollIntoView({block:'start'});
      }
    });
  }
  selected.querySelector('button').addEventListener('click', () => {
    select('all');
    const focus = controls.hidden ? intervals[0] : controls.querySelector('[data-filter="all"]');
    focus?.focus({preventScroll:true});
  });
}

function explainUnavailable(button, reason) {
  button.addEventListener('click', () => { reason.hidden = false; });
}
const unavailable = document.querySelector('button.download[aria-disabled="true"]');
if (unavailable) explainUnavailable(unavailable, document.getElementById('invoice-reason'));

const download = document.querySelector('a.download');
if (download) {
  const error = document.querySelector('.download-error');
  const note = document.querySelector('.download-note');
  download.addEventListener('click', async event => {
    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || !window.fetch) return;
    event.preventDefault();
    if (download.hasAttribute('aria-busy')) return;
    download.setAttribute('aria-busy', 'true');
    error.hidden = true;
    if (note) note.hidden = true;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 15000);
    try {
      const response = await fetch(download.href, {signal: controller.signal});
      if (response.status === 410) {
        const refresh = document.createElement('a');
        refresh.href = location.pathname + location.search;
        refresh.textContent = 'Обновить заявку';
        // A change in another tab must not leave the old file URL active here.
        const paused = document.createElement('button');
        paused.type = 'button';
        paused.className = download.className;
        paused.setAttribute('aria-disabled', 'true');
        paused.setAttribute('aria-describedby', 'invoice-reason');
        paused.append(...download.childNodes);
        download.replaceWith(paused);
        error.id = 'invoice-reason';
        error.replaceChildren('Счёт больше не действует. ', refresh);
        explainUnavailable(paused, error);
        error.hidden = false;
        refresh.focus();
        return;
      }
      if (!response.ok || !response.headers.get('Content-Type')?.startsWith('application/pdf')) {
        throw new Error('PDF unavailable');
      }
      const blob = await response.blob();
      if (await blob.slice(0,5).text() !== '%PDF-') throw new Error('Invalid PDF');
      const link = document.createElement('a');
      link.href = URL.createObjectURL(blob);
      link.download = download.download;
      document.body.append(link);
      link.click();
      link.remove();
      if (note) note.hidden = false;
      setTimeout(() => URL.revokeObjectURL(link.href), 60000);
    } catch {
      error.hidden = false;
    } finally {
      clearTimeout(timeout);
      download.removeAttribute('aria-busy');
    }
  });
}
