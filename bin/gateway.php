<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require dirname(__DIR__).'/lib/app.php';
require_once dirname(__DIR__).'/lib/gateway.php';

function serveDesk(): void
{
    global $argv;
    $port=number(getenv('QSL_ADMIN_PORT')?:8093,65535);
    $lock=fopen(dataDirectory().'/gateway.lock','c+');
    if (in_array('--stop',$argv,true)) {
        if ($lock && !flock($lock,LOCK_EX|LOCK_NB)) touch(dataDirectory().'/gateway.stop');
        return;
    }
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) {
        throw new DomainException('该数据目录已有网关运行，不能重复启动。');
    }
    if (is_file(dataDirectory().'/gateway.stop')) unlink(dataDirectory().'/gateway.stop');
    $db=database();$backend=null;
    if (in_array('--serve',$argv,true)) {
        $args=[PHP_BINARY];
        if (in_array('--gd',$argv,true)) array_push($args,'-d','extension=gd');
        array_push($args,'-S','127.0.0.1:'.$port,'-t',dirname(__DIR__).'/public');
        $backend=proc_open($args,[STDIN,STDOUT,STDERR],$pipes,null,null,['bypass_shell'=>true]);
        usleep(400000);
        if (!$backend || !proc_get_status($backend)['running']) throw new DomainException('本地 HTTP 服务没有启动，请检查端口。');
    }
    fwrite(STDOUT,'73Desk · http://127.0.0.1:'.$port."/  (Ctrl+C to stop)\n");
    gatewayRun($db,$port,$backend);
}

try {serveDesk();}
catch (Throwable $e) {
    fwrite(STDERR,($e instanceof DomainException?$e->getMessage():'73Desk 网关启动或运行失败，请检查运行环境和数据目录。')."\n");
    exit(1);
}
