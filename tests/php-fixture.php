<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli' || ($argv[1]??'')!=='isolated' || !getenv('QSL_ADMIN_DATA_DIR') || file_exists(getenv('QSL_ADMIN_DATA_DIR'))) exit(1);
require dirname(__DIR__).'/legacy/php/lib/app.php';
$db=database();
atomic($db,function()use($db){
 createUser($db,['username'=>'tester','display_name'=>'迁移测试员','password'=>'migrate-demo-73'],'admin',null);
 query($db,"INSERT INTO stations(callsign,name,created_at) VALUES('TEST1A','测试台',?)",[timestamp()]);
 $id=recordCard($db,['station_id'=>1,'direction'=>'in','peer_call'=>'TEST3B','card_date'=>'2025-11-21','qso_date'=>'2025-11-21','quantity'=>2,'request_key'=>bin2hex(random_bytes(16))]);
 query($db,"INSERT INTO card_qsos(card_id,qso_date,mode) VALUES(?,?,'CW')",[$id,'2025-11-21']);
 storePrivateSettings($db,'bailian',['key'=>'synthetic-unit-credential','enabled'=>true,'scan_model'=>'qwen3.5-flash']);
 storePrivateSettings($db,'smtp',['enabled'=>false,'password'=>'synthetic-mail','host'=>'localhost']);
 query($db,"INSERT INTO settings(name,value) VALUES('site_url','https://radio.example.invalid/desk/')");
});
saveDirectorySettings('unit-operator','synthetic-directory');
