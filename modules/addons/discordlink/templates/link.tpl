{if $dlMessage}
    <div class="alert alert-{if $dlMessage.ok}success{else}danger{/if}" role="status">{$dlMessage.text|escape}</div>
{/if}

<div class="card">
    <div class="card-body p-4">
        {if $dlAccount}
            <h3 class="card-title h5 mb-3">已連結的 Discord 帳號</h3>
            <div class="d-flex align-items-center mb-4">
                <img src="{$dlAccount.avatar|escape}" alt="" width="72" height="72" class="rounded-circle mr-3" referrerpolicy="no-referrer">
                <div>
                    <strong class="d-block">{$dlAccount.name|escape}</strong>
                    <span class="text-muted d-block">ID：{$dlAccount.id|escape}</span>
                    <span class="text-muted d-block">連結時間：{$dlAccount.linked|escape}</span>
                </div>
            </div>

            {if $dlGuild && $dlAccount.checked}
                {if $dlAccount.inGuild}
                    <p class="mb-4">你已加入我們的 Discord 伺服器，身分組會依你的服務自動更新。</p>
                {else}
                    <p class="mb-4">你還沒加入我們的 Discord 伺服器。加入後按「更新狀態」，就會取得對應的身分組。</p>
                {/if}
            {/if}

            {if $dlBlocked == '' && ($dlDm || $dlLogin)}
                <form method="post" action="{$dlUrl|escape}" class="border-top border-bottom py-3 mb-4">
                    {$dlToken}
                    <input type="hidden" name="do" value="preferences">
                    {if $dlLogin}
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="login" value="1" id="dlLogin"{if $dlAccount.login} checked{/if}>
                            <label class="form-check-label" for="dlLogin">允許使用這個 Discord 帳號登入會員中心</label>
                        </div>
                    {elseif $dlAccount.login}
                        <input type="hidden" name="login" value="1">
                    {/if}
                    {if $dlDm}
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="dm" value="1" id="dlDm"{if $dlAccount.dm} checked{/if}>
                            <label class="form-check-label" for="dlDm">有新信件時，用 Discord 私訊通知我</label>
                            <small class="text-muted d-block">私訊只會顯示信件主旨，完整內容仍寄到你的信箱。需要先加入我們的 Discord 伺服器。</small>
                            {if $dlAccount.dmBlocked}<small class="text-danger d-block">上次的私訊無法送達，請在 Discord 允許來自伺服器成員的私訊，再重新儲存。</small>{/if}
                        </div>
                    {elseif $dlAccount.dm}
                        <input type="hidden" name="dm" value="1">
                    {/if}
                    <button type="submit" class="btn btn-primary btn-sm mt-2">儲存</button>
                </form>
            {/if}

            {if $dlBlocked == ''}
                {if $dlGuild && $dlAccount.checked && !$dlAccount.inGuild && $dlInvite}
                    <span class="d-inline-block mb-2"><a href="{$dlInvite|escape}" class="btn btn-primary" target="_blank" rel="noopener noreferrer">加入 Discord 伺服器</a></span>
                {/if}
                {if $dlGuild}
                    <form method="post" action="{$dlUrl|escape}" class="d-inline-block mb-2">
                        {$dlToken}
                        <input type="hidden" name="do" value="sync">
                        <button type="submit" class="btn btn-default">更新狀態</button>
                    </form>
                {/if}
                <form method="post" action="{$dlUrl|escape}" class="d-inline-block mb-2">
                    {$dlToken}
                    <input type="hidden" name="do" value="connect">
                    <button type="submit" class="btn btn-default">改連其他帳號</button>
                </form>
                <form method="post" action="{$dlUrl|escape}" class="d-inline-block mb-2" onsubmit="return confirm('確定要取消連結嗎？透過連結取得的身分組會一併收回。')">
                    {$dlToken}
                    <input type="hidden" name="do" value="disconnect">
                    <button type="submit" class="btn btn-default">取消連結</button>
                </form>
            {/if}
        {elseif !$dlReady}
            <p class="mb-0">Discord 帳號連結目前未開放。</p>
        {else}
            <h3 class="card-title h5 mb-3">連結你的 Discord 帳號</h3>
            <p>連結後，客服能在 Discord 上確認你的客戶身分{if $dlGuild}，你也會在我們的伺服器取得對應的身分組{/if}{if $dlLogin}，之後也能用 Discord 登入會員中心{/if}。</p>
            <p class="text-muted">我們只會取得你的 Discord ID、名稱與頭像，不會取得 Email、好友名單或訊息。你可以隨時回到這裡取消連結。</p>

            {if $dlBlocked == ''}
                <form method="post" action="{$dlUrl|escape}" class="mt-4">
                    {$dlToken}
                    <input type="hidden" name="do" value="connect">
                    {if $dlGuild}
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="join" value="1" id="dlJoin" checked>
                            <label class="form-check-label" for="dlJoin">同時加入我們的 Discord 伺服器</label>
                        </div>
                    {/if}
                    <button type="submit" class="btn text-white" style="background:#5865f2"><i class="fab fa-discord"></i> 連結 Discord 帳號</button>
                </form>
            {/if}
        {/if}

        {if $dlBlocked == 'admin'}
            <p class="text-muted mt-3 mb-0">你目前以管理員身分檢視，無法連結或取消連結。</p>
        {elseif $dlBlocked == 'owner'}
            <p class="text-muted mt-3 mb-0">只有帳號擁有者可以連結或取消連結。</p>
        {/if}
    </div>
</div>
