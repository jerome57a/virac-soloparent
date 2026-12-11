<?php
/**
 * Staff and admin: the Eligibility Checker answers and valid ID result (ApplicationIntakeService).
 *   New application  its three eligibility answers, flags and valid ID.
 *   Renewal          its "Confirm your situation" answers and flags (RenewalService::CONFIRMATIONS), and the valid ID on file
 *                    from the original new application it goes back to (docs/renewal-checks-plan.md).
 * Shown only when there is something to show.
 * @var array $app
 * @var array $staff
 */
require_once APP_ROOT . '/services/ApplicationIntakeService.php';
require_once APP_ROOT . '/includes/icons.php';
$intakeService = new ValidIdVerificationService($pdo ?? $GLOBALS['pdo']);
$intake = $intakeService->forApplication((int) $app['id']);
$isRenewal = ($app['type'] ?? '') === 'renewal';
$original = $isRenewal ? $intakeService->originalForRenewal((int) $app['id']) : null;
if (!$intake && !$original) {
    return;
}
// Whose valid ID is shown: the application's own, or for a renewal the original application's.
$idRecord = $isRenewal ? $original : $intake;
$answers = !$isRenewal ? ($intake['eligibility']['answers'] ?? null) : null;
$renewalAnswers = $isRenewal && ($intake['eligibility']['kind'] ?? '') === 'renewal' ? ($intake['eligibility']['answers'] ?? null) : null;
$flags = $intake['flags'] ?? [];
if ($original) {
    // What staff must still keep in mind about the ID on file.
    $flags = array_merge($flags, array_values(array_intersect($original['flags'], ['id_read_on_phone', 'id_not_verified'])));
}
$flags = array_values(array_unique($flags));
$fields = $idRecord['fields'] ?? [];
$checks = $idRecord['checks'] ?? [];
$idStatus = $idRecord['id_status'] ?? null;
$verified = $idStatus === 'verified';
$canSeePhoto = !empty($idRecord['id_document_id']) && can($staff, 'applications.process');
$photoAppId = $original ? (int) $original['origin_id'] : (int) $app['id'];
$fmtDate = fn(?string $d) => $d ? date('F j, Y', strtotime($d)) : '—';
$yesNo = fn(?string $a) => $a === 'Yes' || $a === 'No' ? $a : '—';
?>
<link rel="stylesheet" href="<?= public_asset('css/intake.css') ?>">
<div class="review-card intake-staff" id="intake">
  <div class="review-card-head"><div class="title"><?= ui_icon('id-card', 18) ?><span data-i18n><?= !$isRenewal ? 'Eligibility and valid ID' : ($renewalAnswers ? 'Renewal confirmations and valid ID' : 'Valid ID on file') ?></span></div>
    <?php if ($idStatus !== null): ?>
      <span class="intake-badge <?= $verified ? 'is-ok' : 'is-warn' ?>"><?= ui_icon($verified ? 'shield-check' : 'info', 14) ?><span data-i18n><?= $verified ? 'Verified by the system' : 'Not verified by the system' ?></span></span>
    <?php endif; ?>
  </div>
  <?php if ($flags): ?>
    <ul class="intake-flags" aria-label="Flags">
      <?php foreach ($flags as $flag): ?><li data-i18n><?= e(ApplicationIntakeService::FLAG_LABELS[$flag] ?? $flag) ?></li><?php endforeach; ?>
    </ul>
  <?php endif; ?>
  <div class="intake-staff-grid<?= $idStatus === null ? ' is-single' : '' ?>">
    <div>
      <?php if ($answers): ?>
        <div class="review-grid">
          <div class="review-row"><div class="k" data-i18n>Resident of Virac</div><div class="v" data-i18n><?= e($answers['resident']) ?></div></div>
          <div class="review-row"><div class="k" data-i18n>Situation</div><div class="v" data-i18n><?= e($answers['circ']) ?></div></div>
          <div class="review-row"><div class="k" data-i18n>Solely caring for a qualifying child</div><div class="v" data-i18n><?= e($answers['child']) ?></div></div>
        </div>
      <?php endif; ?>
      <?php if ($renewalAnswers): ?>
        <div class="intake-staff-sub" data-i18n>Confirmed on the renewal</div>
        <ul class="intake-confirm-list">
          <?php foreach (['stillVirac' => 'Still lives in Virac', 'sameSituation' => 'Situation unchanged'] as $key => $label): $a = $renewalAnswers[$key] ?? null; ?>
            <li><span data-i18n><?= e($label) ?></span>
              <span class="intake-pill <?= $a === 'No' ? 'is-no' : 'is-yes' ?>"><?= ui_icon($a === 'No' ? 'triangle-alert' : 'circle-check', 13) ?><span data-i18n><?= e($yesNo($a)) ?></span></span></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <?php if ($idStatus !== null && $original): ?>
        <section class="intake-onfile" aria-label="Valid ID on file" data-i18n-attrs="aria-label">
          <div class="intake-onfile-head">
            <b data-i18n>Valid ID on file</b>
            <span><span data-i18n>From the original application</span> <a href="<?= e(application_url($staff, (int) $original['origin_id'])) ?>" class="ref-no" translate="no"><?= e($original['origin_reference']) ?></a><?= $original['origin_submitted_at'] ? ' · ' . e($fmtDate($original['origin_submitted_at'])) : '' ?></span>
          </div>
          <dl class="intake-read">
            <div><dt data-i18n>ID</dt><dd data-i18n><?= e(ValidIdVerificationService::TYPES[$idRecord['id_type']] ?? '—') ?></dd></div>
            <?php if ($verified): ?>
              <div><dt data-i18n>ID number</dt><dd class="ref-no" translate="no"><?= e((string) $idRecord['id_number']) ?></dd></div>
              <div><dt data-i18n>Birthdate on the ID</dt><dd><?= e($fmtDate($fields['birthdate'] ?? null)) ?></dd></div>
              <?php if (!empty($fields['expires'])): ?><div><dt data-i18n>Valid until</dt><dd><?= e($fmtDate($fields['expires'])) ?></dd></div><?php endif; ?>
              <?php if (!empty($fields['address'])): ?><div class="is-wide"><dt data-i18n>Address on the ID</dt><dd><?= e($fields['address']) ?></dd></div><?php endif; ?>
            <?php else: ?>
              <div class="is-wide"><dt data-i18n>Result</dt><dd data-i18n>Typed manually after <?= (int) $idRecord['id_tries'] ?> failed tries. Check the ID at the interview.</dd></div>
            <?php endif; ?>
          </dl>
        </section>
      <?php elseif ($idStatus !== null): ?>
        <div class="review-grid mt-2">
          <div class="review-row"><div class="k" data-i18n>ID</div><div class="v" data-i18n><?= e(ValidIdVerificationService::TYPES[$idRecord['id_type']] ?? '—') ?></div></div>
          <?php if ($verified): ?>
            <div class="review-row"><div class="k" data-i18n>ID number</div><div class="v ref-no" translate="no"><?= e((string) $idRecord['id_number']) ?></div></div>
            <div class="review-row"><div class="k" data-i18n>Birthdate on the ID</div><div class="v"><?= e($fmtDate($fields['birthdate'] ?? null)) ?></div></div>
            <?php if (!empty($fields['expires'])): ?><div class="review-row"><div class="k" data-i18n>Valid until</div><div class="v"><?= e($fmtDate($fields['expires'])) ?></div></div><?php endif; ?>
            <?php if (!empty($fields['address'])): ?><div class="review-row"><div class="k" data-i18n>Address on the ID</div><div class="v"><?= e($fields['address']) ?></div></div><?php endif; ?>
          <?php else: ?>
            <div class="review-row"><div class="k" data-i18n>Result</div><div class="v" data-i18n>Typed manually after <?= (int) $idRecord['id_tries'] ?> failed tries. Check the ID at the interview.</div></div>
          <?php endif; ?>
        </div>
      <?php elseif ($isRenewal): ?>
        <p class="intake-onfile-empty"><?= ui_icon('info', 16) ?><span data-i18n>No valid ID on file from an earlier application. Check the ID at the interview.</span></p>
      <?php endif; ?>
      <?php if ($idStatus !== null): ?><p class="intake-small mt-2" data-i18n>Compare with the physical ID at the interview. The system reads text only; it cannot tell a real card from a copy.</p><?php endif; ?>
    </div>
    <?php if ($idStatus !== null): ?>
    <div>
      <?php if ($canSeePhoto): ?>
        <a class="intake-staff-photo" href="<?= e(base_url('download.php?doc_id=' . (int) $idRecord['id_document_id'])) ?>" target="_blank" rel="noopener">
          <img src="<?= e(base_url('download.php?doc_id=' . (int) $idRecord['id_document_id'] . '&preview=1&app_id=' . $photoAppId)) ?>" alt="Valid ID photo uploaded by the Solo Parent" loading="lazy">
        </a>
      <?php elseif (!empty($idRecord['id_document_id'])): ?>
        <p class="intake-small" data-i18n>The ID photo can be opened by MSWDO staff on the application review page.</p>
      <?php endif; ?>
      <?php if ($checks): ?><details class="intake-checks-toggle mt-2"><summary data-i18n>What the system checked</summary><?php require APP_ROOT . '/views/applicant/application/valid-id-checks.php'; ?></details><?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
</div>
