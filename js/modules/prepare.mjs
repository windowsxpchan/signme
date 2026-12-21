import { renderDocument, placeBox, postJson, getJson, FIELD_TYPES, readConfig, esc } from './pdfview.mjs';

const cfg = readConfig('signme-config');
const $ = (s) => document.querySelector(s);
const COLORS = ['#2563eb', '#db2777', '#059669', '#d97706', '#7c3aed', '#0891b2', '#dc2626', '#4d7c0f'];
let seq = 0;
const newKey = (p) => p + Date.now().toString(36) + (++seq);

const state = {
  recipients: cfg.recipients.map((r) => ({ key: 'r' + r.id, userId: r.userId || null, name: r.name, email: r.email, order: r.order, role: r.role || '',
    inPerson: !!r.inPerson, useCode: !!r.hasCode, hasCode: !!r.hasCode, accessCode: '' })),
  fields: cfg.fields.map((f) => ({ ...f, key: 'f' + f.id, recipientKey: 'r' + f.recipientId, fkey: f.fkey || newKey('k'), options: Array.isArray(f.options) ? {} : (f.options || {}) })),
  sequential: cfg.sequential,
  active: null,
  placing: null,
  selected: null,
  dirty: false,
};
if (!state.recipients.length) state.recipients.push({ key: newKey('r'), userId: null, name: '', email: '', order: 1, role: '' });
state.active = state.recipients[0].key;
let pages = [];

const colorOf = (rk) => COLORS[Math.max(0, state.recipients.findIndex((r) => r.key === rk)) % COLORS.length];
const recipientOf = (rk) => state.recipients.find((r) => r.key === rk);
const markDirty = () => { state.dirty = true; $('#save-state').textContent = t('signme', 'Unsaved changes'); };

// ---------------------------------------------------------- user search
let searchTimer;
async function suggest(row, r, input) {
  const box = row.querySelector('.suggest');
  const q = input.value.trim();
  clearTimeout(searchTimer);
  if (q.length < 2) { box.hidden = true; return; }
  searchTimer = setTimeout(async () => {
    try {
      const { users } = await getJson(cfg.usersUrl + '?search=' + encodeURIComponent(q));
      box.innerHTML = '';
      for (const u of users) {
        const b = document.createElement('button');
        b.type = 'button';
        b.innerHTML = `${esc(u.name)}<span>${esc(u.userId)}${u.email ? ' · ' + esc(u.email) : ''}</span>`;
        b.addEventListener('mousedown', (e) => { e.preventDefault(); pickUser(r, u); });
        box.append(b);
      }
      const hint = document.createElement('div');
      hint.className = 'hint';
      hint.textContent = cfg.allowExternal
        ? (users.length ? t('signme', 'Or keep typing a name and add an email for someone outside Nextcloud.') : t('signme', 'No Nextcloud users match. Add an email to invite someone from outside.'))
        : (users.length ? t('signme', 'Choose a Nextcloud user.') : t('signme', 'No Nextcloud users match.'));
      box.append(hint);
      box.hidden = false;
    } catch { box.hidden = true; }
  }, 200);
}

function pickUser(r, u) {
  if (state.recipients.some((x) => x !== r && x.userId === u.userId)) { alert(`${u.name} is already a recipient.`); return; }
  r.userId = u.userId; r.name = u.name; r.email = u.email || '';
  markDirty();
  renderRecipients();
  refreshFieldLabels();
}

