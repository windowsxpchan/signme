import { readConfig, requestToken, postJson } from './pdfview.mjs';

const cfg = readConfig('signme-config');
const $ = (s) => document.querySelector(s);
const status = $('#new-status');
const pwForm = $('#pdf-password');
const pwInput = $('#pdf-password-input');
const pwMsg = $('#pdf-password-msg');
const busy = (msg) => { status.textContent = msg; status.className = 'flash info'; status.hidden = false; };
const fail = (msg) => { status.textContent = msg; status.className = 'flash err'; status.hidden = false; };
let retry = null; // repeats the last attempt with a password

function askPassword(again, attempt) {
  status.hidden = true;
  retry = attempt;
  pwMsg.hidden = !again;
  pwMsg.textContent = again ? t('signme', 'That password does not open this PDF. Try again.') : '';
  pwForm.hidden = false;
  pwInput.value = '';
  pwInput.focus();
}

function handle(data, attempt) {
  if (data && data.needsPassword) { askPassword(data.wrongPassword, attempt); return true; }
  return false;
}

document.querySelectorAll('.use-template').forEach((b) => b.addEventListener('click', async () => {
  busy(t('signme', 'Creating a draft from the template…'));
  try {
    const r = await postJson(cfg.useUrl.replace('__UID__', b.dataset.uid));
    location.href = r.redirect;
  } catch (e) { fail(e.message); }
}));

async function fromFiles(fileId, password) {
  busy(t('signme', 'Opening the document…'));
  try {
    const r = await postJson(cfg.createUrl, password ? { fileId, password } : { fileId });
    location.href = r.redirect;
  } catch (e) {
    if (!handle(e.data, (pw) => fromFiles(fileId, pw))) fail(e.message);
  }
}

async function upload(file, password) {
  if (!file) return;
  if (file.type && file.type !== 'application/pdf') return fail('That file is not a PDF.');
  if (file.size > 25 * 1024 * 1024) return fail(t('signme', 'Choose a PDF up to 25 MB.'));
  busy(password ? t('signme', 'Unlocking {name}…', { name: file.name }, undefined, { escape: false }) : t('signme', 'Uploading {name}…', { name: file.name }, undefined, { escape: false }));
  const body = new FormData();
  body.append('file', file);
  if (password) body.append('password', password);
  try {
    const res = await fetch(cfg.createUrl, { method: 'POST', body, headers: { requesttoken: requestToken(), Accept: 'application/json' }, credentials: 'same-origin' });
    const data = await res.json().catch(() => ({}));
    if (handle(data, (pw) => upload(file, pw))) return;
    if (!res.ok || !data.ok) throw new Error(data.error || t('signme', 'Upload failed ({status})', { status: res.status }, undefined, { escape: false }));
    location.href = data.redirect;
  } catch (e) { fail(e.message); }
}

pwForm.addEventListener('submit', (e) => {
  e.preventDefault();
  const pw = pwInput.value;
  if (!pw || !retry) return;
  pwForm.hidden = true;
  retry(pw);
});
$('#pdf-password-cancel').addEventListener('click', () => { pwForm.hidden = true; retry = null; input.value = ''; });

document.querySelectorAll('[data-file-id]').forEach((b) => b.addEventListener('click', () => fromFiles(Number(b.dataset.fileId))));
const input = $('#file-input');
const zone = $('#dropzone');
input.addEventListener('change', () => upload(input.files[0]));
zone.addEventListener('dragover', (e) => { e.preventDefault(); zone.classList.add('over'); });
zone.addEventListener('dragleave', () => zone.classList.remove('over'));
zone.addEventListener('drop', (e) => { e.preventDefault(); zone.classList.remove('over'); upload(e.dataTransfer.files[0]); });

const filter = $('#pdf-filter');
filter?.addEventListener('input', () => {
  const q = filter.value.toLowerCase();
  document.querySelectorAll('.pdf-list li').forEach((li) => (li.hidden = !li.textContent.toLowerCase().includes(q)));
});

// Opened from the Files action with ?fileId=
const pre = new URLSearchParams(location.search).get('fileId');
if (pre) fromFiles(Number(pre));