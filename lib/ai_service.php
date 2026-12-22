<?php
declare(strict_types=1);

const AI_ROLES=['agent'=>COPILOT_NAME,'scan'=>'AI 识卡'];

function aiDemo(): bool
{
    return getenv('QSL_ADMIN_SCAN_MODEL')==='local-sample-only';
}

function aiRoutes(PDO $db,bool $forUpdate=false): array
{
    $saved=one($db,"SELECT value FROM settings WHERE name='ai_routes'");
    if ($saved) {
        $routes=json_decode($saved['value'],true,4,JSON_THROW_ON_ERROR);
        // 当前版本不可用的服务暂停调用，编辑其他用途时保留原选择。
        $result=[];
        foreach (AI_ROLES as $role=>$label) {
            $provider=$routes[$role]??'';
            $result[$role]=is_string($provider) && ($forUpdate || isset(AI_PROVIDERS[$provider]))?$provider:'';
        }
        return $result;
    }
    // 首次升级保留已启用的百炼识卡。既有识卡授权不延伸到对话。
    $scan='';
    if (scanUsesDefaultModel()) {
        try {
            $old=privateSettings($db,'bailian');
            if ($old['enabled']??(getenv('QSL_ADMIN_SCAN_ENABLED')==='1' && (string)getenv('QSL_ADMIN_SCAN_API_KEY')!=='')) $scan='bailian';
        } catch (DomainException) {
            // 损坏的旧配置仍由百炼设置页处理，不能自动改用环境密钥。
            $scan='bailian';
        }
    }
    return ['agent'=>'','scan'=>$scan];
}

function aiProviderKey(string $provider,#[SensitiveParameter] ?array $profile): string
{
    if (!empty($profile['key'])) return $profile['key'];
    if ($provider==='bailian' && scanUsesDefaultModel()) return (string)getenv('QSL_ADMIN_SCAN_API_KEY');
    return '';
}

function aiConfig(PDO $db,string $provider,string $role,string $model,#[SensitiveParameter] string $key): array
{
    $service=aiProvider($provider);
    $entry=aiModel(aiModels($db,$provider),$model,$role);
    if ($key==='') throw new DomainException('请先填写'.$service['label'].'的 API Key。');
    if ($provider==='mimo' && preg_match('/^(?:tp|ttp)-/',$key)) throw new DomainException('请使用小米 MiMo 按量付费 API Key。');
    return scanConnectionConfig($service['endpoint'],$model,$key)+[
        'provider'=>$provider,'label'=>$service['label'],'model_name'=>$entry['name'],'json'=>$entry['json']
    ];
}

function aiActiveConfig(PDO $db,string $role): array
{
    $provider=aiRoutes($db)[$role];
    if (!$provider || aiDemo()) throw new DomainException('尚未启用 '.AI_ROLES[$role].'。');
    $profile=privateSettings($db,$provider);
    $model=$profile[$role.'_model']??aiProvider($provider)['model'];
    return aiConfig($db,$provider,$role,$model,aiProviderKey($provider,$profile))+['revision'=>$profile['revision']??''];
}

function aiSaveProfile(PDO $db,string $provider,#[SensitiveParameter] array $d): void
{
    $key=aiKeyInput($d);
    $service=aiProvider($provider);
    atomic($db,static function () use($db,$provider,$d,$key,$service) {
        $routes=aiRoutes($db,true);
        if ($key==='') $key=privateSettings($db,$provider)['key']??'';
        if ($key==='') throw new DomainException('首次保存时请填写'.$service['label'].'的 API Key。');
        if ($provider==='mimo' && preg_match('/^(?:tp|ttp)-/',$key)) throw new DomainException('请使用小米 MiMo 按量付费 API Key。');
        $profile=['key'=>$key,'revision'=>bin2hex(random_bytes(12))];
        $models=aiModels($db,$provider);
        foreach (AI_ROLES as $role=>$label) {
            $model=field($d,$role.'_model',160,true);
            aiModel($models,$model,$role);
            $profile[$role.'_model']=$model;
            $enabled=field($d,$role.'_enabled',1);
            if (!in_array($enabled,['','0','1'],true)) throw new DomainException('请核对启用状态。');
            if ($role==='scan' && !scanUsesDefaultModel()) {
                if ($enabled==='1') throw new DomainException('识卡由服务器环境配置，请先恢复默认接口。');
                continue;
            }
            if ($enabled==='1') $routes[$role]=$provider;
            elseif ($routes[$role]===$provider) $routes[$role]='';
        }
        storePrivateSettings($db,$provider,$profile);
        aiStoreRoutes($db,$routes);
    });
}

function aiStoreRoutes(PDO $db,array $routes): void
{
    query($db,"INSERT INTO settings(name,value) VALUES('ai_routes',?) ON CONFLICT(name) DO UPDATE SET value=excluded.value",
        [json_encode($routes,JSON_THROW_ON_ERROR)]);
}

function aiClearProfile(PDO $db,string $provider): void
{
    aiProvider($provider);
    atomic($db,static function () use ($db,$provider) {
        $routes=aiRoutes($db,true);
        foreach ($routes as $role=>$active) if ($active===$provider) $routes[$role]='';
        query($db,'DELETE FROM settings WHERE name=?',[$provider]);
        aiStoreRoutes($db,$routes);
    });
}
