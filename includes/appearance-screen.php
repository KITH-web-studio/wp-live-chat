<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class AppearanceScreen
{
    public static function assets(): void
    {
        $base = plugin_dir_url(FILE) . 'assets/';
        $directory = plugin_dir_path(FILE) . 'assets/';
        wp_enqueue_style('kith-chat-appearance', $base . 'appearance.css', [], (string) filemtime($directory . 'appearance.css'));
        wp_enqueue_script('kith-chat-appearance', $base . 'appearance.js', [], (string) filemtime($directory . 'appearance.js'), true);
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $options = Appearance::get();
        $defaults = Appearance::defaults();
        $languages = Appearance::text_languages();
        $default_language = Appearance::default_language();
        $requested = isset($_GET['text_language']) && is_string($_GET['text_language'])
            ? sanitize_key(wp_unslash($_GET['text_language'])) : '';
        $language = isset($languages[$requested]) ? $requested : $default_language;
        $localized = $language !== $default_language;
        $texts = $localized ? Appearance::translated_texts($language) : $options;
        $text_defaults = $localized ? $options : $defaults;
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
                <div>
                    <?php if (count($languages) > 1) : ?>
                        <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="kith-text-language">
                            <input type="hidden" name="page" value="<?php echo esc_attr(Appearance::PAGE); ?>">
                            <label for="kith-text-language"><?php esc_html_e('Text language', 'kith-live-chat'); ?></label>
                            <select id="kith-text-language" name="text_language">
                                <?php foreach ($languages as $slug => $name) : ?>
                                    <option value="<?php echo esc_attr($slug); ?>" <?php selected($language, $slug); ?>><?php echo esc_html($name); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button class="button"><?php esc_html_e('Select'); ?></button>
                        </form>
                    <?php endif; ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data" data-kith-appearance-form>
                        <?php wp_nonce_field('kith_chat_appearance'); ?>
                        <input type="hidden" name="action" value="kith_chat_appearance">
                        <input type="hidden" name="appearance[language]" value="<?php echo esc_attr($language); ?>">

                        <h2><?php esc_html_e('Text', 'kith-live-chat'); ?></h2>
                        <?php if ($localized) : ?>
                            <p class="description"><?php esc_html_e('Leave fields empty to use the text from the main language.', 'kith-live-chat'); ?></p>
                        <?php endif; ?>
                        <?php self::text_field('title', __('Chat title', 'kith-live-chat'), $texts, $text_defaults); ?>
                        <div class="kith-field">
                            <label for="kith-appearance-greeting"><?php esc_html_e('Greeting', 'kith-live-chat'); ?></label>
                            <textarea id="kith-appearance-greeting" name="appearance[greeting]" rows="2" maxlength="<?php echo (int) Appearance::TEXT_LIMITS['greeting']; ?>"
                                <?php if ($localized) : ?>placeholder="<?php echo esc_attr($text_defaults['greeting']); ?>"<?php else : ?>aria-describedby="kith-greeting-help"<?php endif; ?>><?php echo esc_textarea($texts['greeting'] ?? ''); ?></textarea>
                            <?php if ($localized) : ?>
                                <label class="kith-checkbox">
                                    <input type="checkbox" name="appearance[hide_greeting]" value="1" <?php checked(($texts['greeting'] ?? null) === ''); ?>>
                                    <?php esc_html_e('Hide greeting', 'kith-live-chat'); ?>
                                </label>
                            <?php else : ?>
                                <p class="description" id="kith-greeting-help"><?php esc_html_e('Shown before the first message. Leave empty to hide it.', 'kith-live-chat'); ?></p>
                            <?php endif; ?>
                        </div>
                        <?php self::text_field('placeholder', __('Message field placeholder', 'kith-live-chat'), $texts, $text_defaults); ?>
                        <?php self::text_field('launcher_label', __('Button text and accessible name', 'kith-live-chat'), $texts, $text_defaults); ?>
                        <?php self::text_field('offline_text', __('Message outside working hours', 'kith-live-chat'), $texts, $text_defaults); ?>

                        <?php if (!$localized) : ?>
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
                            <?php if (current_user_can('unfiltered_html')) : ?>
                                <h2><?php esc_html_e('Custom CSS', 'kith-live-chat'); ?></h2>
                                <?php self::css_field('launcher_css', __('Chat button CSS', 'kith-live-chat'), $options, '.kith-launch { border-radius: 12px; }'); ?>
                                <?php self::css_field('panel_css', __('Chat window CSS', 'kith-live-chat'), $options, '.kith-panel { border-radius: 12px; }'); ?>
                                <p class="description"><?php esc_html_e('Enter complete CSS rules. They apply inside the chat widget and its preview.', 'kith-live-chat'); ?></p>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php submit_button(__('Save appearance', 'kith-live-chat')); ?>
                    </form>
                </div>

                <section class="kith-appearance-preview" aria-labelledby="kith-preview-heading">
                    <h2 id="kith-preview-heading"><?php esc_html_e('Preview', 'kith-live-chat'); ?></h2>
                    <div class="kith-preview-surface" data-kith-preview-surface
                        data-custom-styles="<?php echo esc_attr((string) wp_json_encode(Appearance::custom_styles($options))); ?>">
                        <template>
                            <?php foreach (Screens::widget_styles() as $url) : ?>
                                <link rel="stylesheet" href="<?php echo esc_url($url); ?>">
                            <?php endforeach; ?>
                            <?php Screens::widget_view($texts + $options, true); ?>
                        </template>
                    </div>
                </section>
            </div>
        </div>
        <?php
    }

    private static function css_field(string $key, string $label, array $options, string $example): void
    {
        $id = 'kith-appearance-' . $key;
        ?>
        <div class="kith-field">
            <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label>
            <textarea id="<?php echo esc_attr($id); ?>" class="code" name="appearance[<?php echo esc_attr($key); ?>]"
                rows="4" maxlength="<?php echo (int) Appearance::CSS_LIMIT; ?>" spellcheck="false" autocomplete="off"
                placeholder="<?php echo esc_attr($example); ?>"><?php echo esc_textarea((string) $options[$key]); ?></textarea>
        </div>
        <?php
    }

    private static function text_field(string $key, string $label, array $options, array $defaults): void
    {
        $id = 'kith-appearance-' . $key;
        ?>
        <div class="kith-field">
            <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label>
            <input type="text" id="<?php echo esc_attr($id); ?>" name="appearance[<?php echo esc_attr($key); ?>]"
                value="<?php echo esc_attr($options[$key] ?? ''); ?>" placeholder="<?php echo esc_attr($defaults[$key]); ?>" maxlength="<?php echo (int) Appearance::TEXT_LIMITS[$key]; ?>">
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
