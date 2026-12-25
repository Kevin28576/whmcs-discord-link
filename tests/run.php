<?php
// php tests/run.php：以 SQLite 與模擬的 Discord 測試，不會連到外部。
namespace WHMCS\Database {
    class Capsule {
        public static $pdo;
        public static function connection() { return new self; }
        private function q($sql, $b) { $s = self::$pdo->prepare($sql); $s->execute($b); return $s; }
        public function select($sql, $b = []) { return $this->q($sql, $b)->fetchAll(\PDO::FETCH_OBJ); }
        public function insert($sql, $b = []) { return (bool) $this->q($sql, $b); }
        public function update($sql, $b = []) { return $this->q($sql, $b)->rowCount(); }
        public function delete($sql, $b = []) { return $this->q($sql, $b)->rowCount(); }
        public function statement($sql, $b = []) { return (bool) $this->q($sql, $b); }
    }
}
namespace WHMCS\Authentication {
    class CurrentUser {
        public static $client; public static $user; public static $admin = false;
        public function client() { return self::$client ? (object) ['id' => self::$client] : null; }
        public function user() { return self::$user ? (object) ['id' => self::$user] : null; }
        public function isMasqueradingAdmin() { return self::$admin; }
    }
}
namespace {
    use DiscordLink\{Accounts, Api, Guild, OAuth, Settings};
    use WHMCS\Authentication\CurrentUser;
    use WHMCS\Database\Capsule;
    define('WHMCS', true);
    error_reporting(E_ALL);
    set_error_handler(function ($n, $m, $f, $l) { throw new ErrorException($m, 0, $n, $f, $l); });
    $_SESSION = []; $GLOBALS['hooks'] = []; $GLOBALS['fired'] = []; $GLOBALS['log'] = [];
    function localAPI($a, $v) { if ($a === 'CreateSsoToken' && isset($v['destination']) && ($v['destination'] !== 'sso:custom_redirect' || empty($GLOBALS['ssoCustom']))) return ['result' => 'error', 'message' => 'Invalid destination']; $GLOBALS['sso'] = $v; return ['result' => 'success', 'redirect_url' => 'https://example.test/oauth/singlesignon.php?t=1']; }
    function add_hook($h, $p, $f) { $GLOBALS['hooks'][$h][] = $f; }
    function run_hook($h, $v) { $GLOBALS['fired'][] = [$h, $v]; }
    function logActivity($t) { $GLOBALS['log'][] = $t; }
    function encrypt($s) { return 'ENC:' . strrev($s); }
    function decrypt($s) { return strrev(substr($s, 4)); }
    function generate_token() { return '<input type="hidden" name="token" value="t">'; }
    function check_token($x = '') { $GLOBALS['tokens'][] = $x; }
    $pass = $fail = 0;
    function ok($c, $m) { global $pass, $fail; $c ? $pass++ : $fail++; if (!$c) echo "失敗：{$m}\n"; }

