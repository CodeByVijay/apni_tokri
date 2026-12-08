<?php

declare(strict_types=1);

function ai_support_widget_config(): array
{
    $settings = AiSupportSettings::get();

    return [
        'endpoint' => url_base() . '/ajax/ai-support/message',
        'scope' => AiSupportMemory::browserScope(),
        'shopEndpoint' => url_base() . '/ajax/ai-support/shop',
        'cartUrl' => url_base() . '/cart',
        'checkoutUrl' => url_base() . '/checkout',
        'product' => (string) ($GLOBALS['atAiChatProduct'] ?? ''),
        'cartActions' => $settings['cart_actions'] === '1',
        'shopping' => $settings['shopping'] === '1',
        'kitchen' => $settings['kitchen'] === '1',
        'nutrition' => $settings['nutrition'] === '1',
        'logo' => BrandingSettings::logoUrl(),
        'welcome' => $settings['welcome'],
        'questions' => AiSupportSettings::questions($settings['questions']),
        'fallback' => $settings['fallback'],
        'links' => AiSupportService::supportLinks(),
    ];
}

function ai_support_panel(string $surface): void
{
    $settings = AiSupportSettings::get();
    $floating = $surface === 'floating';
    $kitchen = $settings['kitchen'] === '1';
    $title = 'at-ai-title-' . $surface;
    $id = 'at-ai-panel-' . $surface;
    ?>
    <section id="<?= $id ?>" class="at-ai-panel" data-ai-panel="<?= $surface ?>" aria-labelledby="<?= $title ?>"<?= $floating ? ' hidden' : '' ?>>
        <header class="at-ai-head">
            <span class="at-ai-avatar"><img src="<?= Security::escape(BrandingSettings::logoUrl()) ?>" alt="" width="40" height="40" decoding="async"></span>
            <div class="at-ai-identity">
                <h2 id="<?= $title ?>" tabindex="-1"><?= Security::escape($settings['name']) ?></h2>
                <p><?= $kitchen ? 'Shopping &amp; kitchen' : 'Store assistance' ?></p>
            </div>
            <div class="at-ai-head-actions">
                <button type="button" aria-label="Clear conversation" title="Clear conversation" data-ai-clear><?= at_icon('trash') ?></button>
                <?php if ($floating): ?>
                    <button type="button" aria-label="Expand chat" title="Expand chat" aria-pressed="false" data-ai-expand>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path data-ai-expand-path d="M8 4H4v4m12-4h4v4M4 16v4h4m12-4v4h-4"/>
                        </svg>
                    </button>
                    <button type="button" aria-label="Minimize chat" title="Minimize chat" data-ai-minimize><?= at_icon('minus') ?></button>
                <?php endif; ?>
                <button type="button" aria-label="Close chat" title="Close chat" data-ai-close<?= $floating ? '' : ' hidden' ?>><?= at_icon('close') ?></button>
            </div>
        </header>
        <div class="at-ai-thread">
            <div class="at-ai-scroll" tabindex="0" aria-label="Conversation" data-ai-scroll>
                <section class="at-ai-welcome" data-ai-welcome>
                    <div class="at-ai-welcome-copy">
                        <p class="at-ai-kicker"><?= at_icon('leaf') ?> <?= $kitchen ? 'Kitchen assistant' : 'Shopping assistant' ?></p>
                        <h3><?= $kitchen ? 'What’s cooking?' : 'How can I help?' ?></h3>
                        <p class="at-ai-welcome-text"><?= Security::escape($settings['welcome']) ?></p>
                    </div>
                    <span class="at-ai-welcome-art" aria-hidden="true"><?= at_icon('basket') ?></span>
                </section>
                <div class="at-ai-messages" role="log" aria-live="polite" aria-relevant="additions" data-ai-messages></div>
                <div class="at-ai-typing" role="status" data-ai-typing hidden>
                    <span class="at-ai-reply-mark"><?= at_icon('leaf') ?></span>
                    <span class="at-ai-typing-content"><span class="at-ai-dots" aria-hidden="true"><i></i><i></i><i></i></span><span data-ai-status>Thinking…</span></span>
                </div>
                <div class="at-ai-quick" aria-label="Quick questions" data-ai-quick></div>
            </div>
            <button class="at-ai-jump" type="button" data-ai-jump hidden><?= at_icon('chevron-down') ?><span>Latest message</span></button>
        </div>
        <div class="at-ai-bottom">
            <nav class="at-ai-tools" aria-label="Assistant actions">
                <button type="button" data-ai-new><?= at_icon('plus') ?> New chat</button>
                <?php if ($settings['cart_actions'] === '1'): ?>
                    <button type="button" data-ai-tool="cart"><?= at_icon('cart') ?> View cart</button>
                <?php endif; ?>
                <button type="button" data-ai-tool="delivery"><?= at_icon('truck') ?> Delivery</button>
            </nav>
            <form class="at-ai-form" data-ai-form>
                <label class="sr-only" for="at-ai-message-<?= $surface ?>">Your message</label>
                <input id="at-ai-message-<?= $surface ?>" type="text" maxlength="<?= min(AiSupportSettings::MAX_MESSAGE, max(1, (int) $settings['message_length'])) ?>" placeholder="Ask about food or shopping…" autocomplete="off" enterkeyhint="send" required>
                <button type="submit" class="at-ai-send" aria-label="Send" title="Send">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 19V5m-6 6 6-6 6 6"/>
                    </svg>
                </button>
            </form>
        </div>
    </section>
    <?php
    static $iconsRendered = false;
    if (!$iconsRendered):
        $iconsRendered = true;
        ?>
        <template id="at-ai-icons">
            <?php foreach (['leaf', 'chat', 'clock', 'basket', 'box', 'wallet', 'truck', 'help', 'cart', 'check', 'check-circle', 'alert-circle', 'heart', 'tag', 'receipt', 'calendar', 'chevron-right', 'chevron-down', 'plus', 'minus', 'refresh', 'percent', 'file', 'pin'] as $icon): ?>
                <span data-ai-icon="<?= $icon ?>"><?= at_icon($icon) ?></span>
            <?php endforeach; ?>
        </template>
        <?php
    endif;
}
