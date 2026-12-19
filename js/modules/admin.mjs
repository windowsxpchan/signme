import { postJson } from './pdfview.mjs';

const form = document.getElementById('signme-admin-form');
const msg = document.getElementById('signme-admin-msg');
form.addEventListener('submit', async (e) => {
  e.preventDefault();
  const picked = (name) => [...form.querySelectorAll(`input[name="${name}"]:checked`)].map((i) => i.value);
  msg.textContent = 'Saving…';
  try {
    await postJson(form.dataset.url, {
      senderGroups: picked('sender'),
      oversightGroups: picked('oversight'),
      allowExternal: form.querySelector('#signme-external').checked,
    });
    msg.textContent = 'Saved';
  } catch (err) {
    msg.textContent = err.message;
  }
});
