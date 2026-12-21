import { renderDocument, placeBox, postJson, postForm, readConfig } from './pdfview.mjs';

const cfg = readConfig('signme-config');
const $ = (s) => document.querySelector(s);
const values = {};      // field id -> value
const widgets = {};     // field id -> element
const adopted = { signature: null, initials: null };
const today = new Date().toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
const initialsOf = (n) => n.split(/\s+/).filter(Boolean).map((w) => w[0].toUpperCase()).join('').slice(0, 4);

// ------------------------------------------------------------- previews
function sigPreview(sig) {
  if (sig.kind === 'type') {
    const s = document.createElement('span');
    s.className = 'signme-typed';
    s.textContent = sig.text;
    return s;
  }
  let minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity, d = '';
  for (const st of sig.strokes) {
    st.forEach(([x, y], i) => {
      minX = Math.min(minX, x); maxX = Math.max(maxX, x); minY = Math.min(minY, y); maxY = Math.max(maxY, y);
      d += (i ? 'L' : 'M') + x + ' ' + y + ' ';
    });
  }
  const ns = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(ns, 'svg');
  svg.setAttribute('viewBox', `${minX - 3} ${minY - 3} ${maxX - minX + 6} ${maxY - minY + 6}`);
  svg.setAttribute('preserveAspectRatio', 'xMidYMid meet');
  const path = document.createElementNS(ns, 'path');
  path.setAttribute('d', d);
  path.setAttribute('fill', 'none');
  path.setAttribute('stroke', '#0d1a73');
  path.setAttribute('stroke-width', '2.6');
  path.setAttribute('stroke-linecap', 'round');
  path.setAttribute('stroke-linejoin', 'round');
  svg.append(path);
  return svg;
}

// --------------------------------------------------------------- fields
const byKey = Object.fromEntries(cfg.fields.map((f) => [f.fkey, f]));
const opt = (f) => f.options || {};
const groupOf = (f) => cfg.fields.filter((x) => x.type === 'radio' && opt(x).group === opt(f).group);

/** What a trigger field says now (mirrors EnvelopeService::triggerStates). */
function stateOf(f) {
  if (f.type === 'checkbox') return values[f.id] === true ? 'checked' : 'unchecked';
  if (f.type === 'dropdown') return values[f.id] || '';
  if (f.type === 'radio') { const p = groupOf(f).find((x) => values[x.id] === true); return p ? opt(p).value : ''; }
  return '';
}
function visible(f) {
  const c = opt(f).cond;
  if (!c) return true;
  const trig = byKey[c.field];
  return !!trig && stateOf(trig) === c.equals;
}

function isDone(f) {
  const v = values[f.id];
  if (!visible(f)) return true;
  if (f.type === 'checkbox') return !f.required || v === true;
  if (f.type === 'radio') return !f.required || groupOf(f).some((x) => values[x.id] === true);
  if (f.type === 'date') return true;
  return v !== undefined && v !== null && String(typeof v === 'object' ? 'x' : v).trim() !== '';
}

function updateVisibility() {
  for (const f of cfg.fields) widgets[f.id]?.classList.toggle('hidden-cond', !visible(f));
}

function updateProgress() {
  updateVisibility();
  const req = cfg.fields.filter((f) => f.required && visible(f) && (f.type !== 'radio' || groupOf(f)[0] === f));
  const done = req.filter(isDone).length;
  $('#progress-text').textContent = req.length ? n('signme', '{done} of %n required field', '{done} of %n required fields', req.length, { done }, { escape: false }) : t('signme', 'No required fields');
  $('#progress-bar').style.width = (req.length ? (100 * done) / req.length : 100) + '%';
  $('#finish-btn').disabled = done < req.length;
  for (const f of cfg.fields) widgets[f.id]?.classList.toggle('done', isDone(f));
}

