// DARA 3D product viewer (Three.js). Runs ONLY after the customer opens the
// "View in 3D" tab — never on page load — so customers who never use it
// download neither Three.js (~227 KB) nor the model file.
//
// The page provides (see customer/item.php):
//   <div class="model-viewer" data-model="/assets/models/x.glb" hidden>
//   <script type="importmap"> mapping the bare name "three" to assets/motion/vendor </script>
//   <script type="module" src="/assets/model-viewer-tabs.js">   (tiny, plain)
// That tab script loads THIS file on first use. If the model fails to load,
// the viewer hides itself and the ordinary product photo stays.
import * as THREE from 'three';
import { GLTFLoader } from 'three/addons/loaders/GLTFLoader.js';

// The tab script passes the mount element through this global, set just before import().
const mount = window.__dara3dMount;
if (!mount) throw new Error('model-viewer.js loaded without a viewer element');

initViewer(mount);

function backToPhoto() {
  const back = document.querySelector('.media-tab[data-media="photo"]');
  if (back) back.click();
}

function initViewer(mount) {
  const url = mount.dataset.model;
  const status = mount.querySelector('.model-status');
  const bar = mount.querySelector('.model-progress span');
  const hint = mount.querySelector('.model-hint');

  let renderer;
  try {
    renderer = new THREE.WebGLRenderer({ antialias: true, alpha: true });
  } catch (err) {
    // No WebGL on this device: fall back to the photo.
    console.warn('3D view unavailable (WebGL not supported):', err);
    mount.classList.add('is-failed');
    backToPhoto();
    return;
  }
  renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
  renderer.outputColorSpace = THREE.SRGBColorSpace;
  const el = renderer.domElement;
  el.setAttribute('role', 'img');
  el.setAttribute('aria-label', '3D view of this product. Drag to rotate, scroll to zoom.');
  mount.insertBefore(el, status);

  const scene = new THREE.Scene();
  const camera = new THREE.PerspectiveCamera(38, 1, 0.01, 100);

  // Soft studio lighting so leather reads as leather: key, fill and sky.
  scene.add(new THREE.HemisphereLight(0xfff6e8, 0xb9b0a0, 1.5));
  const key = new THREE.DirectionalLight(0xffffff, 2.2); key.position.set(3, 5, 4); scene.add(key);
  const fill = new THREE.DirectionalLight(0xfff0dd, 0.9); fill.position.set(-4, 2, -2); scene.add(fill);

  // ---- camera distance limits (refined once the model's shape is known) ----
  let radius = 3.2, minRadius = 0.8, maxRadius = 12;

  const fit = () => {
    const w = mount.clientWidth, h = mount.clientHeight;
    if (!w || !h) return;
    renderer.setSize(w, h, false);
    camera.aspect = w / h;
    camera.updateProjectionMatrix();
  };
  new ResizeObserver(fit).observe(mount);
  requestAnimationFrame(fit);          // the panel was hidden until now, so measure after layout

  // ---- render on demand ------------------------------------------------------
  // Draw only when something changed (model ready, camera moved, panel resized),
  // so an idle viewer uses no battery.
  let loaded = false, dirty = true;
  const markDirty = () => { dirty = true; };
  renderer.setAnimationLoop(() => {
    if (!dirty || !loaded) return;
    renderer.render(scene, camera);
    dirty = false;
  });
  new ResizeObserver(markDirty).observe(mount);

  // ---- load -----------------------------------------------------------------
  const t0 = performance.now();
  new GLTFLoader().load(url, (gltf) => {
    const root = gltf.scene;
    // Centre on the origin and scale to a fixed size so every model frames the same way.
    const box = new THREE.Box3().setFromObject(root);
    const size = box.getSize(new THREE.Vector3()), centre = box.getCenter(new THREE.Vector3());
    const s = 2.0 / Math.max(size.x, size.y, size.z);
    root.position.copy(centre).multiplyScalar(-s);
    root.scale.setScalar(s);
    scene.add(root);

    // Frame the model so it fits with a margin whichever way it is turned. The
    // frame's short side is the limit, so tall and wide products both fit.
    //
    // A bounding sphere is a safe but loose estimate for a long, thin object like a
    // seat (it is sized by the diagonal). Use the longest axis instead, widened a
    // little so the far side of a turned model still stays in view.
    const longest = Math.max(size.x, size.y, size.z) * s;          // model is scaled so this is 2.0
    const half = longest * 0.62;
    const fovRad = THREE.MathUtils.degToRad(camera.fov);
    const limit = Math.min(fovRad, 2 * Math.atan(Math.tan(fovRad / 2) * camera.aspect));
    radius = Math.max(1.2, half / Math.sin(limit / 2));
    minRadius = radius * 0.45;                                     // allow zooming in close
    maxRadius = radius * 3;                                        // ... and well out

    fit();
    apply();
    loaded = true; markDirty();
    mount.classList.add('is-ready');
    mount.setAttribute('data-load-ms', String(Math.round(performance.now() - t0)));
    if (hint) hint.hidden = false;
  }, (ev) => {
    if (ev.total && bar) bar.style.width = Math.round(ev.loaded / ev.total * 100) + '%';
  }, (err) => {
    // Never leave the customer with an empty box: go back to the photo.
    console.error('3D model failed to load:', err);
    mount.classList.add('is-failed');
    backToPhoto();
  });

  // ---- drag to rotate, wheel / pinch to zoom (written by hand; no extra library) ----
  let theta = 0.55, phi = 1.25;
  let dragging = false, lastX = 0, lastY = 0;
  function apply() {
    camera.position.set(radius * Math.sin(phi) * Math.sin(theta),
                        radius * Math.cos(phi),
                        radius * Math.sin(phi) * Math.cos(theta));
    camera.lookAt(0, 0, 0);
  }
  apply();

  el.style.touchAction = 'none';           // the page still scrolls normally outside the viewer
  el.style.cursor = 'grab';
  // Once the customer has turned or zoomed the model, they know how it works:
  // fade the hint out so it never sits on top of what they are looking at.
  const dismissHint = () => { if (hint) hint.classList.add('is-dismissed'); };
  el.addEventListener('pointerdown', (e) => {
    dragging = true; lastX = e.clientX; lastY = e.clientY; el.setPointerCapture(e.pointerId);
    el.style.cursor = 'grabbing';
    dismissHint();
  });
  el.addEventListener('pointermove', (e) => {
    if (!dragging) return;
    const dx = e.clientX - lastX, dy = e.clientY - lastY;
    lastX = e.clientX; lastY = e.clientY;
    theta -= dx * 0.0075;
    phi = Math.min(3.0, Math.max(0.15, phi - dy * 0.0075));
    apply(); markDirty();
  });
  const stop = () => { dragging = false; el.style.cursor = 'grab'; };
  el.addEventListener('pointerup', stop);
  el.addEventListener('pointercancel', stop);
  el.addEventListener('wheel', (e) => {
    e.preventDefault();
    dismissHint();
    radius = Math.min(maxRadius, Math.max(minRadius, radius * (1 + Math.sign(e.deltaY) * 0.1)));
    apply(); markDirty();
  }, { passive: false });
}
