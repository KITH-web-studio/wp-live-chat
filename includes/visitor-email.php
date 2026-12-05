<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class VisitorEmail
{
    public const OPTION = 'kith_chat_email_replies';
    public const DELAY = 120;

    public static function enabled(): bool
    {
        return (bool) get_option(self::OPTION, '1');
    }

    public static function looks_like_token(string $token): bool
    {
        return (bool) preg_match('/^[1-9][0-9]{0,18}\.[0-9]{1,10}\.[a-f0-9]{64}$/D', $token);
    }

    private static function signature(array $conversation, string $reference): string
    {
        return hash_hmac('sha256', 'kith-chat-resume|' . get_current_blog_id() . '|' . $reference . '|' . $conversation['visitor_email'] . '|' . $conversation['token_hash'], wp_salt('auth'));
    }

    public static function conversation(string $token): ?array
    {
        if (!self::looks_like_token($token)) {
            return null;
        }
        [$id, $expires, $signature] = explode('.', $token, 3);
        if ((int) $expires < time()) {
            return null;
        }
        $conversation = Store::conversation('id', (int) $id);
        return $conversation && is_email($conversation['visitor_email']) && hash_equals(self::signature($conversation, $id . '.' . $expires), $signature)
            ? $conversation : null;
    }

    public static function send(array $job): bool|\WP_Error
    {
        $id = (int) $job['conversation_id'];
        $conversation = Store::conversation('id', $id);
        if (!self::enabled() || !$conversation || $conversation['visitor_email'] !== $job['destination']
            || (int) $conversation['guest_read'] >= (int) $job['message_id']) {
            return true;
        }
        global $wpdb;
        $table = Store::table('outbox');
        $newer = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $table WHERE conversation_id = %d AND destination = %s AND kind = 'reply_email' AND id > %d LIMIT 1",
            $id, $job['destination'], $job['id']
        ));
        if ($newer) {
            return true;
        }

        $reference = $id . '.' . (time() + 7 * DAY_IN_SECONDS);
        $url = home_url('/') . '#kith-chat=' . $reference . '.' . self::signature($conversation, $reference);
        $switched = $conversation['visitor_locale'] !== '' && switch_to_locale($conversation['visitor_locale']);
        try {
            $site = sanitize_text_field(wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES));
            /* translators: %s: Website name. */
            $subject = sprintf(__('[%s] You have a new chat reply', 'kith-live-chat'), $site);
            $body = __('Support replied to your message. Open the conversation to read the reply:', 'kith-live-chat') . "\n\n" . $url;
            return wp_mail($conversation['visitor_email'], $subject, $body) ? true
                : new \WP_Error('kith_email_failed', __('The email notification could not be sent.', 'kith-live-chat'));
        } finally {
            if ($switched) {
                restore_previous_locale();
            }
        }
    }
}
