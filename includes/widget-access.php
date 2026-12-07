<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class WidgetAccess
{
    public const TEST_OPTION = 'kith_chat_test_mode';

    public static function testing(): bool
    {
        return get_option(self::TEST_OPTION, '0') === '1';
    }

    public static function allowed(): bool
    {
        return (bool) get_option('kith_chat_widget', '1')
            && (!self::testing() || current_user_can('manage_options'));
    }

    public static function private_preview(): void
    {
        if (self::testing() && self::allowed()) {
            if (!defined('DONOTCACHEPAGE')) {
                define('DONOTCACHEPAGE', true);
            }
            nocache_headers();
        }
    }
}
