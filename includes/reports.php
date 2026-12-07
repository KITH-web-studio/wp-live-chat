<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class Reports
{
    public const PAGE = 'kith-live-chat-reports';

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $today = current_datetime();
        $start = self::date('from', $today->modify('-29 days'));
        $end = self::date('to', $today);
        $until = $end->modify('+1 day');
        $valid = $start <= $end && $start->diff($end)->days <= 365;
        $metrics = $valid ? self::metrics($start->getTimestamp(), $until->getTimestamp()) : [];
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Chat report', 'kith-live-chat'); ?></h1>
            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
                <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE); ?>">
                <label><?php esc_html_e('From', 'kith-live-chat'); ?> <input type="date" name="from" required value="<?php echo esc_attr($start->format('Y-m-d')); ?>"></label>
                <label><?php esc_html_e('To', 'kith-live-chat'); ?> <input type="date" name="to" required value="<?php echo esc_attr($end->format('Y-m-d')); ?>"></label>
                <button class="button"><?php esc_html_e('Apply'); ?></button>
            </form>
            <?php if (!$valid) : ?>
                <p><?php esc_html_e('Choose a date range of up to 366 days.', 'kith-live-chat'); ?></p>
            <?php else : ?>
                <table class="widefat striped" style="max-width: 640px; margin-top: 1em"><tbody>
                    <?php foreach ($metrics as [$label, $value]) : ?>
                        <tr><th scope="row"><?php echo esc_html($label); ?></th><td><?php echo esc_html($value); ?></td></tr>
                    <?php endforeach; ?>
                </tbody></table>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function date(string $key, \DateTimeImmutable $fallback): \DateTimeImmutable
    {
        $raw = isset($_GET[$key]) && is_string($_GET[$key]) ? wp_unslash($_GET[$key]) : '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $raw)) {
            return $fallback->setTime(0, 0);
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, wp_timezone());
        return $date && $date->format('Y-m-d') === $raw ? $date : $fallback->setTime(0, 0);
    }

    private static function metrics(int $from, int $until): array
    {
        global $wpdb;
        $table = Store::table('messages');
        $conversations = Store::table('conversations');
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS conversations,COUNT(first_reply) AS answered,AVG(first_reply) AS seconds
             FROM (SELECT (SELECT TIMESTAMPDIFF(SECOND,m.created,r.created) FROM $table r
                           WHERE r.conversation_id = m.conversation_id AND r.id > m.id AND r.source IN ('operator','telegram')
                           ORDER BY r.id LIMIT 1) AS first_reply
                   FROM $table m JOIN $conversations c ON c.id = m.conversation_id AND c.test_mode = 0
                   WHERE m.source = 'visitor' AND m.created >= %s AND m.created < %s
                   AND NOT EXISTS (SELECT 1 FROM $table earlier WHERE earlier.conversation_id = m.conversation_id
                                   AND earlier.source = 'visitor' AND earlier.id < m.id)) first_messages",
            gmdate('Y-m-d H:i:s', $from), gmdate('Y-m-d H:i:s', $until)
        ), ARRAY_A);
        $metrics = [
            [__('New conversations', 'kith-live-chat'), number_format_i18n((int) ($row['conversations'] ?? 0))],
            [__('Conversations with a reply', 'kith-live-chat'), number_format_i18n((int) ($row['answered'] ?? 0))],
            [__('Average first reply time (minutes)', 'kith-live-chat'), isset($row['seconds']) ? number_format_i18n((float) $row['seconds'] / 60, 1) : '—'],
        ];
        $paid = WooCommerce::paid_chat_orders($from, $until);
        if ($paid !== null) {
            $metrics[] = [__('Linked orders paid in this period', 'kith-live-chat'), number_format_i18n($paid)];
        }
        return $metrics;
    }
}
