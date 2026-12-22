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

function brandHead(string $title): string
{
    return '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        .'<title>'.h($title).' · '.h(APP_BRAND).'</title>'
        .'<meta name="application-name" content="'.h(APP_NAME).'">'
        .'<meta name="description" content="'.h(APP_BRAND).' · 业余无线电智能卡片管理系统">'
        .'<link rel="icon" type="image/svg+xml" href="73desk.svg"><link rel="stylesheet" href="app.css?v=73desk">';
}
