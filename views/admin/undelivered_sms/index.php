<?php
/**
 * Texts not delivered (administrator). Automatic texts that failed, usually because the internet was down when they were sent.
 * "Retry all" is for the administrator only; staff have no such button.
 *
 * @var array  $staff
 * @var array  $rows          SmsDeliveryService::undelivered(): state ready|stale|limit|staff, label, why, when_text, ...
 * @var string $flashMessage
 * @var string $provider      test | iprog
 */
require_once __DIR__ . '/../../../includes/icons.php';
$byState = ['ready' => [], 'stale' => [], 'limit' => [], 'staff' => []];
foreach ($rows as $r) { $byState[$r['state']][] = $r; }
$groups = [
    'ready' => ['Ready to send', 'These are still useful. Send them when the internet is back.'],
    'stale' => ['No longer useful', 'The day these texts were about has passed. "Retry all" does not send them; send one only if it still makes sense.'],
    'limit' => ['Retry limit reached', 'These were tried the most times allowed. Contact the Solo Parent another way, or fix the cause and send one more.'],
    'staff' => ['Staff must send again', 'A correction text must be confirmed again on the application page, so it cannot be sent from here.'],
];
$ago = static function (string $at): string {
    $d = (int) floor((time() - strtotime($at)) / 86400);
    return $d <= 0 ? 'Today ' . date('g:i A', strtotime($at)) : ($d === 1 ? 'Yesterday' : $d . ' days ago');
};
?>
<link rel="stylesheet" href="<?= public_asset('css/undelivered-sms.css') ?>">
<div class="portal-container" id="admin-undelivered-sms">
  <?php require APP_ROOT . '/views/partials/admin-page-heading.php'; ?>

  <?php if (!empty($flashMessage)): ?><div class="info-box" style="max-width:none" role="status"><?= e($flashMessage) ?></div><?php endif; ?>

  <section class="ud-hero" aria-labelledby="ud-title">
    <span class="ud-chip<?= count($byState['ready']) ? ' has' : '' ?>"><?= ui_icon(count($byState['ready']) ? 'message-square-warning' : 'circle-check', 26) ?></span>
    <div class="ud-hero-text">
      <h2 id="ud-title"><?= count($byState['ready']) ? count($byState['ready']) . ' ' . (count($byState['ready']) === 1 ? 'text is' : 'texts are') . ' ready to send' : 'No text is waiting' ?></h2>
      <p><?= count($byState['ready'])
          ? 'These texts did not go out, usually because the internet was down. Check that the internet is back, then press Retry all.'
          : 'Every automatic text that failed has been sent, or is no longer useful.' ?></p>
      <?php if ($provider === 'test'): ?><p class="ud-note"><?= ui_icon('info', 15) ?><span>Test mode is on: nothing is really sent to a phone.</span></p><?php endif; ?>
    </div>
    <?php if (count($byState['ready'])): ?>
      <form method="post" class="ud-hero-action" onsubmit="return confirm('Send <?= count($byState['ready']) ?> text<?= count($byState['ready']) === 1 ? '' : 's' ?> now? Make sure the internet is working first.');">
        <?= csrf_field() ?><input type="hidden" name="action" value="retry_all">
        <button type="submit" class="ud-retry-all"><?= ui_icon('refresh-cw', 18) ?><span>Retry all</span></button>
        <small>Administrator only</small>
      </form>
    <?php endif; ?>
  </section>

  <?php foreach ($groups as $state => [$title, $help]): if (!$byState[$state]) { continue; } ?>
    <?php $fold = $state === 'stale'; ?>
    <<?= $fold ? 'details' : 'section' ?> class="ud-group ud-<?= e($state) ?>"<?= $fold ? '' : ' aria-labelledby="ud-' . e($state) . '-t"' ?>>
      <<?= $fold ? 'summary' : 'div' ?> class="ud-group-head"><h3 id="ud-<?= e($state) ?>-t"><?= e($title) ?></h3><span class="ud-count"><?= count($byState[$state]) ?></span><?php if ($fold): ?><span class="ud-fold" aria-hidden="true"><?= ui_icon('chevron-right', 18) ?></span><?php endif; ?></<?= $fold ? 'summary' : 'div' ?>>
      <p class="ud-help"><?= e($help) ?></p>
      <ul class="ud-list">
        <?php foreach ($byState[$state] as $r): ?>
          <li class="ud-row">
            <div class="ud-main">
              <div class="ud-who"><b><?= e((string) ($r['full_name'] ?? 'Solo Parent')) ?></b> <span class="ud-ref ref-no" translate="no"><?= e((string) ($r['reference_no'] ?? '')) ?></span></div>
              <div class="ud-what"><?= e($r['label']) ?><?php if ($r['when_text'] !== ''): ?> · <?= e($r['when_text']) ?><?php endif; ?></div>
              <div class="ud-why"><?= ui_icon('triangle-alert', 14) ?><span><?= e($r['why']) ?> <small>· tried <?= (int) $r['attempts'] ?>×, <?= e($ago((string) $r['sent_at'])) ?> · ending <?= e(substr((string) $r['mobile'], -4)) ?></small></span></div>
            </div>
            <?php if ($r['state'] === 'ready' || $r['state'] === 'stale' || $r['state'] === 'limit'): ?>
              <form method="post" class="ud-one"<?= $r['state'] === 'ready' ? '' : ' onsubmit="return confirm(\'This text may be out of date. Send it anyway?\');"' ?>>
                <?= csrf_field() ?><input type="hidden" name="action" value="retry_one"><input type="hidden" name="log_id" value="<?= (int) $r['id'] ?>">
                <button type="submit" class="btn-outline"><?= $r['state'] === 'ready' ? 'Retry' : 'Send anyway' ?></button>
              </form>
            <?php elseif (!empty($r['application_id'])): ?>
              <a class="btn-outline ud-one" href="<?= e(base_url('admin/application_view.php?id=' . (int) $r['application_id'])) ?>">Open</a>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </<?= $fold ? 'details' : 'section' ?>>
  <?php endforeach; ?>

  <?php if (!$rows): ?>
    <section class="ud-empty"><?= ui_icon('circle-check', 30) ?><b data-i18n>All texts were delivered.</b><span>Texts that fail while the internet is down will appear here.</span></section>
  <?php endif; ?>

  <p class="ud-foot"><a href="<?= e(base_url('admin/sms.php')) ?>">All SMS logs</a> · <a href="<?= e(base_url('admin/expiry_sms.php')) ?>">ID expiry texts never sent</a></p>
</div>
