import { postJson, readConfig } from './pdfview.mjs';

const cfg = readConfig('signme-config');
const form = document.getElementById('hook-form');
form.addEventListener('submit', async (e) => {
  e.preventDefault();
  const events = [...form.querySelectorAll('input[name=events]:checked')].map((i) => i.value);
  try {
    const r = await postJson(cfg.createUrl, { url: document.getElementById('hook-url').value, events });
    form.hidden = true;
    document.getElementById('hook-secret').hidden = false;
    document.getElementById('hook-secret-value').textContent = r.secret;
  } catch (err) { alert(err.message); }
});
document.getElementById('hook-done').addEventListener('click', () => location.reload());
document.querySelectorAll('tr[data-id]').forEach((row) => {
  const id = row.dataset.id;
  row.querySelector('[data-test]').addEventListener('click', async (e) => {
    e.currentTarget.disabled = true;
    try {
      const r = await postJson(cfg.testUrl.replace('__ID__', id));
      alert(r.status >= 200 && r.status < 300
        ? t('signme', 'Test delivered (HTTP {status}).', { status: r.status })
        : t('signme', 'Test failed: {error}', { error: r.error || ('HTTP ' + r.status) }, undefined, { escape: false }));
      location.reload();
    } catch (err) { alert(err.message); }
  });
  row.querySelector('[data-delete]').addEventListener('click', async () => {
    if (!confirm(t('signme', 'Delete this webhook?'))) return;
    try { await postJson(cfg.deleteUrl.replace('__ID__', id)); row.remove(); } catch (err) { alert(err.message); }
  });
});
