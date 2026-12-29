<?php
declare(strict_types=1);

// 仅命令行网关加载本文件。管理页面只能保存配置，不能执行服务器命令。
function gatewayBind(string $host): string
{
    if ($host==='localhost') return '127.0.0.1';
    return filter_var(trim($host,'[]'),FILTER_VALIDATE_IP)?$host:'';
}

function gatewayConfig(#[SensitiveParameter] array $tls,int $backendPort,string $storage): array
{
    $host=trim($tls['host'],'[]');
    $match=['host'=>[$host]];
    $handlers=[];
    if ($tls['path']!=='/') {
        $prefix=rtrim(rawurldecode($tls['path']),'/');
        $match['path']=[$prefix.'/*'];
        $handlers[]=['handler'=>'rewrite','strip_path_prefix'=>$prefix];
    }
    $handlers[]=['handler'=>'reverse_proxy','upstreams'=>[['dial'=>'127.0.0.1:'.$backendPort]]];
    $server=['listen'=>[gatewayBind($tls['host']).':'.$tls['port']],
        'routes'=>[['match'=>[$match],'handle'=>$handlers,'terminal'=>true]]];
    if ($tls['mode']==='upload') {
        $server['automatic_https']=['disable'=>true];
        $server['tls_connection_policies']=[['default_sni'=>$host]];
        $certificates=['certificates'=>['load_pem'=>[['certificate'=>$tls['chain'],'key'=>$tls['key']]]]];
    } else {
        $issuer=['module'=>'acme','ca'=>'https://acme-v02.api.letsencrypt.org/directory'];
        if ($tls['email']!=='') $issuer['email']=$tls['email'];
        $certificates=['automation'=>['policies'=>[['subjects'=>[$host],'issuers'=>[$issuer]]]]];
    }
    return [
        'admin'=>['disabled'=>true,'config'=>['persist'=>false]],
        'storage'=>['module'=>'file_system','root'=>$storage],
        'apps'=>['http'=>['servers'=>['desk'=>$server]],'tls'=>$certificates]
    ];
}

function gatewayStatus(PDO $db,string $id,string $status,int $expires=0,string $mode='',int $port=0): void
{
    if ($status==='off') {
        query($db,"DELETE FROM settings WHERE name='tls_status'");
        return;
    }
    $data=compact('id','status','expires','mode','port')+['checked'=>time()];
    query($db,"INSERT INTO settings(name,value) VALUES('tls_status',?) ON CONFLICT(name) DO UPDATE SET value=excluded.value",
        [json_encode($data,JSON_THROW_ON_ERROR)]);
}

function gatewayBinary(): string
{
    $binary=getenv('QSL_ADMIN_CADDY')?:dirname(__DIR__).'/var/bin/caddy'.(PHP_OS_FAMILY==='Windows'?'.exe':'');
    if (!getenv('QSL_ADMIN_CADDY') && !is_file($binary) && PHP_OS_FAMILY!=='Windows') $binary='/usr/bin/caddy';
    return is_file($binary) && is_executable($binary)?(string)realpath($binary):'';
}

function gatewayPortAvailable(string $host,int $port): bool
{
    $addr=gatewayBind($host)?:'0.0.0.0';
    $socket=@stream_socket_server("tcp://$addr:$port",$error,$message,STREAM_SERVER_BIND);
    if (!$socket) return false;
    fclose($socket);
    return true;
}

function gatewayStart(#[SensitiveParameter] array $tls,int $backendPort,string $binary): mixed
{
    $storage=dataDirectory().'/certificates';
    if (!is_dir($storage) && !mkdir($storage,0700,true) && !is_dir($storage)) return false;
    $storage=realpath($storage);
    $json=json_encode(gatewayConfig($tls,$backendPort,$storage),JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    // 通过标准输入传递密钥，禁止管理端口和配置持久化。命令行与日志均不包含 PEM。
    $process=proc_open([$binary,'run','--config','-'],[['pipe','r'],['null'],['null']],$pipes,$storage,null,['bypass_shell'=>true]);
    if (!$process) return false;
    $sent=0;
    while ($sent<strlen($json)) {
        $n=@fwrite($pipes[0],substr($json,$sent,8192));
        if (!$n) break;
        $sent+=$n;
    }
    fclose($pipes[0]);
    if ($sent!==strlen($json)) {
        gatewayStop($process);
        return false;
    }
    return $process;
}

function gatewayStop(mixed &$process): void
{
    if (is_resource($process)) {
        if (proc_get_status($process)['running']) proc_terminate($process);
        proc_close($process);
    }
    $process=null;
}

function gatewayProbe(#[SensitiveParameter] array $tls): int
{
    // 只连接本机监听地址。公网证书检查受信任的证书链，上传的证书另以指纹固定。
    $address=gatewayBind($tls['host'])?:'127.0.0.1';
    $manual=$tls['mode']==='upload';
    $options=['peer_name'=>trim($tls['host'],'[]'),'SNI_enabled'=>true,'capture_peer_cert'=>true,
        'verify_peer'=>!$manual,'verify_peer_name'=>true];
    if ($manual) $options['peer_fingerprint']=['sha256'=>$tls['fingerprint']];
    $ctx=stream_context_create(['ssl'=>$options]);
    $stream=@stream_socket_client('tls://'.$address.':'.$tls['port'],$errno,$message,3,STREAM_CLIENT_CONNECT,$ctx);
    if (!$stream) return 0;
    try {
        stream_set_timeout($stream,3);
        $cert=stream_context_get_params($stream)['options']['ssl']['peer_certificate']??null;
        if (!$cert) return 0;
        $info=tlsCertificateInfo($cert,$tls['host']);
        $request='GET '.$tls['path']."73desk.svg HTTP/1.1\r\nHost: ".$tls['host'].':'.$tls['port']."\r\nConnection: close\r\n\r\n";
        if (@fwrite($stream,$request)!==strlen($request)) return 0;
        $reply=@stream_get_contents($stream,16384);
        if (!$reply || !preg_match('~^HTTP/1\.[01] 200 ~',$reply) || !str_contains($reply,'<svg')) return 0;
        return (int)$info['validTo_time_t'];
    } catch (DomainException) {return 0;}
    finally {fclose($stream);}
}

function gatewayRun(PDO $db,int $backendPort,mixed $backend=null): void
{
    $process=null;$id=null;$tls=null;$nextProbe=0;$failure='';
    $running=true;$updater=null;$nextUpdate=0;
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        foreach ([SIGINT,SIGTERM] as $signal) pcntl_signal($signal,static function () use (&$running) {$running=false;});
    }
    if (function_exists('sapi_windows_set_ctrl_handler')) {
        sapi_windows_set_ctrl_handler(static function () use (&$running) {$running=false;});
    }
    $cleanup=static function () use (&$process,&$backend,$db) {
        gatewayStop($process);
        gatewayStop($backend);
        try {gatewayStatus($db,'','off');} catch (Throwable) {}
    };
    register_shutdown_function($cleanup);
    while ($running && (!$backend || proc_get_status($backend)['running'])) {
        clearstatcache(true,dataDirectory().'/gateway.stop');
        if (is_file(dataDirectory().'/gateway.stop')) break;
        if (time()>=$nextUpdate && !aiDemo()) {
            $nextUpdate=time()+4;
            if (is_resource($updater) && !proc_get_status($updater)['running']) {
                proc_close($updater);$updater=null;
            }
            if (!$updater && hotaDue(hotaRead($db))) {
                $updater=proc_open([PHP_BINARY,DESK_ROOT.'/bin/hota.php'],[['null'],['null'],['null']],$pipes,null,null,['bypass_shell'=>true]);
            }
        }
        $wanted=tlsRequestId($db);
        if ($wanted!==$id) {
            gatewayStop($process);
            $id=$wanted;$tls=null;$failure='';$nextProbe=0;
            if ($id==='') gatewayStatus($db,'','off');
            else {
                try {
                    $tls=privateSettings($db,'site_tls');
                    if (!$tls || tlsRequestId($db)!==$id) continue;
                    $binary=gatewayBinary();
                    if (!$binary) $failure='missing';
                    elseif ($backendPort===$tls['port'] || !gatewayPortAvailable($tls['host'],$tls['port'])
                        || ($tls['mode']==='auto' && !gatewayPortAvailable($tls['host'],80))) $failure='busy';
                    else {
                        gatewayStatus($db,$id,'pending');
                        $process=gatewayStart($tls,$backendPort,$binary);
                        if (!$process) $failure='failed';
                    }
                } catch (DomainException) {$failure='unreadable';}
                catch (Throwable) {$failure='failed';}
            }
        }
        if ($process && !proc_get_status($process)['running']) {
            gatewayStop($process);$failure='failed';$nextProbe=0;
        }
        if ($id!=='' && time()>=$nextProbe) {
            $expires=$process?gatewayProbe($tls):0;
            $status=$failure?:($expires?'ready':'pending');
            if ($process && !$expires && $tls['mode']==='upload' && $tls['expires']<=time()) $status='expired';
            gatewayStatus($db,$id,$status,$expires,$tls['mode']??'',$tls['port']??0);
            $nextProbe=time()+($status==='pending'?2:10);
        }
        usleep(750000);
    }
}
