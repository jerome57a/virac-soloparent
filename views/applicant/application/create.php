<?php
/**
 * Apply Online: the Eligibility Checker, then the application form (docs/eligibility-gate-plan.md).
 *
 *   Checker  Part 1 Questions, Part 2 Valid ID (when switched on), Result ("You're eligible")
 *   Form     Step 1-4: Personal Info, Children, Documents, Review (opens once the checker is passed)
 *
 * @var array   $draft
 * @var array   $errors
 * @var ?string $submitError
 * @var int     $step          the form's own step (1-4)
 * @var string  $introStep     eligibility | valid_id | passed | done
 * @var array   $stepMeta
 * @var string  $stepError
 * @var ?string $flashMessage
 */
require_once APP_ROOT . '/services/ApplicationIntakeService.php';
require_once APP_ROOT . '/includes/icons.php';
$stepViews = [1 => 'step-personal.php', 2 => 'step-children.php', 3 => 'step-documents.php', 4 => 'review.php'];
$isApplicationWizard = true;
$introStep = $introStep ?? 'done';
$inChecker = $introStep !== 'done';
$highestStep = ApplicationService::furthestStep($draft);
$withIdStep = ValidIdVerificationService::enabled();
$eligibilityPassed = !empty($draft['eligibility']) && empty($draft['eligibility']['stopped']);
$idSettled = in_array($draft['validId']['status'] ?? null, ['verified', 'manual'], true);

if ($inChecker) {
    // The checker's parts: [label, intro value, done]
    $parts = [['Questions', 'eligibility', $eligibilityPassed]];
    if ($withIdStep) {
        $parts[] = ['Valid ID', 'valid_id', $idSettled];
    }
    $parts[] = ['Result', 'passed', $introStep === 'passed'];
    $currentIndex = (int) array_search($introStep, array_column($parts, 1), true);
    $partCount = count($parts) - 1; // the result is not a "part" to fill in
    $badge = $introStep === 'passed' ? 'Passed' : 'Part ' . ($currentIndex + 1) . ' of ' . $partCount;
}
?>
<link rel="stylesheet" href="<?= public_asset('css/intake.css') ?>">
<div class="dash-form-wrap apply-form application-wizard<?= $inChecker ? ' is-checker' : '' ?>">

<?php if ($inChecker): ?>
<nav class="wizard-progress checker-progress" aria-label="Eligibility Checker" data-i18n-attrs="aria-label">
  <div class="checker-progress-head">
    <span class="checker-progress-icon" aria-hidden="true"><?= ui_icon('shield-check', 22) ?></span>
    <div class="checker-progress-copy">
      <span class="checker-progress-title" data-i18n>Eligibility Checker</span>
      <span class="checker-progress-sub" data-i18n>Check that you can apply. The application form opens when you pass.</span>
    </div>
    <span class="wizard-step-badge<?= $introStep === 'passed' ? ' is-passed' : '' ?>" data-i18n><?= e($badge) ?></span>
  </div>
  <ol class="wizard-step-list wizard-step-list--<?= count($parts) ?>">
  <?php foreach ($parts as $i => [$label, $value, $done]):
      $isActive = $i === $currentIndex;
      $isComplete = !$isActive && $done;
  ?>
    <li class="wizard-step <?= $isComplete ? 'is-complete' : ($isActive ? 'is-current' : 'is-upcoming') ?>"<?= $isActive ? ' aria-current="step"' : '' ?>>
      <div class="wizard-step-content">
        <span class="wizard-step-number" aria-hidden="true"><?= $isComplete ? '&check;' : ($value === 'passed' ? ui_icon('flag', 15) : $i + 1) ?></span>
        <span class="wizard-step-copy"><span class="wizard-step-label" data-i18n><?= e($label) ?></span><span class="wizard-step-status" data-i18n><?= $isComplete ? 'Done' : ($isActive ? ($value === 'passed' ? 'Passed' : 'In progress') : 'Up next') ?></span></span>
      </div>
    </li>
  <?php endforeach; ?>
  </ol>
</nav>

<?php else: ?>
<nav class="wizard-progress" aria-label="Application steps">
  <div class="wizard-progress-heading"><span data-i18n>Apply for Solo Parent ID</span><span class="wizard-step-badge" data-i18n>Step <?= $step ?> of <?= count($stepMeta) ?></span></div>
  <button type="submit" form="application-step-form" name="goto_intro" value="passed" formnovalidate class="checker-passed-chip" aria-label="Eligibility Checker passed. Open the result. Your changes will be saved.">
    <span class="checker-passed-chip-icon" aria-hidden="true"><?= ui_icon('shield-check', 16) ?></span>
    <span data-i18n>Eligibility Checker passed</span>
    <span class="checker-passed-chip-link" data-i18n>View</span>
  </button>
  <ol class="wizard-step-list wizard-step-list--<?= count($stepMeta) ?>">
  <?php foreach ($stepMeta as $n => [$label]):
      $isActive = $n === $step;
      $isComplete = !$isActive && $n <= $highestStep;
  ?>
    <li class="wizard-step <?= $isComplete ? 'is-complete' : ($isActive ? 'is-current' : 'is-upcoming') ?>"<?= $isActive ? ' aria-current="step"' : '' ?>>
    <?php if ($isComplete): ?>
        <button type="submit" form="application-step-form" name="goto_step" value="<?= (int) $n ?>" formnovalidate class="wizard-step-content" aria-label="Go to step <?= (int) $n ?>, <?= e($label) ?>. Your changes will be saved.">
          <span class="wizard-step-number" aria-hidden="true">&check;</span>
          <span class="wizard-step-copy"><span class="wizard-step-label" data-i18n><?= e($label) ?></span><span class="wizard-step-status" data-i18n>Visited &middot; Open</span></span>
        </button>
    <?php else: ?>
      <div class="wizard-step-content">
        <span class="wizard-step-number" aria-hidden="true"><?= (int) $n ?></span>
        <span class="wizard-step-copy"><span class="wizard-step-label" data-i18n><?= e($label) ?></span><span class="wizard-step-status" data-i18n><?= $isActive ? 'In progress' : 'Up next' ?></span></span>
      </div>
    <?php endif; ?>
    </li>
  <?php endforeach; ?>
  </ol>
  <p class="wizard-navigation-hint" data-i18n>Your changes are saved when you move between steps. Click any visited step to return to it.</p>
</nav>
<?php endif; ?>

<?php if ($flashMessage): ?><div class="info-box" style="max-width:none" role="status"><?= e($flashMessage) ?></div><?php endif; ?>

<?php if ($submitError): ?><div class="step-alert" role="alert"><?= e($submitError) ?></div><?php endif; ?>
<?php if ($stepError && !$inChecker): ?><div class="step-alert" role="alert"><?= e($stepError) ?></div><?php endif; ?>

<?php
if ($introStep === 'eligibility') {
    require __DIR__ . '/step-eligibility.php';
} elseif ($introStep === 'valid_id') {
    require __DIR__ . '/step-valid-id.php';
} elseif ($introStep === 'passed') {
    require __DIR__ . '/checker-passed.php';
} else {
    require __DIR__ . '/' . $stepViews[$step];
}
?>

</div>
