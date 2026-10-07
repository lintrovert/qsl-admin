<?php
declare(strict_types=1);

// Called inside the same write transaction as the card or its preprint batch.
function allocateLabelCodes(PDO $db,string $call,string $date,int $count,?int $batch=null): array
{
    $slots=query($db,"SELECT serial,MAX(revision)+1 revision FROM label_issues WHERE peer_call=? AND card_date=?
        GROUP BY serial HAVING SUM(state<>'released')=0 ORDER BY serial LIMIT ".(int)$count,[$call,$date])->fetchAll();
    $last=(int)query($db,'SELECT COALESCE(MAX(serial),0) FROM label_issues WHERE peer_call=? AND card_date=?',[$call,$date])->fetchColumn();
    while (count($slots)<$count) $slots[]=['serial'=>++$last,'revision'=>1];
    $stmt=$db->prepare('INSERT INTO label_issues(peer_call,card_date,serial,revision,code,state,batch_id,position) VALUES(?,?,?,?,?,?,?,?)');
    $codes=[];
    foreach ($slots as $pos=>$slot) {
        $revision=(int)$slot['revision'];
        $code=sprintf('%s-%s-%04d',$call,str_replace('-','',$date),$slot['serial']);
        if ($revision>1) $code.='-R'.$revision;
        $stmt->execute([$call,$date,$slot['serial'],$revision,$code,$batch===null?'issued':'reserved',$batch,$batch===null?null:$pos+1]);
        $codes[]=$code;
    }
    return $codes;
}

function allocateCardCode(PDO $db,string $call,string $date): string
{
    return allocateLabelCodes($db,$call,$date,1)[0];
}

function privateLabelStatus(PDO $db,string $code): string
{
    $entry=one($db,'SELECT state FROM label_issues WHERE code=?',[$code]);
    return match ($entry['state']??'') {
        'reserved'=>'此标签尚未核销，可在预打印批次中登记实际用量。',
        'released','retired'=>'该编号已作废，请检查当前有效纸签。',
        default=>'没有找到对应的卡片记录。',
    };
}

function cardPrintJob(PDO $db,array $d): array
{
    $type=field($d,'type',12)?:'card';
    $id=number($d['id']??0);
    $params=['type'=>$type,'id'=>$id];
    $kind=$type==='address'?'address':'card';
    $batch=null;
    $select='SELECT c.*,s.callsign station_call FROM cards c JOIN stations s ON s.id=c.station_id ';
    switch ($type) {
        case 'card':
        case 'address':
            $rows=query($db,$select.'WHERE c.id=?',[$id])->fetchAll();
            break;
        default: throw new DomainException('无效的标签种类。');
    }
    if (!$rows) throw new DomainException('当前范围没有可打印的有效标签。');
    if ($kind==='address' && (!$rows[0]['recipient'] || !$rows[0]['address'])) throw new DomainException('请在卡片记录中补齐收件人和邮寄地址。');
    return ['kind'=>$kind,'params'=>$params,'batch'=>$batch,'rows'=>$rows];
}

function printSignature(array $job): string
{
    $hash=hash_init('sha256',HASH_HMAC,$_SESSION['csrf']);
    hash_update($hash,json_encode([$job['kind'],$job['params']],JSON_THROW_ON_ERROR));
    foreach ($job['rows'] as $r) hash_update($hash,json_encode([$r['id']??0,$r['code'],$r['version']??0,$r['station_call']],JSON_THROW_ON_ERROR));
    return hash_final($hash);
}

function printCardPage(PDO $db,array $get): void
{
    $job=cardPrintJob($db,$get); $signature=printSignature($job);
    if (($get['check']??'')==='1') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['signature'=>$signature],JSON_THROW_ON_ERROR); return;
    }
    $address=$job['kind']==='address'; $reserved=$job['kind']==='reserved';
    $title=$address?'邮寄地址签':($reserved?'预打印卡签':'QSL 卡签');
    $rows=$job['rows'];
    if ($job['batch']) $back=linkTo('labels','返回批次',['id'=>$job['batch']['id']],'button secondary small');
    elseif (count($rows)===1) $back=linkTo('card','返回记录',['id'=>$rows[0]['id']],'button secondary small');
    else $back=linkTo('cards','返回台账',[],'button secondary small');
    echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.h($title).' · QSL管理员控制系统</title><link rel="stylesheet" href="app.css"><link rel="stylesheet" href="print-labels.css"><script defer src="vendor/qrcode-generator/qrcode.js"></script><script defer src="print-labels.js"></script></head><body>';
    echo '<header class="print-toolbar studio-toolbar"><div class="studio-heading"><div><span class="studio-kicker">QSL管理员控制系统</span><h1>'.h($title).'</h1></div>'.$back.'</div>';
    echo '<div class="studio-controls"><label>标签纸<select data-paper><option value="standard">'.($address?'100 × 70':'90 × 50').' mm</option>';
    if (!$address) echo '<option value="compact">60 × 40 mm · 300 dpi</option>';
    echo '<option value="wide">150 × 100 mm</option><option value="a5">A5 横向</option></select></label><span class="studio-count">'.count($rows).' 枚 · 实际大小 100%</span><button type="button" data-qsl-print disabled>打印 / 补打印</button></div>';
    echo '<p class="studio-status" data-print-status role="status" hidden></p></header><main class="print-sheet" data-label-signature="'.h($signature).'" data-check-url="'.h(url('print',$job['params']+['check'=>1])).'">';
    foreach ($rows as $row) {
        if ($address) {
            echo '<article class="print-label address-label"><p class="print-kicker">'.h($row['station_call']).' · QSL 邮寄地址</p><h2>'.h($row['recipient']).'</h2><p class="address-text">'.nl2br(h($row['address'])).'</p><p class="print-meta">'.h($row['peer_call'].'　'.$row['postal']).'</p><p class="print-code">'.h($row['code']).'</p></article>';
        } else {
            $direction=$row['direction']==='in'?'收卡':'发卡';
            echo '<article class="print-label card-label"><p class="print-kicker">'.h($row['station_call'].' · '.$direction).'</p><h2>'.h($row['peer_call']).'</h2><p class="print-meta">'.h($row['card_date'].' · '.$row['quantity'].' 张').($reserved?' · 预印 '.(int)$row['position']:'').'</p><div class="codes" data-code="'.h($row['code']).'"></div><p class="print-code">'.h($row['code']).'</p></article>';
        }
    }
    echo '</main></body></html>';
}
