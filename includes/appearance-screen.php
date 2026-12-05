<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class AppearanceScreen
{
    public static function assets(): void
    {
        $base = plugin_dir_url(FILE) . 'assets/';
        wp_enqueue_style('kith-chat-common', $base . 'chat.css', [], VERSION);
        Screens::widget_style();
        wp_enqueue_style('kith-chat-appearance', $base . 'appearance.css', ['kith-chat-widget'], VERSION);
        wp_enqueue_script('kith-chat-appearance', $base . 'appearance.js', [], VERSION, true);
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $options = Appearance::get();
        $defaults = Appearance::defaults();
        $notice_key = 'kith_chat_appearance_notice_' . get_current_user_id();
        $notice = get_transient($notice_key);
        if ($notice) {
            delete_transient($notice_key);
        }
        ?>
        <div class="wrap kith-appearance" data-kith-appearance>
            <h1><?php esc_html_e('Widget appearance', 'kith-live-chat'); ?></h1>
            <?php if ($notice) : ?>
                <div class="notice <?php echo $notice['ok'] ? 'notice-success' : 'notice-error'; ?>" role="status">
                    <p><?php echo esc_html($notice['message']); ?></p>
                </div>
            <?php endif; ?>
            <div class="kith-appearance-grid">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data" data-kith-appearance-form>
                    <?php wp_nonce_field('kith_chat_appearance'); ?>
                    <input type="hidden" name="action" value="kith_chat_appearance">

                    <h2><?php esc_html_e('Text', 'kith-live-chat'); ?></h2>
                    <?php self::text_field('title', __('Chat title', 'kith-live-chat'), $options, $defaults, 60); ?>
                    <div class="kith-field">
                        <label for="kith-appearance-greeting"><?php esc_html_e('Greeting', 'kith-live-chat'); ?></label>
                        <textarea id="kith-appearance-greeting" name="appearance[greeting]" rows="2" maxlength="240"
                            aria-describedby="kith-greeting-help"><?php echo esc_textarea($options['greeting']); ?></textarea>
                        <p class="description" id="kith-greeting-help"><?php esc_html_e('Shown before the first message. Leave empty to hide it.', 'kith-live-chat'); ?></p>
                    </div>
                    <?php self::text_field('placeholder', __('Message field placeholder', 'kith-live-chat'), $options, $defaults, 80); ?>

                    <h2><?php esc_html_e('Colors', 'kith-live-chat'); ?></h2>
                    <?php self::select_field('theme', __('Theme', 'kith-live-chat'), $options['theme'], [
                        'auto' => __('Follow the visitor’s device', 'kith-live-chat'),
                        'light' => __('Light', 'kith-live-chat'),
                        'dark' => __('Dark', 'kith-live-chat'),
                    ]); ?>
                    <div class="kith-field">
                        <label for="kith-appearance-accent"><?php esc_html_e('Chat accent color', 'kith-live-chat'); ?></label>
                        <div class="kith-color">
                            <input type="color" id="kith-appearance-accent" name="appearance[accent]" value="<?php echo esc_attr($options['accent']); ?>">
                            <output for="kith-appearance-accent" data-color-value="accent"><?php echo esc_html($options['accent']); ?></output>
                        </div>
                    </div>

                    <h2><?php esc_html_e('Launcher', 'kith-live-chat'); ?></h2>
                    <?php self::select_field('launcher_style', __('Button style', 'kith-live-chat'), $options['launcher_style'], [
                        'icon' => __('Icon only', 'kith-live-chat'), 'label' => __('Icon and text', 'kith-live-chat'),
                    ]); ?>
                    <?php self::text_field('launcher_label', __('Button text and accessible name', 'kith-live-chat'), $options, $defaults, 32); ?>
                    <?php self::select_field('position', __('Position', 'kith-live-chat'), $options['position'], [
                        'right' => __('Bottom right', 'kith-live-chat'), 'left' => __('Bottom left', 'kith-live-chat'),
                    ]); ?>
                    <?php self::select_field('icon', __('Icon', 'kith-live-chat'), $options['icon'], Appearance::icon_names()); ?>
                    <div class="kith-field" data-icon-upload>
                        <label for="kith-launcher-image"><?php esc_html_e('Upload a custom icon', 'kith-live-chat'); ?></label>
                        <input type="file" id="kith-launcher-image" name="kith_launcher_image" accept=".png,.webp,.jpg,.jpeg" aria-describedby="kith-icon-help">
                        <p class="description" id="kith-icon-help"><?php esc_html_e('PNG, WebP or JPEG up to 256 KB and 1024 × 1024 pixels. A square image works best.', 'kith-live-chat'); ?></p>
                    </div>
                    <label class="kith-checkbox">
                        <input type="checkbox" name="appearance[launcher_custom]" value="1" <?php checked($options['launcher_color'] !== ''); ?>>
                        <?php esc_html_e('Use a custom launcher color', 'kith-live-chat'); ?>
                    </label>
                    <div class="kith-field kith-color" data-launcher-color-field>
                        <label class="screen-reader-text" for="kith-appearance-launcher-color"><?php esc_html_e('Launcher color', 'kith-live-chat'); ?></label>
                        <input type="color" id="kith-appearance-launcher-color" name="appearance[launcher_color]"
                            value="<?php echo esc_attr($options['launcher_color'] ?: '#ffffff'); ?>">
                        <output for="kith-appearance-launcher-color" data-color-value="launcher_color"><?php echo esc_html($options['launcher_color'] ?: '#ffffff'); ?></output>
                    </div>
                    <?php submit_button(__('Save appearance', 'kith-live-chat')); ?>
                </form>

                <section class="kith-appearance-preview" aria-labelledby="kith-preview-heading">
                    <h2 id="kith-preview-heading"><?php esc_html_e('Preview', 'kith-live-chat'); ?></h2>
                    <div class="kith-preview-surface">
                        <?php Screens::widget_view($options, true); ?>
                    </div>
                </section>
            </div>
        </div>
        <?php
    }

    private static function text_field(string $key, string $label, array $options, array $defaults, int $length): void
    {
        $id = 'kith-appearance-' . $key;
        ?>
        <div class="kith-field">
            <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label>
            <input type="text" id="<?php echo esc_attr($id); ?>" name="appearance[<?php echo esc_attr($key); ?>]"
                value="<?php echo esc_attr($options[$key]); ?>" placeholder="<?php echo esc_attr($defaults[$key]); ?>" maxlength="<?php echo esc_attr((string) $length); ?>">
        </div>
        <?php
    }

    private static function select_field(string $key, string $label, string $value, array $choices): void
    {
        $id = 'kith-appearance-' . $key;
        ?>
        <div class="kith-field">
            <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label>
            <select id="<?php echo esc_attr($id); ?>" name="appearance[<?php echo esc_attr($key); ?>]">
                <?php foreach ($choices as $choice => $text) : ?>
                    <option value="<?php echo esc_attr($choice); ?>" <?php selected($value, $choice); ?>><?php echo esc_html($text); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php
    }
}
