// DARA front-end behavior - kept tiny and framework-free.

document.documentElement.classList.add('js');

document.addEventListener('DOMContentLoaded', function () {
  // ---- Ask before a form that cannot be undone, and print buttons -------
  document.addEventListener('submit', function (ev) {
    var text = ev.target.getAttribute && ev.target.getAttribute('data-confirm');
    if (text && !window.confirm(text)) { ev.preventDefault(); ev.stopImmediatePropagation(); }
  }, true);
  document.addEventListener('click', function (ev) {
    if (ev.target.closest && ev.target.closest('[data-print]')) window.print();
  });

  // ---- Auto-dismissing flash toast popups -------------------------------
  var flashStack = document.querySelector('.flash-stack');
  if (flashStack) {
    flashStack.querySelectorAll('.flash').forEach(function (toast) {
      var ttl = parseInt(toast.getAttribute('data-flash-ttl') || '4000', 10);
      var timer = null;

      var dismiss = function () {
        if (toast.classList.contains('is-leaving')) return;
        toast.classList.add('is-leaving');
        setTimeout(function () {
          toast.remove();
          if (flashStack && !flashStack.children.length) flashStack.remove();
        }, 260);
      };

      var startTimer = function () {
        if (ttl > 0) timer = setTimeout(dismiss, ttl);
      };

      var closeBtn = toast.querySelector('.flash-close');
      if (closeBtn) closeBtn.addEventListener('click', dismiss);
      toast.addEventListener('mouseenter', function () { if (timer) clearTimeout(timer); });
      toast.addEventListener('mouseleave', startTimer);
      startTimer();
    });
  }

  // ---- Scroll reveals (stand-in for the demo's GSAP Reveal) -------------
  var revealEls = document.querySelectorAll('.reveal');
  if ('IntersectionObserver' in window && revealEls.length) {
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (entry.isIntersecting) {
          entry.target.classList.add('in');
          io.unobserve(entry.target);
        }
      });
    }, { rootMargin: '0px 0px 80px 0px', threshold: 0 });
    revealEls.forEach(function (el) { io.observe(el); });
  } else {
    revealEls.forEach(function (el) { el.classList.add('in'); });
  }

  // ---- Header: shrink + border as you scroll ----------------------------
  var header = document.querySelector('.site-header');
  if (header) {
    var onScroll = function () {
      header.classList.toggle('scrolled', window.scrollY > 40);
    };
    window.addEventListener('scroll', onScroll, { passive: true });
    onScroll();
  }

  // ---- Sidebar drawer (mobile) & collapse rail (desktop) ----------------
  var toggle = document.querySelector('.menu-toggle');
  var menu = document.getElementById('mobileMenu');
  var sidebar = document.getElementById('sidebar');
  var backdrop = document.getElementById('sidebarBackdrop');
  var collapseBtn = document.getElementById('sidebarCollapseBtn');

  if (collapseBtn) {
    var syncCollapseAria = function () {
      var isCollapsed = document.documentElement.classList.contains('sidebar-collapsed');
      collapseBtn.setAttribute('aria-label', isCollapsed ? 'Expand sidebar' : 'Collapse sidebar');
      collapseBtn.setAttribute('aria-pressed', isCollapsed ? 'true' : 'false');
    };
    syncCollapseAria();
    collapseBtn.addEventListener('click', function () {
      var collapsed = document.documentElement.classList.toggle('sidebar-collapsed');
      try { localStorage.setItem('dara.sidebarCollapsed', collapsed ? '1' : '0'); } catch (e) {}
      syncCollapseAria();
    });
  }

  if (toggle && sidebar) {
    var setSidebar = function (open) {
      sidebar.classList.toggle('open', open);
      if (backdrop) backdrop.classList.toggle('open', open);
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    };
    toggle.addEventListener('click', function () {
      setSidebar(!sidebar.classList.contains('open'));
    });
    if (backdrop) backdrop.addEventListener('click', function () { setSidebar(false); });
    var closeBtn = sidebar.querySelector('.sidebar-close');
    if (closeBtn) closeBtn.addEventListener('click', function () { setSidebar(false); });
    sidebar.addEventListener('click', function (e) {
      if (e.target.closest('a')) setSidebar(false);
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && sidebar.classList.contains('open')) setSidebar(false);
    });
  } else if (toggle && menu) {
    var menuBackdrop = document.getElementById('mobileMenuBackdrop');
    var syncMenuTop = function () {
      if (!header) return;
      var bottom = Math.max(0, Math.round(header.getBoundingClientRect().bottom));
      menu.style.setProperty('--mobile-menu-top', bottom + 'px');
      if (menuBackdrop) menuBackdrop.style.setProperty('--mobile-menu-top', bottom + 'px');
    };
    var setMobileMenu = function (open) {
      if (open) syncMenuTop();
      menu.classList.toggle('open', open);
      if (menuBackdrop) menuBackdrop.classList.toggle('open', open);
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      toggle.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
    };
    toggle.addEventListener('click', function () {
      setMobileMenu(!menu.classList.contains('open'));
    });
    if (menuBackdrop) {
      menuBackdrop.addEventListener('click', function () { setMobileMenu(false); });
    }
    menu.addEventListener('click', function (e) {
      if (e.target.closest('a')) setMobileMenu(false);
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && menu.classList.contains('open')) {
        setMobileMenu(false);
        toggle.focus();
      }
    });
    window.addEventListener('resize', function () {
      if (window.innerWidth > 1050 && menu.classList.contains('open')) {
        setMobileMenu(false);
      } else if (menu.classList.contains('open')) {
        syncMenuTop();
      }
    }, { passive: true });
  }

  // ---- Search overlay (Dual-Business Live Instant Search) ---------------
  var searchBtn = document.querySelector('.search-opener');
  var overlay = document.getElementById('searchOverlay');
  document.querySelectorAll('[data-open-search]').forEach(function (b) {
    b.addEventListener('click', function () { if (searchBtn) searchBtn.click(); });
  });
  if (searchBtn && overlay) {
    var input = overlay.querySelector('input[name="q"]');
    var typeHidden = document.getElementById('searchModalType');
    var quickPaths = document.getElementById('searchQuickPaths');
    var liveWrap = document.getElementById('searchLiveWrap');
    var liveGrid = document.getElementById('searchLiveGrid');
    var searchEndpoint = overlay.getAttribute('data-search-endpoint') || '/customer/catalog.php';
    var searchTimer = null;

    var runLiveSearch = function () {
      if (!input || !liveWrap || !liveGrid || !quickPaths) return;
      var qVal = input.value.trim();
      var tVal = typeHidden ? typeHidden.value : '';
      if (qVal === '' && tVal === '') {
        liveWrap.hidden = true;
        quickPaths.hidden = false;
        return;
      }
      var url = searchEndpoint + '?ajax=search&q=' + encodeURIComponent(qVal) + '&type=' + encodeURIComponent(tVal);
      fetch(url, { headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (data) {
          if (!data || !Array.isArray(data.items)) return;
          quickPaths.hidden = true;
          liveWrap.hidden = false;
          if (!data.items.length) {
            liveGrid.innerHTML = '<div class="search-empty-msg">No matching items found. Press Enter to view the full catalog.</div>';
            return;
          }
          var escAttr = function (s) {
            return String(s == null ? '' : s)
              .replace(/&/g, '&amp;')
              .replace(/</g, '&lt;')
              .replace(/>/g, '&gt;')
              .replace(/"/g, '&quot;')
              .replace(/'/g, '&#39;');
          };
          liveGrid.innerHTML = data.items.map(function (it) {
            var badgeCls = it.rental ? 'mode-pill-rent' : 'mode-pill-sale';
            var badgeTxt = it.rental ? 'For Rent' : 'For Sale';
            var unitCls = it.rental ? 'rate-unit' : 'buy-unit';
            return '<a class="search-hit-card ' + (it.rental ? 'is-rent' : 'is-sale') + '" href="' + escAttr(it.href) + '">' +
              '<img src="' + escAttr(it.image) + '" alt="">' +
              '<div class="search-hit-body">' +
                '<div class="search-hit-tags">' +
                  '<span class="search-mini-pill ' + badgeCls + '">' + badgeTxt + '</span>' +
                  '<span class="search-hit-cat">' + escAttr(it.category) + '</span>' +
                '</div>' +
                '<strong>' + escAttr(it.name) + '</strong>' +
                '<span class="search-hit-price">' + escAttr(it.price) + ' <em class="' + unitCls + '">' + escAttr(it.unit) + '</em></span>' +
              '</div>' +
            '</a>';
          }).join('');
        })
        .catch(function () {});
    };

    var openSearch = function (open) {
      overlay.hidden = !open;
      searchBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open && input) {
        input.focus();
        runLiveSearch();
      }
    };
    searchBtn.addEventListener('click', function () { openSearch(true); });
    overlay.addEventListener('click', function (e) {
      if (e.target.closest('[data-search-close]') || e.target.closest('.search-close')) openSearch(false);
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && !overlay.hidden) openSearch(false);
    });

    if (input) {
      input.addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(runLiveSearch, 140);
      });
    }

    overlay.querySelectorAll('[data-search-type]').forEach(function (pill) {
      pill.addEventListener('click', function () {
        var t = pill.getAttribute('data-search-type') || '';
        if (typeHidden) typeHidden.value = t;
        overlay.querySelectorAll('[data-search-type]').forEach(function (b) { b.classList.remove('active'); });
        pill.classList.add('active');
        runLiveSearch();
        if (input) input.focus();
      });
    });
  }

  // ---- Upholstery Booking Service Prompt Chips --------------------------
  var promptWrap = document.getElementById('bookingPromptChips');
  var reqInput = document.getElementById('bookingRequestInput');
  if (promptWrap && reqInput) {
    promptWrap.querySelectorAll('[data-prompt]').forEach(function (chip) {
      chip.addEventListener('click', function () {
        var txt = chip.getAttribute('data-prompt') || '';
        reqInput.value = txt;
        reqInput.focus();
        promptWrap.querySelectorAll('.prompt-chip').forEach(function (c) { c.classList.remove('active'); });
        chip.classList.add('active');
      });
    });
  }

  // ---- Admin Dashboard Interactive Charts -------------------------------
  var MONTHS_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var MONTHS_LONG = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

  var pesoFull = function (v) {
    return '\u20B1' + Number(v || 0).toLocaleString('en-PH', { minimumFractionDigits: Number(v || 0) % 1 ? 2 : 0, maximumFractionDigits: 2 });
  };
  var pesoCompact = function (v) {
    var n = Number(v || 0);
    if (n >= 1000000) return '\u20B1' + (n / 1000000).toFixed(1).replace(/\.0$/, '') + 'M';
    if (n >= 1000) return '\u20B1' + Math.round(n / 1000).toLocaleString('en-PH') + 'k';
    return '\u20B1' + Math.round(n).toLocaleString('en-PH');
  };
  var escHtml = function (s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  };
  var pad2 = function (n) { return n < 10 ? '0' + n : String(n); };
  var parseYmd = function (s) {
    var p = String(s).split('-');
    return new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, parseInt(p[2], 10));
  };
  var fmtYmd = function (dt) {
    return dt.getFullYear() + '-' + pad2(dt.getMonth() + 1) + '-' + pad2(dt.getDate());
  };
  var addDays = function (dt, n) {
    var c = new Date(dt.getFullYear(), dt.getMonth(), dt.getDate());
    c.setDate(c.getDate() + n);
    return c;
  };
  var fmtPrettyDate = function (dt) {
    return MONTHS_SHORT[dt.getMonth()] + ' ' + dt.getDate() + ', ' + dt.getFullYear();
  };
  var fmtShortDay = function (dt) {
    return MONTHS_SHORT[dt.getMonth()] + ' ' + dt.getDate();
  };

  var positionTooltip = function (stage, tip, clientX, clientY) {
    var rect = stage.getBoundingClientRect();
    var x = clientX - rect.left;
    var y = clientY - rect.top;
    var tipW = tip.offsetWidth || 210;
    var left = x + 14;
    if (left + tipW > rect.width - 8) left = Math.max(8, x - tipW - 14);
    var top = Math.max(8, y - 24);
    tip.style.left = left + 'px';
    tip.style.top = top + 'px';
  };

  // 1) Financial Performance Chart: 1W / 1M / 1Y / Customizable Calendar
  var revStage = document.getElementById('revenueChartStage');
  var revSvg = document.getElementById('revenueChartSvg');
  var revTip = document.getElementById('revenueTooltip');
  if (revStage && revSvg && revStage.dataset.daily) {
    var todayStr = revStage.dataset.today || fmtYmd(new Date());
    var minDateStr = revStage.dataset.minDate || todayStr;
    var endpointUrl = revStage.dataset.endpoint || window.location.pathname;
    var todayDt = parseYmd(todayStr);

    var dailyMap = {};
    var ingestDailyRows = function (rows) {
      (rows || []).forEach(function (r) {
        dailyMap[r.d] = {
          rental_rev: Number(r.rental_rev || 0),
          uph_rev: Number(r.uph_rev || 0),
          total_rev: Number(r.total_rev || 0),
          rental_orders: Number(r.rental_orders || 0),
          uph_orders: Number(r.uph_orders || 0),
          total_orders: Number(r.total_orders || 0)
        };
      });
    };
    try { ingestDailyRows(JSON.parse(revStage.dataset.daily)); } catch (e) {}

    var curMetric = 'rev';
    var curRange = '1y';
    var customFrom = fmtYmd(addDays(todayDt, -29));
    var customTo = todayStr;

    // Top of the scale, chosen so its four steps are round numbers.
    var niceCeiling = function (maxVal) {
      if (curMetric !== 'rev' && maxVal <= 40) return Math.max(4, Math.ceil(maxVal / 4) * 4);
      if (maxVal <= 0) return 1000;
      var mag = Math.pow(10, Math.floor(Math.log10(maxVal)));
      return [1, 2, 4, 6, 8, 10].filter(function (k) { return k * mag >= maxVal; })[0] * mag;
    };

    var emptyBucket = function (label, tooltipTitle) {
      return {
        label: label,
        tipTitle: tooltipTitle || label,
        rental_rev: 0, uph_rev: 0, total_rev: 0,
        rental_orders: 0, uph_orders: 0, total_orders: 0
      };
    };

    var addDayIntoBucket = function (bucket, ymd) {
      var row = dailyMap[ymd];
      if (!row) return;
      bucket.rental_rev += row.rental_rev;
      bucket.uph_rev += row.uph_rev;
      bucket.total_rev += row.total_rev;
      bucket.rental_orders += row.rental_orders;
      bucket.uph_orders += row.uph_orders;
      bucket.total_orders += row.total_orders;
    };

    var buildBuckets = function (fromYmd, toYmd, forceGranularity) {
      var start = parseYmd(fromYmd);
      var end = parseYmd(toYmd);
      var spanDays = Math.max(1, Math.round((end - start) / 86400000) + 1);
      var gran = forceGranularity || (spanDays <= 45 ? 'daily' : (spanDays <= 180 ? 'weekly' : 'monthly'));
      var buckets = [];

      if (gran === 'daily') {
        for (var i = 0; i < spanDays; i++) {
          var d = addDays(start, i);
          var ymd = fmtYmd(d);
          var b = emptyBucket(fmtShortDay(d), fmtPrettyDate(d));
          addDayIntoBucket(b, ymd);
          buckets.push(b);
        }
      } else if (gran === 'weekly') {
        var cursor = new Date(start.getFullYear(), start.getMonth(), start.getDate());
        while (cursor <= end) {
          var wkEnd = addDays(cursor, 6);
          if (wkEnd > end) wkEnd = new Date(end.getFullYear(), end.getMonth(), end.getDate());
          var wb = emptyBucket(fmtShortDay(cursor), fmtShortDay(cursor) + ' - ' + fmtPrettyDate(wkEnd));
          var dayPtr = new Date(cursor.getFullYear(), cursor.getMonth(), cursor.getDate());
          while (dayPtr <= wkEnd) {
            addDayIntoBucket(wb, fmtYmd(dayPtr));
            dayPtr = addDays(dayPtr, 1);
          }
          buckets.push(wb);
          cursor = addDays(wkEnd, 1);
        }
      } else {
        var mCursor = new Date(start.getFullYear(), start.getMonth(), 1);
        var mEnd = new Date(end.getFullYear(), end.getMonth(), 1);
        while (mCursor <= mEnd) {
          var yr = mCursor.getFullYear();
          var mo = mCursor.getMonth();
          var mb = emptyBucket(MONTHS_SHORT[mo] + (spanDays > 366 ? ' ' + yr : ''), MONTHS_LONG[mo] + ' ' + yr);
          var daysInMo = new Date(yr, mo + 1, 0).getDate();
          for (var day = 1; day <= daysInMo; day++) {
            var dt = new Date(yr, mo, day);
            if (dt >= start && dt <= end) {
              addDayIntoBucket(mb, fmtYmd(dt));
            }
          }
          buckets.push(mb);
          mCursor = new Date(yr, mo + 1, 1);
        }
      }

      var granLabel = gran === 'daily' ? 'Daily' : (gran === 'weekly' ? 'Weekly' : 'Monthly');
      return {
        buckets: buckets,
        subtitle: fmtPrettyDate(start) + ' - ' + fmtPrettyDate(end) + ' · ' + granLabel
      };
    };

    var bindBarTooltips = function () {
      if (!revTip) return;
      revSvg.querySelectorAll('.chart-bar-group').forEach(function (g) {
        var show = function (ev) {
          var lbl = g.getAttribute('data-tip-title') || g.getAttribute('data-label') || '';
          var rRev = parseFloat(g.getAttribute('data-rental-rev') || '0');
          var uRev = parseFloat(g.getAttribute('data-uph-rev') || '0');
          var tRev = parseFloat(g.getAttribute('data-total-rev') || '0');
          var rOrd = parseInt(g.getAttribute('data-rental-ord') || '0', 10);
          var uOrd = parseInt(g.getAttribute('data-uph-ord') || '0', 10);
          var tOrd = parseInt(g.getAttribute('data-total-ord') || '0', 10);

          revTip.innerHTML =
            '<div class="tip-title">' + escHtml(lbl) + '</div>' +
            '<div class="tip-row"><span class="swatch swatch-rental"></span><span>Rentals</span><strong>' +
              (curMetric === 'rev' ? pesoFull(rRev) : rOrd) + '</strong></div>' +
            '<div class="tip-row"><span class="swatch swatch-uph"></span><span>Upholstery</span><strong>' +
              (curMetric === 'rev' ? pesoFull(uRev) : uOrd) + '</strong></div>' +
            '<div class="tip-total"><span>Total</span><strong>' + (curMetric === 'rev' ? pesoFull(tRev) : tOrd) + '</strong></div>';
          revTip.hidden = false;
          if (ev && ev.clientX) {
            positionTooltip(revStage, revTip, ev.clientX, ev.clientY);
          }
        };
        g.addEventListener('mousemove', show);
        g.addEventListener('mouseenter', show);
        g.addEventListener('focus', function () {
          var box = g.getBoundingClientRect();
          show({ clientX: box.left + box.width / 2, clientY: box.top + 30 });
        });
        g.addEventListener('mouseleave', function () { revTip.hidden = true; });
        g.addEventListener('blur', function () { revTip.hidden = true; });
      });
    };

    var resolveActiveWindow = function () {
      if (curRange === '1w') {
        return buildBuckets(fmtYmd(addDays(todayDt, -6)), todayStr, 'daily');
      }
      if (curRange === '1m') {
        return buildBuckets(fmtYmd(addDays(todayDt, -29)), todayStr, 'daily');
      }
      if (curRange === '1y') {
        var firstMo = new Date(todayDt.getFullYear(), todayDt.getMonth() - 11, 1);
        return buildBuckets(fmtYmd(firstMo), todayStr, 'monthly');
      }
      return buildBuckets(customFrom, customTo, null);
    };

    var renderRevChart = function () {
      var win = resolveActiveWindow();
      var slice = win.buckets;
      var subEl = document.getElementById('chartRangeSubtitle');
      if (subEl) subEl.textContent = win.subtitle;
      if (!slice.length) return;

      var sumRentalRev = 0, sumUphRev = 0, sumTotRev = 0;
      var sumRentalOrd = 0, sumUphOrd = 0, sumTotOrd = 0;
      var maxVal = 0;
      slice.forEach(function (r) {
        sumRentalRev += Number(r.rental_rev || 0);
        sumUphRev += Number(r.uph_rev || 0);
        sumTotRev += Number(r.total_rev || 0);
        sumRentalOrd += Number(r.rental_orders || 0);
        sumUphOrd += Number(r.uph_orders || 0);
        sumTotOrd += Number(r.total_orders || 0);
        var v = curMetric === 'rev' ? Number(r.total_rev || 0) : Number(r.total_orders || 0);
        if (v > maxVal) maxVal = v;
      });

      var elR = document.getElementById('statRentalVal');
      var elU = document.getElementById('statUphVal');
      var elT = document.getElementById('statWindowTotal');
      if (elR) elR.textContent = curMetric === 'rev' ? pesoFull(sumRentalRev) : sumRentalOrd.toLocaleString('en-PH') + ' orders';
      if (elU) elU.textContent = curMetric === 'rev' ? pesoFull(sumUphRev) : sumUphOrd.toLocaleString('en-PH') + ' orders';
      if (elT) elT.textContent = curMetric === 'rev' ? pesoFull(sumTotRev) : sumTotOrd.toLocaleString('en-PH') + ' orders';

      // Drawn at the real width on screen, so the labels stay readable on a phone.
      var svgW = Math.max(280, Math.round(revStage.clientWidth)), svgH = svgW < 560 ? 250 : 330, padL = 54, padR = 4, padT = 12, padB = 32;
      revSvg.setAttribute('viewBox', '0 0 ' + svgW + ' ' + svgH);
      var plotW = svgW - padL - padR;
      var plotH = svgH - padT - padB;
      var yMax = niceCeiling(maxVal);
      var n = slice.length;
      var slotW = plotW / n;
      var barW = Math.min(40, Math.max(4, slotW * 0.5));

      var html = '';
      for (var g = 0; g <= 4; g++) {
        var ratio = g / 4;
        var yVal = yMax * (1 - ratio);
        var gy = (padT + plotH * ratio).toFixed(1);
        var yTxt = curMetric === 'rev' ? pesoCompact(yVal) : Math.round(yVal).toLocaleString('en-PH');
        html += '<line x1="' + padL + '" y1="' + gy + '" x2="' + (svgW - padR) + '" y2="' + gy + '" class="chart-gridline' + (g === 4 ? ' chart-baseline' : '') + '"/>';
        html += '<text x="' + (padL - 10) + '" y="' + (parseFloat(gy) + 4) + '" text-anchor="end" class="chart-axis-txt">' + escHtml(yTxt) + '</text>';
      }

      var step = Math.max(1, Math.ceil((slice[0].label.length > 6 ? 74 : 50) / slotW));
      slice.forEach(function (r, idx) {
        var cx = padL + (idx + 0.5) * slotW;
        var bx = cx - barW / 2;
        var vRental = curMetric === 'rev' ? Number(r.rental_rev || 0) : Number(r.rental_orders || 0);
        var vUph = curMetric === 'rev' ? Number(r.uph_rev || 0) : Number(r.uph_orders || 0);
        var rH = (vRental / yMax) * plotH;
        var uH = (vUph / yMax) * plotH;
        var rY = padT + plotH - rH;
        var uY = rY - uH;
        if (rH > 0 && uH > 0) uY -= 2; // small gap so the two colors stay apart
        var showLbl = idx % step === 0;

        html += '<g class="chart-bar-group" tabindex="0"' +
          ' data-label="' + escHtml(r.label) + '"' +
          ' data-tip-title="' + escHtml(r.tipTitle || r.label) + '"' +
          ' data-rental-rev="' + Number(r.rental_rev || 0) + '"' +
          ' data-uph-rev="' + Number(r.uph_rev || 0) + '"' +
          ' data-total-rev="' + Number(r.total_rev || 0) + '"' +
          ' data-rental-ord="' + Number(r.rental_orders || 0) + '"' +
          ' data-uph-ord="' + Number(r.uph_orders || 0) + '"' +
          ' data-total-ord="' + Number(r.total_orders || 0) + '">';
        html += '<rect x="' + (cx - slotW / 2).toFixed(1) + '" y="' + padT + '" width="' + slotW.toFixed(1) + '" height="' + plotH + '" fill="transparent" class="chart-hit-col"/>';
        if (rH > 0) {
          html += '<rect x="' + bx.toFixed(1) + '" y="' + rY.toFixed(1) + '" width="' + barW.toFixed(1) + '" height="' + Math.max(2, rH).toFixed(1) + '" class="bar-rental"/>';
        }
        if (uH > 0) {
          html += '<rect x="' + bx.toFixed(1) + '" y="' + uY.toFixed(1) + '" width="' + barW.toFixed(1) + '" height="' + Math.max(2, uH).toFixed(1) + '" class="bar-uph"/>';
        }
        if (showLbl) {
          html += '<text x="' + cx.toFixed(1) + '" y="' + (svgH - 10) + '" text-anchor="middle" class="chart-axis-txt">' + escHtml(r.label) + '</text>';
        }
        html += '</g>';
      });

      revSvg.innerHTML = html;
      bindBarTooltips();
      animateRevChart();
    };

    var animateRevChart = function () {
      revSvg.querySelectorAll('.chart-bar-group').forEach(function (grp, idx) {
        grp.querySelectorAll('.bar-rental, .bar-uph').forEach(function (rect) {
          rect.style.setProperty('--bar-i', String(idx));
        });
      });
    };

    renderRevChart();
    var drawnWidth = revStage.clientWidth;
    window.addEventListener('resize', function () {
      if (revStage.clientWidth === drawnWidth) return;
      drawnWidth = revStage.clientWidth;
      renderRevChart();
    }, { passive: true });

    // Metric toggle (Revenue vs Orders)
    document.querySelectorAll('[data-chart-metric] .seg-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        document.querySelectorAll('[data-chart-metric] .seg-btn').forEach(function (b) { b.classList.remove('active'); });
        btn.classList.add('active');
        curMetric = btn.getAttribute('data-metric') || 'rev';
        renderRevChart();
      });
    });

    // Interactive Calendar Popover Logic
    var calPop = document.getElementById('customCalPopover');
    var customBtn = document.getElementById('customRangeBtn');
    var customBtnLabel = document.getElementById('customRangeBtnLabel');
    var calFromIn = document.getElementById('calFromInput');
    var calToIn = document.getElementById('calToInput');
    var calMonthTitle = document.getElementById('calMonthTitle');
    var calDaysGrid = document.getElementById('calDaysGrid');
    var calPickHint = document.getElementById('calPickHint');

    var viewYear = todayDt.getFullYear();
    var viewMonth = todayDt.getMonth();
    var draftFrom = customFrom;
    var draftTo = customTo;
    var pickPhase = 0; // 0 = next click sets start, 1 = next click sets end

    var setCalOpen = function (open) {
      if (!calPop || !customBtn) return;
      calPop.hidden = !open;
      customBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open) {
        var endRef = parseYmd(draftTo || todayStr);
        viewYear = endRef.getFullYear();
        viewMonth = endRef.getMonth();
        if (calFromIn) calFromIn.value = draftFrom;
        if (calToIn) calToIn.value = draftTo;
        pickPhase = 0;
        renderCalGrid();
      }
    };

    var renderCalGrid = function () {
      if (!calDaysGrid || !calMonthTitle) return;
      calMonthTitle.textContent = MONTHS_LONG[viewMonth] + ' ' + viewYear;
      var firstDow = new Date(viewYear, viewMonth, 1).getDay();
      var daysInMonth = new Date(viewYear, viewMonth + 1, 0).getDate();
      var html = '';
      for (var blank = 0; blank < firstDow; blank++) {
        html += '<span class="cal-day-empty"></span>';
      }
      for (var d = 1; d <= daysInMonth; d++) {
        var ymd = viewYear + '-' + pad2(viewMonth + 1) + '-' + pad2(d);
        var isFuture = ymd > todayStr;
        var cls = 'cal-day';
        if (ymd === draftFrom && ymd === draftTo) cls += ' is-start is-end';
        else if (ymd === draftFrom) cls += ' is-start';
        else if (ymd === draftTo) cls += ' is-end';
        else if (draftFrom && draftTo && ymd > draftFrom && ymd < draftTo) cls += ' is-between';
        if (ymd === todayStr) cls += ' is-today';
        if (dailyMap[ymd] && dailyMap[ymd].total_orders > 0) cls += ' has-data';
        html += '<button type="button" class="' + cls + '" data-ymd="' + ymd + '"' + (isFuture ? ' disabled' : '') + '>' + d + '</button>';
      }
      calDaysGrid.innerHTML = html;
    };

    var applyCustomRange = function (fromYmd, toYmd) {
      if (!fromYmd || !toYmd) return;
      if (fromYmd > toYmd) { var tmp = fromYmd; fromYmd = toYmd; toYmd = tmp; }
      if (toYmd > todayStr) toYmd = todayStr;
      customFrom = fromYmd;
      customTo = toYmd;
      draftFrom = fromYmd;
      draftTo = toYmd;
      curRange = 'custom';

      document.querySelectorAll('[data-chart-range] .seg-btn').forEach(function (b) { b.classList.remove('active'); });
      if (customBtn) customBtn.classList.add('active');
      if (customBtnLabel) {
        var fDt = parseYmd(fromYmd), tDt = parseYmd(toYmd);
        var sameYear = fDt.getFullYear() === tDt.getFullYear();
        customBtnLabel.textContent = (sameYear ? fmtShortDay(fDt) : fmtPrettyDate(fDt)) + ' - ' + (sameYear ? fmtShortDay(tDt) : fmtPrettyDate(tDt));
      }

      // Render immediately from cached daily series, and refresh from DB endpoint in parallel
      renderRevChart();
      fetch(endpointUrl + '?ajax=financial&from=' + encodeURIComponent(fromYmd) + '&to=' + encodeURIComponent(toYmd), {
        headers: { 'Accept': 'application/json' }
      })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (payload) {
          if (payload && Array.isArray(payload.days)) {
            ingestDailyRows(payload.days);
            renderRevChart();
          }
        })
        .catch(function () {});
    };

    if (calDaysGrid) {
      calDaysGrid.addEventListener('click', function (e) {
        var btn = e.target.closest('.cal-day');
        if (!btn || btn.disabled) return;
        var ymd = btn.getAttribute('data-ymd');
        if (pickPhase === 0) {
          draftFrom = ymd;
          draftTo = ymd;
          pickPhase = 1;
          if (calPickHint) calPickHint.textContent = 'Now click an end date (or click Apply for a single day).';
        } else {
          if (ymd < draftFrom) {
            draftTo = draftFrom;
            draftFrom = ymd;
          } else {
            draftTo = ymd;
          }
          pickPhase = 0;
          if (calPickHint) calPickHint.textContent = 'Range selected - click Apply Range.';
        }
        if (calFromIn) calFromIn.value = draftFrom;
        if (calToIn) calToIn.value = draftTo;
        renderCalGrid();
      });
    }

    var prevMoBtn = document.getElementById('calPrevMonth');
    var nextMoBtn = document.getElementById('calNextMonth');
    if (prevMoBtn) {
      prevMoBtn.addEventListener('click', function () {
        viewMonth--;
        if (viewMonth < 0) { viewMonth = 11; viewYear--; }
        renderCalGrid();
      });
    }
    if (nextMoBtn) {
      nextMoBtn.addEventListener('click', function () {
        viewMonth++;
        if (viewMonth > 11) { viewMonth = 0; viewYear++; }
        renderCalGrid();
      });
    }

    if (calFromIn) {
      calFromIn.addEventListener('change', function () {
        if (calFromIn.value) { draftFrom = calFromIn.value; renderCalGrid(); }
      });
    }
    if (calToIn) {
      calToIn.addEventListener('change', function () {
        if (calToIn.value) { draftTo = calToIn.value; renderCalGrid(); }
      });
    }

    document.querySelectorAll('[data-cal-preset]').forEach(function (pill) {
      pill.addEventListener('click', function () {
        var p = pill.getAttribute('data-cal-preset');
        var f = todayStr;
        if (p === 'mtd') f = fmtYmd(new Date(todayDt.getFullYear(), todayDt.getMonth(), 1));
        else if (p === '90d') f = fmtYmd(addDays(todayDt, -89));
        else if (p === 'ytd') f = todayDt.getFullYear() + '-01-01';
        else if (p === 'all') f = minDateStr;
        applyCustomRange(f, todayStr);
        setCalOpen(false);
      });
    });

    var applyBtn = document.getElementById('calApplyBtn');
    if (applyBtn) {
      applyBtn.addEventListener('click', function () {
        var f = (calFromIn && calFromIn.value) ? calFromIn.value : draftFrom;
        var t = (calToIn && calToIn.value) ? calToIn.value : draftTo;
        applyCustomRange(f, t);
        setCalOpen(false);
      });
    }

    var calClose = document.getElementById('calCloseBtn');
    if (calClose) calClose.addEventListener('click', function () { setCalOpen(false); });

    // Range preset buttons (1W, 1M, 1Y, Custom)
    document.querySelectorAll('[data-chart-range] .seg-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var targetRange = btn.getAttribute('data-range') || '1y';
        if (targetRange === 'custom') {
          setCalOpen(calPop ? calPop.hidden : false);
          return;
        }
        setCalOpen(false);
        document.querySelectorAll('[data-chart-range] .seg-btn').forEach(function (b) { b.classList.remove('active'); });
        btn.classList.add('active');
        if (customBtnLabel) customBtnLabel.textContent = 'Custom';
        curRange = targetRange;
        renderRevChart();
      });
    });

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && calPop && !calPop.hidden) setCalOpen(false);
    });
  }

  // 2) Donut interactive center readout
  var donutCenter = document.getElementById('donutCenterLabel');
  if (donutCenter) {
    var defaultHtml = donutCenter.innerHTML;
    document.querySelectorAll('.donut-segment').forEach(function (seg) {
      seg.addEventListener('mouseenter', function () {
        var lbl = seg.getAttribute('data-donut-label') || '';
        var cnt = seg.getAttribute('data-donut-count') || '0';
        var pct = seg.getAttribute('data-donut-pct') || '0';
        donutCenter.innerHTML =
          '<strong class="donut-center-num">' + escHtml(cnt) + '</strong>' +
          '<span class="donut-center-lbl">' + escHtml(lbl) + ' (' + escHtml(pct) + '%)</span>';
      });
      seg.addEventListener('mouseleave', function () {
        donutCenter.innerHTML = defaultHtml;
      });
    });
  }

  // 3) Demand trajectory curve hover tooltip
  var curveStage = document.getElementById('demandCurveStage');
  var curveTip = document.getElementById('demandCurveTooltip');
  if (curveStage && curveTip) {
    curveStage.querySelectorAll('.curve-point').forEach(function (pt) {
      var showPt = function (ev) {
        var lbl = pt.getAttribute('data-curve-label') || '';
        var qty = pt.getAttribute('data-curve-qty') || '0';
        var isProj = pt.getAttribute('data-curve-proj') === '1';
        curveTip.innerHTML =
          '<div class="tip-title">' + escHtml(lbl.replace('*', '')) + (isProj ? ' · Forecast' : ' · Historical') + '</div>' +
          '<div class="tip-row"><span>Demand</span><strong>' + escHtml(qty) + ' pcs</strong></div>';
        curveTip.hidden = false;
        if (ev && ev.clientX) positionTooltip(curveStage, curveTip, ev.clientX, ev.clientY);
      };
      pt.addEventListener('mousemove', showPt);
      pt.addEventListener('mouseenter', showPt);
      pt.addEventListener('mouseleave', function () { curveTip.hidden = true; });
    });
  }

  // ---- Reports Page: Section Tabs & Instant Table Row Filter ------------
  // ---- Reports Page: Section Tabs, Export Menus & Row Filter ------------
  var reportTabsWrap = document.getElementById('reportSectionTabs');
  var reportPrintLabel = document.getElementById('reportPrintLabel');
  if (reportTabsWrap) {
    var reportSections = document.querySelectorAll('[data-report-section]');

    // Close every open Export menu (outside click, Escape, or after picking an item).
    var closeExportMenus = function (except) {
      document.querySelectorAll('.report-export[open]').forEach(function (d) {
        if (d !== except) d.removeAttribute('open');
      });
    };

    // Print follows the tab on screen: one section, or everything on "All Sections".
    var selectReportTab = function (target) {
      var activeLabel = 'full report';
      reportTabsWrap.querySelectorAll('.report-tab').forEach(function (b) {
        var isAct = (b.getAttribute('data-report-tab') || 'all') === target;
        b.classList.toggle('active', isAct);
        b.setAttribute('aria-selected', isAct ? 'true' : 'false');
        if (isAct) activeLabel = target === 'all' ? 'full report' : b.textContent.trim();
      });
      reportSections.forEach(function (sec) {
        var key = sec.getAttribute('data-report-section');
        sec.hidden = !(target === 'all' || key === target);
      });
      if (reportPrintLabel) reportPrintLabel.textContent = 'Print ' + activeLabel;
      // The printout is named after what is on it, and one section prints without the summary row.
      var printTitle = document.getElementById('printTitle');
      if (printTitle) printTitle.textContent = target === 'all' ? 'Full report' : activeLabel + ' report';
      var printPeriod = document.getElementById('printPeriod');
      if (printPeriod && printPeriod.dataset.other) {
        if (!printPeriod.dataset.all) printPeriod.dataset.all = printPeriod.textContent;
        printPeriod.textContent = printPeriod.dataset[target] || printPeriod.dataset.other;
      }
      document.querySelectorAll('.reports').forEach(function (r) { r.classList.toggle('one-section', target !== 'all'); });
    };

    reportTabsWrap.querySelectorAll('.report-tab').forEach(function (tabBtn) {
      tabBtn.addEventListener('click', function () {
        closeExportMenus();
        selectReportTab(tabBtn.getAttribute('data-report-tab') || 'all');
      });
    });

    // "Print or save as PDF" inside an Export menu: switch to that section, then open the print dialog.
    document.querySelectorAll('.report-print-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        closeExportMenus();
        selectReportTab(btn.getAttribute('data-print-section'));
        window.print();
      });
    });

    document.addEventListener('click', function (e) {
      if (!e.target.closest('.report-export')) closeExportMenus();
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        var open = document.querySelector('.report-export[open]');
        if (open) {
          closeExportMenus();
          open.querySelector('summary').focus();
        }
      }
    });

    selectReportTab('all');
  }

  var rowFilterInput = document.getElementById('reportRowFilter');
  if (rowFilterInput) {
    rowFilterInput.addEventListener('input', function () {
      var q = rowFilterInput.value.trim().toLowerCase();
      document.querySelectorAll('.filterable-table tbody tr').forEach(function (tr) {
        if (!q) {
          tr.hidden = false;
        } else {
          tr.hidden = tr.textContent.toLowerCase().indexOf(q) === -1;
        }
      });
    });
  }

  // ---- Admin Dashboard Load & Scroll Motion -----------------------------
  var adminMotion = document.querySelector('.admin-motion');
  if (adminMotion) {
    var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    // Assign musical stagger indices
    adminMotion.querySelectorAll('.kpi-card').forEach(function (el, i) {
      el.style.setProperty('--stagger-i', String(i));
    });
    ['.signal-item', '.comp-row', '.runway-item', '.role-table tbody tr', '.forecast-panel tbody tr', '.donut-legend li', '.pay-mix-item'].forEach(function (sel) {
      adminMotion.querySelectorAll(sel).forEach(function (el, i) {
        el.style.setProperty('--bar-row', String(i));
      });
    });
    adminMotion.querySelectorAll('#demandCurveStage .curve-point').forEach(function (el, i) {
      el.style.setProperty('--pt-i', String(i));
    });

    // Smooth KPI count-up preserving exact currency/suffix formatting
    var animateCountUp = function (el, delayMs) {
      var finalText = el.textContent.trim();
      var m = finalText.match(/^([^0-9-]*)(-?[0-9][0-9,]*(?:\.[0-9]+)?)(.*)$/);
      if (!m) return;
      var prefix = m[1];
      var numStr = m[2];
      var suffix = m[3];
      var target = parseFloat(numStr.replace(/,/g, ''));
      if (!isFinite(target) || target === 0) return;
      var decMatch = numStr.match(/\.([0-9]+)$/);
      var decimals = decMatch ? decMatch[1].length : 0;
      var useCommas = numStr.indexOf(',') !== -1;
      var duration = 1300;

      var fmt = function (val) {
        var fixed = decimals > 0 ? val.toFixed(decimals) : String(Math.round(val));
        if (useCommas) {
          var parts = fixed.split('.');
          parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
          fixed = parts.join('.');
        }
        return prefix + fixed + suffix;
      };

      el.textContent = fmt(0);
      setTimeout(function () {
        if (!el.isConnected) return;
        var start = performance.now();
        var tick = function (now) {
          if (!el.isConnected) return;
          var t = Math.min(1, (now - start) / duration);
          var eased = 1 - Math.pow(1 - t, 3);
          el.textContent = t >= 1 ? finalText : fmt(target * eased);
          if (t < 1) requestAnimationFrame(tick);
        };
        requestAnimationFrame(tick);
      }, delayMs);
    };

    if (!reducedMotion) {
      adminMotion.querySelectorAll('.kpi-value').forEach(function (el, i) {
        animateCountUp(el, 150 + i * 90);
      });
    }

    // Prepare donut segments for JS-driven clockwise sweep-in (works reliably across all browsers)
    var donutSegments = Array.prototype.slice.call(adminMotion.querySelectorAll('.donut-segment'));
    if (donutSegments.length && !reducedMotion) {
      donutSegments.forEach(function (seg) {
        var r = parseFloat(seg.getAttribute('r') || '58');
        var circum = 2 * Math.PI * (isFinite(r) && r > 0 ? r : 58);
        var rawDash = seg.getAttribute('stroke-dasharray') || '';
        var rawOffset = seg.getAttribute('stroke-dashoffset') || '0';
        var dashParts = rawDash.trim().split(/[\s,]+/);
        var targetLen = parseFloat(dashParts[0]) || 0;
        var targetOffset = parseFloat(rawOffset) || 0;
        seg._donut = {
          circum: circum,
          len: targetLen,
          offset: targetOffset,
          rawDash: rawDash,
          rawOffset: rawOffset
        };
        seg.setAttribute('stroke-dasharray', '0 ' + circum.toFixed(2));
        seg.setAttribute('stroke-dashoffset', '0');
      });
    }

    var animateDonutSegments = function (segs, delayMs) {
      var duration = 1250;
      setTimeout(function () {
        var start = performance.now();
        var tick = function (now) {
          var t = Math.min(1, (now - start) / duration);
          var eased = 1 - Math.pow(1 - t, 3);
          segs.forEach(function (seg) {
            var d = seg._donut;
            if (!d || !seg.isConnected) return;
            if (t >= 1) {
              seg.setAttribute('stroke-dasharray', d.rawDash);
              seg.setAttribute('stroke-dashoffset', d.rawOffset);
            } else {
              var curLen = d.len * eased;
              var curGap = Math.max(0, d.circum - curLen);
              var curOff = d.offset * eased;
              seg.setAttribute('stroke-dasharray', curLen.toFixed(2) + ' ' + curGap.toFixed(2));
              seg.setAttribute('stroke-dashoffset', curOff.toFixed(2));
            }
          });
          if (t < 1) requestAnimationFrame(tick);
        };
        requestAnimationFrame(tick);
      }, delayMs);
    };

    // Prepare demand curve polyline draw-in
    var curvePoly = adminMotion.querySelector('#demandCurveStage polyline');
    var curveLen = 0;
    if (curvePoly && typeof curvePoly.getTotalLength === 'function' && !reducedMotion) {
      curveLen = curvePoly.getTotalLength();
      if (curveLen > 0) {
        curvePoly.style.strokeDasharray = curveLen + ' ' + curveLen;
        curvePoly.style.strokeDashoffset = String(curveLen);
        curvePoly.style.transition = 'stroke-dashoffset 1.5s cubic-bezier(0.22, 1, 0.36, 1) 0.24s';
      }
    }

    var revealPanel = function (panel) {
      if (panel.classList.contains('is-in')) return;
      panel.classList.add('is-in');
      if (curvePoly && curveLen > 0 && panel.contains(curvePoly)) {
        requestAnimationFrame(function () {
          curvePoly.style.strokeDashoffset = '0';
        });
      }
      if (!reducedMotion && donutSegments.length) {
        var panelSegs = donutSegments.filter(function (seg) { return panel.contains(seg); });
        if (panelSegs.length) {
          animateDonutSegments(panelSegs, 160);
        }
      }
      if (!reducedMotion) {
        var donutNum = panel.querySelector('.donut-center-num');
        if (donutNum) animateCountUp(donutNum, 220);
        var collPct = panel.querySelector('.collection-head strong');
        if (collPct) animateCountUp(collPct, 280);
      }
    };

    var panels = adminMotion.querySelectorAll('.panel-card');
    if (reducedMotion || !('IntersectionObserver' in window)) {
      panels.forEach(revealPanel);
    } else {
      var panelIo = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          if (entry.isIntersecting) {
            revealPanel(entry.target);
            panelIo.unobserve(entry.target);
          }
        });
      }, { threshold: 0.06, rootMargin: '0px 0px -24px 0px' });
      // Wait two frames so initial .js hidden/start styles paint before .is-in triggers transitions
      requestAnimationFrame(function () {
        requestAnimationFrame(function () {
          panels.forEach(function (p) { panelIo.observe(p); });
        });
      });
    }
  }

  // Making a new forecast takes a few seconds, so show that it is running.
  var forecastForm = document.getElementById('forecastForm');
  if (forecastForm) {
    forecastForm.addEventListener('submit', function () {
      var b = forecastForm.querySelector('button');
      b.disabled = true;
      b.querySelector('span').textContent = 'Updating';
    });
  }

  // ---- Admin chatbot (round button in the corner) -----------------------
  var aiPanel = document.getElementById('askDashboardPanel');
  if (aiPanel) {
    var aiEndpoint = aiPanel.getAttribute('data-ai-endpoint') || '/admin/ask_dashboard.php';
    var aiCsrf = aiPanel.getAttribute('data-ai-csrf') || '';
    var aiBody = document.getElementById('aiDrawerBody');
    var aiWelcome = document.getElementById('aiWelcome');
    var aiThread = document.getElementById('aiThread');
    var aiForm = document.getElementById('aiForm');
    var aiInput = document.getElementById('aiInput');
    var aiSendBtn = document.getElementById('aiSendBtn');
    var aiClearBtn = document.getElementById('aiClearBtn');
    var aiCloseBtn = document.getElementById('aiCloseBtn');
    var aiFabBtn = document.getElementById('aiFabBtn');
    var chatbot = document.getElementById('chatbot');
    var aiBusy = false;

    var scrollAiBottom = function () {
      if (aiBody) aiBody.scrollTop = aiBody.scrollHeight;
    };

    // Pointing at the button opens the chat, and moving away closes it again.
    // A click, a tap or typing keeps it open until it is closed.
    var aiKept = false;
    var aiLeaveTimer = null;
    var setAiOpen = function (open, keep) {
      clearTimeout(aiLeaveTimer);
      aiKept = open && !!keep;
      if (aiPanel.hidden === !open) return;
      aiPanel.hidden = !open;
      chatbot.classList.toggle('is-open', open);
      aiFabBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open) scrollAiBottom();
    };
    chatbot.addEventListener('pointerenter', function (e) {
      clearTimeout(aiLeaveTimer);
      if (e.pointerType === 'mouse' && aiPanel.hidden) {
        setAiOpen(true, false);
        // Ready to type, unless the person is already typing somewhere else.
        if (!document.activeElement || document.activeElement === document.body) aiInput.focus({ preventScroll: true });
      }
    });
    chatbot.addEventListener('pointerleave', function (e) {
      if (e.pointerType !== 'mouse' || aiKept) return;
      clearTimeout(aiLeaveTimer);
      aiLeaveTimer = setTimeout(function () {
        if (chatbot.contains(document.activeElement)) document.activeElement.blur();
        setAiOpen(false);
      }, 400);
    });
    aiPanel.addEventListener('pointerdown', function () { aiKept = true; });
    aiInput.addEventListener('input', function () { aiKept = true; });
    aiFabBtn.addEventListener('click', function () {
      if (!aiPanel.hidden && aiKept) { setAiOpen(false); return; }
      if (aiPanel.hidden) setAiOpen(true, true);
      aiKept = true;
      aiInput.focus({ preventScroll: true });
    });
    aiCloseBtn.addEventListener('click', function () { setAiOpen(false); aiFabBtn.focus({ preventScroll: true }); });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && !aiPanel.hidden) {
        var inside = chatbot.contains(document.activeElement);
        setAiOpen(false);
        if (inside) aiFabBtn.focus({ preventScroll: true });
      }
    });

    var formatAiText = function (raw) {
      var safe = escHtml(raw || '');
      var lines = safe.split(/\r?\n/);
      var html = '';
      var inList = false;
      var inlineFmt = function (s) {
        return s
          .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
          .replace(/`([^`]+)`/g, '<code>$1</code>');
      };
      lines.forEach(function (line) {
        var trimmed = line.trim();
        var bullet = trimmed.match(/^[-*•]\s+(.*)$/);
        if (bullet) {
          if (!inList) { html += '<ul>'; inList = true; }
          html += '<li>' + inlineFmt(bullet[1]) + '</li>';
        } else {
          if (inList) { html += '</ul>'; inList = false; }
          if (trimmed !== '') {
            html += '<p>' + inlineFmt(trimmed) + '</p>';
          }
        }
      });
      if (inList) html += '</ul>';
      return html || '<p></p>';
    };

    // Format any server-rendered session history messages
    if (aiThread) {
      aiThread.querySelectorAll('.chat-msg.is-model[data-ai-raw]').forEach(function (el) {
        var b = el.querySelector('.chat-bubble');
        if (b) b.innerHTML = formatAiText(el.getAttribute('data-ai-raw') || '');
      });
      scrollAiBottom();
    }

    var appendAiMsg = function (role, text, isError) {
      if (!aiThread) return null;
      if (aiWelcome) aiWelcome.hidden = true;
      aiThread.hidden = false;
      if (aiClearBtn) aiClearBtn.hidden = false;
      var wrap = document.createElement('div');
      wrap.className = 'chat-msg ' + (role === 'user' ? 'is-user' : 'is-model') + (isError ? ' is-error' : '');
      var bubble = document.createElement('div');
      bubble.className = 'chat-bubble';
      if (role === 'user') {
        bubble.textContent = text;
      } else {
        bubble.innerHTML = formatAiText(text);
      }
      wrap.appendChild(bubble);
      aiThread.appendChild(wrap);
      scrollAiBottom();
      return wrap;
    };

    var appendTyping = function () {
      if (!aiThread) return null;
      if (aiWelcome) aiWelcome.hidden = true;
      aiThread.hidden = false;
      var wrap = document.createElement('div');
      wrap.className = 'chat-msg is-model';
      wrap.innerHTML = '<div class="chat-bubble"><span class="chat-typing" aria-label="Thinking"><span></span><span></span><span></span></span></div>';
      aiThread.appendChild(wrap);
      scrollAiBottom();
      return wrap;
    };

    var askDashboard = function (question) {
      var q = (question || '').trim();
      if (!q || aiBusy) return;
      aiBusy = true;
      aiKept = true;
      if (aiInput) { aiInput.value = ''; aiInput.disabled = true; }
      if (aiSendBtn) aiSendBtn.disabled = true;

      appendAiMsg('user', q, false);
      var typingEl = appendTyping();

      var fd = new FormData();
      fd.append('csrf_token', aiCsrf);
      fd.append('action', 'ask');
      fd.append('question', q);

      fetch(aiEndpoint, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Unexpected server response.' }; }); })
        .then(function (data) {
          if (typingEl) typingEl.remove();
          if (data && data.ok && data.reply) {
            appendAiMsg('model', data.reply, false);
            // A long answer is read from its start, so show the question at the top.
            var asked = aiThread.querySelectorAll('.is-user');
            if (asked.length) aiBody.scrollTop += asked[asked.length - 1].getBoundingClientRect().top - aiBody.getBoundingClientRect().top - 14;
          } else {
            appendAiMsg('model', (data && data.error) ? data.error : 'Could not get a response right now.', true);
          }
        })
        .catch(function () {
          if (typingEl) typingEl.remove();
          appendAiMsg('model', 'Network error while contacting the assistant. Please try again.', true);
        })
        .finally(function () {
          aiBusy = false;
          if (aiInput) { aiInput.disabled = false; aiInput.focus(); }
          if (aiSendBtn) aiSendBtn.disabled = false;
        });
    };

    if (aiForm) {
      aiForm.addEventListener('submit', function (e) {
        e.preventDefault();
        if (aiInput) askDashboard(aiInput.value);
      });
    }

    aiPanel.querySelectorAll('[data-ai-prompt]').forEach(function (chip) {
      chip.addEventListener('click', function () {
        askDashboard(chip.getAttribute('data-ai-prompt') || '');
      });
    });

    if (aiClearBtn) {
      aiClearBtn.addEventListener('click', function () {
        var fd = new FormData();
        fd.append('csrf_token', aiCsrf);
        fd.append('action', 'reset');
        fetch(aiEndpoint, { method: 'POST', body: fd, credentials: 'same-origin' }).catch(function () {});
        if (aiThread) {
          aiThread.innerHTML = '';
          aiThread.hidden = true;
        }
        if (aiWelcome) aiWelcome.hidden = false;
        aiClearBtn.hidden = true;
      });
    }
  }

  // ---- Buttons that open and close a form on the same page ---------------
  document.querySelectorAll('[data-toggle-panel]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var panel = document.getElementById(btn.getAttribute('data-toggle-panel'));
      if (!panel) return;
      panel.hidden = !panel.hidden;
      document.querySelectorAll('[data-toggle-panel="' + panel.id + '"][aria-expanded]').forEach(function (b) {
        b.setAttribute('aria-expanded', panel.hidden ? 'false' : 'true');
        if (panel.hidden) b.focus();
      });
      var first = panel.querySelector('input:not([type=hidden])');
      if (!panel.hidden && first) first.focus();
    });
  });

  // ---- Modern Catalog Console (inventory/items.php) ---------------------
  var catConsole = document.getElementById('catalogConsole');
  if (catConsole) {
    var catSearch = document.getElementById('catSearchInput');
    var catClear = document.getElementById('catSearchClear');
    var catCatSel = document.getElementById('catCategoryFilter');
    var catSortSel = document.getElementById('catSortSelect');
    var catTableView = document.getElementById('catTableView');
    var catTableBody = document.getElementById('catTableBody');
    var catGridView = document.getElementById('catGridView');
    var catCountEl = document.getElementById('catResultCount');
    var catResetBtn = document.getElementById('catResetBtn');
    var catNoMatch = document.getElementById('catNoMatch');
    var catEmptyText = document.getElementById('catEmptyText');
    var catNoMatchReset = document.getElementById('catNoMatchReset');
    var statusBtns = Array.prototype.slice.call(catConsole.querySelectorAll('[data-cat-status]'));
    var viewBtns = Array.prototype.slice.call(catConsole.querySelectorAll('[data-cat-view]'));

    var curStatus = catConsole.getAttribute('data-cat-start') || 'all';
    var curView = 'table';
    var lastSort = '';
    try {
      var savedView = localStorage.getItem('dara.catalogView');
      if (savedView === 'grid' || savedView === 'table') curView = savedView;
    } catch (e) {}

    var setView = function (view) {
      curView = view;
      if (catTableView) catTableView.hidden = (view !== 'table');
      if (catGridView) catGridView.hidden = (view !== 'grid');
      viewBtns.forEach(function (b) {
        var act = b.getAttribute('data-cat-view') === view;
        b.classList.toggle('active', act);
        b.setAttribute('aria-pressed', act ? 'true' : 'false');
      });
      try { localStorage.setItem('dara.catalogView', view); } catch (e) {}
    };

    var compareNodes = function (a, b, mode) {
      if (mode === 'stock-asc') return parseFloat(a.dataset.stock) - parseFloat(b.dataset.stock);
      if (mode === 'stock-desc') return parseFloat(b.dataset.stock) - parseFloat(a.dataset.stock);
      if (mode === 'price-asc') return parseFloat(a.dataset.price) - parseFloat(b.dataset.price);
      if (mode === 'price-desc') return parseFloat(b.dataset.price) - parseFloat(a.dataset.price);
      return (a.dataset.name || '').localeCompare(b.dataset.name || '');
    };

    var applyCatalogFilters = function () {
      var q = catSearch ? catSearch.value.trim().toLowerCase() : '';
      var cat = catCatSel ? catCatSel.value : '';
      var sortMode = catSortSel ? catSortSel.value : 'name-asc';
      var needsSort = sortMode !== lastSort;
      lastSort = sortMode;
      if (catClear) catClear.hidden = q === '';

      var matches = function (el) {
        if (q && (el.dataset.search || '').indexOf(q) === -1) return false;
        if (cat && el.dataset.category !== cat) return false;
        if (curStatus === 'low' && el.dataset.low !== '1') return false;
        if (curStatus === 'hidden' && el.dataset.hidden !== '1') return false;
        return true;
      };

      var visibleCount = 0;
      if (catTableBody) {
        var rows = Array.prototype.slice.call(catTableBody.querySelectorAll('[data-cat-item]'));
        if (needsSort) {
          rows.sort(function (a, b) { return compareNodes(a, b, sortMode); });
          var rowFrag = document.createDocumentFragment();
          rows.forEach(function (row) { rowFrag.appendChild(row); });
          catTableBody.appendChild(rowFrag);
        }
        rows.forEach(function (row) {
          var ok = matches(row);
          row.hidden = !ok;
          if (ok) visibleCount++;
        });
      }
      if (catGridView) {
        var cards = Array.prototype.slice.call(catGridView.querySelectorAll('[data-cat-card]'));
        if (needsSort) {
          cards.sort(function (a, b) { return compareNodes(a, b, sortMode); });
          var cardFrag = document.createDocumentFragment();
          cards.forEach(function (card) { cardFrag.appendChild(card); });
          catGridView.appendChild(cardFrag);
        }
        cards.forEach(function (card) {
          card.hidden = !matches(card);
        });
      }

      if (catCountEl) {
        catCountEl.textContent = visibleCount + (visibleCount === 1 ? ' item' : ' items');
      }
      if (catEmptyText && visibleCount === 0) {
        catEmptyText.textContent = curStatus === 'hidden' && !q && !cat
          ? 'No hidden items.'
          : (curStatus === 'low' && !q && !cat ? 'Nothing is low on stock.' : 'No items match.');
      }
      var hasActiveFilter = (q !== '' || cat !== '' || curStatus !== 'all');
      if (catResetBtn) catResetBtn.hidden = !hasActiveFilter;
      if (catNoMatch) catNoMatch.hidden = visibleCount > 0;
      if (catTableView && curView === 'table') catTableView.hidden = visibleCount === 0;
      if (catGridView && curView === 'grid') catGridView.hidden = visibleCount === 0;
    };

    var syncStatusButtons = function () {
      statusBtns.forEach(function (b) {
        var act = b.getAttribute('data-cat-status') === curStatus;
        b.classList.toggle('is-active', act);
        b.setAttribute('aria-pressed', act ? 'true' : 'false');
      });
    };

    var resetAll = function () {
      if (catSearch) catSearch.value = '';
      if (catCatSel) catCatSel.value = '';
      if (catSortSel) catSortSel.value = 'name-asc';
      curStatus = 'all';
      syncStatusButtons();
      applyCatalogFilters();
    };

    statusBtns.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var next = btn.getAttribute('data-cat-status') || 'all';
        curStatus = (curStatus === next && next !== 'all') ? 'all' : next;
        syncStatusButtons();
        applyCatalogFilters();
      });
    });

    syncStatusButtons();

    viewBtns.forEach(function (btn) {
      btn.addEventListener('click', function () {
        setView(btn.getAttribute('data-cat-view') || 'table');
        applyCatalogFilters();
      });
    });

    if (catSearch) catSearch.addEventListener('input', applyCatalogFilters);
    if (catClear) catClear.addEventListener('click', function () { catSearch.value = ''; catSearch.focus(); applyCatalogFilters(); });
    if (catCatSel) catCatSel.addEventListener('change', applyCatalogFilters);
    if (catSortSel) catSortSel.addEventListener('change', applyCatalogFilters);
    if (catResetBtn) catResetBtn.addEventListener('click', resetAll);
    if (catNoMatchReset) catNoMatchReset.addEventListener('click', resetAll);

    setView(curView);
    applyCatalogFilters();
  }

  // ---- Auth forms (password visibility, Caps Lock hint, submit state) ----
  document.querySelectorAll('[data-pass-toggle]').forEach(function (btn) {
    var targetId = btn.getAttribute('data-pass-toggle');
    var input = targetId ? document.getElementById(targetId) : null;
    if (!input) return;
    var showIcon = btn.querySelector('.auth-eye-show');
    var hideIcon = btn.querySelector('.auth-eye-hide');

    btn.addEventListener('click', function () {
      var reveal = input.type === 'password';
      input.type = reveal ? 'text' : 'password';
      btn.setAttribute('aria-pressed', reveal ? 'true' : 'false');
      btn.setAttribute('aria-label', reveal ? 'Hide password' : 'Show password');
      if (showIcon) showIcon.hidden = reveal;
      if (hideIcon) hideIcon.hidden = !reveal;
      input.focus();
    });
  });

  document.querySelectorAll('[data-auth-form]').forEach(function (form) {
    var passInput = form.querySelector('input[type="password"]');
    var capsHint = form.querySelector('[data-capslock-hint]');
    if (passInput && capsHint) {
      var syncCaps = function (e) {
        if (typeof e.getModifierState === 'function') {
          capsHint.hidden = !e.getModifierState('CapsLock');
        }
      };
      passInput.addEventListener('keydown', syncCaps);
      passInput.addEventListener('keyup', syncCaps);
      passInput.addEventListener('blur', function () { capsHint.hidden = true; });
    }

    // Clear invalid ring once the user starts correcting their input.
    form.querySelectorAll('.auth-input-wrap.is-invalid input').forEach(function (inp) {
      inp.addEventListener('input', function () {
        var wrap = inp.closest('.auth-input-wrap');
        if (wrap) wrap.classList.remove('is-invalid');
        inp.removeAttribute('aria-invalid');
      }, { once: true });
    });

    form.addEventListener('submit', function (e) {
      var btn = form.querySelector('[data-submit-btn]');
      if (!btn || btn.disabled) return;
      var label = btn.querySelector('.auth-submit-label');
      var origLabel = label ? label.textContent : '';
      btn.disabled = true;
      btn.classList.add('is-loading');
      if (label) {
        label.textContent = btn.getAttribute('data-loading-label') || 'Signing in…';
      }

      // Login form: submit via fetch and replace the /login.php history entry so
      // pressing Back right after logging in exits to the browser's default/blank page.
      if (form.hasAttribute('data-login-form') && typeof window.fetch === 'function') {
        e.preventDefault();
        fetch(form.getAttribute('action') || window.location.href, {
          method: 'POST',
          body: new FormData(form),
          credentials: 'same-origin',
          headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        })
          .then(function (res) {
            return res.json().catch(function () { return { ok: false, error: 'Sign in failed. Please try again.' }; });
          })
          .then(function (data) {
            if (data && data.ok && data.redirect) {
              window.location.replace(data.redirect);
              return;
            }
            btn.disabled = false;
            btn.classList.remove('is-loading');
            if (label) label.textContent = origLabel;

            var msg = (data && data.error) ? data.error : 'Wrong email or password, or the account is deactivated.';
            var alertBox = document.getElementById('login-error');
            if (!alertBox) {
              alertBox = document.createElement('div');
              alertBox.className = 'auth-alert';
              alertBox.id = 'login-error';
              alertBox.setAttribute('role', 'alert');
              alertBox.setAttribute('aria-live', 'assertive');
              form.parentNode.insertBefore(alertBox, form);
            }
            alertBox.textContent = msg;
            form.querySelectorAll('.auth-input-wrap').forEach(function (w) {
              w.classList.add('is-invalid');
              var inp = w.querySelector('input');
              if (inp) {
                inp.setAttribute('aria-invalid', 'true');
                inp.addEventListener('input', function () {
                  w.classList.remove('is-invalid');
                  inp.removeAttribute('aria-invalid');
                }, { once: true });
              }
            });
          })
          .catch(function () {
            // Fallback to normal form submit on unexpected network/parse error.
            btn.disabled = false;
            btn.classList.remove('is-loading');
            if (label) label.textContent = origLabel;
            form.submit();
          });
      }
    });
  });

  // ---- Sign-up live password strength & confirmation match ---------------
  document.querySelectorAll('[data-signup-form]').forEach(function (form) {
    var pass = form.querySelector('[data-pass-strength]');
    var confirm = form.querySelector('[data-pass-confirm]');
    var strengthWrap = form.querySelector('[data-strength-wrap]');
    var strengthLabel = form.querySelector('[data-strength-label]');
    var matchHint = form.querySelector('[data-match-hint]');

    var scorePassword = function (val) {
      if (!val) return 0;
      if (val.length < 6) return 1;
      var score = 1;
      if (val.length >= 8) score++;
      if (/[A-Z]/.test(val) && /[0-9]/.test(val) || /[^A-Za-z0-9]/.test(val)) score++;
      return Math.min(score, 3);
    };

    var syncMatch = function () {
      if (!pass || !confirm || !matchHint) return;
      var p1 = pass.value;
      var p2 = confirm.value;
      if (!p2) {
        matchHint.hidden = true;
        confirm.setCustomValidity('');
        return;
      }
      var ok = p1 === p2;
      matchHint.hidden = false;
      matchHint.textContent = ok ? 'Passwords match' : 'Passwords do not match';
      matchHint.classList.toggle('is-match', ok);
      matchHint.classList.toggle('is-mismatch', !ok);
      confirm.setCustomValidity(ok ? '' : 'Passwords do not match.');
    };

    if (pass && strengthWrap && strengthLabel) {
      pass.addEventListener('input', function () {
        var lvl = scorePassword(pass.value);
        if (lvl === 0) {
          strengthWrap.hidden = true;
          strengthWrap.removeAttribute('data-level');
        } else {
          strengthWrap.hidden = false;
          strengthWrap.setAttribute('data-level', String(lvl));
          strengthLabel.textContent = lvl === 1 ? 'Weak' : (lvl === 2 ? 'Good' : 'Strong');
        }
        syncMatch();
      });
    }

    if (confirm) {
      confirm.addEventListener('input', syncMatch);
    }
  });

  // ---- Shared pagination bar renderer ------------------------------------
  function buildPageNumbers(cur, total) {
    if (total <= 7) {
      var all = [];
      for (var i = 1; i <= total; i++) all.push(i);
      return all;
    }
    var pages = [1];
    if (cur > 3) pages.push('…');
    var start = Math.max(2, cur - 1);
    var end = Math.min(total - 1, cur + 1);
    for (var j = start; j <= end; j++) pages.push(j);
    if (cur < total - 2) pages.push('…');
    pages.push(total);
    return pages;
  }

  function createPaginationBar(opts) {
    var nav = document.createElement('nav');
    nav.className = 'so-pagination';
    nav.setAttribute('aria-label', 'Table pagination');
    nav.hidden = true;

    var meta = document.createElement('div');
    meta.className = 'so-page-meta';
    var rangeSpan = document.createElement('span');
    meta.appendChild(rangeSpan);

    var sizeSel = null;
    if (opts.allowResize) {
      var sizeWrap = document.createElement('label');
      sizeWrap.className = 'so-page-size';
      sizeWrap.appendChild(document.createTextNode('Rows:'));
      sizeSel = document.createElement('select');
      sizeSel.setAttribute('aria-label', 'Rows per page');
      [10, 12, 25, 50].forEach(function (n) {
        if (n === 10 && opts.pageSize === 12) return;
        if (n === 12 && opts.pageSize !== 12) return;
        var o = document.createElement('option');
        o.value = String(n);
        o.textContent = String(n);
        if (n === opts.pageSize) o.selected = true;
        sizeSel.appendChild(o);
      });
      sizeSel.addEventListener('change', function () {
        opts.onResize(parseInt(sizeSel.value, 10) || opts.pageSize);
      });
      sizeWrap.appendChild(sizeSel);
      meta.appendChild(sizeWrap);
    }

    var controls = document.createElement('div');
    controls.className = 'so-page-controls';

    nav.appendChild(meta);
    nav.appendChild(controls);

    return {
      el: nav,
      render: function (curPage, pageSize, totalItems) {
        var totalPages = Math.max(1, Math.ceil(totalItems / pageSize));
        if (totalItems <= pageSize && (!sizeSel || totalItems <= 10)) {
          nav.hidden = true;
          return;
        }
        nav.hidden = false;
        var from = totalItems === 0 ? 0 : (curPage - 1) * pageSize + 1;
        var to = Math.min(totalItems, curPage * pageSize);
        rangeSpan.innerHTML = 'Showing <strong>' + from + '-' + to + '</strong> of <strong>' + totalItems + '</strong>';

        controls.innerHTML = '';
        if (totalPages <= 1) return;

        var mkBtn = function (label, page, disabled, current, ariaLabel) {
          var b = document.createElement('button');
          b.type = 'button';
          b.className = 'so-page-btn' + (current ? ' is-current' : '');
          b.textContent = label;
          b.disabled = !!disabled;
          if (ariaLabel) b.setAttribute('aria-label', ariaLabel);
          if (current) b.setAttribute('aria-current', 'page');
          b.addEventListener('click', function () {
            if (!disabled && page !== curPage) opts.onPage(page);
          });
          return b;
        };

        controls.appendChild(mkBtn('Prev', curPage - 1, curPage <= 1, false, 'Previous page'));
        buildPageNumbers(curPage, totalPages).forEach(function (item) {
          if (item === '…') {
            var sp = document.createElement('span');
            sp.className = 'so-page-ellipsis';
            sp.textContent = '…';
            sp.setAttribute('aria-hidden', 'true');
            controls.appendChild(sp);
          } else {
            controls.appendChild(mkBtn(String(item), item, false, item === curPage, 'Page ' + item));
          }
        });
        controls.appendChild(mkBtn('Next', curPage + 1, curPage >= totalPages, false, 'Next page'));
      }
    };
  }

  // ---- Sales & Delivery Operations: search, filter & pagination ----------
  document.querySelectorAll('[data-so-table-scope]').forEach(function (scope) {
    var searchInput = scope.querySelector('[data-so-search]');
    var rows = Array.prototype.slice.call(scope.querySelectorAll('tbody tr[data-so-row]'));
    var countEl = scope.querySelector('[data-so-count]');
    var emptyEl = scope.querySelector('[data-so-empty]');
    var tableWrap = scope.querySelector('.table-wrap');
    var payBtns = Array.prototype.slice.call(scope.querySelectorAll('[data-so-pay-filter]'));
    var curPay = scope.getAttribute('data-so-pay-start') || 'all';
    var pageSize = parseInt(scope.getAttribute('data-so-page-size') || '12', 10);
    if (!pageSize || pageSize < 1) pageSize = 12;
    var curPage = 1;
    var allowResize = scope.getAttribute('data-so-page-resize') !== 'false' && pageSize >= 10;

    var pager = null;
    if (tableWrap && rows.length > 0) {
      pager = createPaginationBar({
        pageSize: pageSize,
        allowResize: allowResize,
        onPage: function (p) {
          curPage = p;
          apply(false);
          var rect = tableWrap.getBoundingClientRect();
          if (rect.top < 72) {
            tableWrap.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
        },
        onResize: function (nextSize) {
          pageSize = nextSize;
          curPage = 1;
          apply(false);
        }
      });
      tableWrap.insertAdjacentElement('afterend', pager.el);
    }

    var apply = function (resetPage) {
      if (resetPage) curPage = 1;
      var q = searchInput ? searchInput.value.trim().toLowerCase() : '';
      var matched = [];
      rows.forEach(function (tr) {
        var hay = (tr.getAttribute('data-so-haystack') || tr.textContent || '').toLowerCase();
        var pay = tr.getAttribute('data-so-pay') || '';
        var okQ = !q || hay.indexOf(q) !== -1;
        var okPay = curPay === 'all'
          || (curPay === 'open' && (pay === 'unpaid' || pay === 'partial'))
          || pay === curPay;
        var show = okQ && okPay;
        tr.hidden = !show;
        tr.removeAttribute('data-so-page-hidden');
        if (show) matched.push(tr);
      });

      var total = matched.length;
      var totalPages = Math.max(1, Math.ceil(total / pageSize));
      if (curPage > totalPages) curPage = totalPages;

      var startIdx = (curPage - 1) * pageSize;
      var endIdx = startIdx + pageSize;
      matched.forEach(function (tr, idx) {
        if (idx < startIdx || idx >= endIdx) {
          tr.setAttribute('data-so-page-hidden', '');
        }
      });

      if (countEl) {
        countEl.textContent = total + (total === 1 ? ' record' : ' records');
      }
      if (emptyEl) emptyEl.hidden = total > 0 || rows.length === 0;
      if (tableWrap && rows.length > 0) tableWrap.hidden = total === 0;
      if (pager) pager.render(curPage, pageSize, total);
    };

    if (searchInput) searchInput.addEventListener('input', function () { apply(true); });
    payBtns.forEach(function (btn) {
      btn.addEventListener('click', function () {
        curPay = btn.getAttribute('data-so-pay-filter') || 'all';
        payBtns.forEach(function (b) {
          b.classList.toggle('active', b === btn);
        });
        apply(true);
      });
    });
    if (rows.length) apply(true);
  });

  // ---- Auto-paginate other long tables across staff pages ----------------
  document.querySelectorAll('main table').forEach(function (tbl) {
    if (tbl.closest('[data-so-table-scope]')
        || tbl.classList.contains('filterable-table')
        || tbl.classList.contains('cat-table')
        || tbl.classList.contains('pq-table')
        || tbl.hasAttribute('data-no-paginate')) {
      return;
    }
    var tbody = tbl.tBodies && tbl.tBodies[0];
    if (!tbody) return;
    var rows = Array.prototype.slice.call(tbody.rows).filter(function (tr) {
      return !tr.querySelector('th');
    });
    var pageSize = parseInt(tbl.getAttribute('data-paginate') || '12', 10);
    if (rows.length <= pageSize) return;

    var curPage = 1;
    var anchor = tbl.closest('.table-wrap') || tbl;
    var pager = createPaginationBar({
      pageSize: pageSize,
      allowResize: true,
      onPage: function (p) {
        curPage = p;
        renderPlain();
        var rect = anchor.getBoundingClientRect();
        if (rect.top < 72) anchor.scrollIntoView({ behavior: 'smooth', block: 'start' });
      },
      onResize: function (nextSize) {
        pageSize = nextSize;
        curPage = 1;
        renderPlain();
      }
    });
    anchor.insertAdjacentElement('afterend', pager.el);

    var renderPlain = function () {
      var startIdx = (curPage - 1) * pageSize;
      var endIdx = startIdx + pageSize;
      rows.forEach(function (tr, idx) {
        if (idx < startIdx || idx >= endIdx) {
          tr.setAttribute('data-so-page-hidden', '');
        } else {
          tr.removeAttribute('data-so-page-hidden');
        }
      });
      pager.render(curPage, pageSize, rows.length);
    };
    renderPlain();
  });

  // ---- Sales POS: multi-item cart & live receipt summary -----------------
  var posForm = document.querySelector('[data-pos-form]');
  if (posForm) {
    // New customer: type a name. Already on the list: choose one.
    posForm.querySelectorAll('input[name="customer_kind"][type="radio"]').forEach(function (radio) {
      radio.addEventListener('change', function () {
        posForm.querySelectorAll('[data-pos-kind]').forEach(function (box) {
          var on = box.getAttribute('data-pos-kind') === radio.value;
          box.hidden = !on;
          box.disabled = !on;
        });
      });
    });
    var linesWrap = posForm.querySelector('[data-pos-lines]');
    var addLineBtn = posForm.querySelector('[data-pos-add-line]');
    var amtInp = posForm.querySelector('input[name="amount"]');
    var methSel = posForm.querySelector('select[name="method"]');

    var outBreakdown = document.querySelector('[data-pos-breakdown]');
    var outTotal = document.querySelector('[data-pos-total]');
    var outPaid = document.querySelector('[data-pos-paid]');
    var outBal = document.querySelector('[data-pos-bal]');
    var outMethod = document.querySelector('[data-pos-method]');

    var fmtPhp = function (n) {
      return '₱' + Number(n || 0).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
      });
    };

    var syncPos = function () {
      if (!linesWrap) return;
      var lineEls = Array.prototype.slice.call(linesWrap.querySelectorAll('[data-pos-line]'));
      var total = 0;
      var html = '';

      lineEls.forEach(function (row) {
        var sel = row.querySelector('select[name="items[]"]');
        var qtyEl = row.querySelector('input[name="quantities[]"]');
        var rmBtn = row.querySelector('[data-pos-remove]');
        if (rmBtn) rmBtn.hidden = lineEls.length <= 1;

        var opt = sel ? sel.options[sel.selectedIndex] : null;
        if (!opt || !opt.value) return; // nothing chosen on this line yet
        var name = opt ? (opt.getAttribute('data-name') || opt.textContent) : '-';
        var price = opt ? parseFloat(opt.getAttribute('data-price') || '0') : 0;
        var stock = opt ? parseInt(opt.getAttribute('data-stock') || '0', 10) : 0;
        var qty = Math.max(1, parseInt(qtyEl ? qtyEl.value : '1', 10) || 1);
        if (qtyEl && stock > 0) qtyEl.max = String(stock);

        var sub = Math.round(price * qty * 100) / 100;
        total = Math.round((total + sub) * 100) / 100;
        var safeName = name.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        html += '<div><span>' + qty + ' ' + safeName + '</span><b>' + fmtPhp(sub) + '</b></div>';
      });

      var rawAmt = amtInp ? amtInp.value.trim() : '';
      var paid = rawAmt === '' ? total : Math.max(0, parseFloat(rawAmt) || 0);
      var bal = Math.max(0, Math.round((total - paid) * 100) / 100);

      if (outBreakdown) outBreakdown.innerHTML = html || '<p>No items yet.</p>';
      if (amtInp) amtInp.max = total > 0 ? total.toFixed(2) : '';
      if (outTotal) outTotal.textContent = fmtPhp(total);
      if (outPaid) outPaid.textContent = fmtPhp(paid);
      if (outBal) outBal.textContent = fmtPhp(bal);
      if (outMethod && methSel) {
        outMethod.textContent = methSel.options[methSel.selectedIndex].textContent;
      }
    };

    var bindLine = function (row) {
      var sel = row.querySelector('select[name="items[]"]');
      var qtyEl = row.querySelector('input[name="quantities[]"]');
      var rmBtn = row.querySelector('[data-pos-remove]');
      if (sel) sel.addEventListener('change', syncPos);
      if (qtyEl) qtyEl.addEventListener('input', syncPos);
      if (rmBtn) {
        rmBtn.addEventListener('click', function () {
          if (linesWrap.querySelectorAll('[data-pos-line]').length > 1) {
            row.remove();
            syncPos();
          }
        });
      }
    };

    if (linesWrap) {
      linesWrap.querySelectorAll('[data-pos-line]').forEach(bindLine);
    }
    if (addLineBtn && linesWrap) {
      addLineBtn.addEventListener('click', function () {
        var first = linesWrap.querySelector('[data-pos-line]');
        if (!first) return;
        var clone = first.cloneNode(true);
        var qtyEl = clone.querySelector('input[name="quantities[]"]');
        if (qtyEl) qtyEl.value = '1';
        var sel = clone.querySelector('select[name="items[]"]');
        if (sel) sel.selectedIndex = 0;
        linesWrap.appendChild(clone);
        bindLine(clone);
        syncPos();
        if (sel) sel.focus();
      });
    }

    [amtInp, methSel].forEach(function (el) {
      if (el) {
        el.addEventListener('input', syncPos);
        el.addEventListener('change', syncPos);
      }
    });
    syncPos();
  }

  // ---- Customer Rental Item: live date-aware availability & estimate -----
  document.querySelectorAll('[data-rental-avail-form]').forEach(function (form) {
    var endpoint = form.getAttribute('data-avail-endpoint');
    var itemId = form.getAttribute('data-item-id');
    var baseRate = parseFloat(form.getAttribute('data-rate') || '0');
    var startEl = form.querySelector('input[name="start_date"]');
    var endEl = form.querySelector('input[name="end_date"]');
    var qtyEl = form.querySelector('input[name="quantity"]');
    var statusEl = form.querySelector('[data-avail-status]');
    var maxLabel = form.querySelector('[data-avail-max-label]');
    var submitBtn = form.querySelector('[data-avail-submit]');
    if (!endpoint || !itemId || !startEl || !endEl || !qtyEl || !statusEl) return;

    var lastData = null;
    var reqSeq = 0;

    var fmtPhp = function (n) {
      return '₱' + Number(n || 0).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
      });
    };

    var renderEstimate = function () {
      if (!lastData) return;
      var avail = lastData.available;
      var days = lastData.days;
      var rate = lastData.rate || baseRate;
      var qty = Math.max(1, parseInt(qtyEl.value || '1', 10) || 1);
      var est = Math.round(qty * rate * days * 100) / 100;

      qtyEl.max = String(Math.max(1, avail));
      if (maxLabel) maxLabel.textContent = '(max ' + avail + ' unit' + (avail === 1 ? '' : 's') + ' for selected dates)';
      statusEl.hidden = false;

      if (avail <= 0) {
        statusEl.className = 'so-avail-banner is-warn';
        statusEl.textContent = 'None left for these dates. Try other dates.';
        if (submitBtn) submitBtn.disabled = true;
      } else if (qty > avail) {
        statusEl.className = 'so-avail-banner is-warn';
        statusEl.textContent = 'Only ' + avail + ' left for these dates.';
        if (submitBtn) submitBtn.disabled = true;
      } else {
        statusEl.className = 'so-avail-banner';
        statusEl.innerHTML = '<strong>' + fmtPhp(est) + '</strong> for ' + days + ' day' + (days === 1 ? '' : 's') + ', ' + avail + ' available';
        if (submitBtn) submitBtn.disabled = false;
      }
    };

    var fetchAvail = function () {
      var s = startEl.value;
      var e = endEl.value;
      if (!s || !e) return;
      if (e < s) {
        endEl.min = s;
        statusEl.hidden = false;
        statusEl.className = 'so-avail-banner is-warn';
        statusEl.textContent = 'End date must be on or after the start date.';
        if (submitBtn) submitBtn.disabled = true;
        return;
      }
      endEl.min = s;
      var mySeq = ++reqSeq;
      var url = endpoint + '?item_id=' + encodeURIComponent(itemId)
        + '&start=' + encodeURIComponent(s)
        + '&end=' + encodeURIComponent(e);
      fetch(url, { headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (mySeq !== reqSeq || !data || !data.ok) return;
          lastData = data;
          renderEstimate();
        })
        .catch(function () {});
    };

    startEl.addEventListener('change', fetchAvail);
    endEl.addEventListener('change', fetchAvail);
    qtyEl.addEventListener('input', renderEstimate);
    fetchAvail();
  });
});
