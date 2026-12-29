<?php
declare(strict_types=1);

const APP_NAME='73Desk';
const APP_NAME_ZH='电波有信';
const APP_BRAND=APP_NAME.' · '.APP_NAME_ZH;
const APP_FULL_NAME=APP_NAME.' – Intelligent QSL Management System';
const APP_TAGLINE='让每一次通联，都有回音。';
const APP_TAGLINE_EN='Every Contact, A Lasting Memory.';
const COPILOT_NAME='73 Copilot';
const APP_CLIENT=APP_NAME.'/1.0';

function deskAsset(string $name): string
{
    if (!defined('DESK_ACTIVE_ID')) return h($name);
    return h('index.php?asset='.rawurlencode(explode('?',$name,2)[0]).'&v='.DESK_ACTIVE_ID);
}

function brandHead(string $title): string
{
    return '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
        .'<title>'.h($title).' · '.h(APP_BRAND).'</title>'
        .'<meta name="application-name" content="'.h(APP_NAME).'">'
        .'<meta name="theme-color" content="#112a40">'
        .'<meta name="mobile-web-app-capable" content="yes">'
        .'<meta name="apple-mobile-web-app-capable" content="yes">'
        .'<meta name="apple-mobile-web-app-title" content="'.h(APP_NAME).'">'
        .'<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">'
        .'<link rel="manifest" href="'.deskAsset('manifest.webmanifest').'">'
        .'<link rel="apple-touch-icon" sizes="180x180" href="'.deskAsset('apple-touch-icon.png').'">'
        .'<meta name="description" content="'.h(APP_BRAND).' · 业余无线电智能卡片管理系统">'
        .'<link rel="icon" type="image/svg+xml" href="'.deskAsset('73desk.svg').'"><link rel="stylesheet" href="'.deskAsset('app.css?v=73desk-home').'">';
}
