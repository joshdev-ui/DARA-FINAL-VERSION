// Photo / 3D switch on the product page. Plain script, no libraries: it only
// toggles which panel is shown. On the FIRST time the customer opens the 3D tab
// it fetches the real viewer (Three.js), so nobody downloads the 3D code or the
// model file unless they ask for it.
(function () {
  var mount = document.querySelector('.model-viewer[data-model]');
  var tabs = Array.prototype.slice.call(document.querySelectorAll('.media-tab[data-media]'));
  var photo = document.querySelector('[data-media-panel="photo"]');
  if (!mount || !tabs.length) return;

  var failed = false;

  function show(which) {
    if (which === 'model' && failed) which = 'photo';
    var isModel = which === 'model';
    tabs.forEach(function (t) {
      var on = t.getAttribute('data-media') === which;
      t.classList.toggle('is-active', on);
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      t.tabIndex = on ? 0 : -1;
    });
    if (photo) photo.hidden = isModel;
    mount.hidden = !isModel;
    if (isModel) start();
  }

  function start() {
    if (mount.dataset.started) return;            // already loaded; just show it
    mount.dataset.started = '1';
    window.__dara3dMount = mount;
    import('/assets/model-viewer.js').catch(function (err) {
      // Three.js or the viewer could not be fetched (offline, blocked CDN):
      // fall back to the photo and stop offering 3D on this page.
      console.error('3D viewer could not start:', err);
      failed = true;
      mount.classList.add('is-failed');
      var status = mount.querySelector('.model-status');
      if (status) status.textContent = '';
      show('photo');
    });
  }

  tabs.forEach(function (t, i) {
    t.addEventListener('click', function () { show(t.getAttribute('data-media')); });
    t.addEventListener('keydown', function (e) {
      if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
      e.preventDefault();
      var n = tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
      n.focus();
      show(n.getAttribute('data-media'));
    });
  });
})();
