<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use DiscordLink\Accounts;
use DiscordLink\Admin;
use DiscordLink\Guild;
use DiscordLink\Messages;
use DiscordLink\OAuth;
use DiscordLink\Settings;
use WHMCS\Database\Capsule;

foreach (['Api', 'Settings', 'Accounts', 'OAuth', 'Guild', 'Messages', 'Admin'] as $class) {
    require_once __DIR__ . "/lib/{$class}.php";
}

function discordlink_config()
{
    return [
        'name' => 'Discord 帳號連結',
        'description' => '讓客戶連結 Discord 帳號、用 Discord 登入，並依服務狀態自動給予或收回伺服器身分組。',
        'version' => '1.2.0',
        'author' => 'Kevin28576',
        'language' => 'chinese',
        'fields' => [],
    ];
}

/** 建立資料表並補上新版欄位，可重複執行。 */
function discordlink_schema(): void
{
    $db = Capsule::connection();
    $db->statement('CREATE TABLE IF NOT EXISTS ' . Accounts::LOG . ' (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, created INT UNSIGNED NOT NULL, type VARCHAR(20) NOT NULL, client_id INT UNSIGNED NOT NULL, discord_id VARCHAR(22) NOT NULL, detail VARCHAR(255) NOT NULL, KEY created (created)) DEFAULT CHARSET=utf8mb4');
    $db->statement('CREATE TABLE IF NOT EXISTS ' . Messages::TABLE . ' (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, client_id INT UNSIGNED NOT NULL, subject VARCHAR(255) NOT NULL, created INT UNSIGNED NOT NULL, attempts INT NOT NULL DEFAULT 0, next_attempt INT UNSIGNED NOT NULL DEFAULT 0, KEY next_attempt (next_attempt)) DEFAULT CHARSET=utf8mb4');
    $existing = array_map(fn ($row) => $row->Field, $db->select('SHOW COLUMNS FROM ' . Accounts::TABLE));
    foreach (['avatar' => "VARCHAR(40) NOT NULL DEFAULT ''", 'user_id' => 'INT UNSIGNED NOT NULL DEFAULT 0', 'dm' => 'TINYINT NOT NULL DEFAULT 0', 'dm_blocked' => 'TINYINT NOT NULL DEFAULT 0', 'allow_login' => 'TINYINT NOT NULL DEFAULT 1'] as $name => $type) {
        if (!in_array($name, $existing, true)) {
            $db->statement('ALTER TABLE ' . Accounts::TABLE . " ADD COLUMN {$name} {$type}");
        }
    }
}

function discordlink_upgrade($vars)
{
    discordlink_schema();
}

function discordlink_activate()
{
    try {
        $db = Capsule::connection();
        $db->statement('CREATE TABLE IF NOT EXISTS ' . Settings::TABLE . ' (name VARCHAR(64) NOT NULL PRIMARY KEY, value TEXT NOT NULL) DEFAULT CHARSET=utf8mb4');
        $db->statement('CREATE TABLE IF NOT EXISTS ' . Accounts::TABLE . ' (client_id INT UNSIGNED NOT NULL PRIMARY KEY, discord_id VARCHAR(22) NOT NULL, username VARCHAR(64) NOT NULL, display_name VARCHAR(64) NOT NULL, linked_at INT UNSIGNED NOT NULL, roles TEXT NOT NULL, in_guild TINYINT NOT NULL DEFAULT 0, synced_at INT UNSIGNED NOT NULL DEFAULT 0, next_sync INT UNSIGNED NOT NULL DEFAULT 0, attempts INT NOT NULL DEFAULT 0, error VARCHAR(255) NOT NULL, UNIQUE KEY discord_id (discord_id), KEY next_sync (next_sync)) DEFAULT CHARSET=utf8mb4');
        $db->statement('CREATE TABLE IF NOT EXISTS ' . Accounts::REMOVALS . ' (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, discord_id VARCHAR(22) NOT NULL, roles TEXT NOT NULL, attempts INT NOT NULL DEFAULT 0, next_attempt INT UNSIGNED NOT NULL DEFAULT 0, KEY next_attempt (next_attempt)) DEFAULT CHARSET=utf8mb4');
        discordlink_schema();
    } catch (Throwable $e) {
        return ['status' => 'error', 'description' => '建立資料表失敗：' . $e->getMessage()];
    }

    return ['status' => 'success', 'description' => '已啟用。請到「Addons → Discord 帳號連結」完成設定。'];
}

function discordlink_deactivate()
{
    return ['status' => 'success', 'description' => '已停用。設定與連結紀錄仍保留，已給的身分組不會變動。'];
}

