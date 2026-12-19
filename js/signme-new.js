(function () {
  var s = document.currentScript;
  import(new URL('modules/new.mjs', s ? s.src : location.href).href).catch(function (e) { console.error('SignMe: could not load the new page script', e); });
})();
