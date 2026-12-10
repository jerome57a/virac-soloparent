<?php
/**
 * Eligibility Checker, Part 2: take a photo of (or upload) a PhilSys ID or Driver's License. The system reads and checks it
 * (ValidIdVerificationService) and fills the form with what it read. On a server without Tesseract the Solo Parent's phone reads
 * the photo first (Tesseract.js, public/js/valid-id.js) and the server checks that text the same way.
 *
 * @var array $draft
 * @var array $errors          'valid_id' for a missing choice, consent or file
 * @var bool  $canTypeManually after 3 failed tries, or when neither this server nor the phone can read IDs
 * @var bool  $readerMissing   Tesseract is not available on this server: the phone reads the ID
 */
require_once APP_ROOT . '/includes/icons.php';
$id = $draft['validId'] ?? ApplicationIntakeService::freshValidId();
$status = $id['status'] ?? null;
$result = $id['result'] ?? null;
$fields = $result['fields'] ?? [];
$tries = (int) ($id['tries'] ?? 0);
$max = ValidIdVerificationService::MAX_TRIES;
$review = !empty($draft['introReview']);
$type = $id['type'] ?: 'philsys';
$icon = [
    'camera' => '<svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3z"/><circle cx="12" cy="13" r="3"/></svg>',
    'upload' => '<svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m17 8-5-5-5 5"/><path d="M12 3v12"/></svg>',
];
$officePhone = setting('office_phone');
$fmt = fn(?string $d) => $d ? date('F j, Y', strtotime($d)) : '—';
?>
<form method="post" id="application-step-form" class="intake-step intake-valid-id" enctype="multipart/form-data" data-valid-id-form<?php if ($readerMissing): ?> data-phone-reader="<?= e(public_asset('ocr/tesseract/tesseract.min.js')) ?>" data-phone-reader-base="<?= e(rtrim(base_url('public/ocr/tesseract'), '/')) ?>" data-account-name="<?= e((string) ($draft['accountName'] ?? '')) ?>"<?php endif; ?>>
  <?= csrf_field() ?>
  <input type="hidden" name="wizard_step" value="valid_id">

  <header class="intake-head">
    <span class="intake-head-icon" aria-hidden="true"><?= ui_icon('id-card', 24) ?></span>
    <div>
      <h2 class="intake-title" data-i18n>Verify your valid ID</h2>
      <p class="intake-lead" data-i18n>Take a photo of the front of your ID, or upload one. The system reads it, checks it, and fills in your name and birthdate for you.</p>
    </div>
  </header>

  <?php if ($status === 'verified' && $review): ?>
    <?php require __DIR__ . '/valid-id-result.php'; ?>
    <div class="form-nav-buttons">
      <button type="submit" name="action" value="id_again" formnovalidate class="btn-outline" data-i18n>Use a different ID</button>
      <button type="submit" name="action" value="intro_continue" class="btn-navy"><span data-i18n>Continue</span><svg class="nav-arrow" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
    </div>

  <?php elseif ($status === 'manual' && $review): ?>
    <section class="intake-result is-warn" role="status">
      <span class="intake-result-icon" aria-hidden="true"><?= ui_icon('info', 26) ?></span>
      <div><h3 data-i18n>You are typing your details</h3><p data-i18n>Your ID was not verified by the system. MSWDO will check your ID at your interview.</p></div>
    </section>
    <div class="form-nav-buttons">
      <?php if (!$readerMissing): ?><button type="submit" name="action" value="id_again" formnovalidate class="btn-outline" data-i18n>Try verifying my ID again</button><?php endif; ?>
      <button type="submit" name="action" value="intro_continue" class="btn-navy"><span data-i18n>Continue</span><svg class="nav-arrow" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
    </div>

  <?php elseif ($status === 'stopped'): ?>
    <section class="intake-result is-stop" role="alert">
      <span class="intake-result-icon" aria-hidden="true"><?= ui_icon('triangle-alert', 26) ?></span>
      <div>
        <h3 data-i18n>We cannot continue with this ID</h3>
        <p data-i18n><?= e((string) $result['reason']) ?></p>
        <p class="intake-small" data-i18n>Call MSWDO<?= $officePhone ? ' at ' . e($officePhone) : '' ?> or visit the office. After MSWDO corrects your account, you can try again.</p>
      </div>
    </section>
    <?php if (!empty($result['checks'])): ?><details class="intake-checks-toggle"><summary data-i18n>What the system checked</summary><?php $checks = $result['checks']; require __DIR__ . '/valid-id-checks.php'; ?></details><?php endif; ?>
    <div class="form-nav-buttons">
      <button type="submit" name="action" value="id_again" formnovalidate class="btn-outline" data-i18n>Try again</button>
    </div>

  <?php else: ?>
    <?php if (!empty($errors['valid_id'])): ?><div class="step-alert" role="alert" data-i18n><?= e($errors['valid_id']) ?></div><?php endif; ?>
    <?php if ($status === 'not_verified' && $result): ?>
      <section class="intake-result is-retry" role="alert">
        <span class="intake-result-icon" aria-hidden="true"><?= ui_icon('rotate-cw', 24) ?></span>
        <div>
          <h3 data-i18n>Your ID could not be verified</h3>
          <p data-i18n><?= e((string) $result['reason']) ?></p>
          <p class="intake-small" data-i18n><?= $tries >= $max ? $tries . ' failed tries. Try another photo, or type your details instead.' : 'Try ' . ($tries + 1) . ' of ' . $max . '.' ?></p>
        </div>
      </section>
      <?php if (!empty($result['checks'])): ?><details class="intake-checks-toggle"><summary data-i18n>What the system checked</summary><?php $checks = $result['checks']; require __DIR__ . '/valid-id-checks.php'; ?></details><?php endif; ?>
    <?php endif; ?>

    <fieldset class="intake-card">
      <legend class="intake-question-title"><span class="intake-q-no" aria-hidden="true">1</span><span data-i18n>Which ID will you use?</span></legend>
      <div class="intake-id-types">
        <?php foreach (ValidIdVerificationService::TYPES as $key => $label): ?>
          <label class="intake-id-type">
            <input type="radio" name="id_type" value="<?= e($key) ?>" <?= $type === $key ? 'checked' : '' ?> required>
            <span class="intake-id-type-box">
              <span class="intake-id-card intake-id-card--<?= e($key) ?>" aria-hidden="true"><span></span><span></span><span></span></span>
              <b data-i18n><?= e($label) ?></b>
              <small data-i18n><?= $key === 'philsys' ? 'The national ID card (PhilID)' : 'LTO professional or non-professional license' ?></small>
            </span>
          </label>
        <?php endforeach; ?>
      </div>
    </fieldset>

    <fieldset class="intake-card">
      <legend class="intake-question-title"><span class="intake-q-no" aria-hidden="true">2</span><span data-i18n>Photo of the front of your ID</span></legend>
      <div class="intake-photo">
        <div class="intake-photo-frame" data-id-preview>
          <img alt="" hidden data-id-preview-img>
          <div class="intake-photo-empty" data-id-preview-empty>
            <span class="intake-photo-guide" aria-hidden="true"></span>
            <span data-i18n>Place the whole front of your ID inside the frame</span>
          </div>
        </div>
        <div class="intake-photo-actions">
          <label class="btn-navy intake-photo-btn">
            <?= $icon['camera'] ?><span data-i18n>Take a photo</span>
            <input type="file" name="valid_id_camera" accept="image/*" capture="environment" class="intake-file" data-id-file>
          </label>
          <label class="btn-outline intake-photo-btn">
            <?= $icon['upload'] ?><span data-i18n>Upload a photo</span>
            <input type="file" name="valid_id_upload" accept=".jpg,.jpeg,.jfif,.png,.webp,image/jpeg,image/png,image/webp" class="intake-file" data-id-file>
          </label>
          <span class="intake-small" data-id-file-name data-i18n>JPG or PNG.</span>
        </div>
        <ul class="intake-tips">
          <li data-i18n>Lay the ID flat on a dark table.</li>
          <li data-i18n>Use good light. Avoid glare and shadows on the ID.</li>
          <li data-i18n>Hold the phone steady until the text is sharp.</li>
          <li data-i18n>The whole front must show, with all four corners.</li>
        </ul>
      </div>
    </fieldset>

    <label class="intake-consent">
      <input type="checkbox" name="id_consent" value="1" <?= !empty($id['consent']) ? 'checked' : '' ?> required>
      <span data-i18n>I agree that MSWDO stores this ID photo with my application (Data Privacy Act, RA 10173). It is only seen by MSWDO staff.</span>
    </label>

    <div class="form-nav-buttons">
      <button type="submit" name="goto_intro" value="eligibility" formnovalidate class="btn-outline" data-i18n>Back</button>
      <?php if ($canTypeManually): ?><button type="submit" name="action" value="id_manual" formnovalidate class="btn-outline" data-i18n>Type my details instead</button><?php endif; ?>
      <button type="submit" name="action" value="id_verify" class="btn-navy" data-id-submit><span data-i18n>Verify my ID</span><svg class="nav-arrow" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
    </div>

    <?php if ($readerMissing): // the phone reads the photo; the text goes with it ?>
      <input type="hidden" name="id_phone_text" value="" data-phone-text>
      <input type="hidden" name="id_phone_reader" value="" data-phone-reader-state>
    <?php endif; ?>
    <div class="intake-checking" data-id-checking hidden role="status" aria-live="polite">
      <span class="intake-spinner" aria-hidden="true"></span>
      <b data-i18n data-id-checking-title>Checking your ID…</b>
      <span data-i18n data-id-checking-text><?= $readerMissing ? 'This can take up to a minute on a phone. Please keep this page open.' : 'This takes a few seconds. Please keep this page open.' ?></span>
      <?php if ($readerMissing): ?>
        <span class="intake-progress" hidden data-phone-progress><span data-phone-progress-bar></span></span>
        <span class="intake-small" data-i18n data-phone-first-time>The first time, your phone downloads the ID reader (about 7 MB).</span>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</form>
<script src="<?= public_asset('js/valid-id.js') ?>" defer></script>
