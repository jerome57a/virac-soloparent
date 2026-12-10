<?php
/**
 * Eligibility Checker result: "You're eligible". Sums up the answers and the valid ID, says what the form will ask, and opens
 * the form (action checker_continue). Also reached from the form's "Eligibility Checker passed" chip.
 *
 * @var array $draft
 * @var array $categoryMap  category id => name
 * @var array $stepMeta     the form's steps
 */
require_once APP_ROOT . '/includes/icons.php';
$elig = $draft['eligibility'] ?? [];
$answers = $elig['answers'] ?? [];
$flags = ApplicationIntakeService::flags($draft);
$id = $draft['validId'] ?? ApplicationIntakeService::freshValidId();
$idStatus = $id['status'] ?? null;
$fields = $id['result']['fields'] ?? [];
$withId = ValidIdVerificationService::enabled();
$categoryName = !empty($elig['categoryId']) ? ($categoryMap[$elig['categoryId']] ?? null) : null;
$formStep = (int) ($draft['step'] ?? 1);
$returning = $formStep > 1; // came back from a later step of the form through the "passed" chip
$yesNo = fn(?string $a) => $a === 'Yes' ? 'Yes' : ($a === 'No' ? 'No' : 'Not sure');
// Notes for the Solo Parent about what MSWDO will look at more closely (the same flags staff see).
$notes = [
    'not_resident' => 'You answered that you do not live in Virac. MSWDO will check your residence.',
    'unclear' => 'You answered "I\'m not sure" to a question. MSWDO will help you at your interview.',
    'address_outside_virac' => 'The address on your ID is outside Virac. MSWDO will check your residence.',
    'id_not_verified' => 'Your ID was not verified by the system. Bring it to your interview so MSWDO can check it.',
];
$notes = array_values(array_intersect_key($notes, array_flip($flags)));
$formHints = [1 => $idStatus === 'verified' ? 'Filled in from your ID' : 'Your name, birthdate and address', 2 => 'The children in your care', 3 => 'Photos of your requirements', 4 => 'Check everything, then submit'];
?>
<form method="post" id="application-step-form" class="intake-step checker-passed">
  <?= csrf_field() ?>
  <input type="hidden" name="wizard_step" value="passed">

  <section class="checker-hero" role="status">
    <span class="checker-hero-badge" aria-hidden="true"><?= ui_icon('circle-check', 34) ?></span>
    <div>
      <h2 class="checker-hero-title" data-i18n>You're eligible to apply</h2>
      <p class="checker-hero-lead" data-i18n>You passed the Eligibility Checker. Continue to the application form<?= $idStatus === 'verified' ? '. Your details from the ID are already filled in.' : '.' ?></p>
    </div>
  </section>

  <div class="checker-summary">
    <section class="intake-card checker-summary-card">
      <div class="intake-card-head">
        <h3><span class="checker-card-icon" aria-hidden="true"><?= ui_icon('clipboard-check', 18) ?></span><span data-i18n>Your answers</span></h3>
        <button type="submit" name="action" value="elig_change" formnovalidate class="checker-link" data-i18n>Change</button>
      </div>
      <dl class="checker-facts">
        <div><dt data-i18n>Solo Parent category</dt><dd data-i18n><?= e($categoryName ?? 'MSWDO will help you choose') ?></dd></div>
        <div><dt data-i18n>Lives in Virac</dt><dd data-i18n><?= e($yesNo($answers['resident'] ?? null)) ?></dd></div>
        <div><dt data-i18n>Solely caring for a child</dt><dd data-i18n><?= e($yesNo($answers['child'] ?? null)) ?></dd></div>
      </dl>
    </section>

    <?php if ($withId): ?>
    <section class="intake-card checker-summary-card">
      <div class="intake-card-head">
        <h3><span class="checker-card-icon" aria-hidden="true"><?= ui_icon('id-card', 18) ?></span><span data-i18n>Valid ID</span></h3>
        <button type="submit" name="action" value="id_again" formnovalidate class="checker-link" data-i18n><?= $idStatus === 'verified' ? 'Use a different ID' : 'Verify my ID' ?></button>
      </div>
      <?php if ($idStatus === 'verified'): ?>
        <p class="checker-id-state is-ok"><?= ui_icon('shield-check', 18) ?><span data-i18n>Verified automatically</span></p>
        <dl class="checker-facts">
          <div><dt data-i18n>ID</dt><dd data-i18n><?= e(ValidIdVerificationService::TYPES[$id['type']] ?? 'ID') ?></dd></div>
          <div><dt data-i18n>ID number</dt><dd class="ref-no" translate="no"><?= e((string) ($fields['id_number'] ?? '—')) ?></dd></div>
          <div><dt data-i18n>Birthdate</dt><dd><?= !empty($fields['birthdate']) ? e(date('F j, Y', strtotime($fields['birthdate']))) : '—' ?></dd></div>
        </dl>
      <?php else: ?>
        <p class="checker-id-state is-warn"><?= ui_icon('info', 18) ?><span data-i18n>Not verified by the system</span></p>
        <p class="intake-small" data-i18n>You will type your details in the form. MSWDO checks your ID at your interview.</p>
      <?php endif; ?>
    </section>
    <?php endif; ?>
  </div>

  <?php if ($notes): ?>
  <section class="checker-notes" aria-label="Things MSWDO will check" data-i18n-attrs="aria-label">
    <span class="checker-notes-icon" aria-hidden="true"><?= ui_icon('info', 18) ?></span>
    <ul><?php foreach ($notes as $note): ?><li data-i18n><?= e($note) ?></li><?php endforeach; ?></ul>
  </section>
  <?php endif; ?>

  <section class="intake-card checker-next">
    <h3 class="checker-next-title" data-i18n>The application form has <?= count($stepMeta) ?> steps</h3>
    <ol class="checker-next-list">
      <?php foreach ($stepMeta as $n => [$label]): ?>
        <li><span class="checker-next-no" aria-hidden="true"><?= (int) $n ?></span><span><b data-i18n><?= e($label) ?></b><small data-i18n><?= e($formHints[$n] ?? '') ?></small></span></li>
      <?php endforeach; ?>
    </ol>
  </section>

  <p class="intake-small" data-i18n>This is a preliminary result. MSWDO decides your eligibility after reviewing your application and interview.</p>

  <div class="form-nav-buttons">
    <button type="submit" name="action" value="checker_continue" class="btn-navy checker-continue"><span data-i18n><?= $returning ? 'Back to the application form (Step ' . $formStep . ')' : 'Continue to the application form' ?></span><svg class="nav-arrow" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
  </div>
</form>
