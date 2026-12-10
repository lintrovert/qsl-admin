<?php
declare(strict_types=1);

const MEMBER_KEY_LIFETIME=90*86400;
const ASSISTED_KEY_LIFETIME=15*60;
const INVALID_MEMBER_KEY='登录名或恢复码无效，或恢复码已过期。';

/** Caller has verified the owner (or the issuing administrator) inside this write transaction. */
function issueMemberKey(PDO $db,int $memberId,int $lifetime): array
{
    $secret=strtoupper(bin2hex(random_bytes(16)));
    $expires=time()+$lifetime;
    query($db,'INSERT INTO member_recovery(member_id,token_hash,expires_at) VALUES(?,?,?)
        ON CONFLICT(member_id) DO UPDATE SET token_hash=excluded.token_hash,expires_at=excluded.expires_at',
        [$memberId,hash('sha256',$secret),$expires]);
    return ['code'=>implode('-',str_split($secret,4)),'expires'=>$expires];
}

function issueRecoveryReceipt(PDO $db,array $staff,array $member,array $d,bool $assisted): never
{
    if ($assisted) mustAdmin($staff);
    elseif (!$member) {http_response_code(403);throw new DomainException('请先登录个人账号。');}

    // A refresh of the one-time display must not silently replace the code just copied.
    $form=$assisted?'assist_form':'member_key_form';
    $nonce=requestKey($d);
    $subject=$assisted?number($d['member_id']??0):(int)$member['id'];
    if (!isset($_SESSION[$form]) || !hash_equals($_SESSION[$form],$nonce)
        || ($assisted && $subject!==($_SESSION['assist_member']??null))) throw new DomainException('签发页面已过期，请重新打开。');
    $password=$d['current_password']??null;
    if (!is_string($password)) throw new DomainException('请输入当前账号的密码。');
    $issuer=$assisted?$staff:$member;
    limitAttempts($db,($assisted?'assist-key-':'member-key-').$issuer['id'],10,600);
    $receipt=atomic($db,function () use($db,$staff,$member,$d,$password,$assisted,$subject) {
        if ($assisted) {
            $actor=one($db,"SELECT password_hash FROM users WHERE id=? AND role='admin' AND enabled=1 AND revision=?",[$staff['id'],$staff['revision']]);
            if (($d['verified']??null)!=='1') throw new DomainException('请先独立核验持证人身份和账号归属。');
            $target=one($db,"SELECT id,username FROM members WHERE id=? AND status='approved' AND proof IS NOT NULL",[$subject]);
            if (!$target) throw new DomainException('此个人账号不符合人工恢复条件。');
        } else {
            $actor=one($db,'SELECT password_hash FROM members WHERE id=? AND revision=?',[$member['id'],$member['revision']]);
            $target=$member;
        }
        if (!$actor || !password_verify($password,$actor['password_hash'])) throw new DomainException('当前账号的密码不正确，或会话已失效。');
        return issueMemberKey($db,(int)$target['id'],$assisted?ASSISTED_KEY_LIFETIME:MEMBER_KEY_LIFETIME)+['username'=>$target['username']];
    });
    unset($_SESSION[$form]);
    showHeader('','一次性恢复码',$staff,$member);
    titleBlock('一次性恢复码',$assisted?'通过刚刚核实的独立渠道交给账号本人。':'请将恢复码保存在个人密码管理器或安全的离线位置。');
    echo '<div class="auth-card">';panel('个人账号 · '.$receipt['username']);
    echo '<p><code class="mono" data-recovery-code>'.h($receipt['code']).'</code></p>';
    echo '<p>有效至 '.h(date('Y-m-d H:i:s',$receipt['expires'])).'（北京时间）。此码只展示一次，使用后或重新签发后即失效。</p>';
    echo linkTo($assisted?'accounts':'mine','完成').'</section></div>';showEnd();exit;
}

