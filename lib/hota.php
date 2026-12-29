<?php
declare(strict_types=1);

const HOTA_CHANNELS=['release'=>'Release 正式版','beta'=>'Beta 测试版'];
const HOTA_POLICIES=['manual'=>'仅手动检查','notify'=>'定期检查，推送站内更新日志','auto'=>'定期检查，自动下载并升级'];
const HOTA_MAX_BYTES=16777216;
const HOTA_MAX_MANIFEST=65536;

function hotaRead(PDO $db): array
{
    $row=one($db,'SELECT value FROM settings WHERE name=?',[HOTA_STATE]);
    $state=$row?json_decode($row['value'],true,12,JSON_THROW_ON_ERROR):[];
    return $state+['channel'=>'release','policy'=>'manual','accept_push'=>false,'checked'=>0,'envelope'=>'','message'=>'','log'=>[],
        'skip'=>'','later'=>0,'queue'=>'','failed'=>'','highest'=>[]];
}

function hotaSave(PDO $db,array $state): void
{
    query($db,'INSERT INTO settings(name,value) VALUES(?,?) ON CONFLICT(name) DO UPDATE SET value=excluded.value',
        [HOTA_STATE,json_encode($state,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
}

function hotaLog(array &$state,string $message): void
{
    $state['message']=$message;
    array_unshift($state['log'],timestamp().' · '.$message);
    $state['log']=array_slice($state['log'],0,20);
}

function hotaLock(callable $work): mixed
{
    $dir=deskUpdates();
    if (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) throw new DomainException('无法创建更新目录。');
    $file=fopen($dir.'/task.lock','c+');
    if (!$file || !flock($file,LOCK_EX|LOCK_NB)) throw new DomainException('正在处理其他更新操作，请稍后刷新。');
    try {return $work();}
    finally {fclose($file);}
}

function hotaPublicKey(): string
{
    $file=trim((string)getenv('QSL_ADMIN_HOTA_PUBLIC_KEY'));
    return (str_starts_with($file,'/') || preg_match('~^[a-zA-Z]:[\\\\/]~',$file))?$file:'';
}

function hotaFeed(string $channel): string
{
    if (!isset(HOTA_CHANNELS[$channel])) throw new DomainException('无效的更新通道。');
    return HOTA_ORIGIN.'/'.HOTA_PRODUCT.'/v1/'.DESK_EDITION.'/'.$channel.'/';
}

function hotaValidVersion(string $version,string $channel): bool
{
    $format='(?:0|[1-9]\d{0,6})';
    return isset(HOTA_CHANNELS[$channel]) && preg_match('/^'.$format.'\.'.$format.'\.'.$format.($channel==='beta'?'-beta\.[1-9]\d{0,6}':'').'$/D',$version);
}

// Push v1 是扁平对象。避免两种客户端对重复字段、未知字段或嵌套值做出不同解释。
function hotaObject(string $body,array $allowed): array
{
    $invalid='更新通知格式无效。';
    $object=json_decode($body,true,4);
    if (!is_array($object) || !$object || array_diff(array_keys($object),$allowed)) throw new DomainException($invalid);
    foreach ($object as $value) if (!is_string($value) && !is_int($value)) throw new DomainException($invalid);
    $quoted=false;$fields=0;
    for ($i=0,$length=strlen($body);$i<$length;$i++) {
        if ($quoted && $body[$i]==='\\') $i++;
        elseif ($body[$i]==='"') $quoted=!$quoted;
        elseif (!$quoted && $body[$i]===':') $fields++;
    }
    if ($fields!==count($object)) throw new DomainException($invalid);
    return $object;
}

// 先对原始字节验签，再读取版本、日志、大小及摘要。服务端不能指定任意下载地址。
function hotaVerify(string $envelope,string $channel): array
{
    if ($envelope==='' || strlen($envelope)>HOTA_MAX_MANIFEST) throw new DomainException('更新清单大小无效。');
    $keyFile=hotaPublicKey();
    if (!is_readable($keyFile)) throw new DomainException('尚未安装受信任的发布公钥，已停止更新。');
    if (!extension_loaded('openssl')) throw new DomainException('校验更新需要 PHP OpenSSL。');
    $key=@openssl_pkey_get_public(file_get_contents($keyFile));
    $details=$key?openssl_pkey_get_details($key):[];
    if (($details['type']??-1)!==OPENSSL_KEYTYPE_RSA || $details['bits']<2048 || $details['bits']>8192) throw new DomainException('更新公钥无效。');
    $wrapper=hotaObject($envelope,['payload','signature']);
    $payload=is_string($wrapper['payload']??null)?base64_decode($wrapper['payload'],true):false;
    $signature=is_string($wrapper['signature']??null)?base64_decode($wrapper['signature'],true):false;
    if (!$payload || !$signature || base64_encode($payload)!==$wrapper['payload'] || base64_encode($signature)!==$wrapper['signature']
        || openssl_verify($payload,$signature,$key,OPENSSL_ALGO_SHA256)!==1) {
        throw new DomainException('更新签名验证失败，未执行安装。');
    }
    $m=hotaObject($payload,['format','app','domain','edition','channel','version','published','expires','notes','bytes','sha256','schema']);
    if (($m['format']??null)!==1 || ($m['app']??'')!==HOTA_PRODUCT || ($m['domain']??'')!==HOTA_DOMAIN || ($m['edition']??'')!==DESK_EDITION
        || ($m['channel']??'')!==$channel || !is_string($m['version']??null) || !hotaValidVersion($m['version'],$channel)
        || !is_string($m['sha256']??null) || !preg_match('/^[a-f0-9]{64}$/D',$m['sha256'])
        || !is_int($m['schema']??null) || $m['schema']<1
        || !is_int($m['bytes']??null) || $m['bytes']<=0 || $m['bytes']>HOTA_MAX_BYTES) {
        throw new DomainException('更新清单与本站版本或通道不匹配。');
    }
    if (!is_int($m['published']??null) || $m['published']<1 || $m['published']>time()+300 || !is_int($m['expires']??null)
        || $m['expires']<=time() || $m['expires']<=$m['published']) throw new DomainException('更新清单已过期或尚未生效。');
    $m['notes']=field($m,'notes',6000,true);
    return $m;
}

function hotaFetch(string $channel,?string $hash=null): string
{
    if (!is_readable(hotaPublicKey())) throw new DomainException('请先在服务器安装受信任的发布公钥。');
    if (!function_exists('curl_init')) throw new DomainException('在线更新需要 PHP cURL。');
    if ($hash!==null && !preg_match('/^[a-f0-9]{64}$/D',$hash)) throw new DomainException('更新包标识无效。');
    $url=hotaFeed($channel).($hash===null?'latest.json':$hash.'.73desk');
    $limit=$hash===null?HOTA_MAX_MANIFEST:HOTA_MAX_BYTES;
    $body='';$curl=curl_init($url);
    curl_setopt_array($curl,[
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_USERAGENT=>APP_CLIENT,
        CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>$hash===null?12:60,
        CURLOPT_WRITEFUNCTION=>static function ($curl,string $part) use (&$body,$limit): int {
            if (strlen($body)+strlen($part)>$limit) return 0;
            $body.=$part;return strlen($part);
        },
    ]);
    if (!curl_exec($curl) || curl_getinfo($curl,CURLINFO_RESPONSE_CODE)!==200) {
        throw new DomainException('更新源暂不可用，请检查网络和发布状态。当前版本未改变。');
    }
    return $body;
}

function hotaCheck(PDO $db,array &$state): void
{
    hotaAccept($db,$state,hotaFetch($state['channel']));
}

function hotaAccept(PDO $db,array &$state,string $envelope): void
{
    $channel=$state['channel'];
    $meta=hotaVerify($envelope,$channel);
    $highest=$state['highest'][$channel]??null;
    if ($highest && (version_compare($meta['version'],$highest['version'],'<')
        || $meta['published']<($highest['published']??0)
        || ($meta['version']===$highest['version'] && $meta['sha256']!==$highest['sha256'])
        || ($meta['version']!==$highest['version'] && $meta['sha256']===$highest['sha256']))) {
        throw new DomainException('检测到旧清单或同一版本的更新包发生变化，已停止。');
    }
    if (!$highest || $highest['sha256']!==$meta['sha256']) {
        $state['skip']='';$state['later']=0;$state['failed']='';
    }
    $state['highest'][$channel]=array_intersect_key($meta,array_flip(['version','sha256','published']));
    $state['envelope']=$envelope;
    $state['checked']=time();
    hotaLog($state,version_compare($meta['version'],deskActive($db)['version'],'>')?'发现新版本 '.$meta['version']:'当前已是所选通道的最新版本。');
}

// 发布端只能提交签名清单，不能指定下载主机、改变通道或替管理员授权升级。
function hotaPush(PDO $db): never
{
    header('Cache-Control: no-store');
    header('Content-Type: application/json; charset=utf-8');
    $code=204;
    if (aiDemo() || !hotaRead($db)['accept_push'] || !is_readable(hotaPublicKey())) $code=404;
    elseif ($_SERVER['REQUEST_METHOD']!=='POST') {header('Allow: POST');$code=405;}
    elseif (trim(strtolower(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json') $code=415;
    else {
        $body=file_get_contents('php://input',false,null,0,HOTA_MAX_MANIFEST+1);
        if ($body===false || $body==='' || strlen($body)>HOTA_MAX_MANIFEST) $code=400;
        else try {
            hotaLock(static function () use($db,$body) {
                $state=hotaRead($db);
                if (!$state['accept_push'] || $state['queue']!=='') throw new DomainException();
                $meta=hotaVerify($body,$state['channel']);
                if (!version_compare($meta['version'],deskActive($db)['version'],'>')) return;
                $highest=$state['highest'][$state['channel']]??null;
                if ($highest && $highest['version']===$meta['version'] && $highest['sha256']===$meta['sha256']) return;
                hotaAccept($db,$state,$body);
                if ($state['policy']==='auto') $state['queue']=$meta['sha256'];
                hotaSave($db,$state);
            });
        } catch (DomainException) {$code=403;}
    }
    http_response_code($code);
    exit;
}

function hotaCandidate(PDO $db,array $state,string $expected=''): array
{
    if (!$state['envelope']) throw new DomainException('请先检查更新。');
    $meta=hotaVerify($state['envelope'],$state['channel']);
    if (!version_compare($meta['version'],deskActive($db)['version'],'>')) throw new DomainException('当前没有可升级版本。');
    if ($expected!=='' && !hash_equals($meta['sha256'],$expected)) throw new DomainException('更新版本已变化，请刷新并重新确认。');
    return $meta;
}

function hotaPackagePath(array $meta): string
{
    return deskUpdates().'/'.$meta['sha256'].'.73desk';
}

function hotaDownload(array $meta): string
{
    $file=hotaPackagePath($meta);
    if (is_file($file) && filesize($file)===$meta['bytes'] && hash_file('sha256',$file)===$meta['sha256']) return $file;
    $body=hotaFetch($meta['channel'],$meta['sha256']);
    if (strlen($body)!==$meta['bytes'] || !hash_equals($meta['sha256'],hash('sha256',$body))) {
        throw new DomainException('更新包与签名清单不符，已拒绝安装。');
    }
    $tmp=$file.'.part';
    if (file_put_contents($tmp,$body,LOCK_EX)!==strlen($body) || !rename($tmp,$file)) throw new DomainException('更新包写入失败，请检查磁盘空间和权限。');
    return $file;
}

function hotaAllowedFile(string $path): bool
{
    return strlen($path)<=240 && (bool)preg_match('~^(?:lib/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.php|public/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.(?:js|css|png|svg|webmanifest)|data/[a-z0-9_-]+\.json|migrations/[0-9]{3}-[a-z0-9_-]+\.sql|(?:print-)?schema\.sql|(?:lib/vendor/phpmailer|public/vendor/qrcode-generator)/LICENSE)$~D',$path);
}

function hotaDue(array $state): bool
{
    return $state['queue']!=='' || ($state['policy']!=='manual' && $state['checked']<=time()-21600 && is_file(hotaPublicKey()));
}
