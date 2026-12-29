<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || $argc!==4) exit(1);
$dir=$argv[1];$scratch=$argv[2];
if (!is_file($scratch.'/manager.sqlite') || !putenv('QSL_ADMIN_DATA_DIR='.$scratch)) exit(1);
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['HTTP_HOST']='localhost';
$_SERVER['REMOTE_ADDR']='127.0.0.1';
$_GET=['view'=>'login'];
ob_start();
require $dir.'/lib/web.php';
$html=ob_get_clean();
if (http_response_code()>=400 || !str_contains($html,'73Desk') || !str_contains($html,'name="csrf"')
    || (int)$argv[3]!==DESK_SCHEMA || database()->query('PRAGMA quick_check')->fetchColumn()!=='ok') exit(1);
echo '73DESK_OK';
