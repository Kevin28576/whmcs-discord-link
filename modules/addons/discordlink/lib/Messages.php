<?php

namespace DiscordLink;

use WHMCS\Database\Capsule;

/** 以私訊提醒客戶有新信件。只傳主旨，內文可能有密碼，不會傳到 Discord。 */
class Messages
{
    const TABLE = 'mod_discordlink_messages';
    const EXPIRES = 86400;

    public static function queue($clientId, $subject): void
    {
        $subject = Accounts::plain(html_entity_decode(strip_tags((string) $subject), ENT_QUOTES, 'UTF-8'));
        if ($subject === '' || !Settings::hasBot() || !Settings::enabled('dm_enabled')) {
            return;
        }
        $account = Accounts::find($clientId);
        if ($account && $account->dm && $account->in_guild) {
            Capsule::connection()->insert('INSERT INTO ' . self::TABLE . ' (client_id, subject, created, attempts, next_attempt) VALUES (?, ?, ?, 0, 0)', [(int) $clientId, mb_substr($subject, 0, 200), time()]);
            Accounts::schedule();
        }
    }

    public static function process(int $limit): void
    {
        $db = Capsule::connection();
        $db->delete('DELETE FROM ' . self::TABLE . ' WHERE created < ?', [time() - self::EXPIRES]);
        if (!Settings::enabled('dm_enabled')) {
            return;
        }
        foreach ($db->select('SELECT m.id, m.subject, m.attempts, a.client_id, a.discord_id FROM ' . self::TABLE . ' m JOIN ' . Accounts::TABLE . ' a ON a.client_id = m.client_id AND a.dm = 1 WHERE m.next_attempt <= ? ORDER BY m.id LIMIT ' . $limit, [time()]) as $message) {
            [$status, $body] = self::send($message->discord_id, $message->subject);
            if ($status === 0 || $status === 429 || $status >= 500) {
                $wait = $status === 429 ? max(1, (int) ceil((float) ($body['retry_after'] ?? 60))) : 300 * ((int) $message->attempts + 1);
                $db->update('UPDATE ' . self::TABLE . ' SET attempts = attempts + 1, next_attempt = ? WHERE id = ?', [time() + min(3600, $wait), $message->id]);

                return;
            }
            $ok = $status === 200;
            $db->delete('DELETE FROM ' . self::TABLE . ' WHERE id = ?', [$message->id]);
            $db->update('UPDATE ' . Accounts::TABLE . ' SET dm_blocked = ? WHERE client_id = ?', [$ok ? 0 : 1, $message->client_id]);
            Accounts::record($ok ? 'dm' : 'dm_fail', (int) $message->client_id, $message->discord_id, $message->subject);
        }
    }

    /** 客服單信件的主旨要保留 [Ticket ID: …] 供 WHMCS 辨識回信，私訊則改成中文並連到客服單列表。 */
    public static function present(string $subject): array
    {
        if (preg_match('/^(.*?)\[Ticket ID: ([\w-]+)\]\s*(.*)$/uD', $subject, $m)) {
            $title = trim(trim($m[1]) . ' ' . $m[3]);

            return ["客服單 #{$m[2]}" . ($title === '' ? '' : "：{$title}"), 'supporttickets.php'];
        }

        return [$subject, 'clientarea.php?action=emails'];
    }

    private static function send(string $discordId, string $subject): array
    {
        [$title, $page] = self::present($subject);
        [$status, $channel] = Api::bot('POST', '/users/@me/channels', ['recipient_id' => $discordId]);
        if ($status !== 200) {
            return [$status, $channel];
        }

        return Api::bot('POST', "/channels/{$channel['id']}/messages", [
            'embeds' => [[
                'title' => preg_replace('/([\\\\*_~`|>\[\]])/', '\\\\$1', $title),
                'url' => Settings::systemUrl() . $page,
                'description' => '完整內容已寄至你的信箱，亦可點選標題前往客戶中心查看。',
                'color' => 0x2FAFDF,
                'footer' => ['text' => Settings::whmcs('CompanyName') . '　若不想收到通知，可在客戶中心的「連結 Discord」關閉'],
            ]],
            'allowed_mentions' => ['parse' => []],
        ]);
    }
}
