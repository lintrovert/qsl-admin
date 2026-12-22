<?php
declare(strict_types=1);

function stationChoices(PDO $db): array
{
    $options=[];
    foreach ($db->query('SELECT id,callsign,name FROM stations WHERE active=1 ORDER BY callsign') as $s) $options[$s['id']]=trim($s['callsign'].' '.$s['name']);
    return $options;
}

function activeStation(PDO $db,mixed $id): int
{
    $id=number($id);
    if (!one($db,'SELECT id FROM stations WHERE id=? AND active=1',[$id])) throw new DomainException('请选择正在托管的台站。');
    return $id;
}

function cardInfo(PDO $db,int $id): array
{
    $r=one($db,'SELECT c.*,s.callsign station_call FROM cards c JOIN stations s ON s.id=c.station_id WHERE c.id=?',[$id]);
    if (!$r) throw new DomainException('没有找到卡片记录。');
    return $r;
}

function recordCard(PDO $db,array $d): int
{
    // The caller holds the write transaction for both registration and application approval.
    $key=requestKey($d);
    $done=one($db,'SELECT id FROM cards WHERE request_key=?',[$key]);
    if ($done) return (int)$done['id'];
    $station=activeStation($db,$d['station_id']??0);$call=callsign($d['peer_call']??'');
    $direction=field($d,'direction',3,true);
    if (!in_array($direction,['in','out'],true)) throw new DomainException('请选择收卡或发卡。');
    $date=checkedDate(field($d,'card_date',10,true));$qso=field($d,'qso_date',10);
    if ($qso!=='') checkedDate($qso);
    $code=allocateCardCode($db,$call,$date);
    $values=[$station,$call,$direction,$date,number($d['quantity']??0,9999),$qso,field($d,'band',32),field($d,'mode',24),field($d,'recipient',80),field($d,'address',360),field($d,'postal',20),field($d,'notes',500),$direction==='in'?'received':'draft',$code,timestamp(),timestamp(),$key];
    query($db,'INSERT INTO cards(station_id,peer_call,direction,card_date,quantity,qso_date,band,mode,recipient,address,postal,notes,status,code,created_at,updated_at,request_key) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',$values);
    return (int)$db->lastInsertId();
}

function overview(PDO $db): void
{
    titleBlock('管理工作台','按托管台站查看收发卡和待办事项。',linkTo('new-card','登记卡片',[],'button').linkTo('scan','AI 智能识卡').linkTo('stations','管理托管台站'));
    echo '<div class="stats">';
    foreach (['在管台站'=>'SELECT COUNT(*) FROM stations WHERE active=1','已收卡片'=>"SELECT COALESCE(SUM(quantity),0) FROM cards WHERE direction='in'",'待寄卡片'=>"SELECT COALESCE(SUM(quantity),0) FROM cards WHERE status='draft'",'待处理申请'=>"SELECT COUNT(*) FROM requests WHERE status='pending'"] as $label=>$sql) deskStat($label,(int)$db->query($sql)->fetchColumn());
    echo '</div>';panel('各台站收发情况');
    $rows=$db->query("SELECT s.*,COALESCE(SUM(CASE WHEN c.direction='in' THEN c.quantity ELSE 0 END),0) received,COALESCE(SUM(CASE WHEN c.direction='out' THEN c.quantity ELSE 0 END),0) outgoing FROM stations s LEFT JOIN cards c ON c.station_id=s.id GROUP BY s.id ORDER BY s.active DESC,s.callsign")->fetchAll();
    if (!$rows) emptyNote('先添加一个托管台站，即可为它登记卡片和受理申请。');
    echo '<div class="station-list">';
    foreach ($rows as $r) echo '<article class="station-card"><h3 class="mono">'.h($r['callsign']).'</h3><p>'.h($r['name']).'</p><p>收卡 '.h($r['received']).' 张 · 发卡登记 '.h($r['outgoing']).' 张</p>'.linkTo('cards','查看台账',['station_id'=>$r['id']]).'</article>';
    echo '</div></section>';
}

