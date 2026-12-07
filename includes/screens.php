<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class Screens
{
    public static function register(): void
    {
        add_action('wp_footer', [self::class, 'widget']);
        add_action('template_redirect', [WidgetAccess::class, 'private_preview']);
        add_action('admin_menu', [self::class, 'menu'], 9);
        add_action('admin_enqueue_scripts', [self::class, 'admin_assets']);
        add_action('admin_post_kith_chat_settings', [self::class, 'save_settings']);
        add_action('admin_post_kith_chat_appearance', [Appearance::class, 'save']);
    }

    private static function script_config(): array
    {
        return [
            'root' => esc_url_raw(rest_url(ROUTE)),
            'locale' => str_replace('_', '-', determine_locale()),
            'strings' => [
                'network' => __('Could not connect. Try again.', 'kith-live-chat'),
                'sendingMessage' => __('Sending message', 'kith-live-chat'),
                'download' => __('Download', 'kith-live-chat'),
                'loading' => __('Loading…', 'kith-live-chat'),
                'fileSize' => __('Choose a file up to 5 MB.', 'kith-live-chat'),
                'captionTooLong' => __('Use up to 800 characters with an attachment.', 'kith-live-chat'),
                'closedHint' => __('This conversation is closed. Send a message to reopen it.', 'kith-live-chat'),
                'empty' => __('No conversations yet.', 'kith-live-chat'),
                'guest' => __('Visitor', 'kith-live-chat'),
                'operator' => __('Support', 'kith-live-chat'),
                'assistant' => __('AI assistant', 'kith-live-chat'),
                'openProduct' => __('View product', 'kith-live-chat'),
                'openSource' => __('Open source page', 'kith-live-chat'),
                'openLink' => __('Open link', 'kith-live-chat'),
                'testConversation' => __('Test', 'kith-live-chat'),
                'telegram' => __('Telegram', 'kith-live-chat'),
                'closed' => __('Closed', 'kith-live-chat'),
                'open' => __('Open', 'kith-live-chat'),
                'reopen' => __('Reopen chat', 'kith-live-chat'),
                'close' => __('Close chat', 'kith-live-chat'),
                'pending' => __('Waiting to send to Telegram.', 'kith-live-chat'),
                'failed' => __('Telegram delivery failed.', 'kith-live-chat'),
                'newMessages' => __('Unread messages', 'kith-live-chat'),
                'today' => __('Today', 'kith-live-chat'),
                'contactRequired' => __('Fill in the required contact details to continue.', 'kith-live-chat'),
                'contactDetails' => __('Contact details', 'kith-live-chat'),
                'contactName' => __('Name', 'kith-live-chat'),
                'contactEmail' => __('Email', 'kith-live-chat'),
                'openImage' => __('Open image', 'kith-live-chat'),
                'closeImage' => __('Close image', 'kith-live-chat'),
                'purchaseAfterChat' => __('Purchase after chat', 'kith-live-chat'),
                'noSearchResults' => __('No results found.', 'kith-live-chat'),
                'replyToMessage' => __('Reply to message', 'kith-live-chat'),
                'feedbackYes' => __('The visitor said the issue was resolved.', 'kith-live-chat'),
                'feedbackNo' => __('The visitor said the issue was not resolved.', 'kith-live-chat'),
                'chatLinkExpired' => __('This chat link has expired.', 'kith-live-chat'),
            ],
        ];
    }

    public static function widget_styles(): array
    {
        $directory = plugin_dir_path(FILE) . 'assets/';
        return [
            self::deferred_asset_url('style', 'kith-chat-common', 'chat.css', (string) filemtime($directory . 'chat.css')),
            self::deferred_asset_url('style', 'kith-chat-widget', 'widget.css', (string) filemtime($directory . 'widget.css')),
        ];
    }

    private static function deferred_asset_url(string $type, string $handle, string $file, string $version = VERSION): string
    {
        $url = add_query_arg('ver', $version, plugins_url('assets/' . $file, FILE));
        return esc_url_raw((string) apply_filters($type . '_loader_src', $url, $handle));
    }

    public static function widget(): void
    {
        if (!WidgetAccess::allowed()) {
            return;
        }
        $testing = WidgetAccess::testing();
        $session_key = 'kith-live-chat:' . wp_parse_url(home_url('/'), PHP_URL_PATH);
        $options = Appearance::widget_options();
        $data = wp_json_encode([
            'config' => self::script_config() + [
                'sessionKey' => $testing ? $session_key . ':test:' . get_current_user_id() : $session_key,
                'testMode' => $testing,
                'pageQueryKeys' => PageContext::QUERY_KEYS,
                'hours' => BusinessHours::widget_config(),
                'nonce' => is_user_logged_in() ? wp_create_nonce('wp_rest') : '',
            ],
            'styles' => self::widget_styles(),
            'customStyles' => array_values(Appearance::custom_styles($options)),
            'scripts' => [
                self::deferred_asset_url('script', 'kith-chat-common', 'common.js', (string) filemtime(plugin_dir_path(FILE) . 'assets/common.js')),
                self::deferred_asset_url('script', 'kith-chat-images', 'images.js'),
                self::deferred_asset_url('script', 'kith-chat-widget', 'widget.js', (string) filemtime(plugin_dir_path(FILE) . 'assets/widget.js')),
            ],
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if ($data === false) {
            return;
        }
        echo '<template id="kith-chat-widget-template">';
        self::widget_view($options);
        echo '</template>';

        $loader = <<<'JS'
            (({ config, styles, customStyles, scripts }) => {
                const template = document.getElementById('kith-chat-widget-template');
                const nonce = document.currentScript?.nonce;
                if (!template) return;

                function loadAsset(url, shadow) {
                    return new Promise((resolve, reject) => {
                        const asset = document.createElement(shadow ? 'link' : 'script');
                        asset.onload = resolve;
                        asset.onerror = reject;
                        if (shadow) {
                            asset.rel = 'stylesheet';
                            asset.href = url;
                            shadow.append(asset);
                        } else {
                            asset.async = false;
                            asset.src = url;
                            if (nonce) asset.nonce = nonce;
                            document.head.append(asset);
                        }
                    });
                }

                function start() {
                    window.KithChatConfig = config;
                    const host = document.createElement('div');
                    host.setAttribute('data-kith-chat-host', '');
                    host.style.setProperty('all', 'initial', 'important');
                    host.style.setProperty('display', 'contents', 'important');
                    const shadow = host.attachShadow({ mode: 'open' });
                    document.body.append(host);
                    Promise.all([
                        ...styles.map(url => loadAsset(url, shadow)),
                        ...scripts.map(url => loadAsset(url)),
                    ]).then(() => {
                        for (const css of customStyles) {
                            if (!css) continue;
                            const style = document.createElement('style');
                            if (nonce) style.nonce = nonce;
                            style.textContent = css;
                            shadow.append(style);
                        }
                        const widget = template.content.firstElementChild;
                        shadow.append(template.content);
                        window.KithChat.mountWidget(widget);
                    }).catch(() => host.remove()).finally(() => template.remove());
                }

                const afterLoad = () => setTimeout(start, 0);
                if (document.readyState === 'complete') afterLoad();
                else window.addEventListener('load', afterLoad, { once: true });
            })
            JS;
        wp_print_inline_script_tag($loader . '(' . $data . ');', ['id' => 'kith-chat-loader-js']);
    }

    public static function widget_view(array $options, bool $preview = false): void
    {
        $id = $preview ? 'kith-appearance-preview' : 'kith-visitor-panel';
        $icon_url = Appearance::icon_url($options);
        $icon = $options['icon'] === 'custom' && !$icon_url ? 'chat' : $options['icon'];
        ?>
        <div class="kith <?php echo $preview ? 'kith-widget-preview' : 'kith-widget'; ?>"
            <?php echo $preview ? 'data-kith-preview' : 'data-kith-widget'; ?>
            data-theme="<?php echo esc_attr($options['theme']); ?>" data-position="<?php echo esc_attr($options['position']); ?>"
            data-launcher-style="<?php echo esc_attr($options['launcher_style']); ?>" style="<?php echo esc_attr(Appearance::style($options)); ?>">
            <section class="kith-panel" id="<?php echo esc_attr($id); ?>" aria-labelledby="<?php echo esc_attr($id . '-title'); ?>" tabindex="-1" <?php echo $preview ? '' : 'hidden'; ?>>
                <header class="kith-widget-head">
                    <h2 id="<?php echo esc_attr($id . '-title'); ?>" data-widget-title><?php echo esc_html($options['title']); ?></h2>
                    <button type="button" class="kith-minimize" data-minimize aria-label="<?php esc_attr_e('Minimize chat', 'kith-live-chat'); ?>" <?php disabled($preview); ?>>
                        <?php Appearance::icon('minimize'); ?>
                    </button>
                </header>
                <button type="button" class="kith-older" hidden><?php esc_html_e('Load earlier messages', 'kith-live-chat'); ?></button>
                <div class="kith-log" role="log" aria-label="<?php esc_attr_e('Messages', 'kith-live-chat'); ?>" tabindex="0">
                    <div class="kith-intro" data-widget-intro <?php echo !$preview && $options['greeting'] === '' ? 'hidden' : ''; ?>>
                        <p class="kith-day"><?php esc_html_e('Today', 'kith-live-chat'); ?></p>
                        <p class="kith-greeting kith-bubble" data-widget-greeting <?php echo $options['greeting'] === '' ? 'hidden' : ''; ?>><?php echo esc_html($options['greeting']); ?></p>
                    </div>
                    <?php if ($preview) : ?>
                        <article class="kith-message kith-message-own">
                            <div class="kith-bubble"><p class="kith-message-text"><?php esc_html_e('Can I change my delivery address?', 'kith-live-chat'); ?></p></div>
                            <time class="kith-time">12:41</time>
                        </article>
                        <article class="kith-message">
                            <div class="kith-bubble"><p class="kith-message-text"><?php esc_html_e('Yes, if the order hasn’t shipped. Could you share your order number?', 'kith-live-chat'); ?></p></div>
                            <time class="kith-time">12:42</time>
                        </article>
                    <?php endif; ?>
                </div>
                <p class="kith-state" data-chat-state hidden></p>
                <?php if (!$preview) : ?>
                    <p class="kith-state" data-chat-offline hidden><?php echo esc_html($options['offline_text']); ?></p>
                    <div class="kith-feedback" data-chat-feedback hidden>
                        <p data-feedback-question><?php esc_html_e('Did we resolve your issue?', 'kith-live-chat'); ?></p>
                        <button type="button" class="kith-secondary" data-feedback-rating="yes"><?php esc_html_e('Yes'); ?></button>
                        <button type="button" class="kith-secondary" data-feedback-rating="no"><?php esc_html_e('No'); ?></button>
                        <p data-feedback-done role="status" hidden><?php esc_html_e('Thanks for the feedback.', 'kith-live-chat'); ?></p>
                    </div>
                    <?php self::contact_form(); ?>
                <?php endif; ?>
                <?php self::visitor_composer($id, $options['placeholder'], $preview); ?>
            </section>
            <button type="button" class="kith-launch" aria-expanded="false" aria-controls="<?php echo esc_attr($id); ?>" <?php disabled($preview); ?>>
                <?php foreach (array_keys(Appearance::icon_names()) as $name) : ?>
                    <?php if ($preview || $name === $icon) : ?>
                        <span class="kith-launch-icon" data-launcher-icon="<?php echo esc_attr($name); ?>" aria-hidden="true" <?php echo $name === $icon ? '' : 'hidden'; ?>>
                            <?php if ($name === 'custom') : ?>
                                <img <?php if ($icon_url) : ?>src="<?php echo esc_url($icon_url); ?>"<?php endif; ?> alt="" width="24" height="24">
                            <?php else : ?>
                                <?php Appearance::icon($name); ?>
                            <?php endif; ?>
                        </span>
                    <?php endif; ?>
                <?php endforeach; ?>
                <span class="kith-launch-label" data-launcher-label><?php echo esc_html($options['launcher_label']); ?></span>
                <span class="kith-badge" data-badge aria-live="polite" <?php echo $preview ? '' : 'hidden'; ?>><?php echo $preview ? '1' : ''; ?></span>
            </button>
        </div>
        <?php
    }

    private static function contact_form(): void
    {
        ?>
        <form class="kith-contact-form" data-kith-contact-form aria-labelledby="kith-contact-heading" hidden>
            <h3 id="kith-contact-heading">
                <span class="kith-contact-icon"><?php Appearance::icon('contact'); ?></span>
                <?php esc_html_e('Your contact details', 'kith-live-chat'); ?>
            </h3>
            <p class="kith-notice" role="alert" hidden></p>
            <div class="kith-contact-fields">
                <label data-contact-field="name">
                    <span><?php esc_html_e('Name', 'kith-live-chat'); ?><span class="kith-contact-required" aria-hidden="true">*</span></span>
                    <input name="name" type="text" autocomplete="name" maxlength="<?php echo esc_attr((string) Contacts::NAME_LENGTH); ?>">
                </label>
                <label data-contact-field="email">
                    <span><?php esc_html_e('Email', 'kith-live-chat'); ?><span class="kith-contact-required" aria-hidden="true">*</span></span>
                    <input name="email" type="email" autocomplete="email" maxlength="<?php echo esc_attr((string) Contacts::EMAIL_LENGTH); ?>">
                </label>
            </div>
            <div class="kith-contact-actions">
                <button type="button" data-contact-skip class="kith-contact-skip"><?php esc_html_e('Skip', 'kith-live-chat'); ?></button>
                <button type="submit" class="kith-contact-save"><?php esc_html_e('Save', 'kith-live-chat'); ?></button>
            </div>
        </form>
        <?php
    }

    private static function visitor_composer(string $id, string $placeholder, bool $preview): void
    {
        ?>
        <form class="kith-compose">
            <p class="kith-notice" role="alert" hidden></p>
            <div class="kith-composer-row">
                <label class="kith-attach">
                    <input class="kith-sr" aria-label="<?php esc_attr_e('Attach file', 'kith-live-chat'); ?>"
                        type="file" accept=".jpg,.jpeg,.png,.gif,.webp,.pdf,.txt" <?php disabled($preview); ?>>
                    <span><?php Appearance::icon('attach'); ?></span>
                </label>
                <label class="kith-sr" for="<?php echo esc_attr($id . '-text'); ?>"><?php esc_html_e('Message', 'kith-live-chat'); ?></label>
                <textarea id="<?php echo esc_attr($id . '-text'); ?>" rows="1" enterkeyhint="send" maxlength="3500"
                    placeholder="<?php echo esc_attr($placeholder); ?>" <?php wp_readonly($preview); ?>></textarea>
                <button type="submit" class="kith-primary" aria-label="<?php esc_attr_e('Send', 'kith-live-chat'); ?>" <?php disabled($preview); ?>>
                    <?php Appearance::icon('send'); ?>
                </button>
            </div>
            <?php self::attachment_selection($preview); ?>
        </form>
        <?php
    }

    private static function attachment_selection(bool $preview = false): void
    {
        ?>
        <span class="kith-attachment-selection" hidden>
            <span class="kith-filename"></span>
            <button type="button" class="kith-attachment-remove" data-remove-attachment <?php disabled($preview); ?>>
                <?php esc_html_e('Remove attachment', 'kith-live-chat'); ?>
            </button>
        </span>
        <?php
    }

    public static function menu(): void
    {
        add_menu_page('Kith Live Chat', 'Kith Live Chat', INBOX_CAPABILITY, 'kith-live-chat', [self::class, 'inbox'], 'dashicons-format-chat');
        $appearance_page = add_submenu_page('kith-live-chat', __('Widget appearance', 'kith-live-chat'), __('Widget appearance', 'kith-live-chat'), 'manage_options', Appearance::PAGE, [AppearanceScreen::class, 'render']);
        if ($appearance_page) {
            add_action('admin_print_styles-' . $appearance_page, [AppearanceScreen::class, 'assets']);
        }
        add_submenu_page('kith-live-chat', __('Telegram and widget', 'kith-live-chat'), __('Settings', 'kith-live-chat'), 'manage_options', 'kith-live-chat-settings', [self::class, 'settings']);
        add_submenu_page('kith-live-chat', __('Chat report', 'kith-live-chat'), __('Reports', 'kith-live-chat'), 'manage_options', Reports::PAGE, [Reports::class, 'render']);
        add_submenu_page('kith-live-chat', __('Knowledge sources', 'kith-live-chat'), __('Knowledge sources', 'kith-live-chat'),
            'manage_options', KnowledgeScreen::PAGE, [KnowledgeScreen::class, 'render']);
    }

    public static function admin_assets(string $page): void
    {
        if ($page !== 'toplevel_page_kith-live-chat') {
            return;
        }
        $base = plugin_dir_url(FILE) . 'assets/';
        $directory = plugin_dir_path(FILE) . 'assets/';
        $shared = 'kith-chat-common';
        $images = 'kith-chat-images';
        wp_enqueue_style($shared, $base . 'chat.css', [], (string) filemtime($directory . 'chat.css'));
        wp_enqueue_style('kith-chat-inbox', $base . 'inbox.css', [$shared], (string) filemtime($directory . 'inbox.css'));
        wp_enqueue_script($shared, $base . 'common.js', [], (string) filemtime($directory . 'common.js'), true);
        wp_enqueue_script($images, $base . 'images.js', [$shared], VERSION, true);
        wp_enqueue_script('kith-chat-inbox-search', $base . 'inbox-search.js', [$images], VERSION, true);
        wp_enqueue_script('kith-chat-inbox', $base . 'inbox.js', ['kith-chat-inbox-search'], (string) filemtime($directory . 'inbox.js'), true);
        wp_localize_script($shared, 'KithChatConfig', ['nonce' => wp_create_nonce('wp_rest')] + self::script_config());
    }

    public static function inbox(): void
    {
        ?>
        <div class="wrap kith kith-inbox" data-kith-inbox>
            <h1><?php esc_html_e('Kith Live Chat', 'kith-live-chat'); ?></h1>
            <p class="kith-notice" data-inbox-error role="alert" hidden></p>
            <div class="kith-inbox-grid">
                <section class="kith-sidebar" aria-label="<?php esc_attr_e('Conversations', 'kith-live-chat'); ?>">
                    <h2><?php esc_html_e('Conversations', 'kith-live-chat'); ?></h2>
                    <form class="kith-list-search" data-list-search role="search" aria-label="<?php esc_attr_e('Search conversations', 'kith-live-chat'); ?>">
                        <?php Appearance::icon('search'); ?>
                        <input type="search" maxlength="160" autocomplete="off"
                            aria-label="<?php esc_attr_e('Search conversations', 'kith-live-chat'); ?>"
                            placeholder="<?php esc_attr_e('Name, email, order or message', 'kith-live-chat'); ?>">
                    </form>
                    <p class="kith-search-status" data-list-search-status role="status" hidden></p>
                    <ul class="kith-conversations"></ul>
                    <div class="kith-pages">
                        <button class="kith-secondary" type="button" data-prev disabled><?php esc_html_e('Previous', 'kith-live-chat'); ?></button>
                        <button class="kith-secondary" type="button" data-next disabled><?php esc_html_e('Next', 'kith-live-chat'); ?></button>
                    </div>
                </section>
                <section class="kith-thread" aria-label="<?php esc_attr_e('Selected conversation', 'kith-live-chat'); ?>">
                    <p class="kith-greeting" data-thread-empty><?php esc_html_e('Select a conversation to read and reply.', 'kith-live-chat'); ?></p>
                    <div class="kith-thread-body" hidden>
                        <header class="kith-thread-head">
                            <div>
                                <h2 data-thread-title tabindex="-1"></h2>
                                <p class="kith-thread-status"></p>
                            </div>
                            <div class="kith-thread-actions">
                                <button type="button" class="kith-secondary kith-search-icon" data-open-message-search
                                    aria-controls="kith-message-search-panel" aria-expanded="false"
                                    aria-label="<?php esc_attr_e('Search messages', 'kith-live-chat'); ?>"
                                    title="<?php esc_attr_e('Search messages', 'kith-live-chat'); ?>">
                                    <?php Appearance::icon('search'); ?>
                                </button>
                                <a class="kith-secondary" data-telegram target="_blank" rel="noopener noreferrer" hidden><?php esc_html_e('Open in Telegram', 'kith-live-chat'); ?></a>
                                <button type="button" class="kith-secondary" data-status></button>
                            </div>
                        </header>
                        <details class="kith-thread-context" data-thread-context hidden>
                            <summary><?php esc_html_e('Conversation details', 'kith-live-chat'); ?></summary>
                            <div class="kith-context-fields">
                                <div class="kith-context-field" data-visitor-email-row hidden>
                                    <span><?php esc_html_e('Email', 'kith-live-chat'); ?></span>
                                    <a data-visitor-email></a>
                                </div>
                                <div class="kith-context-field" data-visitor-page hidden>
                                    <span><?php esc_html_e('Page at last message', 'kith-live-chat'); ?></span>
                                    <a target="_blank" rel="noopener noreferrer"></a>
                                </div>
                                <details class="kith-orders" data-orders hidden>
                                    <summary><span><?php esc_html_e('Linked orders', 'kith-live-chat'); ?></span><span data-order-purchase hidden></span></summary>
                                    <ul></ul>
                                </details>
                                <details class="kith-orders" data-account-history hidden>
                                    <summary><?php esc_html_e('Previous conversations', 'kith-live-chat'); ?></summary>
                                    <ul></ul>
                                </details>
                                <?php self::notes_panel(); ?>
                            </div>
                        </details>
                        <div class="kith-thread-content">
                            <?php self::message_search(); ?>
                            <p class="kith-state" data-delivery hidden></p>
                            <p class="kith-state" data-visitor-feedback hidden></p>
                            <div class="kith-history-actions">
                                <button type="button" class="kith-older" hidden><?php esc_html_e('Load earlier messages', 'kith-live-chat'); ?></button>
                                <button type="button" data-history-newer hidden><?php esc_html_e('Load newer messages', 'kith-live-chat'); ?></button>
                                <button type="button" data-history-latest hidden><?php esc_html_e('Back to latest messages', 'kith-live-chat'); ?></button>
                            </div>
                            <div class="kith-log" role="log" aria-label="<?php esc_attr_e('Messages', 'kith-live-chat'); ?>" tabindex="0">
                                <div class="kith-message-list"></div>
                                <div class="kith-message-list" data-history-window hidden></div>
                            </div>
                            <?php self::composer('operator'); ?>
                        </div>
                    </div>
                </section>
            </div>
        </div>
        <?php
    }

    private static function message_search(): void
    {
        ?>
        <section class="kith-message-search" id="kith-message-search-panel" data-message-search hidden
            aria-label="<?php esc_attr_e('Search messages', 'kith-live-chat'); ?>">
            <form class="kith-message-search-form" role="search">
                <input type="search" maxlength="160" autocomplete="off"
                    aria-label="<?php esc_attr_e('Search messages', 'kith-live-chat'); ?>"
                    placeholder="<?php esc_attr_e('Search messages', 'kith-live-chat'); ?>">
                <button type="button" class="kith-secondary kith-search-icon" data-close-message-search
                    aria-label="<?php esc_attr_e('Close search', 'kith-live-chat'); ?>">
                    <?php Appearance::icon('close'); ?>
                </button>
            </form>
            <p class="kith-search-status" data-message-search-status role="status" hidden></p>
            <ul class="kith-message-results" data-message-results></ul>
            <button type="button" class="kith-secondary" data-more-matches hidden><?php esc_html_e('More matches', 'kith-live-chat'); ?></button>
        </section>
        <?php
    }

    private static function composer(string $screen): void
    {
        ?>
        <form class="kith-compose">
            <p class="kith-notice" role="alert" hidden></p>
            <div class="kith-quote-draft" data-quote-draft hidden>
                <strong data-quote-author></strong>
                <span data-quote-excerpt></span>
                <button type="button" class="kith-quote-clear" data-clear-quote aria-label="<?php esc_attr_e('Remove quote', 'kith-live-chat'); ?>">
                    <?php Appearance::icon('close'); ?>
                </button>
            </div>
            <div class="kith-compose-box">
                <label class="kith-attach" title="<?php esc_attr_e('Attach file', 'kith-live-chat'); ?>">
                    <input class="kith-sr" type="file" accept=".jpg,.jpeg,.png,.gif,.webp,.pdf,.txt"
                        aria-label="<?php esc_attr_e('Attach file', 'kith-live-chat'); ?>">
                    <span><?php Appearance::icon('attach'); ?></span>
                </label>
                <label class="screen-reader-text kith-sr" for="kith-text-<?php echo esc_attr($screen); ?>"><?php esc_html_e('Message', 'kith-live-chat'); ?></label>
                <textarea id="kith-text-<?php echo esc_attr($screen); ?>" rows="1" enterkeyhint="send" maxlength="3500"
                    placeholder="<?php esc_attr_e('Write a message…', 'kith-live-chat'); ?>"></textarea>
                <button type="submit" class="kith-primary" aria-label="<?php esc_attr_e('Send', 'kith-live-chat'); ?>"
                    title="<?php esc_attr_e('Send', 'kith-live-chat'); ?>"><?php Appearance::icon('send'); ?></button>
            </div>
            <?php self::attachment_selection(); ?>
        </form>
        <?php
    }

    private static function notes_panel(): void
    {
        ?>
        <section class="kith-notes" aria-labelledby="kith-notes-title">
            <h3 id="kith-notes-title"><?php esc_html_e('Internal notes', 'kith-live-chat'); ?></h3>
            <form data-note-form>
                <label class="screen-reader-text kith-sr" for="kith-note-body"><?php esc_html_e('Internal note', 'kith-live-chat'); ?></label>
                <textarea id="kith-note-body" rows="2" maxlength="3500" required placeholder="<?php esc_attr_e('Write a note for your team…', 'kith-live-chat'); ?>"></textarea>
                <p class="kith-notice" role="alert" hidden></p>
                <button type="submit" class="kith-secondary"><?php esc_html_e('Add note', 'kith-live-chat'); ?></button>
            </form>
            <ul data-note-list aria-live="polite"></ul>
            <button type="button" class="kith-secondary" data-note-older hidden><?php esc_html_e('Load earlier notes', 'kith-live-chat'); ?></button>
        </section>
        <?php
    }

    public static function settings(): void
    {
        $setting = Telegram::settings();
        $contact_modes = Contacts::settings();
        $notice_key = 'kith_chat_notice_' . get_current_user_id();
        $notice = get_transient($notice_key);
        if ($notice) {
            delete_transient($notice_key);
        }
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Kith Live Chat settings', 'kith-live-chat'); ?></h1>
            <?php if ($notice) : ?>
                <div class="notice <?php echo $notice['ok'] ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html($notice['message']); ?></p></div>
            <?php endif; ?>
            <h2><?php esc_html_e('Website widget', 'kith-live-chat'); ?></h2>
            <p><a href="<?php echo esc_url(admin_url('admin.php?page=' . Appearance::PAGE)); ?>"><?php esc_html_e('Customize widget appearance', 'kith-live-chat'); ?></a></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('kith_chat_settings'); ?>
                <input type="hidden" name="action" value="kith_chat_settings">
                <label><input type="checkbox" name="widget" value="1" <?php checked((bool) get_option('kith_chat_widget', '1')); ?>>
                    <?php esc_html_e('Show the chat widget on the website', 'kith-live-chat'); ?>
                </label>
                <p><label><input type="checkbox" name="test_mode" value="1" aria-describedby="kith-test-mode-help" <?php checked(WidgetAccess::testing()); ?>>
                    <?php esc_html_e('Test mode: show the widget only to administrators', 'kith-live-chat'); ?></label></p>
                <p class="description" id="kith-test-mode-help"><?php esc_html_e('Keep the widget enabled and open the website while signed in as an administrator. Test chats appear in the inbox and are excluded from notifications and reports. Clear any external page cache after changing this setting.', 'kith-live-chat'); ?></p>
                <h3 id="kith-contact-settings"><?php esc_html_e('Contact details after the first message', 'kith-live-chat'); ?></h3>
                <p class="description"><?php esc_html_e('Visitors can send the first message before filling in these fields.', 'kith-live-chat'); ?></p>
                <table class="form-table" role="presentation">
                    <?php foreach (['name' => __('Name', 'kith-live-chat'), 'email' => __('Email', 'kith-live-chat')] as $field => $label) : ?>
                        <tr>
                            <th><label for="<?php echo esc_attr('kith-contact-mode-' . $field); ?>"><?php echo esc_html($label); ?></label></th>
                            <td><select id="<?php echo esc_attr('kith-contact-mode-' . $field); ?>" name="<?php echo esc_attr('contact_' . $field); ?>">
                                <option value="optional" <?php selected($contact_modes[$field], 'optional'); ?>><?php esc_html_e('Optional', 'kith-live-chat'); ?></option>
                                <option value="required" <?php selected($contact_modes[$field], 'required'); ?>><?php esc_html_e('Required', 'kith-live-chat'); ?></option>
                                <option value="hidden" <?php selected($contact_modes[$field], 'hidden'); ?>><?php esc_html_e('Hidden', 'kith-live-chat'); ?></option>
                            </select></td>
                        </tr>
                    <?php endforeach; ?>
                </table>
                <?php BusinessHours::fields(); ?>
                <p><label><input type="checkbox" name="email_replies" value="1" <?php checked(VisitorEmail::enabled()); ?>>
                    <?php esc_html_e('Email visitors about unread replies', 'kith-live-chat'); ?></label></p>
                <p><button class="button button-primary" name="task" value="widget"><?php esc_html_e('Save widget settings', 'kith-live-chat'); ?></button></p>
            </form>
            <hr>
            <?php Assistant::fields(); ?>
            <hr>
            <h2><?php esc_html_e('Telegram', 'kith-live-chat'); ?></h2>
            <?php if ($setting) : ?>
                <p><?php
                    /* translators: %s: Telegram username of the connected bot, without the @ prefix. */
                    echo esc_html(sprintf(__('Connected as @%s', 'kith-live-chat'), $setting['bot']));
                ?></p>
            <?php endif; ?>
            <p><?php esc_html_e('Add a dedicated bot as an administrator to a private Telegram supergroup with topics. Give the bot permission to manage topics.', 'kith-live-chat'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('kith_chat_settings'); ?>
                <input type="hidden" name="action" value="kith_chat_settings">
                <table class="form-table" role="presentation">
                    <tr>
                        <th><label for="kith-bot"><?php esc_html_e('Bot token', 'kith-live-chat'); ?></label></th>
                        <td><input class="regular-text" id="kith-bot" name="token" type="password" autocomplete="new-password"
                            placeholder="<?php echo $setting ? esc_attr__('Token is saved', 'kith-live-chat') : ''; ?>"></td>
                    </tr>
                    <tr>
                        <th><label for="kith-group"><?php esc_html_e('Supergroup ID', 'kith-live-chat'); ?></label></th>
                        <td><input class="regular-text" id="kith-group" name="group" type="text" value="<?php echo esc_attr($setting['group'] ?? ''); ?>" placeholder="-1001234567890"></td>
                    </tr>
                </table>
                <p>
                    <button name="task" value="connect" class="button button-primary"><?php esc_html_e('Verify and connect', 'kith-live-chat'); ?></button>
                    <?php if ($setting) : ?>
                        <button name="task" value="disconnect" class="button"><?php esc_html_e('Disconnect', 'kith-live-chat'); ?></button>
                    <?php endif; ?>
                </p>
            </form>
            <hr>
            <h2><?php esc_html_e('Email notifications', 'kith-live-chat'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('kith_chat_settings'); ?>
                <input type="hidden" name="action" value="kith_chat_settings">
                <table class="form-table" role="presentation">
                    <tr>
                        <th><label for="kith-email-recipients"><?php esc_html_e('Notification recipients', 'kith-live-chat'); ?></label></th>
                        <td>
                            <textarea class="large-text" id="kith-email-recipients" name="recipients" rows="3" aria-describedby="kith-email-help"><?php echo esc_textarea(implode("\n", EmailNotifications::recipients())); ?></textarea>
                            <p id="kith-email-help" class="description"><?php esc_html_e('When Telegram is disconnected, each new visitor message triggers an email to these addresses. Separate addresses with commas or new lines. Leave empty to disable email notifications.', 'kith-live-chat'); ?></p>
                        </td>
                    </tr>
                </table>
                <p><button name="task" value="email" class="button button-primary"><?php esc_html_e('Save email notifications', 'kith-live-chat'); ?></button></p>
            </form>
        </div>
        <?php
    }

    public static function save_settings(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage chat settings.', 'kith-live-chat'), '', ['response' => 403]);
        }
        check_admin_referer('kith_chat_settings');
        $task = self::submitted('task');
        switch ($task) {
            case 'widget':
                $hours = $_POST['hours'] ?? null;
                if (is_array($hours)) {
                    $result = BusinessHours::save(wp_unslash($hours));
                    if (is_wp_error($result)) {
                        break;
                    }
                    update_option(VisitorEmail::OPTION, self::submitted('email_replies') === '1' ? '1' : '0', false);
                }
                $widget_changed = update_option('kith_chat_widget', self::submitted('widget') === '1' ? '1' : '0');
                $test_changed = WidgetAccess::testing() !== (self::submitted('test_mode') === '1');
                if ($test_changed) {
                    update_option(WidgetAccess::TEST_OPTION, self::submitted('test_mode') === '1' ? '1' : '0');
                }
                Contacts::save(['name' => self::submitted('contact_name'), 'email' => self::submitted('contact_email')]);
                if (($widget_changed || $test_changed) && function_exists('rocket_clean_domain')) {
                    rocket_clean_domain();
                }
                $result = __('Widget settings saved.', 'kith-live-chat');
                break;
            case 'assistant':
                $instructions = $_POST['assistant_instructions'] ?? null;
                $result = Assistant::save(
                    self::submitted('assistant_key'),
                    self::submitted('assistant_clear_key') === '1',
                    is_string($instructions) ? wp_unslash($instructions) : null
                );
                break;
            case 'email':
                $input = $_POST['recipients'] ?? '';
                $result = EmailNotifications::save(is_string($input) ? wp_unslash($input) : $input);
                if (!is_wp_error($result)) {
                    $result = __('Email notification settings saved.', 'kith-live-chat');
                }
                break;
            case 'connect':
                $result = Telegram::connect(self::submitted('token'), self::submitted('group'));
                if (!is_wp_error($result)) {
                    $result = __('Telegram connected.', 'kith-live-chat');
                }
                break;
            case 'disconnect':
                $result = Telegram::disconnect();
                if (!is_wp_error($result)) {
                    $result = __('Telegram disconnected.', 'kith-live-chat');
                }
                break;
            default:
                $result = new \WP_Error('kith_task', __('Unknown settings action.', 'kith-live-chat'));
        }
        set_transient('kith_chat_notice_' . get_current_user_id(), [
            'ok' => !is_wp_error($result), 'message' => is_wp_error($result) ? $result->get_error_message() : $result,
        ], MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=kith-live-chat-settings'));
        exit;
    }

    private static function submitted(string $key): string
    {
        return isset($_POST[$key]) && is_string($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
    }
}
