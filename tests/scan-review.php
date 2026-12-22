<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/lib/common.php';
require_once dirname(__DIR__).'/lib/reference.php';
require_once dirname(__DIR__).'/lib/scan_review.php';
require_once dirname(__DIR__).'/lib/html.php';
require_once dirname(__DIR__).'/lib/desk.php';
require_once dirname(__DIR__).'/lib/scan_details.php';

function checkScan(bool $ok,string $why): void
{
    if (!$ok) throw new RuntimeException($why);
}

function invalidScanDetails(PDO $db,array $input): void
{
    try { saveScanDetails($db,$input); }
    catch (DomainException) { return; }
    throw new RuntimeException('应拒绝修改通联资料');
}

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON');
foreach (['schema.sql','print-schema.sql','migrations/002-member-recovery.sql','migrations/003-recovery-email.sql','migrations/004-scan.sql'] as $file) {
    $db->exec(file_get_contents(dirname(__DIR__).'/'.$file));
}
$db->exec("INSERT INTO stations(callsign,active,created_at) VALUES('TEST1A',1,'2020-01-01'),('TEST2B',1,'2020-01-01'),('TEST3C',0,'2020-01-01')");
$model=['station_call'=>' test1a ','peer_call'=>'test9z/p','qso_date'=>'2024-02-29','qso_time'=>'0730z',
    'frequency'=>'014.07400 MHz','band'=>'20 m','mode'=>'ft8','rst_sent'=>'+01','rst_received'=>'-12','reply'=>'pls'];
$result=scanReviewRows($db,['card:1'=>$model],true);
$row=$result['card:1'];
checkScan(!$row['errors'] && !$row['warnings'] && !$row['duplicates'],'有效记录误报');
checkScan($row['station_id']==='1' && $row['peer_call']==='TEST9Z/P' && $row['qso_time']==='07:30','台站匹配或时间格式错误');
checkScan($row['band']==='20m' && $row['frequency']==='14.074' && $row['mode']==='FT8' && $row['reply']==='PLS','字段规范化失败');
checkScan($row['rst_sent']==='+01' && $row['rst_received']==='-12','信号报告互换或符号、前导零丢失');
$wide=scanReviewRows($db,[['station_call'=>'ＴＥＳＴ１Ａ','mode'=>'ＦＴ８','qso_time'=>'０７：３０']+$model],true)[0];
checkScan(!$wide['errors'] && $wide['station_id']==='1' && $wide['mode']==='FT8' && $wide['qso_time']==='07:30','全角文字处理失败');
foreach (['TEST3C','TEST1A/P','B5/TEST1A/P','TEST5X',''] as $call) {
    $r=scanReviewRows($db,[['station_call'=>$call]+$model],true)[0];
    checkScan($r['station_id']==='' && $r['errors'],'误配托管台站 '.$call);
}
$r=scanReviewRows($db,[['uncertain'=>['station_call','rst_sent','unknown']]+$model],true)[0];
checkScan($r['station_id']==='' && str_contains(implode($r['warnings']),'发出报告'),'不确定字段没有提示');
$r=scanReviewRows($db,[['station_id'=>'2']+$r])[0];
checkScan($r['station_call']==='TEST2B' && !$r['errors'],'人工改台失败');
foreach ([
    ['station_id'=>'3'],['station_id'=>['1']],['peer_call'=>'TEST1A'],['peer_call'=>'BAD!'],['qso_date'=>'2023-02-29'],
    ['qso_date'=>'2999-02-01'],['qso_time'=>'24:00'],['qso_time'=>'07:60'],['band'=>'','frequency'=>''],['frequency'=>'0.000'],
    ['band'=>'14 MHz'],['frequency'=>'2.1.4'],['mode'=>'<script>'],['mode'=>''],['rst_sent'=>[]],['rst_received'=>'???'],['reply'=>'yes'],
] as $changes) {
    checkScan(!empty(scanReviewRows($db,[$changes+$row])[0]['errors']),'接受无效输入 '.json_encode($changes));
}
$partial=['frequency'=>'','qso_time'=>'','rst_sent'=>'599','rst_received'=>'5NN','reply'=>'TNX']+$row;
$pair=scanReviewRows($db,[$row,$partial]);
checkScan(!$pair[0]['errors'] && !$pair[1]['errors'] && $pair[0]['duplicates'] && $pair[1]['duplicates'],'同批疑似重复未提示');
$pair=scanReviewRows($db,[$row,['frequency'=>'14.0740','band'=>'20 M']+$row]);
checkScan($pair[0]['errors'] && $pair[1]['errors'],'同批相同通联未阻止');
$pair=scanReviewRows($db,[$row,['qso_time'=>'07:45']+$row]);
checkScan(!$pair[0]['errors'] && !$pair[1]['errors'] && !$pair[0]['duplicates'] && !$pair[1]['duplicates'],'不同时间的通联误报');

