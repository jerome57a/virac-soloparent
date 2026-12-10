<?php
require_once __DIR__ . '/Controller.php';
require_once __DIR__ . '/../services/RateLimiter.php';
require_once __DIR__ . '/../services/ApplicationService.php';
require_once __DIR__ . '/../services/CategoryCivilStatus.php';
require_once __DIR__ . '/../services/ApplicationTrackerService.php';
require_once __DIR__ . '/../services/AuthService.php';
require_once __DIR__ . '/../models/Application.php';
require_once __DIR__ . '/../models/Document.php';
require_once __DIR__ . '/../models/Appointment.php';
require_once __DIR__ . '/../services/PublicApplicationTrackingService.php';
require_once __DIR__ . '/../services/ApplicationIntakeService.php';

class ApplicationController extends Controller
{
    /** Dashboard "My Application" section: every application with its progress tracker. */
    public function statusList(array $user, array $applications): array
    {
        $tracker = new ApplicationTrackerService($this->pdo);
        $trackers = [];
        foreach ($applications as $app) {
            $trackers[$app['id']] = $tracker->track($app);
        }
        return ['view' => 'application/status.php', 'data' => [
            'myApplications' => $applications,
            'trackers' => $trackers,
            'applicationDraft' => (new ApplicationService($this->pdo))->draftSummary($user),
        ]];
    }

    /** Where the application wizard lives: inside the applicant dashboard layout. */
    private const APPLY_URL = 'applicant/dashboard.php?section=apply';

    /** Portal "Apply" tab: visitors are asked to log in; signed-in applicants apply from their dashboard. */
    public function apply(?array $user): void
    {
        if (!$user) {
            $this->render('views/applicant/application/login-required.php', ['message' => 'to start your application.']);
            return;
        }
        $this->redirectTo(self::APPLY_URL);
    }

    /** Dashboard "Apply for Solo Parent ID" section: the 4-step wizard. */
    public function applySection(array $user): array
    {
        $service = new ApplicationService($this->pdo);

        // One active application at a time: no new wizard (and no draft actions) while one exists.
        $blocking = $service->blockingApplication($user);
        if ($blocking) {
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                csrf_require();
            }
            return ['view' => 'application/blocked.php', 'data' => ['app' => $blocking]];
        }

