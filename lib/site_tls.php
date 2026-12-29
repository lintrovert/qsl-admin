<?php
declare(strict_types=1);

function tlsRequestId(PDO $db): string
{
    $blob=one($db,"SELECT value FROM settings WHERE name='site_tls'")['value']??'';
    return $blob===''?'':hash('sha256',$blob);
}

// 期望配置与网关运行状态分开。只有当前配置的实际 TLS 握手成功才能切换链接。
function siteTlsState(PDO $db): array
{
    $id=tlsRequestId($db);
    $runtime=json_decode(one($db,"SELECT value FROM settings WHERE name='tls_status'")['value']??'{}',true);
    $live=($runtime['checked']??0)>time()-35;
    $mode='';$url='';$status='off';
    if ($id!=='') {
        $status=$live && ($runtime['id']??'')===$id?$runtime['status']:'waiting';
        if ($status==='ready') {
            // 公共安装页不解密私钥，只读取网关已验证的端口和服务方式。
            $mode=$runtime['mode'];
            $base=siteUrl($db);
            $port=number($runtime['port'],65535);
            $url='https://'.parse_url($base,PHP_URL_HOST).($port===443?'':':'.$port).parse_url($base,PHP_URL_PATH);
        }
    } elseif ($live && in_array($runtime['status']??'',['pending','ready','expired'],true)) $status='stopping';
    $expires=(int)($runtime['expires']??0);
    if ($status==='ready' && $expires<=time()) $status='expired';
    return compact('id','mode','url','status','expires')+['ready'=>$status==='ready','locked'=>$status!=='off'];
}

