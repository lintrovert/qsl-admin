<?php
declare(strict_types=1);

function updateAction(PDO $db,array $user,array $d): never
{
    mustAdmin($user);
    if (aiDemo()) throw new DomainException('演示环境禁止升级。');
    $action=field($d,'task',12,true);
    if (in_array($action,['check','download','upgrade'],true)) limitAttempts($db,'hota-'.$user['id'],12,600);
    hotaLock(static function () use ($db,$d,$action) {
        $state=hotaRead($db);
        if ($state['queue']!=='' && $action!=='cancel') throw new DomainException('已有待执行的升级，请先取消或等待完成。');
        switch ($action) {
            case 'settings':
                $channel=field($d,'channel',12,true);
                $policy=field($d,'policy',12,true);
                if (!isset(HOTA_CHANNELS[$channel],HOTA_POLICIES[$policy])) throw new DomainException('请选择更新通道和更新方式。');
                if ($policy==='auto' && ($d['consent']??'')!=='1') throw new DomainException('请确认允许自动升级。');
                if ($state['channel']!==$channel) {
                    $state['envelope']='';$state['skip']='';$state['later']=0;$state['checked']=0;
                }
                $state['channel']=$channel;$state['policy']=$policy;
                $state['accept_push']=($d['accept_push']??'')==='1';
                hotaLog($state,'更新设置已保存 · '.HOTA_CHANNELS[$channel].' · '.HOTA_POLICIES[$policy]);
                break;
            case 'check':
                hotaCheck($db,$state);
                break;
            case 'cancel':
                $state['queue']='';$state['later']=time()+86400;
                hotaLog($state,'已取消待执行任务，24 小时内暂停自动安装。');
                break;
            case 'revert':
                $active=deskActive($db);
                if (!isset($active['previous']) || field($d,'hash',64,true)!==$active['sha256']) throw new DomainException('找不到可回退的版本。');
                if (($d['confirm']??'')!=='1') throw new DomainException('请先确认回退。');
                $state['queue']='revert';
                hotaLog($state,'已提交回退请求。');
                break;
            case 'download':
            case 'upgrade':
            case 'later':
            case 'skip':
                $meta=hotaCandidate($db,$state,field($d,'hash',64,true));
                if ($action==='download') {
                    hotaDownload($meta);
                    hotaLog($state,'已下载 '.$meta['version'].'，签名和摘要均已通过验证。');
                } elseif ($action==='upgrade') {
                    if (($d['confirm']??'')!=='1') throw new DomainException('请先确认升级。');
                    $state['queue']=$meta['sha256'];
                    hotaLog($state,'已提交升级至 '.$meta['version'].' 的请求。');
                } elseif ($action==='later') {
                    $state['later']=time()+86400;
                    hotaLog($state,'24 小时后再提醒。');
                } else {
                    $state['skip']=$meta['sha256'];
                    hotaLog($state,'已跳过 '.$meta['version'].'，仍可手动升级。');
                }
                break;
            default: throw new DomainException('未知更新操作。');
        }
        hotaSave($db,$state);
    });
    go('updates');
}

function hotaStatus(PDO $db): never
{
    $state=hotaRead($db);$active=deskActive($db);
    $notice='';
    if ($state['queue']!=='') $notice='73Desk 更新任务已提交，查看进度';
    elseif ($state['envelope']!=='' && $state['later']<=time()) {
        try {
            $meta=hotaCandidate($db,$state);
            if ($state['skip']!==$meta['sha256']) {
                $notice=$state['failed']===$meta['sha256']?'升级未完成，已保留原版本。查看详情':'73Desk '.$meta['version'].' 可用 · '.mb_substr($meta['notes'],0,92);
            }
        } catch (DomainException) {}
    }
    if (!$notice && ($active['installed']??0)>time()-86400) $notice='已升级至 '.$active['version'].' · '.mb_substr($active['notes'],0,92);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['notice'=>$notice,'pending'=>$state['queue']!=='','version'=>$active['version']],JSON_THROW_ON_ERROR);
    exit;
}

