<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class EmailNotifications
{
    private const OPTION = 'kith_chat_email_recipients';

    public static function recipients(): array
    {
        $recipients = get_option(self::OPTION, []);
        return is_array($recipients) ? $recipients : [];
    }

    public static function save(mixed $value): bool|\WP_Error
    {
        $addresses = is_string($value) ? preg_split('/[\s,;]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) : false;
        if ($addresses === false) {
            return self::invalid_address();
        }

        $recipients = [];
        foreach ($addresses as $address) {
            if (strlen($address) > 254 || !is_email($address)) {
                return self::invalid_address();
            }
            $recipients[strtolower($address)] = $address;
        }

        update_option(self::OPTION, array_values($recipients), false);
        return true;
    }

    private static function invalid_address(): \WP_Error
    {
        return new \WP_Error('kith_email_address', __('Enter valid email addresses separated by commas or new lines.', 'kith-live-chat'));
    }

    public static function send(array $job, bool $telegram_connected): bool|\WP_Error
    {
        $address = $job['destination'];
        if ($telegram_connected || !in_array($address, self::recipients(), true)) {
            return true;
        }

        $message = Store::message((int) $job['message_id']);
        $conversation = (int) $job['conversation_id'];
        if (!$message || $message['source'] !== 'visitor' || (int) $message['conversation_id'] !== $conversation) {
            return true;
        }

        $link = add_query_arg(['page' => 'kith-live-chat', 'conversation' => $conversation], admin_url('admin.php'));
        $site = sanitize_text_field(wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES));
        /* translators: %s: Website name. */
        $subject = sprintf(__('[%s] New chat message', 'kith-live-chat'), $site);
        /* translators: %d: Conversation number. */
        $body = sprintf(__('A visitor sent a new message in chat #%d.', 'kith-live-chat'), $conversation);
        $body .= "\n\n" . __('Open the conversation in WordPress:', 'kith-live-chat') . "\n" . $link;

        if (!wp_mail($address, $subject, $body)) {
            return new \WP_Error('kith_email_failed', __('The email notification could not be sent.', 'kith-live-chat'));
        }
        return true;
    }
}
