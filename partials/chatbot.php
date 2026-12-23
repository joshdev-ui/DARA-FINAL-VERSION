<?php
// Round chat button in the bottom right corner of the admin dashboard.
// Pointing at it or clicking it opens the chat. Answers come from admin/ask_dashboard.php.
require_once __DIR__ . '/icons.php';
$chatHistory = is_array($_SESSION['admin_ai_chat'] ?? null) ? $_SESSION['admin_ai_chat'] : [];
?>
<div class="chatbot no-print" id="chatbot">
    <section class="chatbot-panel" id="askDashboardPanel" role="dialog" aria-label="Ask about the shop" hidden
             data-ai-endpoint="<?= e(url('/admin/ask_dashboard.php')) ?>"
             data-ai-csrf="<?= e(csrf_token()) ?>">
        <header class="chatbot-head">
            <h2>Ask about the shop</h2>
            <button type="button" id="aiClearBtn" aria-label="Clear chat" title="Clear chat"<?= $chatHistory ? '' : ' hidden' ?>><?= icon_refresh_cw(17) ?></button>
            <button type="button" id="aiCloseBtn" aria-label="Close chat" title="Close"><?= icon_x(20) ?></button>
        </header>

        <div class="chatbot-body" id="aiDrawerBody">
            <div class="chat-msg"><div class="chat-bubble">Hi <?= e($me['first_name'] ?? '') ?>. What do you want to know?</div></div>
            <div class="chatbot-ideas" id="aiWelcome"<?= $chatHistory ? ' hidden' : '' ?>>
                <button type="button" data-ai-prompt="How much did we earn this month?">How much did we earn this month?</button>
                <button type="button" data-ai-prompt="What needs restocking?">What needs restocking?</button>
                <button type="button" data-ai-prompt="What will be busy next month?">What will be busy next month?</button>
                <button type="button" data-ai-prompt="What is waiting for me today?">What is waiting for me today?</button>
            </div>
            <div class="chatbot-thread" id="aiThread" role="log" aria-live="polite" aria-label="Messages"<?= $chatHistory ? '' : ' hidden' ?>>
                <?php foreach ($chatHistory as $msg): $mine = ($msg['role'] ?? 'user') === 'user'; ?>
                    <div class="chat-msg<?= $mine ? ' is-user' : ' is-model' ?>" data-ai-raw="<?= e($msg['text'] ?? '') ?>"><div class="chat-bubble"><?= nl2br(e($msg['text'] ?? '')) ?></div></div>
                <?php endforeach; ?>
            </div>
        </div>

        <form class="chatbot-form" id="aiForm" autocomplete="off">
            <input type="text" id="aiInput" name="question" maxlength="500" required placeholder="Type a question" aria-label="Your question">
            <button type="submit" id="aiSendBtn" aria-label="Send"><?= icon_arrow_right(20) ?></button>
        </form>
    </section>

    <button type="button" class="chatbot-btn" id="aiFabBtn" aria-controls="askDashboardPanel" aria-expanded="false" aria-label="Ask about the shop">
        <span class="chatbot-icon-open"><?= icon_message_circle(27) ?></span>
        <span class="chatbot-icon-close"><?= icon_x(27) ?></span>
    </button>
</div>