function tlsCertificateInfo(#[SensitiveParameter] OpenSSLCertificate $cert,string $host): array
{
    $info=openssl_x509_parse($cert);
    if (!$info || $info['validFrom_time_t']>time() || $info['validTo_time_t']<=time()) {
        throw new DomainException('证书尚未生效或已经过期。');
    }
    $host=strtolower(trim($host,'[]'));
    $ip=filter_var($host,FILTER_VALIDATE_IP);
    foreach (explode(',',$info['extensions']['subjectAltName']??'') as $san) {
        $san=trim($san);
        if ($ip && str_starts_with($san,'IP Address:') && @inet_pton(substr($san,11))===inet_pton($host)) return $info;
        if (!$ip && str_starts_with($san,'DNS:')) {
            $name=strtolower(substr($san,4));
            if ($name===$host || (str_starts_with($name,'*.') && str_contains($host,'.') && substr($host,strpos($host,'.'))===substr($name,1))) return $info;
        }
    }
    throw new DomainException('证书 SAN 与保存的域名或 IP 不匹配。');
}

function checkTlsPair(#[SensitiveParameter] string $chain,#[SensitiveParameter] string $key,string $host): array
{
    if (!extension_loaded('openssl')) throw new DomainException('请先启用 PHP OpenSSL。');
    $pattern='~-----BEGIN CERTIFICATE-----[a-zA-Z0-9+/=\s]+-----END CERTIFICATE-----~';
    if (!preg_match_all($pattern,$chain,$matches) || trim(preg_replace($pattern,'',$chain))!=='' || count($matches[0])>12) {
        throw new DomainException('请使用 PEM 格式的站点证书或完整证书链。');
    }
    $certs=[];
    foreach ($matches[0] as $pem) {
        $cert=@openssl_x509_read($pem);
        if (!$cert) throw new DomainException('无法解析证书链。');
        if ($certs && @openssl_x509_verify(end($certs),$cert)!==1) throw new DomainException('请按站点证书、中间证书的顺序提供完整证书链。');
        $certs[]=$cert;
    }
    $leaf=$certs[0];
    $info=tlsCertificateInfo($leaf,$host);
    if (!preg_match('~\A\s*-----BEGIN ((?:RSA |EC )?)PRIVATE KEY-----[a-zA-Z0-9+/=\s]+-----END \1PRIVATE KEY-----\s*\z~D',$key)) {
        throw new DomainException('请提供单个无口令的 PEM 私钥文件。');
    }
    $private=@openssl_pkey_get_private($key,'');
    if (!$private || !openssl_x509_check_private_key($leaf,$private)) throw new DomainException('私钥格式无效或与证书不匹配。');
    return ['fingerprint'=>openssl_x509_fingerprint($leaf,'sha256'),'expires'=>$info['validTo_time_t']];
}

function tlsUpload(string $name): string
{
    $upload=$_FILES[$name]??[];
    if (($upload['error']??null)!==UPLOAD_ERR_OK || $upload['size']<1 || $upload['size']>131072 || !is_uploaded_file($upload['tmp_name'])) {
        throw new DomainException('请同时上传证书链和私钥，单个文件最多 128 KB。');
    }
    return (string)file_get_contents($upload['tmp_name']);
}

function tlsOptions(string $base,array $d): array
{
    if ($base==='' || !hash_equals(hash('sha256',$base),field($d,'base_id',64))) {
        throw new DomainException('请先保存站点地址，并刷新页面核对。');
    }
    $host=parse_url($base,PHP_URL_HOST);
    $path=parse_url($base,PHP_URL_PATH);
    $mode=field($d,'mode',10,true);
    $email='';
    if ($mode==='auto') {
        if (!str_contains($host,'.') || filter_var(trim($host,'[]'),FILTER_VALIDATE_IP)
            || preg_match('/\.(?:localhost|local|internal|lan|invalid|example|test|home\.arpa)$/iD',$host)) {
            throw new DomainException('自动申请需要公网可验证的域名。局域网或 IP 站点请选择上传证书。');
        }
        $email=field($d,'email',254);
        if (strpbrk($email,'{}')!==false) throw new DomainException('邮箱格式无效。');
        if ($email!=='') emailAddress($email);
        $port=443;
    } elseif ($mode==='upload') {
        $port=number($d['port']??0,65535);
        if ($port===80) throw new DomainException('请使用独立的 HTTPS 端口。');
    } else throw new DomainException('请选择内置证书方式。');
    $url='https://'.$host.($port===443?'':':'.$port).$path;
    return compact('mode','host','port','path','url','email');
}

function changeSiteTls(PDO $db,array $d): void
{
    if (aiDemo()) throw new DomainException('演示环境不能管理内置 SSL。');
    if (!requestIsHttps() && !setupLocal()) throw new DomainException('请通过本机回环入口或受信任的 HTTPS 连接管理内置 SSL。');
    $task=field($d,'task',12,true);
    if ($task==='disable') {
        atomic($db,static function () use ($db,$d) {
            $id=tlsRequestId($db);
            if ($id==='' || !hash_equals($id,field($d,'revision',64))) throw new DomainException('SSL 配置已变化，请刷新再试。');
            query($db,"DELETE FROM settings WHERE name='site_tls'");
        });
        $_SESSION['site_notice']='已请求关闭内置 SSL，原有访问地址已保留。';
        return;
    }
    if ($task!=='enable' || ($d['confirm']??'')!=='1') throw new DomainException('请确认要为此站点启用内置 SSL。');
    $base=siteUrl($db);
    $config=tlsOptions($base,$d);
    if ($config['mode']==='upload') {
        $chain=tlsUpload('certificate');$key=tlsUpload('private_key');
        $config+=checkTlsPair($chain,$key,$config['host'])+compact('chain','key');
    }
    atomic($db,static function () use ($db,$base,$config) {
        if (siteUrl($db)!==$base || siteTlsState($db)['locked']) throw new DomainException('地址或 SSL 配置已经变化，请刷新确认。');
        storePrivateSettings($db,'site_tls',$config);
    });
    $_SESSION['site_notice']='已提交内置 SSL 配置。网关验证成功前仍使用原地址。';
}

function siteTlsPanel(string $base,array $tls): void
{
    $messages=['off'=>'未开启','waiting'=>'等待 HTTPS 网关启动或上报状态','pending'=>'正在申请证书或验证 HTTPS 握手',
        'ready'=>'HTTPS 已验证并启用','stopping'=>'正在关闭，请稍后刷新','busy'=>'端口已被占用，原地址保持不变',
        'missing'=>'未找到 Caddy，请安装或指定程序路径','failed'=>'网关启动失败，请检查端口权限和证书配置',
        'unreadable'=>'无法读取加密配置，请检查 site_tls.key','expired'=>'证书已过期，已恢复原访问地址'];
    $state=$tls['status'];
    panel('内置 SSL','可选。已通过 Nginx 等反向代理提供 HTTPS 时，无需开启此项。','local-ssl');
    if ($state!=='off') {
        echo hidden('gateway_state',$state);
        notice($messages[$state]??'网关状态异常，请检查服务。',$tls['ready']?'success':'warn');
        if ($tls['ready']) echo '<p>'.h(($tls['mode']==='auto'?'自动续期':'手动上传').' · 证书到期 '.date('Y-m-d H:i',$tls['expires'])).'</p>';
        if ($state==='waiting') echo '<p class="muted">请在服务器保持 73Desk 启动器或独立 HTTPS 网关运行。</p>';
        if ($state==='pending') echo '<p class="muted">正在验证 HTTPS 服务。若长时间未完成，请检查域名解析、端口和本地 HTTP 服务。</p>';
        echo '<div class="actions">'.linkTo('site-settings','刷新状态',[],'button secondary small','local-ssl').'</div>';
        if ($tls['id']!=='') {
            echo formStart('site-tls','site-settings',[],['task'=>'disable','revision'=>$tls['id']])
                .'<p>关闭后恢复原访问方式，上传证书下次使用时需重新选择。</p>'.btn('关闭内置 SSL','danger').'</form>';
        }
    } elseif (aiDemo()) notice('演示环境不启用内置 SSL。');
    elseif ($base==='') notice('如需本站管理证书，请先明确填写并保存站点域名或 IP。');
    elseif (!requestIsHttps() && !setupLocal()) notice('为保护私钥，请从本机回环地址或通过 HTTPS 管理内置 SSL。','warn');
    else {
        $port=parse_url($base,PHP_URL_SCHEME)==='https'?(parse_url($base,PHP_URL_PORT)?:443):443;
        echo '<details><summary>配置并启用内置 SSL</summary>'.formStart('site-tls','site-settings',[],['task'=>'enable','base_id'=>hash('sha256',$base)],'stack tls-config',true)
            .'<p>证书主机 <strong class="mono">'.h(parse_url($base,PHP_URL_HOST)).'</strong>。内置网关通过 Caddy 将 HTTPS 请求转发到本站本地 HTTP 端口。</p>'
            .choices('mode','证书方式',['upload'=>'上传现有证书','auto'=>'Let’s Encrypt 免费申请并自动续期'])
            .'<div class="stack" data-certificate="upload">'
            .input('port','HTTPS 端口',$port,'type="number" min="1" max="65535"')
            .'<label>站点完整证书链（PEM）<input type="file" name="certificate" accept=".pem,.crt,.cer"></label>'
            .'<label>配套私钥（无口令 PEM）<input type="file" name="private_key" accept=".pem,.key"></label>'
            .'<small>单个文件最多 128 KB。私钥加密保存，不会回显。手动证书需自行更新。</small></div>'
            .'<div class="stack" data-certificate="auto">'.input('email','证书联系邮箱（选填）','','type="email" maxlength="254"')
            .'<p>域名须解析到此服务器，公网 80、443 端口须可达且未被其他服务占用。启用后 Caddy 将向 Let’s Encrypt 申请证书并持续自动续期。</p></div>'
            .'<label><input type="checkbox" name="confirm" value="1" required>我有权管理此站点，确认开启 HTTPS 监听并按所选方式加载或申请证书。</label>'
            .btn('启用内置 SSL').'</form></details>';
    }
    echo '</section>';
}
