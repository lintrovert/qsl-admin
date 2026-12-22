<?php
declare(strict_types=1);

const SCAN_DETAIL_KEYS=['qso_date','qso_time','frequency','band','mode','rst_sent','rst_received','reply'];

function scanStoredDetails(PDO $db,array $c): array
{
    $extra=query($db,'SELECT * FROM card_qsos WHERE card_id=? ORDER BY id',[$c['id']])->fetchAll();
    return [$c,...$extra];
}

function scanPostedDetails(PDO $db,array $stored,array $d): array
{
    $c=$stored[0];
    $qsos=$d['qsos']??null;
    $invalid='通联资料不完整，请刷新后重试。';
    if (!is_array($qsos) || array_keys($qsos)!==array_keys($stored)) throw new DomainException($invalid);
    $rows=[];
    foreach ($qsos as $index=>$qso) {
        if (!is_array($qso) || array_diff(SCAN_DETAIL_KEYS,array_keys($qso))) throw new DomainException($invalid);
        $rows[$index]=['station_id'=>$c['station_id'],'peer_call'=>$c['peer_call']]+array_intersect_key($qso,array_flip(SCAN_DETAIL_KEYS));
    }
    return scanReviewRows($db,$rows,false,(int)$c['id']);
}

function saveScanDetails(PDO $db,array $d): int
{
    return atomic($db,function () use ($db,$d) {
        $id=number($d['id']??0);
        $c=cardInfo($db,$id);
        if (!$c['scan_imported'] || $c['status']!=='received' || number($d['version']??0)!==(int)$c['version']) {
            throw new DomainException('当前记录无法修改或已发生变化，请刷新核对。');
        }
        $stored=scanStoredDetails($db,$c);
        $rows=scanPostedDetails($db,$stored,$d);
        foreach ($rows as $index=>$row) {
            if ($row['errors']) throw new DomainException('第 '.($index+1).' 条通联，'.implode($row['errors']));
            if ($row['qso_date']>$c['card_date']) throw new DomainException('通联日期不能晚于收卡登记日期。');
            if ($row['duplicates'] && ($d['allow_duplicate']??'')!=='1') throw new DomainException('请核实疑似重复的通联。');
        }
        // 用数据库中的行号定位，不接收表单指定的附加记录 ID。
        $set='qso_date=?,qso_time=?,frequency=?,band=?,mode=?,rst_sent=?,rst_received=?,reply=?';
        foreach ($rows as $index=>$row) {
            $args=array_map(static fn($key)=>$row[$key],SCAN_DETAIL_KEYS);
            if ($index===0) {
                query($db,"UPDATE cards SET $set,updated_at=?,version=version+1 WHERE id=?",[...$args,timestamp(),$id]);
            } else {
                query($db,"UPDATE card_qsos SET $set WHERE card_id=? AND id=?",[...$args,$id,$stored[$index]['id']]);
            }
        }
        return $id;
    });
}

function scanQsoFields(string $name,array $row,bool $required): string
{
    $attr=$required?' required':'';
    return input($name.'[qso_date]','通联日期（UTC）',$row['qso_date']??'','type="date"'.$attr)
        .input($name.'[qso_time]','通联时间（UTC）',$row['qso_time']??'','type="time"')
        .input($name.'[frequency]','频率（MHz）',$row['frequency']??'','inputmode="decimal" maxlength="20" placeholder="14.074"')
        .input($name.'[band]','波段',$row['band']??'','maxlength="32" placeholder="20m"')
        .input($name.'[mode]','模式',$row['mode']??'','maxlength="24" placeholder="CW、SSB、FT8"'.$attr)
        .choices($name.'[reply]','回卡意愿',[''=>'未注明','PLS'=>'PLS · 请回卡','TNX'=>'TNX · 谢谢来卡'],$row['reply']??'')
        .input($name.'[rst_sent]','本方发出报告',$row['rst_sent']??'','maxlength="16"')
        .input($name.'[rst_received]','本方收到报告',$row['rst_received']??'','maxlength="16"');
}

function scanCardDetails(PDO $db,array $c,array $d): void
{
    if (empty($c['scan_imported'])) return;
    $rows=scanStoredDetails($db,$c);
    if (($d['action']??'')==='scan-details' && ($d['id']??'')===(string)$c['id'] && ($d['version']??'')===(string)$c['version']) {
        try { $rows=scanPostedDetails($db,$rows,$d); }
        catch (DomainException) { /* 表单结构不完整时显示原记录。 */ }
    }
    echo '<hr><h3>卡片通联 · '.count($rows).' 条</h3><p class="muted">请按 UTC 填写日期和时间，信号报告以本方为准。波段和频率至少填写一项。</p>';
    echo formStart('scan-details','card',['id'=>$c['id']],['id'=>$c['id'],'version'=>$c['version']]);
    $duplicate=false;
    foreach ($rows as $index=>$row) {
        $name='qsos['.$index.']';
        echo '<fieldset><legend>第 '.($index+1).' 条通联</legend><div class="fields">'
            .scanQsoFields($name,$row,true).'</div>';
        if (!empty($row['duplicates'])) {
            $duplicate=true;
            notice(implode($row['duplicates']));
        }
        echo '</fieldset>';
    }
    if ($duplicate) echo '<label><input type="checkbox" name="allow_duplicate" value="1">已核实疑似重复的通联，仍要保存</label>';
    echo btn('保存通联资料').'</form>';
}
