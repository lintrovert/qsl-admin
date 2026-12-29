<?php
declare(strict_types=1);

// 只保存站点根地址。分享链接、启动入口不携带当前页面的查询参数或会话。
function normalizeSiteUrl(string $scheme,string $address): string
{
    $address=trim($address);
    if ($address==='') return '';
    $error='请输入有效的 IP 或域名，可带端口和部署目录，不能包含账号、密码、查询参数或片段。';
    if (!in_array($scheme,['http','https'],true) || strlen($address)>1024 || preg_match('~[\x00-\x20\x7f\\\\?#@]~',$address)) {
        throw new DomainException($error);
    }
    if (preg_match('~^https?://~i',$address)) {
        if (!str_starts_with(strtolower($address),$scheme.'://')) throw new DomainException('所选协议与输入的网址不一致。');
        $address=substr($address,strlen($scheme)+3);
    }
    if (filter_var($address,FILTER_VALIDATE_IP,FILTER_FLAG_IPV6)) $address='['.$address.']';
    $authority=explode('/',$address,2)[0];
    if (!preg_match('/^(?:\[[a-f0-9:.]+\]|[^:]+)(?::[0-9]{1,5})?$/iD',$authority)) throw new DomainException($error);
    $url=parse_url($scheme.'://'.$address);
    $host=strtolower($url['host']??'');
    $port=$url['port']??null;
    if ($host==='' || ($port!==null && ($port<1 || $port>65535))) {
        throw new DomainException($error);
    }
    if (str_starts_with($host,'[') && str_ends_with($host,']')) {
        $ip=substr($host,1,-1);
        if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV6)) throw new DomainException($error);
        $host='['.inet_ntop(inet_pton($ip)).']';
    } elseif (!filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)) {
        if (function_exists('idn_to_ascii')) $host=idn_to_ascii($host,IDNA_DEFAULT,INTL_IDNA_VARIANT_UTS46)?:'';
        if (!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) || preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]+)\.?$/iD',$host)) {
            throw new DomainException($error);
        }
    }
    $parts=[];
    foreach (explode('/',$url['path']??'') as $segment) {
        if ($segment==='') continue;
        $part=rawurldecode($segment);
        if ($part==='.' || $part==='..' || !preg_match('/^[\pL\pN\pM _~.-]+$/uD',$part)) throw new DomainException($error);
        $parts[]=rawurlencode($part);
    }
    if (end($parts)==='index.php') array_pop($parts);
    $defaultPort=$scheme==='https'?443:80;
    $base=$scheme.'://'.$host.($port && $port!==$defaultPort?':'.$port:'').'/'.($parts?implode('/',$parts).'/':'');
    if (strlen($base)>1024) throw new DomainException('站点地址过长。');
    return $base;
}

function siteUrl(PDO $db): string
{
    return one($db,"SELECT value FROM settings WHERE name='site_url'")['value']??'';
}

function saveSiteUrl(PDO $db,array $d): void
{
    atomic($db,static function () use($db,$d) {
        if (siteTlsState($db)['locked']) throw new DomainException('内置 SSL 已锁定站点地址，请先关闭内置 SSL。');
        $base=normalizeSiteUrl(field($d,'scheme',5,true),field($d,'address',1024));
        query($db,"INSERT INTO settings(name,value) VALUES('site_url',?) ON CONFLICT(name) DO UPDATE SET value=excluded.value",[$base]);
    });
    $_SESSION['site_notice']='站点地址已保存。';
}

// 留空时用相对链接，浏览器会保留实际的 Host、端口、协议和反向代理路径。
function homeScreenBase(PDO $db): string
{
    $tls=siteTlsState($db);
    return $tls['ready']?$tls['url']:siteUrl($db);
}

function launchFromHomeScreen(PDO $db,string $method): never
{
    if (!in_array($method,['GET','HEAD'],true)) {
        http_response_code(405);header('Allow: GET, HEAD');exit;
    }
    header('Location: '.homeScreenBase($db).'index.php',true,303);
    exit;
}

function homeShareIcon(): string
{
    return '<svg aria-hidden="true" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M8 6l4-4 4 4M12 2v13M7 10H4v11h16V10h-3"/></svg>';
}

function homeAddressPanel(string $base): void
{
    $target=$base.url('install');
    echo '<section class="panel stack home-address"><div class="panel-head"><h2>手机安装地址</h2><p>'
        .($base===''?'跟随当前访问地址':'使用后台设置的站点地址').'</p></div>'
        .'<a class="mono home-url" data-install-url href="'.h($target).'">'.h($target).'</a>'
        .'<div class="home-qr" data-home-qr hidden></div>'
        .'<p class="notice warn" data-loopback hidden>这是本机地址。iPhone 无法通过这个地址访问电脑，请改用手机能访问的域名或局域网 IP。</p>'
        .'<p class="notice" data-different-site hidden>当前访问地址与安装地址不同。请先在 Safari 中打开上方安装地址，再添加到主屏幕。</p>'
        .'<div class="actions"><button type="button" class="secondary" data-copy-address hidden>复制安装链接</button><small role="status" data-copy-result></small></div></section>';
}

