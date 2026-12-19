(function () {
  var s = document.currentScript;
  import(new URL('modules/sign.mjs', s ? s.src : location.href).href).catch(function (e) { console.error('SignMe: could not load the sign page script', e); });
})();
