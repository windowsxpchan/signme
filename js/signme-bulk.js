(function () {
  var s = document.currentScript;
  import(new URL('modules/bulk.mjs', s ? s.src : location.href).href).catch(function (e) { console.error('SignMe: could not load the bulk page script', e); });
})();
