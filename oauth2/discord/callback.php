<?php

// Discord 授權完成後會回到這裡，只負責把結果轉給會員中心頁面處理。
$query = ['m' => 'discordlink'];
foreach (['code', 'state', 'error'] as $name) {
    $value = $_GET[$name] ?? '';
    if (is_string($value) && preg_match('/^[\w.\-]{1,200}$/D', $value)) {
        $query["dl_{$name}"] = $value;
    }
}
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('Location: ../../index.php?' . http_build_query($query), true, 302);
