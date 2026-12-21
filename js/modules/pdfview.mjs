// Renders every page of a PDF with the bundled PDF.js and returns an overlay layer per page.
// Field positions are stored as fractions (0..1) of the page, so they are independent of zoom.
let libPromise;

function pdfjs(workerUrl) {
  libPromise ??= import(new URL('../vendor/pdf.min.mjs', import.meta.url).href).then((lib) => {
    lib.GlobalWorkerOptions.workerSrc = workerUrl || new URL('../vendor/pdf.worker.min.mjs', import.meta.url).href;
    return lib;
  });
  return libPromise;
}

export function readConfig(id) {
  return JSON.parse(document.getElementById(id).textContent);
}

export async function renderDocument(url, container, workerUrl) {
  const lib = await pdfjs(workerUrl);
  const pdf = await lib.getDocument({ url, isEvalSupported: false, withCredentials: true }).promise;
  container.innerHTML = '';
  const pages = [];
  const cssW = Math.max(300, Math.min(container.clientWidth - 32, 900));
  const dpr = Math.min(window.devicePixelRatio || 1, 2);

  for (let i = 1; i <= pdf.numPages; i++) {
    const page = await pdf.getPage(i);
    const base = page.getViewport({ scale: 1 });
    const cssH = cssW * base.height / base.width;
    const vp = page.getViewport({ scale: (cssW / base.width) * dpr });

    const wrap = document.createElement('div');
    wrap.className = 'pdf-page';
    wrap.style.width = cssW + 'px';
    wrap.style.height = cssH + 'px';
    const canvas = document.createElement('canvas');
    canvas.width = Math.floor(vp.width);
    canvas.height = Math.floor(vp.height);
    const layer = document.createElement('div');
    layer.className = 'field-layer';
    layer.dataset.page = String(i - 1);
    const num = document.createElement('div');
    num.className = 'page-num';
    num.textContent = t('signme', 'Page {page} of {pages}', { page: i, pages: pdf.numPages }, undefined, { escape: false });
    wrap.append(canvas, layer);
    container.append(wrap, num);

    await page.render({ canvasContext: canvas.getContext('2d'), viewport: vp }).promise;
    pages.push({ index: i - 1, wrap, layer, width: base.width, height: base.height });
  }
  return pages;
}

export function placeBox(el, f) {
  el.style.left = f.x * 100 + '%';
  el.style.top = f.y * 100 + '%';
  el.style.width = f.w * 100 + '%';
  el.style.height = f.h * 100 + '%';
}

export function requestToken() {
  return document.head.dataset.requesttoken || window.OC?.requestToken || '';
}

export async function postJson(url, body) {
  const res = await fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', requesttoken: requestToken() },
    body: JSON.stringify(body || {}),
    credentials: 'same-origin',
  });
  let data = {};
  try { data = await res.json(); } catch { /* non-JSON error page */ }
  if (!res.ok || !data.ok) {
    const err = new Error(data.error || data.message || t('signme', 'Request failed ({status})', { status: res.status }, undefined, { escape: false }));
    err.data = data;
    throw err;
  }
  return data;
}

export async function getJson(url) {
  const res = await fetch(url, { headers: { Accept: 'application/json', requesttoken: requestToken() }, credentials: 'same-origin' });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || data.ok === false) throw new Error(data.error || t('signme', 'Request failed ({status})', { status: res.status }, undefined, { escape: false }));
  return data;
}

export const FIELD_TYPES = {
  signature: { label: t('signme', 'Signature'), w: 170, h: 46 },
  initials: { label: t('signme', 'Initials'), w: 64, h: 40 },
  date: { label: t('signme', 'Date signed'), w: 110, h: 20 },
  name: { label: t('signme', 'Full name'), w: 160, h: 20 },
  text: { label: t('signme', 'Text'), w: 160, h: 20 },
  checkbox: { label: t('signme', 'Checkbox'), w: 16, h: 16 },
  dropdown: { label: t('signme', 'Dropdown'), w: 150, h: 22 },
  radio: { label: t('signme', 'Option button'), w: 16, h: 16 },
  attachment: { label: t('signme', 'Attachment'), w: 150, h: 26 },
};

/** Uploads one file as multipart/form-data and returns the JSON reply. */
export async function postForm(url, form) {
  const res = await fetch(url, { method: 'POST', body: form, headers: { Accept: 'application/json', requesttoken: requestToken() }, credentials: 'same-origin' });
  let data = {};
  try { data = await res.json(); } catch (e) { /* not JSON */ }
  if (!res.ok || data.ok === false) throw new Error(data.error || t('signme', 'Something went wrong. Please try again.'));
  return data;
}

export const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
