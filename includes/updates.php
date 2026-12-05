<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class Updates
{
    private const REPOSITORY = 'https://github.com/KITH-web-studio/wp-live-chat';
    private const API = 'https://api.github.com/repos/KITH-web-studio/wp-live-chat/releases/latest';
    private const SLUG = 'kith-live-chat';
    private const PACKAGE = 'kith-live-chat.zip';

    public static function register(): void
    {
        add_filter('update_plugins_github.com', [self::class, 'update'], 10, 3);
        add_filter('plugins_api', [self::class, 'information'], 10, 3);
        $plugin = plugin_basename(FILE);
        add_filter('plugin_action_links_' . $plugin, [self::class, 'action_links']);
        add_filter('network_admin_plugin_action_links_' . $plugin, [self::class, 'action_links']);
    }

    public static function update(array|false $update, array $plugin_data, string $plugin_file): array|false
    {
        if ($plugin_file !== plugin_basename(FILE) || ($plugin_data['UpdateURI'] ?? '') !== self::REPOSITORY) {
            return $update;
        }
        return self::latest_release() ?? $update;
    }

    private static function latest_release(): ?array
    {
        $response = wp_safe_remote_get(self::API, [
            'headers' => [
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2026-03-10',
            ],
            'user-agent' => 'Kith-Live-Chat/' . VERSION,
            'timeout' => 5,
            'redirection' => 0,
            'limit_response_size' => 512 * 1024,
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        $release = json_decode(wp_remote_retrieve_body($response), true);
        $tag = $release['tag_name'] ?? null;
        if (!is_string($tag) || !preg_match('/^v([0-9]+\.[0-9]+\.[0-9]+)$/D', $tag, $version)
            || !empty($release['draft']) || !empty($release['prerelease']) || !is_array($release['assets'] ?? null)) {
            return null;
        }
        $package = self::REPOSITORY . '/releases/download/' . $tag . '/' . self::PACKAGE;
        foreach ($release['assets'] as $asset) {
            if (($asset['name'] ?? '') === self::PACKAGE && ($asset['state'] ?? '') === 'uploaded'
                && ($asset['browser_download_url'] ?? '') === $package) {
                return [
                    'slug' => self::SLUG,
                    'version' => $version[1],
                    'url' => self::REPOSITORY . '/releases/tag/' . $tag,
                    'package' => $package,
                ];
            }
        }
        return null;
    }

    public static function information(mixed $result, string $action, object $args): mixed
    {
        if ($action !== 'plugin_information' || ($args->slug ?? '') !== self::SLUG) {
            return $result;
        }
        $cached = get_site_transient('update_plugins');
        $file = plugin_basename(FILE);
        $release = $cached->response[$file] ?? $cached->no_update[$file] ?? self::latest_release();
        if (!$release) {
            return $result;
        }
        $release = (object) $release;
        $plugin = get_plugin_data(FILE, false);
        return (object) [
            'name' => $plugin['Name'],
            'slug' => self::SLUG,
            'version' => $release->version,
            'homepage' => self::REPOSITORY,
            'download_link' => $release->package,
            'sections' => [
                'description' => esc_html($plugin['Description']),
                'changelog' => sprintf(
                    '<p><a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>',
                    esc_url($release->url),
                    esc_html__('View release notes on GitHub', 'kith-live-chat')
                ),
            ],
        ];
    }

    public static function action_links(array $links): array
    {
        if (current_user_can('update_plugins')) {
            $links['kith_updates'] = sprintf(
                '<a href="%s">%s</a>',
                esc_url(self_admin_url('update-core.php?force-check=1')),
                esc_html__('Check for updates', 'kith-live-chat')
            );
        }
        return $links;
    }
}
