<?php
declare(strict_types=1);
require dirname(__DIR__).'/lib/app.php';

function checkPrivate(bool $ok,string $why): void
{
    if (!$ok) throw new RuntimeException($why);
}

$dir=sys_get_temp_dir().'/qsl-settings-'.bin2hex(random_bytes(12));
if (!mkdir($dir,0700) || !putenv('QSL_ADMIN_DATA_DIR='.$dir)) throw new RuntimeException('无法创建隔离测试目录');
try {
    $db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec('CREATE TABLE settings(name TEXT PRIMARY KEY,value TEXT NOT NULL)');
    // 按旧版邮件设置格式制备密文，验证兼容读取及服务之间的隔离。
    $legacy=['enabled'=>true,'host'=>'mail.example.invalid','password'=>bin2hex(random_bytes(16))];
    $fileKey=random_bytes(32);
    file_put_contents($dir.'/smtp.key',$fileKey);
    $iv=random_bytes(12);$tag='';
    $body=openssl_encrypt(json_encode($legacy),'aes-256-gcm',$fileKey,OPENSSL_RAW_DATA,$iv,$tag,'qsl-admin:smtp');
    $blob=base64_encode($iv.$tag.$body);
    query($db,"INSERT INTO settings VALUES('smtp',?)",[$blob]);
    checkPrivate(smtpSettings($db)===$legacy,'旧邮件配置无法读取');

    foreach (['QSL管理员控制系统'=>'73Desk · 电波有信','测试电台'=>'测试电台'] as $name=>$expected) {
        storePrivateSettings($db,'smtp',['from_name'=>$name]+$legacy);
        checkPrivate(smtpSettings($db)['from_name']===$expected,'邮件发件人更名不正确');
        checkPrivate(privateSettings($db,'smtp')['from_name']===$name,'读取设置不应改写原记录');
    }
    storePrivateSettings($db,'smtp',$legacy);

    foreach (['ENDPOINT','MODEL','TIMEOUT'] as $key) putenv('QSL_ADMIN_SCAN_'.$key);
    putenv('QSL_ADMIN_SCAN_API_KEY=fixture-environment');
    putenv('QSL_ADMIN_SCAN_ENABLED=1');
    checkPrivate(scanModelConfig($db)['key']==='fixture-environment','未保留环境配置');
    // 升级前已经启用的百炼配置应保持识卡可用，不自动授权对话。
    storePrivateSettings($db,'bailian',['key'=>'fixture-admin','enabled'=>true]);
    checkPrivate(scanModelConfig($db)['key']==='fixture-admin','后台保存未生效');
    checkPrivate(aiRoutes($db)===['agent'=>'','scan'=>'bailian'],'旧配置的授权范围变化');
    checkPrivate(file_get_contents($dir.'/bailian.key')!==$fileKey && smtpSettings($db)===$legacy,'服务密钥未隔离');
    putenv('QSL_ADMIN_SCAN_ENDPOINT=http://127.0.0.1:9000/v1/chat/completions');
    putenv('QSL_ADMIN_SCAN_MODEL=fixture');
    checkPrivate(scanModelConfig($db)['key']==='fixture-environment','后台密钥用于自定义接口');
    putenv('QSL_ADMIN_SCAN_ENDPOINT');putenv('QSL_ADMIN_SCAN_MODEL');

    $models=['agent_model'=>SCAN_BAILIAN_MODEL,'scan_model'=>SCAN_BAILIAN_MODEL];
    aiSaveProfile($db,'bailian',['api_key'=>'','scan_enabled'=>'0']+$models);
    try {scanModelConfig($db);throw new RuntimeException('停用后不应回退到环境配置');}
    catch (DomainException) {}
    aiSaveProfile($db,'bailian',['api_key'=>'','scan_enabled'=>'1']+$models);
    checkPrivate(scanModelConfig($db)['key']==='fixture-admin','重新启用后应保留后台密钥');
    query($db,"UPDATE settings SET value=? WHERE name='bailian'",[$blob]);
    try {scanModelConfig($db);throw new RuntimeException('损坏配置未拦截');}
    catch (DomainException $e) {checkPrivate(str_contains($e->getMessage(),'解密'),'损坏密文未被识别');}
    aiSaveProfile($db,'bailian',['api_key'=>'fixture-replaced','scan_enabled'=>'1']+$models);
    checkPrivate(scanModelConfig($db)['key']==='fixture-replaced','无法重新保存密钥');
    aiStoreRoutes($db,['agent'=>'unavailable','scan'=>'bailian']);
    checkPrivate(aiRoutes($db)===['agent'=>'','scan'=>'bailian'],'不可用的服务不应影响其他用途');
    aiSaveProfile($db,'bailian',['api_key'=>'','scan_enabled'=>'1']+$models);
    checkPrivate(aiRoutes($db,true)['agent']==='unavailable','编辑其他用途覆盖了原选择');
    echo "通过：旧 SMTP 配置兼容、服务密钥隔离、自定义接口隔离、后台优先级及损坏配置处理。\n";
} finally {
    foreach (['smtp.key','bailian.key'] as $file) if (is_file($dir.'/'.$file)) unlink($dir.'/'.$file);
    rmdir($dir);
}
