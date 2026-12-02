  </main>
  <footer class="app-footer no-print">
    <span><strong>COI-Nnect</strong> &middot; <?= e(setting('org_name')) ?> &mdash; <?= e(setting('college')) ?></span>
    <span class="ms-auto text-muted small">Signed in as <?= e(full_name($user ?? null)) ?></span>
  </footer>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script src="<?= u('assets/js/script.js') ?>?v=15"></script>
<?php if (!empty($GLOBALS['_charts'])): ?>
<script>
if (window.Chart) { Chart.defaults.font.family = "'Libre Franklin', sans-serif"; Chart.defaults.color = '#5b6b84'; }
<?php foreach ($GLOBALS['_charts'] as [$id, $cfg]): ?>
new Chart(document.getElementById('<?= e($id) ?>'), <?= json_encode($cfg) ?>);
<?php endforeach; ?>
</script>
<?php endif; ?>

<script>
(function () {
  var activeOverlay = null;
  var movedContent = null;
  var originalModal = null;
  var originalParent = null;

  function closeOverlay() {
    if (!activeOverlay) return;
    if (movedContent && originalParent) {
      originalParent.appendChild(movedContent);
    }
    activeOverlay.remove();
    activeOverlay = null;
    movedContent = null;
    originalModal = null;
    originalParent = null;
    document.body.style.overflow = '';
  }

  function openOverlay(trigger) {
    var targetSel = trigger.getAttribute('data-bs-target') || trigger.getAttribute('href');
    if (!targetSel || !targetSel.startsWith('#')) return;
    var modalEl = document.querySelector(targetSel);
    if (!modalEl) return;
    var content = modalEl.querySelector('.modal-content');
    if (!content) return;

    closeOverlay();

    originalModal = modalEl;
    movedContent = content;
    originalParent = content.parentNode;

    var isLarge = modalEl.querySelector('.modal-lg') || content.offsetWidth > 600;
    var isSmall = modalEl.querySelector('.modal-sm');

    var overlay = document.createElement('div');
    overlay.className = 'cov-overlay';

    var panel = document.createElement('div');
    panel.className = 'cov-panel';
    panel.style.maxWidth = isLarge ? '800px' : (isSmall ? '380px' : '520px');

    panel.appendChild(content);
    overlay.appendChild(panel);
    document.body.appendChild(overlay);
    document.body.style.overflow = 'hidden';
    activeOverlay = overlay;

    var evt = new CustomEvent('show.bs.modal', { bubbles: true, cancelable: true });
    try {
      Object.defineProperty(evt, 'relatedTarget', { value: trigger, configurable: true });
    } catch (err) {}
    modalEl.dispatchEvent(evt);

    overlay.querySelectorAll('[data-bs-dismiss="modal"], .btn-close').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        closeOverlay();
      });
    });

    overlay.addEventListener('click', function (e) {
      if (e.target === overlay) closeOverlay();
    });

    var firstInput = panel.querySelector('input:not([type=hidden]), select, textarea');
    if (firstInput) setTimeout(function () { firstInput.focus(); }, 100);
  }

  function openOverlayDirect(modalEl) {
    if (!modalEl) return;
    var content = modalEl.querySelector('.modal-content');
    if (!content) return;

    closeOverlay();

    originalModal = modalEl;
    movedContent = content;
    originalParent = content.parentNode;

    var overlay = document.createElement('div');
    overlay.className = 'cov-overlay';
    var panel = document.createElement('div');
    panel.className = 'cov-panel';
    panel.style.maxWidth = '520px';
    panel.appendChild(content);
    overlay.appendChild(panel);
    document.body.appendChild(overlay);
    document.body.style.overflow = 'hidden';
    activeOverlay = overlay;

    overlay.querySelectorAll('[data-bs-dismiss="modal"], .btn-close').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        closeOverlay();
      });
    });

    overlay.addEventListener('click', function (e) {
      if (e.target === overlay) closeOverlay();
    });
  }

  document.addEventListener('click', function (e) {
    var trigger = e.target.closest('[data-bs-toggle="modal"]');
    if (trigger) {
      e.preventDefault();
      e.stopPropagation();
      openOverlay(trigger);
    }
  }, true);

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && activeOverlay) closeOverlay();
  });

  window.closeCustomOverlay = closeOverlay;
  window.openCustomOverlay = openOverlayDirect;

  if (window.bootstrap && bootstrap.Modal) {
    bootstrap.Modal.prototype.show = function () {
      openOverlayDirect(this._element);
    };
    bootstrap.Modal.prototype.hide = function () {
      closeOverlay();
    };
  }
})();
</script>

<script>
(function () {
  var pendingForm = null;

  function showConfirm(msg, btnText, form) {
    pendingForm = form;
    var overlay = document.createElement('div');
    overlay.className = 'cov-overlay';
    overlay.innerHTML =
      '<div class="cov-panel" style="max-width:380px;">' +
      '<div class="cov-header"><i class="bi bi-exclamation-triangle me-2"></i>Please confirm<button type="button" id="covClose">&times;</button></div>' +
      '<div class="cov-body" style="font-size:.85rem;color:#0e1a2e;">' + msg + '</div>' +
      '<div class="cov-footer">' +
      '<button type="button" class="btn btn-light btn-sm" id="covCancel">Cancel</button>' +
      '<button type="button" class="btn btn-orange btn-sm" id="covYes">' + (btnText || 'Yes, continue') + '</button>' +
      '</div></div>';

    document.body.appendChild(overlay);
    document.body.style.overflow = 'hidden';

    overlay.querySelector('#covClose').addEventListener('click', function () {
      overlay.remove();
      document.body.style.overflow = '';
      pendingForm = null;
    });
    overlay.querySelector('#covCancel').addEventListener('click', function () {
      overlay.remove();
      document.body.style.overflow = '';
      pendingForm = null;
    });
    overlay.querySelector('#covYes').addEventListener('click', function () {
      overlay.remove();
      document.body.style.overflow = '';
      if (pendingForm) {
        pendingForm.dataset.confirmed = '1';
        pendingForm.submit();
      }
      pendingForm = null;
    });
    overlay.addEventListener('click', function (e) {
      if (e.target === overlay) {
        overlay.remove();
        document.body.style.overflow = '';
        pendingForm = null;
      }
    });
    overlay.querySelector('#covYes').focus();
  }

  document.querySelectorAll('form[data-confirm]').forEach(function (f) {
    f.addEventListener('submit', function (e) {
      if (f.dataset.confirmed) return;
      e.preventDefault();
      showConfirm(f.dataset.confirm || 'Are you sure you want to continue?', f.dataset.confirmBtn, f);
    });
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && document.querySelector('.cov-overlay .cov-footer #covYes')) {
      e.preventDefault();
      document.querySelector('.cov-overlay .cov-footer #covYes').click();
    }
  });
})();
</script>

</body>
</html>