function stationsPage(PDO $db,array $d): void
{
    titleBlock('托管台站','每个呼号独立归档，停用台站仍可查询历史记录。');
    echo '<div class="split"><div>';panel('台站清单');
    $rows=$db->query('SELECT * FROM stations ORDER BY callsign')->fetchAll();
    if (!$rows) emptyNote('还没有托管台站。');
    foreach ($rows as $r) {
        echo '<article class="station-card"><h3 class="mono">'.h($r['callsign']).'</h3><p>'.h($r['name']).' '.badge($r['active']?'托管中':'已停用').'</p>'.linkTo('cards','收发卡台账',['station_id'=>$r['id']]);
        echo '<details><summary>编辑台站资料</summary>'.formStart('station-edit','stations',[],['id'=>$r['id']]).input('name','台站名称',$r['name'],'maxlength="80"').area('notes','管理备注',$r['notes'],'maxlength="500"').choices('active','状态',['1'=>'托管中','0'=>'停用'],(string)$r['active']).btn('保存台站资料').'</form></details></article>';
    }
    echo '</section></div><aside>';panel('新增托管台站');echo formStart('station-add','stations').input('callsign','台站呼号',$d['callsign']??'','required maxlength="32"').input('name','台站名称',$d['name']??'','maxlength="80"').area('notes','管理备注',$d['notes']??'','maxlength="500"').btn('添加台站').'</form></section></aside></div>';
}

function cardsPage(PDO $db): void
{
    $where=[];$args=[];$station=field($_GET,'station_id',16);$keyword=strtoupper(field($_GET,'q',80));$state=field($_GET,'state',12);
    if ($station!=='') {$where[]='c.station_id=?';$args[]=number($station);}
    if ($keyword!=='') {$where[]="(instr(c.peer_call,?)>0 OR c.peer_call GLOB ? OR instr(c.code,?)>0 OR instr(upper(c.tracking),?)>0)";array_push($args,$keyword,$keyword,$keyword,$keyword);}
    if ($state!=='') {if (!isset(CARD_STATES[$state])) throw new DomainException('状态无效。');$where[]='c.status=?';$args[]=$state;}
    $from=' FROM cards c JOIN stations s ON s.id=c.station_id'.($where?' WHERE '.implode(' AND ',$where):'');
    $counts=one($db,'SELECT COUNT(*) n,COALESCE(SUM(c.quantity),0) qty'.$from,$args);[,$off]=pageOffset((int)$counts['n']);
    titleBlock('收发卡台账',$counts['n'].' 条记录 · '.$counts['qty'].' 张卡片',linkTo('new-card','登记卡片',$station?['station_id'=>$station]:[],'button').linkTo('scan','AI 智能识卡'));
    panel('筛选记录');echo '<form method="get" class="fields">'.hidden('view','cards').choices('station_id','托管台站',[''=>'全部台站']+$db->query('SELECT id,callsign FROM stations ORDER BY callsign')->fetchAll(PDO::FETCH_KEY_PAIR),$station).input('q','对方呼号、卡签或运单',$keyword,'placeholder="可用 ? 或 * 匹配呼号"').choices('state','状态',[''=>'全部状态']+CARD_STATES,$state).btn('查询').'</form></section>';
    panel('卡片明细');
    if (!$counts['n']) {
        $looksLikeLabel=(bool)preg_match('~^[A-Z0-9/]+-\d{8}-\d+(?:-R\d+)?$~D',$keyword);
        emptyNote($looksLikeLabel && $station==='' && $state===''?privateLabelStatus($db,$keyword):'当前范围没有收发卡记录。');
    }
    else {
        echo '<div class="table-wrap"><table><thead><tr><th>登记日期</th><th>托管台站</th><th>对方呼号</th><th>张数</th><th>状态</th><th>操作</th></tr></thead><tbody>';
        foreach (query($db,'SELECT c.*,s.callsign station_call'.$from.' ORDER BY c.card_date DESC,c.id DESC LIMIT 25 OFFSET '.$off,$args) as $r) echo '<tr><td>'.h($r['card_date']).'</td><td class="mono">'.h($r['station_call']).'</td><td class="mono">'.h($r['peer_call']).'</td><td>'.h($r['quantity']).'</td><td>'.badge(CARD_STATES[$r['status']]).'</td><td>'.linkTo('card','查看',['id'=>$r['id']],'').'</td></tr>';
        echo '</tbody></table></div>';pageLinks('cards',(int)$counts['n'],['station_id'=>$station,'q'=>$keyword,'state'=>$state]);
    }echo '</section>';
}

