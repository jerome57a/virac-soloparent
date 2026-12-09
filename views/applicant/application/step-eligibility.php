<?php
/**
 * Step 1 of the new application: the three eligibility questions (moved here from the Home page).
 *
 * @var array  $draft
 * @var array  $errors        'eligibility' when an answer is missing
 * @var ?array $recentCheck   answers given in the last 30 days (EligibilityService::latestForUser), offered again
 * @var array  $circumstances EligibilityService::circumstances()
 */
require_once APP_ROOT . '/includes/icons.php';
$saved = $draft['eligibility'] ?? null;
$editing = !empty($draft['eligibilityEdit']);
$stopped = $saved['stopped'] ?? null;
// What is shown: the stop notice, a summary of answers (saved, or recent ones offered again), or the questions.
$summary = null;
if (!$stopped && !$editing) {
    if ($saved && !empty($draft['introReview'])) {
        $summary = ['answers' => $saved['answers'], 'at' => $saved['at'], 'recent' => false];
    } elseif (!$saved && $recentCheck) {
        $summary = ['answers' => $recentCheck['answers'], 'at' => $recentCheck['checkedAt'], 'recent' => true];
    }
}
$answers = $saved['answers'] ?? ($recentCheck['answers'] ?? ['resident' => '', 'circ' => '', 'child' => '']);
$yesNo = ['Yes', 'No', EligibilityService::UNSURE_OPTION];
$circOptions = array_merge($circumstances, [
    ['title' => EligibilityService::NONE_OPTION, 'desc' => 'My situation is not one of the above.'],
    ['title' => EligibilityService::UNSURE_OPTION, 'desc' => 'MSWDO can help you choose.'],
]);
$questions = [
    'resident' => 'Are you a resident of Virac, Catanduanes?',
    'circ' => 'Which best describes your situation?',
    'child' => 'Are you solely caring for a child below 22 years old, or a child of any age with a disability?',
];
$officePhone = setting('office_phone');
// The category each situation becomes (by name), so tools and tests can pick a situation by category.
$categoryIds = array_column($categories ?? [], 'id', 'name');
?>
<form method="post" id="application-step-form" class="intake-step intake-eligibility">
  <?= csrf_field() ?>
  <input type="hidden" name="wizard_step" value="eligibility">

  <header class="intake-head">
    <span class="intake-head-icon" aria-hidden="true"><?= ui_icon('clipboard-check', 24) ?></span>
    <div>
      <h2 class="intake-title" data-i18n>Check your eligibility</h2>
      <p class="intake-lead" data-i18n>Three quick questions about your situation. Your answer to the second question becomes your Solo Parent category.</p>
    </div>
  </header>

  <?php if ($stopped): ?>
    <section class="intake-result is-stop" role="alert">
      <span class="intake-result-icon" aria-hidden="true"><?= ui_icon('triangle-alert', 26) ?></span>
      <div>
        <h3 data-i18n>You cannot apply with these answers</h3>
        <p data-i18n><?= e($stopped) ?></p>
        <p class="intake-small" data-i18n>If you think this is wrong, contact MSWDO<?= $officePhone ? ' at ' . e($officePhone) : '' ?>, or visit the office for a personal assessment.</p>
      </div>
    </section>
    <div class="form-nav-buttons">
      <button type="submit" name="action" value="elig_change" class="btn-navy" data-i18n>Change my answers</button>
    </div>

  <?php elseif ($summary): ?>
    <section class="intake-card">
      <div class="intake-card-head">
        <h3 data-i18n><?= $summary['recent'] ? 'You answered these recently' : 'Your answers' ?></h3>
        <span class="intake-small"><?= e(date('M j, Y', strtotime((string) $summary['at']))) ?></span>
      </div>
      <dl class="intake-answers">
        <?php foreach ($questions as $key => $q): ?>
          <div><dt data-i18n><?= e($q) ?></dt><dd data-i18n><?= e($summary['answers'][$key] ?: '—') ?></dd></div>
        <?php endforeach; ?>
      </dl>
      <?php if ($summary['recent']): ?><p class="intake-small" data-i18n>Answers from the last 30 days can be used again. Change them if your situation has changed.</p><?php endif; ?>
    </section>
    <div class="form-nav-buttons">
      <button type="submit" name="action" value="elig_change" formnovalidate class="btn-outline" data-i18n>Change answers</button>
      <button type="submit" name="action" value="<?= $summary['recent'] ? 'elig_use_saved' : 'intro_continue' ?>" class="btn-navy"><span data-i18n>Continue</span><svg class="nav-arrow" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
    </div>

  <?php else: ?>
    <?php if (!empty($errors['eligibility'])): ?><div class="step-alert" role="alert" data-i18n><?= e($errors['eligibility']) ?></div><?php endif; ?>
    <?php $n = 0; foreach ($questions as $key => $q): $n++; ?>
      <fieldset class="intake-card intake-question">
        <legend class="intake-question-title"><span class="intake-q-no" aria-hidden="true"><?= $n ?></span><span data-i18n><?= e($q) ?></span></legend>
        <div class="intake-options<?= $key === 'circ' ? ' is-list' : '' ?>">
          <?php foreach ($key === 'circ' ? $circOptions : array_map(fn($o) => ['title' => $o, 'desc' => ''], $yesNo) as $opt): ?>
            <label class="intake-option">
              <input type="radio" name="<?= $key ?>" value="<?= e($opt['title']) ?>"<?= $key === 'circ' && isset($categoryIds[$opt['title']]) ? ' data-category-id="' . (int) $categoryIds[$opt['title']] . '"' : '' ?> <?= ($answers[$key] ?? '') === $opt['title'] ? 'checked' : '' ?> required>
              <span class="intake-option-box">
                <span class="intake-option-dot" aria-hidden="true"></span>
                <span><b data-i18n><?= e($opt['title']) ?></b><?php if ($opt['desc'] !== ''): ?><small data-i18n><?= e($opt['desc']) ?></small><?php endif; ?></span>
              </span>
            </label>
          <?php endforeach; ?>
        </div>
      </fieldset>
    <?php endforeach; ?>
    <p class="intake-small" data-i18n>This is a preliminary check. MSWDO decides your eligibility after reviewing your application and interview.</p>
    <div class="form-nav-buttons">
      <button type="submit" name="action" value="save_draft" formnovalidate class="btn-outline"><span class="m-long" data-i18n>Save &amp; finish later</span><span class="m-short" data-i18n>Save draft</span></button>
      <button type="submit" name="action" value="elig_submit" class="btn-navy"><span data-i18n>Continue</span><svg class="nav-arrow" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
    </div>
  <?php endif; ?>
</form>
