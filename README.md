# Discord 帳號連結（WHMCS 附加模組）

客戶在會員中心連結自己的 Discord 帳號，並依服務狀態自動取得或收回伺服器身分組，也可以用 Discord 登入會員中心。

> **測試狀態：** 連結帳號、用 Discord 登入（包含從 OpenID Connect 授權頁登入）、私訊通知、取消連結，以及「已驗證用戶」身分組的給予與收回，都已在正式的 WHMCS 與 Discord 伺服器上確認。依服務狀態給予的身分組以模擬環境測試，尚未用真實訂單確認。

## 功能

- 會員中心：右上角帳號選單 →「連結 Discord」，到 Discord 官方頁面授權，不必自己找 ID，可隨時取消連結。
- 一個 Discord 帳號只能連結一位客戶。只有帳號擁有者能連結；管理員以客戶身分檢視時不能操作。
- 身分組：可設定「所有已連結的客戶」以及各商品群組的身分組。有使用中的服務時給予；服務暫停或終止、取消連結、帳號關閉或刪除時收回，恢復後自動加回。
- 只收回由模組給的身分組，不影響手動給的。具有管理權限或位置高於機器人的身分組不能選。
- 會員中心首頁：左側顯示已連結的 Discord，或連結按鈕。
- Discord 登入：登入頁顯示「使用 Discord 登入」。只有已連結的帳號擁有者能使用，客戶可自行關閉。WHMCS 的一次性登入會略過兩步驟驗證，因此已開啟兩步驟驗證的帳號不能使用。
- 從 OpenID Connect 授權頁登入：登入表單多帶一個 `return` 欄位（本站的 `/oauth/authorize.php` 與參數），成功或失敗都會回到授權頁。失敗原因存在 `$_SESSION['discordlink_login']`，由佈景顯示。
- 私訊通知：由客戶自行開啟，有新信件時傳送主旨，不傳內文。超過 24 小時仍送不出去就放棄。
- 後台：客戶資料頁顯示頭像、重新同步與取消連結；模組頁有統計、身分組、活動紀錄與設定；右上角搜尋可用 Discord ID 或名稱找到客戶。
- 搭配 [Discord 員工通知](https://github.com/Kevin28576/whmcs-discord-notify) 時，通知會多一欄 Discord，並新增連結與取消連結兩項通知。

## 需求

- WHMCS 9.1、PHP 8.4（開發與測試使用的版本，其他版本未測試）
- 介面為繁體中文，樣式依 WHMCS 的 Nexus 佈景設計。登入按鈕與會員中心區塊在其他佈景可能需要調整
- 網站使用 HTTPS，主機可以連到 `discord.com`

## 安裝

1. 下載本專案，將 `modules` 與 `oauth2` 兩個資料夾上傳到 WHMCS 的根目錄。
2. 後台「System Settings → Addon Modules」啟用「Discord 帳號連結」，並勾選可以使用的管理員角色。

`oauth2/discord/.htaccess` 適用 Apache 與 LiteSpeed。使用 nginx 時，請在網站設定加入：

```nginx
rewrite ^/oauth2/discord/callback$ /oauth2/discord/callback.php last;
```

## 設定

1. 到 https://discord.com/developers/applications 建立應用程式。
2. OAuth2 → Redirects 加入設定頁顯示的 Redirect URI，按 Save Changes。
3. 將 Application ID、Client Secret、Bot 頁面的 Token、伺服器 ID 填到「Addons → Discord 帳號連結」並儲存。
4. 按「邀請機器人到伺服器」。
5. 在 Discord「伺服器設定 → 身分組」把機器人的身分組拖到客戶身分組上方。
6. 回到模組的「身分組」分頁選擇並儲存。

> Client Secret 與機器人 Token 只填在 WHMCS 後台，不要放進截圖或 Issue。

機器人不需要開啟任何 Privileged Gateway Intents，也不需要另外執行程式。

## 資料與安全

- 只保存 Discord ID、使用者名稱、顯示名稱與頭像代碼。活動紀錄保留 90 天，包含私訊的信件主旨。不要求 Email 權限。授權權杖用完立即撤銷，不保存。
- Client Secret 與機器人 Token 加密後存入資料庫，設定頁不會顯示。
- 服務變動後立即同步；失敗時由 WHMCS 排程重試，另外每天檢查一次。
- 停用模組時保留設定與連結紀錄，已給的身分組不會變動。

## 更新

覆蓋檔案後，開啟一次「System Settings → Addon Modules」，WHMCS 會自動更新資料表。原本的設定與連結都會保留。

## 測試

`php tests/run.php`，以模擬的 Discord 執行，不會連到外部。需要 pdo_sqlite、mbstring、curl。

WHMCS 與 Discord 為各自擁有者的商標，本專案與其沒有隸屬關係。

## 授權

採用 [MIT 授權](LICENSE)，可以自由使用、修改與散布，請保留原作者的著作權聲明。
