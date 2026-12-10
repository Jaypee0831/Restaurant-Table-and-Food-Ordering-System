<?php
$chatEndpoint = "/Restaurant%20Management%20%26%20Table%20Reservation/ai/chat.php";
?>
<!-- ==========================================
     BELLA VISTA FLOATING AI CHATBOT WIDGET
     ========================================== -->
<div id="bellaChatWidget" role="region" aria-label="Bella Vista virtual concierge">
    <!-- FLOATING TOGGLE BUTTON -->
    <button id="bellaChatToggle" class="bella-chat-btn" type="button" title="Chat with Bella AI Concierge" aria-label="Open Bella AI Concierge" aria-expanded="false" aria-controls="bellaChatPopup">
        <i class="bi bi-chat-dots-fill fs-4" id="chatOpenIcon" aria-hidden="true"></i>
        <i class="bi bi-x-lg fs-4 d-none" id="chatCloseIcon" aria-hidden="true"></i>
        <span class="chat-pulse-ring" aria-hidden="true"></span>
    </button>

    <!-- CHAT POPUP WINDOW -->
    <div id="bellaChatPopup" class="bella-chat-window d-none shadow-lg" role="dialog" aria-modal="false" aria-label="Bella AI Concierge" aria-hidden="true">
        <!-- HEADER -->
        <div class="bella-chat-header d-flex justify-content-between align-items-center">
            <div class="d-flex align-items-center gap-2">
                <div class="chat-avatar" aria-hidden="true">
                    <i class="bi bi-robot"></i>
                </div>
                <div>
                    <div class="chat-header-title">Bella AI Concierge</div>
                    <small class="chat-header-sub">
                        Menu, reservations &amp; dining help
                    </small>
                </div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <a href="<?= $chatEndpoint ?>" class="bella-chat-expand" title="Open full-page chat" aria-label="Open full-page chat in a new tab" target="_blank" rel="noopener noreferrer">
                    <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>
                </a>
                <button type="button" class="btn-close btn-close-white" id="bellaChatCloseBtn" aria-label="Close"></button>
            </div>
        </div>

        <!-- MESSAGES CONTAINER -->
        <div id="bellaChatMessages" class="bella-chat-body" role="log" aria-live="polite" aria-relevant="additions text" aria-label="Chat messages">
            <div class="chat-bubble chat-assistant">
                <div class="bubble-sender">Bella AI</div>
                Hello! Welcome to <strong>Bella Vista Dining</strong>. Ask me about menu items, table sizes and fees, reservations, or dining hours.
            </div>
        </div>

        <!-- SUGGESTION CHIPS -->
        <div class="bella-chat-suggestions" aria-label="Suggested questions">
            <button type="button" class="chat-chip" onclick="quickAsk('What is my order status?')">
                My Order
            </button>
            <button type="button" class="chat-chip" onclick="quickAsk('Build a meal under ₱500')">
                Build a Meal
            </button>
            <button type="button" class="chat-chip" onclick="quickAsk('Table for 4 tomorrow at 6 PM')">
                Check Table
            </button>
            <button type="button" class="chat-chip" onclick="quickAsk('What dishes are nut-free?')">
                Dietary
            </button>
            <button type="button" class="chat-chip" onclick="quickAsk('What are your dining hours?')">
                Hours
            </button>
        </div>

        <!-- INPUT FORM -->
        <form id="bellaChatWidgetForm" class="bella-chat-footer">
            <input type="text" id="bellaChatWidgetInput" class="form-control chat-input"
                   placeholder="Ask about dishes, tables, or reservations..." aria-label="Message Bella AI Concierge" autocomplete="off" maxlength="2000" required>
            <button type="submit" class="btn chat-send-btn" id="bellaChatWidgetSend" aria-label="Send message">
                <i class="bi bi-send-fill" aria-hidden="true"></i>
            </button>
        </form>
    </div>
</div>

<style>
#bellaChatWidget {
    position: fixed;
    right: 24px;
    bottom: max(24px, env(safe-area-inset-bottom, 0px));
    z-index: 9999;
    font-family: var(--font-body);
}

