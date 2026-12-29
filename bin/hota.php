<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require dirname(__DIR__).'/lib/runtime.php';
try {
    $root=deskRuntimeRoot();
    require $root.'/lib/app.php';
    require $root.'/lib/installer.php';
    $db=database();
    if (hotaDue(hotaRead($db))) hotaTick($db);
} catch (Throwable $e) {
    fwrite(STDERR,"73Desk 更新任务未完成，请检查更新服务和数据目录。\n");
    exit(1);
}
