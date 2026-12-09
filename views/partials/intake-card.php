<?php
/**
 * Staff and admin: the new application's eligibility answers and valid ID result (ApplicationIntakeService). Shown only for
 * applications that went through those steps.
 * @var array $app
 * @var array $staff
 */
require_once APP_ROOT . '/services/ApplicationIntakeService.php';
require_once APP_ROOT . '/includes/icons.php';
$intake = (new ValidIdVerificationService($pdo ?? $GLOBALS['pdo']))->forApplication((int) $app['id']);
if (!$intake) {
    return;
}
$answers = $intake['eligibility']['answers'] ?? null;
$fields = $intake['fields'];
$checks = $intake['checks'];
$verified = $intake['id_status'] === 'verified';
$canSeePhoto = !empty($intake['id_document_id']) && can($staff, 'applications.process');
$fmtDate = fn(?string $d) => $d ? date('F j, Y', strtotime($d)) : '—';
?>
<link rel="stylesheet" href="<?= public_asset('css/intake.css') ?>">
<div class="review-card intake-staff" id="intake">
  <div class="review-card-head"><div class="title"><?= ui_icon('id-card', 18) ?><span data-i18n>Eligibility and valid ID</span></div>
    <?php if ($intake['id_status'] !== null): ?>
      <span class="intake-badge <?= $verified ? 'is-ok' : 'is-warn' ?>"><?= ui_icon($verified ? 'shield-check' : 'info', 14) ?><span data-i18n><?= $verified ? 'Verified by the system' : 'Not verified by the system' ?></span></span>
    <?php endif; ?>
  </div>
  <?php if ($intake['flags']): ?>
    <ul class="intake-flags" aria-label="Flags">
      <?php foreach ($intake['flags'] as $flag): ?><li data-i18n><?= e(ApplicationIntakeService::FLAG_LABELS[$flag] ?? $flag) ?></li><?php endforeach; ?>
    </ul>
  <?php endif; ?>
  <div class="intake-staff-grid">
    <div>
      <?php if ($answers): ?>
        <div class="review-grid">
          <div class="review-row"><div class="k" data-i18n>Resident of Virac</div><div class="v" data-i18n><?= e($answers['resident']) ?></div></div>
          <div class="review-row"><div class="k" data-i18n>Situation</div><div class="v" data-i18n><?= e($answers['circ']) ?></div></div>
          <div class="review-row"><div class="k" data-i18n>Solely caring for a qualifying child</div><div class="v" data-i18n><?= e($answers['child']) ?></div></div>
        </div>
      <?php endif; ?>
      <?php if ($intake['id_status'] !== null): ?>
        <div class="review-grid mt-2">
          <div class="review-row"><div class="k" data-i18n>ID</div><div class="v" data-i18n><?= e(ValidIdVerificationService::TYPES[$intake['id_type']] ?? '—') ?></div></div>
          <?php if ($verified): ?>
            <div class="review-row"><div class="k" data-i18n>ID number</div><div class="v ref-no" translate="no"><?= e((string) $intake['id_number']) ?></div></div>
            <div class="review-row"><div class="k" data-i18n>Birthdate on the ID</div><div class="v"><?= e($fmtDate($fields['birthdate'] ?? null)) ?></div></div>
            <?php if (!empty($fields['expires'])): ?><div class="review-row"><div class="k" data-i18n>Valid until</div><div class="v"><?= e($fmtDate($fields['expires'])) ?></div></div><?php endif; ?>
            <?php if (!empty($fields['address'])): ?><div class="review-row"><div class="k" data-i18n>Address on the ID</div><div class="v"><?= e($fields['address']) ?></div></div><?php endif; ?>
          <?php else: ?>
            <div class="review-row"><div class="k" data-i18n>Result</div><div class="v" data-i18n>Typed manually after <?= (int) $intake['id_tries'] ?> failed tries. Check the ID at the interview.</div></div>
          <?php endif; ?>
        </div>
      <?php endif; ?>
      <p class="intake-small mt-2" data-i18n>Compare with the physical ID at the interview. The system reads text only; it cannot tell a real card from a copy.</p>
    </div>
    <div>
      <?php if ($canSeePhoto): ?>
        <a class="intake-staff-photo" href="<?= e(base_url('download.php?doc_id=' . (int) $intake['id_document_id'])) ?>" target="_blank" rel="noopener">
          <img src="<?= e(base_url('download.php?doc_id=' . (int) $intake['id_document_id'] . '&preview=1&app_id=' . (int) $app['id'])) ?>" alt="Valid ID photo uploaded by the Solo Parent" loading="lazy">
        </a>
      <?php elseif (!empty($intake['id_document_id'])): ?>
        <p class="intake-small" data-i18n>The ID photo can be opened by MSWDO staff on the application review page.</p>
      <?php endif; ?>
      <?php if ($checks): ?><details class="intake-checks-toggle mt-2"><summary data-i18n>What the system checked</summary><?php require APP_ROOT . '/views/applicant/application/valid-id-checks.php'; ?></details><?php endif; ?>
    </div>
  </div>
</div>