function buildWidget(f, p) {
  const el = document.createElement('div');
  el.className = `sfield t-${f.type}` + (f.required ? ' required' : '');
  placeBox(el, f);
  const fontPx = Math.max(9, Math.min(16, f.h * p.wrap.clientHeight * 0.62));

  if (f.type === 'signature' || f.type === 'initials') {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'sign-btn';
    btn.innerHTML = `<span>${f.type === 'signature' ? '✍ ' + t('signme', 'Sign') : t('signme', 'Initial')}</span>`;
    btn.addEventListener('click', () => {
      if (values[f.id]) return openAdopt(f.type, f); // change it
      if (adopted[f.type]) apply(f, adopted[f.type]);
      else openAdopt(f.type, f);
    });
    el.append(btn);
  } else if (f.type === 'date') {
    el.textContent = today;
    el.style.fontSize = fontPx + 'px';
    el.title = t('signme', 'Filled in automatically with the signing date');
  } else if (f.type === 'checkbox') {
    const cb = document.createElement('input');
    cb.type = 'checkbox';
    if (opt(f).label) cb.title = cb.ariaLabel = opt(f).label;
    cb.addEventListener('change', () => { values[f.id] = cb.checked; updateProgress(); });
    el.append(cb);
  } else if (f.type === 'radio') {
    const rb = document.createElement('input');
    rb.type = 'radio';
    rb.name = 'g-' + opt(f).group;
    rb.title = rb.ariaLabel = opt(f).value;
    rb.addEventListener('change', () => { for (const x of groupOf(f)) values[x.id] = x === f; updateProgress(); });
    el.append(rb);
  } else if (f.type === 'dropdown') {
    const sel = document.createElement('select');
    sel.style.fontSize = fontPx + 'px';
    sel.ariaLabel = opt(f).label || t('signme', 'Choose');
    sel.append(new Option(opt(f).label || t('signme', 'Choose…'), ''));
    for (const c of opt(f).choices || []) sel.append(new Option(c, c));
    sel.addEventListener('change', () => { values[f.id] = sel.value || null; updateProgress(); });
    el.append(sel);
  } else if (f.type === 'attachment') {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'attach-btn';
    const file = document.createElement('input');
    file.type = 'file';
    file.accept = 'application/pdf,image/png,image/jpeg';
    file.hidden = true;
    const show = (a) => {
      btn.textContent = a ? '📎 ' + a.name : '📎 ' + (opt(f).label || t('signme', 'Attach a file'));
      btn.title = a ? t('signme', 'Click to replace or remove') : t('signme', 'PDF, PNG or JPEG, up to 10 MB');
    };
    if (f.attachment) values[f.id] = f.attachment;
    show(f.attachment);
    btn.addEventListener('click', () => {
      if (values[f.id] && confirm(t('signme', 'Remove "{name}"? Choose Cancel to replace it instead.', { name: values[f.id].name }, undefined, { escape: false }))) {
        const fd = new FormData();
        fd.append('field', f.id);
        fd.append('remove', '1');
        postForm(cfg.attachUrl, fd).then(() => { values[f.id] = null; show(null); updateProgress(); }).catch((e) => alert(e.message));
        return;
      }
      file.click();
    });
    file.addEventListener('change', async () => {
      const chosen = file.files[0];
      file.value = '';
      if (!chosen) return;
      if (chosen.size > cfg.maxAttachment) return alert(t('signme', 'Attach a PDF, PNG or JPEG file of up to 10 MB.'));
      const fd = new FormData();
      fd.append('field', f.id);
      fd.append('file', chosen);
      btn.disabled = true;
      btn.textContent = t('signme', 'Uploading…');
      try {
        const r = await postForm(cfg.attachUrl, fd);
        values[f.id] = r.attachment;
      } catch (e) { alert(e.message); }
      btn.disabled = false;
      show(values[f.id]);
      updateProgress();
    });
    el.append(btn, file);
  } else {
    const input = document.createElement('input');
    input.maxLength = 500;
    input.placeholder = f.type === 'name' ? t('signme', 'Full name') : (f.required ? t('signme', 'Required') : t('signme', 'Optional'));
    input.style.fontSize = fontPx + 'px';
    if (opt(f).label) { input.placeholder = opt(f).label; input.ariaLabel = opt(f).label; }
    if (f.type === 'name') { input.value = cfg.name; values[f.id] = cfg.name; }
    input.addEventListener('input', () => { values[f.id] = input.value; updateProgress(); });
    el.append(input);
  }
  widgets[f.id] = el;
  p.layer.append(el);
}

function apply(f, sig) {
  values[f.id] = sig;
  const btn = widgets[f.id].querySelector('.sign-btn');
  btn.innerHTML = '';
  btn.append(sigPreview(sig));
  btn.title = t('signme', 'Click to change');
  updateProgress();
}

