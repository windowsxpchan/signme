(function () {
  var s = document.currentScript;
  import(new URL('modules/show.mjs', s ? s.src : location.href).href).catch(function (e) { console.error('SignMe: could not load the show page script', e); });
})();
