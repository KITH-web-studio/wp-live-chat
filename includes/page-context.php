<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class PageContext
{
    public const QUERY_KEYS = ['p', 'page_id', 'attachment_id', 'cat', 'post_type', 'product', 'product_cat', 'product_tag'];

    public static function capture(mixed $url, mixed $title): array
    {
        if (!is_string($url) || strlen($url) > 4096) {
            return [];
        }

        $page = wp_parse_url($url);
        $site = wp_parse_url(home_url('/'));
        if (!$page || !$site || isset($page['user']) || isset($page['pass'])) {
            return [];
        }
        $scheme = strtolower($page['scheme'] ?? '');
        $host = strtolower($page['host'] ?? '');
        $default_port = $scheme === 'https' ? 443 : 80;
        if (!in_array($scheme, ['http', 'https'], true) || $scheme !== strtolower($site['scheme'] ?? '')
            || $host !== strtolower($site['host'] ?? '')
            || ($page['port'] ?? $default_port) !== ($site['port'] ?? $default_port)) {
            return [];
        }

        $path = $page['path'] ?? '/';
        $site_path = trailingslashit($site['path'] ?? '/');
        if ($path !== untrailingslashit($site_path) && !str_starts_with($path, $site_path)) {
            return [];
        }

        parse_str($page['query'] ?? '', $query);
        $routing = array_filter(array_intersect_key($query, array_flip(self::QUERY_KEYS)), static function ($value): bool {
            return is_string($value) && preg_match('/^[\p{L}\p{N}_-]{1,200}$/uD', $value) === 1;
        });
        $port = isset($page['port']) ? ':' . $page['port'] : '';
        $url = $scheme . '://' . $host . $port . $path;
        if ($routing) {
            $url .= '?' . http_build_query($routing, '', '&', PHP_QUERY_RFC3986);
        }
        $url = esc_url_raw($url, ['http', 'https']);
        if ($url === '' || strlen($url) > 1024) {
            return [];
        }

        return [
            'url' => $url,
            'title' => is_string($title) ? wp_html_excerpt(sanitize_text_field($title), 160) : '',
        ];
    }
}