function updatesPage(PDO $db): void
{
    $state=hotaRead($db);$active=deskActive($db);
    titleBlock('系统更新','73Desk · 当前版本 '.$active['version'],linkTo('accounts','账号管理'));
    if (aiDemo()) {notice('演示环境禁止升级。');return;}
    echo '<script src="'.deskAsset('updates.js').'" defer></script>';
    if (!is_readable(hotaPublicKey())) notice('已预留更新源 '.HOTA_ORIGIN.'。请显式设置 QSL_ADMIN_HOTA_PUBLIC_KEY 为本程序发布公钥的绝对路径。','warn');
    if ($state['message']) notice($state['message'],$state['failed']?'warn':'');
    echo '<div class="split"><div class="stack">';
    panel('HOTA 在线更新',HOTA_CHANNELS[$state['channel']].' · '.($state['checked']?'上次检查 '.date('Y-m-d H:i',$state['checked']):'尚未检查'));
    if ($state['queue']!=='') {
        echo '<p data-pending>等待后台升级进程处理。若长时间没有变化，请检查启动器或服务器上的更新任务。</p>'
            .formStart('hota','updates',[],['task'=>'cancel']).btn('取消待执行任务','secondary').'</form>';
    } else {
        echo formStart('hota','updates',[],['task'=>'check']).btn('检查更新').'</form>';
        if ($state['envelope']) {
            try {
                $meta=hotaCandidate($db,$state);
                $file=hotaPackagePath($meta);
                $valid=is_file($file) && hash_file('sha256',$file)===$meta['sha256'];
                echo '<hr><h3>版本 '.h($meta['version']).' '.badge('验签通过','ok').'</h3>'
                    .'<p>'.h(date('Y-m-d',$meta['published'])).' · '.number_format($meta['bytes']/1024,1).' KB · '.($valid?'更新包已校验':'待下载').'</p>'
                    .'<h3>更新日志</h3><p>'.nl2br(h($meta['notes'])).'</p>';
                $fields=['hash'=>$meta['sha256']];
                echo '<div class="actions">'.formStart('hota','updates',[],['task'=>'upgrade']+$fields,'inline-form confirm-update')
                    .'<button type="submit" name="confirm" value="1">'.($valid?'确认升级':'一键下载并升级').'</button></form>';
                foreach (['download'=>'仅下载','later'=>'稍后提醒','skip'=>'跳过此版本'] as $task=>$label) {
                    if ($valid && $task==='download') continue;
                    echo formStart('hota','updates',[],['task'=>$task]+$fields,'inline-form').btn($label,'secondary small').'</form>';
                }
                echo '</div><p><small>升级影响全站。系统会再次验签、备份数据库并检查新版本，失败时保留原程序和数据。</small></p>';
            } catch (DomainException $e) {notice($e->getMessage());}
        }
    }
    echo '</section>';
    if ($active['notes']) {
        panel('当前版本更新日志',$active['version']);
        echo '<p>'.nl2br(h($active['notes'])).'</p>';
        if (isset($active['previous']) && $active['previous']['schema']===$active['schema'] && $state['queue']==='') {
            echo formStart('hota','updates',[],['task'=>'revert','hash'=>$active['sha256']],'stack confirm-update')
                .'<button class="secondary" name="confirm" value="1">回退至 '.h($active['previous']['version']).'</button></form>';
        }
        echo '</section>';
    }
    echo '</div><aside class="stack">';
    panel('更新偏好');
    echo formStart('hota','updates',[],['task'=>'settings'])
        .choices('channel','通道',HOTA_CHANNELS,$state['channel'])
        .choices('policy','更新方式',HOTA_POLICIES,$state['policy'])
        .'<p class="muted">定期模式每 6 小时检查一次。Beta 更新可能不稳定。切换通道不会自动降级。</p>'
        .'<label><input name="accept_push" type="checkbox" value="1"'.($state['accept_push']?' checked':'').'>接收发布端签名的更新日志推送</label>'
        .'<label><input name="consent" type="checkbox" value="1">允许自动安装所选通道的已签名版本</label>'
        .btn('保存更新设置','secondary').'</form>';
    if ($state['accept_push']) {
        echo '<p>签名通知接收地址</p><p class="mono" data-notify-address>'.h(homeScreenBase($db).HOTA_PUSH_PATH).'</p>';
    }
    echo '</section>';
    if ($state['log']) {
        panel('最近操作');
        echo '<ol>';
        foreach ($state['log'] as $item) echo '<li>'.h($item).'</li>';
        echo '</ol></section>';
    }
    echo '</aside></div>';
}
