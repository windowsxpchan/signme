import { postJson } from './pdfview.mjs';

const run = async (btn, url, body, confirmText, done) => {
  if (confirmText && !confirm(confirmText)) return;
  btn.disabled = true;
  try {
    await postJson(url, body);
    if (done) alert(done);
    location.reload();
  } catch (e) {
    alert(e.message);
    btn.disabled = false;
  }
};

document.querySelectorAll('[data-remind]').forEach((b) => b.addEventListener('click', () => run(b, b.dataset.remind, {}, null, t('signme', 'Reminder sent.'))));
document.querySelector('[data-seal]')?.addEventListener('click', (e) => run(e.currentTarget, e.currentTarget.dataset.seal, {}));
document.querySelector('[data-void]')?.addEventListener('click', (e) => {
  const reason = prompt(t('signme', 'Void this envelope? Recipients will no longer be able to sign.') + '\n\n' + t('signme', 'Reason (shared with recipients):'), '');
  if (reason === null) return;
  run(e.currentTarget, e.currentTarget.dataset.void, { reason });
});

// ------------------------------------------------------ change a signer
const modal = document.getElementById('reassign-modal');
if (modal) {
  const cfg = JSON.parse(document.getElementById('signme-reassign-config').textContent);
  const $ = (s) => modal.querySelector(s);
  let url = null, kind = 'user', picked = null, timer = null;
  const setKind = (k) => {
    kind = k;
    modal.querySelectorAll('.seg button').forEach((b) => b.classList.toggle('active', b.dataset.kind === k));
    modal.querySelectorAll('[data-pane]').forEach((p) => (p.hidden = p.dataset.pane !== k));
  };
  modal.querySelectorAll('.seg button').forEach((b) => b.addEventListener('click', () => setKind(b.dataset.kind)));
  if (!cfg.allowExternal) modal.querySelector('.seg [data-kind=ext]').hidden = true;
  $('#ra-usecode').addEventListener('change', () => ($('#ra-code').hidden = !$('#ra-usecode').checked));
  $('#ra-inperson').addEventListener('change', () => { $('#ra-usecode').disabled = $('#ra-inperson').checked; if ($('#ra-inperson').checked) { $('#ra-usecode').checked = false; $('#ra-code').hidden = true; } });
  $('#ra-search').addEventListener('input', () => {
    clearTimeout(timer);
    const q = $('#ra-search').value.trim();
    timer = setTimeout(async () => {
      const box = $('#ra-suggest');
      box.innerHTML = '';
      if (!q) return;
      try {
        const res = await fetch(cfg.usersUrl + '?search=' + encodeURIComponent(q), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const data = await res.json();
        for (const u of data.users || []) {
          const b = document.createElement('button');
          b.type = 'button';
          b.textContent = u.name + (u.email ? ' (' + u.email + ')' : '');
          b.addEventListener('click', () => { picked = u; $('#ra-picked').textContent = '✔ ' + b.textContent; box.innerHTML = ''; });
          box.append(b);
        }
      } catch (e) { /* ignore */ }
    }, 250);
  });
  document.querySelectorAll('[data-reassign]').forEach((b) => b.addEventListener('click', () => {
    url = b.dataset.reassign;
    picked = null;
    $('#ra-picked').textContent = '';
    $('#reassign-title').textContent = t('signme', 'Change signer: {name}', { name: b.dataset.name }, undefined, { escape: false });
    setKind('user');
    modal.hidden = false;
  }));
  $('#ra-cancel').addEventListener('click', () => (modal.hidden = true));
  $('#ra-ok').addEventListener('click', async () => {
    const body = { reason: $('#ra-reason').value };
    if (kind === 'user') {
      if (!picked) return alert(t('signme', 'Choose a Nextcloud user.'));
      body.userId = picked.userId;
    } else {
      Object.assign(body, { name: $('#ra-name').value, email: $('#ra-email').value, inPerson: $('#ra-inperson').checked, useCode: $('#ra-usecode').checked, accessCode: $('#ra-code').value });
    }
    run($('#ra-ok'), url, body, null, t('signme', 'Signer changed.'));
  });
}
