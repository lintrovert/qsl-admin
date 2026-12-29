<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;

function hotaStage(array $meta,string $package): string
{
    $body=file_get_contents($package);
    if (strlen($body)!==$meta['bytes'] || !hash_equals($meta['sha256'],hash('sha256',$body))) throw new DomainException('下载后更新包发生变化。');
    $json=@gzdecode($body,64*1024*1024);
    if (!$json || strlen($json)>64*1024*1024) throw new DomainException('压缩包损坏或超出大小限制。');
    $files=json_decode($json,true,5,JSON_THROW_ON_ERROR);
    unset($json,$body);
    if (!is_array($files) || count($files)>1500) throw new DomainException('更新包文件数异常。');
    $build=json_decode((string)base64_decode($files['data/hota-build.json']??'',true),true);
    foreach (['app','domain','edition','version','channel','schema'] as $key) {
        if (($build[$key]??null)!==$meta[$key]) throw new DomainException('包内版本与签名清单不一致。');
    }
    foreach (['lib/app.php','lib/web.php','lib/brand.php','lib/hota.php','lib/runtime.php','lib/installer.php','lib/updates.php',
        'public/app.css','public/manifest.webmanifest','public/home-screen.js','public/73desk.svg','public/apple-touch-icon.png','schema.sql'] as $needed) {
        if (!isset($files[$needed])) throw new DomainException('更新包缺少必要组件。');
    }
    $dir=deskReleaseRoot($meta);
    $seen=[];
    foreach ($files as $file=>$encoded) {
        if (!is_string($file) || !hotaAllowedFile($file) || !is_string($encoded) || isset($seen[strtolower($file)])) {
            throw new DomainException('更新包中存在不允许的文件路径。');
        }
        $seen[strtolower($file)]=true;
        $raw=base64_decode($encoded,true);
        if ($raw===false) throw new DomainException('程序文件内容无效。');
        if (str_ends_with($file,'.php')) token_get_all($raw,TOKEN_PARSE);
        $path=$dir.'/'.$file;
        if (!is_dir(dirname($path)) && !mkdir(dirname($path),0700,true)) throw new DomainException('版本目录无法创建。');
        if (is_link($path)) throw new DomainException('程序文件路径异常。');
        if (is_file($path)) {
            if (hash_file('sha256',$path)!==hash('sha256',$raw)) throw new DomainException('已解包的版本与签名内容不一致。');
        } elseif (file_put_contents($path,$raw,LOCK_EX)!==strlen($raw)) throw new DomainException('写入新版本失败。');
    }
    return $dir;
}

function hotaMigrate(PDO $db,string $dir,int $to): void
{
    $from=(int)$db->query('PRAGMA user_version')->fetchColumn();
    if ($to<$from || $to>999) throw new DomainException('数据库版本不兼容。');
    for ($v=$from+1;$v<=$to;$v++) {
        $paths=glob($dir.'/migrations/'.sprintf('%03d-*.sql',$v));
        if (count($paths)!==1) throw new DomainException('缺少对应的数据库升级脚本。');
        $db->exec(file_get_contents($paths[0]));
        $db->exec('PRAGMA user_version='.$v);
    }
    if ($db->query('PRAGMA foreign_key_check')->fetch()) throw new DomainException('升级后数据关联检查失败。');
}

