<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Shanghai');
if (!defined('DESK_EDITION')) require_once __DIR__.'/runtime.php';
require_once __DIR__.'/brand.php';
const CARD_STATES=['received'=>'已收卡','draft'=>'待寄','sent'=>'已寄出','delivered'=>'已签收'];
const REVIEW_STATES=['pending'=>'待审核','approved'=>'已通过','rejected'=>'已退回','cancelled'=>'已撤回'];

require_once __DIR__.'/common.php';
require_once __DIR__.'/private_settings.php';
require_once __DIR__.'/html.php';
require_once __DIR__.'/home_screen.php';
require_once __DIR__.'/site_tls.php';
require_once __DIR__.'/hota.php';
require_once __DIR__.'/updates.php';
require_once __DIR__.'/reference.php';
require_once __DIR__.'/qrz.php';
require_once __DIR__.'/printing.php';
require_once __DIR__.'/portal.php';
require_once __DIR__.'/recovery.php';
require_once __DIR__.'/mail.php';
require_once __DIR__.'/desk.php';
require_once __DIR__.'/scan_model.php';
require_once __DIR__.'/ai_catalog.php';
require_once __DIR__.'/ai_service.php';
require_once __DIR__.'/agent.php';
require_once __DIR__.'/scan_settings.php';
require_once __DIR__.'/scan_review.php';
require_once __DIR__.'/scan_details.php';
require_once __DIR__.'/scan.php';
require_once __DIR__.'/scan_page.php';

function dataDirectory(): string
{
    $dir=deskData();
    if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('数据目录不可用。');
    return $dir;
}

function database(): PDO
{
    static $db;
    if ($db) return $db;
    $db=new PDO('sqlite:'.dataDirectory().'/manager.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout=8000');$db->exec('PRAGMA foreign_keys=ON');
    $db->sqliteCreateFunction('qsl_owner','referenceHomeCall',1,PDO::SQLITE_DETERMINISTIC);
    if ((int)$db->query('PRAGMA user_version')->fetchColumn()<DESK_SCHEMA) {
        $db->exec('PRAGMA journal_mode=WAL');
        atomic($db,function () use($db) {
            $version=(int)$db->query('PRAGMA user_version')->fetchColumn();
            if ($version>=DESK_SCHEMA) return;
            $files=$version===0?['schema.sql','print-schema.sql']:[];
            if ($version<2) $files[]='migrations/002-member-recovery.sql';
            if ($version<3) $files[]='migrations/003-recovery-email.sql';
            $files[]='migrations/004-scan.sql';
            foreach ($files as $f) {
                $sql=file_get_contents(dirname(__DIR__).'/'.$f);
                if (!$sql) throw new RuntimeException('缺少数据库结构。');
                $db->exec($sql);
            }
            $db->exec('PRAGMA user_version='.DESK_SCHEMA);
        });
    }
    return $db;
}

function memberSession(PDO $db): array
{
    if (empty($_SESSION['member_id'])) return [];
    $member=one($db,'SELECT id,username,callsign,status,reason,mime,revision,recovery_email FROM members WHERE id=?',[$_SESSION['member_id']]);
    // Sessions issued by version 1 predate the revision field and can only represent revision 1.
    if (!$member || (int)$member['revision']!==(int)($_SESSION['member_revision']??1)) {
        session_regenerate_id(true);
        $_SESSION=['csrf'=>bin2hex(random_bytes(32))];
        return [];
    }
    $_SESSION['member_revision']=(int)$member['revision'];
    return $member;
}

function loginMember(int $id,int $revision,string $newEmail=''): never
{
    $next=($_SESSION['member_next']??'')==='apply'?'apply':'mine';
    session_regenerate_id(true);
    $_SESSION=['csrf'=>bin2hex(random_bytes(32)),'member_id'=>$id,'member_revision'=>$revision];
    if ($newEmail!=='') {
        $_SESSION['mail_next']=$next;
        try {
            sendMemberChallenge(database(),$id,$revision,'bind',$newEmail);
            $_SESSION['mail_notice']='验证码已发送，请查收邮件并确认绑定。';
        } catch (DomainException $e) {$_SESSION['mail_notice']=$e->getMessage();}
        go('member-email');
    }
    go($next);
}

function setupLocal(): bool
{
    return in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)
        && preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/Di',$_SERVER['HTTP_HOST']??'')
        && empty($_SERVER['HTTP_FORWARDED']) && empty($_SERVER['HTTP_X_FORWARDED_FOR']);
}

