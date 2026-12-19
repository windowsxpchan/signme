(function () {
  var s = document.currentScript;
  import(new URL('modules/prepare.mjs', s ? s.src : location.href).href).catch(function (e) { console.error('SignMe: could not load the prepare page script', e); });
})();
