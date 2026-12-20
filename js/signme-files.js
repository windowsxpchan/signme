/* SignMe actions for PDFs in the Files app: "Request signatures" and "Verify signature".
   Registered as plain objects in both the @nextcloud/files v4 registry and the older v3 array,
   so it works whichever version the Files app bundles. */
(function () {
  'use strict';
  var ICON_SIGN = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="currentColor" d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zm2.92 2.33H5v-.92l9.06-9.06.92.92-9.06 9.06zM20.71 7.04a1 1 0 0 0 0-1.41l-2.34-2.34a1 1 0 0 0-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83zM12 21h9v-2h-7z"/></svg>';
  var ICON_VERIFY = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="currentColor" d="M12 1 3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm-2 16-4-4 1.41-1.41L10 14.17l6.59-6.59L18 9l-8 8z"/></svg>';

  function url(path) {
    if (window.OC && typeof window.OC.generateUrl === 'function') return window.OC.generateUrl('/apps/signme' + path);
    return ((window.OC && window.OC.webroot) || '') + '/index.php/apps/signme' + path;
  }
  function token() {
    return document.head.dataset.requesttoken || (window.OC && window.OC.requestToken) || '';
  }
  // v4 passes one context object {nodes, view, ...}; v3 passes (nodes, view) or (node, view, dir).
  function nodesOf(a) {
    if (a && Array.isArray(a.nodes)) return a.nodes;
    if (Array.isArray(a)) return a;
    return a ? [a] : [];
  }
  function isPdf(n) {
    return n && n.type !== 'folder' && n.mime === 'application/pdf' && (n.permissions === undefined || (n.permissions & 1));
  }
  function fileId(n) {
    return Number(n.fileid !== undefined ? n.fileid : n.id);
  }
  function onePdf(a) {
    var ns = nodesOf(a);
    return ns.length === 1 && isPdf(ns[0]);
  }

  function modal(html) {
    var wrap = document.createElement('div');
    wrap.className = 'signme-files-modal';
    wrap.innerHTML = '<div class="signme-files-card" role="dialog" aria-modal="true">' + html +
      '<div class="signme-files-actions"><button type="button" class="signme-files-close">' + esc(t('signme', 'Close')) + '</button></div></div>';
    wrap.addEventListener('click', function (e) {
      if (e.target === wrap || e.target.classList.contains('signme-files-close')) wrap.remove();
    });
    document.body.appendChild(wrap);
    wrap.querySelector('.signme-files-close').focus();
    return wrap;
  }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
  }

  function verify(node) {
    var m = modal('<h2>' + esc(t('signme', 'Checking signature…')) + '</h2><p>' + esc(t('signme', 'Comparing this file with completed SignMe envelopes.')) + '</p>');
    fetch(url('/verify/file/' + fileId(node)), { headers: { Accept: 'application/json', requesttoken: token() }, credentials: 'same-origin' })
      .then(function (r) { return r.json().then(function (d) { if (!r.ok || !d.ok) throw new Error(d.error || t('signme', 'Check failed')); return d; }); })
      .then(function (d) {
        var card = m.querySelector('.signme-files-card');
        var body;
        if (d.result === 'genuine') {
          body = '<h2 class="ok">✔ ' + esc(t('signme', 'Genuine signed document')) + '</h2><p>' + t('signme', '"{title}" was completed on {date} and has not been changed since.', { title: d.title, date: d.completedAt }) +
            '</p><p>' + t('signme', 'Sent by {sender}. Signed by {signers}.', { sender: d.sender, signers: (d.signers || []).map(function (s) { return s.name; }).join(', ') }) + '</p>' +
            (d.auditIntact ? '' : '<p class="warn">' + esc(t('signme', 'Warning: the envelope\'s audit trail failed its integrity check.')) + '</p>');
        } else if (d.result === 'original') {
          body = '<h2 class="warn">' + esc(t('signme', 'Unsigned original')) + '</h2><p>' + t('signme', 'This is the original upload of "{title}", not the signed copy. Use the PDF named "(signed)".', { title: d.title }) + '</p>';
        } else {
          body = '<h2 class="err">✖ ' + esc(t('signme', 'No match')) + '</h2><p>' + esc(t('signme', 'This file is not a completed SignMe document, or it has been changed after signing.')) + '</p>';
        }
        if (d.seal) body += '<p class="' + (d.seal.ok ? 'ok' : 'err') + '">' + (d.seal.ok ? '✔ ' : '✖ ') + esc(d.seal.text) + '</p>';
        body += '<p class="mono">SHA-256 ' + esc(d.sha256) + '</p>';
        if (d.url) body += '<p><a href="' + esc(d.url) + '">' + esc(t('signme', 'Open the envelope')) + '</a></p>';
        card.innerHTML = body + '<div class="signme-files-actions"><button type="button" class="signme-files-close">' + esc(t('signme', 'Close')) + '</button></div>';
      })
      .catch(function (e) {
        m.querySelector('.signme-files-card').innerHTML = '<h2 class="err">' + esc(t('signme', 'Could not check this file')) + '</h2><p>' + esc(e.message) +
          '</p><div class="signme-files-actions"><button type="button" class="signme-files-close">' + esc(t('signme', 'Close')) + '</button></div>';
      });
  }

  function action(id, name, icon, order, run) {
    return {
      id: id,
      order: order,
      displayName: function () { return name; },
      title: function () { return name; },
      iconSvgInline: function () { return icon; },
      enabled: function (a) { return onePdf(a); },
      exec: function (a) {
        var n = nodesOf(a)[0];
        if (!n) return Promise.resolve(false);
        run(n);
        return Promise.resolve(null);
      },
    };
  }

  var actions = [
    action('signme-request', t('signme', 'Request signatures'), ICON_SIGN, 40, function (n) { window.location.href = url('/new') + '?fileId=' + fileId(n); }),
    action('signme-verify', t('signme', 'Verify signature'), ICON_VERIFY, 41, verify),
  ];

  // @nextcloud/files v4
  var scope = (window._nc_files_scope = window._nc_files_scope || {});
  var v4 = (scope.v4_0 = scope.v4_0 || {});
  if (!(v4.fileActions instanceof Map)) v4.fileActions = new Map();
  // @nextcloud/files v3
  window._nc_fileactions = window._nc_fileactions || [];

  actions.forEach(function (a) {
    if (!v4.fileActions.has(a.id)) v4.fileActions.set(a.id, a);
    if (!window._nc_fileactions.some(function (x) { return x && x.id === a.id; })) window._nc_fileactions.push(a);
  });
})();