function mustAdmin(array $user): void
{
    if (($user['role']??'')!=='admin') {http_response_code(403);throw new DomainException('需要管理员权限。');}
}

function formKey(array $d=[]): array {return ['request_key'=>$d['request_key']??bin2hex(random_bytes(16))];}

function showHeader(string $view,string $title,array $staff,array $member): void
{
    $menu=$staff?['home'=>'总览','agent'=>COPILOT_NAME,'stations'=>'托管台站','cards'=>'收发卡台账','requests'=>'申请审核','labels'=>'标签','reference'=>'呼号与卡局目录','qrz'=>'地址查询']:
        ($member?['mine'=>'我的 QSL','apply'=>'申请卡片','reference'=>'呼号与卡局目录']:['login'=>'管理员登录','member-login'=>'个人登录','register'=>'注册','reference'=>'呼号与卡局目录']);
    if (($staff['role']??'')==='admin') $menu['accounts']='账号管理';
    echo '<!doctype html><html lang="zh-CN"><head>'.brandHead($title);
    if (in_array($view,['install','site-settings'],true)) echo '<script defer src="'.deskAsset('vendor/qrcode-generator/qrcode.js').'"></script>';
    echo '<script defer src="'.deskAsset('home-screen.js').'"></script></head><body data-view="'.h($view).'"><header class="mast"><div class="mast-inner">'
        .'<a class="brand" href="'.h(url($staff?'home':($member?'mine':'login'))).'" aria-label="'.h(APP_BRAND).'">'
        .'<img class="brand-mark" src="'.deskAsset('73desk.svg').'" width="44" height="44" alt="">'
        .'<span><strong>'.h(APP_NAME).'</strong><small>'.h(APP_NAME_ZH).'</small></span></a><nav class="menu" aria-label="主导航">';
    $active=['card'=>'cards','new-card'=>'cards','scan'=>'cards','site-settings'=>'accounts','updates'=>'accounts','scan-settings'=>'accounts','review'=>'requests','verify'=>'requests','print'=>'labels'][$view]??$view;
    foreach ($menu as $key=>$text) echo '<a href="'.h(url($key)).'"'.($active===$key?' aria-current="page"':'').'>'.h($text).'</a>';
    echo '</nav>';
    if ($staff || $member) echo '<div class="account">'.h($staff['display_name']??$member['callsign']).formStart('logout',$staff?'home':'mine',[],[],'inline-form').btn('退出','secondary small').'</form></div>';
    echo '</div></header><main class="wrap stack">';
    if (($staff['role']??'')==='admin' && $view!=='updates') {
        echo '<aside class="notice" hidden data-release-notice><a href="'.h(url('updates')).'"></a></aside><script src="'.deskAsset('updates.js').'" defer></script>';
    }
}

function showEnd(): void
{
    echo '</main><footer class="foot"><span lang="en">'.h(APP_FULL_NAME).'</span>'
        .'<a class="home-install-link" href="'.h(url('install')).'">'.homeShareIcon().'添加到主屏幕</a>'
        .'<span class="brand-motto"><strong>'.h(APP_TAGLINE).'</strong><span lang="en">'.h(APP_TAGLINE_EN).'</span></span>'
        .'</footer></body></html>';
}

function loginPage(string $view,array $d): void
{
    $setup=$view==='setup';$title=$setup?'创建首位管理员':($view==='member-login'?'个人登录':'管理员登录');
    titleBlock($title,$view==='member-login'?'查看本人呼号对应的收发卡记录并申请卡片。':'集中管理托管台站的 QSL 收发卡记录。');
    echo '<div class="auth-card">';panel($setup?'首次设置':'登录账号');
    if ($view==='member-login' && !empty($_SESSION['password_reset_done'])) {
        unset($_SESSION['password_reset_done']);
        notice('个人密码已重设，请使用新密码登录。','success');
    }
    echo formStart($view,$view).input('username','登录名',$d['username']??'','required maxlength="32" autocomplete="username"');
    if ($setup) echo input('display_name','管理员姓名或呼号','','required maxlength="60"');
    echo input('password',$setup?'密码（至少 10 个字符）':'密码','','required type="password" autocomplete="'.($setup?'new-password':'current-password').'"');
    echo '<div class="actions">'.btn($setup?'创建管理员':'登录');
    if ($view==='member-login') echo linkTo('register','注册个人账号').linkTo('member-recover','忘记密码',[],'button plain');
    echo '</div></form></section></div>';
}
