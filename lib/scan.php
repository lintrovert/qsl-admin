<?php
declare(strict_types=1);
require_once __DIR__.'/scan_upload.php';

function scanBatch(PDO $db,int $actor,string $id): array
{
    $b=one($db,'SELECT * FROM scan_batches WHERE id=? AND actor_id=? AND expires>?',[$id,$actor,time()]);
    if (!$b) {http_response_code(404);throw new DomainException('批次不存在或已过期。');}
    $b['draft']=json_decode($b['draft'],true,32,JSON_THROW_ON_ERROR);
    return $b;
}

function scanVersion(array $batch,array $d): void
{
    if ($batch['result']!=='' || number($d['version']??0)!==(int)$batch['version']) {
        throw new DomainException('批次已变化，请刷新页面再核对。');
    }
}

function scanStore(PDO $db,array $b,array $draft): void
{
    $change=query($db,'UPDATE scan_batches SET draft=?,version=version+1,reading_until=0 WHERE id=? AND actor_id=? AND version=? AND expires>?',
        [json_encode($draft,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$b['id'],$b['actor_id'],$b['version'],time()]);
    if (!$change->rowCount()) throw new DomainException('批次已变化或已过期，请刷新后重试。');
}

function scanRead(PDO $db,array $batch,array $d): bool
{
    if (($d['consent']??'')!=='1') throw new DomainException('请先确认允许将卡面发送至所列模型服务。');
    $config=scanModelConfig($db);
    if (scanModelTarget($config)!==($d['target']??'')) throw new DomainException('模型或接口已变化，请刷新并重新核对发送目标。');
    $draft=$batch['draft'];
    $i=field($d,'item',1,true);
    if (!isset($draft['items'][$i]) || !scanPending($draft,(int)$i)) {
        throw new DomainException('仅可识别待处理的卡片。');
    }
    limitAttempts($db,'scan-read-'.$batch['actor_id'],80,600);
    $item=&$draft['items'][$i];
    $images=[];
    foreach ($item['photos'] as $photo) {
        $bytes=query($db,'SELECT bytes FROM scan_images WHERE batch=? AND photo=?',[$batch['id'],$photo])->fetchColumn();
        if (!$bytes) throw new DomainException('图片已失效，请重新上传。');
        $images[]=['mime'=>'image/jpeg','bytes'=>$bytes];
    }
    // 同一批次的并发请求只放行一次，不在数据库写事务中等待模型。
    $now=time();
    $claim=query($db,'UPDATE scan_batches SET reading_until=? WHERE id=? AND actor_id=? AND version=? AND expires>? AND reading_until<=?',
        [$now+$config['timeout']+10,$batch['id'],$batch['actor_id'],$batch['version'],$now,$now]);
    if (!$claim->rowCount()) throw new DomainException('此批次正在识别或状态已变化，请稍后刷新。');
    try {
        $item['rows']=scanRecognize($config,$images);
        $item['error']='';
        unset($draft['review'],$draft['edits'][$i]);
    } catch (DomainException $e) {
        $item['error']=$e->getMessage();
    }
    scanStore($db,$batch,$draft);
    return $item['error']==='';
}

function scanPending(array $draft,int $i): bool
{
    if ($draft['items'][$i]['rows']) return false;
    foreach ($draft['edits'][$i]??[] as $row) {
        if (array_filter($row,static fn($v)=>$v!=='' && $v!==false && $v!==[])) return false;
    }
    return true;
}

// 表单只接受本批已有图片的通联字段。卡片归组、方向、数量均由服务端决定。
function scanEdits(array $items,mixed $inputs): array
{
    if (!is_array($inputs)) throw new DomainException('请勾选需要登记的通联。');
    $edits=[];
    foreach ($inputs as $i=>$group) {
        if (!isset($items[$i]) || !is_array($group)) throw new DomainException('卡片序号无效。');
        foreach ($group as $j=>$row) {
            if (!is_int($j) || $j<0 || $j>=8 || !is_array($row)) throw new DomainException('每张卡最多 8 条通联。');
            $entry=['station_id'=>field($row,'station_id',16),'selected'=>($row['selected']??'')==='1'];
            foreach (SCAN_FIELD_NAMES as $key=>$label) {
                if ($key!=='station_call') $entry[$key]=field($row,$key,64);
            }
            $entry['uncertain']=$items[$i]['rows'][$j]['uncertain']??[];
            $edits[$i][$j]=$entry;
        }
    }
    return $edits;
}

function scanSelected(PDO $db,array $edits): array
{
    $rows=[];
    foreach ($edits as $i=>$group) {
        foreach ($group as $j=>$row) if ($row['selected']) $rows[$i.'-'.$j]=$row;
    }
    if (!$rows) throw new DomainException('请勾选需要登记的通联。');
    $groups=[];
    foreach (scanReviewRows($db,$rows) as $key=>$row) {
        [$i,$j]=explode('-',$key);
        if ($row['errors']) throw new DomainException('第 '.($i+1).' 张卡，第 '.($j+1).' 条通联。'.implode(' ',$row['errors']));
        $first=$groups[$i][0]??null;
        if ($first && ($row['station_id']!==$first['station_id'] || $row['peer_call']!==$first['peer_call'])) {
            throw new DomainException('第 '.($i+1).' 张卡的本方或对方呼号不一致，请核对图片和通联。');
        }
        $groups[$i][]=$row;
    }
    ksort($groups);
    return $groups;
}

function scanReview(PDO $db,array $batch,array $d): void
{
    if (($d['complete']??'')!=='1') throw new DomainException('未收到完整的校对表，请检查 PHP 的 max_input_vars 或减少批次大小。');
    $draft=$batch['draft'];
    $draft['edits']=scanEdits($draft['items'],$d['rows']??null);
    if (($d['save_only']??'')==='1') {
        unset($draft['review']);
        $draft['card_date']=field($d,'card_date',10);
        scanStore($db,$batch,$draft);
        return;
    }
    $draft['card_date']=checkedDate(field($d,'card_date',10,true));
    if ($draft['card_date']>date('Y-m-d') || str_starts_with($draft['card_date'],'0000')) {
        throw new DomainException('请填写有效的收卡登记日期，不能晚于今天。');
    }
    $draft['review']=scanSelected($db,$draft['edits']);
    foreach ($draft['review'] as $rows) {
        foreach ($rows as $row) if ($row['qso_date']>$draft['card_date']) throw new DomainException('收卡登记日期不能早于通联日期。');
    }
    scanStore($db,$batch,$draft);
}

function scanDuplicates(array $groups): bool
{
    foreach ($groups as $rows) foreach ($rows as $row) if ($row['duplicates']) return true;
    return false;
}

function scanRecord(PDO $db,array $rows,string $date): int
{
    $first=$rows[0];
    $id=recordCard($db,[
        'request_key'=>bin2hex(random_bytes(16)),'station_id'=>$first['station_id'],'peer_call'=>$first['peer_call'],
        'direction'=>'in','quantity'=>'1','card_date'=>$date,'qso_date'=>$first['qso_date'],'band'=>$first['band'],'mode'=>$first['mode']
    ]);
    query($db,'UPDATE cards SET scan_imported=1,qso_time=?,frequency=?,rst_sent=?,rst_received=?,reply=? WHERE id=?',
        [$first['qso_time'],$first['frequency'],$first['rst_sent'],$first['rst_received'],$first['reply'],$id]);
    foreach (array_slice($rows,1) as $q) {
        query($db,'INSERT INTO card_qsos(card_id,qso_date,qso_time,frequency,band,mode,rst_sent,rst_received,reply) VALUES(?,?,?,?,?,?,?,?,?)',
            [$id,$q['qso_date'],$q['qso_time'],$q['frequency'],$q['band'],$q['mode'],$q['rst_sent'],$q['rst_received'],$q['reply']]);
    }
    return $id;
}

function scanConfirm(PDO $db,int $actor,string $id,array $d): void
{
    atomic($db,function () use ($db,$actor,$id,$d) {
        $batch=scanBatch($db,$actor,$id);
        if ($batch['result']!=='') return;
        scanVersion($batch,$d);
        $draft=$batch['draft'];
        if (empty($draft['review']) || ($d['checked']??'')!=='1') throw new DomainException('请核对所选通联并确认入账。');
        // 只使用服务器保存的校对结果，写锁内复查权限、台站状态和重复记录。
        if (!one($db,'SELECT id FROM users WHERE id=? AND revision=? AND enabled=1',[$actor,$_SESSION['revision']])) {
            throw new DomainException('管理账号状态已变更，请重新登录。');
        }
        $groups=scanSelected($db,$draft['edits']);
        if ($groups!==$draft['review']) throw new DomainException('台账或匹配结果已变化，请返回校对并重新检查重复记录。');
        if (scanDuplicates($groups) && ($d['allow_duplicate']??'')!=='1') throw new DomainException('请单独确认疑似重复的通联，或返回校对取消勾选。');
        $cards=[];
        foreach ($groups as $rows) $cards[]=scanRecord($db,$rows,$draft['card_date']);
        query($db,'DELETE FROM scan_images WHERE batch=?',[$id]);
        query($db,"UPDATE scan_batches SET result=?,draft='{}',expires=?,version=version+1 WHERE id=?",[json_encode($cards,JSON_THROW_ON_ERROR),time()+3600,$id]);
    });
}

function scanAction(PDO $db,array $user,array $d,string $action): never
{
    $actor=(int)$user['id'];
    if ($action==='scan-upload') go('scan',['batch'=>scanUpload($db,$actor,$d)]);
    $id=field($d,'batch',32,true);
    $params=['batch'=>$id];
    if ($action==='scan-confirm') {
        scanConfirm($db,$actor,$id,$d);
        go('scan',$params);
    }
    $batch=scanBatch($db,$actor,$id);
    scanVersion($batch,$d);
    switch ($action) {
        case 'scan-discard':
            query($db,'DELETE FROM scan_batches WHERE id=? AND actor_id=? AND version=?',[$id,$actor,$batch['version']]);
            go('scan');
        case 'scan-read':
            $success=scanRead($db,$batch,$d);
            if (($d['progress']??'')==='1') {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success'=>$success,'version'=>$batch['version']+1],JSON_THROW_ON_ERROR);
                exit;
            }
            go('scan',$params);
        case 'scan-review':
            scanReview($db,$batch,$d);
            if (($d['save_only']??'')==='1') go('scan',$params+['saved'=>1]);
            go('scan',$params+['confirm'=>1]);
        default: throw new DomainException('未知识卡操作。');
    }
}
