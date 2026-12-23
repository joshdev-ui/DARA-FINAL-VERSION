// Motion for the shop pages: Lenis smooth scroll, GSAP scroll animation, hero video,
// and live catalog filters. Libraries are in assets/motion/vendor. Without this file,
// or with reduced motion turned on, every page still shows and works.
(function () {
  var motion = document.documentElement.classList.contains('motion') && !!window.gsap;
  var header = document.querySelector('.site-header');
  var bar = function () { return header.offsetHeight; };
  var $ = function (s, root) { return (root || document).querySelector(s); };
  var $$ = function (s, root) { return Array.prototype.slice.call((root || document).querySelectorAll(s)); };
  var lenis = null;

  if (window.gsap) gsap.registerPlugin(ScrollTrigger, SplitText, Flip);

  // ---- Smooth scroll ----------------------------------------------------
  if (motion && window.Lenis) {
    lenis = window.daraLenis = new Lenis({ lerp: 0.09, anchors: true });
    lenis.on('scroll', ScrollTrigger.update);
    gsap.ticker.add(function (t) { lenis.raf(t * 1000); });
    gsap.ticker.lagSmoothing(0);
    // Hold the page still while the search window is open.
    var overlay = $('#searchOverlay');
    if (overlay) new MutationObserver(function () { lenis[overlay.hidden ? 'start' : 'stop'](); }).observe(overlay, { attributes: true, attributeFilter: ['hidden'] });
  }

  // ---- Hero video -------------------------------------------------------
  var film = $('[data-film]');
  if (film) {
    var video = $('video', film);
    video.muted = true;
    // Visitors who turned animation off see the still photo. The video rests while off screen.
    if (motion) new IntersectionObserver(function (en) {
      en[0].isIntersecting ? video.play().catch(function () {}) : video.pause();
    }).observe(film);
  }

  // ---- The clicked photo carries over to the item page ------------------
  var clearNames = function () { $$('.product-card img').forEach(function (i) { i.style.viewTransitionName = ''; }); };
  document.addEventListener('click', function (e) {
    var link = e.target.closest('.product-card a');
    if (!link || e.metaKey || e.ctrlKey || e.shiftKey) return;
    clearNames();
    $('img', link.closest('.product-card')).style.viewTransitionName = 'item-photo';
  });
  window.addEventListener('pageshow', clearNames);

  // ---- Catalog filters update in place ----------------------------------
  var form = $('[data-catalog]'), results = $('[data-results]');
  if (form && results && window.fetch) {
    var latest = 0, wait;
    var swap = function (next) {
      var apply = function () { results.innerHTML = next.innerHTML; };
      if (!motion) { apply(); return; }
      gsap.killTweensOf($$('.product-card', results));
      gsap.set($$('.product-card', results), { clearProps: 'opacity,transform' });
      var had = {};
      $$('.product-card', results).forEach(function (c) { had[c.dataset.flipId] = 1; });
      var state = Flip.getState($$('.product-card', results));
      apply();
      var cards = $$('.product-card', results);
      var kept = cards.filter(function (c) { return had[c.dataset.flipId]; });
      var added = cards.filter(function (c) { return !had[c.dataset.flipId]; });
      if (kept.length) Flip.from(state, { targets: kept, duration: 0.7, ease: 'power3.inOut' });
      if (added.length) gsap.fromTo(added, { opacity: 0, scale: 0.92 }, { opacity: 1, scale: 1, duration: 0.5, delay: kept.length ? 0.25 : 0, stagger: 0.05, ease: 'power2.out', clearProps: 'opacity,transform' });
      ScrollTrigger.refresh();
    };
    var update = function () {
      var p = new URLSearchParams();
      new FormData(form).forEach(function (v, k) { if (v !== '' && v !== 'All availability' && v !== 'Featured') p.append(k, v); });
      var href = form.getAttribute('action') + (p.toString() ? '?' + p : ''), ticket = ++latest;
      fetch(href, { credentials: 'same-origin' })
        .then(function (r) { if (!r.ok) throw r.status; return r.text(); })
        .then(function (html) {
          if (ticket !== latest) return;
          var next = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-results]');
          if (!next) throw 'no results';
          history.pushState(null, '', href);
          swap(next);
        })
        .catch(function () { if (ticket === latest) window.location.href = href; });
    };
    form.addEventListener('submit', function (e) { e.preventDefault(); update(); });
    form.addEventListener('change', function (e) { if (e.target.name !== 'q') update(); });
    $('[name=q]', form).addEventListener('input', function () { clearTimeout(wait); wait = setTimeout(update, 250); });
    window.addEventListener('popstate', function () { window.location.reload(); });
  }

  // ---- Event rentals: arrows for the row (small screens, or animation off) ----
  var row = $('[data-rail] .rail-track');
  if (row) {
    var arrows = $$('[data-rail-go]'), rentCards = $$('.product-card', row);
    var middle = function () { // the card nearest to the middle
      var mid = row.scrollLeft + row.clientWidth / 2, best = 0, gap = Infinity;
      rentCards.forEach(function (c, i) {
        var d = Math.abs(c.offsetLeft - row.offsetLeft + c.offsetWidth / 2 - mid);
        if (d < gap) { gap = d; best = i; }
      });
      return best;
    };
    var ends = function () {
      var i = middle();
      arrows[0].disabled = i === 0;
      arrows[1].disabled = i === rentCards.length - 1;
    };
    arrows.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var c = rentCards[Math.min(rentCards.length - 1, Math.max(0, middle() + +btn.dataset.railGo))];
        row.scrollTo({ left: c.offsetLeft - row.offsetLeft - (row.clientWidth - c.offsetWidth) / 2, behavior: motion ? 'smooth' : 'auto' });
      });
    });
    row.addEventListener('scroll', ends, { passive: true });
    window.addEventListener('resize', ends, { passive: true });
    ends();
  }

  if (!motion) return;

  // ---- Headings rise line by line ---------------------------------------
  var rise = function (el, onLoad, start) {
    SplitText.create(el, { type: 'lines', mask: 'lines', linesClass: 'line', autoSplit: true,
      onSplit: function (s) {
        return gsap.from(s.lines, { yPercent: 110, duration: 1.1, stagger: 0.09, ease: 'power4.out',
          scrollTrigger: onLoad ? null : { trigger: el, start: start || 'top 88%', once: true } });
      } });
  };

  document.fonts.ready.then(function () {
    $$('.film-copy h1, .page-title h1, .detail-info h1').forEach(function (el) { rise(el, true); });
    $$('.landing .section-heading h2').forEach(function (el) { rise(el, false); });
    $$('.editorial-copy h2').forEach(function (el) { rise(el, false, 'top 62%'); });

    // ---- Hero: the photo links open one by one, then everything drifts on scroll
    if (film) {
      gsap.from('.film-frame video', { scale: 1.15, duration: 2.2, ease: 'power3.out', clearProps: 'transform' });
      gsap.fromTo('.photo-links a', { clipPath: 'inset(100% 0% 0% 0%)' }, { clipPath: 'inset(0% 0% 0% 0%)', duration: 1.1, stagger: 0.12, delay: 0.25, ease: 'power4.inOut', clearProps: 'clipPath' });
      gsap.timeline({ scrollTrigger: { trigger: film, start: 'top top+=' + bar(), end: 'bottom top+=' + bar(), scrub: true } })
        .to('.film-frame', { yPercent: 22, ease: 'none' }, 0)
        .to('.film-copy', { yPercent: 70, ease: 'none' }, 0)
        .to('.film-copy', { autoAlpha: 0, ease: 'none', duration: 0.3 }, 0.18);
      gsap.fromTo('.photo-links img', { yPercent: -5 }, { yPercent: 5, ease: 'none',
        scrollTrigger: { trigger: '.photo-links', start: 'top bottom', end: 'bottom top', scrub: true } });
    }

    var mm = gsap.matchMedia();
    // ---- The two businesses rise side by side, the second a little later
    mm.add('(min-width: 861px)', function () {
      $$('.pillar-card').forEach(function (card, i) {
        gsap.from(card, { y: i ? 70 : 0, ease: 'none',
          scrollTrigger: { trigger: '.business-pillars', start: 'top bottom', end: 'top 25%', scrub: true } });
      });
    });
    $$('.pillar-media img').forEach(function (img) {
      gsap.fromTo(img, { yPercent: -14 }, { yPercent: 0, ease: 'none', scrollTrigger: { trigger: img.parentNode, start: 'top bottom', end: 'bottom top', scrub: true } });
    });

    // ---- Products: photos open up from the middle, one after the other
    var openPhotos = function (cards) {
      gsap.timeline()
        .fromTo(cards.map(function (c) { return $('.card-image', c); }), { clipPath: 'inset(50% 0% 50% 0%)' }, { clipPath: 'inset(0% 0% 0% 0%)', duration: 1.1, stagger: 0.12, ease: 'power4.inOut', clearProps: 'clipPath' }, 0)
        .from(cards.map(function (c) { return $('.card-image img', c); }), { scale: 1.35, duration: 1.4, stagger: 0.12, ease: 'power3.out', clearProps: 'transform' }, 0.1)
        .from(cards.map(function (c) { return $('.card-title', c); }), { y: 26, autoAlpha: 0, duration: 0.7, stagger: 0.12, ease: 'power3.out', clearProps: 'all' }, 0.55);
    };
    var gridCards = $$('.sale-showcase-section .product-card, .catalog-results .product-card');
    if (gridCards.length) {
      ScrollTrigger.batch(gridCards, { start: 'top 92%', once: true, onEnter: openPhotos });
    }

    // ---- Rentals: the row slides sideways and the middle card is largest
    var rail = $('[data-rail]');
    if (rail) mm.add('(min-width: 861px) and (min-height: 600px)', function () {
      rail.classList.add('is-pinned');
      var track = $('.rail-track', rail), cards = $$('.product-card', track);
      var far = function () { return track.scrollWidth - document.documentElement.clientWidth; };
      var size = function () {
        var mid = document.documentElement.clientWidth / 2;
        cards.forEach(function (c) {
          var b = c.getBoundingClientRect(), d = Math.min(1, Math.abs(b.left + b.width / 2 - mid) / (c.offsetWidth * 1.05));
          gsap.set(c, { scale: 1 - 0.2 * d, opacity: 1 - 0.45 * d });
        });
      };
      var tween = gsap.to(track, { x: function () { return -far(); }, ease: 'none', onUpdate: size,
        scrollTrigger: { trigger: rail, start: 'top ' + bar(), end: function () { return '+=' + far(); }, pin: true, scrub: true, invalidateOnRefresh: true, anticipatePin: 1, onRefresh: size } });
      size();
      // Tabbing to a card brings it to the middle.
      var focus = function (e) {
        var i = cards.indexOf(e.target.closest('.product-card'));
        if (i < 0 || !e.target.matches(':focus-visible')) return;
        var st = tween.scrollTrigger, to = st.start + (st.end - st.start) * (cards.length > 1 ? i / (cards.length - 1) : 0);
        rail.scrollLeft = 0;
        lenis ? lenis.scrollTo(to) : window.scrollTo(0, to);
      };
      track.addEventListener('focusin', focus);
      return function () { rail.classList.remove('is-pinned'); track.removeEventListener('focusin', focus); gsap.set(cards, { clearProps: 'all' }); };
    });

    // ---- Upholstery photo grows from the center to the full screen
    var band = $('[data-band]');
    if (band) {
      gsap.fromTo($('.editorial-image', band), { clipPath: 'inset(24% 30% 24% 30%)' }, { clipPath: 'inset(0% 0% 0% 0%)', ease: 'none',
        scrollTrigger: { trigger: band, start: 'top 85%', end: 'top top+=' + bar(), scrub: true } });
      gsap.fromTo($('.editorial-image img', band), { scale: 1.3 }, { scale: 1, ease: 'none', scrollTrigger: { trigger: band, start: 'top bottom', end: 'bottom top', scrub: true } });
      gsap.from($('.editorial-copy .button', band), { y: 40, autoAlpha: 0, duration: 0.8, ease: 'power3.out', scrollTrigger: { trigger: band, start: 'top 20%', once: true } });
    }

    // ---- How it works: steps light up in order as you scroll
    $$('.how-row').forEach(function (row) {
      gsap.fromTo($$('.how-steps span', row), { opacity: 0.18 }, { opacity: 1, stagger: 0.5, ease: 'none',
        scrollTrigger: { trigger: row, start: 'top 82%', end: 'top 42%', scrub: true } });
    });

    // ---- Item and upholstery pages: photo opens from the middle
    $$('.booking-aside-media').forEach(function (el) {
      gsap.fromTo(el, { clipPath: 'inset(0% 50% 0% 50%)' }, { clipPath: 'inset(0% 0% 0% 0%)', duration: 1.3, ease: 'power4.inOut' });
      gsap.from($('img', el), { scale: 1.35, duration: 1.7, ease: 'power3.out' });
    });

    ScrollTrigger.sort();
    ScrollTrigger.refresh();
  });
  window.addEventListener('load', function () { ScrollTrigger.refresh(); });
})();
