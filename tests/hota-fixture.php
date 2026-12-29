<?php
declare(strict_types=1);
// 该测试进程已禁用真实 cURL，只允许读取本次测试的发布目录。
if (!getenv('DESK_HOTA_FIXTURE') || function_exists('curl_exec') || !in_array(PHP_SAPI,['cli','cli-server'],true)) {
    throw new RuntimeException('请使用 HOTA 隔离测试。');
} else {
    function curl_init(string $url): object
    {
        if (!preg_match('~^https://deckota\.npcteam\.com(/73desk/v1/[a-z]+/(?:beta|release)/(?:latest\.json|[a-f0-9]{64}\.73desk))$~D',$url,$m)) {
            throw new RuntimeException('更新地址不符合约定');
        }
        return (object)['file'=>getenv('DESK_HOTA_FIXTURE').$m[1],'status'=>200];
    }
    function curl_setopt_array(object $handle,array $options): bool
    {
        if (isset($options[CURLOPT_POSTFIELDS]) || isset($options[CURLOPT_HTTPHEADER]) || !$options[CURLOPT_SSL_VERIFYPEER]
            || $options[CURLOPT_FOLLOWLOCATION] || $options[CURLOPT_SSL_VERIFYHOST]!==2) throw new RuntimeException('请求验证异常');
        $handle->options=$options;
        return true;
    }
    function curl_exec(object $handle): bool
    {
        if (!is_file($handle->file)) {$handle->status=404;return false;}
        $body=file_get_contents($handle->file);
        return ($handle->options[CURLOPT_WRITEFUNCTION])($handle,$body)===strlen($body);
    }
    function curl_getinfo(object $handle,int $field): int {return $handle->status;}
}
