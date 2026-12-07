<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class Store
{
    public const MAX_FILE = 5 * 1024 * 1024;
    public const SCHEMA_VERSION = '4';
    private const CONTACT_EVENT = 'system:contact';

    public static function table(string $name): string
    {
        global $wpdb;
        return $wpdb->prefix . 'kith_chat_' . $name;
    }

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $conversations = self::table('conversations');
        $messages = self::table('messages');
        $files = self::table('files');
        $outbox = self::table('outbox');
        $catalog = self::table('catalog');

        dbDelta([
            "CREATE TABLE $conversations (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                token_hash char(64) NOT NULL,
                test_mode tinyint(1) unsigned NOT NULL DEFAULT 0,
                status varchar(10) NOT NULL DEFAULT 'open',
                contacts_done tinyint(1) unsigned NOT NULL DEFAULT 1,
                visitor_name varchar(80) NOT NULL DEFAULT '',
                visitor_email varchar(254) NOT NULL DEFAULT '',
                visitor_user bigint(20) unsigned NOT NULL DEFAULT 0,
                visitor_locale varchar(20) NOT NULL DEFAULT '',
                assistant_context text DEFAULT NULL,
                feedback_round bigint(20) unsigned NOT NULL DEFAULT 0,
                feedback varchar(8) NOT NULL DEFAULT '',
                tg_group varchar(24) DEFAULT NULL,
                tg_thread bigint(20) unsigned DEFAULT NULL,
                tg_status_message bigint(20) unsigned NOT NULL DEFAULT 0,
                guest_read bigint(20) unsigned NOT NULL DEFAULT 0,
                staff_read bigint(20) unsigned NOT NULL DEFAULT 0,
                last_message bigint(20) unsigned NOT NULL DEFAULT 0,
                last_visitor bigint(20) unsigned NOT NULL DEFAULT 0,
                updated datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY guest_token (token_hash),
                UNIQUE KEY telegram_topic (tg_group,tg_thread),
                KEY visitor_history (visitor_user,id),
                KEY last_message (last_message)
            ) ENGINE=InnoDB $charset;",
            "CREATE TABLE $messages (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                conversation_id bigint(20) unsigned NOT NULL,
                source varchar(12) NOT NULL,
                request_key varchar(72) NOT NULL,
                author varchar(100) NOT NULL DEFAULT '',
                body text NOT NULL,
                file_name varchar(255) NOT NULL DEFAULT '',
                reply_to bigint(20) unsigned NOT NULL DEFAULT 0,
                telegram_group varchar(24) NOT NULL DEFAULT '',
                telegram_message bigint(20) unsigned NOT NULL DEFAULT 0,
                page_url varchar(1024) NOT NULL DEFAULT '',
                page_title varchar(160) NOT NULL DEFAULT '',
                created datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY request_key (conversation_id,request_key),
                KEY timeline (conversation_id,id),
                KEY telegram_message (conversation_id,telegram_group,telegram_message),
                KEY report_period (source,created,conversation_id),
                KEY unread (conversation_id,source,id)
            ) ENGINE=InnoDB $charset;",
            "CREATE TABLE $files (
                message_id bigint(20) unsigned NOT NULL,
                mime varchar(100) NOT NULL,
                contents longblob NOT NULL,
                PRIMARY KEY  (message_id)
            ) ENGINE=InnoDB $charset;",
            "CREATE TABLE $outbox (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                conversation_id bigint(20) unsigned NOT NULL,
                message_id bigint(20) unsigned NOT NULL DEFAULT 0,
                destination varchar(254) NOT NULL,
                kind varchar(12) NOT NULL,
                state varchar(10) NOT NULL DEFAULT 'pending',
                attempts int(10) unsigned NOT NULL DEFAULT 0,
                available datetime NOT NULL,
                error varchar(255) NOT NULL DEFAULT '',
                PRIMARY KEY  (id),
                KEY due (state,available,id),
                KEY conversation_state (conversation_id,state,id)
            ) ENGINE=InnoDB $charset;",
            "CREATE TABLE $catalog (
                product_id bigint(20) unsigned NOT NULL,
                title text NOT NULL,
                facets text NOT NULL,
                description text NOT NULL,
                PRIMARY KEY  (product_id),
                FULLTEXT KEY catalog_text (title,facets,description)
            ) ENGINE=InnoDB $charset;",
        ]);

        $role = get_role('administrator');
        if ($role) {
            $role->add_cap(INBOX_CAPABILITY);
        }
        update_option('kith_chat_schema', self::SCHEMA_VERSION, false);
        if (!wp_next_scheduled(Outbox::CRON)) {
            wp_schedule_event(time() + 60, 'kith_chat_minute', Outbox::CRON);
        }
    }

    public static function conversation(string $column, string|int $value): ?array
    {
        global $wpdb;
        $table = self::table('conversations');
        if ($column === 'token_hash') {
            return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE token_hash = %s", $value), ARRAY_A);
        }
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $value), ARRAY_A);
    }

    public static function topic(string $group, int $thread): ?array
    {
        global $wpdb;
        $table = self::table('conversations');
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $table WHERE tg_group = %s AND tg_thread = %d",
            $group,
            $thread
        ), ARRAY_A);
    }

    public static function message(int $id): ?array
    {
        global $wpdb;
        $table = self::table('messages');
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id), ARRAY_A);
    }

    public static function save_note(int $id, string $key, string $author, string $body): bool|\WP_Error
    {
        global $wpdb;
        $table = self::table('messages');
        $conversations = self::table('conversations');
        $saved = $wpdb->query($wpdb->prepare(
            "INSERT INTO $table (conversation_id,source,request_key,author,body,created)
             SELECT id,'note',%s,%s,%s,%s FROM $conversations WHERE id = %d
             ON DUPLICATE KEY UPDATE $table.id = $table.id",
            $key, $author, $body, gmdate('Y-m-d H:i:s'), $id
        ));
        return $saved === false ? self::database_error() : true;
    }

    public static function notes(int $id, int $after = 0, int $before = 0): array
    {
        global $wpdb;
        $table = self::table('messages');
        $direction = $after ? 'ASC' : 'DESC';
        $boundary = $before ? $wpdb->prepare('AND id < %d', $before) : $wpdb->prepare('AND id > %d', $after);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id,author,body,created FROM $table WHERE conversation_id = %d AND source = 'note' $boundary ORDER BY id $direction LIMIT 21",
            $id
        ), ARRAY_A) ?: [];
        $more = count($rows) > 20;
        $items = array_slice($rows, 0, 20);
        foreach ($items as &$item) {
            $item['id'] = (int) $item['id'];
            $item['created'] = str_replace(' ', 'T', $item['created']) . 'Z';
        }
        return ['items' => $after ? array_reverse($items) : $items, 'has_older' => !$after && $more, 'more' => $after > 0 && $more];
    }

    public static function save_feedback(array $conversation, int $round, string $rating): string|\WP_Error
    {
        global $wpdb;
        $table = self::table('conversations');
        $id = (int) $conversation['id'];
        if ($wpdb->update($table, ['feedback' => $rating], ['id' => $id, 'status' => 'closed', 'feedback_round' => $round, 'feedback' => '']) === false) {
            return self::database_error();
        }
        $current = self::conversation('id', $id);
        if (!$current || $current['status'] !== 'closed' || (int) $current['feedback_round'] !== $round) {
            return new \WP_Error('kith_feedback_expired', __('This conversation is open again.', 'kith-live-chat'), ['status' => 409]);
        }
        return $current['feedback'];
    }

    public static function account_history(array $conversation): array
    {
        if (empty($conversation['visitor_user'])) {
            return [];
        }
        global $wpdb;
        $table = self::table('conversations');
        return $wpdb->get_results($wpdb->prepare(
            "SELECT id,status,updated FROM $table WHERE visitor_user = %d AND id <> %d ORDER BY id DESC LIMIT 8",
            $conversation['visitor_user'], $conversation['id']
        ), ARRAY_A) ?: [];
    }

    public static function telegram_quote(int $id, string $group, int $message): int
    {
        if (!$message) {
            return 0;
        }
        global $wpdb;
        $table = self::table('messages');
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $table WHERE conversation_id = %d AND telegram_group = %s AND telegram_message = %d",
            $id, $group, $message
        )) ?: (int) self::seen_request($id, 'tg:' . $group . ':' . $message);
    }

    public static function seen_request(int $id, string $key): ?int
    {
        global $wpdb;
        $table = self::table('messages');
        $result = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $table WHERE conversation_id = %d AND request_key = %s",
            $id,
            $key
        ));
        return $result ? (int) $result : null;
    }

    public static function append(
        int|string $conversation,
        string $source,
        string $key,
        string $author,
        string $body,
        ?array $file = null,
        array $page = [],
        array $context = []
    ): array|\WP_Error {
        global $wpdb;
        $conversations = self::table('conversations');
        $now = gmdate('Y-m-d H:i:s');
        $wpdb->query('START TRANSACTION');

        try {
            if (is_string($conversation)) {
                self::write($wpdb->query($wpdb->prepare(
                    "INSERT INTO $conversations (token_hash,updated,contacts_done,test_mode) VALUES (%s,%s,%d,%d)
                    ON DUPLICATE KEY UPDATE id = id",
                    $conversation,
                    $now,
                    (int) !array_diff(Contacts::settings(), ['hidden']),
                    (int) !empty($context['test_mode'])
                )));
                $selector = $wpdb->prepare('token_hash = %s', $conversation);
            } else {
                $selector = $wpdb->prepare('id = %d', $conversation);
            }

            $row = $wpdb->get_row("SELECT * FROM $conversations WHERE $selector FOR UPDATE", ARRAY_A);
            if (!$row) {
                $wpdb->query('ROLLBACK');
                return new \WP_Error('kith_missing_chat', __('Conversation not found.', 'kith-live-chat'), ['status' => 404]);
            }

            $id = (int) $row['id'];
            $duplicate = self::seen_request($id, $key);
            if ($duplicate) {
                self::write($wpdb->query('COMMIT'));
                return ['conversation' => $id, 'message' => $duplicate];
            }
            if ($source === 'ai' && !self::assistant_can_reply($row, (int) ($context['assistant_message'] ?? 0))) {
                self::write($wpdb->query('COMMIT'));
                return ['conversation' => $id, 'message' => 0];
            }
            $contact = $source === 'visitor' ? Contacts::prompt($row) : null;
            if ($contact && in_array('required', $contact, true)) {
                $wpdb->query('ROLLBACK');
                return Contacts::required_error($contact);
            }
            if ($source === 'operator' && $row['status'] === 'closed') {
                $wpdb->query('ROLLBACK');
                return new \WP_Error('kith_closed', __('Reopen this conversation to reply.', 'kith-live-chat'), ['status' => 409]);
            }

            $reply_to = (int) ($context['reply_to'] ?? 0);
            if ($reply_to) {
                $quoted = self::message($reply_to);
                if (!$quoted || (int) $quoted['conversation_id'] !== $id || !in_array($quoted['source'], ['visitor', 'operator', 'telegram'], true)) {
                    $wpdb->query('ROLLBACK');
                    return new \WP_Error('kith_invalid_quote', __('The quoted message is unavailable.', 'kith-live-chat'), ['status' => 400]);
                }
            }

            self::write($wpdb->insert(self::table('messages'), [
                'conversation_id' => $id, 'source' => $source, 'request_key' => $key,
                'author' => $author, 'body' => $body, 'file_name' => $file['name'] ?? '',
                'reply_to' => $reply_to, 'telegram_group' => $context['telegram_group'] ?? '',
                'telegram_message' => $context['telegram_message'] ?? 0,
                'page_url' => $page['url'] ?? '', 'page_title' => $page['title'] ?? '', 'created' => $now,
            ]));
            $message = (int) $wpdb->insert_id;
            if ($file) {
                self::write($wpdb->insert(self::table('files'), [
                    'message_id' => $message, 'mime' => $file['mime'], 'contents' => base64_encode($file['bytes']),
                ]));
            }

            $changes = ['last_message' => $message, 'updated' => $now];
            if ($source === 'ai' && isset($context['assistant_context'])) {
                $changes['assistant_context'] = wp_json_encode($context['assistant_context'], JSON_UNESCAPED_UNICODE);
            }
            if ($source === 'visitor') {
                $changes['last_visitor'] = $message;
                if (!$row['visitor_user'] && !empty($context['visitor_user'])) {
                    $changes['visitor_user'] = (int) $context['visitor_user'];
                }
                if (!empty($context['visitor_locale'])) {
                    $changes['visitor_locale'] = $context['visitor_locale'];
                }
            }

            $group = $row['test_mode'] ? '' : Telegram::destination();
            $mirror = $group !== '' && $source !== 'telegram';
            $recipients = !$row['test_mode'] && !$group && $source === 'visitor' ? EmailNotifications::recipients() : [];
            if ($row['status'] === 'closed') {
                $changes['status'] = 'open';
                if ($mirror && $row['tg_group'] === $group && $row['tg_thread']) {
                    self::enqueue($id, 0, $group, 'open', $now);
                }
            }
            if ($mirror) {
                self::enqueue($id, $message, $group, 'message', $now);
            }
            $icon_queued = $group && self::queue_topic_icon($row, $group, $source === 'visitor' ? 'icon_waiting' : 'icon_replied', $now);
            $reply_email = !$row['test_mode'] && in_array($source, ['operator', 'telegram'], true)
                && VisitorEmail::enabled() && is_email($row['visitor_email']);
            if ($reply_email) {
                self::enqueue($id, $message, $row['visitor_email'], 'reply_email', gmdate('Y-m-d H:i:s', time() + VisitorEmail::DELAY));
            }
            foreach ($recipients as $recipient) {
                self::enqueue($id, $message, $recipient, 'email', $now);
            }

            self::write($wpdb->update($conversations, $changes, ['id' => $id]));
            self::write($wpdb->query('COMMIT'));
        } catch (\RuntimeException) {
            $wpdb->query('ROLLBACK');
            return self::database_error();
        }

        if ($mirror || $icon_queued || $recipients || $reply_email) {
            Outbox::wake();
        }
        return ['conversation' => $id, 'message' => $message];
    }

    public static function assistant_can_reply(array $chat, int $message): bool
    {
        if (!$chat['test_mode'] || $chat['status'] !== 'open' || !$message) {
            return false;
        }
        global $wpdb;
        $table = self::table('messages');
        $id = (int) $chat['id'];
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $table WHERE conversation_id = %d AND source IN ('visitor','ai')
             AND NOT EXISTS (SELECT 1 FROM $table human WHERE human.conversation_id = %d AND human.source IN ('operator','telegram'))
             ORDER BY id DESC LIMIT 1",
            $id, $id
        )) === $message;
    }

    public static function assistant_history(int $conversation, int $through): array
    {
        global $wpdb;
        $table = self::table('messages');
        return array_reverse($wpdb->get_results($wpdb->prepare(
            "SELECT source,body,file_name,page_url FROM $table WHERE conversation_id = %d AND id <= %d
             AND source IN ('visitor','ai') ORDER BY id DESC LIMIT 12",
            $conversation, $through
        ), ARRAY_A) ?: []);
    }

    public static function save_contact(int $id, array $input): bool|\WP_Error
    {
        global $wpdb;
        $table = self::table('conversations');
        $wpdb->query('START TRANSACTION');

        try {
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d FOR UPDATE", $id), ARRAY_A);
            if (!$row || !(int) $row['last_visitor']) {
                $wpdb->query('ROLLBACK');
                return new \WP_Error('kith_contact_first_message', __('Send a message before adding contact details.', 'kith-live-chat'), ['status' => 409]);
            }
            $modes = Contacts::prompt($row);
            if (!$modes) {
                self::write($wpdb->query('COMMIT'));
                return true;
            }

            $contact = Contacts::validate($input, $modes);
            if (is_wp_error($contact)) {
                $wpdb->query('ROLLBACK');
                return $contact;
            }

            $now = gmdate('Y-m-d H:i:s');
            $changes = [
                'contacts_done' => 1,
                'visitor_name' => $contact['name'],
                'visitor_email' => $contact['email'],
            ];
            if ($contact['name'] !== '' || $contact['email'] !== '') {
                self::write($wpdb->insert(self::table('messages'), [
                    'conversation_id' => $id,
                    'source' => 'contact',
                    'request_key' => self::CONTACT_EVENT,
                    'body' => '',
                    'created' => $now,
                ]));
                $changes['last_message'] = $changes['last_visitor'] = (int) $wpdb->insert_id;
                $changes['updated'] = $now;
            }
            self::write($wpdb->update($table, $changes, ['id' => $id]));
            $group = !$row['test_mode'] && $contact['name'] !== '' ? Telegram::destination() : '';
            if ($group) {
                self::enqueue($id, 0, $group, 'rename', $now);
            }
            self::write($wpdb->query('COMMIT'));
        } catch (\RuntimeException) {
            $wpdb->query('ROLLBACK');
            return self::database_error();
        }
        if ($group) {
            Outbox::wake();
        }
        return true;
    }

    public static function change_status(int $id, string $status, int $telegram_message = 0): bool|\WP_Error
    {
        global $wpdb;
        $table = self::table('conversations');
        $group = Telegram::destination();
        $wpdb->query('START TRANSACTION');

        try {
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d FOR UPDATE", $id), ARRAY_A);
            if (!$row) {
                $wpdb->query('ROLLBACK');
                return new \WP_Error('kith_missing_chat', __('Conversation not found.', 'kith-live-chat'), ['status' => 404]);
            }
            if ($row['test_mode']) {
                $group = '';
            }
            if ($telegram_message && $telegram_message <= (int) $row['tg_status_message']) {
                self::write($wpdb->query('COMMIT'));
                return true;
            }
            $changed = $row['status'] !== $status;
            if ($changed || $telegram_message) {
                $now = gmdate('Y-m-d H:i:s');
                $changes = ['status' => $status, 'updated' => $now];
                if ($changed && $status === 'closed') {
                    $changes['feedback_round'] = (int) $row['feedback_round'] + 1;
                    $changes['feedback'] = '';
                }
                if ($telegram_message) {
                    $changes['tg_status_message'] = $telegram_message;
                }
                self::write($wpdb->update($table, $changes, ['id' => $id]));
                if ($changed && $group) {
                    if (!$telegram_message) {
                        self::enqueue($id, 0, $group, $status, $now);
                    }
                    self::queue_topic_icon($row, $group, self::status_icon_kind($id, $status), $now);
                }
            }
            self::write($wpdb->query('COMMIT'));
        } catch (\RuntimeException) {
            $wpdb->query('ROLLBACK');
            return self::database_error();
        }
        if ($changed && $group) {
            Outbox::wake();
        }
        return true;
    }

    private static function status_icon_kind(int $id, string $status): string
    {
        if ($status === 'closed') {
            return 'icon_closed';
        }

        global $wpdb;
        $table = self::table('messages');
        $source = $wpdb->get_var($wpdb->prepare(
            "SELECT source FROM $table WHERE conversation_id = %d AND source IN ('visitor','operator','telegram') ORDER BY id DESC LIMIT 1",
            $id
        ));
        return in_array($source, ['operator', 'telegram'], true) ? 'icon_replied' : 'icon_waiting';
    }

    private static function queue_topic_icon(array $conversation, string $group, string $kind, string $now): bool
    {
        $id = (int) $conversation['id'];
        $latest = self::latest_topic_icon_job($id, $group);
        $linked = $conversation['tg_group'] === $group && $conversation['tg_thread'];
        if ($linked && ($latest['kind'] ?? '') === $kind && in_array($latest['state'], ['pending', 'sent'], true)) {
            return false;
        }

        self::enqueue($id, 0, $group, $kind, $now);
        return true;
    }

    public static function latest_topic_icon_job(int $id, string $group): ?array
    {
        global $wpdb;
        $table = self::table('outbox');
        return $wpdb->get_row($wpdb->prepare(
            "SELECT id, kind, state FROM $table WHERE conversation_id = %d AND destination = %s
             AND kind IN ('icon_waiting','icon_replied','icon_closed') ORDER BY id DESC LIMIT 1",
            $id,
            $group
        ), ARRAY_A);
    }

    private static function enqueue(int $id, int $message, string $destination, string $kind, string $now): void
    {
        global $wpdb;
        self::write($wpdb->insert(self::table('outbox'), [
            'conversation_id' => $id, 'message_id' => $message, 'destination' => $destination,
            'kind' => $kind, 'available' => $now,
        ]));
    }

    private static function write(int|bool $result): void
    {
        if ($result === false) {
            throw new \RuntimeException();
        }
    }

    private static function database_error(): \WP_Error
    {
        return new \WP_Error('kith_write_failed', __('The conversation could not be saved. Try again.', 'kith-live-chat'), ['status' => 503]);
    }

    public static function timeline(array $conversation, int $after, int $before, bool $staff = false, int $limit = 50): array
    {
        global $wpdb;
        $id = (int) $conversation['id'];
        $table = self::table('messages');
        $files = self::table('files');
        $conversations = self::table('conversations');
        $direction = $after ? 'ASC' : 'DESC';
        $cursor = $after ? $wpdb->prepare('AND m.id > %d', $after) : '';
        if ($before) {
            $cursor = $wpdb->prepare('AND m.id < %d', $before);
        }

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT m.id,m.source,m.author,m.body,m.file_name,m.created,f.mime AS file_mime,
                    q.id AS quote_id,q.source AS quote_source,q.author AS quote_author,LEFT(q.body,170) AS quote_body,q.file_name AS quote_file,
                    c.visitor_name AS contact_name,c.visitor_email AS contact_email
             FROM $table m LEFT JOIN $files f ON f.message_id = m.id
             LEFT JOIN $conversations c ON c.id = m.conversation_id AND m.source = 'contact'
             LEFT JOIN $table q ON q.id = m.reply_to AND q.conversation_id = m.conversation_id AND q.source IN ('visitor','operator','telegram')
             WHERE m.conversation_id = %d AND m.source <> 'note' $cursor ORDER BY m.id $direction LIMIT %d",
            $id,
            $limit + 1
        ), ARRAY_A) ?: [];
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        if (!$after) {
            $rows = array_reverse($rows);
        }
        $contact = ['name' => $conversation['visitor_name'], 'email' => $conversation['visitor_email']];
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['created'] = str_replace(' ', 'T', $row['created']) . 'Z';
            if ($row['source'] === 'contact') {
                $row['contact'] = ['name' => $row['contact_name'], 'email' => $row['contact_email']];
            } elseif (!$staff) {
                if ($row['source'] === 'ai') {
                    $row['body'] = Assistant::visitor_text($row['body']);
                } elseif ($row['source'] !== 'visitor') {
                    $row['source'] = 'operator';
                    $row['author'] = '';
                }
            }
            if ($row['quote_id']) {
                $row['quote'] = [
                    'id' => (int) $row['quote_id'],
                    'source' => $row['quote_source'] === 'visitor' ? 'visitor' : 'operator',
                    'author' => $staff ? $row['quote_author'] : '',
                    'body' => $row['quote_body'] ?: $row['quote_file'],
                ];
            }
            unset($row['contact_name'], $row['contact_email'], $row['quote_id'], $row['quote_source'], $row['quote_author'], $row['quote_body'], $row['quote_file']);
        }

        $timeline = [
            'conversation' => $id, 'status' => $conversation['status'], 'messages' => $rows, 'more' => $more,
            'has_older' => !$after && $more,
            'feedback' => $conversation['feedback'], 'feedback_round' => (int) $conversation['feedback_round'],
        ];
        if ($staff) {
            $timeline['test_mode'] = (bool) $conversation['test_mode'];
        }
        if (!$after && !$before && ($contact['name'] !== '' || $contact['email'] !== '')
            && !self::seen_request($id, self::CONTACT_EVENT)) {
            $timeline['previous_contact'] = $contact;
        }
        return $timeline;
    }

    public static function unread(array $conversation): int
    {
        global $wpdb;
        if ((int) $conversation['last_message'] <= (int) $conversation['guest_read']) {
            return 0;
        }
        $table = self::table('messages');
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table WHERE conversation_id = %d AND source IN ('operator','telegram','ai') AND id > %d",
            $conversation['id'],
            $conversation['guest_read']
        ));
    }

    public static function mark_read(array $conversation, int $through, bool $staff = false): void
    {
        global $wpdb;
        $table = self::table('conversations');
        $column = $staff ? 'staff_read' : 'guest_read';
        $through = min($through, (int) $conversation['last_message']);
        if ($through > (int) $conversation[$column]) {
            $wpdb->query($wpdb->prepare(
                "UPDATE $table SET $column = GREATEST($column,%d) WHERE id = %d",
                $through,
                $conversation['id']
            ));
        }
    }

    public static function delivery(int $id): string
    {
        global $wpdb;
        $table = self::table('outbox');
        $state = $wpdb->get_var($wpdb->prepare(
            "SELECT state FROM $table WHERE conversation_id = %d AND kind NOT IN ('email','reply_email','icon_waiting','icon_replied','icon_closed')
             AND state IN ('pending','failed')
             ORDER BY id DESC LIMIT 1",
            $id
        ));
        return $state ?: '';
    }

    public static function visitor_page(int $id): ?array
    {
        global $wpdb;
        $table = self::table('messages');
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT page_url AS url,page_title AS title FROM $table
             WHERE conversation_id = %d AND source = 'visitor' ORDER BY id DESC LIMIT 1",
            $id
        ), ARRAY_A);
        return !empty($row['url']) ? $row : null;
    }

    public static function inbox(int $page, string $term = ''): array
    {
        global $wpdb;
        $conversations = self::table('conversations');
        $messages = self::table('messages');
        $fields = 'm.source,m.body,m.file_name';
        $join = $where = '';
        $args = [];
        if ($term !== '') {
            $like = '%' . $wpdb->esc_like($term) . '%';
            $fields = 'COALESCE(hit.source,m.source) AS source,COALESCE(hit.body,m.body) AS body,
                       COALESCE(hit.file_name,m.file_name) AS file_name,CASE WHEN hit.source <> \'note\' THEN hit.id END AS match_id';
            $join = "LEFT JOIN $messages hit ON hit.id = (
                SELECT found.id FROM $messages found WHERE found.conversation_id = c.id
                AND (found.body LIKE %s OR found.file_name LIKE %s) ORDER BY found.id DESC LIMIT 1
            )";
            $conditions = ['c.visitor_name LIKE %s', 'c.visitor_email LIKE %s', 'hit.id IS NOT NULL'];
            $args = [$like, $like, $like, $like];
            $number = ltrim($term, '#');
            $ids = WooCommerce::order_conversations($term);
            if (ctype_digit($number) && (string) (int) $number === $number) {
                $ids[] = (int) $number;
            }
            if ($ids) {
                $conditions[] = 'c.id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')';
                $args = array_merge($args, $ids);
            }
            $where = 'WHERE ' . implode(' OR ', $conditions);
        }
        $args[] = ($page - 1) * 40;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT c.id,c.status,c.visitor_name,c.test_mode,(c.last_visitor > c.staff_read) AS unread,$fields
             FROM $conversations c JOIN $messages m ON m.id = c.last_message
             $join $where
             ORDER BY c.last_message DESC LIMIT 41 OFFSET %d",
            $args
        ), ARRAY_A) ?: [];
        if ($term !== '') {
            foreach ($rows as &$row) {
                $row['body'] = self::search_excerpt($row['body'], $term);
            }
        }
        return ['items' => array_slice($rows, 0, 40), 'has_next' => count($rows) > 40];
    }

    public static function search_messages(int $conversation, string $term, int $before): array
    {
        global $wpdb;
        $table = self::table('messages');
        $like = '%' . $wpdb->esc_like($term) . '%';
        $args = [$conversation, $like, $like];
        $cursor = '';
        if ($before) {
            $cursor = 'AND id < %d';
            $args[] = $before;
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id,source,author,body,file_name,created FROM $table
             WHERE conversation_id = %d AND source <> 'note' AND (body LIKE %s OR file_name LIKE %s) $cursor
             ORDER BY id DESC LIMIT 21",
            $args
        ), ARRAY_A) ?: [];
        $items = array_slice($rows, 0, 20);
        foreach ($items as &$item) {
            $item['id'] = (int) $item['id'];
            $item['created'] = str_replace(' ', 'T', $item['created']) . 'Z';
            $item['body'] = self::search_excerpt($item['body'], $term);
        }
        return ['items' => $items, 'has_next' => count($rows) > 20];
    }

    private static function search_excerpt(string $body, string $term): string
    {
        $body = preg_replace('/\s+/u', ' ', trim($body)) ?? $body;
        $position = function_exists('mb_stripos') ? mb_stripos($body, $term, 0, 'UTF-8') : false;
        if ($position !== false && $position > 42) {
            $body = '…' . mb_substr($body, $position - 35, null, 'UTF-8');
        }
        return wp_html_excerpt($body, 170, '…');
    }

    public static function file(int $message): ?array
    {
        global $wpdb;
        $table = self::table('files');
        $file = $wpdb->get_row($wpdb->prepare("SELECT mime,contents FROM $table WHERE message_id = %d", $message), ARRAY_A);
        if ($file) {
            $file['bytes'] = base64_decode($file['contents'], true);
            unset($file['contents']);
        }
        return $file;
    }

    public static function validate_file(string $name, string $bytes): array|\WP_Error
    {
        $mimes = [
            'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
            'webp' => 'image/webp', 'pdf' => 'application/pdf', 'txt' => 'text/plain',
        ];
        if ($bytes === '' || strlen($bytes) > self::MAX_FILE) {
            return new \WP_Error('kith_file_size', __('Choose a non-empty file up to 5 MB.', 'kith-live-chat'), ['status' => 413]);
        }
        $name = sanitize_file_name($name);
        $match = wp_check_filetype($name, $mimes);
        $mime = $match['type'];
        $actual = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!$mime || $actual !== $mime) {
            return new \WP_Error('kith_file_type', __('Use a JPG, PNG, GIF, WebP, PDF or TXT file.', 'kith-live-chat'), ['status' => 415]);
        }

        return ['name' => $name, 'mime' => $mime, 'bytes' => $bytes];
    }
}
