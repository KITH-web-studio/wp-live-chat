<?php

namespace Kith\LiveChat;

defined('ABSPATH') || exit;

final class Contacts
{
    private const OPTION = 'kith_chat_contact_fields';
    public const NAME_LENGTH = 80;
    public const EMAIL_LENGTH = 254;

    public static function settings(): array
    {
        $saved = get_option(self::OPTION, []);
        return self::modes(is_array($saved) ? $saved : []);
    }

    public static function save(array $input): void
    {
        update_option(self::OPTION, self::modes($input), false);
    }

    private static function modes(array $input): array
    {
        $modes = [];
        foreach (['name', 'email'] as $field) {
            $value = $input[$field] ?? 'optional';
            $modes[$field] = in_array($value, ['hidden', 'optional', 'required'], true) ? $value : 'optional';
        }
        return $modes;
    }

    public static function prompt(array $conversation): ?array
    {
        if (!empty($conversation['contacts_done']) || !(int) $conversation['last_visitor']) {
            return null;
        }
        $modes = self::settings();
        return $modes['name'] === 'hidden' && $modes['email'] === 'hidden' ? null : $modes;
    }

    public static function required_error(array $modes): \WP_Error
    {
        return new \WP_Error(
            'kith_contacts_required',
            __('Fill in the required contact details to continue.', 'kith-live-chat'),
            ['status' => 409, 'contact' => $modes]
        );
    }

    public static function validate(array $input, array $modes): array|\WP_Error
    {
        if (($input['skip'] ?? false) === true) {
            return in_array('required', $modes, true) ? self::required_error($modes) : ['name' => '', 'email' => ''];
        }

        $name = $modes['name'] !== 'hidden' && is_string($input['name'] ?? null)
            ? sanitize_text_field($input['name'])
            : '';
        $email = $modes['email'] !== 'hidden' && is_string($input['email'] ?? null)
            ? trim($input['email'])
            : '';
        if (($modes['name'] === 'required' && $name === '') || ($modes['email'] === 'required' && $email === '')) {
            return self::required_error($modes);
        }
        if (!preg_match('/^.{0,' . self::NAME_LENGTH . '}$/usD', $name)) {
            /* translators: %d: Maximum number of characters in the visitor's name. */
            return new \WP_Error('kith_contact_name', sprintf(__('Enter a name up to %d characters.', 'kith-live-chat'), self::NAME_LENGTH), ['status' => 400]);
        }
        if ($email !== '' && (strlen($email) > self::EMAIL_LENGTH || !is_email($email))) {
            return new \WP_Error('kith_contact_email', __('Enter a valid email address.', 'kith-live-chat'), ['status' => 400]);
        }
        return ['name' => $name, 'email' => $email];
    }
}
