<?php

namespace DiscordLink;

use WHMCS\Database\Capsule;

/** 後台頁面。 */
class Admin
{
    const TABS = ['clients' => ['fa-users', '已連結客戶'], 'roles' => ['fa-shield-alt', '身分組'], 'log' => ['fa-list', '活動紀錄'], 'settings' => ['fa-cog', '設定']];
    const TYPES = ['link' => '連結帳號', 'unlink' => '取消連結', 'role_add' => '給予身分組', 'role_remove' => '收回身分組', 'login' => 'Discord 登入', 'dm' => '私訊已送出', 'dm_fail' => '私訊無法送達'];
    const STYLE = '<style>
.dl{--dl:#5865f2;--line:#e3e8ee;--soft:#6b7785;font-size:14px;color:#1f2933}
.dl-tabs{display:flex;flex-wrap:wrap;gap:4px;border-bottom:1px solid var(--line);margin:0 0 20px}
.dl-tabs a{padding:10px 16px;color:var(--soft);border-bottom:2px solid transparent;margin-bottom:-1px;text-decoration:none}
.dl-tabs a.on{color:#1f2933;font-weight:600;border-color:var(--dl)}
.dl-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:14px;margin-bottom:14px}
.dl-box{background:#fff;border:1px solid var(--line);border-radius:8px;padding:18px 20px;margin-bottom:14px}
.dl-cards .dl-box{margin:0}.dl-num{font-size:26px;font-weight:700;line-height:1.2}.dl-soft{color:var(--soft);font-size:12px}
.dl-week{display:flex;gap:8px;align-items:flex-end;height:96px;margin-top:14px}
.dl-week div{flex:1;text-align:center;font-size:12px;color:var(--soft)}.dl-week i{display:block;max-width:48px;margin:2px auto 6px;background:var(--dl);border-radius:4px 4px 0 0}
.dl-sum b{font-size:18px;margin-right:4px}.dl-sum span{margin-right:22px;color:var(--soft);display:inline-block}
.dl-table{width:100%;border-collapse:collapse}.dl-table th{text-align:left;font-size:12px;color:var(--soft);padding:10px 12px;border-bottom:1px solid var(--line);white-space:nowrap}
.dl-table td{padding:10px 12px;border-bottom:1px solid var(--line);vertical-align:middle}.dl-table tr:last-child td{border-bottom:0}
.dl-who{display:flex;align-items:center;gap:10px}.dl-who img{width:36px;height:36px;border-radius:50%;background:#eceff3}
.dl-tag{display:inline-block;padding:2px 9px;border-radius:10px;font-size:12px;background:#eef1f4;color:#52606d;white-space:nowrap}.dl-tag.ok{background:#e3f6f0;color:#0f6b52}.dl-tag.bad{background:#fdecec;color:#a52a2a}
.dl-bar{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px}.dl-bar input[type=text]{flex:1;min-width:200px}.dl form.dl-in{display:inline}
.dl-field{display:grid;grid-template-columns:180px 1fr;gap:6px 16px;padding:12px 0;border-bottom:1px solid var(--line);align-items:center}.dl-field:last-child{border:0}
.dl-field .form-control{max-width:480px}.dl-field label{margin:0;font-weight:400}@media(max-width:700px){.dl-field{grid-template-columns:1fr}.dl-scroll{overflow-x:auto}}
</style>';

    public static function e($text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }

    public static function who(object $account): string
    {
        return '<div class="dl-who"><img src="' . self::e(Accounts::avatar($account)) . '" alt="" loading="lazy" referrerpolicy="no-referrer"><div><a href="https://discord.com/users/' . self::e($account->discord_id) . '" target="_blank" rel="noopener noreferrer"><strong>' . self::e(Accounts::name($account)) . '</strong></a><div class="dl-soft">' . self::e($account->discord_id) . '</div></div></div>';
    }

    /** 送出單一動作的按鈕。 */
    public static function button(string $do, int $client, string $label, string $class = 'btn-default', string $confirm = '', string $back = ''): string
    {
        return '<form class="dl-in" style="display:inline" method="post" action="addonmodules.php?module=discordlink"' . ($confirm !== '' ? ' onsubmit="return confirm(\'' . self::e($confirm) . '\')"' : '') . '>' . \generate_token()
            . "<input type=\"hidden\" name=\"do\" value=\"{$do}\"><input type=\"hidden\" name=\"client\" value=\"{$client}\"><input type=\"hidden\" name=\"back\" value=\"{$back}\"><button type=\"submit\" class=\"btn btn-sm {$class}\">{$label}</button></form>";
    }

    /** 客戶資料頁的卡片。 */
    public static function card(int $clientId): string
    {
        $account = Accounts::find($clientId);
        $body = '<span class="dl-soft">這位客戶還沒有連結 Discord。</span>';
        if ($account) {
            $body = self::who($account) . '<p style="margin:12px 0"><span class="dl-tag' . ($account->in_guild ? ' ok' : '') . '">' . ($account->in_guild ? '已加入伺服器' : '未加入伺服器') . '</span>' . ($account->error !== '' ? ' <span class="dl-tag bad">' . self::e($account->error) . '</span>' : '') . '</p>'
                . self::button('sync', $clientId, '<i class="fas fa-sync"></i> 重新同步', 'btn-default', '', 'client') . ' ' . self::button('unlink', $clientId, '<i class="fas fa-unlink"></i> 取消連結', 'btn-default text-danger', '確定要取消這位客戶的連結嗎？', 'client');
        }

        // 移到「客戶資料」區塊內；版面不同時留在頁面上方。
        return self::STYLE . '<div class="dl" id="dlCard"><div class="dl-box" style="margin:10px 0"><p style="margin:0 0 12px"><i class="fab fa-discord" style="color:#5865f2"></i> <strong>Discord 帳號</strong></p>' . $body . '</div></div>'
            . '<script>jQuery(function(){var b=document.querySelector(".clientssummarybox");if(b)b.appendChild(document.getElementById("dlCard"))});</script>';
    }

    public static function page(string $tab, array $alerts): void
    {
        $tab = isset(self::TABS[$tab]) ? $tab : (Settings::ready() ? 'clients' : 'settings');
        echo self::STYLE . '<div class="dl">';
        foreach ($alerts as [$ok, $text]) {
            echo '<div class="alert alert-' . ($ok ? 'success' : 'danger') . '">' . self::e($text) . '</div>';
        }
        echo '<nav class="dl-tabs">';
        foreach (self::TABS as $key => [$icon, $label]) {
            echo '<a href="addonmodules.php?module=discordlink&amp;tab=' . $key . '"' . ($key === $tab ? ' class="on" aria-current="page"' : '') . "><i class=\"fas {$icon}\"></i> {$label}</a>";
        }
        echo '</nav>';
        self::$tab();
        echo '</div>';
    }

    private static function clients(): void
    {
        $db = Capsule::connection();
        $count = fn ($sql, $bind = []) => (int) current((array) $db->select($sql, $bind)[0]);
        $linked = $count('SELECT COUNT(*) FROM ' . Accounts::TABLE);
        $active = $count("SELECT COUNT(*) FROM tblclients WHERE status = 'Active'");
        $both = $count('SELECT COUNT(*) FROM ' . Accounts::TABLE . " a JOIN tblclients c ON c.id = a.client_id WHERE c.status = 'Active'");
        $joined = $count('SELECT COUNT(*) FROM ' . Accounts::TABLE . ' WHERE in_guild = 1');
        echo '<div class="dl-cards">';
        foreach ([[$linked, '已連結 Discord'], [$active, '使用中的客戶'], [($active ? round($both / $active * 100) : 0) . '%', '使用中客戶的連結比例'], [$joined, '已加入伺服器']] as [$number, $label]) {
            echo "<div class=\"dl-box\"><div class=\"dl-num\">{$number}</div><div class=\"dl-soft\">{$label}</div></div>";
        }
        echo '</div>';

        $days = $types = [];
        for ($i = 6; $i >= 0; $i--) {
            $days[date('m/d', strtotime("-{$i} days"))] = 0;
        }
        foreach ($db->select('SELECT created, type FROM ' . Accounts::LOG . ' WHERE created >= ?', [strtotime('today -6 days')]) as $row) {
            $day = date('m/d', (int) $row->created);
            $days[$day] = ($days[$day] ?? 0) + 1;
            $types[$row->type] = ($types[$row->type] ?? 0) + 1;
        }
        echo '<div class="dl-box"><p><strong>最近 7 天的活動</strong></p><div class="dl-sum">';
        foreach (['link' => '新連結', 'login' => 'Discord 登入', 'role_add' => '給予身分組', 'role_remove' => '收回身分組', 'dm' => '私訊'] as $type => $label) {
            echo '<span><b style="color:#1f2933">' . ($types[$type] ?? 0) . "</b>{$label}</span>";
        }
        echo '</div><div class="dl-week">';
        $max = max(1, ...array_values($days));
        foreach ($days as $day => $total) {
            echo "<div>{$total}<i style=\"height:" . max(2, (int) round($total / $max * 52)) . "px\"></i>{$day}</div>";
        }
        echo '</div></div>';

        $search = trim((string) ($_GET['q'] ?? ''));
        $sql = 'SELECT a.*, c.firstname, c.lastname, c.email FROM ' . Accounts::TABLE . ' a LEFT JOIN tblclients c ON c.id = a.client_id';
        $like = '%' . addcslashes($search, '%_\\') . '%';
        $rows = $search === '' ? $db->select($sql . ' ORDER BY a.linked_at DESC LIMIT 100')
            : $db->select($sql . ' WHERE a.client_id = ? OR a.discord_id = ? OR a.username LIKE ? OR a.display_name LIKE ? OR c.email LIKE ? ORDER BY a.linked_at DESC LIMIT 100', [(int) ltrim($search, '#'), $search, $like, $like, $like]);
        echo '<div class="dl-bar"><form method="get" action="addonmodules.php" class="dl-bar" style="flex:1;margin:0"><input type="hidden" name="module" value="discordlink"><input type="hidden" name="tab" value="clients"><input type="text" name="q" value="' . self::e($search) . '" class="form-control" placeholder="搜尋 Discord ID、名稱、客戶編號或 Email"><button type="submit" class="btn btn-primary">搜尋</button></form>'
            . self::button('sync_all', 0, '<i class="fas fa-sync"></i> 全部重新同步', 'btn-default') . '</div>';
        echo '<div class="dl-box dl-scroll" style="padding:0"><table class="dl-table"><tr><th>Discord</th><th>客戶</th><th>伺服器</th><th>私訊通知</th><th>連結時間</th><th>狀態</th><th></th></tr>';
        foreach ($rows as $row) {
            $id = (int) $row->client_id;
            $dm = !$row->dm ? ['', '關閉'] : ($row->dm_blocked ? [' bad', '無法送達'] : [' ok', '開啟']);
            echo '<tr><td>' . self::who($row) . "</td><td><a href=\"clientssummary.php?userid={$id}\">" . self::e(trim("{$row->firstname} {$row->lastname}") ?: "#{$id}") . '</a><div class="dl-soft">#' . $id . '　' . self::e($row->email) . '</div></td>'
                . '<td><span class="dl-tag' . ($row->in_guild ? ' ok">已加入' : '">未加入') . "</span></td><td><span class=\"dl-tag{$dm[0]}\">{$dm[1]}</span></td><td>" . date('Y-m-d H:i', (int) $row->linked_at) . '</td>'
                . '<td>' . ($row->error !== '' ? '<span class="dl-tag bad">' . self::e($row->error) . '</span>' : ($row->synced_at ? '正常' : '等待同步')) . '</td><td style="white-space:nowrap">'
                . self::button('sync', $id, '重新同步') . ' ' . self::button('unlink', $id, '取消連結', 'btn-default text-danger', '確定要取消這位客戶的連結嗎？') . '</td></tr>';
        }
        echo ($rows ? '' : '<tr><td colspan="7" class="dl-soft">' . ($search === '' ? '還沒有客戶連結 Discord。' : '找不到符合的客戶。') . '</td></tr>') . '</table></div>';
    }

    private static function roles(): void
    {
        if (!Settings::hasBot()) {
            echo '<div class="alert alert-info">先到「設定」填好機器人 Token 與伺服器 ID，就能選擇身分組。</div>';

            return;
        }
        $guild = Guild::inspect();
        foreach ($guild['errors'] as $error) {
            echo '<div class="alert alert-warning">' . self::e($error) . '</div>';
        }
        if (!$guild['roles']) {
            return;
        }
        $select = static function (string $name, string $current) use ($guild): string {
            $html = '<select name="' . self::e($name) . '" class="form-control"><option value="">不給身分組</option>';
            foreach ($guild['roles'] as $id => $role) {
                $html .= '<option value="' . self::e($id) . '"' . ((string) $id === $current ? ' selected' : '') . ($role['reason'] !== '' ? ' disabled' : '') . '>' . self::e($role['name'] . ($role['reason'] !== '' ? "（{$role['reason']}）" : '')) . '</option>';
            }

            return $html . '</select>' . ($current !== '' && !isset($guild['roles'][$current]) ? ' <span class="text-danger">原本的身分組已不存在，請重新選擇</span>' : '');
        };
        echo '<form method="post" action="addonmodules.php?module=discordlink&amp;tab=roles">' . \generate_token() . '<input type="hidden" name="do" value="roles"><div class="dl-box"><p>伺服器：<strong>' . self::e($guild['name']) . '</strong>　機器人：<strong>' . self::e($guild['bot']) . '</strong></p>'
            . '<div class="dl-field"><label>所有已連結的客戶</label><div>' . $select('customer_role', Settings::get('customer_role')) . '</div></div>';
        $map = Settings::groupRoles();
        foreach (Capsule::connection()->select('SELECT id, name FROM tblproductgroups ORDER BY `order`, id') as $group) {
            echo '<div class="dl-field"><label>' . self::e($group->name) . '</label><div>' . $select("group_role[{$group->id}]", (string) ($map[$group->id] ?? '')) . '</div></div>';
        }
        echo '</div><p class="dl-soft">客戶有使用中的服務時給予對應的身分組，服務暫停或終止後收回，恢復後自動加回。只會收回由這裡給的，不影響手動給的身分組。</p><button type="submit" class="btn btn-primary">儲存身分組</button></form>';
    }

    private static function log(): void
    {
        $type = isset(self::TYPES[$_GET['type'] ?? '']) ? $_GET['type'] : '';
        $names = (array) json_decode(Settings::get('role_names'), true);
        echo '<form method="get" action="addonmodules.php" class="dl-bar"><input type="hidden" name="module" value="discordlink"><input type="hidden" name="tab" value="log"><select name="type" class="form-control" style="width:auto" onchange="this.form.submit()"><option value="">全部類型</option>';
        foreach (self::TYPES as $key => $label) {
            echo "<option value=\"{$key}\"" . ($key === $type ? ' selected' : '') . ">{$label}</option>";
        }
        echo '</select></form><div class="dl-box dl-scroll" style="padding:0"><table class="dl-table"><tr><th>時間</th><th>類型</th><th>客戶</th><th>Discord ID</th><th>內容</th></tr>';
        $rows = Capsule::connection()->select('SELECT * FROM ' . Accounts::LOG . ($type === '' ? '' : ' WHERE type = ?') . ' ORDER BY id DESC LIMIT 200', $type === '' ? [] : [$type]);
        foreach ($rows as $row) {
            $detail = str_starts_with($row->type, 'role_') ? ($names[$row->detail] ?? $row->detail) : $row->detail;
            echo '<tr><td style="white-space:nowrap">' . date('Y-m-d H:i:s', (int) $row->created) . '</td><td>' . self::e(self::TYPES[$row->type] ?? $row->type) . '</td><td>' . ($row->client_id ? '<a href="clientssummary.php?userid=' . (int) $row->client_id . '">#' . (int) $row->client_id . '</a>' : '-') . '</td><td>' . self::e($row->discord_id) . '</td><td>' . self::e($detail) . '</td></tr>';
        }
        echo ($rows ? '' : '<tr><td colspan="5" class="dl-soft">還沒有紀錄。</td></tr>') . '</table></div><p class="dl-soft">顯示最近 200 筆，紀錄保留 90 天。</p>';
    }

    private static function settings(): void
    {
        $field = fn ($label, $html, $hint = '') => "<div class=\"dl-field\"><label>{$label}</label><div>{$html}" . ($hint !== '' ? "<div class=\"dl-soft\">{$hint}</div>" : '') . '</div></div>';
        $text = fn ($name) => "<input type=\"text\" name=\"{$name}\" value=\"" . self::e(Settings::get($name)) . '" class="form-control">';
        $secret = fn ($name) => "<input type=\"password\" autocomplete=\"new-password\" name=\"{$name}\" class=\"form-control\" placeholder=\"" . (Settings::get($name) !== '' ? '已設定，要更換時再填' : '尚未設定') . '">';
        $check = fn ($name, $label) => "<label><input type=\"checkbox\" name=\"{$name}\" value=\"1\"" . (Settings::enabled($name) ? ' checked' : '') . "> {$label}</label>";
        echo '<form method="post" action="addonmodules.php?module=discordlink&amp;tab=settings" autocomplete="off">' . \generate_token() . '<input type="hidden" name="do" value="save"><div class="dl-box">'
            . $field('Redirect URI', '<code>' . self::e(Settings::redirectUri()) . '</code>', '加到應用程式的 OAuth2 → Redirects')
            . $field('應用程式 ID', $text('client_id'), 'General Information 的 Application ID')
            . $field('Client Secret', $secret('client_secret'), 'OAuth2 頁面')
            . $field('機器人 Token', $secret('bot_token'), 'Bot 頁面')
            . $field('伺服器 ID', $text('guild_id'), '在伺服器名稱按右鍵 → 複製伺服器 ID')
            . $field('伺服器邀請連結', $text('invite_url'), '選填，顯示給還沒加入的客戶')
            . $field('Discord 登入', $check('login_enabled', '在登入頁顯示「使用 Discord 登入」'), '只有已連結的客戶能使用。開啟兩步驟驗證的帳號仍須用 Email 和密碼登入。')
            . $field('私訊通知', $check('dm_enabled', '讓客戶選擇用 Discord 私訊接收信件通知'), '預設不傳，由客戶自行開啟。只傳信件主旨，不傳內文。')
            . '</div><button type="submit" class="btn btn-primary">儲存設定</button>';
        if (Settings::get('client_id') !== '') {
            $query = ['client_id' => Settings::get('client_id'), 'scope' => 'bot', 'permissions' => (string) (Guild::MANAGE_ROLES | Guild::CREATE_INVITE)];
            if (Settings::get('guild_id') !== '') {
                $query += ['guild_id' => Settings::get('guild_id'), 'disable_guild_select' => 'true'];
            }
            echo ' <a class="btn btn-default" target="_blank" rel="noopener noreferrer" href="' . self::e('https://discord.com/oauth2/authorize?' . http_build_query($query)) . '">邀請機器人到伺服器</a>';
        }
        echo '</form>';
    }
}
