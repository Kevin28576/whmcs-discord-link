<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use DiscordLink\Accounts;
use DiscordLink\Admin;
use DiscordLink\Messages;
use DiscordLink\Settings;
use WHMCS\Database\Capsule;

foreach (['Api', 'Settings', 'Accounts', 'Messages', 'Admin'] as $class) {
    require_once __DIR__ . "/lib/{$class}.php";
}

// 任何錯誤都不能影響 WHMCS 原本的流程，也不回傳值。
$listen = static function (string $hook, callable $run): void {
    add_hook($hook, 90, static function ($vars = []) use ($run): void {
        try {
            $run(is_array($vars) ? $vars : []);
        } catch (Throwable $e) {
            Accounts::log('Discord 帳號連結：' . mb_substr($e->getMessage(), 0, 200));
        }
    });
};

foreach (['Create', 'Suspend', 'Unsuspend', 'Terminate', 'ChangePackage'] as $action) {
    $listen("AfterModule{$action}", fn ($v) => Accounts::touch($v['params']['userid'] ?? 0));
}
foreach (['ServiceEdit', 'ServiceDelete', 'ClientEdit', 'ClientClose'] as $hook) {
    $listen($hook, fn ($v) => Accounts::touch($v['userid'] ?? 0));
}
$listen('AcceptOrder', fn ($v) => Accounts::touch(Capsule::connection()->select('SELECT userid FROM tblorders WHERE id = ?', [(int) ($v['orderid'] ?? 0)])[0]->userid ?? 0));
$listen('AfterProductUpgrade', fn ($v) => Accounts::touch(Capsule::connection()->select('SELECT h.userid FROM tblupgrades u JOIN tblhosting h ON h.id = u.relid WHERE u.id = ?', [(int) ($v['upgradeid'] ?? 0)])[0]->userid ?? 0));
$listen('PreDeleteClient', function ($v): void {
    if (Accounts::unlink((int) ($v['userid'] ?? 0))) {
        Accounts::schedule();
    }
});
$listen('AfterClientMerge', fn ($v) => Accounts::merge((int) ($v['toUserID'] ?? 0), (int) ($v['fromUserID'] ?? 0)));
$listen('EmailPreLog', fn ($v) => Messages::queue($v['userid'] ?? 0, $v['subject'] ?? ''));
$listen('AfterCronJob', fn () => Accounts::process(50));

// 會員中心右上角的帳號選單
add_hook('ClientAreaSecondaryNavbar', 90, static function ($navbar): void {
    try {
        $account = $navbar->getChild('Account');
        if ($account && !empty($_SESSION['uid']) && Settings::ready()) {
            $account->addChild('discordlink', ['name' => 'discordlink', 'label' => '連結 Discord', 'uri' => 'index.php?m=discordlink', 'order' => 55]);
        }
    } catch (Throwable $e) {
        Accounts::log('Discord 帳號連結：' . mb_substr($e->getMessage(), 0, 200));
    }
});

// 會員中心首頁左側的 Discord 區塊
add_hook('ClientAreaSecondarySidebar', 90, static function ($sidebar): void {
    try {
        $clientId = (int) ($_SESSION['uid'] ?? 0);
        if (!$clientId || !Settings::ready() || basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'clientarea.php' || !empty($_GET['action'])) {
            return;
        }
        $e = fn ($text) => htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
        $account = Accounts::find($clientId);
        $body = $account
            ? '<div class="d-flex align-items-center"><img src="' . $e(Accounts::avatar($account)) . '" alt="" width="36" height="36" class="rounded-circle mr-2" referrerpolicy="no-referrer"><div style="min-width:0"><strong class="d-block text-truncate">' . $e($account->display_name ?: $account->username) . '</strong><small class="text-muted">' . $e($account->username) . '</small></div></div>'
            : '<p class="small text-muted m-0">連結後可取得伺服器身分組，客服也能確認你的客戶身分。</p>';
        // 按鈕放在底部：手機版側欄會收合內容，只有底部會一直顯示
        $button = $account
            ? '<a href="index.php?m=discordlink" class="btn btn-default btn-sm btn-block m-0">管理連結</a>'
            : '<a href="index.php?m=discordlink" class="btn btn-sm btn-block text-white m-0" style="background:#5865f2"><i class="fab fa-discord"></i> 連結 Discord</a>';
        $panel = $sidebar->addChild('discordlink', ['label' => 'Discord', 'icon' => 'fab fa-discord', 'order' => 5]);
        $panel->setBodyHtml($body);
        $panel->setFooterHtml($button);
    } catch (Throwable $e) {
        Accounts::log('Discord 帳號連結：' . mb_substr($e->getMessage(), 0, 200));
    }
});

// 登入頁的「使用 Discord 登入」按鈕
add_hook('ClientAreaFooterOutput', 90, static function ($vars) {
    try {
        if (!empty($_SESSION['uid']) || ($vars['templatefile'] ?? '') !== 'login' || !Settings::ready() || !Settings::enabled('login_enabled')) {
            return '';
        }
        $message = (string) ($_SESSION['discordlink_login'] ?? '');
        unset($_SESSION['discordlink_login']);
        $alert = $message === '' ? '' : '<div class="alert alert-danger mw-540 mx-auto" role="alert">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</div>';
        $button = '<form method="post" action="index.php?m=discordlink" class="mw-540 mx-auto mb-4">' . generate_token() . '<input type="hidden" name="do" value="login"><button type="submit" class="btn btn-block text-white" style="background:#5865f2;padding:10px"><i class="fab fa-discord"></i> 使用 Discord 登入</button></form>';
        $json = fn ($html) => json_encode($html, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);

        return "<script>(function(){var f=document.querySelector('form.login-form');if(!f)return;f.insertAdjacentHTML('beforebegin',{$json($alert)});f.insertAdjacentHTML('afterend',{$json($button)});})();</script>";
    } catch (Throwable $e) {
        Accounts::log('Discord 帳號連結：' . mb_substr($e->getMessage(), 0, 200));

        return '';
    }
});

// 後台右上角搜尋：可用 Discord ID 或名稱找到客戶
add_hook('IntelligentSearch', 90, static function ($vars) {
    try {
        $term = ltrim(trim((string) ($vars['searchTerm'] ?? '')), '@');
        if (mb_strlen($term) < 3) {
            return [];
        }
        $like = '%' . addcslashes($term, '%_\\') . '%';
        $rows = Capsule::connection()->select('SELECT a.client_id, a.discord_id, a.username, c.firstname, c.lastname, c.email FROM ' . Accounts::TABLE . ' a JOIN tblclients c ON c.id = a.client_id WHERE a.discord_id = ? OR a.username LIKE ? OR a.display_name LIKE ? ORDER BY a.client_id DESC LIMIT 10', [$term, $like, $like]);
        $e = fn ($text) => htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');

        return array_map(fn ($row) => ['title' => $e(trim("{$row->firstname} {$row->lastname}") ?: "#{$row->client_id}"), 'href' => 'clientssummary.php?userid=' . (int) $row->client_id, 'subTitle' => $e("{$row->email}　Discord：{$row->username}"), 'icon' => 'fab fa-discord'], $rows);
    } catch (Throwable $e) {
        return [];
    }
});

// 後台客戶資料頁
add_hook('AdminAreaClientSummaryPage', 90, static function ($vars) {
    try {
        return Admin::card((int) ($vars['userid'] ?? 0));
    } catch (Throwable $e) {
        return '';
    }
});
