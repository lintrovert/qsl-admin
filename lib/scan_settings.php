<?php
declare(strict_types=1);

function aiKeyInput(#[SensitiveParameter] array $d): string
{
    $key=$d['api_key']??'';
    if (!is_string($key) || ($key!=='' && !preg_match('/^[!-~]{1,4096}$/D',$key))) {
        throw new DomainException('请只填写 API Key，不要包含空格、换行或 Bearer 前缀。');
    }
    return $key;
}

// 测试走与识卡相同的多模态请求和解析流程，不读取上传图片或台账。
function aiSample(): array
{
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
        throw new DomainException('生成测试样卡需要支持 PNG 的 PHP GD 扩展。');
    }
    $card=imagecreatetruecolor(340,122);
    imagefill($card,0,0,0xFFFFFF);
    imagefilledrectangle($card,0,0,339,31,0x16394D);
    imagestring($card,5,12,8,'TEST3B      QSL CARD      SAMPLE',0xFFFFFF);
    imagestring($card,5,12,41,'TO RADIO: TEST1A',0x16394D);
    imagestring($card,5,12,68,'UTC DATE    TIME   MHz     MODE',0x16394D);
    imagestring($card,5,12,91,'2024-01-15  03:45  14.074  FT8',0x16394D);
    $image=imagescale($card,1020,366,IMG_NEAREST_NEIGHBOUR);
    ob_start();
    try {imagepng($image);$bytes=ob_get_contents();}
    finally {ob_end_clean();}
    if (!$bytes) throw new DomainException('无法生成识卡测试图片。');
    return ['mime'=>'image/png','bytes'=>$bytes];
}

