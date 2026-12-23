// The 3D armchair on the Upholstery page. Built from simple shapes in code (no
// model file). Scrolling takes off the old cover and foam, shows the frame, then
// puts on new foam and new fabric. Colors come from the swatches.
import * as THREE from './vendor/three.module.min.js';

const root = document.querySelector('[data-rebuild]');
const view = root.querySelector('.rebuild-view');
const canvas = view.querySelector('canvas');
const motion = document.documentElement.classList.contains('motion') && window.gsap;

let renderer;
try { renderer = new THREE.WebGLRenderer({ canvas, antialias: true, alpha: true }); }
catch (e) { view.classList.add('is-photo'); canvas.remove(); }
if (renderer) build();

function build() {
  renderer.shadowMap.enabled = true;
  renderer.shadowMap.type = THREE.PCFSoftShadowMap;
  renderer.toneMapping = THREE.NeutralToneMapping;
  renderer.toneMappingExposure = 1.16;

  const scene = new THREE.Scene();
  const camera = new THREE.PerspectiveCamera(26, 1, 0.1, 60);

  // Light: a big window on the left, a soft fill, and a plain room for reflections.
  const room = new THREE.Scene();
  const wall = (c, i, x, y, z, w, h) => {
    const m = new THREE.Mesh(new THREE.PlaneGeometry(w, h), new THREE.MeshBasicMaterial({ color: new THREE.Color(c).multiplyScalar(i), side: THREE.DoubleSide }));
    m.position.set(x, y, z); m.lookAt(0, 0, 0); room.add(m);
  };
  room.background = new THREE.Color('#b9b0a2');
  wall('#fff6e8', 5, -6, 4, 3, 5, 6); wall('#ffffff', 2.2, 0, 8, 0, 8, 8); wall('#e8dccb', 1.2, 7, 2, 2, 5, 6); wall('#6f6455', 1, 0, -6, 0, 14, 14);
  const pm = new THREE.PMREMGenerator(renderer);
  scene.environment = pm.fromScene(room, 0.03).texture;
  scene.environmentIntensity = 0.95;
  const sun = new THREE.DirectionalLight('#fff6ec', 2.3);
  sun.position.set(-4, 6.5, 4.5);
  sun.castShadow = true;
  sun.shadow.mapSize.set(2048, 2048);
  Object.assign(sun.shadow.camera, { left: -3.5, right: 3.5, top: 4, bottom: -3, near: 1, far: 18 });
  sun.shadow.radius = 7; sun.shadow.normalBias = 0.03;
  scene.add(sun);

  // ---- Surfaces ---------------------------------------------------------
  const paint = (s, fn) => { const c = document.createElement('canvas'); c.width = c.height = s; fn(c.getContext('2d'), s); const t = new THREE.CanvasTexture(c); t.wrapS = t.wrapT = THREE.RepeatWrapping; t.anisotropy = 8; return t; };
  let seed = 7; const rnd = () => (seed = (seed * 16807) % 2147483647) / 2147483647;
  const weave = paint(256, (g, s) => {
    g.fillStyle = '#888'; g.fillRect(0, 0, s, s);
    const n = 32, k = s / n;
    for (let y = 0; y < n; y++) for (let x = 0; x < n; x++) {
      const over = (x + y) % 2, l = 150 + rnd() * 70;
      const gr = over ? g.createLinearGradient(0, y * k, 0, y * k + k) : g.createLinearGradient(x * k, 0, x * k + k, 0);
      gr.addColorStop(0, '#3a3a3a'); gr.addColorStop(.5, `rgb(${l},${l},${l})`); gr.addColorStop(1, '#3a3a3a');
      g.fillStyle = gr; g.fillRect(x * k, y * k, k + .5, k + .5);
    }
  });
  const tone = paint(256, (g, s) => {
    g.fillStyle = '#f4f4f4'; g.fillRect(0, 0, s, s);
    for (let i = 0; i < 900; i++) { const l = 205 + rnd() * 50; g.fillStyle = `rgba(${l},${l},${l},.5)`; rnd() > .5 ? g.fillRect(rnd() * s, rnd() * s, 8 + rnd() * 60, 1.5) : g.fillRect(rnd() * s, rnd() * s, 1.5, 8 + rnd() * 60); }
  });
  tone.colorSpace = THREE.SRGBColorSpace;
  const grime = paint(512, (g, s) => {
    g.fillStyle = '#fff'; g.fillRect(0, 0, s, s);
    for (let i = 0; i < 34; i++) { const x = rnd() * s, y = rnd() * s, r = 30 + rnd() * 90; const gr = g.createRadialGradient(x, y, 0, x, y, r); const d = rnd() > .45 ? '92,74,52' : '255,250,238'; gr.addColorStop(0, `rgba(${d},.30)`); gr.addColorStop(1, `rgba(${d},0)`); g.fillStyle = gr; for (const ox of [-s, 0, s]) for (const oy of [-s, 0, s]) { g.setTransform(1, 0, 0, 1, ox, oy); g.fillRect(-ox, -oy, s, s); } g.setTransform(1, 0, 0, 1, 0, 0); }
  });
  grime.colorSpace = THREE.SRGBColorSpace; grime.repeat.set(.16, .16);
  weave.repeat.set(2.6, 2.6);
  const grain = paint(512, (g, s) => {
    g.fillStyle = '#fff'; g.fillRect(0, 0, s, s);
    for (let i = 0; i < 260; i++) { g.strokeStyle = `rgba(70,36,14,${.05 + rnd() * .16})`; g.lineWidth = .6 + rnd() * 2.4; const y = rnd() * s, a = rnd() * 9; g.beginPath(); for (let x = 0; x <= s; x += 16) g.lineTo(x, y + Math.sin(x / s * Math.PI * 2) * a); g.stroke(); }
  });
  grain.colorSpace = THREE.SRGBColorSpace;

  const M = {
    wood: new THREE.MeshStandardMaterial({ color: '#a8703f', map: grain, roughness: .52 }),
    foam: new THREE.MeshStandardMaterial({ color: '#efe0b4', roughness: 1, bumpMap: tone, bumpScale: 1.5, transparent: true }),
    foamOld: new THREE.MeshStandardMaterial({ color: '#cfae6e', map: grime, roughness: 1, transparent: true }),
    old: new THREE.MeshStandardMaterial({ color: '#8d8371', map: grime, bumpMap: weave, bumpScale: 1.1, roughness: 1, transparent: true }),
    fabric: new THREE.MeshPhysicalMaterial({ color: '#8b7155', map: tone, bumpMap: weave, bumpScale: 1.5, roughness: .95, sheen: .5, sheenRoughness: .6, sheenColor: new THREE.Color('#d9c6ab'), transparent: true }),
    piping: new THREE.MeshStandardMaterial({ color: '#745b40', roughness: .85, transparent: true }),
    web: new THREE.MeshStandardMaterial({ color: '#cdbb98', bumpMap: weave, bumpScale: 1.5, roughness: 1 })
  };

  // ---- Shapes -----------------------------------------------------------
  // A cushion: a box with rounded edges whose faces swell (or sag, when puff < 0).
  function cushion(w, h, d, r, puff = [0, 0, 0]) {
    const seg = 26, geo = new THREE.BoxGeometry(w, h, d, seg, Math.max(10, Math.round(seg * h / w)), seg);
    const P = geo.attributes.position, N = geo.attributes.normal, U = geo.attributes.uv, v = new THREE.Vector3(), c = new THREE.Vector3();
    const half = [w / 2, h / 2, d / 2], soft = (t) => Math.pow(Math.max(0, 1 - t * t), .75);
    for (let i = 0; i < P.count; i++) {
      v.fromBufferAttribute(P, i);
      const face = Math.abs(N.getX(i)) > .5 ? 0 : Math.abs(N.getY(i)) > .5 ? 1 : 2;
      U.setXY(i, face === 0 ? v.z : v.x, face === 1 ? v.z : v.y);
      // Crowd points toward the edges so the rounding is smooth.
      const a = v.toArray().map((q, k) => { const t = THREE.MathUtils.clamp(q / half[k], -1, 1); return Math.sign(t) * (1 - Math.pow(1 - Math.abs(t), 1.5)) * half[k]; });
      v.fromArray(a);
      c.set(...a.map((q, k) => THREE.MathUtils.clamp(q, -half[k] + r, half[k] - r)));
      v.sub(c); if (v.lengthSq() > 0) v.setLength(r); v.add(c);
      const t = v.toArray().map((q, k) => Math.min(1, Math.abs(q) / half[k]));
      v.x += Math.sign(v.x) * puff[0] * soft(t[1]) * soft(t[2]) * t[0];
      v.y += Math.sign(v.y) * puff[1] * soft(t[0]) * soft(t[2]) * t[1];
      v.z += Math.sign(v.z) * puff[2] * soft(t[0]) * soft(t[1]) * t[2];
      P.setXYZ(i, v.x, v.y, v.z);
    }
    geo.computeVertexNormals();
    // Average normals where box faces meet, so no hard seam shows.
    const sum = new Map(), key = (i) => [P.getX(i), P.getY(i), P.getZ(i)].map((q) => Math.round(q * 1e4)).join();
    for (let i = 0; i < P.count; i++) { const k = key(i), s = sum.get(k) || new THREE.Vector3(); s.add(v.fromBufferAttribute(N, i)); sum.set(k, s); }
    for (let i = 0; i < P.count; i++) { v.copy(sum.get(key(i))).normalize(); N.setXYZ(i, v.x, v.y, v.z); }
    return geo;
  }
  // The cord sewn around a cushion edge.
  function cord(w, d, r) {
    const s = new THREE.Shape(), x = w / 2, y = d / 2;
    s.moveTo(-x + r, -y); s.lineTo(x - r, -y); s.absarc(x - r, -y + r, r, -Math.PI / 2, 0); s.lineTo(x, y - r); s.absarc(x - r, y - r, r, 0, Math.PI / 2);
    s.lineTo(-x + r, y); s.absarc(-x + r, y - r, r, Math.PI / 2, Math.PI); s.lineTo(-x, -y + r); s.absarc(-x + r, -y + r, r, Math.PI, Math.PI * 1.5);
    const pts = s.getSpacedPoints(120).slice(0, -1).map((p) => new THREE.Vector3(p.x, 0, p.y));
    return new THREE.TubeGeometry(new THREE.CatmullRomCurve3(pts, true), 220, .014, 8, true);
  }
  const mesh = (geo, mat, x = 0, y = 0, z = 0) => { const m = new THREE.Mesh(geo, mat); m.position.set(x, y, z); m.castShadow = m.receiveShadow = true; return m; };
  const bar = (w, h, d, x, y, z, rz = 0, rx = 0) => { const g = cushion(w, h, d, Math.min(w, h, d) * .22); const m = mesh(g, M.wood, x, y, z); m.rotation.set(rx, 0, rz); return m; };
  const group = (...k) => { const g = new THREE.Group(); g.add(...k); return g; };

  const chair = new THREE.Group(); scene.add(chair);
  const LEAN = -.17;                      // how far the back leans
  const back = (o) => { const g = group(o); g.position.set(0, .82, -.62); g.rotation.x = LEAN; return g; };

  // Frame
  const leg = (x, z) => { const m = mesh(new THREE.CylinderGeometry(.062, .036, .46, 20), M.wood, x, .22, z); m.rotation.set(z > 0 ? -.13 : .16, 0, x > 0 ? .13 : -.13); return m; };
  const frame = group(leg(-.86, .68), leg(.86, .68), leg(-.86, -.68), leg(.86, -.68),
    bar(1.86, .16, .09, 0, .53, .74), bar(1.86, .16, .09, 0, .53, -.74), bar(.09, .16, 1.42, -.89, .53, 0), bar(.09, .16, 1.42, .89, .53, 0),
    bar(.1, .66, .1, -.89, .9, .66), bar(.1, .66, .1, .89, .9, .66), bar(.13, .08, 1.46, -.89, 1.22, 0), bar(.13, .08, 1.46, .89, 1.22, 0));
  const fb = group(bar(.1, 1.24, .08, -.7, .37, 0), bar(.1, 1.24, .08, .7, .37, 0), bar(1.5, .12, .08, 0, .94, 0), bar(1.34, .1, .07, 0, .5, 0));
  fb.position.set(0, .82, -.7); fb.rotation.x = LEAN; frame.add(fb);
  for (let i = 0; i < 6; i++) frame.add(mesh(new THREE.BoxGeometry(.17, .014, 1.42), M.web, -.66 + i * .264, .618, 0));
  for (let i = 0; i < 5; i++) frame.add(mesh(new THREE.BoxGeometry(1.72, .014, .15), M.web, 0, .628, -.54 + i * .27));
  for (let i = 0; i < 4; i++) { const w = mesh(new THREE.BoxGeometry(.15, 1.02, .012), M.web, -.45 + i * .3, .48, .05); fb.add(w); }
  chair.add(frame);

  // Soft parts, in an old set and a new set
  const part = (geo, mat, x, y, z, extra) => { const g = group(mesh(geo, mat, 0, 0, 0)); if (extra) g.add(...extra); g.position.set(x, y, z); return g; };
  function foamSet(mat, tired) {
    const s = part(cushion(1.42, tired ? .25 : .32, 1.4, .05, [0, tired ? -.03 : .02, 0]), mat, 0, tired ? .77 : .8, .06);
    const b = back(mesh(cushion(1.36, 1.08, .24, .05, [0, 0, tired ? -.02 : .03]), mat, 0, .46, .13));
    const l = part(cushion(.2, .5, 1.42, .05), mat, -.89, .97, .02), r = part(cushion(.2, .5, 1.42, .05), mat, .89, .97, .02);
    return { s, b, l, r };
  }
  function coverSet(mat, pipe, tired) {
    const line = (w, d, r, y) => { const m = mesh(cord(w, d, r), pipe, 0, y, 0); return m; };
    const seat = part(cushion(1.46, tired ? .33 : .42, 1.5, .1, tired ? [0, -.075, 0] : [.0, .055, .02]), mat, 0, tired ? .83 : .875, .1,
      tired ? null : [line(1.46 - .05, 1.5 - .05, .1, .21 - .028), line(1.46 - .05, 1.5 - .05, .1, -.21 + .028)]);
    const bm = mesh(cushion(1.44, 1.2, .34, .13, tired ? [0, -.02, -.045] : [0, .02, .06]), mat, 0, .5, .17);
    const shell = mesh(cushion(1.72, 1.36, .24, .1), mat, 0, .42, -.08);
    const b = back(group(bm, shell));
    const arm = (x) => part(cushion(.38, .78, 1.68, .15, tired ? [0, .0, 0] : [.02, .02, .0]), mat, x, .94, .02);
    const base = part(cushion(2.02, .26, 1.6, .07), mat, 0, .53, 0);
    return { s: seat, b, l: arm(-.93), r: arm(.93), base };
  }
  const oldFoam = foamSet(M.foamOld, true), newFoam = foamSet(M.foam), oldCover = coverSet(M.old, M.old, true), newCover = coverSet(M.fabric, M.piping);
  const sets = { oldFoam, newFoam, oldCover, newCover };
  // Where each part drifts when it is off the chair.
  const away = { s: [0, .55, 1.15], b: [0, 1.0, -.75], l: [-1.0, .35, .15], r: [1.0, .35, .15], base: [0, -.32, .9] };
  for (const set of Object.values(sets)) for (const [k, g] of Object.entries(set)) { g.userData.home = g.position.clone(); g.userData.away = away[k]; chair.add(g); }

  // Soft shadow on the floor
  const floor = new THREE.Mesh(new THREE.PlaneGeometry(14, 14), new THREE.ShadowMaterial({ opacity: .2, color: '#3b2a1c' }));
  floor.rotation.x = -Math.PI / 2; floor.receiveShadow = true; scene.add(floor);
  const blob = paint(256, (g, s) => { const gr = g.createRadialGradient(s / 2, s / 2, 0, s / 2, s / 2, s / 2); gr.addColorStop(0, 'rgba(50,34,20,.55)'); gr.addColorStop(.5, 'rgba(50,34,20,.22)'); gr.addColorStop(1, 'rgba(50,34,20,0)'); g.fillStyle = gr; g.fillRect(0, 0, s, s); });
  const under = new THREE.Mesh(new THREE.PlaneGeometry(3.5, 2.9), new THREE.MeshBasicMaterial({ map: blob, transparent: true, depthWrite: false }));
  under.rotation.x = -Math.PI / 2; under.position.y = .004; scene.add(under);

  // ---- State: how far each set is off the chair (0 = on, 1 = away) -------
  const st = { oldCover: 0, oldFoam: 0, newFoam: 1, newCover: 1, turn: -.52 };
  const mats = { oldCover: [M.old], oldFoam: [M.foamOld], newFoam: [M.foam], newCover: [M.fabric, M.piping] };
  let dirty = true;
  const ease = (t) => t * t * (3 - 2 * t);
  function pose() {
    for (const [name, set] of Object.entries(sets)) {
      const t = ease(st[name]), o = 1 - THREE.MathUtils.smoothstep(st[name], .62, 1);
      for (const g of Object.values(set)) {
        const { home, away: a } = g.userData;
        g.position.set(home.x + a[0] * t, home.y + a[1] * t, home.z + a[2] * t);
        g.visible = o > .01 && !(name === 'oldFoam' && st.oldCover === 0) && !(name === 'newFoam' && st.newCover === 0);
        g.traverse((m) => { if (m.isMesh) m.castShadow = o > .55; });
      }
      for (const m of mats[name]) { m.opacity = o; m.depthWrite = o > .5; }
    }
    chair.rotation.y = st.turn;
  }
  function fit() {
    const w = view.clientWidth, h = view.clientHeight; if (!w || !h) return;
    renderer.setPixelRatio(Math.min(devicePixelRatio || 1, 2));
    renderer.setSize(w, h, false);
    camera.aspect = w / h;
    const dist = Math.max(7.1, 7.3 / Math.min(1.15, w / h));
    camera.position.set(0, 1.15 + dist * .23, dist); camera.lookAt(0, .93, 0);
    camera.updateProjectionMatrix(); dirty = true;
  }
  const frameDraw = () => { if (!dirty) return; dirty = false; pose(); renderer.render(scene, camera); };
  const poke = () => { dirty = true; };
  fit();
  new ResizeObserver(() => { fit(); frameDraw(); }).observe(view);

  // ---- Swatches ---------------------------------------------------------
  const box = root.querySelector('[data-swatches]');
  box.addEventListener('change', (e) => {
    const c = new THREE.Color(e.target.value), p = c.clone().multiplyScalar(.72);
    const sheen = c.clone().lerp(new THREE.Color('#ffffff'), .5);
    if (!motion) { M.fabric.color.copy(c); M.piping.color.copy(p); poke(); frameDraw(); return; }
    gsap.to(M.fabric.color, { r: c.r, g: c.g, b: c.b, duration: .7, ease: 'power2.out', onUpdate: poke });
    gsap.to(M.fabric.sheenColor, { r: sheen.r, g: sheen.g, b: sheen.b, duration: .7 });
    gsap.to(M.piping.color, { r: p.r, g: p.g, b: p.b, duration: .7 });
    gsap.to(st, { turn: '+=.28', duration: .55, ease: 'power2.out', yoyo: true, repeat: 1, onUpdate: poke });
  });

  if (!motion) {                          // Still picture of the finished chair
    Object.assign(st, { oldCover: 1, oldFoam: 1, newFoam: 0, newCover: 0, turn: -.45 });
    poke(); frameDraw(); return;
  }

  // ---- Scroll -----------------------------------------------------------
  // The section is held in place while the chair is taken apart and rebuilt.
  // Each caption owns one unit of the timeline.
  root.classList.add('is-live');
  const steps = [...root.querySelectorAll('.step')];
  const tl = gsap.timeline({ defaults: { ease: 'none' }, onUpdate: poke,
    scrollTrigger: { trigger: root, start: 'top top+=' + document.querySelector('.site-header').offsetHeight, end: 'bottom bottom', scrub: true } });
  tl.to(st, { oldCover: .58, duration: .7 }, .1)
    .to(st, { oldCover: 1, duration: .4 }, 1)
    .to(st, { oldFoam: 1, duration: .6 }, 1.05)
    .to(st, { newFoam: 0, duration: .7 }, 2.05)
    .to(st, { newCover: 0, duration: .7 }, 3.05)
    .to(st, { turn: .5, duration: 2, ease: 'sine.inOut' }, 0)
    .to(st, { turn: -.4, duration: 2.1, ease: 'sine.inOut' }, 2);
  steps.forEach((el, i) => {
    if (i) tl.fromTo(el, { autoAlpha: 0, y: 36 }, { autoAlpha: 1, y: 0, duration: .22, ease: 'power2.out' }, i + .02);
    if (i < steps.length - 1) tl.to(el, { autoAlpha: 0, y: -30, duration: .2, ease: 'power1.in' }, i + .8);
  });
  tl.to({}, { duration: .25 });

  gsap.ticker.add(frameDraw);
}
