<?php
// Shared Data Privacy & Research Ethics sections.
// Rendered on privacy.php and inside the registration reader modal in register.php.
?>
<section class="legal-section" id="information-collected">
    <h2>1. Information we collect</h2>
    <p>
        When you register or use DARA, we collect only the information needed to process furniture orders,
        rental reservations, upholstery appointments, and system evaluation: your name, email address,
        optional mobile number (for SMS updates), and transaction or booking records.
    </p>
    <p>
        Online payment credentials (GCash, Maya, or card details) are handled directly by PayMongo and are
        <strong>never stored</strong> in the DARA database.
    </p>
</section>

<section class="legal-section" id="security-safeguards">
    <h2>2. Minimal risks and security safeguards</h2>
    <p>
        Using or evaluating DARA involves minimal risks, such as time commitment, possible discomfort when
        giving feedback, and potential confidentiality or privacy concerns. To mitigate these risks, DARA
        implements the following safeguards:
    </p>
    <ul class="legal-list">
        <li>
            <strong>Role-Based Access Control (RBAC):</strong> Strictly separates access across Admin,
            Sales Staff, Inventory Staff, Delivery Staff, Upholstery Worker, and Customer accounts.
        </li>
        <li>
            <strong>Account and session protection:</strong> Bcrypt password hashing, 8-character minimum
            passwords, CSRF protection, rate limiting, HttpOnly session cookies, and automatic sign-out
            after 30 minutes of inactivity.
        </li>
        <li>
            <strong>Security log:</strong> Log ins, wrong passwords, blocked attempts, and account changes are
            recorded with the account, the time, and the internet (IP) address. Only the Admin can read this log,
            and entries are deleted after 90 days.
        </li>
        <li>
            <strong>Private record storage:</strong> Post-rental damage photos are stored outside public
            web paths and are accessible only to authenticated staff.
        </li>
        <li>
            <strong>Isolated testing mode:</strong> During research evaluation sessions, synthetic test
            accounts are used, outbound SMS and email are suppressed, PayMongo remains in sandbox mode,
            and debug traces are disabled to prevent disclosure of real customer or business data.
        </li>
    </ul>
</section>

<section class="legal-section" id="storage-disposal">
    <h2>3. Data storage, retention, and secure disposal</h2>
    <p>
        All electronic records are stored in a credential-protected PostgreSQL database accessible only to
        authorized system administrators and researchers during the study. Post-rental damage photos are
        automatically purged after <strong>365 days</strong>.
    </p>
    <p>
        Following completion of the study evaluation and required academic retention period, all
        participant test accounts and testing records are securely anonymized or permanently purged
        by authorized system administrators.
    </p>
</section>

<section class="legal-section" id="voluntary-withdrawal">
    <h2>4. Voluntary participation and right to withdraw</h2>
    <p>
        Participation in system testing and evaluation is completely voluntary. Refusing to participate or
        withdrawing at any time will <strong>not</strong> result in any penalty, loss of benefits, or
        adverse effect on employment, work assignments, customer service, or business transactions.
    </p>
    <p>
        Signed-in users may deactivate or permanently withdraw and anonymize their personal information at
        any time via <a class="legal-link" href="<?= url('/profile.php') ?>">Account Settings</a>.
    </p>
</section>

<section class="legal-section" id="contact-information">
    <h2>5. Contact information</h2>
    <p>
        If you have questions about data protection, your account, or your rights as a research
        participant, please contact:
    </p>
    <ul class="legal-list">
        <li>
            <strong>Principal Investigator / Researchers:</strong> Mr. Sarno et al., College of
            Engineering and Computer Studies, Holy Name University, Tagbilaran City, Bohol -
            <a class="legal-link" href="mailto:dara.business@gmail.com">dara.business@gmail.com</a>
        </li>
        <li>
            <strong>Holy Name University - Ethics Review Board (ERB-2026-205):</strong> Janssen
            Heights, Tagbilaran City 6300, Bohol - Tel:
            <span class="legal-tabular">+63 (38) 427-1542 / 427-1543 / 501-7731</span> &middot; Email:
            <a class="legal-link" href="mailto:info@hnu.edu.ph">info@hnu.edu.ph</a>
        </li>
    </ul>
</section>
