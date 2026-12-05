<?php

namespace Kith\LiveChat;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined('ABSPATH') || exit;

final class WooCommerce
{
    private const COOKIE = 'kith_chat_checkout';
    private const META = '_kith_chat_conversation_id';
    private const QUERY_VAR = 'kith_chat_conversation_id';

    public static function register(): void
    {
        add_action('before_woocommerce_init', static function (): void {
            if (class_exists(FeaturesUtil::class)) {
                FeaturesUtil::declare_compatibility('custom_order_tables', FILE, true);
            }
        });
        add_action('woocommerce_checkout_order_created', [self::class, 'link_order']);
        add_action('woocommerce_store_api_checkout_order_processed', [self::class, 'link_order']);
        add_filter('woocommerce_order_data_store_cpt_get_orders_query', [self::class, 'legacy_query'], 10, 2);
        add_action('add_meta_boxes', [self::class, 'meta_box']);
    }

    public static function remember(int $conversation): void
    {
        if (!function_exists('wc_get_orders') || headers_sent()) {
            return;
        }
        $expires = time() + 30 * DAY_IN_SECONDS;
        $path = wp_parse_url(home_url('/'), PHP_URL_PATH) ?: '/';
        $reference = $conversation . ':' . $expires;
        setcookie(self::COOKIE, $reference . ':' . self::signature($reference), [
            'expires' => $expires,
            'path' => $path,
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function signature(string $reference): string
    {
        return hash_hmac('sha256', home_url('/') . '|' . $reference, wp_salt('auth'));
    }

    private static function checkout_conversation(): int
    {
        $cookie = $_COOKIE[self::COOKIE] ?? '';
        if (!is_string($cookie) || !preg_match('/^([1-9][0-9]*):([0-9]+):([a-f0-9]{64})$/D', $cookie, $parts)) {
            return 0;
        }
        [, $id, $expires, $signature] = $parts;
        if ((int) $expires < time() || !hash_equals(self::signature($id . ':' . $expires), $signature)) {
            return 0;
        }
        $conversation = Store::conversation('id', (int) $id);
        return !empty($conversation['last_visitor']) ? (int) $conversation['id'] : 0;
    }

    public static function link_order(\WC_Order $order): void
    {
        if ($order->get_meta(self::META, true)) {
            return;
        }
        $conversation = self::checkout_conversation();
        if ($conversation) {
            $order->update_meta_data(self::META, $conversation);
            $order->save_meta_data();
        }
    }

    public static function legacy_query(array $query, array $args): array
    {
        if (isset($args[self::QUERY_VAR])) {
            $query['meta_query'][] = self::metadata_query((array) $args[self::QUERY_VAR]);
        }
        if (!empty($args['kith_chat_linked_only'])) {
            $query['meta_query'][] = ['key' => self::META, 'compare' => 'EXISTS'];
        }
        return $query;
    }

    private static function metadata_query(array $conversations): array
    {
        return ['key' => self::META, 'value' => array_map('strval', $conversations), 'compare' => 'IN'];
    }

    public static function orders(int|array $conversation): array
    {
        if (!function_exists('wc_get_orders') || !current_user_can('edit_shop_orders')) {
            return [];
        }
        $args = ['type' => 'shop_order', 'limit' => -1];
        if (class_exists(OrderUtil::class) && OrderUtil::custom_orders_table_usage_is_enabled()) {
            $args['meta_query'] = [self::metadata_query((array) $conversation)];
        } else {
            $args[self::QUERY_VAR] = $conversation;
        }
        $result = [];
        foreach (wc_get_orders($args) as $order) {
            if (!current_user_can('edit_shop_order', $order->get_id())) {
                continue;
            }
            $result[] = [
                'number' => $order->get_order_number(),
                'status' => wc_get_order_status_name($order->get_status()),
                'paid' => (bool) $order->get_date_paid() || $order->is_paid(),
                'url' => esc_url_raw($order->get_edit_order_url()),
            ];
        }
        return $result;
    }

    public static function paid_chat_orders(int $from, int $until): ?int
    {
        if (!function_exists('wc_get_orders') || !current_user_can('edit_shop_orders')) {
            return null;
        }
        $args = ['type' => 'shop_order', 'limit' => 1, 'return' => 'ids', 'paginate' => true, 'date_paid' => $from . '...' . ($until - 1)];
        if (class_exists(OrderUtil::class) && OrderUtil::custom_orders_table_usage_is_enabled()) {
            $args['meta_query'] = [['key' => self::META, 'compare' => 'EXISTS']];
        } else {
            $args['kith_chat_linked_only'] = true;
        }
        $orders = wc_get_orders($args);
        return (int) ($orders->total ?? 0);
    }

    public static function order_conversations(string $term): array
    {
        if (!function_exists('wc_get_order') || !current_user_can('edit_shop_orders')) {
            return [];
        }
        $number = ltrim($term, '#');
        if (!preg_match('/^[\p{L}\p{N}._-]{1,60}$/uD', $number) || !preg_match('/[0-9]/', $number)) {
            return [];
        }
        $ids = ctype_digit($number) && (string) (int) $number === $number ? [(int) $number] : [];
        if (has_filter('woocommerce_order_number') && function_exists('wc_order_search')) {
            $ids = array_unique(array_merge($ids, wc_order_search($number)));
        }
        $conversations = [];
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if (!$order || $order->get_type() !== 'shop_order' || !current_user_can('edit_shop_order', $order->get_id())
                || strcasecmp(ltrim((string) $order->get_order_number(), '#'), $number) !== 0) {
                continue;
            }
            $conversation = (int) $order->get_meta(self::META, true);
            if ($conversation) {
                $conversations[$conversation] = $conversation;
            }
        }
        return array_values($conversations);
    }

    public static function meta_box(): void
    {
        if (!function_exists('wc_get_page_screen_id') || !current_user_can(INBOX_CAPABILITY)) {
            return;
        }
        $screen = get_current_screen();
        if (!$screen || !in_array($screen->id, ['shop_order', wc_get_page_screen_id('shop-order')], true)) {
            return;
        }
        add_meta_box('kith-chat-order', 'Kith Live Chat', [self::class, 'order_chat'], $screen->id, 'side');
    }

    public static function order_chat(\WP_Post|\WC_Order $object): void
    {
        $order = $object instanceof \WC_Order ? $object : wc_get_order($object->ID);
        $conversation = $order ? (int) $order->get_meta(self::META, true) : 0;
        if (!$conversation || !Store::conversation('id', $conversation)) {
            esc_html_e('No linked conversation.', 'kith-live-chat');
            return;
        }
        $url = add_query_arg(['page' => 'kith-live-chat', 'conversation' => $conversation], admin_url('admin.php'));
        printf('<a href="%s">%s</a>', esc_url($url), esc_html(sprintf(
            /* translators: %d: conversation number. */
            __('Open chat #%d', 'kith-live-chat'),
            $conversation
        )));
    }
}