/** 目前登入的客戶、使用者，以及能不能操作連結。 */
function discordlink_viewer(): array
{
    $current = new \WHMCS\Authentication\CurrentUser();
    $client = $current->client();
    $user = $current->user();
    if (!$client || !$user) {
        return [0, 0, 'login'];
    }
    if ($current->isMasqueradingAdmin()) {
        return [(int) $client->id, (int) $user->id, 'admin'];
    }
    $owner = Capsule::connection()->select('SELECT owner FROM tblusers_clients WHERE auth_user_id = ? AND client_id = ?', [(int) $user->id, (int) $client->id])[0]->owner ?? 0;

    return [(int) $client->id, (int) $user->id, (int) $owner === 1 ? '' : 'owner'];
}

function discordlink_clientarea($vars)
{
    [$clientId, $userId, $blocked] = discordlink_viewer();
    $url = 'index.php?m=discordlink';
    $page = [
        'pagetitle' => '連結 Discord',
        'breadcrumb' => [$url => '連結 Discord'],
        'templatefile' => 'link',
        'requirelogin' => true,
        'vars' => [],
    ];
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $callback = isset($_GET['dl_state']) || isset($_GET['dl_error']);
    if ($post && ($_POST['do'] ?? '') === 'login' && Settings::ready() && Settings::enabled('login_enabled')) {
        check_token();
        header('Location: ' . OAuth::startLogin($_POST['return'] ?? ''), true, 303);
        exit;
    }
    if ($callback && OAuth::isLogin()) {
        $return = OAuth::returnUrl();
        [$ok, $result] = Settings::ready() && Settings::enabled('login_enabled') ? OAuth::finish(0, 0, $_GET) : [false, '目前無法使用 Discord 登入。'];
        if (!$ok) {
            $_SESSION['discordlink_login'] = $result;
        }
        header('Location: ' . ($ok ? $result : ($return ?: 'index.php?rp=/login')), true, 303);
        exit;
    }
    if (!$clientId) {
        return $page;
    }

    $back = static function (array $message) use ($url): void {
        $_SESSION['discordlink_message'] = $message;
        header("Location: {$url}", true, 303);
        exit;
    };
    if ($callback) {
        $back($blocked === '' && Settings::ready() ? OAuth::finish($clientId, $userId, $_GET) : [false, '目前無法連結 Discord 帳號。']);
    }
    if ($post && $blocked === '') {
        check_token();
        $do = $_POST['do'] ?? '';
        if ($do === 'connect' && Settings::ready()) {
            header('Location: ' . OAuth::start($clientId, $userId, !empty($_POST['join'])), true, 303);
            exit;
        }
        if ($do === 'disconnect') {
            $done = Accounts::unlink($clientId);
            Accounts::process(5);
            $back([$done, $done ? '已取消連結。' : '目前沒有連結的帳號。']);
        }
        if ($do === 'preferences' && Accounts::find($clientId)) {
            Capsule::connection()->update('UPDATE ' . Accounts::TABLE . ' SET dm = ?, dm_blocked = 0, allow_login = ? WHERE client_id = ?', [empty($_POST['dm']) ? 0 : 1, empty($_POST['login']) ? 0 : 1, $clientId]);
            $back([true, '設定已儲存。']);
        }
        if ($do === 'sync' && ($account = Accounts::find($clientId))) {
            if ((int) $account->synced_at > time() - 30) {
                $back([true, '剛剛已更新過，30 秒後可以再更新一次。']);
            }
            Accounts::touch($clientId);
            Accounts::process(5);
            $back([true, '狀態已更新。']);
        }
    }

    $message = $_SESSION['discordlink_message'] ?? null;
    unset($_SESSION['discordlink_message']);
    $account = Accounts::find($clientId);
    $page['vars'] = [
        'dlReady' => Settings::ready(),
        'dlBlocked' => $blocked,
        'dlMessage' => is_array($message) ? ['ok' => $message[0], 'text' => $message[1]] : null,
        'dlAccount' => $account ? ['name' => Accounts::name($account), 'avatar' => Accounts::avatar($account), 'dm' => (bool) $account->dm, 'dmBlocked' => (bool) $account->dm_blocked, 'login' => (bool) $account->allow_login, 'id' => $account->discord_id, 'linked' => date('Y-m-d H:i', (int) $account->linked_at), 'inGuild' => (bool) $account->in_guild, 'checked' => (int) $account->synced_at > 0] : null,
        'dlGuild' => Settings::hasBot(),
        'dlLogin' => Settings::enabled('login_enabled'),
        'dlDm' => Settings::hasBot() && Settings::enabled('dm_enabled'),
        'dlInvite' => Settings::get('invite_url'),
        'dlToken' => generate_token(),
        'dlUrl' => $url,
    ];

    return $page;
}

