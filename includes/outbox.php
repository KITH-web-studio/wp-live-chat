<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class Outbox
{
    // Preserve the hook names used by existing scheduled events.
    public const CRON = 'kith_chat_telegram_queue';
    public const WAKE = 'kith_chat_telegram_send';

    public static function wake(): void
    {
        if (!wp_next_scheduled(self::WAKE)) {
            wp_schedule_single_event(time(), self::WAKE);
        }
    }

    public static function work(): void
    {
        global $wpdb;
        $telegram = Telegram::settings();
        if (!$telegram && !EmailNotifications::recipients() && !VisitorEmail::enabled()) {
            return;
        }

        $table = Store::table('outbox');
        $lock = 'kith_chat_' . md5(DB_NAME . ':' . $table);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== 1) {
            return;
        }
        $deadline = microtime(true) + 15;

        try {
            for ($i = 0; $i < 12 && microtime(true) < $deadline; $i++) {
                $job = $wpdb->get_row($wpdb->prepare(
                    "SELECT o.* FROM $table o
                     WHERE o.state = 'pending' AND o.available <= %s
                     AND (o.kind IN ('email','reply_email') OR (
                        %d = 1 AND NOT EXISTS (
                            SELECT 1 FROM $table old WHERE old.conversation_id = o.conversation_id
                            AND old.kind NOT IN ('email','reply_email','icon_waiting','icon_replied','icon_closed')
                            AND old.state = 'pending' AND old.id < o.id
                        )
                     ))
                     ORDER BY o.id LIMIT 1",
                    gmdate('Y-m-d H:i:s'),
                    (int) (bool) $telegram
                ), ARRAY_A);
                if (!$job) {
                    return;
                }

                $result = match ($job['kind']) {
                    'email' => EmailNotifications::send($job, (bool) $telegram),
                    'reply_email' => VisitorEmail::send($job),
                    default => Telegram::deliver($job, $telegram),
                };
                $attempts = (int) $job['attempts'] + 1;
                if (is_wp_error($result)) {
                    $data = $result->get_error_data() ?: [];
                    $terminal = $attempts >= 7 || !empty($data['permanent']);
                    $changes = [
                        'state' => $terminal ? 'failed' : 'pending',
                        'attempts' => $attempts,
                        'error' => wp_html_excerpt($result->get_error_message(), 250),
                        'available' => gmdate('Y-m-d H:i:s', time() + max((int) ($data['retry_after'] ?? 0), 2 ** $attempts * 15)),
                    ];
                } else {
                    $changes = ['state' => 'sent', 'attempts' => $attempts, 'error' => ''];
                }
                if ($wpdb->update($table, $changes, ['id' => $job['id']]) === false) {
                    return;
                }
            }
            self::wake();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
}
