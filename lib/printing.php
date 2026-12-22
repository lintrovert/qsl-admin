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

function labelBatch(PDO $db,int $id): array
{
    $row=one($db,'SELECT b.*,s.callsign station_call FROM label_batches b JOIN stations s ON s.id=b.station_id WHERE b.id=?',[$id]);
    if (!$row) throw new DomainException('没有找到该预打印批次。');
    return $row;
}

function openLabelRows(PDO $db,int $id): array
{
    return query($db,"SELECT code,position FROM label_issues WHERE batch_id=? AND state='reserved' ORDER BY position",[$id])->fetchAll();
}

function labelBatchStamp(array $rows): string
{
    return hash('sha256',implode('|',array_column($rows,'code')));
}

function reservePrivateLabels(PDO $db,array $d,int $actor): int
{
    $station=number($d['station_id']??0);
    $call=callsign($d['peer_call']??'');
    $date=checkedDate(field($d,'card_date',10,true));
    $direction=field($d,'direction',12,true);
    if (!in_array($direction,['in','out'],true)) throw new DomainException('请选择收发方向。');
    $qty=number($d['quantity']??0,9999); $each=number($d['cards_each']??0,9999);
    $notes=field($d,'notes',500); $key=requestKey($d);
    return atomic($db,static function() use ($db,$station,$call,$date,$direction,$qty,$each,$notes,$key,$actor) {
        $prior=one($db,'SELECT id FROM label_batches WHERE request_key=? AND actor_id=?',[$key,$actor]);
        if ($prior) return (int)$prior['id'];
        if (!one($db,'SELECT id FROM stations WHERE id=? AND active=1',[$station])) throw new DomainException('请选择正在托管的台站。');
        query($db,'INSERT INTO label_batches(station_id,peer_call,card_date,direction,quantity,cards_each,notes,request_key,actor_id,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)',[$station,$call,$date,$direction,$qty,$each,$notes,$key,$actor,timestamp()]);
        $id=(int)$db->lastInsertId();
        allocateLabelCodes($db,$call,$date,$qty,$id);
        return $id;
    });
}

function settlePrivateLabels(PDO $db,array $d): int
{
    $id=number($d['id']??0); $used=filter_var($d['used']??null,FILTER_VALIDATE_INT);
    $stamp=field($d,'batch_stamp',64,true);
    return atomic($db,static function() use($db,$id,$used,$stamp) {
        $b=labelBatch($db,$id);
        if ($used===false || $used<0 || $used>(int)$b['quantity']) throw new DomainException('请填写从 0 至本批预留枚数的实际用量。');
        if ($b['used']!==null) {
            if ((int)$b['used']===$used) return $id;
            throw new DomainException('这批标签已经核销，请刷新。');
        }
        $rows=openLabelRows($db,$id);
        if (count($rows)!==(int)$b['quantity'] || !hash_equals(labelBatchStamp($rows),$stamp)) throw new DomainException('预印编号已经变化，请按当前号码核对实物。');
        $insert=$db->prepare('INSERT INTO cards(station_id,peer_call,direction,card_date,quantity,qso_date,band,mode,recipient,address,postal,notes,status,tracking,code,created_at,updated_at,version,request_key) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?)');
        $assign=$db->prepare("UPDATE label_issues SET state='issued',card_id=? WHERE code=? AND state='reserved'");
        $now=timestamp();
        foreach (array_slice($rows,0,$used) as $r) {
            $insert->execute([$b['station_id'],$b['peer_call'],$b['direction'],$b['card_date'],$b['cards_each'],'','','','','','',$b['notes'],$b['direction']==='in'?'received':'draft','',$r['code'],$now,$now,bin2hex(random_bytes(16))]);
            $assign->execute([(int)$db->lastInsertId(),$r['code']]);
        }
        query($db,"UPDATE label_issues SET state='released' WHERE batch_id=? AND state='reserved'",[$id]);
        query($db,'UPDATE label_batches SET used=?,closed_at=? WHERE id=?',[$used,$now,$id]);
        return $id;
    });
}

