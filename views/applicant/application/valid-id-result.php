<?php
/**
 * A verified valid ID: what was read. Shared by the Valid ID step and the Personal Info step.
 * @var array $id     the draft's validId
 * @var array $fields what was read
 */
$fmtDate = fn(?string $d) => $d ? date('F j, Y', strtotime($d)) : '—';
?>
<section class="intake-result is-ok" role="status">
  <span class="intake-result-icon" aria-hidden="true"><?= ui_icon('shield-check', 26) ?></span>
  <div>
    <h3 data-i18n>Your ID is verified</h3>
    <p data-i18n><?= e(ValidIdVerificationService::TYPES[$id['type']] ?? 'ID') ?> · your name and birthdate are filled in from it.</p>
  </div>
</section>
<dl class="intake-read">
  <div><dt data-i18n>ID number</dt><dd class="ref-no" translate="no"><?= e((string) ($fields['id_number'] ?? '—')) ?></dd></div>
  <div><dt data-i18n>Birthdate</dt><dd><?= e($fmtDate($fields['birthdate'] ?? null)) ?></dd></div>
  <?php if (!empty($fields['sex'])): ?><div><dt data-i18n>Sex</dt><dd data-i18n><?= e($fields['sex']) ?></dd></div><?php endif; ?>
  <?php if (!empty($fields['expires'])): ?><div><dt data-i18n>Valid until</dt><dd><?= e($fmtDate($fields['expires'])) ?></dd></div><?php endif; ?>
  <?php if (!empty($fields['address'])): ?><div class="is-wide"><dt data-i18n>Address on the ID</dt><dd><?= e($fields['address']) ?></dd></div><?php endif; ?>
</dl>
