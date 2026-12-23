<?php

namespace DiscordLink;

use Throwable;
use WHMCS\Database\Capsule;

/** 連結紀錄與身分組同步。 */
class Accounts
{
    const TABLE = 'mod_discordlink_accounts';
    const REMOVALS = 'mod_discordlink_removals';
    const LOG = 'mod_discordlink_log';
    const MAX_ATTEMPTS = 20;

    private static bool $scheduled = false;

    /** 中文姓名以「姓名」相連，其他語言用「名 姓」。 */
    public static function clientName(object $client): string
    {
        $first = trim((string) $client->firstname);
        $last = trim((string) $client->lastname);

        return preg_match('/^\p{Han}+$/u', $first) && preg_match('/^\p{Han}+$/u', $last) ? $last . $first : trim("{$first} {$last}");
    }

    public static function find($clientId): ?object
    {
        return Capsule::connection()->select('SELECT * FROM ' . self::TABLE . ' WHERE client_id = ?', [(int) $clientId])[0] ?? null;
    }

    public static function owner(string $discordId): ?object
    {
        return Capsule::connection()->select('SELECT * FROM ' . self::TABLE . ' WHERE discord_id = ?', [$discordId])[0] ?? null;
    }

    public static function name(object $account): string
    {
        return $account->display_name !== '' && $account->display_name !== $account->username ? "{$account->display_name}（{$account->username}）" : $account->username;
    }

    /** 頭像網址，沒有設定頭像時使用 Discord 預設圖。 */
    public static function avatar(object $account): string
    {
        return $account->avatar !== ''
            ? "https://cdn.discordapp.com/avatars/{$account->discord_id}/{$account->avatar}.png?size=128"
            : 'https://cdn.discordapp.com/embed/avatars/' . (((int) $account->discord_id >> 22) % 6) . '.png';
    }