// ------------------------------------------------------------- recipients
function renderRecipients() {
  const list = $('#recipients');
  list.innerHTML = '';
  state.recipients.forEach((r, i) => {
    const row = document.createElement('div');
    row.className = 'recipient' + (r.key === state.active ? ' active' : '');
    row.style.setProperty('--c', colorOf(r.key));
    const order = `<input class="rorder" type="number" min="1" max="99" title="${t('signme', 'Signing order')}" ${state.sequential ? '' : 'hidden'}>`;
    const del = `<button type="button" class="icon-btn rdel" title="${t('signme', 'Remove recipient')}">×</button>`;
    if (r.userId) {
      row.innerHTML = `<span class="swatch"></span>
        <div class="who">${r.role ? `<span class="rrole-label">${esc(r.role)}</span>` : ''}<b>${esc(r.name)}<span class="chip">Nextcloud</span></b><span>${esc(r.userId)}${r.email ? ' · ' + esc(r.email) : ' · notified in Nextcloud'}</span>
          <input class="rrole" placeholder="${esc(t('signme', 'Role (optional), e.g. Tenant'))}" maxlength="120"></div>
        ${order}${del}`;
    } else {
      row.innerHTML = `<span class="swatch" title="${t('signme', 'Fields you place go to this recipient')}"></span>
        <div class="rfields">
          ${r.role ? `<span class="rrole-label">${esc(r.role)}</span>` : ''}
          <input class="rname" placeholder="${r.role ? t('signme', 'Who signs as {role}?', { role: r.role }) + ' ' : ''}${cfg.allowExternal ? t('signme', 'Search users or type a name') : t('signme', 'Search Nextcloud users')}" maxlength="120" autocomplete="off">
          <input class="remail" type="email" placeholder="email@example.com" maxlength="200" ${cfg.allowExternal ? '' : 'hidden'}>
          <input class="rrole" placeholder="${esc(t('signme', 'Role (optional), e.g. Tenant'))}" maxlength="120">
          <div class="rextra" ${cfg.allowExternal ? '' : 'hidden'}>
            <label class="check small"><input type="checkbox" class="rinperson"> ${esc(t('signme', 'Signs in person on my device'))}</label>
            <label class="check small"><input type="checkbox" class="rusecode"> ${esc(t('signme', 'Require an access code'))}</label>
            <input class="rcode" type="text" maxlength="64" autocomplete="off" hidden>
          </div>
        </div>${order}${del}<div class="suggest" hidden></div>`;
      const name = row.querySelector('.rname');
      const email = row.querySelector('.remail');
      const inp = row.querySelector('.rinperson');
      const use = row.querySelector('.rusecode');
      const code = row.querySelector('.rcode');
      name.value = r.name;
      email.value = r.email;
      inp.checked = r.inPerson;
      use.checked = r.useCode && !r.inPerson;
      use.disabled = r.inPerson;
      code.hidden = !use.checked;
      code.value = r.accessCode;
      code.placeholder = r.hasCode ? t('signme', 'Code set (type to change)') : t('signme', 'Access code (4 to 64 characters)');
      email.placeholder = r.inPerson ? t('signme', 'Email (optional, for their copy)') : 'email@example.com';
      name.addEventListener('input', () => { r.name = name.value; markDirty(); refreshFieldLabels(); renderPropsRecipients(); suggest(row, r, name); });
      name.addEventListener('blur', () => setTimeout(() => (row.querySelector('.suggest').hidden = true), 150));
      email.addEventListener('input', () => { r.email = email.value; markDirty(); });
      inp.addEventListener('change', () => { r.inPerson = inp.checked; if (r.inPerson) r.useCode = false; markDirty(); renderRecipients(); });
      use.addEventListener('change', () => { r.useCode = use.checked; code.hidden = !use.checked; markDirty(); if (use.checked && !r.hasCode) code.focus(); });
      code.addEventListener('input', () => { r.accessCode = code.value; markDirty(); });
    }
    const roleIn = row.querySelector('.rrole');
    roleIn.value = r.role;
    roleIn.addEventListener('input', () => { r.role = roleIn.value; markDirty(); refreshFieldLabels(); renderPropsRecipients(); });
    const ord = row.querySelector('.rorder');
    ord.value = r.order;
    ord.addEventListener('input', () => { r.order = parseInt(ord.value, 10) || 1; markDirty(); });
    row.addEventListener('focusin', () => setActive(r.key));
    row.addEventListener('click', () => setActive(r.key));
    row.querySelector('.rdel').addEventListener('click', (e) => {
      e.stopPropagation();
      if (state.recipients.length === 1) { // the only recipient: clear it instead, keeping its fields
        r.userId = null; r.name = ''; r.email = ''; r.role = '';
        markDirty(); renderRecipients(); refreshFieldLabels();
        return;
      }
      const count = state.fields.filter((f) => f.recipientKey === r.key).length;
      if (count && !confirm(n('signme', 'Remove {name} and their field?', 'Remove {name} and their %n fields?', count, { name: r.name || t('signme', 'this recipient') }, { escape: false }))) return;
      removeRecipient(i, r);
    });
    list.append(row);
  });
  renderPropsRecipients();
}

function removeRecipient(i, r) {
  state.recipients.splice(i, 1);
  state.fields = state.fields.filter((f) => f.recipientKey !== r.key);
  if (state.active === r.key) state.active = state.recipients[0].key;
  markDirty();
  renderRecipients();
  renderFields();
}