function hotaProbe(string $dir,string $backup,int $schema): void
{
    if (!function_exists('proc_open')) throw new DomainException('更新检查需要在命令行启用 proc_open。');
    $scratch=deskUpdates().'/probe-'.bin2hex(random_bytes(10));
    if (!mkdir($scratch,0700)) throw new DomainException('无法创建升级检查目录。');
    $dbFile=$scratch.'/manager.sqlite';
    try {
        if (!copy($backup,$dbFile)) throw new DomainException('无法复制数据快照。');
        $copy=new PDO('sqlite:'.$dbFile,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $copy->exec('PRAGMA foreign_keys=ON');
        atomic($copy,fn()=>hotaMigrate($copy,$dir,$schema));
        $copy=null;
        $check=proc_open([PHP_BINARY,DESK_ROOT.'/bin/health.php',$dir,$scratch,(string)$schema],
            [['null'],['pipe','w'],['null']],$pipes,null,null,['bypass_shell'=>true]);
        if (!$check) throw new DomainException('无法启动新版本检查进程。');
        $end=time()+40;
        while (($status=proc_get_status($check))['running'] && time()<$end) usleep(100000);
        if ($status['running']) proc_terminate($check);
        $output=stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($check);
        if ($status['running'] || $status['exitcode']!==0 || trim($output)!=='73DESK_OK') throw new DomainException('新版本启动检查失败。');
    } finally {
        unset($copy);
        foreach (glob($scratch.'/sessions/sess_*')?:[] as $sess) @unlink($sess);
        if (is_dir($scratch.'/sessions')) @rmdir($scratch.'/sessions');
        foreach (['','-wal','-shm','-journal'] as $ext) if (is_file($dbFile.$ext)) @unlink($dbFile.$ext);
        @rmdir($scratch);
    }
}

function hotaSwitch(PDO $db,array &$state,array $next,bool $revert=false): void
{
    $previous=deskActive($db);
    $dir=deskReleaseRoot($next);
    if (!is_file($dir.'/lib/web.php')) throw new DomainException('目标版本不完整。');
    $backupDir=deskUpdates().'/backups';
    if (!is_dir($backupDir) && !mkdir($backupDir,0700,true)) throw new DomainException('无法创建备份目录。');
    $backup=$backupDir.'/'.date('Ymd-His').'-'.bin2hex(random_bytes(6)).'.sqlite';
    $db->exec('VACUUM INTO '.$db->quote($backup));
    chmod($backup,0600);
    hotaProbe($dir,$backup,$next['schema']);
    $new=array_intersect_key($next,array_flip(['version','sha256','notes','channel','schema']));
    $new['installed']=time();
    if (!$revert) {
        unset($previous['previous']);
        $new['previous']=$previous;
    }
    $published=$state;
    $published['queue']='';$published['failed']='';$published['later']=0;
    $published['skip']=$revert?$previous['sha256']:'';
    hotaLog($published,($revert?'已回退到 ':'已升级至 ').$next['version'].'，数据库快照 '.basename($backup));
    // 版本指针与正式库迁移同时提交。任一步抛出异常均沿用旧版本。
    atomic($db,static function () use($db,$dir,$new,$published) {
        hotaMigrate($db,$dir,$new['schema']);
        query($db,'INSERT INTO settings(name,value) VALUES(?,?) ON CONFLICT(name) DO UPDATE SET value=excluded.value',
            [HOTA_ACTIVE,json_encode($new,JSON_THROW_ON_ERROR)]);
        hotaSave($db,$published);
    });
    $state=$published;
}

function hotaTick(PDO $db): void
{
    hotaLock(static function () use ($db) {
        $state=hotaRead($db);
        if (!hotaDue($state) || aiDemo()) return;
        $target=$state['queue'];
        try {
            if ($target==='revert') {
                $active=deskActive($db);
                if (!isset($active['previous']) || $active['previous']['schema']!==$active['schema']) throw new DomainException('没有兼容的上一版本。');
                hotaSwitch($db,$state,$active['previous'],true);
                return;
            }
            if (!$target) {
                hotaCheck($db,$state);
                hotaSave($db,$state);
                if ($state['policy']!=='auto' || $state['later']>time()) return;
                $meta=hotaVerify($state['envelope'],$state['channel']);
                if (!version_compare($meta['version'],deskActive($db)['version'],'>') ||
                    in_array($meta['sha256'],[$state['failed'],$state['skip']],true)) return;
                $target=$meta['sha256'];
            }
            $meta=hotaCandidate($db,$state,$target);
            hotaStage($meta,hotaDownload($meta));
            hotaSwitch($db,$state,$meta);
        } catch (Throwable $e) {
            $state['checked']=time();$state['queue']='';
            if ($target!=='') $state['failed']=$target;
            $reason=$e instanceof DomainException?$e->getMessage():'程序或数据库检查未通过。';
            hotaLog($state,($target?'升级失败，已回滚，仍运行 '.deskActive($db)['version'].'。':'检查失败。').$reason);
            hotaSave($db,$state);
        }
    });
}
