<?php
/** @var PDO $pdo */
require_once APP_ROOT . '/services/RequirementGuideService.php';
$applyUrl = base_url(!empty($user) ? 'applicant/dashboard.php?section=apply' : 'portal.php?tab=apply');
?>
<nav class="home-actions" aria-label="Solo Parent services">
  <a class="btn-red text-decoration-none" data-i18n href="<?= e($applyUrl) ?>"><?= !empty($user) ? 'Continue Application' : 'Apply for Solo Parent ID' ?></a>
  <a class="btn-outline text-decoration-none" data-i18n href="<?= base_url(!empty($user) ? 'applicant/dashboard.php?section=application' : 'portal.php?tab=status') ?>"><?= !empty($user) ? 'My Applications' : 'Track Application' ?></a>
</nav>
<nav class="home-jump-links" aria-label="Guide sections">
  <a href="#benefits" data-i18n>Benefits</a><a href="#eligibility" data-i18n>Eligibility</a><a href="#requirements" data-i18n>Requirements</a><a href="#how-to-apply" data-i18n>How to Apply</a><a href="<?= base_url('portal.php?tab=help') ?>" data-i18n>Contact &amp; Help</a>
</nav>
<div style="font-size:15px;color:var(--muted);margin-bottom:28px" data-i18n>Everything you need to know before applying: eligibility, benefits, requirements, and how to apply online through e-SoloParentID.</div>

<section class="home-intro" aria-labelledby="home-intro-heading">
  <div class="home-intro-copy">
    <h2 id="home-intro-heading" class="section-title" data-i18n>What is the Solo Parent ID?</h2>