function cardPrintJob(PDO $db,array $d): array
{
    $type=field($d,'type',12)?:'card';
    $id=$type==='scan'?field($d,'id',32,true):number($d['id']??0);
    $params=['type'=>$type,'id'=>$id];
    $kind=$type==='address'?'address':'card';
    $batch=null;
    $select='SELECT c.*,s.callsign station_call FROM cards c JOIN stations s ON s.id=c.station_id ';
    switch ($type) {
        case 'scan':
            $scan=scanBatch($db,(int)$_SESSION['uid'],$id);
            if (!$scan['result']) throw new DomainException('请先完成本批入账。');
            $rows=[];
            foreach (json_decode($scan['result'],true,16,JSON_THROW_ON_ERROR) as $cardId) {
                $rows[]=cardInfo($db,$cardId);
            }
            break;
        case 'card':
        case 'address':
            $rows=query($db,$select.'WHERE c.id=?',[$id])->fetchAll();
            break;
        case 'station':
            $peer=field($d,'peer_call',32);
            $args=[$id]; $where='WHERE c.station_id=?';
            if ($peer!=='') { $params['peer_call']=callsign($peer); $where.=' AND c.peer_call=?'; $args[]=$params['peer_call']; }
            $rows=query($db,$select.$where.' ORDER BY c.peer_call,c.card_date,c.id',$args)->fetchAll();
            break;
        case 'batch':
            $batch=labelBatch($db,$id);
            if ($batch['used']===null) {
                $kind='reserved';
                $rows=openLabelRows($db,$id);
                foreach ($rows as &$row) $row+=['peer_call'=>$batch['peer_call'],'station_call'=>$batch['station_call'],'quantity'=>$batch['cards_each'],'direction'=>$batch['direction'],'card_date'=>$batch['card_date']];
                unset($row);
            } else {
                $rows=query($db,$select.'JOIN label_issues i ON i.card_id=c.id WHERE i.batch_id=? ORDER BY i.position',[$id])->fetchAll();
            }
            break;
        case 'run':
            $run=one($db,'SELECT * FROM label_reprints WHERE id=?',[$id]);
            if (!$run) throw new DomainException('没有找到该次重印记录。');
            $kind=$run['kind'];
            if ($kind==='reserved') {
                $job=cardPrintJob($db,['type'=>'batch','id'=>$run['batch_id']]); $job['params']=$params;
                return $job;
            }
            $rows=query($db,$select.'JOIN label_reprint_cards r ON r.card_id=c.id WHERE r.reprint_id=? ORDER BY c.peer_call,c.card_date,c.id',[$id])->fetchAll();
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

function reissueCardLabels(PDO $db,array $d,int $actor): int
{
    $key=requestKey($d);
    return atomic($db,static function () use($db,$d,$actor,$key) {
        $prior=one($db,'SELECT id FROM label_reprints WHERE actor_id=? AND request_key=?',[$actor,$key]);
        if ($prior) return (int)$prior['id'];
        $job=cardPrintJob($db,$d);
        if (!hash_equals(printSignature($job),field($d,'signature',64,true))) throw new DomainException('记录或编号已更新，请刷新后核对。');
        query($db,'INSERT INTO label_reprints(request_key,actor_id,kind,batch_id) VALUES(?,?,?,?)',[$key,$actor,$job['kind'],$job['batch']['id']??null]);
        $run=(int)$db->lastInsertId();
        if ($job['kind']==='reserved') {
            $b=$job['batch'];
            query($db,"UPDATE label_issues SET state='retired' WHERE batch_id=? AND state='reserved'",[$b['id']]);
            allocateLabelCodes($db,$b['peer_call'],$b['card_date'],(int)$b['quantity'],(int)$b['id']);
        } else {
            $groups=[];
            foreach ($job['rows'] as $row) $groups[$row['peer_call'].'|'.$row['card_date']][]=$row;
            foreach ($groups as $rows) {
                $codes=allocateLabelCodes($db,$rows[0]['peer_call'],$rows[0]['card_date'],count($rows));
                foreach ($rows as $i=>$r) {
                    query($db,"UPDATE label_issues SET state='retired' WHERE code=? AND state='issued'",[$r['code']]);
                    query($db,'UPDATE cards SET code=?,updated_at=?,version=version+1 WHERE id=?',[$codes[$i],timestamp(),$r['id']]);
                    query($db,'INSERT INTO label_reprint_cards VALUES(?,?)',[$run,$r['id']]);
                }
            }
        }
        return $run;
    });
}

function printAction(PDO $db,array $user,array $d): never
{
    if (!in_array($user['role']??null,['admin','operator'],true)) throw new DomainException('请登录管理账号。');
    $actor=(int)$user['id'];
    match ($d['action']??'') {
        'label_reserve'=>go('labels',['id'=>reservePrivateLabels($db,$d,$actor)]),
        'label_settle'=>go('labels',['id'=>settlePrivateLabels($db,$d)]),
        'label_reissue'=>go('print',['type'=>'run','id'=>reissueCardLabels($db,$d,$actor)]),
        default=>throw new DomainException('无效的标签操作。'),
    };
}

function printDesk(PDO $db,array $user,array $d): void
{
    if (isset($_GET['id'])) {
        $batch=labelBatch($db,number($_GET['id'])); $id=(int)$batch['id'];
        $open=$batch['used']===null;
        $action=linkTo('labels','全部批次');
        if ($open || $batch['used']>0) $action.=linkTo('print',$open?'打印预留卡签':'打印已用卡签',['type'=>'batch','id'=>$id],'button');
        titleBlock('预打印批次 #'.$id,$batch['station_call'].' · 对方 '.$batch['peer_call'].' · '.$batch['card_date'],$action);
        panel($open?'核销实际用量':'已核销','预留 '.$batch['quantity'].' 枚，每枚登记 '.$batch['cards_each'].' 张。');
        if ($open) {
            echo formStart('label_settle','labels',['id'=>$id],['id'=>$id,'batch_stamp'=>labelBatchStamp(openLabelRows($db,$id))]);
            echo input('used','实际使用前几枚',$d['used']??'','type="number" min="0" max="'.(int)$batch['quantity'].'" required');
            echo '<p class="muted">仅使用的前段标签会生成卡片记录，其余纸签自动作废。</p>'.btn('确认用量并登记').'</form>';
        } else {
            echo '<p>已用 '.h($batch['used']).' 枚，作废 '.h($batch['quantity']-$batch['used']).' 枚。</p>';
        }
        echo '</section>';panel('本批标签');
        $count=(int)query($db,'SELECT COUNT(*) FROM label_issues WHERE batch_id=?',[$id])->fetchColumn();
        [, $offset]=pageOffset($count);
        echo '<div class="table-wrap"><table><thead><tr><th>顺序</th><th>纸签编号</th><th>状态</th></tr></thead><tbody>';
        $states=['reserved'=>'待使用','released'=>'尾签作废','issued'=>'已登记','retired'=>'换号作废'];
        foreach (query($db,'SELECT * FROM label_issues WHERE batch_id=? ORDER BY position,serial,revision LIMIT 25 OFFSET '.$offset,[$id]) as $r) {
            echo '<tr><td>'.h($r['position']).'</td><td>'.($r['card_id']?linkTo('card',$r['code'],['id'=>$r['card_id']],'mono'):h($r['code'])).'</td><td>'.h($states[$r['state']]).'</td></tr>';
        }
        echo '</tbody></table></div>'; pageLinks('labels',$count,['id'=>$id]); echo '</section>'; return;
    }
    titleBlock('标签打印','按托管台站预留卡签，贴签后登记实际用量。');
    echo '<div class="split"><div>';panel('预打印批次');
    $count=(int)$db->query('SELECT COUNT(*) FROM label_batches')->fetchColumn(); [, $offset]=pageOffset($count);
    echo '<div class="table-wrap"><table><thead><tr><th>托管台站 / 对方</th><th>卡片日期</th><th>枚数</th><th>状态</th></tr></thead><tbody>';
    foreach (query($db,'SELECT b.*,s.callsign station_call FROM label_batches b JOIN stations s ON s.id=b.station_id ORDER BY b.id DESC LIMIT 25 OFFSET '.$offset) as $b) {
        echo '<tr><td>'.linkTo('labels',$b['station_call'].' / '.$b['peer_call'],['id'=>$b['id']],'mono').'</td><td>'.h($b['card_date']).'</td><td>'.h($b['quantity']).'</td><td>'.h($b['used']===null?'待核销':'已用 '.$b['used'].' 枚').'</td></tr>';
    }
    echo '</tbody></table></div>'; if (!$count) emptyNote('目前没有预打印批次。');
    pageLinks('labels',$count); echo '</section>';
    $recorded=$db->query('SELECT s.id,s.callsign FROM stations s WHERE EXISTS(SELECT 1 FROM cards c WHERE c.station_id=s.id) ORDER BY s.callsign')->fetchAll(PDO::FETCH_KEY_PAIR);
    if ($recorded) {
        panel('按托管台站批量打印');
        echo '<form method="get" class="stack">'.hidden('view','print').hidden('type','station').'<div class="fields">';
        echo choices('id','托管台站',[''=>'选择台站']+$recorded,'','required').input('peer_call','限定对方呼号（选填）','','maxlength="32"');
        echo '</div>'.btn('预览台站卡签','secondary').'</form></section>';
    }
    echo '</div><aside>';panel('预留卡签');
    $stations=$db->query('SELECT id,callsign FROM stations WHERE active=1 ORDER BY callsign')->fetchAll(PDO::FETCH_KEY_PAIR);
    if (!$stations) {
        emptyNote('先添加一个托管台站即可预留卡签。'); echo linkTo('stations','管理台站');
    } else {
        echo formStart('label_reserve','labels',[],['request_key'=>$d['request_key']??bin2hex(random_bytes(16))]).'<div class="fields">';
        echo choices('station_id','托管台站',[''=>'选择台站']+$stations,(string)($d['station_id']??$_GET['station_id']??''),'required');
        echo input('peer_call','对方呼号',$d['peer_call']??'','required maxlength="32"');
        echo choices('direction','收发方向',['in'=>'收卡','out'=>'待寄卡'],$d['direction']??'in');
        echo input('card_date','卡片日期',$d['card_date']??date('Y-m-d'),'type="date" required');
        echo input('quantity','预打印枚数',$d['quantity']??50,'type="number" min="1" max="9999" required');
        echo input('cards_each','每枚卡签对应张数',$d['cards_each']??1,'type="number" min="1" max="9999" required');
        echo input('notes','备注',$d['notes']??'','maxlength="500"').'</div>'.btn('创建预打印批次').'</form>';
    }
    echo '</section></aside></div>';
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
    if ($job['params']['type']==='scan') $back=linkTo('scan','返回入账结果',['batch'=>$job['params']['id']],'button secondary small');
    elseif ($job['batch']) $back=linkTo('labels','返回批次',['id'=>$job['batch']['id']],'button secondary small');
    elseif (count($rows)===1) $back=linkTo('card','返回记录',['id'=>$rows[0]['id']],'button secondary small');
    else $back=linkTo('cards','返回台账',[],'button secondary small');
    echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.h($title).' · QSL管理员控制系统</title><link rel="stylesheet" href="app.css"><link rel="stylesheet" href="print-labels.css"><script defer src="vendor/qrcode-generator/qrcode.js"></script><script defer src="print-labels.js"></script></head><body>';
    echo '<header class="print-toolbar studio-toolbar"><div class="studio-heading"><div><span class="studio-kicker">QSL管理员控制系统</span><h1>'.h($title).'</h1></div>'.$back.'</div>';
    echo '<div class="studio-controls"><label>标签纸<select data-paper><option value="standard">'.($address?'100 × 70':'90 × 50').' mm</option>';
    if (!$address) echo '<option value="compact">60 × 40 mm · 300 dpi</option>';
    echo '<option value="wide">150 × 100 mm</option><option value="a5">A5 横向</option></select></label><span class="studio-count">'.count($rows).' 枚 · 实际大小 100%</span><button type="button" data-qsl-print disabled>打印 / 补打印</button></div>';
    echo '<details class="studio-reissue"><summary>换号重印</summary><div><p>换号会使本次预览的原编号失效。该记录的卡签和地址签共用新编号。</p>';
    echo formStart('label_reissue','labels',[],$job['params']+['signature'=>$signature,'request_key'=>bin2hex(random_bytes(16))],'inline-form').btn('作废旧号并生成新标签','danger small').'</form></div></details>';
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
