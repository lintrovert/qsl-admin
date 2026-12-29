<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/lib/scan_model.php';

function checkScanModel(bool $ok,string $why): void
{
    if (!$ok) throw new RuntimeException($why);
}

function invalidScanModel(callable $work,string $why): void
{
    try {$work();}
    catch (DomainException $e) {
        checkScanModel(!str_contains($e->getMessage(),'fixture-secret'),'错误信息泄露了私有数据');
        return;
    }
    throw new RuntimeException($why);
}

function scanFixtureResponse(string $content,string $reason='stop'): string
{
    return json_encode(['choices'=>[['finish_reason'=>$reason,'message'=>['content'=>$content]]]],JSON_THROW_ON_ERROR);
}

// 只验证进程内的配置和报文，始终使用虚构的凭据，不发出请求。
foreach (['ENABLED','ENDPOINT','MODEL','API_KEY','TIMEOUT'] as $key) putenv('QSL_ADMIN_SCAN_'.$key);
putenv('QSL_ADMIN_SCAN_API_KEY=fixture-secret');
invalidScanModel('scanModelConfig','识卡服务不应默认启用');
putenv('QSL_ADMIN_SCAN_ENABLED=1');
$bailian=scanModelConfig();
checkScanModel($bailian['endpoint']==='https://dashscope.aliyuncs.com/compatible-mode/v1/chat/completions'
    && $bailian['model']==='qwen3.5-flash' && $bailian['bailian'],'百炼默认配置错误');
putenv('QSL_ADMIN_SCAN_ENDPOINT=https://workspace-1.cn-beijing.maas.aliyuncs.com/compatible-mode/v1/chat/completions');
checkScanModel(scanModelConfig()['bailian'],'未识别百炼工作空间');
putenv('QSL_ADMIN_SCAN_ENDPOINT=https://model.example.invalid/v1/chat/completions');
invalidScanModel('scanModelConfig','自定义接口必须指定模型名称');
putenv('QSL_ADMIN_SCAN_MODEL=vision-test');
putenv('QSL_ADMIN_SCAN_API_KEY');
invalidScanModel('scanModelConfig','远程服务必须配置密钥');
putenv("QSL_ADMIN_SCAN_API_KEY=fixture-secret\r\nOther: header");
invalidScanModel('scanModelConfig','密钥不应允许换行');
putenv('QSL_ADMIN_SCAN_API_KEY=fixture-secret');
$config=scanModelConfig();
checkScanModel(!$config['local'] && $config['timeout']===45 && $config['key']==='fixture-secret','远程模型配置错误');
foreach (['http://model.example.invalid','http://127.0.0.1.invalid','http://127.0.0.1@model.example.invalid',
    'https://user:fixture-secret@model.example.invalid','https://model.example.invalid/?key=fixture-secret',
    'https://model.example.invalid/#fixture-secret','file:///tmp',''] as $url) {
    putenv('QSL_ADMIN_SCAN_ENDPOINT='.$url);
    invalidScanModel('scanModelConfig','识卡服务接受了无效地址');
}
putenv('QSL_ADMIN_SCAN_API_KEY');
foreach (['127.0.0.1','[::1]'] as $host) {
    putenv('QSL_ADMIN_SCAN_ENDPOINT=http://'.$host.':9000/v1/chat/completions');
    checkScanModel(scanModelConfig()['local'],'回环模型配置失败');
}
foreach (['0','abc','121'] as $timeout) {
    putenv('QSL_ADMIN_SCAN_TIMEOUT='.$timeout);
    invalidScanModel('scanModelConfig','超时设置未校验');
}

$png='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aZ1kAAAAASUVORK5CYII=';
$image=['mime'=>'image/png','bytes'=>base64_decode($png,true),'name'=>'fixture-secret.png'];
$payload=json_decode(scanModelRequest($bailian,[$image]),true,16,JSON_THROW_ON_ERROR);
checkScanModel($payload['enable_thinking']===false && $payload['response_format']['type']==='json_object','未指定百炼 JSON 输出');
$request=scanModelRequest($config,[$image,$image]);
$data=json_decode($request,true,16,JSON_THROW_ON_ERROR);
$content=$data['messages'][1]['content'];
checkScanModel(!isset($data['enable_thinking']) && !isset($data['response_format']),'自定义接口收到百炼专属参数');
checkScanModel($data['model']==='vision-test' && !str_contains($request,'fixture-secret'),'请求中出现文件名或密钥');
checkScanModel(count($content)===3 && $content[1]['image_url']['url']==='data:image/png;base64,'.$png && $content[1]===$content[2],'双面图片未正确编码');
invalidScanModel(fn()=>scanModelRequest($config,[$image,$image,$image]),'单卡图片超量');
invalidScanModel(fn()=>scanModelRequest($config,[['mime'=>'image/svg+xml']+$image]),'不支持的图片格式');

$qso=['station_call'=>'TEST1A','peer_call'=>'TEST3B/P','qso_date'=>'2024-01-15','qso_time'=>'03:45','frequency'=>14.074,'mode'=>'FT8',
    'rst_sent'=>'-05','rst_received'=>'+01','reply'=>'PLS','uncertain'=>['rst_sent','unknown'],'note'=>'fixture-secret'];
$second=['frequency'=>null,'mode'=>['nested'],'qso_time'=>"04:12\nother",'band'=>str_repeat('a',65),'uncertain'=>[]]+$qso;
$json=json_encode(['qsos'=>[$qso,$second]],JSON_THROW_ON_ERROR);
$rows=scanModelRows(scanFixtureResponse("```json\n$json\n```"));
checkScanModel(count($rows)===2 && $rows[0]['frequency']==='14.074' && $rows[0]['rst_received']==='+01'
    && $rows[0]['uncertain']===['rst_sent'] && !isset($rows[0]['note']),'通联字段提取错误');
checkScanModel($rows[1]['mode']==='' && $rows[1]['band']==='' && $rows[1]['frequency']==='' && $rows[1]['qso_time']===''
    && $rows[1]['uncertain']===['qso_time','band','mode'],'格式异常字段未留空');
foreach (['fixture-secret','{"choices":{}}',scanFixtureResponse('fixture-secret'),scanFixtureResponse($json,'length'),
    scanFixtureResponse('{"qsos":[]}'),scanFixtureResponse('{"qsos":[{}]}'),scanFixtureResponse('{"qsos":[1]}'),
    scanFixtureResponse(json_encode(['qsos'=>array_fill(0,9,$qso)]))] as $invalid) {
    invalidScanModel(fn()=>scanModelRows($invalid),'无效识卡结果未被拒绝');
}
echo "通过：模型配置、双面图片编码、多条通联、格式异常与错误脱敏。\n";