function aiTestConnection(PDO $db,string $provider,string $role,#[SensitiveParameter] array $d): string
{
    $key=aiKeyInput($d);
    $fresh=$key!=='';
    if (!$fresh) $key=aiProviderKey($provider,privateSettings($db,$provider));
    $config=aiConfig($db,$provider,$role,field($d,$role.'_model',160,true),$key);
    $start=microtime(true);
    if ($role==='scan') {
        $rows=scanRecognize($config,[aiSample()]);
        if (count($rows)!==1 || strtoupper($rows[0]['peer_call'])!=='TEST3B' || strtoupper($rows[0]['station_call'])!=='TEST1A') {
            throw new DomainException('模型已连接，但样卡呼号未正确识别，请核对模型的图片识别能力。');
        }
        $message='已正确识别合成样卡双方呼号';
    } else {
        $reply=agentReply($config,'这是一条连接测试。请在 JSON 的 answer 字段中仅填写 QSL-OK。',[]);
        if (!str_contains($reply['answer'],'QSL-OK')) throw new DomainException('已连接，但模型未返回预期的测试文本。');
        $message='已收到测试回复';
    }
    $milliseconds=max(1,(int)round((microtime(true)-$start)*1000));
    return '连接成功，'.$config['model_name'].' '.$message.'，耗时 '.$milliseconds.' 毫秒。'.($fresh?'本次输入的密钥尚未保存。':'');
}

function aiSettingsAction(PDO $db,array $user,#[SensitiveParameter] array $d): never
{
    mustAdmin($user);
    if (aiDemo()) throw new DomainException('演示版不接收真实密钥。');
    $provider=field($d,'provider',20,true);
    $service=aiProvider($provider);
    if ($provider!==field($_GET,'provider',20,true)) throw new DomainException('服务商已变化，请刷新后重试。');
    $operation=field($d,'operation',20,true);
    switch ($operation) {
        case 'test-agent':
        case 'test-scan':
            limitAttempts($db,'ai-test-'.$provider.'-'.$user['id'],5,600);
            $message=aiTestConnection($db,$provider,$operation==='test-agent'?'agent':'scan',$d);
            if (($d['ajax']??'')==='1') {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['message'=>$message],JSON_THROW_ON_ERROR);
                exit;
            }
            if (($d['api_key']??'')!=='') $message.='请重新填写密钥后保存。';
            break;
        case 'save':
            aiSaveProfile($db,$provider,$d);
            $message=$service['label'].' 设置已保存。';
            break;
        case 'clear':
            if (($d['confirm_clear']??'')!=='1') throw new DomainException('请确认清除该服务商的 API Key。');
            aiClearProfile($db,$provider);
            $message='已清除'.$service['label'].'的后台配置，原本使用它的功能已停用。';
            break;
        default: throw new DomainException('未知的模型设置操作。');
    }
    $_SESSION['ai_notice']=$message;
    go('scan-settings',['provider'=>$provider]);
}

function aiSettingsPage(PDO $db): void
{
    titleBlock('AI 模型设置','对话和识卡可以使用不同的服务商。切换后仅向所选服务发送请求。',linkTo('agent',COPILOT_NAME).linkTo('scan','AI 智能识卡'));
    if (aiDemo()) {
        notice('当前是本机样卡演示，不接收真实密钥。请到本机正式版填写和测试。如未启动，请运行 start-73desk.cmd。');
        echo '<p><a class="button" href="http://127.0.0.1:8093/index.php?view=scan-settings" target="_blank" rel="noopener noreferrer">打开本机正式版模型设置</a></p>';
        return;
    }
    $provider=field($_GET,'provider',20)?:'deepseek';
    $service=aiProvider($provider);
    $models=aiModels($db,$provider);
    $routes=aiRoutes($db);
    $params=['provider'=>$provider];
    echo '<script src="scan-settings.js" defer></script><nav class="section-nav" aria-label="模型服务商">';
    foreach (AI_PROVIDERS as $id=>$item) {
        echo '<a href="'.h(url('scan-settings',['provider'=>$id])).'"'.($id===$provider?' aria-current="page"':'').'>'.h($item['label']).'</a>';
    }
    echo '</nav>';
    if (!empty($_SESSION['ai_notice'])) {
        notice($_SESSION['ai_notice'],'success');unset($_SESSION['ai_notice']);
    }
    $broken=false;
    try {$saved=privateSettings($db,$provider);}
    catch (DomainException $e) {
        $saved=null;$broken=true;
        notice($e->getMessage().' 可恢复对应文件或重新填写密钥。','error');
    }
    $envKey=$provider==='bailian' && scanUsesDefaultModel() && (string)getenv('QSL_ADMIN_SCAN_API_KEY')!=='';
    $source=$broken?'无法读取':($saved?'已加密保存':($envKey?'服务器环境变量':'尚未填写'));
    echo '<div class="split"><div class="stack">';
    panel($service['label'],$service['key_hint'].' · '.parse_url($service['endpoint'],PHP_URL_HOST));
    echo formStart('ai-config','scan-settings',$params,$params,'stack ai-form')
        .'<div class="scan-line"><label for="api-key">API Key</label>'.badge($source,$saved?'success':'').'</div>'
        .'<input type="password" name="api_key" id="api-key" autocomplete="new-password" maxlength="4096" spellcheck="false" placeholder="'
        .($saved?'留空保留此服务商已保存的密钥':'请输入'.$service['label'].'的 API Key').'">';
    if ($envKey && !$saved && !$broken) notice('留空可测试服务器环境中的百炼密钥，首次保存后台配置请填写新密钥。');
    foreach (AI_ROLES as $role=>$label) {
        $options=[];
        foreach ($models as $id=>$entry) if ($entry[$role]) $options[$id]=$entry['name'];
        $model=$saved[$role.'_model']??$service['model'];
        if (!isset($options[$model])) $options=[''=>'原模型已不可用，请重新选择']+$options;
        $locked=$role==='scan' && !scanUsesDefaultModel();
        $active=$routes[$role]===$provider;
        echo '<div class="ai-choice"><div class="scan-line"><label><input type="checkbox" value="1" name="'.$role.'_enabled"'
            .($active?' checked':'').($locked?' disabled':'').'>用于 '.$label.'</label>'
            .'<button type="submit" name="operation" value="test-'.$role.'" class="secondary small">'.($role==='agent'?'测试对话':'测试识卡').'</button></div>'
            .choices($role.'_model',$role==='agent'?'对话模型':'识卡模型',$options,$model);
        if ($locked) echo '<small>识卡由服务器自定义接口管理，后台模型仅供测试。</small>';
        elseif (!$active && $routes[$role]) echo '<small>勾选并保存将替换当前的 '.h(aiProvider($routes[$role])['label']).'。</small>';
        echo '</div>';
    }
    echo '<p class="muted">测试对话只发送固定短句，测试识卡只发送虚构样卡。可能产生少量费用，测试不会保存设置。</p>'
        .'<p role="status" class="notice" data-test-result hidden></p>'
        .'<div class="actions"><button type="submit" name="operation" value="save">保存设置</button>'
        .'<a href="'.h($service['help']).'" rel="noopener noreferrer" target="_blank">获取 API Key 的说明</a></div></form></section>';
    if ($saved || $broken) {
        echo '<details><summary>清除'.$service['label'].'配置</summary>'.formStart('ai-config','scan-settings',$params,$params)
            .'<p>使用该服务商的功能会停用。其他服务商的密钥不受影响，云端密钥不会被撤销。</p>'
            .'<label><input type="checkbox" name="confirm_clear" value="1" required>确认清除后台保存的 API Key</label>'
            .'<div class="actions"><button class="danger" name="operation" value="clear">清除配置</button></div></form></details>';
    }
    echo '</div><aside class="stack">';
    panel('当前使用');
    foreach (AI_ROLES as $role=>$label) {
        try {
            $config=$role==='agent'?aiActiveConfig($db,$role):scanModelConfig($db);
            echo '<div class="ai-current"><div class="scan-line"><strong>'.$label.'</strong>'.badge('已启用','ok').'</div>'
                .'<p>'.h($config['label']??'自定义接口').'</p><small class="mono">'.h($config['model_name']??$config['model']).'</small></div>';
        } catch (DomainException $e) {
            echo '<div class="ai-current"><div class="scan-line"><strong>'.$label.'</strong>'.badge('未启用').'</div>';
            if ($routes[$role]) echo '<p>'.h($e->getMessage()).'</p>';
            echo '</div>';
        }
    }
    echo '</section>';
    panel('使用说明');
    echo '<p>密钥按服务商分别加密保存。留空只保留当前服务的密钥，切换服务商时需要对应的 API Key。</p>'
        .'<p>只有管理员能修改模型。工作人员发送卡面前仍需确认目标，模型失败不会自动切换服务商。</p>';
    echo '</section></aside></div>';
}
