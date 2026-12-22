<?php
declare(strict_types=1);

const SCAN_FIELD_NAMES = [
    'station_call'=>'本方呼号','peer_call'=>'对方呼号','qso_date'=>'通联日期','qso_time'=>'通联时间',
    'frequency'=>'频率','band'=>'波段','mode'=>'模式','rst_sent'=>'发出报告','rst_received'=>'收到报告','reply'=>'回卡意愿',
];

function scanStation(array &$row,array $stations,bool $fromModel): void
{
    $id=$row['station_id']??'';
    $row['station_id']='';
    if (!$fromModel) {
        if ((is_string($id) || is_int($id)) && isset($stations[$id])) {
            $row['station_id']=(string)$id;
            $row['station_call']=$stations[$id];
        }
        return;
    }

    $call=$row['station_call'];
    if ($call==='' || in_array('station_call',$row['uncertain'],true)) return;
    $exact=array_search($call,$stations,true);
    if ($exact!==false) {
        $row['station_id']=(string)$exact;
        return;
    }
    // 移动台的原呼号仅用于提示，避免多台站之间误归档。
    $home=referenceHomeCall($call);
    $possible=array_filter($stations,static fn($s)=>referenceHomeCall($s)===$home);
    $row['warnings'][]=$possible?'请核实移动呼号，可能的台站为 '.implode('、',$possible).'。':'本方呼号未匹配在管台站。';
}

function scanBand(string $value): string
{
    if (!preg_match('/^(\d{1,6}(?:\.\d{1,4})?) *(m|cm|mm|km)$/iD',trim($value),$m) || (float)$m[1]<=0) return '';
    return (float)$m[1].strtolower($m[2]);
}

function scanCleanRow(array $row,array $stations,bool $fromModel): array
{
    $row['errors']=$row['warnings']=$row['duplicates']=[];
    $uncertain=is_array($row['uncertain']??null)?$row['uncertain']:[];
    $row['uncertain']=[];
    foreach (SCAN_FIELD_NAMES as $key=>$label) {
        try {
            $value=strtoupper(trim(mb_convert_kana(field($row,$key,64),'as','UTF-8')));
            if (strpbrk($value,"\t\n")!==false) throw new DomainException();
            $row[$key]=$value;
        } catch (DomainException) {
            $row[$key]='';
            $row['errors'][]=$label.'输入无效。';
        }
        if (in_array($key,$uncertain,true)) $row['uncertain'][]=$key;
    }
    if ($row['uncertain']) {
        $labels=array_map(static fn($key)=>SCAN_FIELD_NAMES[$key],$row['uncertain']);
        $row['warnings'][]='请对照原图核实'.implode('、',$labels).'。';
    }
    scanStation($row,$stations,$fromModel);
    if ($row['station_id']==='') $row['errors'][]='请选择在管台站。';
    try {
        $row['peer_call']=callsign($row['peer_call']);
        if ($row['peer_call']===$row['station_call']) $row['errors'][]='本方和对方呼号不能相同。';
    } catch (DomainException) {
        $row['errors'][]='请填写完整的对方呼号。';
    }
    try {
        checkedDate($row['qso_date']);
        if ($row['qso_date']>gmdate('Y-m-d') || str_starts_with($row['qso_date'],'0000')) {
            throw new DomainException();
        }
    } catch (DomainException) {
        $row['errors'][]='请核实通联日期（UTC），不能晚于今日。';
    }
    if ($row['qso_time']!=='') {
        if (preg_match('/^([01]\d|2[0-3]):?([0-5]\d)(?: ?(?:UTC|Z))?$/D',$row['qso_time'],$m)) {
            $row['qso_time']=$m[1].':'.$m[2];
        } else $row['errors'][]='请使用 UTC 24 小时制填写时间，例如 08:30。';
    }
    if ($row['frequency']!=='') {
        $freq=preg_replace('/ *MHZ$/D','',$row['frequency']);
        if (preg_match('/^\d{1,10}(?:\.\d{1,9})?$/D',$freq) && (float)$freq>0) {
            $freq=preg_replace('/^0+(?=\d)/','',$freq);
            $row['frequency']=str_contains($freq,'.')?rtrim(rtrim($freq,'0'),'.'):$freq;
        } else $row['errors'][]='请用正数填写频率（MHz），例如 14.074。';
    }
    if ($row['band']!=='') {
        $band=scanBand($row['band']);
        if ($band==='') $row['errors'][]='请填写带单位的波段，例如 20m 或 70cm。';
        else $row['band']=$band;
    } elseif ($row['frequency']==='') $row['errors'][]='请填写波段或频率。';
    if (!preg_match('~^(?=.*[A-Z])[A-Z0-9][A-Z0-9 +./()-]{0,23}$~D',$row['mode']) || in_array($row['mode'],['N/A','UNKNOWN','NULL'],true)) {
        $row['errors'][]='请填写模式，例如 CW、SSB 或 FT8。';
    }
    foreach (['rst_sent','rst_received'] as $key) {
        if ($row[$key]!=='' && !preg_match('/^(?:[1-5][1-9N][1-9N]?(?:\+\d{0,2})?|R?[+-]\d{1,2})(?: ?DB)?$/D',$row[$key])) {
            $row['errors'][]=SCAN_FIELD_NAMES[$key].'格式有误，例如 59、599 或 -12。';
        }
    }
    if (!in_array($row['reply'],['','PLS','TNX'],true)) $row['errors'][]='回卡意愿请选择 PLS、TNX 或留空。';
    return $row;
}

