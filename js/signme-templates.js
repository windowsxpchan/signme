(function () {
  var s = document.currentScript;
  import(new URL('modules/templates.mjs', s ? s.src : location.href).href).catch(function (e) { console.error('SignMe: could not load the templates page script', e); });
})();
