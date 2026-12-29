<?php
declare(strict_types=1);
foreach (['brand','common','html','reference','printing'] as $name) require_once dirname(__DIR__)."/lib/$name.php";

function checkPrint(bool $ok,string $why): void { if (!$ok) throw new RuntimeException($why); }
function invalidPrint(callable $work,string $why): void {
    try { $work(); } catch (DomainException) {return;} throw new RuntimeException($why);
}
function fixtureKey(): string {return bin2hex(random_bytes(16));}

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON');
$db->exec(file_get_contents(dirname(__DIR__).'/schema.sql'));
$db->exec(file_get_contents(dirname(__DIR__).'/print-schema.sql'));
$db->exec("INSERT INTO users(username,display_name,password_hash,role) VALUES('fixture','测试管理员','fixture','admin')");
$db->exec("INSERT INTO stations(callsign,name,created_at) VALUES('TEST1A','测试台一','2024-01-15'),('TEST2B','测试台二','2024-01-15')");
$_SESSION=['csrf'=>fixtureKey()];
$d=['station_id'=>'1','peer_call'=>'TEST3C','card_date'=>'2024-01-15','direction'=>'out','quantity'=>'50','cards_each'=>'2','request_key'=>fixtureKey()];
$b=reservePrivateLabels($db,$d,1);
checkPrint(reservePrivateLabels($db,$d,1)===$b,'duplicate reservation');
$reserved=openLabelRows($db,$b);
checkPrint(count($reserved)===50 && $reserved[0]['code']==='TEST3C-20240115-0001','initial labels');
checkPrint((int)$db->query('SELECT COUNT(*) FROM cards')->fetchColumn()===0,'reserved label counted as a card');
$settle=['id'=>$b,'used'=>'35','batch_stamp'=>labelBatchStamp($reserved)];
settlePrivateLabels($db,$settle); settlePrivateLabels($db,$settle);
checkPrint((int)$db->query("SELECT SUM(quantity) FROM cards WHERE station_id=1 AND status='draft'")->fetchColumn()===70,'settled wrong quantity or station');
checkPrint(str_contains(privateLabelStatus($db,$reserved[35]['code']),'作废'),'released label still valid');
$d['request_key']=fixtureKey();$d['station_id']='2';$d['quantity']='1';$d['direction']='in';
$b2=reservePrivateLabels($db,$d,1);
$r2=openLabelRows($db,$b2);
checkPrint($r2[0]['code']==='TEST3C-20240115-0036-R2','released sequential number');
$preJob=cardPrintJob($db,['type'=>'batch','id'=>$b2]);
$oldStamp=labelBatchStamp($r2);
$key=fixtureKey();
$run=reissueCardLabels($db,['type'=>'batch','id'=>$b2,'signature'=>printSignature($preJob),'request_key'=>$key],1);
invalidPrint(fn()=>settlePrivateLabels($db,['id'=>$b2,'used'=>1,'batch_stamp'=>$oldStamp]),'stale paper accepted');
$r2=openLabelRows($db,$b2);
checkPrint(cardPrintJob($db,['type'=>'run','id'=>$run])['rows'][0]['code']===$r2[0]['code'],'reserved reissue snapshot');
settlePrivateLabels($db,['id'=>$b2,'used'=>1,'batch_stamp'=>labelBatchStamp($r2)]);
$other=one($db,"SELECT * FROM cards WHERE station_id=2 AND status='received'");
checkPrint((int)$other['quantity']===2,'incoming card status');
$row=one($db,'SELECT * FROM cards WHERE station_id=1 ORDER BY id LIMIT 1');
query($db,'UPDATE cards SET recipient=?,address=?,postal=? WHERE id=?',['模拟收件人','模拟地址','001234',$row['id']]);
$addr=cardPrintJob($db,['type'=>'address','id'=>$row['id']]);
$input=['type'=>'address','id'=>$row['id'],'signature'=>printSignature($addr),'request_key'=>fixtureKey()];
$addressRun=reissueCardLabels($db,$input,1);
checkPrint(reissueCardLabels($db,$input,1)===$addressRun,'duplicate reissue');
$new=cardPrintJob($db,['type'=>'run','id'=>$addressRun]);
checkPrint($new['kind']==='address' && $new['rows'][0]['code']!==$row['code'],'address renumber');
checkPrint(cardPrintJob($db,['type'=>'card','id'=>$row['id']])['rows'][0]['code']===$new['rows'][0]['code'],'card and address not sharing new number');
checkPrint(count(cardPrintJob($db,['type'=>'batch','id'=>$b])['rows'])===35,'batch membership lost after reissue');
$batchJob=cardPrintJob($db,['type'=>'station','id'=>1]);
$run=reissueCardLabels($db,['type'=>'station','id'=>1,'request_key'=>fixtureKey(),'signature'=>printSignature($batchJob)],1);
$printed=cardPrintJob($db,['type'=>'run','id'=>$run]);
checkPrint(count($printed['rows'])===35 && array_unique(array_column($printed['rows'],'station_call'))===['TEST1A'],'batch scope');
checkPrint(one($db,'SELECT code FROM cards WHERE id=?',[$other['id']])['code']===$other['code'],'unrelated station changed');
$_GET=['id'=>$b]; ob_start(); printDesk($db,['id'=>1,'role'=>'admin'],[]); $html=ob_get_clean();
checkPrint(str_contains($html,'TEST1A') && str_contains($html,'已用 35 枚'),'batch UI');
ob_start(); printCardPage($db,['type'=>'run','id'=>$addressRun]); $print=ob_get_clean();
checkPrint(str_contains($print,'模拟地址') && str_contains($print,'<title>邮寄地址签 · 73Desk · 电波有信</title>') && str_contains($print,'<span class="studio-kicker">73Desk · 电波有信</span>'),'address preview');
checkPrint($db->query('PRAGMA foreign_key_check')->fetch()===false,'orphan foreign key');
echo "PASS: 50/35 reserve/settle, released sequence revision, stale preprint, address/card renumber, station isolation, batch membership and receipt printing\n";