// 老台账可能只在波段栏写频率，发卡、其他台站和其他通联不得算成重复收卡。
foreach ([[1,'in','14.074 MHz','old'],[1,'in','14.080 MHz','other'],[2,'in','20 m','station'],[1,'out','20m','sent']] as [$id,$direction,$band,$code]) {
    query($db,"INSERT INTO cards(station_id,peer_call,direction,card_date,qso_date,band,mode,status,code,created_at,updated_at,request_key)
        VALUES(?,'TEST9Z/P',?,'2024-03-01','2024-02-29',?,'ft8',?,?,'2024-03-01','2024-03-01',?)",
        [$id,$direction,$band,$direction==='in'?'received':'draft',$code,$code]);
}
$r=scanReviewRows($db,[$row])[0];
checkScan(count($r['duplicates'])===1 && str_contains($r['duplicates'][0],'old'),'旧台账重复比对失败');
$db->exec("INSERT INTO card_qsos(card_id,qso_date,qso_time,frequency,band,mode,rst_sent,rst_received,reply)
    VALUES(1,'2024-02-28','07:30','14.074','20m','FT8','','','')");
$r=scanReviewRows($db,[['qso_date'=>'2024-02-28']+$row])[0];
checkScan(count($r['duplicates'])===1 && str_contains($r['duplicates'][0],'old'),'未检查同卡后续通联');
foreach ([['qso_time'=>'07:35'],['band'=>'40m'],['mode'=>'CW'],['peer_call'=>'TEST4X']] as $changes) {
    $r=scanReviewRows($db,[$changes+['qso_date'=>'2024-02-28']+$row])[0];
    checkScan(!$r['duplicates'],'已有不同通联误报重复');
}
$db->exec('UPDATE stations SET active=0 WHERE id=1');
checkScan(!empty(scanReviewRows($db,[$row])[0]['errors']),'未重新检查台站状态');

$_SESSION=['csrf'=>'test'];
$db->exec('UPDATE cards SET scan_imported=1 WHERE id=1');
$save=['action'=>'scan-details','id'=>'1','version'=>'1','qsos'=>[$row,['qso_date'=>'2024-02-28','qso_time'=>'18:23']+$row]];
invalidScanDetails($db,['id'=>'2','qsos'=>[$row]]+$save);
invalidScanDetails($db,['qsos'=>[$row]]+$save);
invalidScanDetails($db,['qsos'=>[$row,$row]]+$save);
invalidScanDetails($db,['qsos'=>[$row,['qso_time'=>'27:59']+$row]]+$save);
checkScan((int)cardInfo($db,1)['version']===1,'校验失败后版本变化');
checkScan(saveScanDetails($db,$save)===1,'保存同卡多条通联失败');
invalidScanDetails($db,$save);
$c=cardInfo($db,1);
checkScan($c['qso_time']==='07:30' && (int)$c['version']===2 && $c['code']==='old','首条通联或卡签更新错误');
ob_start(); scanCardDetails($db,$c,[]); $html=ob_get_clean();
checkScan(str_contains($html,'18:23') && str_contains($html,'qsos[1][rst_sent]') && str_contains($html,'07:30'),'卡片详情遗漏通联');
ob_start(); scanCardDetails($db,cardInfo($db,2),[]); $html=ob_get_clean();
checkScan($html==='','普通卡不应显示识卡表单');
$save['version']='2';
$save['qsos'][0]['frequency']='14.080';
invalidScanDetails($db,$save);
ob_start(); scanCardDetails($db,$c,$save); $html=ob_get_clean();
checkScan(str_contains($html,'allow_duplicate') && str_contains($html,'other'),'更正资料未显示重复提示');
checkScan(saveScanDetails($db,['allow_duplicate'=>'1']+$save)===1,'核实重复后更正失败');
echo "通过：托管台站匹配、字段规范化与校验、本批和已有台账查重、同卡多条通联查看和修改。\n";
