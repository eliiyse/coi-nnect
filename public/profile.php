<?php
require_once __DIR__ . '/../src/auth.php';
require_login();
require_once __DIR__ . '/../src/upgrade.php';
ensure_profile_photo_schema();
$user = current_user();
$errors = [];
$uploadDir = __DIR__ . '/assets/uploads/profile/';
if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $oldFile = basename((string)($user['profile_photo'] ?? ''));
    if ($action === 'remove') {
        db()->prepare('UPDATE users SET profile_photo = NULL WHERE id = ?')->execute([(int)$user['id']]);
        if ($oldFile !== '' && is_file($uploadDir . $oldFile)) @unlink($uploadDir . $oldFile);
        log_activity('Removed profile photo', 'Profile', (int)$user['id'], $user['username'] . ' removed their profile photo.');
        flash('success', 'Your profile picture was removed.');
        redirect(u('profile.php'));
    }
    if ($action === 'upload') {
        $file = $_FILES['profile_photo'] ?? null;
        $maxBytes = 3 * 1024 * 1024;
        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) $errors[] = 'Choose a JPG, PNG, or WEBP image to upload.';
        elseif ((int)$file['size'] > $maxBytes) $errors[] = 'The image must be 3 MB or smaller.';
        else {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($file['tmp_name']);
            $dimensions = @getimagesize($file['tmp_name']);
            if (!isset($allowed[$mime]) || !$dimensions) $errors[] = 'That file is not a valid supported image.';
            else {
                $newFile = bin2hex(random_bytes(20)) . '.' . $allowed[$mime];
                if (!move_uploaded_file($file['tmp_name'], $uploadDir . $newFile)) $errors[] = 'The image could not be saved. Please try again.';
                else {
                    db()->prepare('UPDATE users SET profile_photo = ? WHERE id = ?')->execute([$newFile, (int)$user['id']]);
                    if ($oldFile !== '' && $oldFile !== $newFile && is_file($uploadDir . $oldFile)) @unlink($uploadDir . $oldFile);
                    log_activity('Updated profile photo', 'Profile', (int)$user['id'], $user['username'] . ' updated their profile photo.');
                    flash('success', 'Your profile picture was updated.');
                    redirect(u('profile.php'));
                }
            }
        }
    }
}
$user = current_user();
$avatarUrl = user_avatar_url($user);
$page_title = 'Profile Settings';
require_once __DIR__ . '/../src/header.php';
?>
<div class="pf">
  <section class="pf-hero">
    <div class="pf-avatar" id="profilePreviewFrame">
      <div class="pf-avatar-fallback pf-live-initials" id="profilePreviewPlaceholder"<?= $avatarUrl ? ' style="display:none"' : '' ?>><span><?= e(user_initials($user)) ?></span></div>
      <img id="profilePreviewImage" class="pf-avatar-img pf-live-img" src="<?= $avatarUrl ? e($avatarUrl) : '' ?>" alt="Profile picture preview"<?= $avatarUrl ? '' : ' style="display:none"' ?>>
      <label class="pf-avatar-edit" for="profilePhoto" title="Choose a new picture"><i class="bi bi-camera-fill"></i><span class="visually-hidden">Choose a new picture</span></label>
    </div>
    <div class="pf-hero-copy">
      <h2><?= e(full_name($user)) ?></h2>
      <div class="pf-hero-meta">
        <span class="pf-role"><?= e($user['role_label']) ?></span>
        <span class="pf-hero-item"><i class="bi bi-person"></i><?= e($user['username']) ?></span>
        <?php if (!empty($user['email'])): ?><span class="pf-hero-item"><i class="bi bi-envelope"></i><?= e($user['email']) ?></span><?php endif; ?>
      </div>
    </div>
  </section>
  <?php render_flashes(); ?>
  <?php if ($errors): ?><div class="alert alert-danger pf-alert"><i class="bi bi-exclamation-circle me-2"></i><span><?php foreach ($errors as $error): ?><span class="d-block"><?= e($error) ?></span><?php endforeach; ?></span></div><?php endif; ?>
  <div class="pf-grid">
    <section class="pf-card pf-photo">
      <header class="pf-card-head">
        <h3>Profile picture</h3>
        <p>Use a clear square image. It is cropped into a circle automatically.</p>
      </header>
      <form method="post" enctype="multipart/form-data" id="profileUploadForm" class="pf-photo-body">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="upload">
        <input type="file" id="profilePhoto" name="profile_photo" accept="image/jpeg,image/png,image/webp" hidden>
        <div class="pf-photo-main">
          <label class="pf-dropzone" id="profileDropzone" for="profilePhoto">
            <span class="pf-dropzone-icon"><i class="bi bi-cloud-arrow-up"></i></span>
            <strong>Choose a new profile picture</strong>
            <span>Drag and drop an image here, or <b>browse your files</b></span>
            <span class="pf-dropzone-meta">JPG, PNG, WEBP &middot; Up to 3 MB</span>
          </label>
          <div class="pf-feedback" id="profileFileFeedback" aria-live="polite"><i class="bi bi-info-circle"></i><span>Select an image to preview it before uploading.</span></div>
          <div class="pf-actions">
            <button class="btn btn-orange pf-save" id="profileSaveButton" type="submit" disabled><i class="bi bi-check2-circle me-1"></i>Save profile picture</button>
            <?php if ($avatarUrl): ?><button class="btn btn-light pf-remove" type="button" id="profileRemoveButton"><i class="bi bi-trash3 me-1"></i>Remove current picture</button><?php endif; ?>
          </div>
        </div>
        <div class="pf-appear">
          <h4>How it appears</h4>
          <div class="pf-appear-item">
            <span class="pf-appear-label">Top bar</span>
            <div class="pf-mini-chip">
              <span class="pf-mini-avatar"><span class="pf-live-initials"<?= $avatarUrl ? ' style="display:none"' : '' ?>><?= e(user_initials($user)) ?></span><img class="pf-live-img" src="<?= $avatarUrl ? e($avatarUrl) : '' ?>" alt=""<?= $avatarUrl ? '' : ' style="display:none"' ?>></span>
              <span class="pf-mini-text"><strong><?= e(full_name($user)) ?></strong><em><?= e($user['role_label']) ?></em></span>
            </div>
          </div>
          <div class="pf-appear-item">
            <span class="pf-appear-label">Profile menu</span>
            <div class="pf-mini-menu">
              <span class="pf-mini-avatar pf-mini-avatar-lg"><span class="pf-live-initials"<?= $avatarUrl ? ' style="display:none"' : '' ?>><?= e(user_initials($user)) ?></span><img class="pf-live-img" src="<?= $avatarUrl ? e($avatarUrl) : '' ?>" alt=""<?= $avatarUrl ? '' : ' style="display:none"' ?>></span>
              <span class="pf-mini-text"><strong><?= e(full_name($user)) ?></strong><em><?= e($user['username']) ?></em></span>
            </div>
          </div>
        </div>
      </form>
      <?php if ($avatarUrl): ?>
      <form method="post" id="profileRemoveForm" class="d-none">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="remove">
      </form>
      <?php endif; ?>
    </section>
    <aside class="pf-card pf-account">
      <header class="pf-card-head">
        <h3>Account information</h3>
        <p>The details tied to your COI-Nnect account.</p>
      </header>
      <div class="pf-fields">
        <div class="pf-field"><span class="pf-field-icon"><i class="bi bi-person-vcard"></i></span><div><span class="pf-field-label">Full name</span><strong><?= e(full_name($user)) ?></strong></div></div>
        <div class="pf-field"><span class="pf-field-icon"><i class="bi bi-at"></i></span><div><span class="pf-field-label">Username</span><strong><?= e($user['username']) ?></strong></div></div>
        <div class="pf-field"><span class="pf-field-icon"><i class="bi bi-envelope"></i></span><div><span class="pf-field-label">Email address</span><strong><?= e($user['email'] ?: 'Not provided') ?></strong></div></div>
        <div class="pf-field"><span class="pf-field-icon"><i class="bi bi-shield-lock"></i></span><div><span class="pf-field-label">Account role</span><strong class="pf-field-role"><?= e($user['role_label']) ?></strong></div></div>
      </div>
      <div class="pf-secure">
        <span class="pf-secure-icon"><i class="bi bi-shield-check"></i></span>
        <div class="pf-secure-copy"><strong>Keep your account secure</strong><p>Use a unique password and update it regularly.</p></div>
        <a class="btn btn-outline-navy pf-secure-btn" href="<?= u('change_password.php') ?>"><i class="bi bi-key me-1"></i>Manage password</a>
      </div>
    </aside>
  </div>
