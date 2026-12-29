<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require dirname(__DIR__).'/lib/app.php';
require_once dirname(__DIR__).'/lib/gateway.php';

function siteCheck(bool $ok,string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function siteInvalid(callable $work): void
{
    try {$work();} catch (DomainException) {return;}
    throw new RuntimeException('无效输入被接受');
}

function testCertificate(): array
{
    $conf=tempnam(sys_get_temp_dir(),'desk-tls-');
    try {
        file_put_contents($conf,"[req]\ndistinguished_name=dn\n[dn]\n[extensions]\nsubjectAltName=IP:127.0.0.1,DNS:localhost,DNS:*.desk.test\nbasicConstraints=CA:FALSE\nextendedKeyUsage=serverAuth\n");
        $options=['config'=>$conf,'digest_alg'=>'sha256','private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA];
        $key=openssl_pkey_new($options);
        $request=openssl_csr_new(['commonName'=>'localhost'],$key,$options);
        $certificate=openssl_csr_sign($request,null,$key,2,$options+['x509_extensions'=>'extensions'],123);
        openssl_x509_export($certificate,$chain);
        openssl_pkey_export($key,$private,null,$options);
        return ['certificate'=>$chain,'key'=>$private];
    } finally {unlink($conf);}
}

$pair=testCertificate();
if (($argv[1]??'')==='--fixture') {
    echo json_encode($pair,JSON_THROW_ON_ERROR);
    exit;
}
siteCheck(normalizeSiteUrl('https','')==='','应允许跟随访问地址');
siteCheck(normalizeSiteUrl('https','RADIO.Example.COM:443/desk/index.php')==='https://radio.example.com/desk/','域名和部署路径处理错误');
siteCheck(normalizeSiteUrl('http','192.168.1.9:1234')==='http://192.168.1.9:1234/','IPv4 端口');
siteCheck(normalizeSiteUrl('https','[::1]:8095')==='https://[::1]:8095/','IPv6 端口');
siteCheck(normalizeSiteUrl('https','desk.example.org/电台')==='https://desk.example.org/%E7%94%B5%E5%8F%B0/','中文路径');
foreach (['//other.tld','a.test?view=login','!bad','user:pass@host','bad.test/%2fetc','bad.test/..','bad.test/%0d%0a','site.test:65536','site.test:0','site.test:','file:///file','http://bad.test','bad.test\@site.test','127.1','999.1.1.1'] as $address) {
    siteInvalid(fn()=>normalizeSiteUrl('https',$address));
}
siteInvalid(fn()=>normalizeSiteUrl('ftp','host.test'));
siteInvalid(fn()=>normalizeSiteUrl('https','host.test:80abc'));
foreach (['127.0.0.1','localhost','radio.desk.test'] as $host) checkTlsPair($pair['certificate'],$pair['key'],$host);
foreach (['127.0.0.2','example.com','desk.test','x.y.desk.test'] as $host) siteInvalid(fn()=>checkTlsPair($pair['certificate'],$pair['key'],$host));
siteInvalid(fn()=>checkTlsPair($pair['certificate'],testCertificate()['key'],'localhost'));
siteInvalid(fn()=>checkTlsPair($pair['certificate'],'invalid-key','localhost'));
siteInvalid(fn()=>checkTlsPair('invalid-cert',$pair['key'],'localhost'));
siteInvalid(fn()=>tlsOptions('http://127.0.0.1/',['base_id'=>hash('sha256','http://127.0.0.1/'),'mode'=>'auto']));
$base='http://radio.example.org/desk/';
$auto=tlsOptions($base,['mode'=>'auto','base_id'=>hash('sha256',$base),'email'=>'host@example.org']);
$gateway=gatewayConfig($auto,8910,sys_get_temp_dir());
siteCheck($auto['url']==='https://radio.example.org/desk/','自动签发的访问网址');
siteCheck($gateway['apps']['tls']['automation']['policies'][0]['issuers'][0]['ca']==='https://acme-v02.api.letsencrypt.org/directory','证书机构');
siteCheck($gateway['apps']['http']['servers']['desk']['routes'][0]['handle'][0]['strip_path_prefix']==='/desk','子目录处理');
siteCheck($gateway['admin']['disabled'] && !$gateway['admin']['config']['persist'],'不开放管理接口或保存明文配置');
putenv('QSL_ADMIN_TRUSTED_PROXIES');
$_SERVER=['HTTP_X_FORWARDED_PROTO'=>'https','REMOTE_ADDR'=>'192.0.2.4'];
siteCheck(!requestIsHttps(),'不能信任任意代理来源');
putenv('QSL_ADMIN_TRUSTED_PROXIES=192.0.2.4');
siteCheck(requestIsHttps(),'应识别明确指定的代理');
$_SERVER['HTTP_X_FORWARDED_PROTO']='https,http';
siteCheck(!requestIsHttps(),'应拒绝混合转发标头');
echo "通过：站点地址、可信反代、证书与密钥匹配、域名校验、自动签发和子目录配置。\n";
