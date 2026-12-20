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