.bella-chat-btn {
    position: relative;
    display: grid;
    width: 56px;
    height: 56px;
    place-items: center;
    color: #fff;
    border: 1px solid rgba(255, 255, 255, .35);
    border-radius: 50%;
    background: linear-gradient(145deg, #5f7968, #374c3d);
    box-shadow: 0 10px 26px rgba(36, 54, 41, .3);
    cursor: pointer;
    transition: transform .2s ease, box-shadow .2s ease, background-color .2s ease;
}

.bella-chat-btn:hover {
    box-shadow: 0 14px 30px rgba(36, 54, 41, .38);
    transform: translateY(-2px);
}

.bella-chat-btn:focus-visible,
.bella-chat-window button:focus-visible,
.bella-chat-window a:focus-visible {
    outline: 3px solid #d8c18c;
    outline-offset: 3px;
}

.chat-pulse-ring {
    position: absolute;
    inset: -3px;
    border: 1px solid rgba(229, 209, 160, .7);
    border-radius: 50%;
    animation: pulseChat 2.8s infinite;
    pointer-events: none;
}

@keyframes pulseChat {
    0% { transform: scale(1); opacity: .55; }
    100% { transform: scale(1.45); opacity: 0; }
}

.bella-chat-window {
    position: absolute;
    right: 0;
    bottom: 70px;
    display: flex;
    width: 378px;
    max-width: calc(100vw - 28px);
    height: min(540px, calc(100vh - 108px));
    height: min(540px, calc(100dvh - 108px));
    flex-direction: column;
    overflow: hidden;
    border: 1px solid rgba(220, 224, 216, .95);
    border-radius: 20px;
    background: #fff;
    box-shadow: 0 22px 56px rgba(30, 44, 34, .22);
    animation: slideUpChat .22s ease both;
}

@keyframes slideUpChat {
    from { opacity: 0; transform: translateY(9px) scale(.99); }
    to { opacity: 1; transform: translateY(0) scale(1); }
}

.bella-chat-header {
    min-height: 70px;
    padding: 13px 16px;
    color: #fff;
    background: linear-gradient(115deg, #304437, #435e4a);
}

.chat-avatar {
    display: grid;
    width: 38px;
    height: 38px;
    place-items: center;
    color: #34483a;
    border: 1px solid rgba(255, 255, 255, .36);
    border-radius: 12px;
    background: #e9d9b2;
    font-size: 17px;
}

.chat-header-title {
    font-family: var(--font-heading);
    font-size: 15px;
    font-weight: 700;
    letter-spacing: -.01em;
}

.chat-header-sub {
    color: rgba(255, 255, 255, .72);
    font-size: 10px;
}

.bella-chat-expand {
    display: grid;
    width: 34px;
    height: 34px;
    place-items: center;
    color: rgba(255, 255, 255, .84);
    border: 1px solid rgba(255, 255, 255, .15);
    border-radius: 10px;
    background: rgba(255, 255, 255, .07);
}

.bella-chat-expand:hover {
    color: #fff;
    background: rgba(255, 255, 255, .15);
}

.bella-chat-body {
    display: flex;
    flex: 1 1 auto;
    flex-direction: column;
    gap: 11px;
    overflow-y: auto;
    padding: 16px;
    background: #f6f7f4;
    overscroll-behavior: contain;
}

.chat-bubble {
    max-width: 88%;
    padding: 11px 13px;
    border-radius: 14px;
    font-size: 12px;
    line-height: 1.55;
    overflow-wrap: anywhere;
}

.chat-assistant {
    align-self: flex-start;
    color: #3e4940;
    border: 1px solid #e5e9e2;
    border-top-left-radius: 5px;
    background: #fff;
    box-shadow: 0 3px 9px rgba(39, 54, 43, .045);
}

.chat-user {
    align-self: flex-end;
    color: #fff;
    border: 1px solid #48624f;
    border-top-right-radius: 5px;
    background: #526d59;
}

.bubble-sender {
    margin-bottom: 3px;
    color: #607968;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: .08em;
    text-transform: uppercase;
}

.bella-chat-suggestions {
    display: flex;
    gap: 7px;
    overflow-x: auto;
    padding: 9px 12px;
    border-top: 1px solid #e9ece7;
    background: #fff;
    scrollbar-width: thin;
}

.chat-chip {
    flex: 0 0 auto;
    padding: 5px 10px;
    color: #526450;
    border: 1px solid #dfe7de;
    border-radius: 999px;
    background: #f4f7f2;
    font-size: 10px;
    font-weight: 700;
    white-space: nowrap;
    cursor: pointer;
    transition: border-color .18s ease, background-color .18s ease, color .18s ease;
}

.chat-chip:hover {
    color: #304437;
    border-color: #c4d4c4;
    background: #eaf1e9;
}

.bella-chat-footer {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    gap: 8px;
    padding: 11px 13px;
    border-top: 1px solid #e9ece7;
    background: #fff;
}

.chat-input {
    min-height: 42px;
    padding: 9px 14px;
    color: #3e4940;
    border: 1px solid #e1e6df;
    border-radius: 999px;
    background: #f7f8f5;
    font-size: 11.5px;
}

.chat-input:focus {
    border-color: #819883;
    background: #fff;
    box-shadow: 0 0 0 3px rgba(85, 107, 93, .12);
}

.chat-send-btn {
    display: grid;
    width: 42px;
    height: 42px;
    flex: 0 0 42px;
    place-items: center;
    padding: 0;
    color: #fff;
    border: 1px solid #3d5a45;
    border-radius: 50%;
    background: #4b684f;
    transition: background-color .18s ease, transform .18s ease;
}

.chat-send-btn:hover {
    color: #fff;
    border-color: #334b39;
    background: #354f3c;
    transform: translateY(-1px);
}

.chat-send-btn:disabled {
    opacity: .6;
    cursor: wait;
}

@media (max-width: 480px) {
    #bellaChatWidget {
        right: 14px;
        bottom: max(16px, env(safe-area-inset-bottom, 0px));
    }

    .bella-chat-window {
        right: -5px;
        bottom: 66px;
        width: calc(100vw - 20px);
        max-width: 390px;
        height: min(540px, calc(100vh - 96px));
        height: min(540px, calc(100dvh - 96px));
    }
}

@media (prefers-reduced-motion: reduce) {
    .chat-pulse-ring,
    .bella-chat-window {
        animation: none;
    }

    .bella-chat-btn,
    .chat-chip,
    .chat-send-btn {
        transition: none;
    }
}
</style>

<script>
(function() {
    const toggleBtn = document.getElementById('bellaChatToggle');
    const popup = document.getElementById('bellaChatPopup');
    const closeBtn = document.getElementById('bellaChatCloseBtn');
    const openIcon = document.getElementById('chatOpenIcon');
    const closeIcon = document.getElementById('chatCloseIcon');
    const messagesBox = document.getElementById('bellaChatMessages');
    const form = document.getElementById('bellaChatWidgetForm');
    const input = document.getElementById('bellaChatWidgetInput');
    const sendBtn = document.getElementById('bellaChatWidgetSend');
    function lockPageBehindChat() {
        window.bellaScrollLock?.lock('bella-chat');
    }

    function unlockPageBehindChat() {
        window.bellaScrollLock?.unlock('bella-chat');
    }

    function toggleChat() {
        const isHidden = popup.classList.contains('d-none');
        if (isHidden) {
            lockPageBehindChat();
            popup.classList.remove('d-none');
            popup.setAttribute('aria-hidden', 'false');
            toggleBtn.setAttribute('aria-expanded', 'true');
            toggleBtn.setAttribute('aria-label', 'Close Bella AI Concierge');
            openIcon.classList.add('d-none');
            closeIcon.classList.remove('d-none');
            input.focus();
            messagesBox.scrollTop = messagesBox.scrollHeight;
        } else {
            popup.classList.add('d-none');
            unlockPageBehindChat();
            popup.setAttribute('aria-hidden', 'true');
            toggleBtn.setAttribute('aria-expanded', 'false');
            toggleBtn.setAttribute('aria-label', 'Open Bella AI Concierge');
            openIcon.classList.remove('d-none');
            closeIcon.classList.add('d-none');
            toggleBtn.focus();
        }
    }

    if (toggleBtn) toggleBtn.addEventListener('click', toggleChat);
    if (closeBtn) closeBtn.addEventListener('click', toggleChat);
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && popup && !popup.classList.contains('d-none')) {
            toggleChat();
        }
    });

    window.quickAsk = function(text) {
        input.value = text;
        form.dispatchEvent(new Event('submit'));
    };

    if (form) {
        form.addEventListener('submit', async function(e) {
            e.preventDefault();
            const text = input.value.trim();
            if (!text) return;

            // Add user bubble
            appendBubble(text, 'user');
            input.value = '';
            sendBtn.disabled = true;

            // Add typing bubble
            const typingBubble = document.createElement('div');
            typingBubble.className = 'chat-bubble chat-assistant text-muted small';
            typingBubble.id = 'chatTypingInd';
            typingBubble.innerHTML = '<i class="bi bi-three-dots"></i> Bella is typing...';
            messagesBox.appendChild(typingBubble);
            messagesBox.scrollTop = messagesBox.scrollHeight;

            try {
                const res = await fetch('<?= $chatEndpoint ?>', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ message: text })
                });
                const data = await res.json();
                typingBubble.remove();
                appendBubble(data.reply || "I am glad to help with your dining experience.", 'assistant', data.actions || []);
            } catch (err) {
                typingBubble.remove();
                appendBubble("I'm sorry, I encountered a temporary connection issue. Please try again.", 'assistant');
            } finally {
                sendBtn.disabled = false;
                input.focus();
            }
        });
    }

    const WIDGET_CSRF = <?= json_encode(csrfToken()) ?>;
    const WIDGET_CART_URL = "/Restaurant%20Management%20%26%20Table%20Reservation/customer/cart.php";

    function appendBubble(content, role, actions = []) {
        const div = document.createElement('div');
        div.className = 'chat-bubble ' + (role === 'user' ? 'chat-user' : 'chat-assistant');
        if (role === 'assistant') {
            let actionHtml = '';
            if (Array.isArray(actions) && actions.length > 0) {
                actionHtml = '<div class="d-flex flex-wrap gap-1 mt-2 pt-2 border-top">';
                actions.forEach(act => {
                    if (act.type === 'add_to_cart') {
                        actionHtml += `<button type="button" class="btn btn-sm btn-bella-primary rounded-pill px-2 py-1" style="font-size:11px;" onclick="window.bellaWidgetAddToCart(${Number(act.food_id)}, this)">${escapeText(act.label)}</button>`;
                    } else if (act.type === 'link') {
                        actionHtml += `<a href="${escapeText(act.url)}" class="btn btn-sm btn-bella-light rounded-pill px-2 py-1" style="font-size:11px;">${escapeText(act.label)} &rarr;</a>`;
                    }
                });
                actionHtml += '</div>';
            }
            div.innerHTML = `<div class="bubble-sender">Bella AI</div>${escapeText(content)}${actionHtml}`;
        } else {
            div.textContent = content;
        }
        messagesBox.appendChild(div);
        messagesBox.scrollTop = messagesBox.scrollHeight;
    }

    window.bellaWidgetAddToCart = async function(foodId, btn) {
        const fd = new FormData();
        fd.append('csrf_token', WIDGET_CSRF);
        fd.append('action', 'add');
        fd.append('food_id', foodId);
        fd.append('quantity', 1);
        try {
            const resp = await fetch(WIDGET_CART_URL, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: fd
            });
            const data = await resp.json();
            if (data.success) {
                document.querySelectorAll('.bag-badge, .floating-bag-count').forEach(el => el.textContent = data.itemCount);
                btn.classList.remove('btn-bella-primary');
                btn.classList.add('btn-success');
                btn.innerHTML = '<i class="bi bi-check2"></i> Added';
                if (typeof refreshCartDrawer === 'function') refreshCartDrawer();
                if (window.BellaToast) window.BellaToast.show('Added to your bag!', 'success', 2000);
            }
        } catch (e) {}
    };

    function escapeText(str) {
        return str.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;");
    }
})();
</script>
