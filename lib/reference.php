<?php
declare(strict_types=1);

const QSL_REFERENCE_STATUS = ['active'=>'受理','closed'=>'暂停或关闭','unavailable'=>'无卡局','verify'=>'需核实','redirect'=>'转交其他局'];

function callsign(mixed $raw): string
{
    $call=is_string($raw)?strtoupper(trim($raw)):'';
    if (!preg_match('~^(?=.{2,32}$)(?=.*[A-Z])(?=.*[0-9])[A-Z0-9]+(?:/[A-Z0-9]+)*$~D',$call)) {
        throw new DomainException('请填写完整呼号，可包含数字、字母及斜线。');
    }
    return $call;
}

function referenceHomeCall(string $call): string
{
    $parts=array_values(array_filter(explode('/',$call),static fn($part)=>preg_match('/^(?=.*[0-9])[A-Z0-9]{2,}[A-Z]$/D',$part)));
    return count($parts)===1?$parts[0]:$call;
}

function referenceBureaus(string $keyword,string $call,string $status): array
{
    static $entries=null;
    $entries??=json_decode(file_get_contents(dirname(__DIR__).'/data/bureaus.json'),true,512,JSON_THROW_ON_ERROR)['bureaus'];
    if ($status!=='' && !isset(QSL_REFERENCE_STATUS[$status])) throw new DomainException('服务状态无效。');
    $station=$call!==''?referenceHomeCall(callsign($call)):'';
    return array_values(array_filter($entries,static function($b) use($keyword,$station,$status) {
        if ($status!=='' && $status!==$b['status']) return false;
        $haystack=implode(' ',[$b['id'],$b['name'],$b['entity'],$b['entity_zh'],$b['recipient'],$b['contact'],implode(' ',$b['prefixes'])]);
        if ($keyword!=='' && mb_stripos($haystack,$keyword)===false) return false;
        if ($station==='') return true;
        foreach ($b['patterns'] as $pattern) if (preg_match('~'.$pattern.'~iD',$station)) return true;
        return false;
    }));
}

function referencePage(PDO $db,array $get): void
{
    $q=field($get,'q',100);$call=strtoupper(field($get,'call',32));$status=field($get,'status',14);
    $found=referenceBureaus($q,$call,$status);
    $directory=['q'=>$q,'call'=>$call,'status'=>$status];
    titleBlock('全球卡局目录','按国家、协会、前缀或呼号查找公开收件资料。');
    echo '<section class="panel stack" id="bureau-directory"><div class="panel-head"><h2>全球卡局目录</h2></div>';
    echo '<form method="get" action="index.php#bureau-directory" class="fields">'.hidden('view','reference');
    echo input('q','国家、协会或前缀',$q,'placeholder="JARL、日本、JA" maxlength="100"').input('call','匹配完整呼号',$call,'maxlength="32"')
        .choices('status','服务状态',[''=>'全部状态']+QSL_REFERENCE_STATUS,$status).btn('查卡局').'</form>';
    $total=count($found); echo '<p class="muted">共 '.h($total).' 条记录</p>';
    [, $offset]=pageOffset($total,15);
    foreach (array_slice($found,$offset,15) as $b) {
        echo '<article class="catalog-entry"><div class="actions"><h3>'.h(($b['entity_zh']?:$b['entity']).' · '.$b['id']).'</h3>'.badge(QSL_REFERENCE_STATUS[$b['status']]??'需核实',$b['status']==='active'?'ok':'warn').'</div>';
        echo '<p>'.h($b['name']).'</p>';
        if ($b['prefixes']) echo '<p class="mono">'.h(implode(' · ',$b['prefixes'])).'</p>';
        if ($b['address']!=='') echo '<div class="notice"><strong>'.h($b['recipient']?:$b['name']).'</strong><br>'.nl2br(h($b['address'])).'</div>';
        if ($b['contact']!=='' && $b['contact']!==$b['recipient']) echo '<p>公开联系人　'.h($b['contact']).'</p>';
        if ($b['notes']!=='') echo '<p class="muted">'.nl2br(h($b['notes'])).'</p>';
        echo '<small>核对日期　'.h($b['checked_at']).' · 来源　'.h(parse_url($b['source'],PHP_URL_HOST)).'</small></article>';
    }
    if (!$total) emptyNote('未查到匹配记录，可改用国家或协会名称查询。');
    pageLinks('reference',$total,$directory,15,'bureau-directory'); echo '</section>';
}