function setActive(key) {
  if (state.active === key) return;
  state.active = key;
  document.querySelectorAll('.recipient').forEach((el, i) => el.classList.toggle('active', state.recipients[i]?.key === key));
  document.documentElement.style.setProperty('--active', colorOf(key));
}

function addRecipient(data) {
  const order = Math.max(0, ...state.recipients.map((r) => r.order)) + 1;
  const r = { key: newKey('r'), userId: null, name: '', email: '', order, role: '', ...data };
  state.recipients.push(r);
  state.active = r.key;
  markDirty();
  renderRecipients();
  document.documentElement.style.setProperty('--active', colorOf(r.key));
  return r;
}

$('#add-recipient').addEventListener('click', () => {
  addRecipient({});
  document.querySelector('.recipient:last-of-type .rname')?.focus();
});
$('#add-me').addEventListener('click', () => {
  if (state.recipients.some((r) => r.userId === cfg.me.userId)) return alert(t('signme', 'You are already a recipient.'));
  const empty = state.recipients.find((r) => !r.userId && !r.name && !r.email);
  if (empty) { empty.userId = cfg.me.userId; empty.name = cfg.me.name; empty.email = ''; markDirty(); renderRecipients(); refreshFieldLabels(); }
  else addRecipient({ userId: cfg.me.userId, name: cfg.me.name });
});

$('#allow-reassign').checked = cfg.allowReassign !== false;
$('#allow-reassign').addEventListener('change', markDirty);
$('#sequential').checked = state.sequential;
$('#sequential').addEventListener('change', (e) => { state.sequential = e.target.checked; markDirty(); renderRecipients(); });
$('#doc-title').value = cfg.title;
$('#doc-title').addEventListener('input', markDirty);
$('#message').value = cfg.message;
const protect = $('#protect');
const protectPw = $('#protect-password');
const syncProtect = () => {
  $('#protect-box').hidden = !protect.checked;
  protectPw.placeholder = cfg.protected ? t('signme', 'Password set (type to change)') : t('signme', 'Choose a password (6+ characters)');
};
protect.checked = !!cfg.protected || !!cfg.protectRequested;
syncProtect();
if (cfg.protectRequested) protectPw.placeholder = t('signme', 'This template password-protects the signed PDF: choose a password');
protect.addEventListener('change', () => { syncProtect(); markDirty(); if (protect.checked && !cfg.protected) protectPw.focus(); });
protectPw.addEventListener('input', markDirty);
$('#remind-days').value = String(cfg.remindDays ?? 0);
$('#expire-days').value = String(cfg.expireDays ?? 0);
$('#remind-days').addEventListener('change', markDirty);
$('#expire-days').addEventListener('change', markDirty);
$('#message').addEventListener('input', markDirty);

// ----------------------------------------------------------------- fields
function fieldLabel(f) {
  const r = recipientOf(f.recipientKey);
  const who = r ? (r.name || r.role) : '';
  const what = f.type === 'radio' ? (f.options.value || FIELD_TYPES.radio.label) : (f.options?.label || FIELD_TYPES[f.type].label);
  return (f.options?.cond ? '⤷ ' : '') + what + (who ? ' · ' + who : '');
}

function refreshFieldLabels() {
  document.querySelectorAll('.pfield').forEach((el) => {
    const f = state.fields.find((x) => x.key === el.dataset.key);
    if (f) el.querySelector('.flabel').textContent = fieldLabel(f);
  });
}

function renderFields() {
  document.querySelectorAll('.pfield').forEach((el) => el.remove());
  for (const f of state.fields) {
    const p = pages[f.page];
    if (p) p.layer.append(fieldEl(f));
  }
  showProps();
}

const clamp = (v, lo, hi) => Math.min(Math.max(v, lo), Math.max(lo, hi));

