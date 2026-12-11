<?php
/**
 * Renew an existing Solo Parent ID (one page). The form opens before expiry so the Solo Parent can prepare it, can be submitted from
 * the expiration date, and closes after the renewal period (then a new application is needed). The Solo Parent may update civil
 * status and children; every renewal is followed by an interview.
 *
 * @var ?array  $renewalSource      the current released ID, with its children
 * @var ?array  $renewalInProgress  a renewal already being processed
 * @var ?array  $renewalWindow      RenewalService::window()
 * Form only (window open): $draft, $errors, $submitError, $docDefs, $renewalPlan, $flashMessage, $childOnDate
 */
$fmt = fn(?string $d) => $d ? format_date_long($d) : '—';
?>
<?php require_once APP_ROOT . '/includes/icons.php'; ?>
<link rel="stylesheet" href="<?= public_asset('css/children.css') ?>">
<link rel="stylesheet" href="<?= public_asset('css/intake.css') ?>">
<?php if (!$renewalSource): ?>
  <div class="info-box" data-i18n>You need a released ID before renewing. <a href="?section=application" data-i18n>View My Application</a>.</div>
<?php else: $w = $renewalWindow; $today = date('Y-m-d'); ?>
  <div class="review-card">
    <div class="review-card-head"><div class="title" data-i18n>Renew your Solo Parent ID</div>
      <?php if ($w['closed']): ?><span class="status-pill" style="background:#fde8e8;color:#a51c1c" data-i18n>Renewal period ended</span>
      <?php elseif ($w['submitOpen']): ?><span class="status-pill" style="background:#dcf3e2;color:#1c7a3f" data-i18n>Ready to submit</span>
      <?php else: ?><span class="status-pill" style="background:#f1f1f1;color:#555" data-i18n>Not open yet</span><?php endif; ?>
    </div>
    <div class="review-grid">
      <div class="review-row"><div class="k" data-i18n>ID number</div><div class="v ref-no" translate="no"><?= e(id_number($renewalSource)) ?></div></div>
      <div class="review-row"><div class="k" data-i18n>Name</div><div class="v"><?= e($renewalSource['full_name']) ?></div></div>
      <div class="review-row"><div class="k" data-i18n>Category</div><div class="v"><?= e($renewalSource['category_name']) ?></div></div>
      <div class="review-row"><div class="k" data-i18n>ID expires</div><div class="v"><b><?= e($fmt($w['expiresAt'])) ?></b></div></div>
    </div>
    <?php if ($w['expiresAt']): ?>
      <ol class="renewal-timeline" aria-label="Renewal dates" style="list-style:none;display:flex;flex-wrap:wrap;gap:8px;padding:0;margin:14px 0 0">
        <?php foreach ([
            ['Renew online', 'from ' . $fmt($w['submitFrom']) . ' (the day your ID expires)', $w['submitOpen']],
            ['Renewal closes', $fmt($w['closesOn']) . ' — then apply again', $w['closed']],
        ] as $i => [$title, $when, $current]): ?>
          <li style="flex:1 1 180px;border:1px solid var(--border, #d9e1ec);border-radius:10px;padding:8px 10px;<?= $current ? 'border-color:#1b3a6b;box-shadow:0 0 0 2px rgba(27,58,107,.15);' : '' ?>">
            <div style="font-size:12px;color:var(--muted)">Step <?= $i + 1 ?></div>
            <div style="font-weight:700;color:var(--ink)" data-i18n><?= e($title) ?></div>
            <div class="small" style="color:var(--muted)"><?= e($when) ?></div>
          </li>
        <?php endforeach; ?>
      </ol>
    <?php endif; ?>
  </div>

  <?php if ($renewalInProgress): ?>
    <div class="info-box" data-i18n>Renewal <?= e($renewalInProgress['reference_no']) ?> is already being processed. <a href="?section=renewal&amp;type=status" data-i18n>View Renewal Status</a>.</div>
  <?php elseif ($w['closed']): ?>
    <div class="review-card">
      <div class="review-card-head"><div class="title" data-i18n>The renewal period has ended</div></div>
      <p data-i18n>Your ID expired on <?= e($fmt($w['expiresAt'])) ?>, more than <?= (int) $w['graceDays'] ?> days ago, so it can no longer be renewed. Please apply again as a new application: you will submit the full set of documents and have an interview.</p>
      <a href="?section=apply" class="btn-navy text-decoration-none" style="display:inline-block" data-i18n>Apply for a Solo Parent ID</a>
    </div>
  <?php elseif (!$w['open']): ?>
    <div class="info-box" data-i18n>Renewal opens on <b><?= e($fmt($w['opensOn'])) ?></b>, the day your ID expires. Log in on that day to renew.</div>
  <?php elseif (empty($renewalPlan['configured'])): ?>
    <div class="info-box" data-i18n>Renewal requirements for your category are not configured yet. <a href="?section=help" data-i18n>Contact MSWDO for the correct renewal documents</a>.</div>
  <?php else: $childOnDate = $childOnDate ?? $today; $kids = $draft['children'] ?: [['name' => '', 'birthdate' => '']]; ?>
    <?php if ($flashMessage): ?><div class="info-box" role="status"><?= e($flashMessage) ?></div><?php endif; ?>
    <?php if ($submitError): ?><div class="auth-error" role="alert"><?= e($submitError) ?></div><?php endif; ?>
    <?php foreach ($errors as $message): ?><div class="auth-error" role="alert"><?= e($message) ?></div><?php endforeach; ?>

    <form method="post" enctype="multipart/form-data" class="d-flex flex-column gap-3" id="renewal-form">
      <?= csrf_field() ?>

      <section class="review-card d-flex flex-column gap-2">
        <h2 class="font-heading" style="font-size:19px;margin:0" data-i18n>1. Your contact details</h2>
        <div class="field-grid">
          <label class="user-label" data-i18n>Barangay<input class="form-control" name="barangay" maxlength="100" required value="<?= e($draft['barangay']) ?>"></label>
          <label class="user-label" data-i18n>Complete address<input class="form-control" name="address" maxlength="255" required value="<?= e($draft['address']) ?>"></label>
          <label class="user-label" data-i18n>Confirmed mobile<input class="form-control" readonly value="<?= e($draft['contact']) ?>"><span class="opt" data-i18n>Change your number on My Profile.</span></label>
          <label class="user-label" data-i18n>Email (optional)<input class="form-control" type="email" name="email" maxlength="150" value="<?= e($draft['email']) ?>"></label>
        </div>
      </section>

      <section class="review-card d-flex flex-column gap-2">
        <h2 class="font-heading" style="font-size:19px;margin:0" data-i18n>2. Civil status</h2>
        <div class="review-row"><div class="k" data-i18n>Civil status</div><div class="v"><b><?= e((string) ($draft['civilStatus'] ?? '') !== '' ? $draft['civilStatus'] : '—') ?></b></div></div>
        <div class="small text-muted" data-i18n>Kept from your Solo Parent ID and cannot be changed in a renewal. If it has changed, tell MSWDO at your interview.</div>
      </section>

      <?php // "Confirm your situation" (RenewalService::CONFIRMATIONS): a "No" never blocks; it is flagged for MSWDO. ?>
      <section class="review-card renewal-confirm<?= !empty($errors['confirm']) ? ' has-error' : '' ?>" id="renewal-confirm" aria-labelledby="renewal-confirm-title">
        <div class="renewal-confirm-head">
          <span class="renewal-confirm-icon" aria-hidden="true"><?= ui_icon('clipboard-check', 20) ?></span>
          <div>
            <h2 class="font-heading" id="renewal-confirm-title" style="font-size:19px;margin:0" data-i18n>3. Confirm your situation</h2>
            <p class="small mb-0" style="color:var(--muted)" data-i18n>Answer both. A "No" does not stop your renewal: MSWDO checks it with you at your interview.</p>
          </div>
        </div>
        <?php if (!empty($errors['confirm'])): ?>
          <p class="renewal-confirm-error" role="alert"><?= ui_icon('triangle-alert', 16) ?><span data-i18n><?= e($errors['confirm']) ?></span></p>
        <?php endif; ?>
        <?php $n = 0; foreach ([
            'stillVirac' => ['Do you still live in Virac, Catanduanes?', null],
            'sameSituation' => ['Is your situation still the same as on your Solo Parent ID?', $renewalSource['category_name']],
        ] as $key => [$question, $category]): $n++; ?>
          <div class="renewal-confirm-q" role="radiogroup" aria-labelledby="renewal-q-<?= $key ?>">
            <div class="renewal-confirm-row">
              <span class="intake-q-no" aria-hidden="true"><?= $n ?></span>
              <div class="renewal-confirm-text" id="renewal-q-<?= $key ?>">
                <span class="renewal-confirm-title" data-i18n><?= e($question) ?></span>
                <?php if ($category): ?><small><span data-i18n>Category on your ID:</span> <b data-i18n><?= e($category) ?></b></small><?php endif; ?>
              </div>
              <div class="renewal-choices">
                <?php foreach (['Yes' => 'circle-check', 'No' => 'info'] as $choice => $icon): ?>
                  <label class="renewal-choice is-<?= strtolower($choice) ?>">
                    <input type="radio" name="<?= $key ?>" value="<?= $choice ?>" <?= ($draft[$key] ?? '') === $choice ? 'checked' : '' ?> required>
                    <span><?= ui_icon($icon, 16) ?><b data-i18n><?= $choice ?></b></span>
                  </label>
                <?php endforeach; ?>
              </div>
            </div>
            <p class="renewal-confirm-note"><?= ui_icon('info', 16) ?><span data-i18n>MSWDO will check this at your interview.</span></p>
          </div>
        <?php endforeach; ?>
        <script>
          // The same as the CSS :has() rules, for browsers without :has (older Android Chrome): mark answered questions and a "No".
          (() => {
            const box = document.getElementById('renewal-confirm');
            const sync = () => {
              let open = 0;
              box.querySelectorAll('.renewal-confirm-q').forEach(q => {
                const picked = q.querySelector('input:checked');
                q.classList.toggle('is-answered', !!picked);
                q.classList.toggle('is-no', !!picked && picked.value === 'No');
                q.classList.toggle('is-yes', !!picked && picked.value === 'Yes');
                if (!picked) open++;
              });
              box.classList.toggle('is-complete', open === 0);
            };
            box.addEventListener('change', sync);
            sync();
          })();
        </script>
      </section>

      <section class="review-card d-flex flex-column gap-2">
        <h2 class="font-heading" style="font-size:19px;margin:0" data-i18n>4. Your children</h2>
        <p class="small mb-1" style="color:var(--muted)" data-i18n>List the children living with you and depending on you, who are unmarried and unemployed. A child qualifies when <b>22 years old or younger</b>. At least one child must qualify.</p>
        <div data-child-rules data-on-date="<?= e($childOnDate) ?>" data-max="<?= (int) SoloParentChildRules::MAX_AGE ?>" data-no-pwd>
          <div id="renewal-children" class="d-flex flex-column gap-2">
            <?php foreach ($kids as $i => $child): ?>
              <div class="cr-row js-child renewal-child">
                <div class="row g-2 align-items-end">
                  <label class="col-12 col-md-6 user-label mb-0" data-i18n>Child's full name<input class="form-control" name="children[<?= $i ?>][name]" maxlength="150" value="<?= e((string) ($child['name'] ?? '')) ?>"></label>
                  <label class="col-7 col-md-4 user-label mb-0" data-i18n>Birthdate<input class="form-control js-child-birth" type="date" max="<?= e($today) ?>" name="children[<?= $i ?>][birthdate]" value="<?= e((string) ($child['birthdate'] ?? '')) ?>"></label>
                  <div class="col-5 col-md-2 text-md-end"><button type="button" class="btn-outline js-child-remove" style="padding:4px 10px;font-size:12px" data-i18n>Remove</button></div>
                </div>
                <div class="cr-live js-child-live" role="status"></div>
              </div>
            <?php endforeach; ?>
          </div>
          <button type="button" id="renewal-add-child" class="btn-outline align-self-start mt-2" style="font-size:13px" data-i18n>+ Add a child</button>
          <div class="cr-none js-child-none mt-2" role="alert" hidden>
            <?= ui_icon('triangle-alert', 22) ?>
            <div><b data-i18n>No child qualifies, so a Solo Parent ID cannot be issued (RA 11861).</b><span data-i18n>Add a child who is 22 or younger. If you need help, contact MSWDO.</span></div>
          </div>
        </div>
      </section>

      <section class="review-card d-flex flex-column gap-2">
        <h2 class="font-heading" style="font-size:19px;margin:0" data-i18n>5. Documents</h2>
        <?php if ($renewalPlan['retained']): ?>
          <div class="small fw-semibold" style="color:var(--ink)" data-i18n>Kept from your current ID (no need to upload again)</div>
          <?php foreach ($renewalPlan['retained'] as $item): ?>
            <div class="review-row"><div class="k" data-i18n><?= e($item['label']) ?></div><div class="v small" data-i18n>Accepted on file. <?= !empty($item['expires_at']) ? 'Valid until ' . e(format_date_long($item['expires_at'])) : '' ?></div></div>
          <?php endforeach; ?>
        <?php endif; ?>
        <div class="small fw-semibold mt-2" style="color:var(--ink)" data-i18n>Upload for this renewal</div>
        <?php foreach ($docDefs as $item):
          $uploaded = $draft['documents'][$item['doc_key']] ?? null;
          $inputId = 'renewal-file-' . e($item['doc_key']);
        ?>
          <div class="user-label" style="border-left:3px solid var(--border, #d9e1ec);padding-left:10px">
            <label class="form-label mb-1" for="<?= $inputId ?>"><strong><?= e($item['label']) ?></strong> <span class="opt"><?= e($item['reason']) ?></span></label>
            <?php if ($uploaded): ?><p class="small mb-1"><span data-i18n>Selected file:</span> <?= e($uploaded['original_name']) ?></p><?php endif; ?>
            <input class="form-control" type="file" id="<?= $inputId ?>" name="renewal_file[<?= e($item['doc_key']) ?>]" accept=".png,.jpg,.jpeg,image/png,image/jpeg">
            <span class="opt" data-i18n><?= $uploaded ? 'Choose another file only to replace it.' : 'Choose a file to upload.' ?> PNG, JPG or JPEG, up to <?= e((string) document_rules()['max_mb']) ?> MB.</span>
          </div>
        <?php endforeach; ?>
      </section>

      <section class="review-card d-flex flex-column gap-2">
        <h2 class="font-heading" style="font-size:19px;margin:0" data-i18n>6. What happens next</h2>
        <ol class="small mb-0" style="color:var(--ink);padding-left:18px">
          <li data-i18n>MSWDO staff check your documents.</li>
          <li data-i18n><b>You have an interview</b> at the MSWDO office, so MSWDO can confirm you still qualify as a Solo Parent. MSWDO sets the date and time; you can choose another day in your account.</li>
          <li class="renewal-bring-id-item" data-i18n><b>Bring your current Solo Parent ID and a valid ID</b> to the interview. MSWDO checks your ID; if you lost it, tell the staff and bring an affidavit of loss if you have one.</li>
          <li data-i18n>After a successful interview your renewal is approved and MSWDO schedules the release of your new ID. Only you can receive it.</li>
        </ol>
        <label class="d-flex align-items-start gap-2 mt-2" style="font-size:14px;color:var(--ink);cursor:pointer" data-i18n><input type="checkbox" name="consent" value="1" <?= !empty($draft['consent']) ? 'checked' : '' ?> required style="margin-top:3px;width:18px;height:18px;flex:0 0 auto"> <span>The details above are true, and I agree that MSWDO checks that I still qualify as a Solo Parent at an interview.</span></label>
      </section>

      <div class="d-flex flex-wrap gap-2 align-items-center">
        <button type="submit" name="action" value="save_draft" formnovalidate class="btn-outline" data-i18n>Save draft</button>
        <button type="submit" name="action" value="submit" class="btn-navy js-child-submit" <?= $w['submitOpen'] ? '' : 'disabled aria-disabled="true" title="You can submit from ' . e($fmt($w['submitFrom'])) . '"' ?> data-i18n>Submit Renewal</button>
        <?php if (!$w['submitOpen']): ?><span class="small" style="color:var(--muted)" data-i18n>Submit opens on <?= e($fmt($w['submitFrom'])) ?>.</span><?php endif; ?>
      </div>
      <p class="cr-why js-child-why" hidden><?= ui_icon('lock', 14) ?><span data-i18n>Submit unlocks when at least one child qualifies.</span></p>
    </form>

    <template id="renewal-child-template">
      <div class="cr-row js-child renewal-child">
        <div class="row g-2 align-items-end">
          <label class="col-12 col-md-6 user-label mb-0">Child's full name<input class="form-control" data-field="name" maxlength="150"></label>
          <label class="col-7 col-md-4 user-label mb-0">Birthdate<input class="form-control js-child-birth" type="date" max="<?= e($today) ?>" data-field="birthdate"></label>
          <div class="col-5 col-md-2 text-md-end"><button type="button" class="btn-outline js-child-remove" style="padding:4px 10px;font-size:12px">Remove</button></div>
        </div>
        <div class="cr-live js-child-live" role="status"></div>
      </div>
    </template>
    <script src="<?= public_asset('js/child-rules.js') ?>" defer></script>
    <script>
      (() => {
        const list = document.getElementById('renewal-children'), tpl = document.getElementById('renewal-child-template');
        const box = document.querySelector('[data-child-rules]');
        const refresh = () => { if (window.ChildRules) window.ChildRules.refresh(box); };
        const renumber = () => list.querySelectorAll('.renewal-child').forEach((row, i) => {
          row.querySelectorAll('[data-field], [name^="children["]').forEach(el => {
            const field = el.dataset.field || el.name.replace(/^children\[\d+\]\[(\w+)\]$/, '$1');
            el.dataset.field = field; el.name = 'children[' + i + '][' + field + ']';
          });
        });
        document.getElementById('renewal-add-child').addEventListener('click', () => {
          list.appendChild(tpl.content.cloneNode(true)); renumber(); refresh();
          if (window.ViracI18n) window.ViracI18n.refresh();
          list.lastElementChild.querySelector('[data-field="name"]').focus();
        });
        list.addEventListener('click', e => {
          if (!e.target.classList.contains('js-child-remove')) return;
          if (list.querySelectorAll('.renewal-child').length === 1) { e.target.closest('.renewal-child').querySelectorAll('input').forEach(i => { if (i.type === 'checkbox') i.checked = false; else i.value = ''; }); }
          else { e.target.closest('.renewal-child').remove(); renumber(); }
          refresh();
        });
        renumber();
      })();
    </script>
  <?php endif; ?>
<?php endif; ?>
