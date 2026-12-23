<?php
// Public Data Privacy Notice & Research Ethics Information.
// Linked from account registration, the site footer, account settings, and the Testing Mode banner.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/auth.php';

$title = 'Data Privacy Notice';
require __DIR__ . '/partials/head.php';
?>
<article class="privacy-page">
    <header class="legal-header">
        <p class="legal-meta">Republic Act 10173 (Data Privacy Act), ERB-2026-205</p>
        <h1 class="legal-title">Data Privacy Notice</h1>
        <p class="legal-lead">
            How DARA collects, stores, protects, retains, and disposes of personal and business
            information for Dahab&rsquo;s Upholstery Shop and Aria Aeshia&rsquo;s Rental Services.
        </p>
        <div class="legal-actions no-print">
            <a class="legal-action-link" href="<?= url('/profile.php') ?>">Manage account data</a>
            <button type="button" class="legal-action-btn" data-print>Print notice</button>
        </div>
    </header>

    <div class="legal-body">
        <?php require __DIR__ . '/partials/privacy_sections.php'; ?>
    </div>
</article>
<?php require __DIR__ . '/partials/foot.php'; ?>