function fieldEl(f) {
  const el = document.createElement('div');
  el.className = `pfield t-${f.type}` + (state.selected === f.key ? ' selected' : '');
  el.dataset.key = f.key;
  el.style.setProperty('--c', colorOf(f.recipientKey));
  el.innerHTML = '<span class="flabel"></span><button type="button" class="fdel" title="' + t('signme', 'Delete') + '">×</button><span class="fresize"></span>';
  el.querySelector('.flabel').textContent = fieldLabel(f);
  el.title = fieldLabel(f) + (f.required ? ' (required)' : ' (optional)');
  placeBox(el, f);

  el.addEventListener('click', (e) => e.stopPropagation());
  el.querySelector('.fdel').addEventListener('pointerdown', (e) => e.stopPropagation());
  el.querySelector('.fdel').addEventListener('click', (e) => { e.stopPropagation(); removeField(f.key); });

  el.addEventListener('pointerdown', (e) => {
    if (e.button !== 0) return;
    e.preventDefault();
    e.stopPropagation();
    select(f.key);
    const resizing = e.target.classList.contains('fresize');
    const rect = el.parentElement.getBoundingClientRect();
    const start = { x: e.clientX, y: e.clientY, fx: f.x, fy: f.y, fw: f.w, fh: f.h };
    el.setPointerCapture(e.pointerId);
    const move = (ev) => {
      const dx = (ev.clientX - start.x) / rect.width;
      const dy = (ev.clientY - start.y) / rect.height;
      if (resizing) {
        f.w = clamp(start.fw + dx, 8 / rect.width, 1 - f.x);
        f.h = clamp(start.fh + dy, 8 / rect.height, 1 - f.y);
      } else {
        f.x = clamp(start.fx + dx, 0, 1 - f.w);
        f.y = clamp(start.fy + dy, 0, 1 - f.h);
      }
      placeBox(el, f);
      markDirty();
    };
    const up = () => { el.removeEventListener('pointermove', move); el.removeEventListener('pointerup', up); };
    el.addEventListener('pointermove', move);
    el.addEventListener('pointerup', up);
  });
  return el;
}

function select(key) {
  state.selected = key;
  document.querySelectorAll('.pfield').forEach((el) => el.classList.toggle('selected', el.dataset.key === key));
  showProps();
}

function removeField(key) {
  state.fields = state.fields.filter((f) => f.key !== key);
  if (state.selected === key) state.selected = null;
  markDirty();
  renderFields();
}

function renderPropsRecipients() {
  const sel = $('#prop-recipient');
  sel.innerHTML = '';
  state.recipients.forEach((r, i) => {
    const o = document.createElement('option');
    o.value = r.key;
    o.textContent = r.name || r.role || t('signme', 'Recipient {number}', { number: i + 1 }, undefined, { escape: false });
    sel.append(o);
  });
  showProps();
}

const TRIGGERS = ['checkbox', 'radio', 'dropdown'];
const groupMembers = (f) => state.fields.filter((x) => x.type === 'radio' && x.recipientKey === f.recipientKey && x.options.group === f.options.group);
/** Trigger choices for a condition: one entry per checkbox, dropdown and option group. */
function triggerList(f) {
  const out = [];
  const seenGroups = new Set();
  for (const x of state.fields) {
    if (x === f || x.recipientKey !== f.recipientKey || !TRIGGERS.includes(x.type) || x.options.cond) continue;
    if (x.type === 'radio') {
      if (seenGroups.has(x.options.group)) continue;
      seenGroups.add(x.options.group);
      if (f.type === 'radio' && f.options.group === x.options.group) continue;
      out.push({ field: x, label: t('signme', 'Option group "{group}"', { group: x.options.group }, undefined, { escape: false }), values: groupMembers(x).map((m) => m.options.value) });
    } else if (x.type === 'checkbox') {
      out.push({ field: x, label: x.options.label || t('signme', 'Checkbox on page {page}', { page: x.page + 1 }, undefined, { escape: false }), values: ['checked', 'unchecked'] });
    } else {
      out.push({ field: x, label: x.options.label || t('signme', 'Dropdown on page {page}', { page: x.page + 1 }, undefined, { escape: false }), values: x.options.choices || [] });
    }
  }
  return out;
}
const eqLabel = (v) => (v === 'checked' ? t('signme', 'ticked') : v === 'unchecked' ? t('signme', 'not ticked') : v);

