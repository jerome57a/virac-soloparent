<?php
/** The list of valid ID checks and their results. Used on the Valid ID step and on the staff card. @var array $checks */
?>
<ul class="intake-checks">
  <?php foreach ($checks as $c): ?>
    <li class="<?= !empty($c['ok']) ? 'is-ok' : 'is-bad' ?>">
      <span class="intake-check-mark" aria-hidden="true"><?= !empty($c['ok']) ? '&check;' : '&times;' ?></span>
      <span><b data-i18n><?= e($c['label']) ?></b> <span data-i18n><?= e($c['message']) ?></span></span>
      <span class="visually-hidden"><?= !empty($c['ok']) ? 'passed' : 'failed' ?></span>
    </li>
  <?php endforeach; ?>
</ul>
