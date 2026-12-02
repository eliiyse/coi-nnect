document.addEventListener("DOMContentLoaded", function () {
  var reduceMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches;

  /* ---------- TOAST SYSTEM ---------- */

  function createToast(type, message) {
    var container = document.getElementById("toastContainer");
    if (!container) {
      container = document.createElement("div");
      container.id = "toastContainer";
      container.style.cssText = "position:fixed;bottom:1.25rem;right:1.25rem;z-index:9999;display:flex;flex-direction:column;gap:.5rem;max-width:360px;pointer-events:none;";
      document.body.appendChild(container);
    }

    var colors = {
      success: { bg: "#198754", icon: "bi-check-circle-fill" },
      danger: { bg: "#dc3545", icon: "bi-x-circle-fill" },
      warning: { bg: "#f0ad4e", icon: "bi-exclamation-triangle-fill" },
      info: { bg: "#0dcaf0", icon: "bi-info-circle-fill" },
    };
    var c = colors[type] || colors.info;

    var toast = document.createElement("div");
    toast.style.cssText = "display:flex;align-items:center;gap:.7rem;background:#fff;border:1px solid rgba(11,31,58,.08);border-left:4px solid " + c.bg + ";border-radius:10px;padding:.8rem 1rem;box-shadow:0 8px 32px rgba(11,31,58,.15);pointer-events:auto;cursor:pointer;opacity:0;transform:translateX(100%);transition:all 300ms cubic-bezier(.4,0,.2,1);font-family:'Libre Franklin',sans-serif;";
    toast.innerHTML = '<i class="bi ' + c.icon + '" style="font-size:1.1rem;color:' + c.bg + ';flex-shrink:0;"></i>' +
      '<span style="font-size:.82rem;font-weight:600;color:#0e1a2e;line-height:1.35;flex:1;">' + message + "</span>" +
      '<i class="bi bi-x" style="font-size:.8rem;color:#7a8699;flex-shrink:0;"></i>';

    container.appendChild(toast);

    requestAnimationFrame(function () {
      requestAnimationFrame(function () {
        toast.style.opacity = "1";
        toast.style.transform = "translateX(0)";
      });
    });

    var removed = false;
    function remove() {
      if (removed) return;
      removed = true;
      toast.style.opacity = "0";
      toast.style.transform = "translateX(100%)";
      setTimeout(function () { toast.remove(); }, 300);
    }

    toast.addEventListener("click", remove);
    setTimeout(remove, 4000);
  }

  document.querySelectorAll(".alert-auto").forEach(function (a) {
    var type = "info";
    a.classList.forEach(function (cls) {
      if (["alert-success", "alert-danger", "alert-warning", "alert-info"].includes(cls)) {
        type = cls.replace("alert-", "");
      }
    });
    var msg = a.textContent.replace("×", "").replace("×", "").trim();
    if (msg) createToast(type, msg);
    a.remove();
  });

  window.showToast = createToast;

  /* ---------- SIDEBAR (collapsible sections) ---------- */

  var toggle = document.getElementById("sidebarToggle");
  var backdrop = document.getElementById("sidebarBackdrop");
  var sidebar = document.getElementById("appSidebar");

  function closeMobile() {
    document.body.classList.remove("sb-open");
    if (toggle) toggle.setAttribute("aria-expanded", "false");
  }
  function openMobile() {
    document.body.classList.add("sb-open");
    if (toggle) toggle.setAttribute("aria-expanded", "true");
  }

  if (toggle) {
    toggle.setAttribute("aria-expanded", "false");
    toggle.addEventListener("click", function () {
      if (document.body.classList.contains("sb-open")) closeMobile();
      else openMobile();
    });
  }
  if (backdrop) backdrop.addEventListener("click", closeMobile);
  document.addEventListener("keydown", function (e) { if (e.key === "Escape") closeMobile(); });
  window.addEventListener("resize", function () { if (window.innerWidth >= 992) closeMobile(); });

  var STORAGE_KEY = "sbOpenSections";
  function getSaved() {
    try { return JSON.parse(localStorage.getItem(STORAGE_KEY) || "[]"); }
    catch (e) { return []; }
  }
  function save(list) {
    try { localStorage.setItem(STORAGE_KEY, JSON.stringify(list)); }
    catch (e) {}
  }

  document.querySelectorAll(".sb-section").forEach(function (sec) {
    var id = sec.dataset.sec;
    var btn = sec.querySelector(".sb-section-toggle");
    if (btn) {
      btn.addEventListener("click", function () {
        sec.classList.toggle("open");
        var saved = getSaved();
        var idx = saved.indexOf(id);
        if (sec.classList.contains("open")) {
          if (idx === -1) saved.push(id);
        } else {
          if (idx !== -1) saved.splice(idx, 1);
        }
        save(saved);
      });
    }
  });

  var saved = getSaved();
  if (saved.length > 0) {
    document.querySelectorAll(".sb-section").forEach(function (sec) {
      if (saved.includes(sec.dataset.sec)) sec.classList.add("open");
    });
  }

  /* ---------- TOPBAR SCROLL SHADOW ---------- */

  var topbar = document.querySelector(".content-topbar");
  if (topbar) {
    var ticking = false;
    var onScroll = function () {
      topbar.classList.toggle("is-scrolled", window.scrollY > 4);
      ticking = false;
    };
    window.addEventListener("scroll", function () {
      if (!ticking) { ticking = true; requestAnimationFrame(onScroll); }
    }, { passive: true });
    onScroll();
  }

  /* ---------- SCAN SOUNDS ---------- */

  function beep(freq, duration, volume) {
    try {
      var ctx = new (window.AudioContext || window.webkitAudioContext)();
      var osc = ctx.createOscillator();
      var gain = ctx.createGain();
      osc.type = "sine";
      osc.frequency.value = freq;
      gain.gain.value = volume || 0.12;
      osc.connect(gain);
      gain.connect(ctx.destination);
      var now = ctx.currentTime;
      osc.start(now);
      gain.gain.setValueAtTime(gain.gain.value, now);
      gain.gain.exponentialRampToValueAtTime(0.001, now + (duration || 0.12));
      osc.stop(now + (duration || 0.12) + 0.02);
      setTimeout(function () { ctx.close(); }, (duration || 0.12) * 1000 + 100);
    } catch (err) {}
  }
  window.scanSoundSuccess = function () { beep(880, 0.12); setTimeout(function () { beep(1175, 0.10); }, 130); };
  window.scanSoundWarning = function () { beep(440, 0.18, 0.10); };
  window.scanSoundError = function () { beep(220, 0.25, 0.10); };

  /* ---------- SWIPE GESTURES ---------- */

  var tStartX = null, tStartY = null;
  document.addEventListener("touchstart", function (e) {
    if (e.touches.length !== 1) { tStartX = null; return; }
    tStartX = e.touches[0].clientX;
    tStartY = e.touches[0].clientY;
  }, { passive: true });
  document.addEventListener("touchend", function (e) {
    if (tStartX === null || window.innerWidth >= 992) { tStartX = null; return; }
    var dx = e.changedTouches[0].clientX - tStartX;
    var dy = e.changedTouches[0].clientY - tStartY;
    var startX = tStartX;
    tStartX = null;
    if (Math.abs(dx) < 60 || Math.abs(dx) < Math.abs(dy) * 1.5) return;
    if (dx > 0 && startX < 44) openMobile();
    else if (dx < 0) closeMobile();
  }, { passive: true });

  /* ---------- STAT COUNTERS ---------- */

  function animateCount(el) {
    var raw = el.textContent.trim();
    var m = raw.match(/^([\d,\.]+)(.*)$/);
    if (!m) return;
    var target = parseFloat(m[1].replace(/,/g, ""));
    if (isNaN(target)) return;
    var suffix = m[2];
    var decimals = (m[1].split(".")[1] || "").length;
    var start = null, dur = 950;
    function frame(now) {
      if (start === null) start = now;
      var p = Math.min((now - start) / dur, 1);
      var eased = 1 - Math.pow(1 - p, 3);
      var val = target * eased;
      el.textContent = val.toLocaleString(undefined, {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals
      }) + suffix;
      if (p < 1) requestAnimationFrame(frame);
    }
    requestAnimationFrame(frame);
  }
  if (!reduceMotion) {
    document.querySelectorAll(".stat-value").forEach(function (el) { animateCount(el); });
  }

  /* ---------- CONFIRM MODAL ---------- */

  var pendingForm = null;
  var modalEl = document.getElementById("confirmModal");
  if (modalEl) {
    var modal = new bootstrap.Modal(modalEl);
    document.querySelectorAll("form[data-confirm]").forEach(function (f) {
      f.addEventListener("submit", function (e) {
        if (f.dataset.confirmed) return;
        e.preventDefault();
        pendingForm = f;
        document.getElementById("confirmModalMsg").textContent =
          f.dataset.confirm || "Are you sure you want to continue?";
        document.getElementById("confirmModalYes").textContent =
          f.dataset.confirmBtn || "Yes, continue";
        modal.show();
      });
    });
    document.getElementById("confirmModalYes").addEventListener("click", function () {
      modal.hide();
      if (pendingForm) { pendingForm.dataset.confirmed = "1"; pendingForm.submit(); }
    });
  }

  /* ---------- IMPORT MODAL AUTO-OPEN ---------- */

  if (new URLSearchParams(location.search).has("import")) {
    var m = document.getElementById("importModal");
    if (m) new bootstrap.Modal(m).show();
  }

  /* ---------- TOOLTIPS ---------- */

  document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) {
    new bootstrap.Tooltip(el);
  });

  /* ---------- KEYBOARD SHORTCUTS ---------- */

  document.addEventListener("keydown", function (e) {
    var tag = (e.target.tagName || "").toLowerCase();
    if (tag === "input" || tag === "textarea" || tag === "select" || e.target.isContentEditable) return;
    if (e.ctrlKey || e.altKey || e.metaKey) return;
    if (e.key === "/") {
      var search = document.querySelector('input[name="q"], input[name="search"]');
      if (search) { e.preventDefault(); search.focus(); search.select(); }
    }
  });
});