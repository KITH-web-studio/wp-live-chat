<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class Appearance
{
    public const PAGE = 'kith-live-chat-appearance';
    public const OPTION = 'kith_chat_appearance';
    public const CSS_LIMIT = 12000;
    private const CSS_FIELDS = ['launcher_css', 'panel_css'];
    public const TEXT_LIMITS = ['title' => 60, 'greeting' => 240, 'placeholder' => 80, 'launcher_label' => 32, 'offline_text' => 160];
    private const TEXT_OPTION_PREFIX = 'kith_chat_texts_';
    private const ICON_LIMIT = 256 * 1024;

    public static function defaults(): array
    {
        return [
            'title' => __('Support', 'kith-live-chat'),
            'greeting' => __('Hi! How can we help?', 'kith-live-chat'),
            'placeholder' => __('Write a message…', 'kith-live-chat'),
            'launcher_label' => __('Chat with us', 'kith-live-chat'),
            'offline_text' => __('We are outside working hours. Leave a message and we will reply when we return.', 'kith-live-chat'),
            'accent' => '#233d53',
            'launcher_color' => '',
            'theme' => 'light',
            'position' => 'right',
            'launcher_style' => 'icon',
            'icon' => 'chat',
            'icon_id' => 0,
            'launcher_css' => '',
            'panel_css' => '',
        ];
    }

    public static function get(): array
    {
        $defaults = self::defaults();
        $stored = get_option(self::OPTION, []);
        $options = is_array($stored) ? array_intersect_key($stored, $defaults) + $defaults : $defaults;
        $options['accent'] = self::color((string) $options['accent']) ?: $defaults['accent'];
        $options['launcher_color'] = self::color((string) $options['launcher_color']);
        return $options;
    }

    public static function text_languages(): array
    {
        if (!function_exists('pll_languages_list')) {
            return [];
        }

        $slugs = pll_languages_list(['fields' => 'slug']);
        $names = pll_languages_list(['fields' => 'name']);
        $languages = [];
        foreach ($slugs as $index => $slug) {
            $languages[$slug] = $names[$index] ?? $slug;
        }
        return $languages;
    }

    public static function default_language(): string
    {
        return function_exists('pll_default_language') ? (string) pll_default_language() : '';
    }

    public static function translated_texts(string $language): array
    {
        $texts = get_option(self::TEXT_OPTION_PREFIX . $language, []);
        return is_array($texts) ? array_intersect_key($texts, self::TEXT_LIMITS) : [];
    }

    public static function widget_options(): array
    {
        $options = self::get();
        $language = function_exists('pll_current_language') ? (string) pll_current_language() : '';
        if ($language !== '' && $language !== self::default_language()) {
            $options = self::translated_texts($language) + $options;
        }
        return $options;
    }

    public static function custom_styles(array $options): array
    {
        $styles = [];
        foreach (self::CSS_FIELDS as $field) {
            $styles[$field] = is_string($options[$field] ?? null) ? $options[$field] : '';
        }
        return $styles;
    }

    public static function icon_names(): array
    {
        return [
            'chat' => __('Chat bubble', 'kith-live-chat'),
            'message' => __('Message', 'kith-live-chat'),
            'headset' => __('Headset', 'kith-live-chat'),
            'custom' => __('Uploaded image', 'kith-live-chat'),
        ];
    }

    public static function icon_url(array $options): string
    {
        return $options['icon_id'] ? (string) wp_get_attachment_image_url($options['icon_id'], 'full') : '';
    }

    public static function icon(string $name): void
    {
        $paths = [
            'chat' => 'M4 5.5h12v8H8.5L5 16v-2.5H4z',
            'message' => 'M3.5 5.5h13v9h-13z M3.5 6l6.5 4.5L16.5 6',
            'headset' => 'M4 11V9a6 6 0 0 1 12 0v2 M4 10.5h2v4H4a1 1 0 0 1-1-1v-2a1 1 0 0 1 1-1z M16 10.5h-2v4h2a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1z M16 14.5v1a1.5 1.5 0 0 1-1.5 1.5H11',
            'minimize' => 'M5 10h10',
            'attach' => 'm7 11.7 4.5-4.5a2 2 0 0 1 2.8 2.8l-5.4 5.4a3.3 3.3 0 0 1-4.7-4.7l5.7-5.7',
            'send' => 'M10 15V5m0 0L6 9m4-4 4 4',
            'contact' => 'M13 7a3 3 0 1 1-6 0 3 3 0 1 1 6 0z M4.5 16a5.5 4 0 0 1 11 0',
            'search' => 'M13.5 8.5a5 5 0 1 1-10 0 5 5 0 1 1 10 0z m-1.2 3.8 4.2 4.2',
            'close' => 'm5 5 10 10M15 5 5 15',
        ];
        $path = $paths[$name] ?? $paths['chat'];
        ?>
        <svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden="true" focusable="false">
            <path d="<?php echo esc_attr($path); ?>" stroke="currentColor" stroke-width="1.55" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
        <?php
    }

    public static function foreground(string $color): string
    {
        $rgb = array_map(static function (string $channel): float {
            $value = hexdec($channel) / 255;
            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($color, 1), 2));
        $luminance = 0.2126 * $rgb[0] + 0.7152 * $rgb[1] + 0.0722 * $rgb[2];
        return $luminance > 0.179 ? '#000000' : '#ffffff';
    }

    public static function style(array $options): string
    {
        $accent = $options['accent'];
        $style = '--kith-widget-accent:' . $accent . ';--kith-widget-on-accent:' . self::foreground($accent) . ';';
        if ($options['launcher_color'] !== '') {
            $style .= '--kith-launch-accent:' . $options['launcher_color']
                . ';--kith-launch-on-accent:' . self::foreground($options['launcher_color']) . ';';
        }
        return $style;
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to edit widget appearance.', 'kith-live-chat'), '', ['response' => 403]);
        }
        check_admin_referer('kith_chat_appearance');
        $language = self::submitted('language');
        if ($language !== '' && !isset(self::text_languages()[$language])) {
            wp_die(esc_html__('Invalid language.'));
        }
        $localized = $language !== '' && $language !== self::default_language();
        $result = $localized ? self::save_translation($language) : self::save_options();
        $message = is_wp_error($result) ? $result->get_error_message() : __('Widget appearance saved.', 'kith-live-chat');
        set_transient('kith_chat_appearance_notice_' . get_current_user_id(), [
            'ok' => !is_wp_error($result), 'message' => $message,
        ], MINUTE_IN_SECONDS);
        $redirect = admin_url('admin.php?page=' . self::PAGE);
        wp_safe_redirect($localized ? add_query_arg('text_language', $language, $redirect) : $redirect);
        exit;
    }

    private static function save_translation(string $language): bool
    {
        $texts = [];
        foreach (self::TEXT_LIMITS as $field => $limit) {
            $value = self::submitted_text($field, $limit);
            if ($value !== '') {
                $texts[$field] = $value;
            }
        }
        if (self::submitted('hide_greeting') === '1') {
            $texts['greeting'] = '';
        }
        $option = self::TEXT_OPTION_PREFIX . $language;
        if ($texts) {
            update_option($option, $texts, false);
        } else {
            delete_option($option);
        }
        return true;
    }

    private static function save_options(): bool|\WP_Error
    {
        $previous = self::get();
        $defaults = self::defaults();
        $options = [];
        foreach (self::TEXT_LIMITS as $field => $limit) {
            $value = self::submitted_text($field, $limit);
            $options[$field] = $value === '' && $field !== 'greeting' ? $defaults[$field] : $value;
        }

        $options += self::custom_styles($previous);
        if (current_user_can('unfiltered_html')) {
            foreach (self::CSS_FIELDS as $field) {
                if (!isset($_POST['appearance'][$field]) || !is_string($_POST['appearance'][$field])) {
                    continue;
                }
                $css = trim(str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], self::submitted($field)));
                if (mb_strlen($css) > self::CSS_LIMIT) {
                    return new \WP_Error('kith_css_length', __('Custom CSS exceeds the character limit.', 'kith-live-chat'));
                }
                $options[$field] = wp_check_invalid_utf8($css);
            }
        }

        $options['accent'] = self::color(self::submitted('accent')) ?: $defaults['accent'];
        $options['launcher_color'] = self::submitted('launcher_custom') === '1' ? self::color(self::submitted('launcher_color')) : '';
        foreach ([
            'theme' => ['auto', 'light', 'dark'], 'position' => ['right', 'left'],
            'launcher_style' => ['icon', 'label'], 'icon' => array_keys(self::icon_names()),
        ] as $field => $choices) {
            $value = self::submitted($field);
            $options[$field] = in_array($value, $choices, true) ? $value : $defaults[$field];
        }

        $options['icon_id'] = (int) $previous['icon_id'];
        if ($options['icon'] === 'custom') {
            $image = self::upload_icon();
            if (is_wp_error($image)) {
                return $image;
            }
            if ($image) {
                $options['icon_id'] = $image;
            } elseif (!self::icon_url($options)) {
                return new \WP_Error('kith_icon_required', __('Choose an image to use as the launcher icon.', 'kith-live-chat'));
            }
        }

        update_option(self::OPTION, $options, false);
        return true;
    }

    private static function submitted(string $key): string
    {
        $fields = $_POST['appearance'] ?? [];
        return isset($fields[$key]) && is_string($fields[$key]) ? wp_unslash($fields[$key]) : '';
    }

    private static function submitted_text(string $field, int $limit): string
    {
        $value = self::submitted($field);
        $value = $field === 'greeting' ? sanitize_textarea_field($value) : sanitize_text_field($value);
        return mb_substr($value, 0, $limit);
    }

    private static function color(string $value): string
    {
        $color = sanitize_hex_color($value);
        return $color && strlen($color) === 7 ? $color : '';
    }

    private static function upload_icon(): int|\WP_Error
    {
        $file = $_FILES['kith_launcher_image'] ?? [];
        if (!$file || ($file['error'] ?? null) === UPLOAD_ERR_NO_FILE) {
            return 0;
        }
        if (!current_user_can('upload_files')) {
            return new \WP_Error('kith_icon_permission', __('You do not have permission to upload an icon.', 'kith-live-chat'));
        }
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !isset($file['size'], $file['name'], $file['tmp_name'])
            || !is_string($file['name']) || !is_string($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])
            || $file['size'] > self::ICON_LIMIT) {
            return new \WP_Error('kith_icon_upload', __('Choose a PNG, WebP or JPEG image up to 256 KB.', 'kith-live-chat'));
        }
        $mimes = ['png' => 'image/png', 'webp' => 'image/webp', 'jpg|jpeg' => 'image/jpeg'];
        $checked = wp_check_filetype_and_ext($file['tmp_name'], $file['name'], $mimes);
        $dimensions = wp_getimagesize($file['tmp_name']);
        if (!$dimensions || !$checked['type'] || !in_array($checked['type'], $mimes, true)
            || ($dimensions['mime'] ?? '') !== $checked['type'] || max($dimensions[0], $dimensions[1]) > 1024) {
            return new \WP_Error('kith_icon_type', __('Use a PNG, WebP or JPEG image up to 1024 × 1024 pixels.', 'kith-live-chat'));
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        return media_handle_upload('kith_launcher_image', 0, [], ['test_form' => false, 'mimes' => $mimes]);
    }
}
