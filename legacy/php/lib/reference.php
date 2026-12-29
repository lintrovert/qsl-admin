<?php
declare(strict_types=1);

// 工业和信息化部令第67号附件2。省名、后缀首字母区间、双字母数量、三字母数量。
const QSL_REFERENCE_DISTRICTS = [
    1=>[['北京','AX',624,16039]],
    2=>[['黑龙江','AH',208,5408],['吉林','IP',208,5408],['辽宁','QX',208,5223]],
    3=>[['天津','AF',156,4056],['内蒙古','GL',156,4056],['河北','MR',156,4056],['山西','SX',156,4054]],
    4=>[['上海','AH',208,5408],['山东','IP',208,5408],['江苏','QX',208,5223]],
    5=>[['浙江','AH',208,5408],['江西','IP',208,5408],['福建','QX',208,5223]],
    6=>[['安徽','AH',208,5408],['河南','IP',208,5408],['湖北','QX',208,5223]],
    7=>[['湖南','AH',208,5408],['广东','IP',208,5408],['广西','QX',208,5223],['海南','YZ',52,1352]],
    8=>[['四川','AF',156,4056],['重庆','GL',156,4056],['贵州','MR',156,4056],['云南','SX',156,4054]],
    9=>[['陕西','AF',156,4056],['甘肃','GL',156,4056],['宁夏','MR',156,4056],['青海','SX',156,4054]],
    0=>[['新疆','AF',156,4056],['西藏','GL',156,4056]],
];
const QSL_REFERENCE_SERIES = 'GHIDABCEFKLR';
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

function referenceRanges(string $series='G',string $zone='',string $province=''): array
{
    if (strlen($series)!==1 || !str_contains(QSL_REFERENCE_SERIES,$series)) throw new DomainException('请选择表内电台序列。');
    if ($zone!=='' && !isset(QSL_REFERENCE_DISTRICTS[$zone])) throw new DomainException('请选择有效分区。');
    $rows=[];
    foreach (QSL_REFERENCE_DISTRICTS as $district=>$regions) {
        if ($zone!=='' && (string)$district!==$zone) continue;
        foreach ($regions as [$region,$initials,$two,$three]) {
            if ($province!=='' && $region!==$province) continue;
            foreach ([5=>$two,6=>$three] as $length=>$count) {
                $stem='B'.$series.$district;
                $rows[]=['zone'=>(string)$district,'province'=>$region,'length'=>$length,'count'=>$count,
                    'from'=>$stem.$initials[0].str_repeat('A',$length-4),'to'=>$stem.$initials[1].str_repeat('Z',$length-4)];
            }
        }
    }
    return $rows;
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
    $zone=field($get,'zone',1);$province=field($get,'province',12);$series=field($get,'series',1)?:'G';
    $rows=referenceRanges($series,$zone,$province);
    $found=referenceBureaus($q,$call,$status);
    $zones=[''=>'全部分区'];$provinces=[''=>'全部省份'];
    foreach (QSL_REFERENCE_DISTRICTS as $district=>$regions) {
        $zones[$district]=$district.' 区';
        foreach ($regions as [$region]) $provinces[$region]=$region;
    }
    $filter=['zone'=>$zone,'province'=>$province,'series'=>$series];
    $directory=['q'=>$q,'call'=>$call,'status'=>$status];
    titleBlock('呼号与卡局目录','查询国内呼号分配号段和全球公开收件资料。');
    echo '<nav class="section-nav" aria-label="资料目录"><a href="#allocation-table">呼号分配表</a><a href="#bureau-directory">全球卡局目录</a></nav>';
    $directorySearch=($q!=='' || $call!=='' || $status!=='' || isset($get['page']));
    echo '<section class="panel"><details'.(!$directorySearch?' open':'').'><summary>呼号分配表</summary><div class="stack" id="allocation-table">';
    echo '<p class="muted">一般电台序列依次为 G、H、I、D、A、B、C、E、F、K、L，中继台和信标台使用 R。下表列出各省级地区的完整起止呼号。</p>';
    echo '<form method="get" action="index.php#allocation-table" class="fields">'.hidden('view','reference');
    foreach ($directory as $key=>$value) if ($value!=='') echo hidden($key,$value);
    echo choices('zone','分区',$zones,$zone).choices('province','省份',$provinces,$province)
        .choices('series','B 后字母',array_combine(str_split(QSL_REFERENCE_SERIES),str_split(QSL_REFERENCE_SERIES)),$series).btn('显示号段').'</form>';
    if (!$rows) emptyNote('当前分区和省份没有对应号段。');
    else {
        echo '<div class="table-wrap"><table><thead><tr><th scope="col">分区</th><th scope="col">省份</th><th scope="col">五位起止呼号</th><th scope="col">表列数量</th><th scope="col">六位起止呼号</th><th scope="col">表列数量</th></tr></thead><tbody>';
        foreach (array_chunk($rows,2) as [$short,$long]) echo '<tr><td>'.h($short['zone']).' 区</td><td>'.h($short['province']).'</td><td class="mono">'.h($short['from'].' – '.$short['to']).'</td><td>'.number_format($short['count']).'</td><td class="mono">'.h($long['from'].' – '.$long['to']).'</td><td>'.number_format($long['count']).'</td></tr>';
        echo '</tbody></table></div>';
    }
    echo '<p class="muted">依据工业和信息化部令第 67 号《业余无线电台管理办法》附件 2《业余无线电台呼号编制和核发要求》。</p></div></details></section>';
    echo '<section class="panel stack" id="bureau-directory"><div class="panel-head"><h2>全球卡局目录</h2></div>';
    echo '<form method="get" action="index.php#bureau-directory" class="fields">'.hidden('view','reference');
    foreach ($filter as $key=>$value) if ($value!=='') echo hidden($key,$value);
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
    pageLinks('reference',$total,$filter+$directory,15,'bureau-directory'); echo '</section>';
}
