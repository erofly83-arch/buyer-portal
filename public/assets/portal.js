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
  const exportLink = document.querySelector('.table-download');
  const exportAll = new URL(exportLink.href);
  const products = document.querySelector('.products');
  const format = new Intl.NumberFormat('ru-RU', {minimumFractionDigits:0, maximumFractionDigits:2});

  function select(group, eta = '') {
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
        sum += Number(row.dataset.sum);
      }
    }
    const url = new URL(exportAll);
    if (group !== 'all') url.searchParams.set('view', group);
    if (eta) url.searchParams.set('eta', eta);
    exportLink.href = url.href;
    exportLink.querySelector('span').textContent = group === 'all' ? 'Скачать таблицу' : 'Скачать выборку';
    total.hidden = group !== 'all';
    filtered.hidden = group === 'all' || group === 'pending';
    if (!filtered.hidden) {
      filtered.querySelector('span').textContent = group === 'invoiced' ? 'Итого по счёту' : 'Итого по выбранным позициям';
      filtered.querySelector('strong').textContent = format.format(sum / 100) + ' ₽';
    }
    selected.hidden = !eta;
    const label = eta ? 'Отгрузка через ' + eta.replace(/(\d)-(\d)/g, '$1–$2') : '';
    selected.querySelector('span').textContent = label;
    status.textContent = (eta ? label + '. ' : '') + 'Показано ' + count + ' из ' + rows.length;
  }

  for (const button of buttons) {
    button.addEventListener('click', () => {
      select(button.dataset.filter);
      if (controls.getBoundingClientRect().top < 0) controls.scrollIntoView({block:'start'});
    });
  }
  controls.hidden = false;
  for (const link of intervals) {
    link.addEventListener('click', event => {
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      select('shipment', link.dataset.eta);
      selected.querySelector('button').focus({preventScroll:true});
      if (products.getBoundingClientRect().top < 0 || products.getBoundingClientRect().bottom > innerHeight) {
        products.scrollIntoView({block:'start'});
      }
    });
  }
  selected.querySelector('button').addEventListener('click', () => {
    select('all');
    controls.querySelector('[data-filter="all"]').focus({preventScroll:true});
  });
}

const download = document.querySelector('a.download');
if (download) {
  const error = document.querySelector('.download-error');
  download.addEventListener('click', async event => {
    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || !window.fetch) return;
    event.preventDefault();
    if (download.hasAttribute('aria-busy')) return;
    download.setAttribute('aria-busy', 'true');
    error.hidden = true;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 15000);
    try {
      const response = await fetch(download.href, {signal: controller.signal});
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
      setTimeout(() => URL.revokeObjectURL(link.href), 60000);
    } catch {
      error.hidden = false;
    } finally {
      clearTimeout(timeout);
      download.removeAttribute('aria-busy');
    }
  });
}