/** 儲存後台設定，回傳錯誤訊息。 */
function discordlink_save(array $post): array
{
    $errors = [];
    $snowflake = '/^\d{15,22}$/D';
    foreach (['client_id' => '應用程式 ID', 'guild_id' => '伺服器 ID'] as $key => $label) {
        $value = trim((string) ($post[$key] ?? ''));
        if ($value !== '' && !preg_match($snowflake, $value)) {
            $errors[] = "{$label}應為 15 到 22 位數字，沒有儲存。";
        } elseif ($value !== Settings::get($key)) {
            Settings::set($key, $value);
            if ($key === 'guild_id') {
                // 換伺服器後，舊的身分組設定與紀錄都不適用。
                Settings::set('customer_role', '');
                Settings::set('group_roles', '{}');
                Capsule::connection()->update('UPDATE ' . Accounts::TABLE . " SET roles = '[]', in_guild = 0, next_sync = 0", []);
                Capsule::connection()->delete('DELETE FROM ' . Accounts::REMOVALS);
            }
        }
    }
    foreach (['client_secret' => ['Client Secret', '/^[\w\-]{20,100}$/D'], 'bot_token' => ['機器人 Token', '/^[\w\-]+\.[\w\-]+\.[\w\-]+$/D']] as $key => [$label, $pattern]) {
        $value = trim((string) ($post[$key] ?? ''));
        if ($value === '') {
            continue;
        }
        if (preg_match($pattern, $value)) {
            Settings::set($key, (string) encrypt($value));
        } else {
            $errors[] = "{$label} 格式不正確，沒有儲存。";
        }
    }
    $invite = trim((string) ($post['invite_url'] ?? ''));
    if ($invite === '' || (preg_match('~^https://[^\s"\'<>]+$~D', $invite) && filter_var($invite, FILTER_VALIDATE_URL))) {
        Settings::set('invite_url', $invite);
    } else {
        $errors[] = '伺服器邀請連結要以 https:// 開頭，沒有儲存。';
    }

    foreach (['login_enabled', 'dm_enabled'] as $option) {
        Settings::set($option, empty($post[$option]) ? '0' : '1');
    }

    return $errors;
}

/** 儲存身分組對應。 */
function discordlink_save_roles(array $post): array
{
    $roles = Settings::hasBot() ? Guild::inspect()['roles'] : [];
    if (!$roles) {
        return ['讀不到伺服器的身分組，沒有儲存。'];
    }
    $errors = [];
    $before = [Settings::get('customer_role'), Settings::groupRoles()];
    $check = static function ($role) use ($roles, &$errors): string {
        $role = (string) $role;
        if ($role !== '' && (!isset($roles[$role]) || $roles[$role]['reason'] !== '')) {
            $errors[] = '選擇的身分組不能使用，沒有套用。';

            return '';
        }

        return $role;
    };
    Settings::set('customer_role', $check($post['customer_role'] ?? ''));
    $map = [];
    foreach ((array) ($post['group_role'] ?? []) as $gid => $role) {
        if ($role = $check($role)) {
            $map[(int) $gid] = $role;
        }
    }
    Settings::set('group_roles', json_encode((object) $map));
    Settings::set('role_names', json_encode((object) array_map(fn ($role) => $role['name'], $roles), JSON_UNESCAPED_UNICODE));
    if ($before !== [Settings::get('customer_role'), Settings::groupRoles()]) {
        Accounts::touchAll();
        Accounts::schedule();
    }

    return array_values(array_unique($errors));
}

function discordlink_output($vars)
{
    $alerts = [];
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        check_token('WHMCS.admin.default');
        $clientId = (int) ($_POST['client'] ?? 0);
        switch ($_POST['do'] ?? '') {
            case 'save':
            case 'roles':
                $errors = $_POST['do'] === 'save' ? discordlink_save($_POST) : discordlink_save_roles($_POST);
                $alerts = array_map(fn ($text) => [false, $text], $errors);
                $alerts[] = [true, $errors ? '其他設定已儲存。' : '設定已儲存。'];
                break;
            case 'unlink':
                $done = Accounts::unlink($clientId);
                Accounts::process(5);
                $alerts[] = [$done, $done ? "已取消客戶 #{$clientId} 的連結。" : '找不到這筆連結。'];
                break;
            case 'sync':
                if (Accounts::find($clientId)) {
                    Accounts::touch($clientId);
                    Accounts::process(5);
                    $error = Accounts::find($clientId)->error ?? '';
                    $alerts[] = [$error === '', $error === '' ? "已重新同步客戶 #{$clientId}。" : "客戶 #{$clientId}：{$error}"];
                }
                break;
            case 'sync_all':
                Accounts::touchAll();
                Accounts::schedule();
                $alerts[] = [true, '已排入重新同步，數量較多時會由排程分批完成。'];
                break;
        }
        // 從客戶資料頁操作時回到原頁，結果會顯示在卡片上。
        if (($_POST['back'] ?? '') === 'client' && $clientId && !headers_sent()) {
            header('Location: clientssummary.php?userid=' . $clientId, true, 303);
            exit;
        }
    }
    Admin::page((string) ($_GET['tab'] ?? ''), $alerts);
}
