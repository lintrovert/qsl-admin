<?php
declare(strict_types=1);
require dirname(__DIR__).'/lib/app.php';

function checkBatch(bool $passed,string $why): void
{
    if (!$passed) throw new RuntimeException($why);
}

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON');
foreach (['schema.sql','print-schema.sql','migrations/002-member-recovery.sql','migrations/003-recovery-email.sql','migrations/004-scan.sql'] as $file) {
    $db->exec(file_get_contents(dirname(__DIR__).'/'.$file));
}
$db->exec("INSERT INTO users(username,display_name,password_hash,role) VALUES('fixture','样卡','fixture','operator')");
$db->exec("INSERT INTO stations(callsign,created_at) VALUES('TEST1A','2024-01-01')");
$_SESSION=['uid'=>1,'revision'=>1];
$id=bin2hex(random_bytes(16));
$items=[['photos'=>[0],'rows'=>[]],['photos'=>[1],'rows'=>[]]];
query($db,'INSERT INTO scan_batches(id,actor_id,expires,draft) VALUES(?,1,?,?)',[$id,time()+3600,json_encode(compact('items'))]);
query($db,"INSERT INTO scan_images(batch,photo,bytes) VALUES(?,0,'fixture'),(?,1,'fixture')",[$id,$id]);
$row=['selected'=>'1','station_id'=>'1','qso_date'=>'2024-01-02','band'=>'20m','mode'=>'FT8'];
$first=['peer_call'=>'TEST2A']+$row;
$second=['peer_call'=>'TEST3B']+$row;
$data=['card_date'=>'2024-01-15','complete'=>'1','rows'=>[[$first],[$second,['mode'=>'CW']+$second]]];
scanReview($db,scanBatch($db,1,$id),$data);
$confirmation=['version'=>'2','checked'=>'1','rows'=>[[['peer_call'=>'TEST4X']+$row]]];

// 第二张卡的附加通联写入失败时，首张卡、两枚编号和批次状态必须一起回滚。
$db->exec("CREATE TRIGGER fail_extra BEFORE INSERT ON card_qsos BEGIN SELECT RAISE(ABORT,'fixture'); END");
try {
    scanConfirm($db,1,$id,$confirmation);
    throw new RuntimeException('未触发模拟失败');
} catch (PDOException $e) {checkBatch(str_contains($e->getMessage(),'fixture'),'意外的数据库错误');}
foreach (['cards','card_qsos','label_issues'] as $table) checkBatch(!$db->query("SELECT count(*) FROM $table")->fetchColumn(),'事务残留 '.$table);
checkBatch($db->query('SELECT count(*) FROM scan_images')->fetchColumn()===2 && scanBatch($db,1,$id)['version']===2,'回滚后草稿不可重试');
$db->exec('DROP TRIGGER fail_extra');
scanConfirm($db,1,$id,$confirmation);
scanConfirm($db,1,$id,$confirmation);
$codes=$db->query('SELECT code FROM cards ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
checkBatch($codes===['TEST2A-20240115-0001','TEST3B-20240115-0001'],'重试或重放后卡签异常');
checkBatch(!$db->query('SELECT count(*) FROM scan_images')->fetchColumn(),'确认后未清理图像');
checkBatch($db->query('SELECT count(*) FROM card_qsos')->fetchColumn()===1 && !$db->query('PRAGMA foreign_key_check')->fetch(),'通联关联错误');
echo "通过：第二张卡写入失败回滚、草稿重试、确认表单隔离、卡签连续与重放保护。\n";
