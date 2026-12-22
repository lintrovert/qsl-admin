<?php
declare(strict_types=1);

// 仅供测试进程通过 auto_prepend_file 加载。禁用实际的网络函数后才提供模拟响应。
if (PHP_SAPI!=='cli-server' || function_exists('curl_exec') || !getenv('QSL_BAILIAN_FIXTURE')) {
    throw new RuntimeException('请使用识卡测试启动器。');
} else {
    function curl_init(string $endpoint): object
    {
        $provider=match ($endpoint) {
            'https://dashscope.aliyuncs.com/compatible-mode/v1/chat/completions'=>'bailian',
            'https://api.deepseek.com/chat/completions'=>'deepseek',
            'https://api.xiaomimimo.com/v1/chat/completions'=>'mimo',
            default=>throw new RuntimeException('请求地址异常。')
        };
        return (object)['status'=>200,'provider'=>$provider];
    }

    function curl_setopt_array(object $handle,array $options): bool
    {
        $handle->options=$options;
        return true;
    }

    function curl_exec(object $handle): bool
    {
        $options=$handle->options;
        $provider=$handle->provider;
        $headers=$options[CURLOPT_HTTPHEADER];
        $payload=json_decode($options[CURLOPT_POSTFIELDS],true,32,JSON_THROW_ON_ERROR);
        $messages=$payload['messages'];
        $chat=is_string($messages[1]['content']);
        $url=$chat?'':$messages[1]['content'][1]['image_url']['url'];
        $probe=($_POST['operation']??'')==='test-scan';
        $expected=match ($provider) {
            'bailian'=>'qwen3.5-flash',
            'deepseek'=>'deepseek-flash','mimo'=>'mimo-v2.6-flash'
        };
        if ($payload['model']!==$expected || ($provider==='bailian')!==isset($payload['enable_thinking'])
            || ($provider==='deepseek')!== (($payload['thinking']['type']??'')==='disabled')
            || $payload['response_format']['type']!=='json_object' || (!$chat && count($messages[1]['content'])!==2)
            || !$options[CURLOPT_SSL_VERIFYPEER] || $options[CURLOPT_FOLLOWLOCATION]) {
            throw new RuntimeException('测试请求格式异常。');
        }
        if ($probe && $url!=='data:image/png;base64,'.base64_encode(aiSample()['bytes'])) {
            throw new RuntimeException('连接测试只能发送合成样卡。');
        }
        if (!$chat && !$probe && !str_starts_with($url,'data:image/jpeg;base64,')) throw new RuntimeException('真实识卡调用未采用已上传图片。');
        $auth=($provider==='mimo'?'api-key: ':'Authorization: Bearer ').getenv('QSL_BAILIAN_FIXTURE').($provider==='bailian'?'':'-'.$provider);
        if (!in_array($auth,$headers,true) || count($headers)!==3) {
            $handle->status=401;
            $body=['error'=>['message'=>'secret upstream text '.implode(' ',$headers)]];
        } elseif ($chat) {
            if (!str_contains($messages[0]['content'],'73Desk（电波有信）') || !str_contains($messages[0]['content'],'73 Copilot')) {
                throw new RuntimeException('助手身份与站点名称不一致。');
            }
            if (str_contains($options[CURLOPT_POSTFIELDS],'仅本地台站')) throw new RuntimeException('不应发送台账内容。');
            $answer=['answer'=>'QSL-OK <em>模拟回答</em>','next'=>'cards','call'=>'TEST3B'];
            $body=['choices'=>[['message'=>['content'=>json_encode($answer)]]]];
        } else {
            $row=['station_call'=>'TEST1A','peer_call'=>'TEST3B','qso_date'=>'2024-01-15','qso_time'=>'03:45','frequency'=>'14.074','mode'=>'FT8'];
            $body=['choices'=>[['message'=>['content'=>json_encode(['qsos'=>[$row]])]]]];
        }
        ($options[CURLOPT_WRITEFUNCTION])($handle,json_encode($body));
        return true;
    }

    function curl_errno(object $handle): int {return 0;}
    function curl_getinfo(object $handle,int $field): int {return $handle->status;}
}
