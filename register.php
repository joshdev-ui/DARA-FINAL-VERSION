<?php
// Public customer sign-up: one form, then the customer is signed in straight away.
// Staff accounts are created by the Admin instead.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/auth.php';

$errors = [];
$fieldErrors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $ip = client_ip();
    if (!rate_limit_check('signup:' . $ip, 5, 600)) {
        security_log('rate_limit_signup');
        $errors[] = 'Too many signup attempts. Please wait a few minutes and try again.';
    }
    // Only strings are accepted: anything else in place of a field counts as empty.
    $_POST = array_map(static fn($v) => is_string($v) ? $v : '', $_POST);

    $first = trim($_POST['first_name'] ?? '');
    $last  = trim($_POST['last_name'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $phone = trim($_POST['phone'] ?? '');
    $pass  = $_POST['password'] ?? '';
    $pass2 = $_POST['password2'] ?? '';
    $consent = ($_POST['privacy_consent'] ?? '') === '1';

    if ($first === '' || $last === '') {
        $errors[] = 'First name and last name are required.';
        if ($first === '') $fieldErrors['first_name'] = true;
        if ($last === '')  $fieldErrors['last_name']  = true;
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
        $fieldErrors['email'] = true;
    }
    if ($phone !== '' && !preg_match('/^0\d{10}$/', $phone)) {
        $errors[] = 'Phone must be 11 digits, starting with 0';
        $fieldErrors['phone'] = true;
    }
    if ($weak = password_problem($pass, $first, $last, $email)) {
        $errors[] = $weak;
        $fieldErrors['password'] = true;
    }
    if ($pass !== $pass2) {
        $errors[] = 'Passwords do not match.';
        $fieldErrors['password2'] = true;
    }
    if (!$consent) {
        $errors[] = 'Please read and agree to the Data Privacy Notice before creating an account.';
        $fieldErrors['privacy_consent'] = true;
    }

    if (!$errors) {
        $exists = db()->prepare('SELECT 1 FROM users WHERE email = :email');
        $exists->execute(['email' => $email]);
        if ($exists->fetch()) {
            $errors[] = 'That email is already registered.';
            $fieldErrors['email'] = true;
        } else {
            $hasPrivacyCol = (bool) db()->query(
                "SELECT 1 FROM information_schema.columns
                  WHERE table_schema = 'public' AND table_name = 'users' AND column_name = 'privacy_accepted_at'"
            )->fetchColumn();

            if ($hasPrivacyCol) {
                $ins = db()->prepare(
                    "INSERT INTO users (role, first_name, last_name, email, phone, password_hash, privacy_accepted_at)
                     VALUES ('customer', :f, :l, :e, :p, :h, now()) RETURNING id"
                );
            } else {
                $ins = db()->prepare(
                    "INSERT INTO users (role, first_name, last_name, email, phone, password_hash)
                     VALUES ('customer', :f, :l, :e, :p, :h) RETURNING id"
                );
            }
            $ins->execute([
                'f' => $first,
                'l' => $last,
                'e' => $email,
                'p' => $phone !== '' ? $phone : null,
                'h' => $hash = hash_password($pass),
            ]);
            $newId = $ins->fetchColumn();

            start_user_session($newId, 'customer', $hash);
            security_log('signup');
            flash_set('ok', 'Account created. Welcome to DARA, ' . $first . '!');
            redirect('/');
        }
    }
}

$title = 'Sign up';
$loggedInUser = current_user();

require __DIR__ . '/partials/head.php';
?>
<section class="auth-stage" aria-labelledby="signup-title">
    <div class="auth-shell">
        <div class="auth-visual">
            <img class="auth-visual-photo"
                 src="<?= url('/assets/images/5824542.jpg') ?>"
                 alt="Walnut armchair with woven upholstery and striped cushion"
                 loading="eager">
        </div>

        <div class="auth-panel">
            <div class="auth-panel-head">
                <h1 id="signup-title">Create an account</h1>
            </div>

            <?php if ($loggedInUser): ?>
            <div class="auth-session-banner" role="status">
                <div class="auth-session-text">
                    <strong>Signed in as <?= e($loggedInUser['first_name'] . ' ' . $loggedInUser['last_name']) ?></strong>
                    <span><?= e($loggedInUser['email']) ?></span>
                </div>
                <div class="auth-session-actions">
                    <a class="auth-session-link" href="<?= url(home_for($loggedInUser['role'])) ?>">Go to workspace</a>
                    <form method="post" action="<?= url('/logout.php') ?>" class="inline-logout">
                        <?= csrf_field() ?>
                        <button type="submit" class="auth-session-logout">Log out</button>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($errors): ?>
            <div class="auth-alert" id="signup-errors" role="alert" aria-live="assertive">
                <span class="auth-alert-icon"><?= icon_alert_circle(18) ?></span>
                <div>
                    <?php if (count($errors) === 1): ?>
                        <span><?= e($errors[0]) ?></span>
                    <?php else: ?>
                        <ul class="auth-alert-list">
                            <?php foreach ($errors as $err): ?>
                                <li><?= e($err) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <form method="post" class="auth-form" data-auth-form data-signup-form>
                <?= csrf_field() ?>

                <div class="auth-row">
                    <div class="auth-field">
                        <label class="auth-label" for="reg-first">First name</label>
                        <div class="auth-input-wrap<?= !empty($fieldErrors['first_name']) ? ' is-invalid' : '' ?>">
                            <input
                                id="reg-first"
                                type="text"
                                name="first_name"
                                required
                                autocomplete="given-name"
                                placeholder="Maria"
                                value="<?= e($_POST['first_name'] ?? '') ?>"
                                <?= !empty($fieldErrors['first_name']) ? 'aria-invalid="true" aria-describedby="signup-errors"' : '' ?>
                                <?= empty($_POST) ? 'autofocus' : '' ?>>
                        </div>
                    </div>

                    <div class="auth-field">
                        <label class="auth-label" for="reg-last">Last name</label>
                        <div class="auth-input-wrap<?= !empty($fieldErrors['last_name']) ? ' is-invalid' : '' ?>">
                            <input
                                id="reg-last"
                                type="text"
                                name="last_name"
                                required
                                autocomplete="family-name"
                                placeholder="Santos"
                                value="<?= e($_POST['last_name'] ?? '') ?>"
                                <?= !empty($fieldErrors['last_name']) ? 'aria-invalid="true" aria-describedby="signup-errors"' : '' ?>>
                        </div>
                    </div>
                </div>

                <div class="auth-field">
                    <label class="auth-label" for="reg-email">Email address</label>
                    <div class="auth-input-wrap<?= !empty($fieldErrors['email']) ? ' is-invalid' : '' ?>">
                        <input
                            id="reg-email"
                            type="email"
                            name="email"
                            required
                            autocomplete="email"
                            inputmode="email"
                            autocapitalize="none"
                            spellcheck="false"
                            placeholder="you@example.com"
                            value="<?= e($_POST['email'] ?? '') ?>"
                            <?= !empty($fieldErrors['email']) ? 'aria-invalid="true" aria-describedby="signup-errors"' : '' ?>>
                    </div>
                </div>

                <div class="auth-field">
                    <div class="auth-label-row">
                        <label class="auth-label" for="reg-phone">Mobile number</label>
                        <span class="auth-optional-tag">Optional, for text updates</span>
                    </div>
                    <div class="auth-input-wrap<?= !empty($fieldErrors['phone']) ? ' is-invalid' : '' ?>">
                        <input
                            id="reg-phone"
                            type="tel"
                            name="phone"
                            autocomplete="tel"
                            inputmode="numeric"
                            pattern="0[0-9]{10}"
                            maxlength="11"
                            placeholder="09171234567"
                            aria-describedby="reg-phone-hint<?= !empty($fieldErrors['phone']) ? ' signup-errors' : '' ?>"
                            value="<?= e($_POST['phone'] ?? '') ?>"
                            <?= !empty($fieldErrors['phone']) ? 'aria-invalid="true"' : '' ?>>
                    </div>
                    <span class="auth-field-hint" id="reg-phone-hint">11 digits, starting with 0</span>
                </div>

                <div class="auth-row">
                    <div class="auth-field">
                        <div class="auth-label-row">
                            <label class="auth-label" for="reg-password">Password</label>
                            <span class="auth-capslock" data-capslock-hint role="status" hidden>Caps Lock</span>
                        </div>
                        <div class="auth-input-wrap<?= !empty($fieldErrors['password']) ? ' is-invalid' : '' ?>">
                            <input
                                id="reg-password"
                                type="password"
                                name="password"
                                required
                                minlength="8"
                                autocomplete="new-password"
                                placeholder="8+ characters"
                                data-pass-strength
                                <?= !empty($fieldErrors['password']) ? 'aria-invalid="true" aria-describedby="signup-errors"' : '' ?>>
                            <button
                                type="button"
                                class="auth-pass-toggle"
                                data-pass-toggle="reg-password"
                                aria-label="Show password"
                                aria-pressed="false">
                                <span class="auth-eye-show"><?= icon_eye(18) ?></span>
                                <span class="auth-eye-hide" hidden><?= icon_eye_off(18) ?></span>
                            </button>
                        </div>
                        <div class="auth-strength" data-strength-wrap hidden>
                            <div class="auth-strength-bars" aria-hidden="true">
                                <span></span><span></span><span></span>
                            </div>
                            <span class="auth-strength-label" data-strength-label></span>
                        </div>
                    </div>

                    <div class="auth-field">
                        <label class="auth-label" for="reg-password2">Repeat password</label>
                        <div class="auth-input-wrap<?= !empty($fieldErrors['password2']) ? ' is-invalid' : '' ?>">
                            <input
                                id="reg-password2"
                                type="password"
                                name="password2"
                                required
                                minlength="8"
                                autocomplete="new-password"
                                placeholder="Type it again"
                                data-pass-confirm
                                <?= !empty($fieldErrors['password2']) ? 'aria-invalid="true" aria-describedby="signup-errors"' : '' ?>>
                            <button
                                type="button"
                                class="auth-pass-toggle"
                                data-pass-toggle="reg-password2"
                                aria-label="Show password"
                                aria-pressed="false">
                                <span class="auth-eye-show"><?= icon_eye(18) ?></span>
                                <span class="auth-eye-hide" hidden><?= icon_eye_off(18) ?></span>
                            </button>
                        </div>
                        <span class="auth-match-hint" data-match-hint role="status" hidden></span>
                    </div>
                </div>

                <div class="auth-field" style="margin-top:4px;">
                    <label style="display:flex;align-items:flex-start;gap:10px;font-size:13px;line-height:1.45;cursor:pointer;<?= !empty($fieldErrors['privacy_consent']) ? 'color:#b91c1c;' : '' ?>">
                        <input
                            type="checkbox"
                            id="privacyConsentCheckbox"
                            name="privacy_consent"
                            value="1"
                            required
                            <?= ($_POST['privacy_consent'] ?? '') === '1' ? 'checked' : '' ?>
                            style="margin-top:3px;width:auto;flex:0 0 auto;">
                        <span>
                            I have read and agree to the
                            <a href="<?= url('/privacy.php') ?>" target="_blank" rel="noopener" data-privacy-modal-open>Data Privacy Notice</a>,
                            including how my information is stored, protected, and disposed of, and my right to withdraw at any time without penalty.
                        </span>
                    </label>
                </div>

                <button type="submit" class="auth-submit" data-submit-btn data-loading-label="Creating account…">
                    <span class="auth-submit-label">Create account</span>
                </button>
            </form>

            <div class="auth-footer">
                <p class="auth-switch">
                    Already have an account?
                    <a href="<?= url('/login.php') ?>">Log in</a>
                </p>
            </div>
        </div>
    </div>
</section>

<div class="privacy-modal" id="privacyModal" hidden>
    <div class="privacy-modal-backdrop" data-privacy-modal-close></div>
    <div class="privacy-modal-panel" role="dialog" aria-modal="true" aria-labelledby="privacyModalTitle" tabindex="-1">
        <header class="privacy-modal-head">
            <div>
                <p class="legal-meta">Republic Act 10173, ERB-2026-205</p>
                <h2 id="privacyModalTitle" class="privacy-modal-title">Data Privacy Notice</h2>
            </div>
            <button type="button" class="privacy-modal-close" data-privacy-modal-close aria-label="Close privacy notice">
                <?= icon_x(18) ?>
            </button>
        </header>

        <div class="privacy-modal-scroll">
            <div class="legal-body legal-body-modal">
                <?php require __DIR__ . '/partials/privacy_sections.php'; ?>
            </div>
        </div>

        <footer class="privacy-modal-foot">
            <a class="privacy-modal-ext" href="<?= url('/privacy.php') ?>" target="_blank" rel="noopener">
                <span>Open full page</span>
                <?= icon_arrow_up_right(15) ?>
            </a>
            <div class="privacy-modal-foot-actions">
                <button type="button" class="legal-btn-secondary" data-privacy-modal-close>Close</button>
                <button type="button" class="legal-btn-primary" data-privacy-modal-agree>I understand &amp; agree</button>
            </div>
        </footer>
    </div>
</div>

<script nonce="<?= csp_nonce() ?>">
(function () {
    var modal = document.getElementById('privacyModal');
    if (!modal) return;
    var panel = modal.querySelector('.privacy-modal-panel');
    var consent = document.getElementById('privacyConsentCheckbox');
    var lastTrigger = null;

    function openModal(trigger) {
        lastTrigger = trigger || document.activeElement;
        modal.hidden = false;
        requestAnimationFrame(function () { modal.classList.add('is-open'); });
        document.body.style.overflow = 'hidden';
        if (panel) panel.focus();
    }

    function closeModal() {
        modal.classList.remove('is-open');
        document.body.style.overflow = '';
        window.setTimeout(function () {
            if (!modal.classList.contains('is-open')) modal.hidden = true;
        }, 180);
        if (lastTrigger && typeof lastTrigger.focus === 'function') lastTrigger.focus();
    }

    document.querySelectorAll('[data-privacy-modal-open]').forEach(function (link) {
        link.addEventListener('click', function (e) {
            if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
            e.preventDefault();
            e.stopPropagation();
            openModal(link);
        });
    });

    modal.querySelectorAll('[data-privacy-modal-close]').forEach(function (btn) {
        btn.addEventListener('click', closeModal);
    });

    var agreeBtn = modal.querySelector('[data-privacy-modal-agree]');
    if (agreeBtn) {
        agreeBtn.addEventListener('click', function () {
            if (consent) {
                consent.checked = true;
                consent.dispatchEvent(new Event('change', { bubbles: true }));
            }
            closeModal();
        });
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !modal.hidden) closeModal();
    });
})();
</script>
<?php require __DIR__ . '/partials/foot.php'; ?>