function showProps() {
  const f = state.fields.find((x) => x.key === state.selected);
  $('#field-props').hidden = !f;
  if (!f) return;
  $('#prop-recipient').value = f.recipientKey;
  $('#prop-required').checked = f.required;
  $('#prop-required').disabled = f.type === 'date';
  $('#prop-label-box').hidden = ['signature', 'initials', 'date', 'radio'].includes(f.type);
  $('#prop-label').value = f.options.label || '';
  $('#prop-choices-box').hidden = f.type !== 'dropdown';
  $('#prop-choices').value = (f.options.choices || []).join('\n');
  $('#prop-radio-box').hidden = f.type !== 'radio';
  $('#prop-group').value = f.options.group || '';
  $('#prop-value').value = f.options.value || '';
  const groups = [...new Set(state.fields.filter((x) => x.type === 'radio' && x.recipientKey === f.recipientKey).map((x) => x.options.group))];
  $('#prop-groups').innerHTML = groups.map((g) => `<option value="${esc(g)}">`).join('');
  // Conditions
  const condBox = $('#prop-cond-box');
  const isTriggerTarget = state.fields.some((x) => x.options.cond && (x.options.cond.field === f.fkey || (f.type === 'radio' && groupMembers(f).some((m) => m.fkey === x.options.cond.field))));
  condBox.hidden = ['signature', 'date'].includes(f.type) || isTriggerTarget;
  if (condBox.hidden) return;
  const list = triggerList(f);
  const sel = $('#prop-cond-field');
  sel.innerHTML = '';
  sel.append(new Option(t('signme', 'Always shown'), ''));
  for (const it of list) sel.append(new Option(it.label, it.field.fkey));
  const cond = f.options.cond;
  const current = cond ? list.find((it) => it.field.fkey === cond.field || (it.field.type === 'radio' && groupMembers(it.field).some((m) => m.fkey === cond.field))) : null;
  sel.value = current ? current.field.fkey : '';
  const eq = $('#prop-cond-eq');
  eq.innerHTML = '';
  $('#prop-cond-eq-box').hidden = !current;
  if (current) {
    for (const v of current.values) eq.append(new Option(eqLabel(v), v));
    eq.value = current.values.includes(cond.equals) ? cond.equals : current.values[0];
  }
}

const selectedField = () => state.fields.find((x) => x.key === state.selected);
$('#prop-label').addEventListener('input', (e) => { const f = selectedField(); if (f) { f.options.label = e.target.value; markDirty(); } });
$('#prop-choices').addEventListener('input', (e) => {
  const f = selectedField();
  if (!f) return;
  f.options.choices = [...new Set(e.target.value.split('\n').map((s) => s.trim()).filter(Boolean))];
  markDirty();
});
$('#prop-choices').addEventListener('change', showProps);
$('#prop-group').addEventListener('change', (e) => { const f = selectedField(); if (f) { f.options.group = e.target.value.trim() || 'group1'; markDirty(); showProps(); } });
$('#prop-value').addEventListener('input', (e) => { const f = selectedField(); if (f) { f.options.value = e.target.value; markDirty(); refreshFieldLabels(); } });
const setCond = () => {
  const f = selectedField();
  if (!f) return;
  const k = $('#prop-cond-field').value;
  if (!k) delete f.options.cond;
  else {
    const it = triggerList(f).find((x) => x.field.fkey === k);
    const eq = $('#prop-cond-eq').value;
    f.options.cond = { field: k, equals: it && it.values.includes(eq) ? eq : (it ? it.values[0] : '') };
  }
  markDirty();
  showProps();
  refreshFieldLabels();
};
$('#prop-cond-field').addEventListener('change', setCond);
$('#prop-cond-eq').addEventListener('change', setCond);

$('#prop-recipient').addEventListener('change', (e) => {
  const f = state.fields.find((x) => x.key === state.selected);
  if (!f) return;
  f.recipientKey = e.target.value;
  markDirty();
  renderFields();
});
$('#prop-required').addEventListener('change', (e) => {
  const f = state.fields.find((x) => x.key === state.selected);
  if (f) { for (const x of f.type === 'radio' ? groupMembers(f) : [f]) x.required = e.target.checked; markDirty(); refreshFieldLabels(); }
});
$('#prop-delete').addEventListener('click', () => state.selected && removeField(state.selected));

// ---------------------------------------------------------------- palette
function setPlacing(type) {
  state.placing = state.placing === type ? null : type;
  document.querySelectorAll('#palette button').forEach((b) => b.classList.toggle('active', b.dataset.type === state.placing));
  document.body.classList.toggle('signme-placing', !!state.placing);
  $('#palette-hint').textContent = state.placing
    ? t('signme', 'Click on the document to place a "{field}" field. Esc to cancel.', { field: FIELD_TYPES[state.placing].label }, undefined, { escape: false })
    : t('signme', 'Pick a field, then click on the document to place it for the highlighted recipient.');
}
document.querySelectorAll('#palette button').forEach((b) => b.addEventListener('click', () => setPlacing(b.dataset.type)));