</div>
<script>
(function () {
  var input = document.getElementById('profilePhoto');
  var dropzone = document.getElementById('profileDropzone');
  var liveImages = document.querySelectorAll('.pf-live-img');
  var liveInitials = document.querySelectorAll('.pf-live-initials');
  var feedback = document.getElementById('profileFileFeedback');
  var save = document.getElementById('profileSaveButton');
  var removeButton = document.getElementById('profileRemoveButton');
  var removeForm = document.getElementById('profileRemoveForm');
  var maxBytes = 3 * 1024 * 1024;
  var allowed = ['image/jpeg', 'image/png', 'image/webp'];
  function setFeedback(message, type) {
    feedback.className = 'pf-feedback' + (type ? ' is-' + type : '');
    feedback.querySelector('span').textContent = message;
    feedback.querySelector('i').className = type === 'error' ? 'bi bi-exclamation-circle' : type === 'success' ? 'bi bi-check-circle' : 'bi bi-info-circle';
  }
  function handleFile(file) {
    if (!file) return;
    if (allowed.indexOf(file.type) === -1) { input.value = ''; save.disabled = true; setFeedback('Please choose a JPG, PNG, or WEBP image.', 'error'); return; }
    if (file.size > maxBytes) { input.value = ''; save.disabled = true; setFeedback('This image is larger than 3 MB. Please choose a smaller file.', 'error'); return; }
    var reader = new FileReader();
    reader.onload = function (event) {
      liveImages.forEach(function (img) { img.src = event.target.result; img.style.display = 'block'; });
      liveInitials.forEach(function (el) { el.style.display = 'none'; });
      save.disabled = false;
      dropzone.classList.add('has-file');
      setFeedback(file.name + ' is ready to upload.', 'success');
    };
    reader.readAsDataURL(file);
  }
  input.addEventListener('change', function () { handleFile(input.files[0]); });
  ['dragenter', 'dragover'].forEach(function (eventName) { dropzone.addEventListener(eventName, function (event) { event.preventDefault(); dropzone.classList.add('is-dragging'); }); });
  ['dragleave', 'drop'].forEach(function (eventName) { dropzone.addEventListener(eventName, function (event) { event.preventDefault(); dropzone.classList.remove('is-dragging'); }); });
  dropzone.addEventListener('drop', function (event) { if (event.dataTransfer.files.length) { input.files = event.dataTransfer.files; handleFile(event.dataTransfer.files[0]); } });
  if (removeButton && removeForm) removeButton.addEventListener('click', function () { if (window.confirm('Remove your current profile picture?')) removeForm.submit(); });
  document.getElementById('profileUploadForm').addEventListener('submit', function (event) { if (!input.files.length) { event.preventDefault(); setFeedback('Choose an image and preview it before saving.', 'error'); } });
})();
</script>
<?php require_once __DIR__ . '/../src/footer.php'; ?>