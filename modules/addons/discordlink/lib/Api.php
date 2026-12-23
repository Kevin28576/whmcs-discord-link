<?php

namespace DiscordLink;

/** 呼叫 Discord API。回傳 [HTTP 狀態碼, 內容]，連線失敗時狀態碼為 0。 */
class Api
{
    const BASE = 'https://discord.com/api/v10';

    /** @var callable|null 測試用，取代實際連線。 */
    public static $transport = null;

    public static function bot(string $method, string $path, ?array $body = null): array
    {
        return self::call($method, $path, ['Authorization: Bot ' . Settings::secret('bot_token')], $body === null ? null : json_encode((object) $body), 'application/json');
    }

    public static function user(string $path, string $token): array
    {
        return self::call('GET', $path, ["Authorization: Bearer {$token}"]);
    }

    public static function oauth(string $path, array $form): array
    {
        $basic = base64_encode(Settings::get('client_id') . ':' . Settings::secret('client_secret'));

        return self::call('POST', $path, ["Authorization: Basic {$basic}"], http_build_query($form), 'application/x-www-form-urlencoded');
    }

    private static function call(string $method, string $path, array $headers, ?string $body = null, string $type = ''): array
    {
        if (self::$transport) {
            return (self::$transport)($method, $path, $headers, $body);
        }
        $headers[] = 'User-Agent: DiscordBot (https://www.whmcs.com, 1.0)';
        $headers[] = 'X-Audit-Log-Reason: WHMCS';
        // PUT 沒有內容時也要有 Content-Length。
        if ($body !== null || $method !== 'GET') {
            $headers[] = 'Content-Type: ' . ($type ?: 'application/json');
        }
        $curl = curl_init(self::BASE . $path);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        if ($body !== null || $method !== 'GET') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, (string) $body);
        }
        $response = curl_exec($curl);

        return [$response === false ? 0 : (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), json_decode((string) $response, true) ?: []];
    }
}
