<?php
declare(strict_types=1);

// 密钥、认证上下文和数据库记录按服务分开。沿用现有 SMTP 密文布局。
function settingsKey(string $name,bool $create): string
{
    $label=match ($name) {'smtp'=>'邮件','bailian'=>'百炼','deepseek'=>'DeepSeek','mimo'=>'小米 MiMo','site_tls'=>'内置 SSL'};
    if (!extension_loaded('openssl')) throw new DomainException('请启用 PHP OpenSSL 扩展以管理服务凭据。');
    $path=dataDirectory().'/'.$name.'.key';
    if ($create && !is_file($path)) {
        $file=@fopen($path,'xb');
        if (!$file) throw new DomainException('无法创建'.$label.'加密密钥，请检查数据目录权限。');
        try {
            if (!chmod($path,0600) || fwrite($file,random_bytes(32))!==32 || !fflush($file)) {
                throw new DomainException('无法写入'.$label.'加密密钥，请检查数据目录权限。');
            }
        } finally {fclose($file);}
    }
    $key=is_file($path)?@file_get_contents($path):false;
    if (!is_string($key) || strlen($key)!==32) throw new DomainException('请检查或恢复数据目录下的 '.$name.'.key 文件。');
    return $key;
}

function privateSettings(PDO $db,string $name): ?array
{
    $row=one($db,'SELECT value FROM settings WHERE name=?',[$name]);
    if (!$row) return null;
    $key=settingsKey($name,false);
    $blob=base64_decode($row['value'],true);
    $error='无法解密服务配置，请检查数据库和 '.$name.'.key 是否配套。';
    if ($blob===false || strlen($blob)<29) throw new DomainException($error);
    $plain=openssl_decrypt(substr($blob,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($blob,0,12),substr($blob,12,16),'qsl-admin:'.$name);
    $config=$plain===false?null:json_decode($plain,true,16);
    if (!is_array($config)) throw new DomainException($error);
    return $config;
}

// 调用方持有写事务，首次创建密钥和更新配置不会与其他管理员的保存交错。
function storePrivateSettings(PDO $db,string $name,#[SensitiveParameter] array $config): void
{
    $key=settingsKey($name,true);
    $iv=random_bytes(12);$tag='';
    $cipher=openssl_encrypt(json_encode($config,JSON_THROW_ON_ERROR),'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'qsl-admin:'.$name);
    if ($cipher===false) throw new DomainException('服务配置加密失败。');
    query($db,'INSERT INTO settings(name,value) VALUES(?,?) ON CONFLICT(name) DO UPDATE SET value=excluded.value',
        [$name,base64_encode($iv.$tag.$cipher)]);
}