        $draft = $service->getDraft($user);
        $errors = [];
        $submitError = null;

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            // A request larger than post_max_size arrives with $_POST and $_FILES emptied by PHP, which would otherwise
            // surface as a generic CSRF failure. Only that case is handled here; every other POST is checked as before.
            if ($this->postExceededLimit()) {
                flash('The files you chose are larger together than this server accepts in one upload (' . format_mb(self::postMaxBytes() / 1048576) . '). Please upload fewer files at a time.');
                $this->redirectTo(self::APPLY_URL);
            }
            csrf_require();
            // Steps 1-2 (Eligibility, Valid ID) are handled first; the form's own steps open once they are done.
            $intro = $this->handleIntroAction($service, $user, $draft);
            if ($intro !== null) {
                [$draft, $errors] = $intro;
            } elseif (ApplicationIntakeService::current($draft) === 'done' || ($_POST['action'] ?? '') === 'discard_draft') {
                [$draft, $errors, $submitError] = $this->handleApplyAction($service, $user, $draft);
            }
        }
        $draftInfo = $service->draftSummary($user);

        $step = (int) $draft['step'];
        $documents = new Document($this->pdo);
        $categories = get_categories($this->pdo);
        $categoryMap = array_column($categories, 'name', 'id');
        $legacyCategoryName = null;
        if ($draft['categoryId'] && !isset($categoryMap[$draft['categoryId']])) {
            $legacy = $this->pdo->prepare('SELECT name FROM categories WHERE id = ? AND is_active = 0');
            $legacy->execute([(int) $draft['categoryId']]);
            $legacyCategoryName = $legacy->fetchColumn() ?: null;
        }
        // A saved draft whose category no longer fits its civil status: the category is asked for again (not saved until they continue).
        $categoryRefit = false;
        $civil = (string) ($draft['civilStatus'] ?? '');
        if ($step === 1 && $civil !== '' && $draft['categoryId'] && isset($categoryMap[$draft['categoryId']]) && empty($errors['circumstance'])) {
            foreach ($categories as $c) {
                if ((int) $c['id'] === (int) $draft['categoryId'] && !CategoryCivilStatus::fits($c, $civil)) {
                    $draft['categoryId'] = null;
                    $categoryRefit = true;
                }
            }
        }
        $categoryDocs = [];
        foreach ($categories as $c) {
            $categoryDocs[$c['id']] = array_map(fn($requirement) => [
                'label' => $requirement['label'],
                'url' => base_url('applicant/dashboard.php?section=requirements&doc=' . rawurlencode($requirement['doc_key'])),
            ], $documents->categoryOnlyRequirements((int) $c['id']));
        }
        $errCount = count($errors);

        $introStep = ApplicationIntakeService::current($draft);
        $intake = new ApplicationIntakeService($this->pdo);
        return ['view' => 'application/create.php', 'data' => [
            'introStep' => $introStep,
            'recentCheck' => $introStep === 'eligibility' && empty($draft['eligibility']) ? $intake->recentAnswers((int) $user['id']) : null,
            'circumstances' => EligibilityService::circumstances(),
            'idLocks' => ApplicationIntakeService::locks($draft),
            'canTypeManually' => ApplicationIntakeService::canTypeManually($draft),
            'readerMissing' => ApplicationIntakeService::readerMissing(), // then the phone reads the ID (Tesseract.js)
            'draft' => $draft,
            'errors' => $errors,
            'submitError' => $submitError,
            'step' => $step,
            'stepMeta' => ApplicationService::STEP_META,
            'stepError' => $errCount === 1 ? 'Please fix the highlighted field before continuing.'
                : ($errCount > 1 ? "Please fix the $errCount highlighted fields before continuing." : ''),
            'categories' => $categories,
            'categoryMap' => $categoryMap,
            'categoryRefit' => $categoryRefit,
            'legacyCategoryName' => $legacyCategoryName,
            'categoryDocs' => $categoryDocs,
            'docDefs' => $service->documentRequirements($draft),
            'catOnlyKeys' => array_column($documents->categoryOnlyRequirements($draft['categoryId']), 'doc_key'),
            'draftSavedAt' => $draftInfo['updatedAt'] ?? null,
            'flashMessage' => take_flash(),
        ]];
    }

    /**
     * Actions of the Eligibility Checker (questions, valid ID, result) and the links back to it. Returns null when the POST is
     * not one of them (the form's own steps handle it); otherwise [draft, errors], redirecting on success.
     * @return ?array{0: array, 1: array}
     */
    private function handleIntroAction(ApplicationService $service, array $user, array $draft): ?array
    {
        $action = (string) ($_POST['action'] ?? '');
        $intake = new ApplicationIntakeService($this->pdo);
        $current = ApplicationIntakeService::current($draft);
        $back = self::APPLY_URL;
        $save = function (array $draft) use ($service, $user, $back): void {
            $service->saveDraft($user, $draft);
            $this->redirectTo($back);
        };

        // Back to the checker from the form (the form's current step is kept as typed): its result, or one of its parts.
        if (isset($_POST['goto_intro'])) {
            $target = (string) $_POST['goto_intro'];
            if (ctype_digit((string) ($_POST['wizard_step'] ?? '')) && (int) $_POST['wizard_step'] === (int) $draft['step'] && $current === 'done') {
                $draft = $service->collectStepInput((int) $draft['step'], $draft, $_POST);
            }
            $questionsPassed = !empty($draft['eligibility']) && empty($draft['eligibility']['stopped']);
            $idSettled = !ValidIdVerificationService::enabled() || in_array($draft['validId']['status'] ?? null, ['verified', 'manual'], true);
            if ($target === 'eligibility' || ($target === 'valid_id' && $questionsPassed && ValidIdVerificationService::enabled())
                || ($target === 'passed' && $questionsPassed && $idSettled)) {
                $draft['intro'] = $target;
                $draft['introReview'] = true; // shows the saved answer or result with Continue, instead of asking again
            }
            $save($draft);
        }
        if ($current === 'done' && !in_array($action, ['intro_continue'], true)) {
            return null;
        }
        if ($action === 'save_draft') {
            $service->saveDraft($user, $draft);
            flash('Your application draft is saved. Continue it any time from your dashboard or the Apply tab.');
            $this->redirectTo('applicant/dashboard.php?section=application');
        }
        if ($action === 'discard_draft') {
            return null;
        }

        switch ($action) {
            case 'elig_submit':
                $answers = (new EligibilityService($this->pdo))->normalizeAnswers($_POST);
                if ((new EligibilityService($this->pdo))->missingAnswers($answers)) {
                    return [$draft, ['eligibility' => 'Please answer all three questions to continue.']];
                }
                unset($draft['introReview'], $draft['eligibilityEdit']);
                [$draft] = $intake->applyAnswers($user, $draft, $answers);
                $save($draft);
                break;
            case 'elig_use_saved':
                $recent = $intake->recentAnswers((int) $user['id']);
                if ($recent) {
                    unset($draft['introReview'], $draft['eligibilityEdit']);
                    [$draft] = $intake->applyAnswers($user, $draft, $recent['answers'], (int) $recent['id'], (string) $recent['checkedAt']);
                }
                $save($draft);
                break;
            case 'elig_change':
                $draft['eligibilityEdit'] = true;
                unset($draft['introReview']);
                $draft['intro'] = 'eligibility';
                $save($draft);
                break;
            case 'intro_continue':
                // From a step shown again through the step bar: go on without changing anything.
                unset($draft['introReview'], $draft['eligibilityEdit']);
                if ($current === 'eligibility' && !empty($draft['eligibility']) && empty($draft['eligibility']['stopped'])) {
                    $draft['intro'] = ApplicationIntakeService::afterEligibility($draft);
                } elseif ($current === 'valid_id' && in_array($draft['validId']['status'] ?? null, ['verified', 'manual'], true)) {
                    $draft['intro'] = 'passed';
                }
                $save($draft);
                break;
            case 'checker_continue':
                // "You're eligible" → the application form (Step 1 of 4, or the step they were on when they came back).
                if ($current === 'passed') {
                    $draft['intro'] = 'done';
                }
                $save($draft);
                break;
            case 'id_verify':
                if ($current !== 'valid_id') {
                    $save($draft);
                }
                if (empty($_POST['id_consent'])) {
                    return [$draft, ['valid_id' => 'Tick the box to agree that MSWDO stores this ID photo for your application.']];
                }
                $file = null;
                foreach (['valid_id_camera', 'valid_id_upload'] as $input) {
                    if (isset($_FILES[$input]) && is_array($_FILES[$input]) && ($_FILES[$input]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                        $file = $_FILES[$input];
                    }
                }
                if ($file === null) {
                    return [$draft, ['valid_id' => 'Take a photo of your ID or choose a photo to upload.']];
                }
                // On a server without Tesseract the phone reads the photo first (public/js/valid-id.js) and sends the text with it;
                // when the phone could not load its reader either, typing the details is allowed.
                $phoneText = null;
                if (ApplicationIntakeService::readerMissing()) {
                    $phoneText = is_string($_POST['id_phone_text'] ?? null) ? $_POST['id_phone_text'] : null;
                    if (($_POST['id_phone_reader'] ?? '') !== 'read') { // the phone could not load the reader, or JavaScript is off
                        $draft['validId']['phoneReaderFailed'] = true;
                    }
                }
                [$draft, $uploadError] = $intake->verifyId($user, $draft, (string) ($_POST['id_type'] ?? ''), $file, $service->draftDir((int) $user['id']), $service->files(), $phoneText);
                if ($uploadError !== null) {
                    return [$draft, ['valid_id' => $uploadError]];
                }
                unset($draft['introReview']);
                $save($draft);
                break;
            case 'id_again':
                // Use a different photo or ID. Failed tries keep counting.
                $draft['validId']['status'] = null;
                $draft['validId']['result'] = null;
                $draft['intro'] = 'valid_id';
                unset($draft['introReview']);
                $save($draft);
                break;
            case 'id_manual':
                if (ApplicationIntakeService::canTypeManually($draft)) {
                    $draft['validId']['status'] = 'manual';
                    $draft['intro'] = 'passed';
                    $draft['fullName'] = (string) $user['full_name'];
                    audit_log($this->pdo, (int) $user['id'], $user['full_name'], $user['role'], 'Valid ID Check', 'user', (int) $user['id'], 'Details typed manually after ' . (int) ($draft['validId']['tries'] ?? 0) . ' failed tries');
                }
                $save($draft);
                break;
        }
        return [$draft, []];
    }

    /** php.ini post_max_size in bytes; 0 means no limit (or an unreadable value). */
    private static function postMaxBytes(): int
    {
        $value = trim((string) ini_get('post_max_size'));
        if ($value === '' || !is_numeric(substr($value, 0, 1))) {
            return 0;
        }
        $bytes = (float) $value;
        switch (strtolower(substr($value, -1))) {
            case 'g':
                $bytes *= 1024;
                // no break
            case 'm':
                $bytes *= 1024;
                // no break
            case 'k':
                $bytes *= 1024;
        }
        return $bytes > 0 ? (int) $bytes : 0;
    }

    /** True when this POST was larger than post_max_size, so PHP discarded its $_POST and $_FILES. */
    private function postExceededLimit(): bool
    {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        $limit = self::postMaxBytes();
        return $length > 0 && $limit > 0 && $length > $limit && empty($_POST) && empty($_FILES);
    }

    /**
     * Stages each file chosen in application_file[<doc_key>] through ApplicationService::attachDocument()
     * (type, real content, size). Choosing a file for a requirement that already has one replaces it.
     */
    private function attachUploads(ApplicationService $service, array $user, array $draft): array
    {
        $files = $_FILES['application_file'] ?? null;
        if (!is_array($files) || !is_array($files['name'] ?? null)) {
            return $draft;
        }
        // A real form has one input per requirement; a forged one with thousands of keys is not processed past a cap.
        foreach (array_slice($files['name'], 0, 50, true) as $docKey => $name) {
            $error = $files['error'][$docKey] ?? UPLOAD_ERR_NO_FILE;
            if (!is_string($docKey) || $error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $draft = $service->attachDocument($user, $draft, $docKey, [
                'name' => $name,
                'type' => $files['type'][$docKey] ?? '',
                'tmp_name' => $files['tmp_name'][$docKey] ?? '',
                'error' => $error,
                'size' => $files['size'][$docKey] ?? 0,
            ]);
        }
        return $draft;
    }

    /** @return array{0: array, 1: array, 2: ?string} [draft, errors, submitError] -- redirects on every action that succeeds. */
    private function handleApplyAction(ApplicationService $service, array $user, array $draft): array
    {
        $action = isset($_POST['goto_step']) ? 'goto' : (string) ($_POST['action'] ?? '');
        $step = (int) $draft['step'];
        $applyUrl = self::APPLY_URL;

        // Step 3 stages the files chosen on the Documents form before anything else happens to the draft.
        // A rejected file keeps the applicant on the step with the reason (Continue reports it through
        // validateStep(3)); every other action stays put rather than silently dropping the file.
        if ($step === 3 && (int) ($_POST['wizard_step'] ?? 0) === 3 && in_array($action, ['continue', 'back', 'goto', 'save_draft', 'upload'], true)) {
            $draft = $service->collectStepInput(3, $draft, $_POST);
            $draft['docErrors'] = [];
            $draft = $this->attachUploads($service, $user, $draft);
            if ($draft['docErrors'] && $action !== 'continue') {
                $service->saveDraft($user, $draft); // keeps the files that were accepted
                return [$draft, $service->documentErrors($draft, false), null];
            }
        }

        switch ($action) {
            case 'upload':
                // "Upload files": save what was chosen and stay on the Documents step.
                $service->saveDraft($user, $draft);
                flash('Your files are saved with your draft. Submit your application once every required document is uploaded.');
                $this->redirectTo($applyUrl);
                return [$draft, [], null];

            case 'continue':
                $draft = $service->collectStepInput($step, $draft, $_POST);
                $errors = $service->validateStep($step, $draft);
                if (!$errors) {
                    $draft['step'] = min(4, $step + 1);
                }
                $service->saveDraft($user, $draft, $step === 1);
                if (!$errors) {
                    $this->redirectTo($applyUrl);
                }
                return [$draft, $errors, null];

            case 'save_draft':
                // Keep what's on the current step as-is (no validation) and leave.
                $service->saveDraft($user, $service->collectStepInput($step, $draft, $_POST), $step === 1);
                audit_log($this->pdo, (int) $user['id'], $user['full_name'], $user['role'], 'Application Draft Saved', 'user', (int) $user['id'], 'Step ' . $step);
                flash('Your application draft is saved. Continue it any time from your dashboard or the Apply tab.');
                $this->redirectTo('applicant/dashboard.php?section=application');
                return [$draft, [], null];

            case 'discard_draft':
                $service->clearDraft($user);
                audit_log($this->pdo, (int) $user['id'], $user['full_name'], $user['role'], 'Application Draft Discarded', 'user', (int) $user['id'], 'Draft and its uploaded files deleted (was at step ' . $step . ')');
                flash('Your application draft was discarded.');
                $this->redirectTo($applyUrl);
                return [$draft, [], null];

            case 'back':
                $draft = $service->collectStepInput($step, $draft, $_POST);
                $draft['step'] = max(1, $step - 1);
                break;

            case 'goto':
                $n = (int) ($_POST['goto_step'] ?? $_POST['n'] ?? 0);
                $draft = $service->navigateToStep($draft, $n, $_POST);
                break;

            case 'add_child':
                $draft = $service->collectStepInput(2, $draft, $_POST);
                $draft['children'][] = ['name' => '', 'birthdate' => '', 'disability' => false];
                break;

            case 'remove_child':
                $draft = $service->collectStepInput(2, $draft, $_POST);
                $idx = (int) ($_POST['idx'] ?? -1);
                if (count($draft['children']) > 1 && isset($draft['children'][$idx])) {
                    array_splice($draft['children'], $idx, 1);
                }
                break;

            case 'submit':
                $draft = $service->collectStepInput(4, $draft, $_POST);
                $invalid = $service->firstInvalidStep($draft);
                if ($invalid) {
                    $draft['step'] = $invalid['step'];
                    $service->saveDraft($user, $draft);
                    return [$draft, $invalid['errors'], null];
                }
                try {
                    $service->submit($user, $draft);
                    $this->redirectTo('applicant/dashboard.php?section=application');
                } catch (ApplicationDocumentsException $e) {
                    // A required file is missing, invalid or gone: nothing was created; back to the Documents step.
                    $draft['step'] = 3;
                    $service->saveDraft($user, $draft);
                    return [$draft, $e->errors, null];
                } catch (DomainException $e) {
                    flash($e->getMessage());
                    $this->redirectTo($applyUrl); // shows the "you already have an application" page, or step 1-2 when they are not finished
                } catch (Throwable $e) {
                    error_log('Application submission failed: ' . $e->getMessage());
                    $service->saveDraft($user, $draft);
                    return [$draft, [], 'Something went wrong while submitting your application. Your draft is saved -- please try again.'];
                }
                return [$draft, [], null];

            default:
                return [$draft, [], null];
        }

        $service->saveDraft($user, $draft, $step === 1);
        $this->redirectTo($applyUrl);
        return [$draft, [], null];
    }

    /** Portal "My Applications" tab. */
    public function myApplications(?array $user): void
    {
        if (!$user) {
            $this->render('views/applicant/application/login-required.php', ['message' => 'to view your applications.', 'linkText' => 'log in']);
            return;
        }
        $this->render('views/applicant/application/my-applications.php', [
            'apps' => (new Application($this->pdo))->forUser((int) $user['id']),
        ]);
    }

    /**
     * Portal "Check Status" tab: reference-only public lookup; no name, dates only, not indexed or cached.
     * Failed lookups remain limited per IP.
     */
    public function publicStatus(): void
    {
        send_no_index_headers();
        $query = is_string($_GET['ref'] ?? null) ? mb_substr(trim($_GET['ref']), 0, 40) : '';
        $result = null;
        $error = '';
        if (array_key_exists('ref', $_GET)) {
            $limiter = new RateLimiter($this->pdo);
            if ($query === '') {
                $error = 'Enter your application reference number.';
            } elseif ($limiter->tooMany('status_ip', RateLimiter::clientIp())) {
                $error = 'Too many unsuccessful lookups. Please try again in 15 minutes.';
            } else {
                $app = (new Application($this->pdo))->findByReference($query);
                if ($app) {
                    $applicationId = (int) $app['id'];
                    $result = PublicApplicationTrackingService::summarize($app,
                        (new Application($this->pdo))->history($applicationId),
                        (new Appointment($this->pdo))->interviewFor($applicationId),
                        (new IdReleaseService($this->pdo))->scheduleFor($applicationId),
                        $app['status'] === 'ID Released' ? (new Application($this->pdo))->latestRenewalFor($applicationId) : null);
                } else {
                    $limiter->hit('status_ip', RateLimiter::clientIp());
                    $error = 'No application matches that reference number.';
                }
            }
        }
        $this->render('views/home/status.php', [
            'user' => (new AuthService($this->pdo))->currentUser(),
            'query' => $query,
            'result' => $result,
            'error' => $error,
        ]);
    }
}
