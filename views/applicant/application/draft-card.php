<?php
/**
 * "Continue your application" card for a saved, unsubmitted application draft.
 *
 * @var ?array $applicationDraft  step, stepLabel, updatedAt (ApplicationService::draftSummary), or null
 */
?>
<?php if (!empty($applicationDraft)): ?>
  <div class="draft-card">
    <div>
      <div class="draft-card-title" data-i18n>Continue your application</div>
      <?php $savedAt = e(date('M j, Y g:i A', strtotime($applicationDraft['updatedAt']))); ?>
      <?php if (!empty($applicationDraft['stopped'])): ?>
      <div class="draft-card-meta" data-i18n>The Eligibility Checker could not let you continue · open it to see why or change your answers</div>
      <?php elseif (!empty($applicationDraft['inChecker'])): ?>
      <div class="draft-card-meta" data-i18n>Eligibility Checker not finished · last saved <?= $savedAt ?></div>
      <?php else: ?>
      <div class="draft-card-meta" data-i18n>Step <?= (int) ($applicationDraft['screenStep'] ?? $applicationDraft['step']) ?> of <?= (int) ($applicationDraft['totalSteps'] ?? 4) ?> (<?= e($applicationDraft['stepLabel']) ?>) · last saved <?= $savedAt ?></div>
      <?php endif; ?>
    </div>
    <div class="draft-card-actions">
      <a href="<?= base_url('applicant/dashboard.php?section=apply') ?>" class="btn-navy text-decoration-none" data-i18n>Continue</a>
      <form method="post" action="<?= base_url('applicant/dashboard.php?section=apply') ?>" class="m-0" onsubmit="return confirm('Discard this draft? Everything you entered and selected will be deleted.')">
        <?= csrf_field() ?>
        <button type="submit" name="action" value="discard_draft" class="draft-discard" data-i18n>Discard</button>
      </form>
    </div>
  </div>
<?php endif; ?>