function redeemMemberKey(PDO $db,array $d): int
{
    limitAttempts($db,'member-recovery-reset',20,600);
    $name=field($d,'username',32);
    $raw=$d['code']??'';
    $code=is_string($raw) && strlen($raw)<=64?strtoupper(str_replace([' ','-'],'',trim($raw))):'';
    if (!preg_match('/\A[A-F0-9]{32}\z/',$code)) throw new DomainException(INVALID_MEMBER_KEY);
    $password=newAccountPassword($d['new_password']??null);
    if ($password!==($d['confirm_password']??null)) throw new DomainException('两次输入的新密码不一致。');
    $hash=hash('sha256',$code);
    return atomic($db,function () use($db,$name,$hash,$password) {
        $m=one($db,'SELECT id,revision,recovery_email FROM members WHERE username=?',[$name]);
        if (!$m) throw new DomainException(INVALID_MEMBER_KEY);
        $now=time();
        $used=query($db,'DELETE FROM member_recovery WHERE member_id=? AND token_hash=? AND expires_at>?',[$m['id'],$hash,$now])->rowCount();
        if (!$used) $used=query($db,"DELETE FROM member_mail_challenges WHERE member_id=? AND purpose='reset'
            AND token_hash=? AND expires_at>? AND revision=? AND address=? AND address!=''",[$m['id'],$hash,$now,$m['revision'],$m['recovery_email']])->rowCount();
        if (!$used) throw new DomainException(INVALID_MEMBER_KEY);
        $newHash=password_hash($password,PASSWORD_DEFAULT);
        query($db,'DELETE FROM member_recovery WHERE member_id=?',[$m['id']]);
        query($db,'DELETE FROM member_mail_challenges WHERE member_id=?',[$m['id']]);
        query($db,'UPDATE members SET password_hash=?,revision=revision+1 WHERE id=?',[$newHash,$m['id']]);
        return (int)$m['id'];
    });
}

function recoverPage(array $d): void
{
    titleBlock('找回个人密码','从已验证的邮箱领取恢复码。重设后需在所有设备重新登录。');
    echo '<div class="auth-card">';
    if (!empty($_SESSION['reset_mail_requested'])) {unset($_SESSION['reset_mail_requested']);notice('若账号与已验证邮箱匹配，系统会向该邮箱发送恢复码，请检查收件箱及垃圾邮件。');}
    panel('邮件找回');echo formStart('email-reset-request','member-recover').input('username','绑定邮箱的登录名','','required maxlength="32" autocomplete="username"')
        .input('email','已验证邮箱','','required type="email" maxlength="254" autocomplete="email"').btn('发送邮件恢复码').'</form></section>';
    panel('使用邮件或备用恢复码');
    echo formStart('member-reset','member-recover').input('username','个人登录名',$d['username']??'','required autocomplete="username" maxlength="32"')
        .input('code','一次性恢复码','','required type="password" maxlength="64" autocomplete="one-time-code"')
        .input('new_password','新密码（至少 10 个字符）','','required type="password" minlength="10" autocomplete="new-password"')
        .input('confirm_password','再次输入新密码','','required type="password" autocomplete="new-password"')
        .btn('重设个人密码').'</form><p>遗失恢复码的已核准用户，可联系本站管理员当面或通过原已核实的渠道核对身份，领取短时恢复码。</p>'
        .linkTo('member-login','返回个人登录').'</section></div>';
}

function keyPage(PDO $db,array $member): void
{
    titleBlock('个人密码恢复码','用当前密码为自己的账号生成离线恢复码。');
    echo '<div class="auth-card">';panel($member['username']);
    $key=one($db,'SELECT expires_at FROM member_recovery WHERE member_id=?',[$member['id']]);
    if ($key && $key['expires_at']>time()) notice('已有恢复码，有效至 '.date('Y-m-d H:i:s',$key['expires_at']).'。重新生成会使它立即失效。');
    echo '<p>新码有效期为 90 天，生成后请立即保存。</p>';
    $_SESSION['member_key_form']??=bin2hex(random_bytes(16));
    echo formStart('member-key-issue','member-key',[],['request_key'=>$_SESSION['member_key_form']])
        .input('current_password','当前个人密码','','required type="password" autocomplete="current-password"')
        .btn('生成一次性恢复码').'</form></section></div>';
}

function assistedRecoveryPage(PDO $db): void
{
    $name=field($_GET,'username',32);
    titleBlock('协助个人账号恢复','仅限已核准呼号的个人账号。签发前须通过原先已知的联系方式独立核对本人，或当面核验证件。',linkTo('accounts','返回账号管理'));
    panel('查找个人账号');
    echo '<form method="get" class="fields">'.hidden('view','member-assist').input('username','个人登录名',$name,'required maxlength="32"').btn('查找').'</form>';
    if ($name!=='') {
        $m=one($db,"SELECT id,username,callsign FROM members WHERE username=? AND status='approved' AND proof IS NOT NULL",[$name]);
        if (!$m) emptyNote('未找到已核准且有执照资料的个人账号。');
        else {
            echo '<p><strong>'.h($m['username']).'</strong> · '.h($m['callsign']).'</p>'.linkTo('proof-file','查看原已核准的执照',['id'=>$m['id']]);
            if (($_SESSION['assist_member']??null)!==(int)$m['id']) {
                $_SESSION['assist_member']=(int)$m['id'];unset($_SESSION['assist_form']);
            }
            $_SESSION['assist_form']??=bin2hex(random_bytes(16));
            echo formStart('member-key-assist','member-assist',['username'=>$name],['member_id'=>$m['id'],'request_key'=>$_SESSION['assist_form']])
                .'<label><input type="checkbox" name="verified" value="1" required>已独立核对申请人为该账号持有人，并已确认向本人交付的渠道</label>'
                .input('current_password','当前管理员密码','','required type="password" autocomplete="current-password"')
                .btn('签发 15 分钟恢复码').'</form>';
        }
    }
    echo '</section>';
}
