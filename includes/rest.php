<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class Rest
{
    public static function register(): void
    {
        $visitor = [self::class, 'visitor_allowed'];
        $operator = static fn(): bool => current_user_can(INBOX_CAPABILITY);
        self::route('/visitor', 'GET', 'visitor_timeline', $visitor);
        self::route('/visitor', 'POST', 'visitor_send', $visitor);
        self::route('/visitor/contact', 'POST', 'visitor_contact', $visitor);
        self::route('/visitor/badge', 'GET', 'visitor_badge', $visitor);
        self::route('/visitor/read', 'POST', 'visitor_read', $visitor);
        self::route('/visitor/assistant', 'POST', 'visitor_assistant', $visitor);
        self::route('/visitor/feedback', 'POST', 'visitor_feedback', $visitor);
        self::route('/visitor/files/(?P<id>\d+)', 'GET', 'visitor_file', $visitor);
        self::route('/inbox', 'GET', 'inbox', $operator);
        self::route('/inbox/search', 'GET', 'search_inbox', $operator);
        self::route('/inbox/search/context', 'GET', 'search_context', $operator);
        self::route('/inbox/(?P<id>\d+)/reply', 'POST', 'staff_send', $operator);
        self::route('/inbox/(?P<id>\d+)/note', 'POST', 'staff_note', $operator);
        self::route('/inbox/(?P<id>\d+)/notes', 'GET', 'staff_notes', $operator);
        self::route('/inbox/(?P<id>\d+)/status', 'POST', 'staff_status', $operator);
        self::route('/inbox/(?P<id>\d+)/read', 'POST', 'staff_read', $operator);
        self::route('/inbox/files/(?P<id>\d+)', 'GET', 'staff_file', $operator);
        self::route('/telegram', 'POST', 'telegram', [self::class, 'telegram_allowed']);
        add_filter('rest_post_dispatch', [self::class, 'private_response'], 10, 3);
    }

    private static function route(string $path, string $method, string $callback, callable $permission): void
    {
        register_rest_route(ROUTE, $path, [
            'methods' => $method,
            'callback' => [self::class, $callback],
            'permission_callback' => $permission,
        ]);
    }

    public static function private_response(\WP_REST_Response $response, \WP_REST_Server $server, \WP_REST_Request $request): \WP_REST_Response
    {
        if (str_starts_with($request->get_route(), '/' . ROUTE . '/')) {
            $response->header('Cache-Control', 'private, no-store');
        }
        return $response;
    }

    public static function visitor_allowed(\WP_REST_Request $request): bool|\WP_Error
    {
        $testing = WidgetAccess::testing();
        if (!WidgetAccess::allowed() || $testing !== ($request->get_header('X-Kith-Test-Mode') === '1')) {
            return self::missing();
        }
        $token = (string) $request->get_header('X-Kith-Session');
        if (!preg_match('/^[a-f0-9]{64}$/D', $token) && ($testing || !VisitorEmail::looks_like_token($token))) {
            return new \WP_Error('kith_session', __('This chat session is invalid.', 'kith-live-chat'), ['status' => 403]);
        }
        return true;
    }

    private static function token_hash(\WP_REST_Request $request): string
    {
        $token = $request->get_header('X-Kith-Session');
        return hash('sha256', WidgetAccess::testing() ? 'test:' . get_current_user_id() . ':' . $token : $token);
    }

    private static function visitor(\WP_REST_Request $request): ?array
    {
        $token = (string) $request->get_header('X-Kith-Session');
        return VisitorEmail::looks_like_token($token) ? VisitorEmail::conversation($token) : Store::conversation('token_hash', self::token_hash($request));
    }

    private static function missing(): \WP_Error
    {
        return new \WP_Error('kith_missing', __('This conversation or file could not be found.', 'kith-live-chat'), ['status' => 404]);
    }

    private static function cursor(\WP_REST_Request $request, string $name): int
    {
        $value = $request->get_param($name);
        return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
    }

    public static function visitor_timeline(\WP_REST_Request $request): array|\WP_Error
    {
        $conversation = self::visitor($request);
        if (!$conversation) {
            return self::missing();
        }
        return Store::timeline($conversation, self::cursor($request, 'after'), self::cursor($request, 'before'))
            + ['contact' => Contacts::prompt($conversation)];
    }

    public static function visitor_contact(\WP_REST_Request $request): array|\WP_Error
    {
        $conversation = self::visitor($request);
        if (!$conversation) {
            return self::missing();
        }
        $result = Store::save_contact((int) $conversation['id'], [
            'name' => $request->get_param('name'),
            'email' => $request->get_param('email'),
            'skip' => $request->get_param('skip'),
        ]);
        return is_wp_error($result) ? $result : ['contact' => null];
    }

    public static function visitor_badge(\WP_REST_Request $request): array|\WP_Error
    {
        $conversation = self::visitor($request);
        return $conversation ? ['unread' => Store::unread($conversation)] : self::missing();
    }

    public static function visitor_read(\WP_REST_Request $request): array|\WP_Error
    {
        $conversation = self::visitor($request);
        if (!$conversation) {
            return self::missing();
        }
        Store::mark_read($conversation, self::cursor($request, 'through'));
        return ['ok' => true];
    }

    public static function visitor_feedback(\WP_REST_Request $request): array|\WP_Error
    {
        $conversation = self::visitor($request);
        if (!$conversation) {
            return self::missing();
        }
        $rating = $request->get_param('rating');
        $round = $request->get_param('round');
        if (!in_array($rating, ['yes', 'no'], true) || !is_scalar($round) || !ctype_digit((string) $round)) {
            return new \WP_Error('kith_feedback', __('Choose a feedback option.', 'kith-live-chat'), ['status' => 400]);
        }
        $saved = Store::save_feedback($conversation, (int) $round, $rating);
        return is_wp_error($saved) ? $saved : ['feedback' => $saved];
    }

    public static function visitor_assistant(\WP_REST_Request $request): array|\WP_Error
    {
        if (!WidgetAccess::testing()) {
            return self::missing();
        }
        $conversation = self::visitor($request);
        $message = Store::message(self::cursor($request, 'message'));
        if (!$conversation || !$message || (int) $message['conversation_id'] !== (int) $conversation['id']
            || $message['source'] !== 'visitor') {
            return self::missing();
        }
        Assistant::reply((int) $conversation['id'], (int) $message['id']);
        return ['ok' => true];
    }

    public static function visitor_send(\WP_REST_Request $request): array|\WP_Error
    {
        $payload = self::payload($request);
        if (is_wp_error($payload)) {
            return $payload;
        }
        $conversation = self::visitor($request);
        if (!$conversation && VisitorEmail::looks_like_token($request->get_header('X-Kith-Session'))) {
            return self::missing();
        }
        $hash = self::token_hash($request);
        $testing = WidgetAccess::testing();
        $key = 'guest:' . $payload['key'];
        if ($conversation && ($original = Store::seen_request((int) $conversation['id'], $key))) {
            if (!$testing) {
                WooCommerce::remember((int) $conversation['id']);
            }
            $result = ['conversation' => (int) $conversation['id'], 'message' => $original];
            if ($testing && Store::assistant_can_reply($conversation, $original)) {
                $result['assistant_pending'] = Assistant::queue($result['conversation'], $original);
            }
            return $result;
        }
        $identity = $conversation ? $conversation['token_hash'] : ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $bucket = 'kith_' . ($conversation ? 'message_' : 'new_') . substr(hash('sha256', $identity), 0, 32);
        $count = (int) get_transient($bucket);
        if ($count >= ($conversation ? 20 : 10)) {
            return new \WP_Error('kith_rate', __('Please wait a minute before sending again.', 'kith-live-chat'), ['status' => 429]);
        }
        set_transient($bucket, $count + 1, MINUTE_IN_SECONDS);
        $locale = $request->get_param('visitor_locale');
        $locale = is_string($locale) ? str_replace('-', '_', $locale) : '';
        $result = Store::append(
            $conversation ? (int) $conversation['id'] : $hash,
            'visitor', $key, '', $payload['body'], $payload['file'],
            PageContext::capture($request->get_param('page_url'), $request->get_param('page_title')),
            [
                'test_mode' => $testing,
                'visitor_user' => get_current_user_id(),
                'visitor_locale' => preg_match('/^[a-z]{2,3}(?:_[a-zA-Z0-9]+){0,3}$/D', $locale) && strlen($locale) <= 20 ? $locale : '',
            ]
        );
        if (!is_wp_error($result)) {
            if ($testing) {
                $result['assistant_pending'] = Assistant::queue($result['conversation'], $result['message']);
            } else {
                WooCommerce::remember($result['conversation']);
            }
        }
        return $result;
    }

    public static function inbox(\WP_REST_Request $request): array
    {
        $page = max(1, min(5000, self::cursor($request, 'page')));
        $selected = self::cursor($request, 'selected');
        $conversation = $selected ? Store::conversation('id', $selected) : null;
        if (self::cursor($request, 'before') && $conversation) {
            return ['selected' => Store::timeline($conversation, 0, self::cursor($request, 'before'), true)];
        }
        $data = self::cursor($request, 'thread_only') ? [] : Store::inbox($page);
        $after = self::cursor($request, 'after');
        $data['selected'] = $conversation ? Store::timeline($conversation, $after, 0, true) : null;
        if ($conversation) {
            $data['selected']['visitor_name'] = $conversation['visitor_name'];
            $data['selected']['visitor_email'] = $conversation['visitor_email'];
            if (!$after || $data['selected']['messages']) {
                $data['selected']['visitor_page'] = Store::visitor_page($selected);
            }
            $data['selected']['delivery'] = Store::delivery($selected);
            $data['selected']['notes'] = Store::notes($selected, self::cursor($request, 'notes_after'));
            if (self::cursor($request, 'orders')) {
                $history = Store::account_history($conversation);
                $data['selected']['history'] = $history;
                $data['selected']['orders'] = WooCommerce::orders(array_merge([$selected], array_column($history, 'id')));
            }
            if ($conversation['tg_thread'] && $conversation['tg_group'] === Telegram::destination()) {
                $data['selected']['telegram'] = 'https://t.me/c/' . substr($conversation['tg_group'], 4) . '/' . $conversation['tg_thread'];
            }
        }
        return $data;
    }

    public static function search_inbox(\WP_REST_Request $request): array|\WP_Error
    {
        $query = $request->get_param('q');
        $term = is_string($query) ? wp_html_excerpt(sanitize_text_field($query), 160) : '';
        $selected = self::cursor($request, 'selected');
        if (!$selected) {
            return Store::inbox(max(1, min(5000, self::cursor($request, 'page'))), $term);
        }
        if (!Store::conversation('id', $selected)) {
            return self::missing();
        }
        return $term === '' ? ['items' => [], 'has_next' => false]
            : Store::search_messages($selected, $term, self::cursor($request, 'before'));
    }

    public static function search_context(\WP_REST_Request $request): array|\WP_Error
    {
        $selected = self::cursor($request, 'selected');
        $id = self::cursor($request, 'message');
        $conversation = $selected ? Store::conversation('id', $selected) : null;
        $message = $id ? Store::message($id) : null;
        if (!$conversation || !$message || $message['source'] === 'note' || (int) $message['conversation_id'] !== $selected) {
            return self::missing();
        }
        $before = Store::timeline($conversation, 0, $id + 1, true, 25);
        $after = Store::timeline($conversation, $id, 0, true, 25);
        return [
            'messages' => array_merge($before['messages'], $after['messages']),
            'has_older' => $before['has_older'],
            'has_newer' => $after['more'],
        ];
    }

    public static function staff_send(\WP_REST_Request $request): array|\WP_Error
    {
        $payload = self::payload($request);
        if (is_wp_error($payload)) {
            return $payload;
        }
        $author = wp_html_excerpt(wp_get_current_user()->display_name, 100);
        return Store::append(
            (int) $request['id'], 'operator', 'staff:' . $payload['key'], $author,
            $payload['body'], $payload['file'], [], ['reply_to' => self::cursor($request, 'reply_to')]
        );
    }

    public static function staff_note(\WP_REST_Request $request): array|\WP_Error
    {
        $id = (int) $request['id'];
        if (!Store::conversation('id', $id)) {
            return self::missing();
        }
        $payload = self::payload($request);
        if (is_wp_error($payload)) {
            return $payload;
        }
        if ($payload['file']) {
            return new \WP_Error('kith_note_file', __('Internal notes support text only.', 'kith-live-chat'), ['status' => 400]);
        }
        $author = wp_html_excerpt(wp_get_current_user()->display_name, 100);
        $saved = Store::save_note($id, 'note:' . $payload['key'], $author, $payload['body']);
        return is_wp_error($saved) ? $saved : ['ok' => true];
    }

    public static function staff_notes(\WP_REST_Request $request): array|\WP_Error
    {
        $id = (int) $request['id'];
        return Store::conversation('id', $id) ? Store::notes($id, 0, self::cursor($request, 'before')) : self::missing();
    }

    public static function staff_status(\WP_REST_Request $request): array|\WP_Error
    {
        $status = $request->get_param('status');
        if (!in_array($status, ['open', 'closed'], true)) {
            return new \WP_Error('kith_status', __('Choose an open or closed status.', 'kith-live-chat'), ['status' => 400]);
        }
        $result = Store::change_status((int) $request['id'], $status);
        return is_wp_error($result) ? $result : ['status' => $status];
    }

    public static function staff_read(\WP_REST_Request $request): array|\WP_Error
    {
        $conversation = Store::conversation('id', (int) $request['id']);
        if (!$conversation) {
            return self::missing();
        }
        Store::mark_read($conversation, self::cursor($request, 'through'), true);
        return ['ok' => true];
    }

    private static function payload(\WP_REST_Request $request): array|\WP_Error
    {
        $body = $request->get_param('body') ?? '';
        $key = $request->get_param('key');
        if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key) || !is_string($body)) {
            return new \WP_Error('kith_message', __('Invalid message.', 'kith-live-chat'), ['status' => 400]);
        }
        $body = trim(sanitize_textarea_field(str_replace(["\r\n", "\r"], "\n", $body)));
        $files = $request->get_file_params();
        $file = null;
        if (isset($files['attachment'])) {
            $upload = $files['attachment'];
            if (!isset($upload['error'], $upload['tmp_name'], $upload['name'], $upload['size']) || is_array($upload['error'])) {
                return new \WP_Error('kith_upload', __('Invalid attachment.', 'kith-live-chat'), ['status' => 400]);
            }
            if ($upload['error'] === UPLOAD_ERR_INI_SIZE || $upload['size'] > Store::MAX_FILE) {
                return new \WP_Error('kith_file_size', __('Choose a file up to 5 MB.', 'kith-live-chat'), ['status' => 413]);
            }
            if ($upload['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
                return new \WP_Error('kith_upload', __('The attachment could not be uploaded.', 'kith-live-chat'), ['status' => 400]);
            }
            $bytes = file_get_contents($upload['tmp_name'], false, null, 0, Store::MAX_FILE + 1);
            $file = Store::validate_file($upload['name'], $bytes === false ? '' : $bytes);
            if (is_wp_error($file)) {
                return $file;
            }
        }
        $limit = $file ? 800 : 3500;
        if (($body === '' && !$file) || !preg_match('/^.{0,' . $limit . '}$/usD', $body)) {
            return new \WP_Error(
                'kith_body',
                /* translators: %d: Maximum message length in characters. */
                sprintf(__('Enter a message up to %d characters or attach a file.', 'kith-live-chat'), $limit),
                ['status' => 400]
            );
        }
        return ['key' => $key, 'body' => $body, 'file' => $file];
    }

    public static function visitor_file(\WP_REST_Request $request): array|\WP_Error
    {
        $conversation = self::visitor($request);
        return $conversation ? self::file((int) $request['id'], (int) $conversation['id']) : self::missing();
    }

    public static function staff_file(\WP_REST_Request $request): array|\WP_Error
    {
        return self::file((int) $request['id']);
    }

    private static function file(int $id, int $conversation = 0): array|\WP_Error
    {
        $message = Store::message($id);
        if (!$message || !$message['file_name'] || ($conversation && $conversation !== (int) $message['conversation_id'])) {
            return self::missing();
        }
        $file = Store::file($id);
        if (!$file || $file['bytes'] === false) {
            return self::missing();
        }
        return ['name' => $message['file_name'], 'mime' => $file['mime'], 'data' => base64_encode($file['bytes'])];
    }

    public static function telegram_allowed(\WP_REST_Request $request): bool
    {
        $secret = Telegram::settings()['secret'] ?? '';
        return $secret !== '' && hash_equals($secret, $request->get_header('X-Telegram-Bot-Api-Secret-Token'));
    }

    public static function telegram(\WP_REST_Request $request): array|\WP_Error
    {
        $params = $request->get_json_params();
        $result = Telegram::incoming(is_array($params) ? $params : []);
        return is_wp_error($result) ? $result : ['ok' => true];
    }
}