<div class="body-copy" data-i18n>The Solo Parent Identification Card (SPIC) is an official government-issued ID issued by the Municipal Social Welfare and Development Office (MSWDO) to qualified solo parents in the Municipality of Virac, Catanduanes, pursuant to Republic Act No. 8972 (Solo Parents' Welfare Act of 2000), as expanded by Republic Act No. 11861 (Expanded Solo Parents Welfare Act of 2022).</div>
<div class="body-copy" data-i18n>Holding a Solo Parent ID grants access to a range of government benefits and privileges designed to assist solo parents in raising their children. The ID is valid for one year and must be renewed annually at the MSWDO.</div>
  </div>
  <div class="home-intro-illustration">
    <img src="<?= asset('images/solo-parent-benefits-hero.png') ?>"
         alt="A solo parent and child, surrounded by Solo Parent ID benefit icons and a sample ID card">
  </div>
</section>

<div class="info-box" data-i18n>📱 New: Through the e-SoloParentID system, solo parents in Virac can complete the application form, upload the required supporting documents, and track their application online. Follow MSWDO instructions for document review, interviews, and ID claiming.</div>

<section class="home-benefits" aria-labelledby="benefits">
  <h2 id="benefits" class="section-title" data-i18n>Benefits of Having a Solo Parent ID</h2>
  <p class="section-sub" data-i18n>Having a Solo Parent ID provides access to various benefits and support, including:</p>
  <div class="benefit-grid">
    <?php foreach (benefit_cards() as $b): ?>
      <article class="benefit-card">
        <div class="benefit-icon"><?= benefit_icon_svg($b['icon']) ?></div>
        <h3 class="title" data-i18n><?= e($b['title']) ?></h3>
        <p class="desc" data-i18n><?= e($b['desc']) ?></p>
      </article>
    <?php endforeach; ?>
  </div>
</section>

<div id="eligibility" class="section-title" style="margin-bottom:4px" data-i18n>Who is Eligible? (Section 3, RA 8972 / RA 11861)</div>
<div class="section-sub" data-i18n>You may qualify as a solo parent under any of the following circumstances:</div>
<div class="bullet-list" style="margin-bottom:16px">
  <?php foreach (eligibility_list() as $el): ?>
    <div class="bullet-row"><div class="bullet-dot"></div><div data-i18n><b data-i18n><?= e($el['title']) ?></b>: <span data-i18n><?= e($el['desc']) ?></span></div></div>
  <?php endforeach; ?>
</div>
<div class="warn-box"><span data-i18n>💡 The application starts with three short eligibility questions.</span> <a href="<?= e($applyUrl) ?>" data-i18n><?= !empty($user) ? 'Start your application' : 'Create an account to apply' ?></a><span class="m-long" data-i18n> Not sure if you qualify? Visit the MSWDO Office for a personal assessment.</span></div>

<div id="requirements" class="section-title" style="margin-bottom:4px" data-i18n>Required Documents</div>
<div class="section-sub" data-i18n>Open your category below to see the configured requirements for that category. Upload a file for each required document in the application form before you submit; an uploaded file is not verified until MSWDO staff review it, and you may be asked to replace it. Bring originals and photocopies as instructed for document review and your interview.</div>
<div class="home-requirements-hint" data-i18n>Tap a document to see where and how to get it.</div>
<div class="doc-groups home-requirements">
  <?php foreach (required_doc_groups($pdo) as $g): ?>
    <details class="doc-group-card">
      <summary class="title">
        <span data-i18n><?= e($g['title']) ?></span>
        <svg class="requirement-chevron" aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>
      </summary>
      <?php if ($g['items']): ?>
        <ul class="home-requirement-list">
          <?php foreach ($g['items'] as $it): ?>
            <?php
              $docKey = (string) ($it['doc_key'] ?? '');
              // The 2x2 photo has no preparation guide (same as the signed-in guide); every other document opens its guide.
              $guide = $docKey !== '' && $docKey !== 'photo' ? RequirementGuideService::instructions($docKey) : null;
            ?>
            <li<?= $guide ? ' class="has-guide"' : '' ?>>
              <?php if ($guide): ?>
              <details class="home-requirement-guide">
                <summary>
                  <span class="home-requirement-label" data-i18n><?= e($it['label']) ?></span>
                  <span class="home-requirement-meta">
                    <span data-i18n class="home-requirement-badge<?= !empty($it['is_required']) ? ' is-required' : '' ?>"><?= !empty($it['is_required']) ? 'Required' : 'Optional' ?></span>
                    <span class="home-requirement-how" data-i18n>How to get it</span>
                    <svg class="requirement-chevron" aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>
                  </span>
                </summary>
                <div class="home-requirement-guide-body">
                  <?php if (!empty($guide['basis'])): ?><p class="home-guide-basis" data-i18n><?= e($guide['basis']) ?></p><?php endif; ?>
                  <h4 data-i18n>Where to get it</h4>
                  <p data-i18n><?= e($guide['where'] ?? '') ?></p>
                  <?php if (!empty($guide['prepare'])): ?>
                    <h4 data-i18n>What to prepare</h4>
                    <ul><?php foreach ($guide['prepare'] as $item): ?><li data-i18n><?= e($item) ?></li><?php endforeach; ?></ul>
                  <?php endif; ?>
                  <?php if (!empty($guide['steps'])): ?>
                    <h4 data-i18n>How to request it</h4>
                    <ol><?php foreach ($guide['steps'] as $step): ?><li data-i18n><?= e($step) ?></li><?php endforeach; ?></ol>
                  <?php endif; ?>
                  <?php if (!empty($guide['notes'])): ?>
                    <h4 data-i18n>Before you request or pay</h4>
                    <ul><?php foreach ($guide['notes'] as $note): ?><li data-i18n><?= e($note) ?></li><?php endforeach; ?></ul>
                  <?php endif; ?>
                  <?php if (!empty($guide['sources'])): ?>
                    <h4 data-i18n>Official reference</h4>
                    <p class="home-guide-sources"><?php foreach ($guide['sources'] as $label => $url): ?><a href="<?= e($url) ?>" target="_blank" rel="noopener" data-i18n><?= e($label) ?></a> <?php endforeach; ?></p>
                  <?php else: ?>
                    <p class="home-guide-local" data-i18n>Ask MSWDO or the issuing office for the local request procedure.</p>
                  <?php endif; ?>
                  <a class="home-guide-contact" href="<?= e(base_url('portal.php?tab=help')) ?>" data-i18n>Contact MSWDO for help</a>
                </div>
              </details>
              <?php else: ?>
              <span class="home-requirement-label" data-i18n><?= e($it['label']) ?></span>
              <span data-i18n class="home-requirement-badge<?= !empty($it['is_required']) ? ' is-required' : '' ?>"><?= !empty($it['is_required']) ? 'Required' : 'Optional' ?></span>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <div class="item" data-i18n>Contact MSWDO for the requirements for this category.</div>
      <?php endif; ?>
    </details>
  <?php endforeach; ?>
</div>

<div id="how-to-apply" class="section-title" style="margin-bottom:16px" data-i18n>How to Apply via e-SoloParentID</div>
<div class="section-sub" style="margin-bottom:20px" data-i18n>Follow these steps to apply for your Solo Parent ID online through the MSWDO of Virac's e-SoloParentID system:</div>
<ol class="how-steps home-application-steps" aria-label="Application steps">
  <?php foreach (apply_steps_overview() as $st): ?>
    <li class="home-application-step">
      <div class="apply-step-circle" aria-hidden="true"><?= (int) $st['n'] ?></div>
      <div class="home-application-step-copy">
        <h3 data-i18n><?= e($st['title']) ?></h3>
        <p data-i18n><?= e($st['desc']) ?></p>
      </div>
    </li>
  <?php endforeach; ?>
</ol>
<div style="font-size:13px;color:var(--muted);margin-bottom:36px">You may also apply in person at the <?= e(setting('office_name')) ?> office, <?= e(setting('office_address')) ?>, during office hours (<?= e(setting('office_hours')) ?>). Bring original and photocopies of all required documents.</div>

<section class="home-reminders" aria-labelledby="home-reminders-heading">
  <h2 id="home-reminders-heading" class="section-title" data-i18n>Important Reminders</h2>
  <ul class="home-reminders-list">
    <?php foreach (important_reminders() as $r): ?>
      <li data-i18n><?= e($r) ?></li>
    <?php endforeach; ?>
  </ul>
</section>