document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') { setPlacing(null); select(null); }
  if ((e.key === 'Delete' || e.key === 'Backspace') && state.selected && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName)) {
    e.preventDefault();
    removeField(state.selected);
  }
});

function onLayerClick(p, e) {
  if (!state.placing) { select(null); return; }
  const rect = p.layer.getBoundingClientRect();
  const t = FIELD_TYPES[state.placing];
  const w = t.w / p.width;
  const h = t.h / p.height;
  const f = {
    key: newKey('f'), fkey: newKey('k'), recipientKey: state.active, type: state.placing, page: p.index, w, h,
    x: clamp((e.clientX - rect.left) / rect.width - w / 2, 0, 1 - w),
    y: clamp((e.clientY - rect.top) / rect.height - h / 2, 0, 1 - h),
    required: !['checkbox', 'attachment'].includes(state.placing),
    options: {},
  };
  if (f.type === 'dropdown') f.options.choices = [t('signme', 'Option 1'), t('signme', 'Option 2')];
  if (f.type === 'radio') {
    // Join the group of the last option button placed for this recipient, or start one.
    const last = [...state.fields].reverse().find((x) => x.type === 'radio' && x.recipientKey === f.recipientKey);
    f.options.group = last ? last.options.group : 'group' + (new Set(state.fields.filter((x) => x.type === 'radio').map((x) => x.options.group)).size + 1);
    const used = state.fields.filter((x) => x.type === 'radio' && x.recipientKey === f.recipientKey && x.options.group === f.options.group).length;
    f.options.value = t('signme', 'Option {number}', { number: used + 1 }, undefined, { escape: false });
    if (last) f.required = last.required;
  }
  state.fields.push(f);
  markDirty();
  if (!e.shiftKey) setPlacing(null); // hold Shift to place several
  state.selected = f.key;
  renderFields();
}

// ------------------------------------------------------------ save / send
function payload() {
  return {
    title: $('#doc-title').value.trim(),
    message: $('#message').value.trim(),
    sequential: state.sequential,
    allowReassign: $('#allow-reassign').checked,
    remindDays: Number($('#remind-days').value),
    expireDays: Number($('#expire-days').value),
    protect: $('#protect').checked,
    protectPassword: $('#protect').checked ? $('#protect-password').value : '',
    recipients: state.recipients.map((r) => r.userId
      ? { key: r.key, userId: r.userId, order: r.order, role: r.role.trim() }
      : { key: r.key, name: r.name.trim(), email: r.email.trim(), order: r.order, role: r.role.trim(), inPerson: r.inPerson, useCode: r.useCode && !r.inPerson, accessCode: r.accessCode }),
    fields: state.fields.map((f) => ({ recipientKey: f.recipientKey, type: f.type, page: f.page, x: f.x, y: f.y, w: f.w, h: f.h, required: f.required, fkey: f.fkey, options: f.options })),
  };
}

async function save() {
  $('#save-state').textContent = t('signme', 'Saving…');
  try {
    await postJson(cfg.saveUrl, payload());
    state.dirty = false;
    cfg.protected = protect.checked;
    protectPw.value = '';
    syncProtect();
    for (const r of state.recipients) { if (r.useCode && !r.inPerson && (r.accessCode || r.hasCode)) r.hasCode = true; else if (!r.useCode) r.hasCode = false; r.accessCode = ''; }
    if (state.recipients.some((r) => !r.userId)) renderRecipients();
    $('#save-state').textContent = t('signme', 'Saved {time}', { time: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) }, undefined, { escape: false });
    return true;
  } catch (err) {
    $('#save-state').textContent = '';
    alert(err.message);
    return false;
  }
}

