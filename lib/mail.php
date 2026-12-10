<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;
require_once __DIR__.'/vendor/phpmailer/src/Exception.php';
require_once __DIR__.'/vendor/phpmailer/src/SMTP.php';
require_once __DIR__.'/vendor/phpmailer/src/PHPMailer.php';

function emailAddress(string $value): string
{
    if (strlen($value)>254 || !filter_var($value,FILTER_VALIDATE_EMAIL)) throw new DomainException('请填写有效的邮箱地址。');
    return $value;
}

function smtpSettings(PDO $db): array
{
    $row=one($db,"SELECT value FROM settings WHERE name='smtp'");
    if (!$row) return ['enabled'=>false,'host'=>'','port'=>587,'encryption'=>'tls','auth'=>true,'username'=>'','password'=>'','from_address'=>'','from_name'=>APP_NAME,'reply_to'=>'','timeout'=>10];
    $blob=base64_decode($row['value'],true);
    $path=dataDirectory().'/smtp.key';
    $key=is_file($path)?file_get_contents($path):false;
    if (!is_string($key) || strlen($key)!==32 || !is_string($blob) || strlen($blob)<29) throw new DomainException('无法读取邮件配置，请检查邮件密钥。');
    $plain=openssl_decrypt(substr($blob,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($blob,0,12),substr($blob,12,16),'qsl-admin:smtp');
    if ($plain===false) throw new DomainException('邮件配置解密失败。');
    return json_decode($plain,true,16,JSON_THROW_ON_ERROR);
}

function saveSmtp(PDO $db,array $d): void
{
    $host=field($d,'host',253,true);$port=number($d['port']??0,65535);
    $tls=field($d,'encryption',8,true);$auth=!empty($d['auth']);
    if ((!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) && !filter_var($host,FILTER_VALIDATE_IP)) ||
        !in_array($tls,['ssl','tls','none'],true) ||
        ($tls==='none' && ($auth || !in_array($host,['127.0.0.1','::1','localhost'],true)))) throw new DomainException('请选择有效的服务器和加密方式。明文仅用于本机免认证测试。');
    $user=field($d,'username',254,$auth);
    $password=$d['password']??'';
    if (!is_string($password) || strlen($password)>2048 || strpbrk($password,"\r\n\0")!==false) throw new DomainException('授权码格式无效。');
    $config=['enabled'=>!empty($d['enabled']),'host'=>$host,'port'=>$port,'encryption'=>$tls,'auth'=>$auth,'username'=>$user,
        'from_address'=>emailAddress(field($d,'from_address',254,true)),'from_name'=>field($d,'from_name',120)?:APP_NAME,
        'reply_to'=>field($d,'reply_to',254),'timeout'=>max(2,min(30,(int)($d['timeout']??10)))];
    if ($config['reply_to']!=='') emailAddress($config['reply_to']);
    atomic($db,function () use($db,$config,$password) {
        if ($config['auth'] && $password==='') {
            $old=smtpSettings($db);
            foreach (['host','port','encryption','username'] as $k) if ($old[$k]!==$config[$k]) throw new DomainException('更改服务器或账号时须重新输入授权码。');
            $password=$old['password'];
            if ($password==='') throw new DomainException('请填写 SMTP 授权码。');
        }
        $config['password']=$config['auth']?$password:'';
        $path=dataDirectory().'/smtp.key';
        if (!is_file($path)) {
            if (file_put_contents($path,random_bytes(32),LOCK_EX)!==32) throw new RuntimeException('无法保存邮件密钥。');
            chmod($path,0600);
        }
        $key=file_get_contents($path);if (strlen($key)!==32) throw new RuntimeException('邮件密钥无效。');
        $iv=random_bytes(12);$tag='';
        $cipher=openssl_encrypt(json_encode($config,JSON_THROW_ON_ERROR),'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'qsl-admin:smtp');
        if ($cipher===false) throw new RuntimeException('无法加密邮件配置。');
        query($db,"INSERT INTO settings(name,value) VALUES('smtp',?) ON CONFLICT(name) DO UPDATE SET value=excluded.value",[base64_encode($iv.$tag.$cipher)]);
    });
}

function accountMailer(PDO $db): PHPMailer
{
    $c=smtpSettings($db);
    if (!$c['enabled']) throw new DomainException('本站暂未启用邮件发送，请联系管理员。');
    $mail=new PHPMailer(true);
    $mail->isSMTP();$mail->CharSet='UTF-8';$mail->Encoding='base64';$mail->SMTPDebug=0;
    $mail->Host=$c['host']==='::1'?'[::1]':$c['host'];$mail->Port=$c['port'];
    $mail->SMTPSecure=$c['encryption']==='none'?'':$c['encryption'];$mail->SMTPAutoTLS=$c['encryption']!=='none';
    $mail->SMTPAuth=$c['auth'];$mail->Username=$c['username'];$mail->Password=$c['password'];
    $mail->SMTPOptions=['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]];
    $mail->Timeout=$c['timeout'];$mail->getSMTPInstance()->Timelimit=$mail->Timeout;
    $mail->setFrom($c['from_address'],$c['from_name']);if ($c['reply_to']!=='') $mail->addReplyTo($c['reply_to']);
    return $mail;
}

function sendAccountMail(PDO $db,string $to,string $subject,string $body): void
{
    $mail=accountMailer($db);
    try {
        $mail->addAddress($to);$mail->Subject=$subject;$mail->Body=$body;$mail->send();
    } catch (Throwable) {throw new DomainException('邮件未能发送，请稍后重试或请管理员检查邮件设置。');}
    finally {$mail->smtpClose();}
}

function sendMemberChallenge(PDO $db,int $id,int $revision,string $purpose,string $address): void
{
    $address=emailAddress($address);
    $code=strtoupper(bin2hex(random_bytes(16)));$digest=hash('sha256',$code);$now=time();
    $prior=atomic($db,function () use($db,$id,$revision,$purpose,$address,$digest,$now) {
        $m=one($db,'SELECT recovery_email FROM members WHERE id=? AND revision=?',[$id,$revision]);
        if (!$m || ($purpose==='reset' && $m['recovery_email']!==$address)) throw new DomainException('账号资料已更新，请重新操作。');
        query($db,'DELETE FROM member_mail_challenges WHERE expires_at<=?',[$now]);
        $prior=one($db,'SELECT * FROM member_mail_challenges WHERE member_id=? AND purpose=?',[$id,$purpose]);
        if ($prior && $now-(int)$prior['issued_at']<60) throw new DomainException('请稍后再申请新邮件。');
        query($db,'INSERT INTO member_mail_challenges(member_id,purpose,address,token_hash,revision,issued_at,expires_at) VALUES(?,?,?,?,?,?,?)
            ON CONFLICT(member_id,purpose) DO UPDATE SET address=excluded.address,token_hash=excluded.token_hash,revision=excluded.revision,issued_at=excluded.issued_at,expires_at=excluded.expires_at',
            [$id,$purpose,$address,$digest,$revision,$now,$now+900]);
        return $prior;
    });
    try {
        $label=$purpose==='bind'?'绑定找回邮箱':'找回个人密码';
        sendAccountMail($db,$address,APP_NAME.' · '.$label,$label."的一次性验证码：\n\n".implode('-',str_split($code,4))."\n\n15 分钟内有效。如非本人操作，请忽略此邮件。");
    } catch (Throwable $e) {
        atomic($db,function () use($db,$id,$purpose,$digest,$prior) {
            $removed=query($db,'DELETE FROM member_mail_challenges WHERE member_id=? AND purpose=? AND token_hash=?',[$id,$purpose,$digest]);
            if ($removed->rowCount() && $prior && (int)$prior['expires_at']>time()) {
                query($db,'INSERT INTO member_mail_challenges(member_id,purpose,address,token_hash,revision,issued_at,expires_at) VALUES(?,?,?,?,?,?,?)',
                    [$id,$purpose,$prior['address'],$prior['token_hash'],$prior['revision'],$prior['issued_at'],$prior['expires_at']]);
            }
        });
        throw $e;
    }
}

function confirmMemberEmail(PDO $db,array $member,array $d): void
{
    limitAttempts($db,'email-confirm-'.$member['id'],15,600);
    $digest=hash('sha256',strtoupper(str_replace([' ','-'],'',field($d,'code',64,true))));
    atomic($db,function () use($db,$member,$digest) {
        $challenge=one($db,"SELECT c.address FROM member_mail_challenges c JOIN members m ON m.id=c.member_id
            WHERE c.member_id=? AND c.purpose='bind' AND c.token_hash=? AND c.expires_at>? AND c.revision=m.revision AND m.revision=?",
            [$member['id'],$digest,time(),$member['revision']]);
        if (!$challenge) throw new DomainException('邮箱验证码无效或已过期。');
        query($db,'UPDATE members SET recovery_email=? WHERE id=?',[$challenge['address'],$member['id']]);
        query($db,'DELETE FROM member_mail_challenges WHERE member_id=?',[$member['id']]);
    });
}

function requestRecoveryMail(PDO $db,array $d): void
{
    limitAttempts($db,'recovery-mail',10,600);
    $address=field($d,'email',254);$name=field($d,'username',32);
    $m=one($db,"SELECT id,revision,recovery_email FROM members WHERE username=? AND recovery_email!='' AND recovery_email=? COLLATE NOCASE",[$name,$address]);
    if ($m) {
        try {sendMemberChallenge($db,(int)$m['id'],(int)$m['revision'],'reset',$m['recovery_email']);}
        catch (DomainException) { /* Public responses are identical for mismatches, cooldown and delivery failures. */ }
    }
    $_SESSION['reset_mail_requested']=true;go('member-recover');
}

function memberEmailPage(PDO $db,array $m): void
{
    titleBlock('找回邮箱','确认邮箱后，忘记密码时可通过邮件获取一次性恢复码。',linkTo('mine','我的 QSL'));
    if (!empty($_SESSION['mail_notice'])) {notice($_SESSION['mail_notice']);unset($_SESSION['mail_notice']);}
    panel('绑定或更换邮箱',$m['recovery_email']!==''?'已验证邮箱：'.$m['recovery_email']:'尚未绑定找回邮箱。');
    echo formStart('email-bind','member-email').input('email','找回邮箱','','required type="email" maxlength="254" autocomplete="email"')
        .input('current_password','当前个人密码','','required type="password" autocomplete="current-password"').btn('发送绑定验证码').'</form></section>';
    $pending=one($db,"SELECT address FROM member_mail_challenges WHERE member_id=? AND purpose='bind' AND revision=? AND expires_at>?",[$m['id'],$m['revision'],time()]);
    if ($pending) {
        panel('确认邮箱','请输入发送至 '.$pending['address'].' 的验证码。');
        echo formStart('email-confirm','member-email').input('code','邮箱验证码','','required maxlength="64" autocomplete="one-time-code"').btn('验证并绑定').'</form></section>';
    }
}

function mailSettingsPage(PDO $db): void
{
    $c=smtpSettings($db);
    titleBlock('邮件设置','配置验证邮箱和找回密码所用的 SMTP 服务。',linkTo('accounts','账号管理'));
    if (!empty($_SESSION['mail_notice'])) {notice($_SESSION['mail_notice']);unset($_SESSION['mail_notice']);}
    panel('发件配置',$c['enabled']?'邮件服务已启用':'邮件服务尚未启用');
    echo formStart('smtp-save','mail-settings').'<div class="fields">'.choices('enabled','邮件服务',['1'=>'启用','0'=>'停用'],$c['enabled']?'1':'0')
        .input('host','SMTP 主机',$c['host'],'required maxlength="253"').input('port','端口',$c['port'],'required type="number" min="1" max="65535"')
        .choices('encryption','连接加密',['tls'=>'STARTTLS','ssl'=>'隐式 TLS','none'=>'本机免认证测试'],$c['encryption'])
        .choices('auth','SMTP 认证',['1'=>'需要认证','0'=>'免认证'],$c['auth']?'1':'0')
        .input('username','SMTP 用户名',$c['username'],'maxlength="254" autocomplete="off"')
        .input('password','授权码（留空保留已有授权码）','','type="password" maxlength="2048" autocomplete="new-password"')
        .input('from_address','发件邮箱',$c['from_address'],'required type="email"').input('from_name','发件人名称',$c['from_name'],'maxlength="120"')
        .input('reply_to','回复邮箱（可选）',$c['reply_to'],'type="email"').'</div>'.btn('保存邮件设置').'</form></section>';
    panel('发送测试邮件');echo formStart('smtp-test','mail-settings').input('to','测试收件邮箱','','required type="email"').btn('发送测试邮件','secondary').'</form></section>';
}
