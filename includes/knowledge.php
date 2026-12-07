<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class Knowledge
{
    public const FAQ = 'kith_chat_faq';
    public const SOURCE_META = '_kith_chat_knowledge_source';
    public const POLICY_OPTION = 'kith_chat_knowledge_policies';
    public const POLICY_LIMIT = 6000;

    public static function register(): void
    {
        $capabilities = array_fill_keys([
            'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts',
            'publish_posts', 'read_private_posts', 'delete_posts', 'create_posts',
        ], 'manage_options');
        register_post_type(self::FAQ, [
            'labels' => [
                'name' => __('Questions and answers', 'kith-live-chat'),
                'singular_name' => __('Question and answer', 'kith-live-chat'),
                'menu_name' => __('Knowledge base', 'kith-live-chat'),
                'all_items' => __('Knowledge base', 'kith-live-chat'),
                'add_new' => __('Add a question', 'kith-live-chat'),
                'add_new_item' => __('Add a question and answer', 'kith-live-chat'),
                'edit_item' => __('Edit question and answer', 'kith-live-chat'),
            ],
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => 'kith-live-chat',
            'show_in_admin_bar' => false,
            'show_in_rest' => false,
            'rewrite' => false,
            'query_var' => false,
            'map_meta_cap' => false,
            'capabilities' => $capabilities,
            'supports' => ['title', 'editor', 'revisions'],
        ]);
    }

    public static function policies(): string
    {
        $policies = get_option(self::POLICY_OPTION);
        return is_string($policies) ? $policies : Assistant::legacy_knowledge();
    }

    public static function available_page(?\WP_Post $page): bool
    {
        return $page && $page->post_type === 'page' && $page->post_status === 'publish' && $page->post_password === '';
    }

    public static function context(string $question, string $previous_question = ''): array
    {
        $terms = self::terms($question, 8);
        $previous_terms = array_diff(self::terms($previous_question, 4), $terms);
        if (!$terms && !$previous_terms) {
            return [];
        }
        $weights = array_fill_keys($terms, 4) + array_fill_keys($previous_terms, 1);
        $matches = [];
        foreach (self::candidates($weights) as $source) {
            $title = self::plain_text($source['post_title']);
            $body = self::plain_text($source['post_content']);
            if ($body === '') {
                continue;
            }
            $faq = $source['post_type'] === self::FAQ;
            $title_score = self::score($title, $weights) * 2;
            $best = '';
            $best_score = 0;
            foreach (self::passages($body, $faq ? 1000 : 750) as $passage) {
                $score = self::score($passage, $weights) + $title_score;
                if ($score > $best_score) {
                    $best = $passage;
                    $best_score = $score;
                }
            }
            if ($best_score) {
                $matches[] = [
                    'score' => $best_score * ($faq ? 2 : 1),
                    'title' => $title,
                    'text' => $best,
                    'url' => $faq ? '' : (string) get_permalink((int) $source['ID']),
                ];
            }
        }
        usort($matches, static fn(array $left, array $right): int => $right['score'] <=> $left['score']);
        return array_map(static function (array $match): array {
            unset($match['score']);
            return $match;
        }, array_slice($matches, 0, 3));
    }

    private static function candidates(array $weights): array
    {
        global $wpdb;
        $ranking = [];
        $conditions = [];
        foreach ($weights as $term => $weight) {
            $like = '%' . $wpdb->esc_like((string) $term) . '%';
            $conditions[] = $wpdb->prepare('(p.post_title LIKE %s OR p.post_content LIKE %s)', $like, $like);
            $ranking[] = $wpdb->prepare('(CASE WHEN p.post_title LIKE %s THEN %d WHEN p.post_content LIKE %s THEN %d ELSE 0 END)',
                $like, $weight * 2, $like, $weight);
        }
        $matches = implode(' OR ', $conditions);
        $score = implode(' + ', $ranking);
        return $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID,p.post_type,p.post_title,p.post_content FROM $wpdb->posts p
             WHERE p.post_status = 'publish' AND p.post_password = ''
             AND (p.post_type = %s OR (p.post_type = 'page' AND EXISTS (
                 SELECT 1 FROM $wpdb->postmeta m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = '1'
             ))) AND ($matches)
             ORDER BY ($score) DESC, p.ID DESC LIMIT 24",
            self::FAQ, self::SOURCE_META
        ), ARRAY_A) ?: [];
    }

    public static function terms(string $text, int $limit): array
    {
        preg_match_all('/[\p{L}\p{N}]{3,}/u', mb_strtolower($text), $tokens);
        $terms = array_diff($tokens[0] ?? [], [
            'будь', 'ласка', 'будьласка', 'підкажіть', 'скажіть', 'можна', 'який', 'яка', 'яке', 'які', 'коли', 'скільки', 'мені', 'мене', 'цього', 'цей',
            'пожалуйста', 'подскажите', 'скажите', 'можно', 'когда', 'сколько', 'какой', 'какая', 'какие', 'это', 'меня', 'этот',
            'для', 'про', 'как', 'порадь', 'порадьте', 'порекомендуй', 'порекомендуйте', 'посоветуй', 'посоветуйте',
            'the', 'what', 'when', 'how', 'please', 'could', 'about', 'this', 'that', 'does', 'can', 'you', 'your',
            'for', 'recommend', 'suggest',
            'este', 'sunt', 'care', 'cum', 'când', 'cât', 'pentru', 'rog',
        ]);
        $roots = array_map(static fn(string $term): string => mb_strlen($term) > 5 ? mb_substr($term, 0, -2) : $term, $terms);
        return array_slice(array_values(array_unique($roots)), 0, $limit);
    }

    private static function plain_text(string $html): string
    {
        $html = preg_replace('~</(?:p|div|li|h[1-6]|tr|section|blockquote)>|<br\s*/?>~i', "$0\n", $html);
        $text = html_entity_decode(wp_strip_all_tags(strip_shortcodes($html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(str_replace("\u{00a0}", ' ', $text));
    }

    private static function passages(string $text, int $limit): array
    {
        $passages = [];
        while (mb_strlen($text) > $limit) {
            $window = mb_substr($text, 0, $limit);
            $break = mb_strrpos($window, "\n");
            if ($break === false || $break < $limit / 2) {
                $break = mb_strrpos($window, ' ');
            }
            $break = $break !== false && $break >= $limit / 2 ? $break : $limit;
            $passages[] = trim(mb_substr($window, 0, $break));
            $text = ltrim(mb_substr($text, $break));
        }
        $passages[] = $text;
        return $passages;
    }

    private static function score(string $text, array $weights): int
    {
        $score = 0;
        $text = mb_strtolower($text);
        foreach ($weights as $term => $weight) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote((string) $term, '/') . '/u', $text)) {
                $score += $weight;
            }
        }
        return $score;
    }
}
