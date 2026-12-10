<?php
declare(strict_types=1);

function readProof(): ?array
{
    $f=$_FILES['proof']??[];
    if (!$f || $f['error']===UPLOAD_ERR_NO_FILE) return null;
    if ($f['error']!==UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']) || filesize($f['tmp_name'])>6*1024*1024) throw new DomainException('执照文件须在 6 MB 以内。');
    $bytes=file_get_contents($f['tmp_name']);
    if (str_starts_with($bytes,'%PDF-') && str_contains(substr($bytes,-2048),'%%EOF')) return ['application/pdf',$bytes];
    $info=@getimagesizefromstring($bytes);
    if (!$info || !in_array($info[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG],true)) throw new DomainException('请上传 JPG、PNG 或 PDF 电台执照。');
    return [$info['mime'],$bytes];
}

function storeProof(PDO $db,int $id,array $proof): void
{
    $s=$db->prepare("UPDATE members SET mime=?,proof=?,status='pending',reason='' WHERE id=? AND status!='approved'");
    $s->bindValue(1,$proof[0]);$s->bindValue(2,$proof[1],PDO::PARAM_LOB);$s->bindValue(3,$id,PDO::PARAM_INT);$s->execute();
}

function proofField(bool $required): string
{
    return '<label class="span-all">电台执照<input type="file" name="proof" accept="image/png,image/jpeg,application/pdf"'.($required?' required':'').'><small>支持 JPG、PNG、PDF，最大 6 MB。管理员核对呼号后开放个人历史记录。</small></label>';
}

function registerPage(array $d): void
{
    titleBlock('注册个人账号','绑定并验证邮箱后可通过邮件找回密码。核对呼号后可以查看本人的历史来卡。');
    echo '<div class="auth-card">';panel('个人资料');
    echo formStart('register','register',[],[],'stack',true).input('username','登录名',$d['username']??'','required minlength="3" maxlength="32" autocomplete="username"').input('password','密码（至少 10 个字符）','','required type="password" autocomplete="new-password"').input('callsign','本人呼号',$d['callsign']??'','required maxlength="32"').input('email','找回邮箱（可稍后绑定）',$d['email']??'','type="email" maxlength="254" autocomplete="email"').proofField(false).btn('注册并登录').'</form></section></div>';
}

function registerMember(PDO $db,array $d): int
{
    $name=field($d,'username',32,true);$pw=newAccountPassword($d['password']??null);$call=referenceHomeCall(callsign($d['callsign']??''));
    if (!preg_match('/^[A-Z0-9_.-]{3,32}$/iD',$name)) throw new DomainException('登录名需为 3 至 32 位字母、数字或 ._-。');
    $proof=readProof();
    return atomic($db,function () use($db,$name,$pw,$call,$proof) {
        if (one($db,'SELECT id FROM members WHERE username=?',[$name])) throw new DomainException('此登录名已被使用。');
        query($db,'INSERT INTO members(username,password_hash,callsign,created_at) VALUES(?,?,?,?)',[$name,password_hash($pw,PASSWORD_DEFAULT),$call,timestamp()]);
        $id=(int)$db->lastInsertId();if ($proof) storeProof($db,$id,$proof);
        return $id;
    });
}

function applyPage(PDO $db,array $m,array $d): void
{
    titleBlock('申请 QSL 卡片','为本人的一次通联向对应的托管台站申请卡片。',linkTo('mine','我的 QSL'));
    $stations=stationChoices($db);panel('申请资料',$m['callsign']);
    if (!$stations) {emptyNote('管理员尚未开放托管台站。');echo '</section>';return;}
    echo formStart('apply','apply',[],formKey($d),'stack',true).'<div class="fields">'.choices('station_id','通联的托管台站',$stations,(string)($d['station_id']??''),'required').input('quantity','申请张数',$d['quantity']??1,'required type="number" min="1" max="9999"').qsoFields($d).contactFields($d,true).area('message','给管理员的留言',$d['message']??'','maxlength="300"');
    if (!$m['mime'] || $m['status']==='rejected') echo proofField(true);
    echo '</div>'.btn('提交卡片申请').'</form></section>';
}

function submitRequest(PDO $db,array $m,array $d): void
{
    $key=requestKey($d);$proof=readProof();
    atomic($db,function () use($db,$m,$d,$key,$proof) {
        if (one($db,'SELECT id FROM requests WHERE member_id=? AND request_key=?',[$m['id'],$key])) return;
        $station=activeStation($db,$d['station_id']??0);
        if (!$m['mime'] || $m['status']==='rejected') {
            if (!$proof) throw new DomainException('首次申请或补交资料时须上传本人电台执照。');
            storeProof($db,(int)$m['id'],$proof);
        }
        $date=field($d,'qso_date',10);if ($date!=='') checkedDate($date);
        query($db,'INSERT INTO requests(member_id,station_id,qso_date,band,mode,quantity,recipient,address,postal,message,request_key,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',[$m['id'],$station,$date,field($d,'band',32),field($d,'mode',24),number($d['quantity']??0,9999),field($d,'recipient',80,true),field($d,'address',360,true),field($d,'postal',20),field($d,'message',300),$key,timestamp()]);
    });
}

function minePage(PDO $db,array $m): void
{
    titleBlock('我的 QSL',$m['callsign'].' · 呼号'.REVIEW_STATES[$m['status']],linkTo('apply','申请卡片',[],'button').linkTo('member-email','找回邮箱').linkTo('member-key','备用恢复码'));
    if ($m['status']!=='approved') {
        panel('呼号核对');notice($m['reason']?:($m['mime']?'资料已提交，等待管理员核对。':'提交执照后，管理员可以核对本人呼号。'));
        if (!$m['mime'] || $m['status']==='rejected') echo formStart('proof','mine',[],[],'stack',true).proofField(true).btn('提交核对资料').'</form>';
        echo '</section>';
    } else {
        panel('本人收发卡记录');
        $sql=' FROM cards c JOIN stations s ON s.id=c.station_id WHERE qsl_owner(c.peer_call)=?';
        $args=[$m['callsign']];$total=(int)query($db,'SELECT COUNT(*)'.$sql,$args)->fetchColumn();[,$off]=pageOffset($total);
        if (!$total) emptyNote('当前没有登记到本人呼号的卡片。');
        foreach (query($db,'SELECT c.id,c.code,c.card_date,c.quantity,c.status,c.sent_date,c.carrier,c.tracking,c.qso_date,c.band,c.mode,s.callsign'.$sql.' ORDER BY c.card_date DESC,c.id DESC LIMIT 25 OFFSET '.$off,$args) as $c) {
            echo '<article class="station-card"><h3 class="mono">'.h($c['callsign']).'</h3><p>'.badge(CARD_STATES[$c['status']]).' · '.h($c['quantity']).' 张 · '.h($c['card_date']).'</p><p class="mono">'.h($c['code']).'</p><p>'.h(trim($c['qso_date'].' '.$c['band'].' '.$c['mode'])).'</p>';
            if ($c['sent_date']) echo '<p>'.h(trim($c['sent_date'].' '.$c['carrier'].' '.$c['tracking'])).'</p>';
            if ($c['status']==='sent') echo formStart('member-sign','mine',[],['id'=>$c['id']]).btn('确认收到卡片','small').'</form>';
            echo '</article>';
        }pageLinks('mine',$total);echo '</section>';
    }
    panel('我的卡片申请');
    $rows=query($db,'SELECT r.id,r.status,r.quantity,r.reason,r.created_at,s.callsign,c.status card_state FROM requests r JOIN stations s ON s.id=r.station_id LEFT JOIN cards c ON c.id=r.card_id WHERE r.member_id=? ORDER BY r.id DESC',[$m['id']])->fetchAll();
    if (!$rows) emptyNote('尚未提交申请。');
    foreach ($rows as $r) {
        echo '<article class="station-card"><strong>'.h($r['callsign']).'</strong> '.badge($r['card_state']?CARD_STATES[$r['card_state']]:REVIEW_STATES[$r['status']]).'<p>'.h($r['created_at'].' · '.$r['quantity'].' 张').'</p>';
        if ($r['reason']) echo '<p>'.h($r['reason']).'</p>';
        if ($r['status']==='pending') echo formStart('cancel','mine',[],['id'=>$r['id']]).btn('撤回申请','secondary small').'</form>';
        echo '</article>';
    }echo '</section>';
}

function reviewQueue(PDO $db): void
{
    titleBlock('申请审核','核对本人呼号后，按托管台站处理直接寄卡申请。');
    echo '<div class="split"><div>';panel('卡片申请');
    $total=(int)$db->query('SELECT COUNT(*) FROM requests')->fetchColumn();[,$off]=pageOffset($total);
    if (!$total) emptyNote('目前没有卡片申请。');
    foreach ($db->query("SELECT r.id,r.status,r.quantity,r.created_at,s.callsign station,m.callsign peer FROM requests r JOIN stations s ON s.id=r.station_id JOIN members m ON m.id=r.member_id ORDER BY (r.status='pending') DESC,r.id DESC LIMIT 25 OFFSET ".$off) as $r) echo '<article class="station-card"><h3>'.h($r['station'].' · '.$r['peer']).'</h3><p>'.badge(REVIEW_STATES[$r['status']]).' · '.h($r['quantity']).' 张 · '.h($r['created_at']).'</p>'.linkTo('review','查看申请',['id'=>$r['id']]).'</article>';
    pageLinks('requests',$total);echo '</section></div><aside>';panel('待核对呼号');
    $members=$db->query("SELECT id,callsign,username FROM members WHERE status='pending' AND proof IS NOT NULL ORDER BY id")->fetchAll();
    if (!$members) emptyNote('没有待核对的执照。');
    foreach ($members as $m) echo '<p>'.linkTo('verify',$m['callsign'].' · '.$m['username'],['id'=>$m['id']]).'</p>';
    echo '</section></aside></div>';
}

function verificationPage(PDO $db,int $id): void
{
    $m=one($db,'SELECT id,callsign,username,status,mime FROM members WHERE id=?',[$id]);if (!$m) throw new DomainException('会员不存在。');
    titleBlock('核对个人呼号',$m['callsign'].' · '.$m['username'],linkTo('requests','返回审核'));
    panel('电台执照');
    if (!$m['mime']) emptyNote('等待本人上传。');
    else echo '<a class="button secondary" target="_blank" rel="noopener" href="'.h(url('proof-file',['id'=>$id])).'">查看提交的执照</a>';
    if ($m['mime'] && $m['status']==='pending') echo formStart('verify','verify',['id'=>$id],['id'=>$id]).choices('decision','核对结果',['approved'=>'认可本人呼号','rejected'=>'退回补交']).input('reason','说明（退回时必填）','','maxlength="240"').btn('保存核对结果').'</form>';
    echo '</section>';
}

function requestInfo(PDO $db,int $id): array
{
    $r=one($db,'SELECT r.*,s.callsign station,m.callsign peer,m.status verified FROM requests r JOIN stations s ON s.id=r.station_id JOIN members m ON m.id=r.member_id WHERE r.id=?',[$id]);
    if (!$r) throw new DomainException('申请不存在。');return $r;
}

function reviewPage(PDO $db,int $id): void
{
    $r=requestInfo($db,$id);
    titleBlock('卡片申请 #'.$id,$r['station'].' · '.$r['peer'].' · '.REVIEW_STATES[$r['status']],linkTo('requests','返回审核'));
    panel('申请资料');
    echo '<p>'.h($r['quantity'].' 张 · '.$r['qso_date'].' '.$r['band'].' '.$r['mode']).'</p><p>'.h($r['recipient']).'<br>'.nl2br(h($r['address'])).' '.h($r['postal']).'</p><p>'.h($r['message']).'</p>';
    if ($r['status']==='pending') {
        if ($r['verified']!=='approved') echo linkTo('verify','先核对本人呼号',['id'=>$r['member_id']]);
        else {
            $options=[''=>'新建待寄卡片'];
            foreach (query($db,"SELECT c.id,c.code FROM cards c WHERE c.station_id=? AND qsl_owner(c.peer_call)=? AND c.status='draft' AND c.quantity=? AND NOT EXISTS(SELECT 1 FROM requests x WHERE x.card_id=c.id)",[$r['station_id'],$r['peer'],$r['quantity']]) as $c) $options[$c['id']]=$c['code'];
            echo formStart('approve','review',['id'=>$id],['id'=>$id]).choices('card_id','关联待寄记录',$options).btn('通过申请').'</form>';
        }
        echo '<details><summary>退回申请</summary>'.formStart('reject','review',['id'=>$id],['id'=>$id]).input('reason','原因','','required maxlength="240"').btn('退回','danger').'</form></details>';
    } elseif ($r['card_id']) echo linkTo('card','查看关联卡片',['id'=>$r['card_id']]);
    else echo '<p>'.h($r['reason']).'</p>';
    echo '</section>';
}

function approveRequest(PDO $db,array $d): int
{
    return atomic($db,function () use($db,$d) {
        $id=number($d['id']??0);$r=requestInfo($db,$id);
        if ($r['status']==='approved') return (int)$r['card_id'];
        if ($r['status']!=='pending' || $r['verified']!=='approved') throw new DomainException('请核对呼号及申请当前状态。');
        if (empty($d['card_id'])) $card=recordCard($db,['request_key'=>bin2hex(random_bytes(16)),'peer_call'=>$r['peer'],'direction'=>'out','card_date'=>date('Y-m-d')]+$r);
        else {
            $card=number($d['card_id']);$c=cardInfo($db,$card);
            if ($c['station_id']!==$r['station_id'] || referenceHomeCall($c['peer_call'])!==$r['peer'] || $c['status']!=='draft' || $c['quantity']!==$r['quantity'] || one($db,'SELECT id FROM requests WHERE card_id=?',[$card])) throw new DomainException('所选记录与申请不匹配或已被关联。');
            query($db,'UPDATE cards SET recipient=?,address=?,postal=?,updated_at=?,version=version+1 WHERE id=?',[$r['recipient'],$r['address'],$r['postal'],timestamp(),$card]);
        }
        query($db,"UPDATE requests SET status='approved',card_id=? WHERE id=?",[$card,$id]);return $card;
    });
}