// ---------------------------------------------------------- adopt modal
const pad = $('#pad');
const ctx = pad.getContext('2d');
let strokes = [];
let mode = 'draw';
let adoptFor = null;

function sizePad() {
  const r = pad.getBoundingClientRect();
  const dpr = window.devicePixelRatio || 1;
  pad.width = r.width * dpr;
  pad.height = r.height * dpr;
  ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
  redraw();
}

function redraw() {
  ctx.clearRect(0, 0, pad.width, pad.height);
  ctx.strokeStyle = '#0d1a73';
  ctx.lineWidth = 2.6;
  ctx.lineCap = ctx.lineJoin = 'round';
  for (const st of strokes) {
    ctx.beginPath();
    st.forEach(([x, y], i) => (i ? ctx.lineTo(x, y) : ctx.moveTo(x, y)));
    if (st.length === 1) ctx.lineTo(st[0][0] + 0.5, st[0][1] + 0.5);
    ctx.stroke();
  }
  $('#pad-hint').hidden = strokes.length > 0;
}

pad.addEventListener('pointerdown', (e) => {
  e.preventDefault();
  pad.setPointerCapture(e.pointerId);
  const r = pad.getBoundingClientRect();
  const st = [[+(e.clientX - r.left).toFixed(1), +(e.clientY - r.top).toFixed(1)]];
  strokes.push(st);
  const move = (ev) => {
    for (const pe of ev.getCoalescedEvents ? ev.getCoalescedEvents() : [ev]) {
      const pt = [+(pe.clientX - r.left).toFixed(1), +(pe.clientY - r.top).toFixed(1)];
      const last = st[st.length - 1];
      if (Math.hypot(pt[0] - last[0], pt[1] - last[1]) >= 1.2) st.push(pt);
    }
    redraw();
  };
  const up = () => { pad.removeEventListener('pointermove', move); pad.removeEventListener('pointerup', up); redraw(); };
  pad.addEventListener('pointermove', move);
  pad.addEventListener('pointerup', up);
  redraw();
});
$('#pad-clear').addEventListener('click', () => { strokes = []; redraw(); });

function setMode(m) {
  mode = m;
  document.querySelectorAll('#adopt-modal .seg button').forEach((b) => b.classList.toggle('active', b.dataset.mode === m));
  document.querySelectorAll('.adopt-pane').forEach((p) => (p.hidden = p.dataset.pane !== m));
  if (m === 'draw') requestAnimationFrame(sizePad);
  else $('#typed-input').focus();
}
document.querySelectorAll('#adopt-modal .seg button').forEach((b) => b.addEventListener('click', () => setMode(b.dataset.mode)));
$('#typed-input').addEventListener('input', () => ($('#typed-preview').textContent = $('#typed-input').value));

function openAdopt(kind, field) {
  adoptFor = { kind, field };
  $('#adopt-title').textContent = kind === 'signature' ? t('signme', 'Adopt your signature') : t('signme', 'Adopt your initials');
  $('#adopt-agree').textContent = kind === 'signature'
    ? t('signme', 'By selecting "Adopt and sign", I agree that this mark is my electronic signature.')
    : t('signme', 'By selecting "Adopt and sign", I agree that this mark is my electronic initials.');
  const prev = adopted[kind];
  strokes = prev && prev.kind === 'draw' ? prev.strokes.map((s) => s.map((p) => [...p])) : [];
  $('#typed-input').value = prev && prev.kind === 'type' ? prev.text : (kind === 'signature' ? cfg.name : initialsOf(cfg.name));
  $('#typed-preview').textContent = $('#typed-input').value;
  $('#adopt-modal').hidden = false;
  setMode(prev && prev.kind === 'type' ? 'type' : 'draw');
}

$('#adopt-cancel').addEventListener('click', () => ($('#adopt-modal').hidden = true));
$('#adopt-ok').addEventListener('click', () => {
  let sig;
  if (mode === 'draw') {
    if (strokes.reduce((n, s) => n + s.length, 0) < 4) return alert(adoptFor.kind === 'initials' ? t('signme', 'Please draw your initials first.') : t('signme', 'Please draw your signature first.'));
    sig = { kind: 'draw', strokes: strokes.map((s) => s.map((p) => [...p])) };
  } else {
    const text = $('#typed-input').value.trim();
    if (!text) return alert(adoptFor.kind === 'initials' ? t('signme', 'Please type your initials.') : t('signme', 'Please type your name.'));
    sig = { kind: 'type', text };
  }
  adopted[adoptFor.kind] = sig;
  // Re-apply to fields of this kind that already used the previous version.
  for (const f of cfg.fields) if (f.type === adoptFor.kind && values[f.id]) apply(f, sig);
  apply(adoptFor.field, sig);
  $('#adopt-modal').hidden = true;
});
window.addEventListener('resize', () => { if (!$('#adopt-modal').hidden && mode === 'draw') sizePad(); });

