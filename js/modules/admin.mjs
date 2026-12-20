import { postJson, requestToken } from './pdfview.mjs';

const form = document.getElementById('signme-admin-form');
const msg = document.getElementById('signme-admin-msg');
form.addEventListener('submit', async (e) => {
  e.preventDefault();
  const picked = (name) => [...form.querySelectorAll(`input[name="${name}"]:checked`)].map((i) => i.value);
  msg.textContent = t('signme', 'Saving…');
  try {
    await postJson(form.dataset.url, {
      senderGroups: picked('sender'),
      oversightGroups: picked('oversight'),
      allowExternal: form.querySelector('#signme-external').checked,
      remindDays: Number(form.querySelector('#signme-remind').value),
      expireDays: Number(form.querySelector('#signme-expire').value),
    });
    msg.textContent = t('signme', 'Saved');
  } catch (err) {
    msg.textContent = err.message;
  }
});

// Digital seal
const seal = document.getElementById('signme-seal');
const sealMsg = document.getElementById('signme-seal-msg');
const showInfo = (data) => {
  const box = document.getElementById('signme-seal-info');
  const i = data.info;
  box.hidden = !i;
  if (i) {
    box.querySelector('[data-k="subject"]').textContent = i.subject;
    box.querySelector('[data-k="issuer"]').textContent = i.issuer;
    box.querySelector('[data-k="valid"]').textContent = `${i.validFrom} to ${i.validTo}`;
    box.querySelector('[data-k="fingerprint"]').textContent = i.fingerprint;
  }
  for (const r of seal.querySelectorAll('input[name="seal-mode"]')) r.checked = r.value === data.mode;
  if (data.mode === 'custom') seal.querySelector('input[value="custom"]').disabled = false;
  document.getElementById('signme-seal-self').hidden = data.mode !== 'self';
};
const setMode = async (mode, regenerate = false) => {
  sealMsg.textContent = mode === 'self' ? t('signme', 'Working… (creating a certificate can take a few seconds)') : t('signme', 'Saving…');
  try {
    showInfo(await postJson(seal.dataset.modeUrl, { mode, regenerate }));
    sealMsg.textContent = regenerate ? t('signme', 'New certificate created') : t('signme', 'Saved');
  } catch (err) {
    sealMsg.textContent = err.message;
  }
};
seal.addEventListener('change', (e) => {
  if (e.target.name === 'seal-mode') setMode(e.target.value);
});
document.getElementById('signme-seal-regen').addEventListener('click', () => {
  if (confirm(t('signme', 'Create a new self-signed certificate? New documents will be sealed with it.'))) setMode('self', true);
});
document.getElementById('signme-seal-upload').addEventListener('submit', async (e) => {
  e.preventDefault();
  sealMsg.textContent = t('signme', 'Uploading…');
  try {
    const res = await fetch(seal.dataset.uploadUrl, {
      method: 'POST',
      headers: { Accept: 'application/json', requesttoken: requestToken() },
      body: new FormData(e.target),
      credentials: 'same-origin',
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.ok) throw new Error(data.error || t('signme', 'Upload failed ({status})', { status: res.status }, undefined, { escape: false }));
    showInfo(data);
    e.target.reset();
    sealMsg.textContent = t('signme', 'Certificate uploaded and in use');
  } catch (err) {
    sealMsg.textContent = err.message;
  }
});

// Trusted timestamp
const tsa = document.getElementById('signme-tsa');
tsa.addEventListener('submit', async (e) => {
  e.preventDefault();
  const on = document.getElementById('signme-tsa-on').checked;
  sealMsg.textContent = on ? t('signme', 'Testing the timestamp service…') : t('signme', 'Saving…');
  try {
    const data = await postJson(tsa.dataset.url, { enabled: on, url: document.getElementById('signme-tsa-url').value });
    sealMsg.textContent = data.test
      ? t('signme', 'Timestamps on. Test timestamp from {authority} at {time}', { authority: data.test.authority || t('signme', 'the service'), time: data.test.time.replace('T', ' ').replace('Z', ' UTC') }, undefined, { escape: false })
      : t('signme', 'Timestamps off');
  } catch (err) {
    sealMsg.textContent = err.message;
  }
});
