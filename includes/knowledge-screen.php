<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class KnowledgeScreen
{
    public const PAGE = 'kith-live-chat-knowledge-sources';
    private const ACTION = 'kith_chat_knowledge';

    public static function register(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'save']);
        add_filter('enter_title_here', static function (string $label, \WP_Post $post): string {
            return $post->post_type === Knowledge::FAQ ? __('Enter the question', 'kith-live-chat') : $label;
        }, 10, 2);
        add_action('edit_form_after_title', static function (\WP_Post $post): void {
            if ($post->post_type === Knowledge::FAQ) {
                echo '<h2>' . esc_html__('Answer', 'kith-live-chat') . '</h2>';
            }
        });
        add_filter('views_edit-' . Knowledge::FAQ, static function (array $views): array {
            $views['kith_sources'] = '<a href="' . esc_url(self::url()) . '">' . esc_html__('Knowledge sources', 'kith-live-chat') . '</a>';
            return $views;
        });
        add_filter('manage_' . Knowledge::FAQ . '_posts_columns', static function (array $columns): array {
            $columns['title'] = __('Question', 'kith-live-chat');
            return $columns;
        });
    }

    public static function faq_url(): string
    {
        return admin_url('edit.php?post_type=' . Knowledge::FAQ);
    }

    private static function url(array $args = []): string
    {
        if (isset($args['s'])) {
            $args['s'] = rawurlencode($args['s']);
        }
        return add_query_arg(['page' => self::PAGE] + $args, admin_url('admin.php'));
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $filter = self::filters($_GET);
        $selected = $filter['selected'] === '1';
        $args = [
            'post_type' => 'page',
            'post_status' => $selected ? 'any' : 'publish',
            'posts_per_page' => 20,
            'paged' => $filter['pg'],
            's' => $filter['s'],
            'orderby' => ['title' => 'ASC', 'ID' => 'ASC'],
            'lang' => '',
        ];
        $args += $selected
            ? ['meta_key' => Knowledge::SOURCE_META, 'meta_value' => '1']
            : ['has_password' => false];
        $pages = new \WP_Query($args);
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Knowledge sources', 'kith-live-chat'); ?></h1>
            <p><a href="<?php echo esc_url(self::faq_url()); ?>"><?php esc_html_e('Questions and answers', 'kith-live-chat'); ?></a></p>
            <?php if (isset($_GET['saved'])) : ?>
                <div class="notice notice-success is-dismissible" role="status"><p><?php esc_html_e('Knowledge base updated.', 'kith-live-chat'); ?></p></div>
            <?php endif; ?>
            <p><?php esc_html_e('Choose public pages the assistant can use as references. It reads the current text when answering.', 'kith-live-chat'); ?></p>
            <nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e('Knowledge sources', 'kith-live-chat'); ?>">
                <a class="nav-tab<?php echo $selected ? '' : ' nav-tab-active'; ?>" href="<?php echo esc_url(self::url()); ?>" <?php echo $selected ? '' : 'aria-current="page"'; ?>>
                    <?php esc_html_e('All eligible pages', 'kith-live-chat'); ?></a>
                <a class="nav-tab<?php echo $selected ? ' nav-tab-active' : ''; ?>" href="<?php echo esc_url(self::url(['selected' => '1'])); ?>" <?php echo $selected ? 'aria-current="page"' : ''; ?>>
                    <?php esc_html_e('Selected pages', 'kith-live-chat'); ?></a>
            </nav>
            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
                <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE); ?>">
                <input type="hidden" name="selected" value="<?php echo esc_attr($filter['selected']); ?>">
                <p>
                    <label for="kith-search-pages"><?php esc_html_e('Search pages', 'kith-live-chat'); ?></label>
                    <input type="search" id="kith-search-pages" name="s" value="<?php echo esc_attr($filter['s']); ?>">
                    <button class="button"><?php esc_html_e('Search'); ?></button>
                </p>
            </form>
            <table class="widefat striped">
                <thead><tr><th scope="col"><?php esc_html_e('Page', 'kith-live-chat'); ?></th><th scope="col"><?php esc_html_e('Source status', 'kith-live-chat'); ?></th></tr></thead>
                <tbody>
                <?php foreach ($pages->posts as $page) : ?>
                    <?php self::page_row($page, $filter); ?>
                <?php endforeach; ?>
                <?php if (!$pages->posts) : ?>
                    <tr><td colspan="2"><?php esc_html_e('No pages found.', 'kith-live-chat'); ?></td></tr>
                <?php endif; ?>
                </tbody>
            </table>
            <?php if ($pages->max_num_pages > 1) : ?>
                <div class="tablenav bottom"><div class="tablenav-pages"><?php echo wp_kses_post(paginate_links([
                    'base' => self::url(['pg' => '%#%', 's' => $filter['s'], 'selected' => $filter['selected']]),
                    'format' => '',
                    'current' => $filter['pg'],
                    'total' => $pages->max_num_pages,
                ]) ?: ''); ?></div></div>
            <?php endif; ?>
            <h2><?php esc_html_e('General store policies', 'kith-live-chat'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php self::form_fields($filter); ?>
                <p><label for="kith-knowledge-policies"><?php esc_html_e('Approved answers and store policies', 'kith-live-chat'); ?></label></p>
                <textarea class="large-text" id="kith-knowledge-policies" name="policies" rows="5"
                    maxlength="<?php echo esc_attr((string) Knowledge::POLICY_LIMIT); ?>"><?php echo esc_textarea(Knowledge::policies()); ?></textarea>
                <p><button class="button button-primary" name="task" value="policies"><?php esc_html_e('Save policies', 'kith-live-chat'); ?></button></p>
            </form>
        </div>
        <?php
    }

    private static function page_row(\WP_Post $page, array $filter): void
    {
        $included = get_post_meta($page->ID, Knowledge::SOURCE_META, true) === '1';
        $available = Knowledge::available_page($page);
        $title = get_the_title($page) ?: __('(no title)');
        $edit = get_edit_post_link($page->ID);
        $change = $included ? __('Remove from sources', 'kith-live-chat') : __('Use as a source', 'kith-live-chat');
        ?>
        <tr>
            <td>
                <strong><?php if ($edit) : ?><a href="<?php echo esc_url($edit); ?>"><?php echo esc_html($title); ?></a><?php else : echo esc_html($title); endif; ?></strong>
                <?php if ($available) : ?><div><?php echo esc_html((string) get_permalink($page)); ?></div><?php endif; ?>
            </td>
            <td>
                <?php if ($included) : ?>
                    <span><?php echo $available ? esc_html__('Selected', 'kith-live-chat') : esc_html__('Unavailable for answers', 'kith-live-chat'); ?></span>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php self::form_fields($filter); ?>
                    <input type="hidden" name="source_id" value="<?php echo esc_attr((string) $page->ID); ?>">
                    <button class="button button-small" name="task" value="<?php echo $included ? 'remove' : 'include'; ?>">
                        <?php echo esc_html($change); ?><span class="screen-reader-text"><?php echo ' ' . esc_html($title); ?></span>
                    </button>
                </form>
            </td>
        </tr>
        <?php
    }

    private static function form_fields(array $filter): void
    {
        wp_nonce_field(self::ACTION, '_wpnonce', false);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        foreach ($filter as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '">';
        }
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage chat settings.', 'kith-live-chat'), '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        $task = self::input($_POST, 'task');
        if ($task === 'policies') {
            update_option(Knowledge::POLICY_OPTION, mb_substr(sanitize_textarea_field(self::input($_POST, 'policies')), 0, Knowledge::POLICY_LIMIT), false);
        } else {
            $id = absint(self::input($_POST, 'source_id'));
            $page = $id ? get_post($id) : null;
            if ($task === 'include' && Knowledge::available_page($page)) {
                update_post_meta($id, Knowledge::SOURCE_META, '1');
            } elseif ($task === 'remove' && $page && $page->post_type === 'page') {
                delete_post_meta($id, Knowledge::SOURCE_META);
            } else {
                wp_die(esc_html__('Choose a published page without password protection.', 'kith-live-chat'), '', ['response' => 400]);
            }
        }
        wp_safe_redirect(self::url(self::filters($_POST) + ['saved' => '1']));
        exit;
    }

    private static function filters(array $input): array
    {
        return [
            'selected' => self::input($input, 'selected') === '1' ? '1' : '',
            's' => mb_substr(sanitize_text_field(self::input($input, 's')), 0, 150),
            'pg' => max(1, absint(self::input($input, 'pg'))),
        ];
    }

    private static function input(array $input, string $key): string
    {
        return isset($input[$key]) && is_string($input[$key]) ? wp_unslash($input[$key]) : '';
    }
}
