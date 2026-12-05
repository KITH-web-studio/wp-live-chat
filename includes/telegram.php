<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class Telegram
{
    public const OPTION = 'kith_chat_telegram';
    // Default forum topic stickers from getForumTopicIconStickers.
    private const TOPIC_ICONS = [
        'icon_waiting' => '5379748062124056162', // ❗
        'icon_replied' => '5237699328843200968', // ✅
        'icon_closed' => '5357315181649076022', // 📁
    ];

    public static function settings(): array
    {
        return get_option(self::OPTION, []) ?: [];
    }

    public static function destination(): string
    {
        return self::settings()['group'] ?? '';
    }

    public static function connect(string $token, string $group): array|\WP_Error
    {
        $current = self::settings();
        $token = $token ?: ($current['token'] ?? '');
        if (!preg_match('/^\d+:[A-Za-z0-9_-]{20,100}$/D', $token) || !preg_match('/^-100[0-9]{5,19}$/D', $group)) {
            return new \WP_Error('kith_telegram_settings', __('Enter a bot token and the Telegram supergroup ID.', 'kith-live-chat'));
        }
        $url = rest_url(ROUTE . '/telegram');
        $host = wp_parse_url($url, PHP_URL_HOST);
        if (wp_parse_url($url, PHP_URL_SCHEME) !== 'https' || !is_string($host) || preg_match('/(?:\.test|\.local|^localhost)$/i', $host)) {
            return new \WP_Error('kith_webhook_url', __('Telegram needs a publicly reachable HTTPS WordPress URL.', 'kith-live-chat'));
        }

        if ($current && !hash_equals($current['token'], $token)) {
            return new \WP_Error('kith_telegram_switch', __('Disconnect the current bot before connecting another one.', 'kith-live-chat'));
        }
        $bot = self::call($token, 'getMe');
        if (is_wp_error($bot)) {
            return $bot;
        }
        $chat = self::call($token, 'getChat', ['chat_id' => $group]);
        if (is_wp_error($chat)) {
            return $chat;
        }
        if (($chat['type'] ?? '') !== 'supergroup' || empty($chat['is_forum']) || !empty($chat['username']) || !empty($chat['active_usernames'])) {
            return new \WP_Error('kith_telegram_group', __('Use a private Telegram supergroup with topics enabled.', 'kith-live-chat'));
        }
        $member = self::call($token, 'getChatMember', ['chat_id' => $group, 'user_id' => $bot['id']]);
        if (is_wp_error($member)) {
            return $member;
        }
        if (($member['status'] ?? '') !== 'administrator' || empty($member['can_manage_topics'])) {
            return new \WP_Error('kith_telegram_rights', __('Give the bot administrator access and permission to manage topics.', 'kith-live-chat'));
        }
        $hook = self::call($token, 'getWebhookInfo');
        if (is_wp_error($hook)) {
            return $hook;
        }
        if (!empty($hook['url']) && $hook['url'] !== $url) {
            return new \WP_Error('kith_telegram_webhook_in_use', __('This bot already has a webhook for another service. Use a dedicated bot.', 'kith-live-chat'));
        }

        $settings = [
            'token' => $token, 'group' => $group,
            'secret' => $current['secret'] ?? bin2hex(random_bytes(32)),
            'bot' => (string) ($bot['username'] ?? ''),
        ];
        $result = self::call($token, 'setWebhook', [
            'url' => $url, 'secret_token' => $settings['secret'], 'allowed_updates' => ['message'],
        ]);
        if (is_wp_error($result)) {
            return $result;
        }
        update_option(self::OPTION, $settings, false);
        return $settings;
    }

    public static function disconnect(): bool|\WP_Error
    {
        $settings = self::settings();
        if (!$settings) {
            return true;
        }
        $hook = self::call($settings['token'], 'getWebhookInfo');
        if (is_wp_error($hook) && (int) ($hook->get_error_data('kith_telegram_http')['api_code'] ?? 0) !== 401) {
            return $hook;
        }
        if (!is_wp_error($hook) && ($hook['url'] ?? '') === rest_url(ROUTE . '/telegram')) {
            $result = self::call($settings['token'], 'deleteWebhook');
            if (is_wp_error($result)) {
                return $result;
            }
        }
        delete_option(self::OPTION);
        return true;
    }

    public static function deliver(array $job, array $settings): mixed
    {
        global $wpdb;
        $group = $settings['group'];
        $token = $settings['token'];
        $conversation = Store::conversation('id', (int) $job['conversation_id']);
        if (!$conversation || $job['destination'] !== $group) {
            return new \WP_Error('kith_telegram_obsolete', __('The Telegram destination changed.', 'kith-live-chat'), ['permanent' => true]);
        }
        $thread = $conversation['tg_group'] === $group ? (int) $conversation['tg_thread'] : 0;
        if (isset(self::TOPIC_ICONS[$job['kind']])) {
            $latest = Store::latest_topic_icon_job((int) $conversation['id'], $group);
            if (!$thread || (int) ($latest['id'] ?? 0) !== (int) $job['id']) {
                return true;
            }
            $result = self::call($token, 'editForumTopic', [
                'chat_id' => $group, 'message_thread_id' => $thread,
                'icon_custom_emoji_id' => self::TOPIC_ICONS[$job['kind']],
            ]);
            return is_wp_error($result) && str_contains($result->get_error_message(), 'TOPIC_NOT_MODIFIED') ? true : $result;
        }
        if ($job['kind'] === 'rename') {
            if (!$thread || $conversation['visitor_name'] === '') {
                return true;
            }
            $result = self::call($token, 'editForumTopic', [
                'chat_id' => $group, 'message_thread_id' => $thread, 'name' => self::topic_name($conversation),
            ]);
            return is_wp_error($result) && str_contains($result->get_error_message(), 'TOPIC_NOT_MODIFIED') ? true : $result;
        }
        if ($job['kind'] !== 'message') {
            if (!$thread || $conversation['status'] !== $job['kind']) {
                return true;
            }
            $result = self::call($token, $job['kind'] === 'closed' ? 'closeForumTopic' : 'reopenForumTopic', [
                'chat_id' => $group, 'message_thread_id' => $thread,
            ]);
            if (is_wp_error($result) && str_contains($result->get_error_message(), 'TOPIC_NOT_MODIFIED')) {
                return true;
            }
            return $result;
        }

        if (!$thread) {
            $topic = self::call($token, 'createForumTopic', [
                'chat_id' => $group,
                'name' => self::topic_name($conversation),
            ]);
            if (is_wp_error($topic)) {
                return $topic;
            }
            $thread = (int) ($topic['message_thread_id'] ?? 0);
            if (!$thread || $wpdb->update(Store::table('conversations'), [
                'tg_group' => $group, 'tg_thread' => $thread, 'tg_status_message' => 0,
            ], ['id' => $conversation['id']]) === false) {
                return new \WP_Error('kith_telegram_topic', __('The Telegram topic could not be linked.', 'kith-live-chat'));
            }
        }

        $message = Store::message((int) $job['message_id']);
        if (!$message) {
            return new \WP_Error('kith_telegram_missing', __('The message was removed.', 'kith-live-chat'), ['permanent' => true]);
        }
        $text = $message['body'];
        if ($message['source'] === 'operator') {
            /* translators: %s: Display name of the operator who replied from WordPress. */
            $text = sprintf(__('%s (WordPress)', 'kith-live-chat'), $message['author']) . "\n" . $text;
        }

        $fields = ['chat_id' => $group, 'message_thread_id' => $thread];
        if ($message['reply_to']) {
            $quoted = Store::message((int) $message['reply_to']);
            if ($quoted && $quoted['telegram_group'] === $group && $quoted['telegram_message']) {
                $fields['reply_parameters'] = ['message_id' => (int) $quoted['telegram_message'], 'allow_sending_without_reply' => true];
            }
        }
        $file = null;
        if (!$message['file_name']) {
            $method = 'sendMessage';
            $fields += ['text' => $text, 'link_preview_options' => ['is_disabled' => true]];
        } else {
            $file = Store::file((int) $message['id']);
            if (!$file || $file['bytes'] === false) {
                return new \WP_Error('kith_telegram_missing', __('The attachment was removed.', 'kith-live-chat'), ['permanent' => true]);
            }
            $file['name'] = $message['file_name'];
            $method = 'sendDocument';
            $fields += ['caption' => $text];
        }
        if (!empty($message['page_url'])) {
            $label = $message['page_title'] === ''
                ? __('Open visitor page', 'kith-live-chat')
                : wp_html_excerpt($message['page_title'], 46, '…');
            $fields['reply_markup'] = ['inline_keyboard' => [[['text' => $label, 'url' => $message['page_url']]]]];
        }
        $result = self::call($token, $method, $fields, $file);
        if (isset($fields['reply_markup']) && is_wp_error($result)
            && str_contains($result->get_error_message(), 'BUTTON_URL_INVALID')) {
            unset($fields['reply_markup']);
            $result = self::call($token, $method, $fields, $file);
        }
        if (!is_wp_error($result) && !empty($result['message_id'])) {
            $wpdb->update(Store::table('messages'), ['telegram_group' => $group, 'telegram_message' => (int) $result['message_id']], ['id' => $message['id']]);
        }
        return $result;
    }

    private static function topic_name(array $conversation): string
    {
        if ($conversation['visitor_name'] !== '') {
            return $conversation['visitor_name'] . ' · #' . $conversation['id'];
        }
        /* translators: %d: Website chat ID used in the Telegram topic name. */
        return sprintf(__('Website chat #%d', 'kith-live-chat'), $conversation['id']);
    }

    public static function incoming(array $update): bool|\WP_Error
    {
        $settings = self::settings();
        $message = $update['message'] ?? [];
        $group = (string) ($message['chat']['id'] ?? '');
        $thread = (int) ($message['message_thread_id'] ?? 0);
        if ($group !== ($settings['group'] ?? '') || !$thread || !empty($message['from']['is_bot'])) {
            return true;
        }
        $conversation = Store::topic($group, $thread);
        if (!$conversation) {
            return true;
        }
        $id = (int) $conversation['id'];

        $telegram_id = (int) ($message['message_id'] ?? 0);
        if (!$telegram_id) {
            return true;
        }
        if (isset($message['forum_topic_closed']) || isset($message['forum_topic_reopened'])) {
            return Store::change_status($id, isset($message['forum_topic_closed']) ? 'closed' : 'open', $telegram_id);
        }
        $key = 'tg:' . $group . ':' . $telegram_id;
        if (Store::seen_request($id, $key)) {
            return true;
        }
        $name = sanitize_text_field(trim(($message['from']['first_name'] ?? '') . ' ' . ($message['from']['last_name'] ?? '')));
        $body = sanitize_textarea_field($message['text'] ?? $message['caption'] ?? '');
        $file = null;
        if (!empty($message['document']['file_id'])) {
            $file = self::fetch_file($settings['token'], $message['document'], $message['document']['file_name'] ?? '');
        } elseif (!empty($message['photo'])) {
            $photo = end($message['photo']);
            $file = self::fetch_file($settings['token'], $photo, 'photo-' . $telegram_id . '.jpg');
        }
        if (is_wp_error($file)) {
            if ((int) ($file->get_error_data()['status'] ?? 0) === 503) {
                return $file;
            }
            $body = trim($body . "\n\n" . __('The Telegram attachment could not be included.', 'kith-live-chat'));
            $file = null;
        }
        if ($body === '' && !$file) {
            return true;
        }
        $quoted = Store::telegram_quote($id, $group, (int) ($message['reply_to_message']['message_id'] ?? 0));
        $result = Store::append($id, 'telegram', $key, wp_html_excerpt($name, 100), $body, $file, [], [
            'reply_to' => $quoted, 'telegram_group' => $group, 'telegram_message' => $telegram_id,
        ]);
        return is_wp_error($result) ? $result : true;
    }

    private static function fetch_file(string $token, array $remote, string $name): array|\WP_Error
    {
        if ((int) ($remote['file_size'] ?? 0) > Store::MAX_FILE) {
            return new \WP_Error('kith_file_size', __('This attachment exceeds 5 MB.', 'kith-live-chat'));
        }
        $file = self::call($token, 'getFile', ['file_id' => $remote['file_id']]);
        if (is_wp_error($file)) {
            return new \WP_Error('kith_telegram_file', __('Telegram could not provide the file.', 'kith-live-chat'), [
                'status' => !empty($file->get_error_data()['permanent']) ? 422 : 503,
            ]);
        }
        $path = $file['file_path'] ?? '';
        if (!preg_match('#^[A-Za-z0-9_-]+/[A-Za-z0-9_.-]+$#D', $path)) {
            return new \WP_Error('kith_telegram_file', __('Telegram supplied an invalid file path.', 'kith-live-chat'));
        }
        $response = wp_remote_get('https://api.telegram.org/file/bot' . $token . '/' . $path, [
            'timeout' => 8, 'redirection' => 0, 'limit_response_size' => Store::MAX_FILE + 1,
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return new \WP_Error('kith_telegram_file', __('The Telegram file could not be downloaded.', 'kith-live-chat'), ['status' => 503]);
        }
        return Store::validate_file($name ?: basename($path), wp_remote_retrieve_body($response));
    }

    private static function call(string $token, string $method, array $fields = [], ?array $file = null): mixed
    {
        $type = 'application/json';
        $body = wp_json_encode($fields ?: new \stdClass());
        if ($file) {
            $boundary = 'kith-' . bin2hex(random_bytes(16));
            $type = 'multipart/form-data; boundary=' . $boundary;
            $body = '';
            foreach ($fields as $key => $value) {
                if (is_array($value)) {
                    $value = wp_json_encode($value);
                }
                $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$key\"\r\n\r\n$value\r\n";
            }
            $file_name = rawurlencode($file['name']);
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"document\"; filename=\"$file_name\"\r\n";
            $body .= "Content-Type: {$file['mime']}\r\n\r\n{$file['bytes']}\r\n--$boundary--\r\n";
        }
        $response = wp_remote_post('https://api.telegram.org/bot' . $token . '/' . $method, [
            'headers' => ['Content-Type' => $type], 'body' => $body, 'timeout' => 8, 'redirection' => 0,
        ]);
        if (is_wp_error($response)) {
            return new \WP_Error('kith_telegram_network', __('Could not reach Telegram.', 'kith-live-chat'));
        }
        $result = json_decode(wp_remote_retrieve_body($response), true);
        if (empty($result['ok'])) {
            $code = (int) ($result['error_code'] ?? wp_remote_retrieve_response_code($response));
            return new \WP_Error('kith_telegram_http', sanitize_text_field($result['description'] ?? __('Telegram rejected the request.', 'kith-live-chat')), [
                'api_code' => $code, 'retry_after' => (int) ($result['parameters']['retry_after'] ?? 0),
                'permanent' => in_array($code, [400, 401, 403, 404], true),
            ]);
        }
        return $result['result'];
    }
}
