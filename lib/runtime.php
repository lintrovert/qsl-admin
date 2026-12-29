<?php
declare(strict_types=1);

// 固定入口由原安装目录加载。切换程序版本不会切换数据目录或信任根。
const DESK_ROOT=__DIR__.'/..';
const DESK_EDITION='standard';
const DESK_BASE_VERSION='0.2.0-beta.1';
const DESK_SCHEMA=4;
const HOTA_PRODUCT='73desk';
const HOTA_DOMAIN='otahelp.npcteam.com';
const HOTA_ORIGIN='https://'.HOTA_DOMAIN;
const HOTA_PUSH_PATH='api/hota/push';
const HOTA_ACTIVE='hota_active_'.DESK_EDITION;
const HOTA_STATE='hota_state_'.DESK_EDITION;

function deskData(): string
{
    return getenv('QSL_ADMIN_DATA_DIR')?:dirname(__DIR__).'/var';
}

function deskUpdates(): string
{
    return deskData().'/hota/'.DESK_EDITION;
}

function deskBaseRelease(): array
{
    return ['version'=>DESK_BASE_VERSION,'sha256'=>'','schema'=>DESK_SCHEMA,'notes'=>''];
}

function deskActive(PDO $db): array
{
    $stmt=$db->prepare('SELECT value FROM settings WHERE name=?');
    $stmt->execute([HOTA_ACTIVE]);
    $raw=$stmt->fetchColumn();
    return $raw===false?deskBaseRelease():json_decode($raw,true,16,JSON_THROW_ON_ERROR);
}

function deskReleaseRoot(array $release): string
{
    if ($release['sha256']==='') return dirname(__DIR__);
    if (!preg_match('/^[a-f0-9]{64}$/D',$release['sha256'])) throw new RuntimeException('版本标识无效');
    return deskUpdates().'/versions/'.$release['sha256'];
}

function deskRuntimeRoot(): string
{
    $file=deskData().'/manager.sqlite';
    if (!is_file($file) || !is_dir(deskUpdates())) return dirname(__DIR__);
    $db=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout=8000');
    if ((int)$db->query('PRAGMA user_version')->fetchColumn()===0) return dirname(__DIR__);
    $release=deskActive($db);
    $dir=deskReleaseRoot($release);
    if ($release['sha256']!=='' && (!is_file($dir.'/lib/web.php') || !is_file($dir.'/lib/app.php'))) {
        if (!deskRecover($release['sha256'])) throw new RuntimeException('版本不完整');
        $release=deskActive($db);
        $dir=deskReleaseRoot($release);
    }
    if ($release['sha256']!=='') define('DESK_ACTIVE_ID',$release['sha256']);
    return $dir;
}

// 版本目录损坏或入口加载失败时，在固定入口回退，不依赖待恢复版本的程序。
function deskRecover(string $failed): bool
{
    $db=new PDO('sqlite:'.deskData().'/manager.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout=8000');
    $db->exec('BEGIN IMMEDIATE');
    try {
        $active=deskActive($db);
        $previous=$active['previous']??null;
        if ($active['sha256']!==$failed || !$previous || $previous['schema']!==$active['schema']
            || !is_file(deskReleaseRoot($previous).'/lib/web.php')) {
            $db->exec('ROLLBACK');
            return false;
        }
        $statement=$db->prepare('SELECT value FROM settings WHERE name=?');
        $statement->execute([HOTA_STATE]);
        $state=json_decode($statement->fetchColumn(),true,12,JSON_THROW_ON_ERROR);
        $state['queue']='';$state['failed']=$failed;
        $state['message']='新版本无法加载，已自动回滚至 '.$previous['version'].'。';
        $state['log']=array_slice([date('Y-m-d H:i:s').' · '.$state['message'],...($state['log']??[])],0,20);
        $save=$db->prepare('UPDATE settings SET value=? WHERE name=?');
        $save->execute([json_encode($state,JSON_THROW_ON_ERROR),HOTA_STATE]);
        $save->execute([json_encode($previous,JSON_THROW_ON_ERROR),HOTA_ACTIVE]);
        $db->exec('COMMIT');
        return true;
    } catch (Throwable) {$db->exec('ROLLBACK');return false;}
}

function deskServeAsset(string $root,string $name): never
{
    $types=['css'=>'text/css','js'=>'text/javascript','svg'=>'image/svg+xml','png'=>'image/png','webmanifest'=>'application/manifest+json'];
    $type=$types[pathinfo($name,PATHINFO_EXTENSION)]??null;
    $path=$root.'/public/'.$name;
    if (!$type || !preg_match('~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_.-]+$~D',$name) || !is_file($path)) {
        http_response_code(404);exit;
    }
    header('Content-Type: '.$type);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-cache');
    if (($_SERVER['REQUEST_METHOD']??'')!=='HEAD') {
        if (str_ends_with($name,'.webmanifest')) {
            $manifest=json_decode(file_get_contents($path),true,12,JSON_THROW_ON_ERROR);
            foreach ($manifest['icons'] as &$icon) $icon['src']='index.php?asset='.rawurlencode($icon['src']);
            echo json_encode($manifest,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        } else readfile($path);
    }
    exit;
}
