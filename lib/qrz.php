<?php
declare(strict_types=1);

function directorySettings(): array
{
    $envUser=getenv('QSL_ADMIN_QRZ_USER'); $envPass=getenv('QSL_ADMIN_QRZ_PASSWORD');
    if ($envUser!==false && $envPass!==false && $envUser!=='' && $envPass!=='') return ['user'=>$envUser,'pass'=>$envPass,'env'=>true];
    $row=one(database(),"SELECT value FROM settings WHERE name='qrz_com'");
    if (!$row) return ['user'=>'','pass'=>'','env'=>false];
    $file=dataDirectory().'/directory.key';
    $key=is_file($file)?file_get_contents($file):false;
    $blob=base64_decode($row['value'],true);
    if (!is_string($key) || strlen($key)!==32 || !$blob || strlen($blob)<29) throw new DomainException('查询账号配置无法解密，请重新配置。');
    $plain=openssl_decrypt(substr($blob,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($blob,0,12),substr($blob,12,16));
    if ($plain===false) throw new DomainException('查询账号配置无法解密，请恢复原密钥。');
    return json_decode($plain,true,8,JSON_THROW_ON_ERROR)+['env'=>false];
}

function saveDirectorySettings(string $user,string $pass): void
{
    if (getenv('QSL_ADMIN_QRZ_USER') && getenv('QSL_ADMIN_QRZ_PASSWORD')) throw new DomainException('当前账号由环境变量配置，请在服务环境中更新。');
    $db=database();
    atomic($db,function () use($db,$user,$pass) {
        $file=dataDirectory().'/directory.key';
        if (!is_file($file)) {
            if (file_put_contents($file,random_bytes(32),LOCK_EX)!==32) throw new RuntimeException('写入密钥失败。');
            chmod($file,0600);
        }
        $key=file_get_contents($file);
        if (strlen($key)!==32) throw new RuntimeException('密钥文件无效。');
        $iv=random_bytes(12); $tag='';
        $cipher=openssl_encrypt(json_encode(['user'=>$user,'pass'=>$pass],JSON_THROW_ON_ERROR),'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag);
        if (!$cipher) throw new RuntimeException('保存查询账号失败。');
        query($db,"INSERT INTO settings VALUES('qrz_com',?) ON CONFLICT(name) DO UPDATE SET value=excluded.value",[base64_encode($iv.$tag.$cipher)]);
    });
    unset($_SESSION['xml_session']);
}

function directoryHttp(string $url, array $headers=[]): array
{
    $handle=curl_init($url);
    $body='';
    curl_setopt_array($handle,[
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>12, CURLOPT_ENCODING=>'',
        CURLOPT_USERAGENT=>'QSL-Manager/1.0 (callsign postal address lookup)',
        CURLOPT_WRITEFUNCTION=>static function($curl,$part) use (&$body) {
            if (strlen($body)+strlen($part)>1024*1024) return 0;
            $body.=$part; return strlen($part);
        },
    ]);
    if ($headers) curl_setopt($handle,CURLOPT_HTTPHEADER,$headers);
    $ok=curl_exec($handle);
    $status=curl_getinfo($handle,CURLINFO_RESPONSE_CODE); $type=curl_getinfo($handle,CURLINFO_CONTENT_TYPE)?:'';
    curl_close($handle);
    if ($ok===false || $status<200 || $status>=300 || $body==='') throw new DomainException('呼号目录暂时无法连接，请稍后重试或手填地址。');
    return [$body,$type];
}

function qrzXml(array $args): SimpleXMLElement
{
    [$raw]=directoryHttp('https://xmldata.qrz.com/xml/current/?'.http_build_query($args,'',';',PHP_QUERY_RFC3986));
    $xml=simplexml_load_string($raw,SimpleXMLElement::class,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
    if (!$xml || $xml->getName()!=='QRZDatabase') throw new DomainException('QRZ.COM 返回了无法识别的数据。');
    return $xml;
}

function xmlAddress(SimpleXMLElement $xml,string $call): array
{
    $card=$xml->Callsign;
    $resolved=strtoupper(trim((string)$card->call));
    $aliases=preg_split('/[\s,;]+/',strtoupper((string)$card->aliases),-1,PREG_SPLIT_NO_EMPTY);
    if ($resolved==='' || ($resolved!==$call && !in_array($call,$aliases,true))) throw new DomainException('目录未返回与该呼号对应的记录。');
    $street=trim((string)$card->addr1);
    if ($street==='') throw new DomainException('该呼号未返回详细邮寄地址，请检查 QRZ.COM XML 订阅权限或手动填写。');
    $name=trim(trim((string)$card->fname).' '.trim((string)$card->name))?:$resolved;
    $parts=array_filter(array_map('trim',[(string)$card->attn,$street,(string)$card->addr2,(string)$card->state,(string)$card->country]),'strlen');
    $manager=trim((string)$card->qslmgr);
    return ['recipient'=>$name,'address'=>implode("\n",array_unique($parts)),'postal'=>trim((string)$card->zip),'address_source'=>'QRZ.COM',
        'note'=>$manager!==''?'台主标注的 QSL 路径：'.$manager:''];
}

function lookupCom(string $call): array
{
    $config=directorySettings();
    if ($config['user']==='' || $config['pass']==='') throw new DomainException('请先由管理员配置具有 XML 数据权限的 QRZ.COM 账号。');
    $identity=hash('sha256',$config['user']."\0".$config['pass']);
    for ($attempt=0;$attempt<2;$attempt++) {
        $session=$_SESSION['xml_session']??[];
        if (($session['identity']??'')!==$identity || empty($session['key'])) {
            $login=qrzXml(['username'=>$config['user'],'password'=>$config['pass'],'agent'=>'QSL-Manager-1.0']);
            $session=['key'=>trim((string)$login->Session->Key),'identity'=>$identity];
            if ($session['key']==='') throw new DomainException('QRZ.COM 登录失败，请管理员核对账号和 XML 服务权限。');
            $_SESSION['xml_session']=$session;
        }
        $xml=qrzXml(['s'=>$session['key'],'callsign'=>$call]);
        $error=trim((string)$xml->Session->Error);
        if ($error==='') return xmlAddress($xml,$call);
        if (stripos($error,'session')!==false) {unset($_SESSION['xml_session']);continue;}
        if (stripos($error,'not found')!==false) throw new DomainException('QRZ.COM 未收录该呼号。');
        throw new DomainException('QRZ.COM 未提供地址，请核对账号权限或稍后重试。');
    }
    throw new DomainException('QRZ.COM 查询会话已失效，请稍后重试。');
}

function directoryLookup(string $provider,string $call): array
{
    if ($provider!=='com') throw new DomainException('请选择 QRZ.COM。');
    return lookupCom($call);
}
