<?php

namespace DiscordLink;

/** 讀取伺服器與身分組，供後台設定頁使用。 */
class Guild
{
    // 具有這些權限的身分組不能自動給客戶：管理員、管理伺服器／頻道／身分組／Webhook／訊息／暱稱、踢出、封鎖、禁言、稽核紀錄、標記所有人。
    const UNSAFE = 0x8 | 0x20 | 0x10 | 0x10000000 | 0x20000000 | 0x2000 | 0x8000000 | 0x2 | 0x4 | 0x10000000000 | 0x80 | 0x20000;
    const MANAGE_ROLES = 0x10000000;
    const CREATE_INVITE = 0x1;

    /** @return array{errors: string[], name: string, bot: string, roles: array<string, array{name: string, reason: string}>} */
    public static function inspect(): array
    {
        $result = ['errors' => [], 'name' => '', 'bot' => '', 'roles' => []];
        [$status, $bot] = Api::bot('GET', '/users/@me');
        if ($status !== 200) {
            $result['errors'][] = $status === 401 ? '機器人 Token 無效，請到 Discord 重新產生並更新。' : ($status === 0 ? '連不到 Discord，請稍後再試。' : "無法讀取機器人資料，Discord 回傳 {$status}。");

            return $result;
        }
        $result['bot'] = (string) ($bot['username'] ?? '');
        $id = Settings::get('guild_id');
        [$status, $guild] = Api::bot('GET', "/guilds/{$id}");
        [$memberStatus, $member] = $status === 200 ? Api::bot('GET', "/guilds/{$id}/members/{$bot['id']}") : [0, []];
        if ($status !== 200 || $memberStatus !== 200) {
            $result['errors'][] = '機器人不在這個伺服器，或伺服器 ID 不正確。請用下方的連結邀請機器人。';

            return $result;
        }
        $result['name'] = (string) ($guild['name'] ?? '');

        $mine = (array) ($member['roles'] ?? []);
        $permissions = 0;
        $top = 0;
        foreach ((array) ($guild['roles'] ?? []) as $role) {
            if ($role['id'] === $id || in_array($role['id'], $mine, true)) {
                $permissions |= (int) $role['permissions'];
                $top = max($top, (int) $role['position']);
            }
        }
        $admin = (bool) ($permissions & 0x8);
        if (!$admin && !($permissions & self::MANAGE_ROLES)) {
            $result['errors'][] = '機器人沒有「管理身分組」權限，無法給客戶身分組。';
        }
        if (!$admin && !($permissions & self::CREATE_INVITE)) {
            $result['errors'][] = '機器人沒有「建立邀請」權限，客戶連結時無法自動加入伺服器。';
        }

        $roles = (array) ($guild['roles'] ?? []);
        usort($roles, fn ($a, $b) => (int) $b['position'] <=> (int) $a['position']);
        foreach ($roles as $role) {
            if ($role['id'] === $id || !empty($role['managed'])) {
                continue;
            }
            $result['roles'][$role['id']] = ['name' => (string) $role['name'], 'reason' => match (true) {
                (bool) ((int) $role['permissions'] & self::UNSAFE) => '有管理權限',
                (int) $role['position'] >= $top => '位置高於機器人',
                default => '',
            }];
        }

        return $result;
    }
}