    $db = Capsule::$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $create = method_exists($db, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
    $lock = 1;
    $db->$create('GET_LOCK', function () use (&$lock) { return $lock; });
    $db->$create('RELEASE_LOCK', fn () => 1);
    foreach ([
        'mod_discordlink_settings (name TEXT PRIMARY KEY, value TEXT)',
        'mod_discordlink_accounts (client_id INTEGER PRIMARY KEY, discord_id TEXT UNIQUE, username TEXT, display_name TEXT, linked_at INT, roles TEXT, in_guild INT, synced_at INT, next_sync INT, attempts INT, error TEXT, avatar TEXT DEFAULT "", user_id INT DEFAULT 0, dm INT DEFAULT 0, dm_blocked INT DEFAULT 0, allow_login INT DEFAULT 1)',
        'mod_discordlink_log (id INTEGER PRIMARY KEY AUTOINCREMENT, created INT, type TEXT, client_id INT, discord_id TEXT, detail TEXT)', 'mod_discordlink_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INT, subject TEXT, created INT, attempts INT, next_attempt INT)', 'tblusers (id INT, second_factor TEXT)',
        'mod_discordlink_removals (id INTEGER PRIMARY KEY AUTOINCREMENT, discord_id TEXT, roles TEXT, attempts INT, next_attempt INT)',
        'tblconfiguration (setting TEXT, value TEXT)', "tblclients (id INT, status TEXT, firstname TEXT DEFAULT 'A', lastname TEXT DEFAULT 'B', email TEXT DEFAULT 'c@x.com')", 'tblusers_clients (auth_user_id INT, client_id INT, owner INT)',
        'tblhosting (id INT, userid INT, packageid INT, domainstatus TEXT)', 'tblproducts (id INT, gid INT)', 'tblproductgroups (id INT, name TEXT, `order` INT)', 'tblorders (id INT, userid INT)', 'tblupgrades (id INT, relid INT)',
    ] as $t) $db->exec("CREATE TABLE $t");
    foreach (["tblconfiguration VALUES ('SystemURL','https://example.test/')", "tblclients (id,status) VALUES (7,'Active'),(8,'Active')", "tblusers VALUES (9,''),(10,''),(11,'')", 'tblusers_clients VALUES (9,7,1),(10,7,0),(11,8,1)', "tblhosting VALUES (1,7,73,'Active'),(2,7,74,'Pending')", 'tblproducts VALUES (73,1),(74,2)', "tblproductgroups VALUES (1,'VPS <b>',1),(2,'Bot Runtime',2)", 'tblorders VALUES (5,7)', 'tblupgrades VALUES (3,1)'] as $i) $db->exec("INSERT INTO $i");
    $dir = __DIR__ . '/../modules/addons/discordlink';
    require "$dir/discordlink.php";
    require "$dir/hooks.php";
    $fire = function ($h, $v = []) { foreach ($GLOBALS['hooks'][$h] as $f) ok($f($v) === null, "$h 不可回傳值"); };

    // 模擬的 Discord
    const G = '100000000000000001', BOT = '100000000000000002', CUST = '200000000000000001', VPS = '200000000000000002', RUN = '200000000000000003', MANUAL = '200000000000000004', ADMINROLE = '200000000000000005', HIGH = '200000000000000006', BOTROLE = '200000000000000007';
    const U1 = '300000000000000001', U2 = '300000000000000002';
    $guild = ['name' => '範例 <script>', 'roles' => [
        ['id' => G, 'name' => '@everyone', 'position' => 0, 'permissions' => '1024'],
        ['id' => CUST, 'name' => '客戶', 'position' => 1, 'permissions' => '0'], ['id' => VPS, 'name' => 'VPS', 'position' => 2, 'permissions' => '0'], ['id' => RUN, 'name' => 'Bot', 'position' => 3, 'permissions' => '0'], ['id' => MANUAL, 'name' => 'VIP', 'position' => 4, 'permissions' => '0'],
        ['id' => ADMINROLE, 'name' => '管理員', 'position' => 5, 'permissions' => '8'], ['id' => BOTROLE, 'name' => 'bot', 'position' => 6, 'permissions' => (string) (0x10000000 | 1), 'managed' => true], ['id' => HIGH, 'name' => '高', 'position' => 7, 'permissions' => '0'],
    ]];
    $members = [BOT => [BOTROLE]]; $calls = []; $force = []; $oauthUser = ['id' => U1, 'username' => 'alex', 'global_name' => 'Alex <i>']; $scope = 'identify guilds.join';
    Api::$transport = function ($method, $path, $headers, $body) use (&$guild, &$members, &$calls, &$force, &$oauthUser, &$scope) {
        $calls[] = "$method $path";
        foreach ($force as $pattern => $reply) if (preg_match($pattern, "$method $path")) return $reply;
        if ($path === '/oauth2/token') { parse_str($body, $f); return $f['code'] === 'good' && $f['redirect_uri'] === 'https://example.test/oauth2/discord/callback' && $headers === ['Authorization: Basic ' . base64_encode('100000000000000009:' . str_repeat('s', 32))] ? [200, ['access_token' => 'AT', 'scope' => $scope]] : [400, ['error' => 'invalid_grant']]; }
        if ($path === '/oauth2/token/revoke') return [200, []];
        if ($path === '/users/@me') return $headers === ['Authorization: Bearer AT'] ? [200, $oauthUser] : ($headers === ['Authorization: Bot aa.bb.cc'] ? [200, ['id' => BOT, 'username' => 'Example Bot']] : [401, []]);
        if ($headers !== ['Authorization: Bot aa.bb.cc']) return [401, []];
        if ($path === '/guilds/' . G) return [200, $guild];
        if (preg_match('~^/guilds/' . G . '/members/(\d+)(?:/roles/(\d+))?$~', $path, $m)) {
            if (!isset($m[2])) {
                if ($method === 'PUT') { ok(json_decode($body, true) === ['access_token' => 'AT'], '加入伺服器只送權杖'); if (isset($members[$m[1]])) return [204, []]; $members[$m[1]] = []; return [201, []]; }
                return isset($members[$m[1]]) ? [200, ['roles' => $members[$m[1]], 'user' => ['id' => $m[1], 'username' => 'alex', 'global_name' => 'Alex <i>']]] : [404, ['code' => 10007]];
            }
            if (!isset($members[$m[1]])) return [404, ['code' => 10007]];
            $members[$m[1]] = $method === 'PUT' ? array_values(array_unique([...$members[$m[1]], $m[2]])) : array_values(array_diff($members[$m[1]], [$m[2]]));
            return [204, []];
        }
        if ($path === '/users/@me/channels') return [200, ['id' => '5']];
        if ($path === '/channels/5/messages') { $GLOBALS['dm'] = $body; return [200, []]; }
        return [404, []];
    };
    $acc = fn ($id = 7) => Accounts::find($id);
    $roles = function ($u) use (&$members) { $r = $members[$u] ?? []; sort($r); return $r; };
    $sync = function () use ($db) { $db->exec('UPDATE mod_discordlink_accounts SET next_sync = 0'); Accounts::process(); };

    // 未設定時
    CurrentUser::$client = 7; CurrentUser::$user = 9; $_SERVER['REQUEST_METHOD'] = 'GET';
    ok(discordlink_clientarea([])['vars']['dlReady'] === false, '未設定時不開放');
    foreach (array_keys($GLOBALS['hooks']) as $h) if (!in_array($h, ['ClientAreaSecondaryNavbar', 'AdminAreaClientSummaryPage', 'ClientAreaSecondarySidebar', 'ClientAreaFooterOutput', 'IntelligentSearch'])) $fire($h, []);
    ok($calls === [] && $GLOBALS['log'] === [], '未設定時不連線、不出錯');

    // 設定
    ok(count(discordlink_save(['client_id' => 'x', 'guild_id' => '1', 'client_secret' => 'bad!', 'bot_token' => 'nodots', 'invite_url' => 'javascript:alert(1)'])) === 5, '拒絕錯誤設定');
    ok(discordlink_save(['client_id' => '100000000000000009', 'guild_id' => G, 'client_secret' => str_repeat('s', 32), 'bot_token' => 'aa.bb.cc', 'invite_url' => 'https://go.example.test/discord']) === [], '儲存');
    ok(!str_contains(implode(Settings::all()), 'aa.bb.cc') && Settings::secret('bot_token') === 'aa.bb.cc', '機密有加密');
    $base = ['client_id' => '100000000000000009', 'guild_id' => G, 'invite_url' => 'https://go.example.test/discord'];
    foreach ([ADMINROLE, HIGH, BOTROLE, G, '999999999999999999'] as $bad) { ok(count(discordlink_save_roles(['customer_role' => $bad])) === 1 && Settings::get('customer_role') === '', "不可使用身分組 $bad"); }
    ok(discordlink_save_roles(['customer_role' => CUST, 'group_role' => [1 => VPS, 2 => RUN]]) === [] && Settings::groupRoles() == [1 => VPS, 2 => RUN], '身分組設定');
    ok(Settings::secret('client_secret') === str_repeat('s', 32), '留空不會清掉機密');
    $info = Guild::inspect();
    ok($info['errors'] === [] && $info['roles'][ADMINROLE]['reason'] !== '' && $info['roles'][HIGH]['reason'] !== '' && $info['roles'][CUST]['reason'] === '', '身分組檢查');

    // 授權
    $begin = function ($join = true) { parse_str(parse_url(OAuth::start(7, 9, $join), PHP_URL_QUERY), $q); return $q; };
    $q = $begin();
    ok($q['scope'] === 'identify guilds.join' && strlen($q['state']) === 48 && $q['redirect_uri'] === 'https://example.test/oauth2/discord/callback', '授權網址');
    ok($begin(false)['scope'] === 'identify', '不勾選就不要求加入伺服器');
    $q = $begin(); $calls = [];
    ok(!OAuth::finish(7, 9, ['dl_state' => 'wrong', 'dl_code' => 'good'])[0] && !OAuth::finish(7, 9, ['dl_state' => $q['state'], 'dl_code' => 'good'])[0], 'state 錯誤，且只能用一次');
    foreach ([[8, 9], [7, 10]] as [$c, $u]) { $q = $begin(); ok(!OAuth::finish($c, $u, ['dl_state' => $q['state'], 'dl_code' => 'good'])[0], '換了客戶或使用者'); }
    $q = $begin(); $_SESSION[OAuth::SESSION]['expires'] = time() - 1; ok(!OAuth::finish(7, 9, ['dl_state' => $q['state'], 'dl_code' => 'good'])[0], '逾時');
    foreach ([['dl_state' => ['a'], 'dl_code' => 'good'], ['dl_code' => 'good'], []] as $bad) { $begin(); ok(!OAuth::finish(7, 9, $bad)[0], '格式錯誤'); }
    $q = $begin(); ok(str_contains(OAuth::finish(7, 9, ['dl_state' => $q['state'], 'dl_error' => 'access_denied'])[1], '取消'), '使用者取消');
    ok($calls === [] && !$acc(), '以上都不會連到 Discord');
    // 會員中心側欄：按鈕要在底部，手機版收合時才看得到
    $panel = function () use ($fire) {
        $p = new class { public $body = ''; public $footer = ''; public $name = ''; function addChild($n, $o) { $this->name = $n; return $this; } function setBodyHtml($h) { $this->body = $h; return $this; } function setFooterHtml($h) { $this->footer = $h; return $this; } };
        [$uid, $script] = [$_SESSION['uid'] ?? null, $_SERVER['SCRIPT_NAME'] ?? '']; $_SESSION['uid'] = 7; $_SERVER['SCRIPT_NAME'] = '/clientarea.php';
        foreach ($GLOBALS['hooks']['ClientAreaSecondarySidebar'] as $h) $h($p);
        $_SESSION['uid'] = $uid; $_SERVER['SCRIPT_NAME'] = $script;
        return $p;
    };
    $p = $panel(); ok($p->name === 'discordlink' && str_contains($p->footer, '連結 Discord') && !str_contains($p->body, '<a '), '未連結的側欄');
    $q = $begin(); ok(!OAuth::finish(7, 9, ['dl_state' => $q['state'], 'dl_code' => 'bad'])[0] && !$acc(), '授權碼錯誤');

    // 連結
    $calls = []; $q = $begin(); $r = OAuth::finish(7, 9, ['dl_state' => $q['state'], 'dl_code' => 'good']);
    ok($r[0] && $acc()->discord_id === U1 && $acc()->in_guild == 1, '連結成功 ' . $r[1]);
    $p = $panel(); ok(str_contains($p->footer, '管理連結') && str_contains($p->body, 'Alex &lt;i&gt;') && !str_contains($p->body, 'Alex <i>'), '已連結的側欄');
    ok($roles(U1) === [CUST, VPS], '只給使用中服務的身分組');
    ok(in_array('POST /oauth2/token/revoke', $calls, true) && !str_contains(json_encode($db->query('SELECT * FROM mod_discordlink_accounts')->fetchAll()), 'AT"'), '權杖已撤銷且沒有保存');
    ok($GLOBALS['fired'][0][0] === 'DiscordLinkConnected' && $GLOBALS['fired'][0][1]['userid'] === 7, '觸發通知事件');
    $_SESSION[OAuth::SESSION] = ['state' => 's', 'client' => 8, 'user' => 11, 'join' => false, 'expires' => time() + 60];
    ok(!OAuth::finish(8, 11, ['dl_state' => 's', 'dl_code' => 'good'])[0] && !$acc(8) && $acc(), '一個 Discord 只能連結一位客戶');

    // 服務變動
    $db->exec("UPDATE tblhosting SET domainstatus = 'Active' WHERE id = 2"); $fire('AfterModuleCreate', ['params' => ['userid' => 7]]); Accounts::process(); ok($roles(U1) === [CUST, VPS, RUN], '開通後給身分組');
    $db->exec("UPDATE tblhosting SET domainstatus = 'Suspended' WHERE id = 1"); $fire('AfterModuleSuspend', ['params' => ['userid' => 7]]); Accounts::process(); ok($roles(U1) === [CUST, RUN], '暫停時收回，其他使用中的服務保留');
    $db->exec("UPDATE tblhosting SET domainstatus = 'Active' WHERE id = 1"); $fire('AfterModuleUnsuspend', ['params' => ['userid' => 7]]); Accounts::process(); ok($roles(U1) === [CUST, VPS, RUN], '恢復後加回');
    $members[U1][] = MANUAL; $db->exec("UPDATE tblhosting SET domainstatus = 'Terminated'"); $fire('AfterModuleTerminate', ['params' => ['userid' => 7]]); Accounts::process(); ok($roles(U1) === [CUST, MANUAL], '終止後收回，保留手動給的');
    $n = count($calls); Accounts::process(); ok(count($calls) === $n, '沒有變動時不連線');
    $members[U1][] = RUN; $sync(); ok(in_array(RUN, $members[U1], true), '手動給的同名身分組不收回');
    $members[U1] = array_values(array_diff($members[U1], [RUN]));
    foreach (['AcceptOrder' => ['orderid' => 5], 'AfterProductUpgrade' => ['upgradeid' => 3], 'ServiceEdit' => ['userid' => 7], 'ClientEdit' => ['userid' => 7]] as $h => $v) { $fire($h, $v); ok($acc()->next_sync == 0, "$h 會重新同步"); Accounts::process(); }

    // 失敗與重試
    foreach ([[0, []], [500, []], [403, []], [429, ['retry_after' => 7.2]]] as $reply) { $force = ['~^GET /guilds/.*/members/' . U1 . '~' => $reply]; $db->exec('UPDATE mod_discordlink_accounts SET attempts = 0'); $sync(); ok($acc()->error !== '' && $acc()->next_sync > time() && json_decode($acc()->roles) === [CUST], "錯誤 {$reply[0]} 會保留紀錄並重試"); }
    ok($acc()->next_sync <= time() + 8, '依 Discord 指定的時間重試');
    $force = []; $sync(); ok($acc()->error === '' && $acc()->attempts == 0, '恢復正常');
    unset($members[U1]); $sync(); ok($acc()->in_guild == 0 && json_decode($acc()->roles) === [], '離開伺服器');
    $members[U1] = []; $sync(); ok($roles(U1) === [CUST], '重新加入後補回身分組');
    $lock = 0; $n = count($calls); $sync(); ok(count($calls) === $n, '同時執行時不重複'); $lock = 1;

    // 取消、改連其他帳號、合併、刪除
    $force = ['~^DELETE ~' => [500, []]]; Accounts::unlink(7); Accounts::process(); ok(!$acc() && $roles(U1) === [CUST] && $db->query('SELECT COUNT(*) FROM mod_discordlink_removals')->fetchColumn() == 1, '收回失敗會保留');
    $force = []; $db->exec('UPDATE mod_discordlink_removals SET next_attempt = 0'); Accounts::process(); ok($roles(U1) === [] && $db->query('SELECT COUNT(*) FROM mod_discordlink_removals')->fetchColumn() == 0, '重試後收回');
    Accounts::link(7, $oauthUser); Accounts::process(); Accounts::unlink(7); Accounts::link(8, $oauthUser); Accounts::process(); Accounts::process(); ok($roles(U1) === [CUST] && json_decode($acc(8)->roles) === [CUST], '換客戶帳號重新連結');
    $members[U2] = []; Accounts::link(8, ['id' => U2, 'username' => 'two']); Accounts::process(); ok($roles(U1) === [] && $roles(U2) === [CUST], '改連其他 Discord 會收回舊的');
    $fire('AfterClientMerge', ['toUserID' => 7, 'fromUserID' => 8]); ok($acc(7)->discord_id === U2 && !$acc(8), '合併時移轉');
    Accounts::link(8, $oauthUser); Accounts::process(); $fire('AfterClientMerge', ['toUserID' => 7, 'fromUserID' => 8]); Accounts::process(); ok($acc(7)->discord_id === U2 && !$acc(8) && $roles(U1) === [], '合併時兩邊都有連結，保留主要帳號');
    $db->exec("UPDATE tblclients SET status = 'Closed' WHERE id = 7"); $fire('ClientClose', ['userid' => 7]); Accounts::process(); ok($roles(U2) === [], '帳號關閉後收回'); $db->exec("UPDATE tblclients SET status = 'Active'");
    $sync(); $fire('PreDeleteClient', ['userid' => 7]); Accounts::process(); ok(!$acc() && $roles(U2) === [], '刪除客戶');

    // 會員中心
    ok(discordlink_clientarea([])['vars']['dlBlocked'] === '', '擁有者可以操作');
    CurrentUser::$user = 10; ok(discordlink_clientarea([])['vars']['dlBlocked'] === 'owner', '非擁有者不能操作'); CurrentUser::$user = 9;
    CurrentUser::$admin = true; ok(discordlink_clientarea([])['vars']['dlBlocked'] === 'admin', '管理員代登入不能操作');
    Accounts::link(7, $oauthUser); $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = ['do' => 'disconnect']; discordlink_clientarea([]); ok((bool) $acc(), '管理員代登入時送出也無效'); CurrentUser::$admin = false; $_SERVER['REQUEST_METHOD'] = 'GET';
    CurrentUser::$client = 0; ok(discordlink_clientarea([])['requirelogin'] === true && discordlink_clientarea([])['vars'] === [], '未登入'); CurrentUser::$client = 7;
    $page = discordlink_clientarea([]); ok($page['vars']['dlAccount']['id'] === U1, '顯示已連結的帳號');

    // 後台
    $_POST = []; ob_start(); discordlink_output(['modulelink' => 'addonmodules.php?module=discordlink']); $html = ob_get_clean();
    ok(!str_contains($html, 'aa.bb.cc') && !str_contains($html, str_repeat('s', 32)), '後台不顯示機密');
    ok(!str_contains($html, '<script>') && !str_contains($html, 'VPS <b>') && !str_contains($html, 'Alex <i>'), '後台有跳脫');
    $_GET['tab'] = 'clients'; $_GET['q'] = "x' OR 1=1 --"; ob_start(); discordlink_output([]); ok(str_contains(ob_get_clean(), '找不到符合'), '搜尋'); $_GET = [];
    $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = ['do' => 'unlink', 'client' => '7']; ob_start(); discordlink_output([]); ob_get_clean(); ok(!$acc() && in_array('WHMCS.admin.default', $GLOBALS['tokens'], true), '後台取消連結並檢查 token');
    $sum = $GLOBALS['hooks']['AdminAreaClientSummaryPage'][0]; ok(str_contains($sum(['userid' => 7]), '還沒有連結'), '客戶頁未連結'); Accounts::link(7, $oauthUser); ok(str_contains($sum(['userid' => 7]), 'users/' . U1) && !str_contains($sum(['userid' => 7]), '<i>'), '客戶頁已連結');

    // Discord 登入
    $login = function () { parse_str(parse_url(OAuth::startLogin(), PHP_URL_QUERY), $q); ok(OAuth::isLogin(), '登入流程'); return OAuth::finish(0, 0, ['dl_state' => $q['state'], 'dl_code' => 'good']); };
    ok(!$login()[0], '使用者不是擁有者時不能登入');
    $db->exec('UPDATE mod_discordlink_accounts SET user_id = 9 WHERE client_id = 7'); $r = $login();
    ok($r[0] && str_starts_with($r[1], 'https://example.test/') && $GLOBALS['sso']['user_id'] === 9 && $GLOBALS['sso']['client_id'] === 7, '登入成功');
    $db->exec("UPDATE tblusers SET second_factor = 'totp'"); ok(!$login()[0], '兩步驟驗證不可繞過'); $db->exec("UPDATE tblusers SET second_factor = ''");
    $db->exec("UPDATE tblclients SET status = 'Closed'"); ok(!$login()[0], '已關閉的帳號不能登入'); $db->exec("UPDATE tblclients SET status = 'Active'");
    $db->exec('UPDATE mod_discordlink_accounts SET allow_login = 0'); ok(!$login()[0], '客戶關閉 Discord 登入'); $db->exec('UPDATE mod_discordlink_accounts SET allow_login = 1');
    // 從授權頁登入：成功與失敗都回到原本的授權頁
    $auth = '/oauth/authorize.php?response_type=code&client_id=.ab12&redirect_uri=https%3A%2F%2Fhelp.test%2Fcb&scope=openid%20email&state=S1&nonce=N1'; $clean = 'oauth/authorize.php?client_id=.ab12&response_type=code&scope=openid%20email&redirect_uri=https%3A%2F%2Fhelp.test%2Fcb&state=S1&nonce=N1';
    ok(OAuth::authorizePath($auth) === $clean && OAuth::authorizePath(htmlspecialchars($auth)) === $clean && OAuth::authorizePath($auth . '&evil=1&state[]=x') !== $auth, '授權頁網址重新組合');
    foreach (['https://evil.test' . $auth, '/' . $auth, '//evil.test/oauth/authorize.php?client_id=a&redirect_uri=b', '/oauth/authorize.php', '/oauth/authorize.php?client_id=a', '/clientarea.php?client_id=a&redirect_uri=b', "/oauth/authorize.php?client_id=a&redirect_uri=b%0d%0aX:y", ['x'], null] as $bad) ok(OAuth::authorizePath($bad) === '', '不接受 ' . json_encode($bad));
    $from = function ($code = 'good', $extra = []) use ($auth) { parse_str(parse_url(OAuth::startLogin($auth), PHP_URL_QUERY), $q); $to = OAuth::returnUrl(); return [$to, OAuth::finish(0, 0, $extra + ['dl_state' => $q['state'], 'dl_code' => $code]), $q['state']]; };
    $ssoCustom = true; $r = $from(); ok($r[0] === "https://example.test/$clean" && $r[1][0] && $GLOBALS['sso'] === ['client_id' => 7, 'user_id' => 9, 'destination' => 'sso:custom_redirect', 'sso_redirect_path' => $clean], '登入後前往授權頁');
    ok(!isset($_SESSION[OAuth::SESSION]) && OAuth::returnUrl() === '' && !OAuth::finish(0, 0, ['dl_state' => $r[2], 'dl_code' => 'good'])[0], '用過就刪除');
    $ssoCustom = false; $r = $from(); ok($r[1][0] && !isset($GLOBALS['sso']['destination']), '不支援指定頁面時改到首頁'); $ssoCustom = true;
    $db->exec("UPDATE tblusers SET second_factor = 'totp'"); $r = $from(); ok($r[0] !== '' && !$r[1][0] && str_contains($r[1][1], '兩步驟'), '兩步驟驗證時留在授權頁'); $db->exec("UPDATE tblusers SET second_factor = ''");
    $r = $from('', ['dl_error' => 'access_denied']); ok($r[0] !== '' && !$r[1][0] && str_contains($r[1][1], '取消'), '取消時留在授權頁');
    OAuth::startLogin($auth); $s = $_SESSION[OAuth::SESSION]['state']; $_SESSION[OAuth::SESSION]['expires'] = time() - 1; ok(!OAuth::finish(0, 0, ['dl_state' => $s, 'dl_code' => 'good'])[0], '授權頁登入逾時');
    $login(); ok(!isset($GLOBALS['sso']['destination']), '平常登入不變');
    $oauthUser = ['id' => U2]; ok(!$login()[0], '未連結的 Discord 不能登入');

    // 私訊
    Settings::set('dm_enabled', '1');
    $db->exec('UPDATE mod_discordlink_accounts SET in_guild = 1'); $fire('EmailPreLog', ['userid' => 7, 'subject' => '帳單', 'message' => 'SECRETPW']); Accounts::process(); ok(!isset($GLOBALS['dm']), '預設不傳私訊');
    $db->exec('UPDATE mod_discordlink_accounts SET dm = 1'); $members[U1] = []; $sync(); $fire('EmailPreLog', ['userid' => 7, 'subject' => '帳單', 'message' => 'SECRETPW']); Accounts::process(); ok(str_contains(json_encode(json_decode($GLOBALS['dm'] ?? ''), JSON_UNESCAPED_UNICODE), '帳單') && !str_contains($GLOBALS['dm'] ?? '', 'SECRETPW'), '私訊只有主旨');
    $found = $GLOBALS['hooks']['IntelligentSearch'][0](['searchTerm' => U1]); ok(count($found) === 1 && str_contains($found[0]['href'], '=7'), '用 Discord ID 搜尋客戶');
    $_SERVER['REQUEST_METHOD'] = 'GET'; foreach (['clients', 'roles', 'log', 'settings'] as $t) { $_GET = ['tab' => $t]; ob_start(); discordlink_output([]); $h = ob_get_clean(); ok(!str_contains($h, '<script>alert') && !str_contains($h, 'aa.bb.cc') && !str_contains($h, 'Alex <i>'), "後台 $t"); if (($argv[1] ?? '') !== '') file_put_contents($argv[1] . ".$t.html", $h); } $_GET = [];

    // 換伺服器
    discordlink_save(['guild_id' => '100000000000000099'] + $base); ok(Settings::get('customer_role') === '' && Settings::groupRoles() === [] && $acc()->roles === '[]', '換伺服器時清掉舊設定');
    ok(DiscordLink\Messages::present('[Ticket ID: ABC-123456] 測試客服單') === ['客服單 #ABC-123456：測試客服單', 'supporttickets.php'] && DiscordLink\Messages::present('Re: [Ticket ID: ABC-123456] 測試')[0] === '客服單 #ABC-123456：Re: 測試' && DiscordLink\Messages::present('新帳單 #1')[0] === '新帳單 #1', '客服單私訊標題');
    ok(Accounts::plain('大鼠🐭🎄') === '大鼠' && Accounts::plain('❤️ 小  明') === '❤ 小 明' && Accounts::plain('👨‍👩‍👧') === '' && Accounts::plain('Alex <i>') === 'Alex <i>', '移除無法儲存的表情符號');
    ok(Accounts::clientName((object) ['firstname' => '小明', 'lastname' => '王']) === '王小明' && Accounts::clientName((object) ['firstname' => 'Kevin', 'lastname' => 'Tai']) === 'Kevin Tai' && Accounts::clientName((object) ['firstname' => null, 'lastname' => null]) === '', '客戶姓名順序');
    if (($argv[1] ?? '') !== '') file_put_contents($argv[1], $html);
    echo 'PHP ' . PHP_VERSION . "，通過 {$pass}，失敗 {$fail}\n";
    Accounts::touch(0);
    exit($fail ? 1 : 0);
}
