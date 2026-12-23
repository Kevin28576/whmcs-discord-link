<?php

namespace DiscordLink;

use WHMCS\Database\Capsule;

class Settings
{
    const TABLE = 'mod_discordlink_settings';

    private static ?array $values = null;

    public static function all(bool $refresh = false): array
    {
        if (self::$values === null || $refresh) {
            self::$values = [];
            foreach (Capsule::connection()->select('SELECT name, value FROM ' . self::TABLE) as $row) {
                self::$values[$row->name] = (string) $row->value;
            }
        }

        return self::$values;
    }

    public static function get(string $name): string
    {
        return self::all()[$name] ?? '';
    }

    public static function secret(string $name): string
    {
        $value = self::get($name);

        return $value === '' ? '' : (string) \decrypt($value);
    }

    public static function set(string $name, string $value): void
    {
        Capsule::connection()->statement('REPLACE INTO ' . self::TABLE . ' (name, value) VALUES (?, ?)', [$name, $value]);
        self::$values = null;
    }

    /** 可以讓客戶連結帳號。 */
    public static function ready(): bool
    {
        return self::get('client_id') !== '' && self::get('client_secret') !== '';
    }

    /** 可以管理伺服器的身分組。 */
    public static function hasBot(): bool
    {
        return self::get('bot_token') !== '' && self::get('guild_id') !== '';
    }

    /** 開關設定，預設開啟。 */
    public static function enabled(string $name): bool
    {
        return (self::all()[$name] ?? '1') === '1';
    }

    /** @return array<int, string> 商品群組 ID => 身分組 ID */
    public static function groupRoles(): array
    {
        return array_filter((array) json_decode(self::get('group_roles'), true));
    }

    public static function whmcs(string $name): string
    {
        return (string) (Capsule::connection()->select('SELECT value FROM tblconfiguration WHERE setting = ?', [$name])[0]->value ?? '');
    }

    public static function systemUrl(): string
    {
        return rtrim(self::whmcs('SystemURL'), '/') . '/';
    }

    public static function redirectUri(): string
    {
        return self::systemUrl() . 'oauth2/discord/callback';
    }
}
