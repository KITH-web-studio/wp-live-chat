<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class AssistantCatalog
{
    public const REBUILD = 'kith_chat_catalog_rebuild';
    public const REFRESH = 'kith_chat_catalog_refresh';
    private const INDEX_CURSOR = 'kith_chat_catalog_cursor';
    private const BATCH = 40;

    public static function register(): void
    {
        add_action('init', [self::class, 'ensure_index'], 20);
        add_action(self::REBUILD, [self::class, 'rebuild']);
        add_action(self::REFRESH, [self::class, 'refresh']);
        add_action('woocommerce_new_product', [self::class, 'queue_product']);
        add_action('woocommerce_update_product', [self::class, 'queue_product']);
        add_action('transition_post_status', static function ($next, $previous, $post): void {
            if ($next !== $previous && $post->post_type === 'product') {
                self::queue_product($post->ID);
            }
        }, 10, 3);
        add_action('before_delete_post', static function ($id, $post): void {
            if ($post->post_type === 'product') {
                self::queue_product($id);
            }
        }, 10, 2);
        add_action('set_object_terms', static function ($id, $terms, $tt_ids, $taxonomy): void {
            if (self::indexed_taxonomy($taxonomy) && get_post_type($id) === 'product') {
                self::queue_product($id);
            }
        }, 10, 4);
        foreach (['edited_term', 'delete_term'] as $event) {
            add_action($event, static function ($id, $tt_id, $taxonomy): void {
                if (self::indexed_taxonomy($taxonomy)) {
                    update_option(self::INDEX_CURSOR, '0', false);
                    self::ensure_index();
                }
            }, 10, 3);
        }
    }

    private static function indexed_taxonomy(string $taxonomy): bool
    {
        return in_array($taxonomy, ['product_cat', 'product_tag'], true) || str_starts_with($taxonomy, 'pa_');
    }

    public static function ensure_index(): void
    {
        if (function_exists('wc_get_product') && WidgetAccess::testing() && get_option(self::INDEX_CURSOR) !== 'done'
            && !wp_next_scheduled(self::REBUILD)) {
            wp_schedule_single_event(time(), self::REBUILD);
        }
    }

    public static function queue_product(int $id): void
    {
        if ((WidgetAccess::testing() || get_option(self::INDEX_CURSOR) !== false) && !wp_next_scheduled(self::REFRESH, [$id])) {
            wp_schedule_single_event(time() + 10, self::REFRESH, [$id]);
        }
    }

    public static function rebuild(): void
    {
        global $wpdb;
        $cursor = get_option(self::INDEX_CURSOR, '0');
        if (!function_exists('wc_get_product') || $cursor === 'done') {
            return;
        }
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM $wpdb->posts WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID LIMIT %d",
            (int) $cursor,
            self::BATCH
        ));
        foreach ($ids as $id) {
            self::refresh((int) $id);
        }
        if (count($ids) < self::BATCH) {
            update_option(self::INDEX_CURSOR, 'done', false);
        } else {
            update_option(self::INDEX_CURSOR, (string) end($ids), false);
            self::ensure_index();
        }
    }

    public static function refresh(int $id): void
    {
        if (!function_exists('wc_get_product')) {
            return;
        }
        global $wpdb;
        $table = Store::table('catalog');
        $product = self::public_product($id);
        if (!$product) {
            $wpdb->delete($table, ['product_id' => $id], ['%d']);
            return;
        }
        $wpdb->replace($table, [
            'product_id' => $id,
            'title' => $product->get_name(),
            'facets' => self::facets($product),
            'description' => self::description($product),
        ], ['%d', '%s', '%s', '%s']);
    }

    public static function categories(): array
    {
        $terms = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => true, 'orderby' => 'count', 'order' => 'DESC']);
        $categories = [];
        foreach (is_array($terms) ? $terms : [] as $term) {
            $categories[(int) $term->term_id] = [
                'id' => (int) $term->term_id,
                'name' => self::plain($term->name),
                'about' => mb_substr(self::plain($term->description), 0, 140),
                'parent' => (int) $term->parent,
            ];
        }
        return $categories;
    }

    public static function assortment_groups(array $categories): array
    {
        return array_filter($categories, static fn(array $group): bool => !isset($categories[$group['parent']]));
    }

    public static function assortment(array $categories, string $request, array $focus = []): array
    {
        if (!$categories) {
            return [];
        }

        $words = array_filter(self::product_name_terms($request), static fn(string $word): bool => mb_strlen($word) >= 4);
        $relevant = [];
        foreach ($categories as $id => $group) {
            $name = mb_strtolower($group['name']);
            $about = mb_strtolower($group['about']);
            $score = 0;
            foreach ($words as $word) {
                $score += str_contains($name, $word) ? 3 : (str_contains($about, $word) ? 1 : 0);
            }
            if ($score) {
                $relevant[$id] = $score;
            }
        }
        arsort($relevant, SORT_NUMERIC);

        $priority = array_slice(array_values(array_unique(array_merge(
            array_filter($focus, static fn($id): bool => is_int($id) && isset($categories[$id])),
            array_keys($relevant)
        ))), 0, 6);
        $related = [];
        foreach ($priority as $id) {
            $parent = $categories[$id]['parent'];
            if (isset($categories[$parent])) {
                $related[] = $parent;
            }
        }
        foreach ($categories as $id => $group) {
            if (in_array($group['parent'], $priority, true)) {
                $related[] = $id;
            }
        }

        $roots = array_keys(self::assortment_groups($categories));
        $ids = array_slice(array_unique(array_merge($priority, array_slice($roots, 0, 10), $related, array_keys($categories))), 0, 24);
        $examples = self::assortment_examples(array_slice($ids, 0, 6));
        $guide = [];
        foreach ($ids as $id) {
            $group = $categories[$id];
            $group['name'] = mb_substr($group['name'], 0, 100);
            if ($group['about'] === '') {
                unset($group['about']);
            }
            if (!$group['parent']) {
                unset($group['parent']);
            }
            if (isset($examples[$id])) {
                $group['example'] = $examples[$id];
            }
            $guide[] = $group;
        }
        return $guide;
    }

    private static function assortment_examples(array $ids): array
    {
        global $wpdb;
        $table = Store::table('catalog');
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $records = $wpdb->get_results($wpdb->prepare(
            "SELECT term.term_id, product.title, product.description
             FROM $wpdb->term_taxonomy AS term
             JOIN $table AS product ON product.product_id = (
                 SELECT relation.object_id
                 FROM $wpdb->term_relationships AS relation
                 JOIN $table AS indexed ON indexed.product_id = relation.object_id
                 JOIN $wpdb->posts AS post ON post.ID = relation.object_id
                 WHERE relation.term_taxonomy_id = term.term_taxonomy_id
                   AND post.post_status = 'publish' AND post.post_password = ''
                 ORDER BY relation.object_id LIMIT 1
             )
             WHERE term.taxonomy = 'product_cat' AND term.term_id IN ($placeholders)",
            $ids
        ), ARRAY_A);

        $examples = [];
        foreach (is_array($records) ? $records : [] as $record) {
            $examples[(int) $record['term_id']] = [
                'name' => mb_substr(self::plain($record['title']), 0, 100),
                'use' => mb_substr(self::plain($record['description']), 0, 90),
            ];
        }
        return $examples;
    }

    public static function sample_ids(array $categories): array
    {
        $category_ids = array_slice(array_keys($categories), 0, 26);
        if (!$category_ids) {
            return [];
        }
        $cache_key = 'kith_chat_catalog_sample_' . md5(implode(',', $category_ids));
        $ids = get_transient($cache_key);
        if (!is_array($ids)) {
            $ids = [];
            foreach ($category_ids as $category) {
                $group = wc_get_products(self::query_args(1) + ['product_category_id' => [$category]]);
                if ($group) {
                    $ids[] = (int) $group[0];
                }
            }
            $ids = array_unique($ids);
            set_transient($cache_key, $ids, 15 * MINUTE_IN_SECONDS);
        }
        return $ids;
    }

    public static function categories_for_purpose(array $categories, string $purpose): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', $purpose, $tokens);
        $words = $tokens[0];
        if (!$words) {
            return [];
        }
        $last = array_pop($words);
        $pattern = implode('\s+', array_map(static fn(string $word): string => preg_quote($word, '~'), $words));
        $pattern .= $words ? '\s+' : '';
        $pattern .= mb_strlen($last) >= 4 ? preg_quote(mb_substr($last, 0, -1), '~') . '\p{L}?' : preg_quote($last, '~');
        $matches = [];
        foreach ($categories as $id => $category) {
            $term = get_term($id, 'product_cat');
            if ($term instanceof \WP_Term && preg_match('~(?<!\p{L})' . $pattern . '(?!\p{L})~iu', self::plain($term->description))) {
                $matches[] = $id;
            }
        }
        return array_slice($matches, 0, 3);
    }

    public static function named_category(array $categories, string $request): int
    {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($request), $tokens);
        $request_words = $tokens[0];
        $request_text = ' ' . implode(' ', $request_words) . ' ';
        $matches = [];
        foreach ($categories as $id => $category) {
            preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($category['name']), $parts);
            $words = $parts[0];
            $name = implode(' ', $words);
            if (mb_strlen($name) < 5) {
                continue;
            }
            if (str_contains($request_text, ' ' . $name . ' ')) {
                $matches[$id] = 100 + mb_strlen($name);
            } elseif (count($words) === 1) {
                foreach ($request_words as $word) {
                    if (mb_strlen($word) >= 5 && (str_starts_with($word, $name) || str_starts_with($name, $word))) {
                        $matches[$id] = mb_strlen($name);
                        break;
                    }
                }
            }
        }
        arsort($matches, SORT_NUMERIC);
        $ids = array_keys($matches);
        if (!$ids || (isset($ids[1]) && $matches[$ids[0]] === $matches[$ids[1]])) {
            return 0;
        }
        return (int) $ids[0];
    }

    public static function category_branch(array $categories): array
    {
        $branch = $categories;
        foreach ($categories as $category) {
            $children = get_term_children($category, 'product_cat');
            if (is_array($children)) {
                $branch = array_merge($branch, $children);
            }
        }
        return array_unique(array_map('intval', $branch));
    }

    public static function explicitly_excluded_categories(array $categories, string $request): array
    {
        preg_match_all('~(?<!\p{L})(?:без|нет|немає|не\h+має|without(?:\h+(?:an?|the))?|fără)\h+[\p{L}\p{N}]+(?:\h+[\p{L}\p{N}]+){0,5}~iu', $request, $matches);
        if (!$matches[0]) {
            return [];
        }
        $excluded = [];
        foreach ($categories as $id => $category) {
            $terms = self::product_name_terms($category['name']);
            if (!$terms) {
                continue;
            }
            $subject = implode('\h+', array_map(static function (string $term): string {
                return preg_quote($term, '~') . (mb_strlen($term) >= 4 ? '\p{L}?' : '');
            }, $terms));
            foreach ($matches[0] as $candidate) {
                if (preg_match('~^(?:без|нет|немає|не\h+має|without(?:\h+(?:an?|the))?|fără)\h+' . $subject . '(?![\p{L}\p{N}])~iu', $candidate, $quote)) {
                    $excluded[$id] = $quote[0];
                    break;
                }
            }
        }
        return $excluded;
    }

    public static function quoted_product_type(array $phrases, string $request): string
    {
        foreach ($phrases as $phrase) {
            $terms = self::product_name_terms($phrase);
            if (!$terms) {
                continue;
            }
            $pattern = implode('\h+', array_map(static function (string $term): string {
                return preg_quote($term, '~') . (mb_strlen($term) >= 4 ? '\p{L}{0,2}' : '');
            }, $terms));
            if (preg_match('~(?<![\p{L}\p{N}])' . $pattern . '(?![\p{L}\p{N}])~iu', $request, $matches)) {
                return $matches[0];
            }
        }
        return '';
    }

    public static function product_type_from_query(array $phrases, string $request): string
    {
        foreach ($phrases as $phrase) {
            preg_match_all('/[\p{L}]{4,}/u', $phrase, $words);
            $type = self::quoted_product_type($words[0], $request);
            if ($type !== '') {
                return $type;
            }
        }
        return '';
    }

    public static function candidates(array $plan, array $categories, array &$diagnostic): array
    {
        $excluded_products = $plan['exclude_product_ids'] ?? [];
        $query_args = self::query_args(18) + ['exclude' => $excluded_products];
        $groups = [];
        foreach ($plan['category_ids'] as $category_id) {
            $groups[$category_id] = array_map('intval', wc_get_products($query_args + ['product_category_id' => [$category_id]]));
        }
        $name_terms = self::product_name_terms($plan['product_query'] ?? '');
        $lexical = self::text_matches($plan['search_queries'], $excluded_products);
        $purpose = $plan['purpose'] ?? '';
        if ($name_terms) {
            $name_matches = self::text_matches($name_terms, $excluded_products);
            $lexical = array_values(array_unique($purpose === ''
                ? array_merge($name_matches, $lexical)
                : array_merge($lexical, $name_matches)));
        }

        // Interleave category samples so a large category does not crowd out other options.
        $ranked = [];
        for ($position = 0; $position < 18 && $groups; $position++) {
            foreach ($groups as $ids) {
                if (isset($ids[$position])) {
                    $ranked[] = (int) $ids[$position];
                }
            }
        }
        $category_set = array_fill_keys($ranked, true);
        $text_in_categories = array_filter($lexical, static fn(int $id): bool => isset($category_set[$id]));
        $strict = !empty($plan['strict_categories']);
        $ids = $strict
            ? array_unique(array_merge(array_slice($lexical, 0, 24), $ranked))
            : array_unique(array_merge(array_slice($text_in_categories, 0, 8), array_slice($lexical, 0, 8), $ranked, $lexical));
        if (!$ids && !$strict && $plan['broad']) {
            $ids = wc_get_products($query_args);
        }
        $diagnostic['found'] = count($ids);
        $diagnostic['excluded'] = [];
        $products = [];
        foreach ($ids as $id) {
            $product = self::card((int) $id, $plan);
            if (is_string($product)) {
                $diagnostic['excluded'][$product] = ($diagnostic['excluded'][$product] ?? 0) + 1;
                continue;
            }
            foreach ($groups as $category => $group) {
                if (in_array((int) $id, $group, true)) {
                    $product['matched_category'] = $category;
                    break;
                }
            }
            $products[$id] = $product;
            if (count($products) >= 24) {
                break;
            }
        }
        $products = array_slice(self::rank($products, $plan['search_queries'], $name_terms, self::purpose_terms($purpose)), 0, 12, true);
        $diagnostic['categories'] = array_values(array_intersect_key($categories, $groups));
        $diagnostic['excluded_categories'] = array_values(array_intersect_key($categories, array_fill_keys($plan['exclude_category_ids'], true)));
        $diagnostic['candidates'] = array_values(array_map(static fn(array $product): array => array_intersect_key($product, array_flip(['id', 'name', 'price'])), $products));
        return $products;
    }

    private static function product_name_terms(string $name): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($name), $matches);
        return array_map(static function (string $word): string {
            // Account for inflected Cyrillic names while preserving short names and product codes.
            return preg_match('/^\p{Cyrillic}{6,}$/u', $word) ? mb_substr($word, 0, -1) : $word;
        }, array_slice(array_unique($matches[0]), 0, 8));
    }

    private static function rank(array $products, array $phrases, array $name_terms, array $purpose_terms): array
    {
        $scores = [];
        foreach ($products as $id => $product) {
            $title = mb_strtolower($product['name']);
            $facets = mb_strtolower($product['facets']);
            $description = mb_strtolower($product['description']);
            $best = 0;
            foreach ($phrases as $position => $phrase) {
                $phrase = mb_strtolower($phrase);
                preg_match_all('/[\p{L}\p{N}]{4,}/u', $phrase, $tokens);
                $score = str_contains($title, $phrase) ? 12 : 0;
                $words = array_unique($tokens[0]);
                foreach ($words as $word) {
                    $score += match (true) {
                        str_contains($title, $word) => 6,
                        str_contains($facets, $word) => 4,
                        str_contains($description, $word) => 1,
                        default => 0,
                    } / count($words);
                }
                $best = max($best, $score * (1 - 0.12 * $position));
            }
            $matches_type = self::title_matches($title, $name_terms);
            $matches_use = $purpose_terms && !array_filter($purpose_terms, static fn(string $word): bool => !str_contains($description, $word));
            $scores[$id] = $best + ($matches_type ? 40 : 0) + ($matches_type && $matches_use ? 15 : 0);
        }
        arsort($scores, SORT_NUMERIC);
        return array_replace($scores, $products);
    }

    private static function title_matches(string $title, array $terms): bool
    {
        $title = mb_strtolower($title);
        foreach ($terms as $term) {
            if (!preg_match('~(?<![\p{L}\p{N}])' . preg_quote($term, '~') . '\p{L}*(?![\p{L}\p{N}])~u', $title)) {
                return false;
            }
        }
        return $terms !== [];
    }

    public static function confirmed_named_products(array $plan, array $categories, array &$trace): array
    {
        $terms = self::product_name_terms($plan['product_query']);
        $candidates = self::candidates($plan, $categories, $trace);
        return array_filter($candidates, static fn(array $product): bool => self::title_matches($product['name'], $terms));
    }

    public static function shortlist(array $products, bool $diverse, int $limit): array
    {
        if (!$diverse || $limit === 1) {
            return array_slice(array_keys($products), 0, $limit);
        }
        $selected = [];
        $seen = [];
        foreach ($products as $id => $product) {
            $category = $product['matched_category'] ?? 0;
            if (!isset($seen[$category])) {
                $selected[] = $id;
                $seen[$category] = true;
            }
        }
        return array_slice(array_unique(array_merge($selected, array_keys($products))), 0, $limit);
    }

    public static function review_pool(array $products): array
    {
        $groups = [];
        $depths = [];
        foreach ($products as $id => $product) {
            $group = 0;
            $depth = -1;
            foreach ($product['category_ids'] as $category) {
                $depths[$category] ??= count(get_ancestors($category, 'product_cat', 'taxonomy'));
                if ($depths[$category] > $depth) {
                    $group = $category;
                    $depth = $depths[$category];
                }
            }
            $groups[$group][] = $id;
        }
        $ids = [];
        for ($position = 0; $position < 2; $position++) {
            foreach ($groups as $group) {
                if (isset($group[$position])) {
                    $ids[] = $group[$position];
                }
            }
        }
        if (count($ids) < 8) {
            $ids = array_slice(array_unique(array_merge($ids, array_keys($products))), 0, 8);
        }
        $pool = [];
        foreach (array_slice($ids, 0, 12) as $id) {
            $pool[$id] = $products[$id];
        }
        return $pool;
    }

    public static function card(int $id, ?array $plan = null): array|string
    {
        if (in_array($id, $plan['exclude_product_ids'] ?? [], true)) {
            return 'already_shown';
        }
        $product = self::public_product($id);
        if (!$product) {
            return 'unavailable';
        }
        $categories = $product->get_category_ids();
        if ($plan !== null) {
            if (array_intersect($plan['exclude_category_ids'], $categories)
                || (!empty($plan['strict_categories']) && !array_intersect($plan['category_branch'] ?? [], $categories))) {
                return 'excluded_category';
            }
            if ($product->get_stock_status() !== 'instock' || !$product->is_purchasable()) {
                return 'out_of_stock';
            }
        }
        $price = self::price($product);
        if ($plan !== null) {
            if ($product->is_type('variable') && $price === null) {
                return 'out_of_stock';
            }
            if ($plan['max_price'] !== null && ($price === null || round($price, wc_get_price_decimals()) > $plan['max_price'])) {
                return $price === null ? 'price_unknown' : 'over_budget';
            }
        }
        $url = esc_url_raw($product->get_permalink(), ['https', 'http']);
        return $url === '' ? 'unavailable' : [
            'id' => $id,
            'name' => self::plain($product->get_name()),
            'url' => $url,
            'category_ids' => $categories,
            'description' => self::description_for_request(self::description($product), $plan['purpose'] ?? ''),
            'facets' => mb_substr(self::facets($product), 0, 300),
            'availability' => $product->get_stock_status(),
            'price' => $price,
            'variable' => $product->is_type('variable'),
        ];
    }

    private static function price(\WC_Product $product): ?float
    {
        if ($product->is_type('variable')) {
            $prices = $product->get_variation_prices(true)['price'];
            asort($prices, SORT_NUMERIC);
            foreach ($prices as $id => $price) {
                $variation = wc_get_product($id);
                if ($variation && $variation->get_stock_status() === 'instock' && $variation->is_purchasable()) {
                    return (float) $price;
                }
            }
            return null;
        }
        return $product->get_price() === '' ? null : (float) wc_get_price_to_display($product);
    }

    private static function public_product(int $id): ?\WC_Product
    {
        if (get_post_type($id) !== 'product' || get_post_status($id) !== 'publish' || get_post_field('post_password', $id) !== '') {
            return null;
        }
        $product = wc_get_product($id);
        return $product && $product->get_catalog_visibility() !== 'hidden' ? $product : null;
    }

    private static function query_args(int $limit): array
    {
        return ['status' => 'publish', 'stock_status' => 'instock', 'return' => 'ids', 'limit' => $limit];
    }

    public static function text_matches(array $phrases, array $exclude = []): array
    {
        global $wpdb;
        preg_match_all('/[\p{L}\p{N}]{3,32}/u', mb_strtolower(implode(' ', $phrases)), $tokens);
        $words = array_slice(array_values(array_unique($tokens[0])), 0, 16);
        if (!$words) {
            return [];
        }
        $table = Store::table('catalog');
        $query = implode('* ', $words) . '*';
        $excluded = $exclude ? ' AND product_id NOT IN (' . implode(',', array_fill(0, count($exclude), '%d')) . ')' : '';
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT product_id, MATCH(title,facets,description) AGAINST (%s IN BOOLEAN MODE) AS score
             FROM $table WHERE MATCH(title,facets,description) AGAINST (%s IN BOOLEAN MODE)$excluded
             ORDER BY score DESC, product_id ASC LIMIT 36",
            $query,
            $query,
            ...$exclude
        ));
        return array_map('intval', $ids);
    }

    private static function facets(\WC_Product $product): string
    {
        $id = $product->get_id();
        $terms = wp_get_object_terms($id, ['product_cat', 'product_tag'], ['fields' => 'names']);
        $facets = is_array($terms) ? $terms : [];
        foreach ($product->get_attributes() as $attribute) {
            $options = $attribute->is_taxonomy()
                ? wc_get_product_terms($id, $attribute->get_name(), ['fields' => 'names'])
                : $attribute->get_options();
            $facets[] = wc_attribute_label($attribute->get_name(), $product) . ' ' . implode(' ', $options);
        }
        return mb_substr(self::plain(implode(' ', $facets)), 0, 2800);
    }

    private static function description(\WC_Product $product): string
    {
        return mb_substr(self::plain($product->get_short_description() . ' ' . $product->get_description()), 0, 4800);
    }

    private static function purpose_terms(string $purpose): array
    {
        return array_values(array_filter(self::product_name_terms($purpose), static fn(string $term): bool => mb_strlen($term) >= 4));
    }

    private static function description_for_request(string $description, string $purpose): string
    {
        $terms = self::purpose_terms($purpose);
        $best_start = 0;
        $best_matches = 0;
        foreach ($terms as $term) {
            $position = mb_stripos($description, $term);
            if ($position === false) {
                continue;
            }
            $start = max(0, $position - 80);
            $excerpt = mb_substr($description, $start, 195);
            $matches = count(array_filter($terms, static fn(string $word): bool => mb_stripos($excerpt, $word) !== false));
            if ($matches > $best_matches) {
                $best_start = $start;
                $best_matches = $matches;
            }
        }
        return mb_substr($description, $best_start, 650);
    }

    private static function plain(string $value): string
    {
        $text = html_entity_decode(wp_strip_all_tags(strip_shortcodes($value), true), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }
}