$('#save-btn').addEventListener('click', save);
$('#send-btn').addEventListener('click', async () => {
  for (const r of state.recipients) {
    if (!r.userId && (!r.name.trim() || (!r.email.trim() && !r.inPerson))) {
      if (r.role.trim() && !r.name.trim() && !r.email.trim()) return alert(t('signme', 'Choose who signs as {role}.', { role: r.role.trim() }, undefined, { escape: false }));
      return alert(cfg.allowExternal ? t('signme', 'Choose a Nextcloud user, or enter a name and email, for every recipient.') : t('signme', 'Choose a Nextcloud user for every recipient.'));
    }
    if (!state.fields.some((f) => f.recipientKey === r.key && f.type === 'signature')) {
      return alert(t('signme', 'Place at least one signature field for {name}.', { name: r.name }, undefined, { escape: false }));
    }
  }
  if (!confirm(t('signme', 'Send "{title}" to {names}?', { title: $('#doc-title').value, names: state.recipients.map((r) => r.name).join(', ') }, undefined, { escape: false }))) return;
  if ($('#protect').checked && !cfg.protected && !protectPw.value) return alert(t('signme', 'Enter a password for the signed PDF, or turn off password protection.'));
  $('#send-btn').disabled = true;
  if (await save()) {
    try {
      const r = await postJson(cfg.sendUrl);
      state.dirty = false;
      location.href = r.redirect;
      return;
    } catch (err) { alert(err.message); }
  }
  $('#send-btn').disabled = false;
});
$('#delete-btn').addEventListener('click', async () => {
  if (!confirm(t('signme', 'Delete this draft? This cannot be undone.'))) return;
  try {
    const r = await postJson(cfg.deleteUrl);
    state.dirty = false;
    location.href = r.redirect;
  } catch (err) { alert(err.message); }
});
window.addEventListener('beforeunload', (e) => { if (state.dirty) { e.preventDefault(); e.returnValue = ''; } });

// --------------------------------------------------------------- template
const tplBox = $('#tpl-box');
let tplMode = 'new';
const showFrom = (text) => { $('#template-from').hidden = false; $('#template-from').textContent = text; };
if (cfg.template) {
  showFrom(t('signme', 'Started from the template "{name}".', { name: cfg.template.name }, undefined, { escape: false }));
  $('#tpl-update').hidden = !cfg.template.mine;
}
function openTemplateBox(mode) {
  tplMode = mode;
  tplBox.hidden = false;
  $('#tpl-name').closest('label').hidden = mode === 'update';
  $('#tpl-name').value = $('#doc-title').value.trim();
  $('#tpl-keep').checked = state.recipients.some((r) => r.userId === cfg.me.userId);
  $('#tpl-save').textContent = mode === 'update' ? t('signme', 'Update "{name}"', { name: cfg.template.name }, undefined, { escape: false }) : t('signme', 'Save template');
  if (mode === 'new') $('#tpl-name').focus();
}
$('#tpl-open').addEventListener('click', () => openTemplateBox('new'));
$('#tpl-update').addEventListener('click', () => openTemplateBox('update'));
$('#tpl-cancel').addEventListener('click', () => { tplBox.hidden = true; });
$('#tpl-save').addEventListener('click', async () => {
  const update = tplMode === 'update';
  const body = {
    update,
    name: update ? '' : $('#tpl-name').value.trim(),
    roles: state.recipients.map((r) => ({ role: r.role.trim(), keep: $('#tpl-keep').checked })),
  };
  if (!update && !body.name) return alert(t('signme', 'Enter a template name.'));
  if (!(await save())) return;
  $('#tpl-state').textContent = t('signme', 'Saving template…');
  try {
    const r = await postJson(cfg.templateUrl, body);
    cfg.template = { name: r.template.name, mine: true };
    showFrom(t('signme', 'Saved as the template "{name}". Envelopes already created from it are not affected by later changes.', { name: r.template.name }, undefined, { escape: false }));
    $('#tpl-update').hidden = false;
    tplBox.hidden = true;
    $('#tpl-state').innerHTML = esc(t('signme', 'Template saved.')) + ` <a href="${esc(cfg.templatesUrl)}">${esc(t('signme', 'Manage templates'))}</a>`;
  } catch (err) {
    $('#tpl-state').textContent = '';
    alert(err.message);
  }
});
// ------------------------------------------------------------------ start
renderRecipients();
document.documentElement.style.setProperty('--active', colorOf(state.active));
try {
  pages = await renderDocument(cfg.pdfUrl, $('#viewer'), cfg.workerUrl);
  pages.forEach((p) => p.layer.addEventListener('click', (e) => onLayerClick(p, e)));
  renderFields();
} catch (err) {
  $('#viewer').innerHTML = '<div class="loading error">Could not display the PDF: ' + esc(err.message || err) + '</div>';
}