// ---------------------------------------------------------- consent etc.
let consented = cfg.consented;
const consentCheck = $('#consent-check');
consentCheck.addEventListener('change', () => ($('#consent-ok').disabled = !consentCheck.checked));
$('#consent-ok').addEventListener('click', async () => {
  try {
    await postJson(cfg.consentUrl);
    consented = true;
    $('#consent-modal').hidden = true;
  } catch (err) { alert(err.message); }
});
const openDecline = () => { $('#consent-modal').hidden = true; $('#decline-modal').hidden = false; };
$('#consent-decline').addEventListener('click', openDecline);
$('#decline-open').addEventListener('click', () => { document.querySelector('details.menu').open = false; openDecline(); });
$('#decline-cancel').addEventListener('click', () => {
  $('#decline-modal').hidden = true;
  if (!consented) $('#consent-modal').hidden = false;
});
$('#decline-ok').addEventListener('click', async () => {
  try {
    const r = await postJson(cfg.declineUrl, { reason: $('#decline-reason').value });
    location.href = r.redirect;
  } catch (err) { alert(err.message); }
});

// Pass the request on to someone else.
if ($('#reassign-open')) {
  $('#reassign-open').addEventListener('click', () => { document.querySelector('details.menu').open = false; $('#reassign-modal').hidden = false; });
  $('#reassign-cancel').addEventListener('click', () => ($('#reassign-modal').hidden = true));
  $('#reassign-ok').addEventListener('click', async () => {
    const btn = $('#reassign-ok');
    btn.disabled = true;
    try {
      const r = await postJson(cfg.reassignUrl, { name: $('#reassign-name').value, email: $('#reassign-email').value, reason: $('#reassign-reason').value });
      $('#reassign-modal').hidden = true;
      document.querySelector('.signme-signing').innerHTML = '';
      const card = document.createElement('div');
      card.className = 'card center-card';
      card.innerHTML = '<div class="icon">↪</div><h2></h2><p class="muted"></p>';
      card.querySelector('h2').textContent = t('signme', 'Passed on');
      card.querySelector('p').textContent = r.message;
      document.querySelector('.signme-signing').append(card);
    } catch (err) { alert(err.message); btn.disabled = false; }
  });
}

$('#next-btn').addEventListener('click', () => {
  const f = cfg.fields.find((x) => x.required && visible(x) && !isDone(x)) || cfg.fields.find((x) => visible(x) && !isDone(x));
  if (!f) { $('#finish-btn').focus(); return; }
  const el = widgets[f.id];
  el.scrollIntoView({ behavior: 'smooth', block: 'center' });
  el.classList.remove('pulse');
  void el.offsetWidth;
  el.classList.add('pulse');
  el.querySelector('input,button')?.focus({ preventScroll: true });
});

$('#finish-btn').addEventListener('click', async () => {
  const fields = {};
  for (const f of cfg.fields) {
    if (f.type === 'attachment') continue; // already uploaded
    fields[f.id] = !visible(f) ? null : f.type === 'date' ? true : (values[f.id] ?? null);
  }
  const btn = $('#finish-btn');
  btn.disabled = true;
  btn.textContent = t('signme', 'Finishing…');
  try {
    const r = await postJson(cfg.submitUrl, { fields });
    location.href = r.redirect;
  } catch (err) {
    alert(err.message);
    btn.disabled = false;
    btn.textContent = t('signme', 'Finish');
  }
});

// ---------------------------------------------------------------- start
if (!cfg.consented) $('#consent-modal').hidden = false;
try {
  const pages = await renderDocument(cfg.pdfUrl, $('#viewer'), cfg.workerUrl);
  for (const f of cfg.fields) if (pages[f.page]) buildWidget(f, pages[f.page]);
  updateProgress();
} catch (err) {
  $('#viewer').innerHTML = '<div class="loading error">Could not display the document. Reload the page to try again.</div>';
}
