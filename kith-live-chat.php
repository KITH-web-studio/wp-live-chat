<?php
/**
 * Plugin Name: Kith Live Chat
 * Description: Live website chat with a WordPress inbox and Telegram forum topics.
 * Version: 0.4.31
 * Plugin URI: https://github.com/KITH-web-studio/wp-live-chat
 * Update URI: https://github.com/KITH-web-studio/wp-live-chat
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Text Domain: kith-live-chat
 * Domain Path: /languages
 */

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

const VERSION = '0.4.31';
const FILE = __FILE__;
const INBOX_CAPABILITY = 'kith_chat_reply';
const ROUTE = 'kith-live-chat/v1';

require_once __DIR__ . '/includes/contacts.php';
require_once __DIR__ . '/includes/widget-access.php';
require_once __DIR__ . '/includes/assistant.php';
require_once __DIR__ . '/includes/assistant-catalog.php';
require_once __DIR__ . '/includes/knowledge.php';
require_once __DIR__ . '/includes/knowledge-screen.php';
require_once __DIR__ . '/includes/page-context.php';
require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/telegram.php';
require_once __DIR__ . '/includes/email-notifications.php';
require_once __DIR__ . '/includes/visitor-email.php';
require_once __DIR__ . '/includes/business-hours.php';
require_once __DIR__ . '/includes/reports.php';
require_once __DIR__ . '/includes/outbox.php';
require_once __DIR__ . '/includes/woocommerce.php';
require_once __DIR__ . '/includes/rest.php';
require_once __DIR__ . '/includes/appearance.php';
require_once __DIR__ . '/includes/appearance-screen.php';
require_once __DIR__ . '/includes/screens.php';
require_once __DIR__ . '/includes/updates.php';

register_activation_hook(FILE, [Store::class, 'install']);
register_deactivation_hook(FILE, static function (): void {
    wp_clear_scheduled_hook(Outbox::CRON);
    wp_clear_scheduled_hook(Outbox::WAKE);
    wp_unschedule_hook(Assistant::EVENT);
    wp_clear_scheduled_hook(AssistantCatalog::REBUILD);
    wp_unschedule_hook(AssistantCatalog::REFRESH);
});

add_filter('cron_schedules', static function (array $schedules): array {
    $schedules['kith_chat_minute'] = ['interval' => 60, 'display' => 'Kith Live Chat'];
    return $schedules;
});
add_action('init', static function (): void {
    load_plugin_textdomain('kith-live-chat', false, dirname(plugin_basename(FILE)) . '/languages');
}, 0);
add_action('init', [Knowledge::class, 'register']);
add_action('init', static function (): void {
    if (get_option('kith_chat_schema') !== Store::SCHEMA_VERSION) {
        Store::install();
    }
});
add_action(Outbox::CRON, [Outbox::class, 'work']);
add_action(Outbox::WAKE, [Outbox::class, 'work']);
add_action(Assistant::EVENT, [Assistant::class, 'reply'], 10, 2);
add_action('rest_api_init', [Rest::class, 'register']);
WooCommerce::register();
AssistantCatalog::register();
Updates::register();
Screens::register();
KnowledgeScreen::register();
