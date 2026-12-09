<?php
/**
 * Apply Online wizard shell: step bar, alerts, then the current step's view.
 * Steps on screen: 1 Eligibility, 2 Valid ID (when switched on), then the form's own steps 1-4 (Personal Info, Children,
 * Documents, Review), shown as 3-6. See ApplicationIntakeService.
 *
 * @var array   $draft
 * @var array   $errors
 * @var ?string $submitError
 * @var int     $step          the form's own step (1-4)
 * @var string  $introStep     eligibility | valid_id | done
 * @var array   $stepMeta
 * @var string  $stepError
 * @var ?string $flashMessage
 */
require_once APP_ROOT . '/services/ApplicationIntakeService.php';
$stepViews = [1 => 'step-personal.php', 2 => 'step-children.php', 3 => 'step-documents.php', 4 => 'review.php'];
$isApplicationWizard = true;
$introStep = $introStep ?? 'done';
$highestStep = ApplicationService::furthestStep($draft);
$withIdStep = ValidIdVerificationService::enabled();
$eligibilityPassed = !empty($draft['eligibility']) && empty($draft['eligibility']['stopped']);
$idSettled = in_array($draft['validId']['status'] ?? null, ['verified', 'manual'], true);

// The steps as shown: [label, kind, value]; kind 'intro' (value eligibility|valid_id) or 'form' (value 1-4).
$screens = [['Eligibility', 'intro', 'eligibility']];
if ($withIdStep) {
    $screens[] = ['Valid ID', 'intro', 'valid_id'];
}
foreach ($stepMeta as $n => [$label]) {
    $screens[] = [$label, 'form', $n];
}
$total = count($screens);
$currentIndex = 0;
foreach ($screens as $i => [, $kind, $value]) {
    if (($kind === 'intro' && $introStep === $value) || ($kind === 'form' && $introStep === 'done' && $step === $value)) {
        $currentIndex = $i;
    }
}
?>
<link rel="stylesheet" href="<?= public_asset('css/intake.css') ?>">
<div class="dash-form-wrap apply-form application-wizard">

<nav class="wizard-progress" aria-label="Application steps">
  <div class="wizard-progress-heading"><span data-i18n>Apply for Solo Parent ID</span><span class="wizard-step-badge" data-i18n>Step <?= $currentIndex + 1 ?> of <?= $total ?></span></div>
  <ol class="wizard-step-list wizard-step-list--<?= $total ?>">
  <?php foreach ($screens as $i => [$label, $kind, $value]):
      $isActive = $i === $currentIndex;
      if ($kind === 'intro') {
          $done = $value === 'eligibility' ? $eligibilityPassed : $idSettled;
          $reachable = $value === 'eligibility' || $eligibilityPassed;
      } else {
          $done = $introStep === 'done' && $value <= $highestStep;
          $reachable = $done;
      }
      $isComplete = !$isActive && $done && $reachable;
  ?>
    <li class="wizard-step <?= $isComplete ? 'is-complete' : ($isActive ? 'is-current' : 'is-upcoming') ?>"<?= $isActive ? ' aria-current="step"' : '' ?>>
    <?php if ($isComplete): ?>
        <button type="submit" form="application-step-form" name="<?= $kind === 'intro' ? 'goto_intro' : 'goto_step' ?>" value="<?= e((string) $value) ?>" formnovalidate class="wizard-step-content" aria-label="Go to step <?= $i + 1 ?>, <?= e($label) ?>. Your changes will be saved.">
          <span class="wizard-step-number" aria-hidden="true">&check;</span>
          <span class="wizard-step-copy"><span class="wizard-step-label" data-i18n><?= e($label) ?></span><span class="wizard-step-status" data-i18n>Visited &middot; Open</span></span>
        </button>
    <?php else: ?>
      <div class="wizard-step-content">
        <span class="wizard-step-number" aria-hidden="true"><?= $i + 1 ?></span>
        <span class="wizard-step-copy"><span class="wizard-step-label" data-i18n><?= e($label) ?></span><span class="wizard-step-status" data-i18n><?= $isActive ? 'In progress' : 'Up next' ?></span></span>
      </div>
    <?php endif; ?>
    </li>
  <?php endforeach; ?>
  </ol>
  <p class="wizard-navigation-hint" data-i18n>Your changes are saved when you move between steps. Click any visited step to return to it.</p>
</nav>

<?php if ($flashMessage): ?><div class="info-box" style="max-width:none" role="status"><?= e($flashMessage) ?></div><?php endif; ?>

<?php if ($submitError): ?><div class="step-alert" role="alert"><?= e($submitError) ?></div><?php endif; ?>
<?php if ($stepError && $introStep === 'done'): ?><div class="step-alert" role="alert"><?= e($stepError) ?></div><?php endif; ?>

<?php
if ($introStep === 'eligibility') {
    require __DIR__ . '/step-eligibility.php';
} elseif ($introStep === 'valid_id') {
    require __DIR__ . '/step-valid-id.php';
} else {
    require __DIR__ . '/' . $stepViews[$step];
}
?>

</div>