// 台账旧记录可能缺少时间、频率，或只在波段栏写有频率。仅在有依据时排除重复。
function scanSimilarQso(array $a,array $b): bool
{
    foreach (['mode','qso_time'] as $key) {
        if ($a[$key]!=='' && $b[$key]!=='' && $a[$key]!==strtoupper(trim($b[$key]))) return false;
    }
    $band=scanBand($b['band']);
    if ($a['band']!=='' && $band!=='' && $a['band']!==$band) return false;
    $freq=$b['frequency'];
    if ($freq==='' && preg_match('/^(\d+(?:\.\d+)?) *mhz$/iD',trim($b['band']),$m)) $freq=$m[1];
    return $a['frequency']==='' || $freq==='' || (float)$a['frequency']===(float)$freq;
}

function scanReviewRows(PDO $db,array $rows,bool $fromModel=false,int $editingCard=0): array
{
    // 已入账卡片可以更正历史通联，停用台站仍不可新建记录。
    $stations=query($db,'SELECT id,callsign FROM stations WHERE active=1 OR id=(SELECT station_id FROM cards WHERE id=?)',[$editingCard])->fetchAll(PDO::FETCH_KEY_PAIR);
    $matches=$db->prepare("SELECT c.code,c.qso_time,c.band,c.frequency,c.mode FROM cards c
        WHERE c.station_id=:station AND c.peer_call=:peer AND c.direction='in' AND c.qso_date=:day AND c.id<>:editing
        UNION ALL SELECT c.code,q.qso_time,q.band,q.frequency,q.mode FROM cards c JOIN card_qsos q ON q.card_id=c.id
        WHERE c.station_id=:station AND c.peer_call=:peer AND c.direction='in' AND q.qso_date=:day AND c.id<>:editing");
    $review=[];$groups=[];
    foreach ($rows as $id=>$input) {
        $row=scanCleanRow(is_array($input)?$input:[],$stations,$fromModel);
        $review[$id]=$row;
        if ($row['errors']) continue;
        $matches->execute(['station'=>$row['station_id'],'peer'=>$row['peer_call'],'day'=>$row['qso_date'],'editing'=>$editingCard]);
        foreach ($matches as $existing) {
            if (scanSimilarQso($row,$existing)) $review[$id]['duplicates'][]='可能与已收卡签 '.$existing['code'].' 重复。';
        }
        $group=$row['station_id'].'|'.$row['peer_call'].'|'.$row['qso_date'];
        foreach ($groups[$group]??[] as $otherId) {
            $other=$review[$otherId];
            if (!scanSimilarQso($row,$other)) continue;
            $same=$row['qso_time']===$other['qso_time'] && $row['band']===$other['band']
                && $row['frequency']===$other['frequency'] && $row['mode']===$other['mode'];
            $target=$same?'errors':'duplicates';
            $message=$same?'本批有相同通联，请修改或只选一条。':'本批有相似通联，请核实是否重复。';
            if ($editingCard) $message=$same?'同一卡片上的通联不能重复。':'卡片上有相似通联，请核实是否重复。';
            $review[$id][$target][]=$review[$otherId][$target][]=$message;
        }
        $groups[$group][]=$id;
    }
    foreach ($review as $id=>$row) {
        foreach (['duplicates','errors'] as $key) $review[$id][$key]=array_values(array_unique($row[$key]));
    }
    return $review;
}
