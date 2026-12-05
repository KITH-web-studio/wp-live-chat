<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class BusinessHours
{
    private const OPTION = 'kith_chat_business_hours';

    private static function settings(): array
    {
        return (array) get_option(self::OPTION, []) + ['enabled' => false, 'days' => [1, 2, 3, 4, 5], 'start' => '09:00', 'end' => '18:00'];
    }

    public static function save(array $input): bool|\WP_Error
    {
        $enabled = isset($input['enabled']);
        $days = array_values(array_intersect(range(1, 7), array_map('intval', array_filter((array) ($input['days'] ?? []), 'is_scalar'))));
        $start = is_string($input['start'] ?? null) ? $input['start'] : '';
        $end = is_string($input['end'] ?? null) ? $input['end'] : '';
        $valid_times = preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $start) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $end);
        if ($enabled && (!$valid_times || !$days || $start === $end)) {
            return new \WP_Error('kith_business_hours', __('Choose working days and different opening and closing times.', 'kith-live-chat'));
        }
        if (!$valid_times) {
            $previous = self::settings();
            $start = $previous['start'];
            $end = $previous['end'];
        }
        update_option(self::OPTION, compact('enabled', 'days', 'start', 'end'), false);
        return true;
    }

    public static function widget_config(): ?array
    {
        $settings = self::settings();
        return $settings['enabled'] ? $settings + ['timezone' => wp_timezone_string()] : null;
    }

    public static function fields(): void
    {
        global $wp_locale;
        $settings = self::settings();
        ?>
        <h3><?php esc_html_e('Support hours', 'kith-live-chat'); ?></h3>
        <label><input type="checkbox" name="hours[enabled]" value="1" <?php checked($settings['enabled']); ?>>
            <?php esc_html_e('Show an offline message outside working hours', 'kith-live-chat'); ?></label>
        <fieldset>
            <legend><?php esc_html_e('Working days', 'kith-live-chat'); ?></legend>
            <?php foreach (range(1, 7) as $day) : ?>
                <label><input type="checkbox" name="hours[days][]" value="<?php echo (int) $day; ?>" <?php checked(in_array($day, $settings['days'], true)); ?>>
                    <?php echo esc_html($wp_locale->get_weekday($day % 7)); ?></label>
            <?php endforeach; ?>
        </fieldset>
        <p>
            <label><?php esc_html_e('From', 'kith-live-chat'); ?> <input type="time" name="hours[start]" value="<?php echo esc_attr($settings['start']); ?>"></label>
            <label><?php esc_html_e('To', 'kith-live-chat'); ?> <input type="time" name="hours[end]" value="<?php echo esc_attr($settings['end']); ?>"></label>
            <span><?php echo esc_html(wp_timezone_string()); ?></span>
        </p>
        <?php
    }
}
