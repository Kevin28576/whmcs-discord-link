<?php

namespace DiscordLink;

use WHMCS\Database\Capsule;

/** Discord 授權流程。授權碼與權杖只在連結當下使用，不會保存。 */
class OAuth
{
    const SESSION = 'discordlink_oauth';

    public static function start(int $clientId, int $userId, bool $join, string $return = ''): string
    {
        $join = $join && Settings::hasBot();
        $state = bin2hex(random_bytes(24));
        $_SESSION[self::SESSION] = ['state' => $state, 'client' => $clientId, 'user' => $userId, 'join' => $join, 'return' => $return, 'expires' => time() + 600];

        return 'https://discord.com/oauth2/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => Settings::get('client_id'),
            'scope' => $join ? 'identify guilds.join' : 'identify',
            'redirect_uri' => Settings::redirectUri(),
            'state' => $state,
            'prompt' => 'consent',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** 以 Discord 登入，還沒有客戶身分，因此客戶與使用者都是 0。$return 是登入後要回到的授權頁。 */
    public static function startLogin($return = ''): string
    {
        return self::start(0, 0, false, self::authorizePath($return));
    }

    /** 這次登入要回到的授權頁，沒有時是空字串。 */
    public static function returnUrl(): string
    {
        $path = $_SESSION[self::SESSION]['return'] ?? '';

        return is_string($path) && $path !== '' ? Settings::systemUrl() . $path : '';
    }

    /** 只接受本站的 oauth/authorize.php，並用允許的參數重新組成相對路徑；其他一律回傳空字串。 */
    public static function authorizePath($url): string
    {
        // WHMCS 會先把 & 轉成 &amp;
        $url = is_string($url) ? html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
        $prefix = rtrim((string) parse_url(Settings::systemUrl(), PHP_URL_PATH), '/') . '/oauth/authorize.php?';
        if (!str_starts_with($url, $prefix) || strlen($url) > 2000) {
            return '';
        }
        parse_str(substr($url, strlen($prefix)), $given);
        $query = [];
        foreach (['client_id', 'response_type', 'scope', 'redirect_uri', 'state', 'nonce'] as $name) {
            if (isset($given[$name]) && is_string($given[$name]) && !preg_match('/[\x00-\x1f\x7f]/', $given[$name])) {
                $query[$name] = $given[$name];
            }
        }

        return isset($query['client_id'], $query['redirect_uri']) ? 'oauth/authorize.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '';
    }

    public static function isLogin(): bool
    {
        return ($_SESSION[self::SESSION]['client'] ?? null) === 0;
    }

    /** @return array{0: bool, 1: string} 是否成功與要顯示的訊息；登入成功時第二項是要前往的網址 */
    public static function finish(int $clientId, int $userId, array $query): array
    {
        $saved = $_SESSION[self::SESSION] ?? null;
        unset($_SESSION[self::SESSION]);
        $state = $query['dl_state'] ?? '';
        if (!is_array($saved) || !is_string($state) || !hash_equals($saved['state'], $state) || $saved['client'] !== $clientId || $saved['user'] !== $userId || $saved['expires'] < time()) {
            return [false, '連結已逾時，請重新操作一次。'];
        }
        if (!empty($query['dl_error'])) {
            return [false, $query['dl_error'] === 'access_denied' ? '你已取消授權。' : 'Discord 沒有完成授權，請再試一次。'];
        }
        $code = $query['dl_code'] ?? '';
        if (!is_string($code) || $code === '') {
            return [false, 'Discord 沒有完成授權，請再試一次。'];
        }

        [$status, $token] = Api::oauth('/oauth2/token', ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => Settings::redirectUri()]);
        $access = (string) ($token['access_token'] ?? '');
        if ($status !== 200 || $access === '') {
            Accounts::log("Discord 授權失敗，HTTP {$status}：" . preg_replace('/[^\w ]/', '', mb_substr((string) ($token['error'] ?? ''), 0, 60)));

            return [false, '目前無法完成授權，請稍後再試。如果持續發生，請開立客服單告訴我們。'];
        }
        try {
            [$status, $user] = Api::user('/users/@me', $access);
            if ($status !== 200 || !preg_match('/^\d{15,22}$/D', (string) ($user['id'] ?? '')) || !empty($user['bot'])) {
                return [false, '無法取得 Discord 帳號資料，請稍後再試。'];
            }
            if ($clientId === 0) {
                return self::login((string) $user['id'], (string) ($saved['return'] ?? ''));
            }
            if (!Accounts::link($clientId, $user, $userId)) {
                return [false, '這個 Discord 帳號已連結到其他客戶帳號。請先在該帳號取消連結，或開立客服單由我們協助。'];
            }
            $scopes = explode(' ', (string) ($token['scope'] ?? ''));
            if ($saved['join'] && in_array('guilds.join', $scopes, true)) {
                Api::bot('PUT', '/guilds/' . Settings::get('guild_id') . "/members/{$user['id']}", ['access_token' => $access]);
            }
        } finally {
            Api::oauth('/oauth2/token/revoke', ['token' => $access, 'token_type_hint' => 'access_token']);
        }
        // 立即給身分組，讓客戶回到頁面就能看到結果；失敗時由排程重試。
        Accounts::process(5);

        return [true, 'Discord 帳號已連結。'];
    }

    /** 只有已連結、仍是帳號擁有者，而且沒有使用兩步驟驗證的使用者可以登入。 */
    private static function login(string $discordId, string $return): array
    {
        $account = Accounts::owner($discordId);
        if (!$account) {
            return [false, '這個 Discord 還沒有連結客戶帳號。請先用 Email 登入，再到帳號選單的「連結 Discord」完成連結。'];
        }
        $row = Capsule::connection()->select('SELECT c.status, u.second_factor FROM tblclients c JOIN tblusers_clients uc ON uc.client_id = c.id AND uc.owner = 1 JOIN tblusers u ON u.id = uc.auth_user_id WHERE c.id = ? AND u.id = ?', [(int) $account->client_id, (int) $account->user_id])[0] ?? null;
        if (!$row || $row->status === 'Closed' || !$account->allow_login) {
            return [false, '這個帳號無法使用 Discord 登入，請改用 Email 和密碼。'];
        }
        if ((string) $row->second_factor !== '') {
            return [false, '你的帳號已開啟兩步驟驗證，請使用 Email 和密碼登入。'];
        }
        // 不指定 destination 時會進會員中心首頁。
        $who = ['client_id' => (int) $account->client_id, 'user_id' => (int) $account->user_id];
        $result = $return === '' ? [] : \localAPI('CreateSsoToken', $who + ['destination' => 'sso:custom_redirect', 'sso_redirect_path' => $return]);
        if (($result['result'] ?? '') !== 'success') {
            $result = \localAPI('CreateSsoToken', $who);
        }
        $url = (string) ($result['redirect_url'] ?? '');
        if (($result['result'] ?? '') !== 'success' || !str_starts_with($url, Settings::systemUrl())) {
            Accounts::log('Discord 登入失敗：' . mb_substr((string) ($result['message'] ?? '沒有取得登入網址'), 0, 150));

            return [false, '目前無法使用 Discord 登入，請改用 Email 和密碼。'];
        }
        Accounts::record('login', (int) $account->client_id, $discordId);

        return [true, $url];
    }
}
