<?php
declare(strict_types=1);
ini_set('display_errors','0');
require dirname(__DIR__).'/lib/runtime.php';

try {
    $root=deskRuntimeRoot();
    if (isset($_GET['asset'])) {
        if (!is_string($_GET['asset'])) {http_response_code(400);exit;}
        deskServeAsset($root,$_GET['asset']);
    }
    require $root.'/lib/web.php';
} catch (Throwable $error) {
    if (!isset($_GET['asset']) && defined('DESK_ACTIVE_ID') && deskRecover(DESK_ACTIVE_ID)) {
        header('Location: index.php',true,303);
        exit;
    }
    http_response_code(503);
    header('Cache-Control: no-store');
    header('Content-Type: text/plain; charset=utf-8');
    echo '73Desk 暂时不可用，请联系管理员检查程序版本。';
}
