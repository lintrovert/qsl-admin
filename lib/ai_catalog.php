<?php
declare(strict_types=1);

const AI_PROVIDERS=[
    'bailian'=>['label'=>'阿里云百炼','model'=>SCAN_BAILIAN_MODEL,'endpoint'=>SCAN_BAILIAN_ENDPOINT,
        'help'=>'https://help.aliyun.com/zh/model-studio/get-api-key','key_hint'=>'百炼华北 2（北京）API Key'],
    'deepseek'=>['label'=>'DeepSeek 官方','model'=>'deepseek-flash','endpoint'=>'https://api.deepseek.com/chat/completions',
        'help'=>'https://api-docs.deepseek.com/zh-cn/','key_hint'=>'DeepSeek 开放平台 API Key'],
    'mimo'=>['label'=>'小米 MiMo','model'=>'mimo-v2.6-flash','endpoint'=>'https://api.xiaomimimo.com/v1/chat/completions',
        'help'=>'https://mimo.mi.com/platform/docs/zh-CN/quick-start/first-api-call','key_hint'=>'小米 MiMo 按量付费 API Key'],
];

function aiProvider(string $id): array
{
    return AI_PROVIDERS[$id]??throw new DomainException('请选择有效的模型服务商。');
}

function aiModels(PDO $db,string $provider): array
{
    $entries=match ($provider) {
        'bailian'=>[SCAN_BAILIAN_MODEL=>'Qwen3.5-Flash'],
        'deepseek'=>['deepseek-flash'=>'DeepSeek V4.1 Flash 1214','deepseek-v4-pro'=>'DeepSeek V4 Pro'],
        'mimo'=>['mimo-v2.6-flash'=>'MiMo-V2.6-Flash','mimo-v2.6-pro'=>'MiMo-V2.6-Pro','mimo-v2.6-pro-ultraspeed'=>'MiMo-V2.6-Pro-Ultraspeed'],
        default=>throw new DomainException('未知的模型服务商。')
    };
    $models=[];
    foreach ($entries as $id=>$name) {
        $models[$id]=['name'=>$name,'type'=>'chat','restricted'=>false,'agent'=>true,'scan'=>$id!=='deepseek-v4-pro','json'=>true];
    }
    return $models;
}

function aiModel(array $models,string $model,string $role): array
{
    if (!in_array($role,['agent','scan'],true) || empty($models[$model][$role])) {
        throw new DomainException($role==='scan'?'请重新选择支持卡面图片输入的模型。':'请选择可供站点调用的对话模型。');
    }
    return $models[$model];
}
