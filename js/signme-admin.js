(function () {
  var s = document.currentScript;
  import(new URL('modules/admin.mjs', s ? s.src : location.href).href).catch(function (e) { console.error('SignMe: could not load the admin page script', e); });
})();