function contactFields(array $d,bool $required): string
{
    $attr=$required?' required':'';
    return input('recipient','收件人',$d['recipient']??'','maxlength="80"'.$attr).input('postal','邮政编码',$d['postal']??'','maxlength="20"').area('address','邮寄地址',$d['address']??'','maxlength="360" rows="2"'.$attr);
}

function qsoFields(array $d): string
{
    return input('qso_date','通联日期（UTC）',$d['qso_date']??'','type="date"').input('band','波段或频率',$d['band']??'','maxlength="32" placeholder="20 m"').input('mode','通联模式',$d['mode']??'','maxlength="24" placeholder="SSB、CW、FT8"');
}

function newCardPage(PDO $db,array $d): void
{
    $stations=stationChoices($db);
    titleBlock('登记 QSL 卡片','选择本次记录所属的托管台站。',linkTo('cards','返回台账'));
    panel('卡片资料');
    if (!$stations) {emptyNote('请先添加一个在管台站。');echo linkTo('stations','管理托管台站').'</section>';return;}
    if (!$d && !empty($_GET['use_address']) && isset($_SESSION['candidate'])) $d=$_SESSION['candidate'];
    echo formStart('card-add','new-card',[],formKey($d)).'<div class="fields">'.choices('station_id','托管台站',$stations,(string)($d['station_id']??field($_GET,'station_id',16)),'required').input('peer_call','对方呼号',$d['peer_call']??'','required maxlength="32"').choices('direction','收发方向',['in'=>'收卡','out'=>'发卡'],(string)($d['direction']??'in')).input('card_date','登记日期',$d['card_date']??date('Y-m-d'),'required type="date"').input('quantity','卡片张数',$d['quantity']??1,'required type="number" min="1" max="9999"').qsoFields($d).contactFields($d,false).area('notes','内部备注',$d['notes']??'','maxlength="500"').'</div>'.btn('保存记录').'</form></section>';
}

function cardPage(PDO $db,int $id,array $d): void
{
    $c=cardInfo($db,$id);
    $buttons=linkTo('print','打印卡签',['type'=>'card','id'=>$id],'button');
    if ($c['address'] && $c['recipient']) $buttons.=linkTo('print','打印地址签',['type'=>'address','id'=>$id]);
    titleBlock($c['station_call'].' · '.$c['peer_call'],$c['code'].' · '.CARD_STATES[$c['status']],$buttons);
    echo '<div class="split"><div>';panel('卡片资料',$c['card_date'].' · '.$c['quantity'].' 张');
    $edit=$d+$c;
    if (in_array($c['status'],['draft','received'],true)) {
        echo formStart('card-edit','card',['id'=>$id],['id'=>$id,'version'=>$c['version']]).'<div class="fields">'.($c['scan_imported']?'':qsoFields($edit)).contactFields($edit,false).area('notes','内部备注',$edit['notes'],'maxlength="500"').'</div>'.btn('保存资料').'</form>';
        if ($c['scan_imported']) scanCardDetails($db,$c,$d);
    } else echo '<p>'.h(trim($c['qso_date'].' '.$c['band'].' '.$c['mode'])).'</p><p>'.h($c['recipient']).'<br>'.nl2br(h($c['address'])).' '.h($c['postal']).'</p><p>'.nl2br(h($c['notes'])).'</p>';
    echo '</section></div><aside>';panel('直接寄送');
    if ($c['status']==='draft') echo formStart('card-send','card',['id'=>$id],['id'=>$id,'version'=>$c['version']]).input('sent_date','实际寄出日期',date('Y-m-d'),'type="date" required').input('carrier','寄送方式','','required maxlength="60" placeholder="邮政平信、快递或当面交付"').input('tracking','运单号（选填）','','maxlength="100"').btn('确认已寄出').'</form>';
    elseif ($c['direction']==='out') {
        echo '<p>'.h($c['sent_date'].' · '.$c['carrier'].' '.$c['tracking']).'</p>';
        if ($c['status']==='sent') echo formStart('card-sign','card',['id'=>$id],['id'=>$id]).btn('登记签收').'</form>';
    } else notice('这是一条已收到的卡片记录。');
    echo '</section></aside></div>';
}
