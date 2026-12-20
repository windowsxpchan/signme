import { readConfig, postJson } from './pdfview.mjs';

const cfg = readConfig('signme-config');
const status = document.getElementById('tpl-status');
const show = (msg, cls) => { status.textContent = msg; status.className = 'flash ' + cls; status.hidden = false; };
const url = (tpl, card) => tpl.replace('__UID__', card.dataset.uid);

document.querySelectorAll('.tpl-card').forEach((card) => {
  card.querySelector('.tpl-use').addEventListener('click', async (e) => {
    e.target.disabled = true;
    show('Creating a draft from the template…', 'info');
    try {
      location.href = (await postJson(url(cfg.useUrl, card))).redirect;
    } catch (err) {
      show(err.message, 'err');
      e.target.disabled = false;
    }
  });
  const form = card.querySelector('.tpl-manage');
  if (!form) return;
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      await postJson(url(cfg.updateUrl, card), {
        name: form.elements.name.value.trim(),
        groups: [...form.querySelectorAll('input[name=groups]:checked')].map((i) => i.value),
      });
      location.reload();
    } catch (err) { show(err.message, 'err'); }
  });
  form.querySelector('.tpl-delete').addEventListener('click', async () => {
    if (!confirm(`Delete the template “${card.querySelector('h3').textContent}”? Envelopes already created from it are not affected.`)) return;
    try {
      await postJson(url(cfg.deleteUrl, card));
      location.reload();
    } catch (err) { show(err.message, 'err'); }
  });
});
