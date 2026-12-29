<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require dirname(__DIR__).'/lib/app.php';

function writeNew(string $name,#[SensitiveParameter] string $data): void
{
    $file=@fopen($name,'xb');
    if (!$file) throw new RuntimeException('目标已存在或无法创建。');
    try {
        chmod($name,0600);
        if (fwrite($file,$data)!==strlen($data) || !fflush($file)) throw new RuntimeException('写入失败。');
    } finally {fclose($file);}
}

function releaseKeys(string $dir): void
{
    if (!is_dir($dir) && !mkdir($dir,0700,true)) throw new RuntimeException('无法创建密钥目录。');
    $dir=realpath($dir);
    foreach ([dirname(__DIR__),realpath(deskData())] as $live) {
        if ($live && str_starts_with(strtolower($dir.DIRECTORY_SEPARATOR),strtolower($live.DIRECTORY_SEPARATOR))) {
            throw new DomainException('请选择站点和数据目录之外的离线签名目录。');
        }
    }
    $options=['private_key_bits'=>3072,'private_key_type'=>OPENSSL_KEYTYPE_RSA];
    $cnf=dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
    if (is_file($cnf)) $options['config']=$cnf;
    $key=openssl_pkey_new($options);
    if (!$key || !openssl_pkey_export($key,$pem,null,$options)) throw new RuntimeException('无法创建签名密钥。');
    writeNew($dir.'/publisher.pem',$pem);
    writeNew($dir.'/hota-publisher.pub',openssl_pkey_get_details($key)['key']);
    echo "离线保存 publisher.pem，只分发 hota-publisher.pub。\n";
}

function releasePack(string $channel,string $version,string $notesFile,string $privateFile,string $output): void
{
    if (!hotaValidVersion($version,$channel)) throw new DomainException('正式版格式为 x.y.z，测试版为 x.y.z-beta.n。');
    $notes=field(['notes'=>file_get_contents($notesFile)],'notes',6000,true);
    $key=openssl_pkey_get_private(file_get_contents($privateFile));
    $details=$key?openssl_pkey_get_details($key):[];
    if (($details['type']??-1)!==OPENSSL_KEYTYPE_RSA || $details['bits']<2048 || $details['bits']>8192) {
        throw new DomainException('发布私钥无效。');
    }
    $root=dirname(__DIR__);
    $files=[];
    foreach (['lib','public','data','migrations'] as $folder) {
        $list=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$folder,FilesystemIterator::SKIP_DOTS));
        foreach ($list as $file) {
            $relative=str_replace('\\','/',substr($file->getPathname(),strlen($root)+1));
            if ($file->isLink() || !$file->isFile() || !hotaAllowedFile($relative)) continue;
            $files[$relative]=base64_encode(file_get_contents($file->getPathname()));
        }
    }
    foreach (['schema.sql','print-schema.sql'] as $sql) $files[$sql]=base64_encode(file_get_contents($root.'/'.$sql));
    // 即使两次发布的源码相同，也必须分配独立目录，避免损坏一个版本时同时失去回滚副本。
    $files['data/hota-build.json']=base64_encode(json_encode(['app'=>HOTA_PRODUCT,'domain'=>HOTA_DOMAIN,'edition'=>DESK_EDITION,'version'=>$version,
        'channel'=>$channel,'schema'=>DESK_SCHEMA],JSON_THROW_ON_ERROR));
    ksort($files);
    $package=gzencode(json_encode($files,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),9);
    if (!$package || strlen($package)>HOTA_MAX_BYTES) throw new DomainException('生成的更新包过大。');
    $sha256=hash('sha256',$package);
    $meta=['format'=>1,'app'=>HOTA_PRODUCT,'domain'=>HOTA_DOMAIN,'edition'=>DESK_EDITION,'schema'=>DESK_SCHEMA,'channel'=>$channel,
        'version'=>$version,'published'=>time(),'expires'=>time()+90*86400,'notes'=>$notes,'bytes'=>strlen($package),'sha256'=>$sha256];
    $payload=json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    if (!openssl_sign($payload,$signature,$key,OPENSSL_ALGO_SHA256)) throw new RuntimeException('签名失败。');
    $dir=$output.'/'.HOTA_PRODUCT.'/v1/'.DESK_EDITION.'/'.$channel;
    if (!is_dir($dir) && !mkdir($dir,0755,true)) throw new RuntimeException('无法创建发布目录。');
    $path=$dir.'/'.$sha256.'.73desk';
    if (!is_file($path)) writeNew($path,$package);
    if (hash_file('sha256',$path)!==$sha256) throw new RuntimeException('已有更新包损坏。');
    $tmp=$dir.'/latest-'.bin2hex(random_bytes(6)).'.json';
    writeNew($tmp,json_encode(['payload'=>base64_encode($payload),'signature'=>base64_encode($signature)],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    if (!rename($tmp,$dir.'/latest.json')) throw new RuntimeException('无法写入最新版本清单。');
    echo DESK_EDITION.' '.$version.' · '.$dir.PHP_EOL;
}

try {
    if (($argv[1]??'')==='keys' && $argc===3) releaseKeys($argv[2]);
    elseif (($argv[1]??'')==='pack' && $argc===7) releasePack(...array_slice($argv,2));
    else {
        echo "php bin/release.php keys 离线目录\nphp bin/release.php pack release|beta 版本 更新日志文件 签名私钥 输出目录\n";
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR,($e instanceof DomainException?$e->getMessage():'生成失败，请检查参数、文件路径、权限和 OpenSSL 配置。').PHP_EOL);
    exit(1);
}