function siteSettingsPage(PDO $db,array $d): void
{
    $tls=siteTlsState($db);
    $original=siteUrl($db);
    $base=$tls['ready']?$tls['url']:$original;
    $locked=$tls['locked'];
    $scheme=parse_url($base,PHP_URL_SCHEME)?:(requestIsHttps()?'https':'http');
    $address=preg_replace('~^https?://~','',$base);
    if (!$locked && ($d['action']??'')==='site-save') {
        if (is_string($d['address']??null)) $address=$d['address'];
        if (is_string($d['scheme']??null)) $scheme=$d['scheme'];
    }
    titleBlock('站点设置','设置手机安装和从主屏幕启动时使用的地址。',linkTo('install','安装指引').linkTo('accounts','账号管理'));
    if (isset($_SESSION['site_notice'])) {
        notice($_SESSION['site_notice'],'success');unset($_SESSION['site_notice']);
    }
    $disabled=$locked?' disabled':'';
    echo '<div class="split"><div class="stack">';
    panel('访问地址','填写后只使用保存的地址。留空时跟随浏览器实际访问的协议、域名、端口和目录。');
    echo formStart('site-save','site-settings',[],[],'stack site-address-form')
        .'<div class="site-url-row">'.choices('scheme','协议',['http'=>'http://','https'=>'https://'],$scheme,$disabled)
        .input('address','域名或 IP，可带端口和子目录',$address,'inputmode="url" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="1024" placeholder="域名或 IP[:端口][/目录/]"'.$disabled).'</div>'
        .'<p class="notice" data-address-mode>'.h($tls['ready']?'内置 SSL 已生效，协议和地址已锁定。':($base===''?'当前跟随访问地址。':($scheme==='https'?'外部 SSL · HTTPS 由 Nginx 或其他服务器提供。':'当前使用 HTTP。'))).'</p>';
    if ($locked) {
        echo '<p>请先关闭内置 SSL 再修改。关闭后恢复'.($original!==''?'原地址 '.h($original):'跟随访问地址').'。</p>';
    } else {
        echo '<div class="actions">'.btn('保存地址').'<button type="button" class="secondary" data-use-current hidden>使用当前地址</button>'
            .'<button type="button" class="plain" data-auto-address hidden>留空跟随访问</button></div>';
    }
    echo '</form><p><small>安装地址会出现在公开安装页。修改这里不会更改域名解析、监听地址或防火墙。</small></p></section>';
    siteTlsPanel($original,$tls);
    echo '</div><aside class="stack">';
    panel('当前访问环境','只用于核对和填写，不会覆盖已保存地址。');
    echo '<dl class="site-info"><dt>Host</dt><dd data-location="host">'.h($_SERVER['HTTP_HOST']??'').'</dd>'
        .'<dt>协议</dt><dd data-location="protocol">'.(requestIsHttps()?'https:':'http:').'</dd>'
        .'<dt>域名 / IP</dt><dd data-location="hostname"></dd><dt>端口</dt><dd data-location="port"></dd>'
        .'<dt>部署目录</dt><dd data-location="pathname"></dd></dl></section>';
    homeAddressPanel($base);
    echo '</aside></div>';
}

function homeInstallPage(PDO $db,array $user): void
{
    $admin=($user['role']??'')==='admin';
    titleBlock('添加到主屏幕','用 iPhone 或 iPad 的 Safari 打开安装地址。'.APP_NAME.' 需要连接服务器才能使用。',
        ($admin?linkTo('site-settings','站点设置'):'').'<a class="button secondary" href="index.php">返回首页</a>');
    echo '<div class="split"><section class="panel stack home-guide">'
        .'<div class="home-badge"><img src="'.deskAsset('apple-touch-icon.png').'" alt="" width="64" height="64"><div><h2>'.h(APP_NAME).'</h2><p>'.h(APP_NAME_ZH).' · 网页 App</p></div></div>'
        .'<ol><li><strong>打开共享菜单</strong><p>轻点 Safari 的共享按钮 '.homeShareIcon().'，或在页面菜单中选「共享」。</p></li>'
        .'<li><strong>选择「添加到主屏幕」</strong><p>向下滑动共享菜单。找不到时，轻点底部「编辑操作」添加该选项。</p></li>'
        .'<li><strong>确认以网页 App 打开</strong><p>如果出现「作为网页 App 打开」，请保持开启。名称填 '.h(APP_NAME).'，轻点「添加」。</p></li></ol>'
        .'<p class="notice">从主屏幕轻点图标，即可在独立窗口打开。首次打开可能需要重新登录。更换域名后建议从新地址重新添加。</p></section><aside>';
    homeAddressPanel(homeScreenBase($db));
    echo '</aside></div>';
}
