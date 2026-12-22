<?php
declare(strict_types=1);
require dirname(__DIR__).'/lib/app.php';

// The HTTP test runner supplies a new temporary directory. Never seed a deployed database.
$dir=getenv('QSL_ADMIN_DATA_DIR');
if (!$dir || !is_dir($dir) || is_file($dir.'/manager.sqlite')) throw new RuntimeException('Expected empty test location');
$old=new PDO('sqlite:'.$dir.'/manager.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$old->exec(file_get_contents(dirname(__DIR__).'/schema.sql'));
$old->exec(file_get_contents(dirname(__DIR__).'/print-schema.sql'));
$old->exec("INSERT INTO members(username,password_hash,callsign,status,created_at) VALUES('legacy','fixture','TEST1A','approved','2024-01-15')");
$old->exec("INSERT INTO stations(callsign,created_at) VALUES('TEST2B','2024-01-15')");
$old->exec("INSERT INTO cards(station_id,peer_call,direction,card_date,status,code,created_at,updated_at,request_key) VALUES(1,'TEST1A','in','2024-01-15','received','TEST1A-20240115-0001','2024-01-15','2024-01-15','test-record')");
$version=number($argv[1]??1,3);
if ($version>=2) {
    $old->exec(file_get_contents(dirname(__DIR__).'/migrations/002-member-recovery.sql'));
    $old->prepare('INSERT INTO member_recovery VALUES(1,?,?)')->execute([hash('sha256','existing fixture key'),time()+600]);
}
if ($version>=3) $old->exec(file_get_contents(dirname(__DIR__).'/migrations/003-recovery-email.sql'));
$old->exec('PRAGMA user_version='.$version);
$old=null;
sessionInit();
$_SESSION['member_id']=1; // Original v1 login contained only this ID and a CSRF token.
$db=database();$member=memberSession($db);
if ((int)$db->query('PRAGMA user_version')->fetchColumn()!==4 || $member['recovery_email']!=='' || $member['status']!=='approved'
    || $_SESSION['member_revision']!==1 || $db->query('SELECT code FROM cards')->fetchColumn()!=='TEST1A-20240115-0001') throw new RuntimeException('Upgrade or legacy login failed');
if ($version>=2 && $db->query('SELECT token_hash FROM member_recovery')->fetchColumn()!==hash('sha256','existing fixture key')) throw new RuntimeException('Existing recovery credential lost');
if ((int)$db->query('SELECT scan_imported FROM cards')->fetchColumn()!==0 || $db->query('SELECT count(*) FROM card_qsos')->fetchColumn()) throw new RuntimeException('Unexpected imported rows');
$key=atomic($db,fn()=>issueMemberKey($db,1,900));$pw=bin2hex(random_bytes(16));
$input=['username'=>'legacy','code'=>$key['code'],'new_password'=>$pw,'confirm_password'=>$pw];
$db->exec("CREATE TRIGGER fixture_abort BEFORE UPDATE OF password_hash ON members BEGIN SELECT RAISE(ABORT,'test failure'); END");
try {redeemMemberKey($db,$input);throw new RuntimeException('Expected simulated write failure');} catch (PDOException) {}
if (!(int)$db->query('SELECT count(*) FROM member_recovery')->fetchColumn() || !memberSession($db)) throw new RuntimeException('Reset did not roll back');
$db->exec('DROP TRIGGER fixture_abort');
redeemMemberKey($db,$input);
unset($_SESSION['member_revision']); // Another v1 browser returning for the first time since reset.
if (memberSession($db) || isset($_SESSION['member_id']) || $db->query('PRAGMA foreign_key_check')->fetch()) throw new RuntimeException('Legacy session not revoked');
echo "PASS: populated v$version migration to v4, legacy sessions, reset rollback and post-reset revocation\n";
