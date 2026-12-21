(function () {
  var s = document.currentScript;
  import(new URL('modules/integrations.mjs', s ? s.src : location.href).href).catch(function (e) { console.error('SignMe: could not load the integrations page script', e); });
})();
