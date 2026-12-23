import { readConfig, postJson, esc } from './pdfview.mjs';

const cfg = readConfig('signme-config');
const status = document.getElementById('bulk-status');
const show = (msg, cls) => {
  status.textContent = msg;
  status.className = 'flash ' + cls;
  status.style.whiteSpace = 'pre-line';
  status.hidden = false;
  status.scrollIntoView({ block: 'nearest' });
};

// ------------------------------------------------------------ new bulk send

const form = document.getElementById('bulk-form');
if (form) {
  const list = document.getElementById('bulk-list');
  const count = document.getElementById('bulk-count');
  const errors = document.getElementById('bulk-errors');
  const roleSel = document.getElementById('bulk-role');
  const srcList = document.getElementById('src-list');
  const srcGroup = document.getElementById('src-group');

  // The role filled from the list has no "other signer" box.
  const syncRoles = () => {
    document.querySelectorAll('.other-role').forEach((el) => { el.hidden = el.dataset.role === roleSel.value; });
  };
  roleSel.addEventListener('change', syncRoles);
  syncRoles();

  form.querySelectorAll('input[name=source]').forEach((r) => r.addEventListener('change', () => {
    const group = form.elements.source.value === 'group';
    srcList.hidden = group;
    if (srcGroup) srcGroup.hidden = !group;
  }));

  let timer = null;
  const check = () => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
      if (!list.value.trim()) { count.textContent = ''; errors.hidden = true; return; }
      try {
        const r = await postJson(cfg.checkUrl, { list: list.value });
        count.textContent = n('signme', '%n person on the list', '%n people on the list', r.count)
          + (r.count > r.max ? ' · ' + t('signme', 'Too many: up to {max}', { max: r.max }) : '');
        errors.innerHTML = r.errors.map((e) => '<li>' + esc(e) + '</li>').join('');
        errors.hidden = !r.errors.length;
      } catch (err) { count.textContent = err.message; }
    }, 300);
  };
  list.addEventListener('input', check);

  document.getElementById('bulk-file').addEventListener('change', async (e) => {
    const file = e.target.files[0];
    if (!file) return;
    if (file.size > 2 * 1024 * 1024) { show(t('signme', 'Choose a CSV file up to 2 MB.'), 'err'); return; }
    list.value = await file.text();
    e.target.value = '';
    check();
  });

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = document.getElementById('bulk-send');
    const others = {};
    document.querySelectorAll('.other-role').forEach((el) => {
      if (el.hidden) return;
      const email = el.querySelector('.o-email').value.trim();
      if (email) others[el.dataset.role] = { name: el.querySelector('.o-name').value.trim(), email };
    });
    const group = form.elements.source.value === 'group';
    const body = {
      role: roleSel.value,
      list: group ? '' : list.value,
      group: group ? form.elements.group.value : '',
      others,
      name: form.elements.name.value.trim(),
      protectPassword: form.elements.protectPassword ? form.elements.protectPassword.value : '',
    };
    if (!group && !list.value.trim()) { show(t('signme', 'Add at least one person to the list.'), 'err'); return; }
    btn.disabled = true;
    show(t('signme', 'Creating and sending the copies…'), 'info');
    try {
      location.href = (await postJson(cfg.createUrl, body)).redirect;
    } catch (err) {
      show(err.message, 'err');
      btn.disabled = false;
    }
  });
}

// ------------------------------------------------------------ batch page

if (cfg.statusUrl) {
  const act = (id, url, ask, body) => {
    const b = document.getElementById(id);
    if (!b) return;
    b.addEventListener('click', async () => {
      let payload = body;
      if (ask) {
        const answer = ask();
        if (answer === null) return;
        payload = answer;
      }
      b.disabled = true;
      try {
        const r = await postJson(url, payload);
        if (r.message) show(r.message, 'ok');
        setTimeout(() => location.reload(), r.message ? 1200 : 0);
      } catch (err) {
        show(err.message, 'err');
        b.disabled = false;
      }
    });
  };
  act('bulk-remind', cfg.remindUrl, null, {});
  act('bulk-retry', cfg.retryUrl, null, {});
  act('bulk-void', cfg.voidUrl, () => {
    if (!confirm(t('signme', 'Void every copy that has not been signed yet? Signed copies are not affected. This cannot be undone.'))) return null;
    return { reason: prompt(t('signme', 'Reason (the signers see it):'), '') ?? '' };
  });

  // While copies are still being sent, ask the server to send more and refresh the page when done.
  if (cfg.running) {
    const poll = async () => {
      try {
        const r = await postJson(cfg.statusUrl, {});
        document.querySelectorAll('#bulk-kpis [data-k]').forEach((el) => {
          const k = el.dataset.k;
          if (k === 'declined') el.textContent = r.stats.declined + r.stats.voided + r.stats.expired;
          else if (k in r.stats) el.textContent = r.stats[k];
        });
        if (!r.running) { location.reload(); return; }
      } catch (err) { /* try again */ }
      setTimeout(poll, 3000);
    };
    setTimeout(poll, 1500);
  }
}