    /** WHMCS 的資料庫連線存不了表情符號，會變成問號，因此先移除。 */
    public static function plain(string $text): string
    {
        $text = preg_replace('/[\x{10000}-\x{10FFFF}\x{200D}\x{FE0F}]/u', '', $text) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private static function avatarHash($hash): string
    {
        return is_string($hash) && preg_match('/^(a_)?[0-9a-f]{32}$/D', $hash) ? $hash : '';
    }

    /** 活動紀錄。 */
    public static function record(string $type, int $clientId, string $discordId, string $detail = ''): void
    {
        Capsule::connection()->insert('INSERT INTO ' . self::LOG . ' (created, type, client_id, discord_id, detail) VALUES (?, ?, ?, ?, ?)', [time(), $type, $clientId, $discordId, mb_substr($detail, 0, 250)]);
    }

    /** 已被其他客戶連結時回傳 false。 */
    public static function link(int $clientId, array $user, int $userId = 0): bool
    {
        $owner = self::owner($user['id']);
        if ($owner && (int) $owner->client_id !== $clientId) {
            return false;
        }
        $old = self::find($clientId);
        if ($old && $old->discord_id !== $user['id']) {
            self::unlink($clientId);
            $old = null;
        }
        $name = [mb_substr((string) ($user['username'] ?? ''), 0, 64), mb_substr(self::plain((string) ($user['global_name'] ?? '')), 0, 64), self::avatarHash($user['avatar'] ?? ''), $userId];
        $db = Capsule::connection();
        if ($old) {
            $db->update('UPDATE ' . self::TABLE . ' SET username = ?, display_name = ?, avatar = ?, user_id = ?, next_sync = 0, attempts = 0 WHERE client_id = ?', [...$name, $clientId]);

            return true;
        }
        try {
            $db->insert('INSERT INTO ' . self::TABLE . ' (client_id, discord_id, username, display_name, avatar, user_id, linked_at, roles, in_guild, synced_at, next_sync, attempts, error, dm, dm_blocked, allow_login) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, 0, ?, 0, 0, 1)', [$clientId, $user['id'], ...$name, time(), '[]', '']);
        } catch (Throwable $e) {
            // 同一時間被其他客戶連結時，由唯一索引擋下。
            if (self::owner($user['id'])) {
                return false;
            }
            throw $e;
        }
        self::log("Discord 帳號已連結 - User ID: {$clientId}");
        self::record('link', $clientId, $user['id'], $name[0]);
        self::event('DiscordLinkConnected', $clientId, $user['id']);

        return true;
    }

    public static function unlink(int $clientId): bool
    {
        $account = self::find($clientId);
        if (!$account) {
            return false;
        }
        $db = Capsule::connection();
        if ((array) json_decode($account->roles, true)) {
            $db->insert('INSERT INTO ' . self::REMOVALS . ' (discord_id, roles, attempts, next_attempt) VALUES (?, ?, 0, 0)', [$account->discord_id, $account->roles]);
        }
        $db->delete('DELETE FROM ' . self::TABLE . ' WHERE client_id = ?', [$clientId]);
        self::log("Discord 帳號已取消連結 - User ID: {$clientId}");
        $db->delete('DELETE FROM ' . Messages::TABLE . ' WHERE client_id = ?', [$clientId]);
        self::record('unlink', $clientId, $account->discord_id, $account->username);
        self::event('DiscordLinkDisconnected', $clientId, $account->discord_id);

        return true;
    }

    public static function merge(int $to, int $from): void
    {
        if (!self::find($to)) {
            Capsule::connection()->update('UPDATE ' . self::TABLE . ' SET client_id = ?, next_sync = 0 WHERE client_id = ?', [$to, $from]);
        } else {
            self::unlink($from);
            self::touch($to);
        }
        self::schedule();
    }

    /** 服務或客戶狀態改變，稍後重新同步。 */
    public static function touch($clientId): void
    {
        if ((int) $clientId > 0 && self::find($clientId)) {
            Capsule::connection()->update('UPDATE ' . self::TABLE . ' SET next_sync = 0, attempts = 0 WHERE client_id = ?', [(int) $clientId]);
            self::schedule();
        }
    }

    public static function touchAll(): void
    {
        Capsule::connection()->update('UPDATE ' . self::TABLE . ' SET next_sync = 0, attempts = 0', []);
    }

    /** 頁面送出後再處理，不影響客戶操作的速度。 */
    public static function schedule(): void
    {
        if (self::$scheduled) {
            return;
        }
        self::$scheduled = true;
        register_shutdown_function(static function (): void {
            // 先關閉工作階段，否則使用者的下一頁會等到這裡結束。
            session_write_close();
            foreach (['litespeed_finish_request', 'fastcgi_finish_request'] as $finish) {
                if (function_exists($finish)) {
                    $finish();
                    break;
                }
            }
            self::process(5);
        });
    }

    /** 客戶應有的身分組：連結後的客戶身分組，加上使用中服務所屬群組的身分組。 */
    public static function desiredRoles(int $clientId): array
    {
        $db = Capsule::connection();
        $client = $db->select('SELECT status FROM tblclients WHERE id = ?', [$clientId])[0] ?? null;
        if (!$client || $client->status === 'Closed') {
            return [];
        }
        $roles = [Settings::get('customer_role')];
        $map = Settings::groupRoles();
        if ($map) {
            foreach ($db->select("SELECT DISTINCT p.gid FROM tblhosting h JOIN tblproducts p ON p.id = h.packageid WHERE h.userid = ? AND h.domainstatus = 'Active'", [$clientId]) as $row) {
                $roles[] = $map[$row->gid] ?? '';
            }
        }

        return array_values(array_unique(array_filter($roles)));
    }

    /** 處理到期的同步與收回身分組。 */
    public static function process(int $limit = 20): void
    {
        $locked = false;
        try {
            if (!Settings::hasBot()) {
                return;
            }
            $db = Capsule::connection();
            $locked = (int) ($db->select("SELECT GET_LOCK('discordlink', 0) AS l")[0]->l ?? 0) === 1;
            if (!$locked) {
                return;
            }
            foreach ($db->select('SELECT * FROM ' . self::REMOVALS . ' WHERE next_attempt <= ? ORDER BY id LIMIT ' . $limit, [time()]) as $job) {
                self::remove($job);
            }
            foreach ($db->select('SELECT * FROM ' . self::TABLE . ' WHERE next_sync <= ? ORDER BY next_sync, client_id LIMIT ' . $limit, [time()]) as $account) {
                self::sync($account);
            }
            Messages::process($limit);
            $db->delete('DELETE FROM ' . self::LOG . ' WHERE created < ?', [time() - 90 * 86400]);
        } catch (Throwable $e) {
            self::log('Discord 帳號連結同步失敗：' . mb_substr($e->getMessage(), 0, 200));
        } finally {
            if ($locked) {
                try {
                    Capsule::connection()->select("SELECT RELEASE_LOCK('discordlink') AS l");
                } catch (Throwable) {
                }
            }
        }
    }

    /** 只會收回由這個模組給的身分組，不會動到手動給的。 */
    public static function sync(object $account): bool
    {
        $applied = array_values((array) json_decode($account->roles, true));
        $path = '/guilds/' . Settings::get('guild_id') . "/members/{$account->discord_id}";
        [$status, $member] = Api::bot('GET', $path);
        if ($status === 404 && in_array($member['code'] ?? 0, [10007, 10013], true)) {
            // 不在伺服器內。離開時身分組已一併移除，每天再檢查一次。
            return self::saved($account, [], false, '');
        }
        if ($status !== 200) {
            return self::failed($account, $applied, $status, $member);
        }

        $account->username = mb_substr((string) ($member['user']['username'] ?? $account->username), 0, 64);
        $account->display_name = mb_substr(self::plain((string) ($member['user']['global_name'] ?? '')), 0, 64);
        $account->avatar = self::avatarHash($member['user']['avatar'] ?? '');
        $current = (array) ($member['roles'] ?? []);
        $desired = self::desiredRoles((int) $account->client_id);
        $applied = array_values(array_intersect($applied, $current));
        foreach (array_diff($desired, $current) as $role) {
            [$status, $body] = Api::bot('PUT', "{$path}/roles/{$role}");
            if ($status !== 204) {
                return self::failed($account, $applied, $status, $body, true);
            }
            $applied[] = $role;
            self::record('role_add', (int) $account->client_id, $account->discord_id, (string) $role);
        }
        foreach (array_diff($applied, $desired) as $role) {
            [$status, $body] = Api::bot('DELETE', "{$path}/roles/{$role}");
            if ($status !== 204 && $status !== 404) {
                return self::failed($account, $applied, $status, $body, true);
            }
            $applied = array_values(array_diff($applied, [$role]));
            self::record('role_remove', (int) $account->client_id, $account->discord_id, (string) $role);
        }

        return self::saved($account, $applied, true, '');
    }

    private static function remove(object $job): void
    {
        $db = Capsule::connection();
        $roles = array_values((array) json_decode($job->roles, true));
        $owner = self::owner($job->discord_id);
        if ($owner) {
            // 同一個 Discord 帳號已重新連結，改由新的連結決定保留或收回。
            $merged = array_values(array_unique([...(array) json_decode($owner->roles, true), ...$roles]));
            $db->update('UPDATE ' . self::TABLE . ' SET roles = ?, next_sync = 0 WHERE client_id = ?', [json_encode($merged), $owner->client_id]);
            $db->delete('DELETE FROM ' . self::REMOVALS . ' WHERE id = ?', [$job->id]);

            return;
        }
        foreach ($roles as $role) {
            [$status, $body] = Api::bot('DELETE', '/guilds/' . Settings::get('guild_id') . "/members/{$job->discord_id}/roles/{$role}");
            if ($status !== 204 && $status !== 404) {
                if ((int) $job->attempts + 1 >= self::MAX_ATTEMPTS) {
                    self::log("Discord 身分組無法自動收回，請手動移除（Discord ID {$job->discord_id}）");
                    break;
                }
                $db->update('UPDATE ' . self::REMOVALS . ' SET attempts = attempts + 1, next_attempt = ? WHERE id = ?', [time() + self::delay($job->attempts, $status, $body), $job->id]);

                return;
            }
            self::record('role_remove', 0, $job->discord_id, (string) $role);
        }
        $db->delete('DELETE FROM ' . self::REMOVALS . ' WHERE id = ?', [$job->id]);
    }

    private static function saved(object $account, array $roles, bool $inGuild, string $error, int $next = 86400, int $attempts = 0): bool
    {
        Capsule::connection()->update(
            'UPDATE ' . self::TABLE . ' SET username = ?, display_name = ?, avatar = ?, roles = ?, in_guild = ?, synced_at = ?, next_sync = ?, attempts = ?, error = ? WHERE client_id = ? AND discord_id = ?',
            [$account->username, $account->display_name, $account->avatar, json_encode(array_values($roles)), (int) $inGuild, time(), time() + $next, $attempts, $error, $account->client_id, $account->discord_id]
        );

        return $error === '';
    }

    private static function failed(object $account, array $roles, int $status, array $body, ?bool $inGuild = null): bool
    {
        $error = match (true) {
            $status === 0 => '連不到 Discord。',
            $status === 401 => '機器人 Token 無效。',
            $status === 403 => '機器人權限不足，或機器人的身分組位置低於要給的身分組。',
            $status === 404 => '找不到伺服器或身分組，請檢查設定。',
            $status === 429 => 'Discord 限制傳送速度，稍後會再試。',
            default => "Discord 回傳錯誤 {$status}。",
        };

        return self::saved($account, $roles, $inGuild ?? (bool) $account->in_guild, $error, self::delay($account->attempts, $status, $body), (int) $account->attempts + 1);
    }

    private static function delay($attempts, int $status, array $body): int
    {
        return $status === 429 ? min(3600, max(1, (int) ceil((float) ($body['retry_after'] ?? 60)))) : min(86400, 300 * 2 ** min(9, (int) $attempts));
    }

    private static function event(string $hook, int $clientId, string $discordId): void
    {
        if (function_exists('run_hook')) {
            \run_hook($hook, ['userid' => $clientId, 'discordid' => $discordId]);
        }
    }

    public static function log(string $text): void
    {
        if (function_exists('logActivity')) {
            \logActivity($text);
        }
    }
}
