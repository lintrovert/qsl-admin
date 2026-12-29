<?php
declare(strict_types=1);
require dirname(__DIR__).'/lib/app.php';
ini_set('display_errors','0');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; frame-ancestors 'none'; object-src 'none'; base-uri 'none'; form-action 'self'");

function staffAction(PDO $db,array $u,array $d,string $action): never
{
    if (str_starts_with($action,'label_')) printAction($db,$u,$d);
    if ($action==='scan-details') go('card',['id'=>saveScanDetails($db,$d)]);
    if (str_starts_with($action,'scan-')) scanAction($db,$u,$d,$action);
    switch ($action) {
        case 'hota':
            updateAction($db,$u,$d);
        case 'site-tls':
            mustAdmin($u);
            changeSiteTls($db,$d);
            go('site-settings');
        case 'site-save':
            mustAdmin($u);
            saveSiteUrl($db,$d);
            go('site-settings');
        case 'ai-config':
            aiSettingsAction($db,$u,$d);
        case 'agent-ask':
            agentAction($db,$u,$d);
        case 'smtp-save':
            mustAdmin($u);saveSmtp($db,$d);$_SESSION['mail_notice']='邮件设置已保存。';go('mail-settings');
        case 'smtp-test':
            mustAdmin($u);limitAttempts($db,'smtp-test-'.$u['id'],5,600);
            sendAccountMail($db,emailAddress(field($d,'to',254,true)),APP_BRAND.' · 邮件测试','这是 '.APP_BRAND.' 管理员发起的 SMTP 配置测试邮件。');
            $_SESSION['mail_notice']='SMTP 服务已接受测试邮件，请检查收件箱。';go('mail-settings');
        case 'station-add':
            $call=callsign($d['callsign']??'');
            atomic($db,function () use($db,$call,$d) {
                if (one($db,'SELECT id FROM stations WHERE callsign=?',[$call])) throw new DomainException('此呼号已在台站清单中。');
                query($db,'INSERT INTO stations(callsign,name,notes,created_at) VALUES(?,?,?,?)',[$call,field($d,'name',80),field($d,'notes',500),timestamp()]);
            });go('stations');
        case 'station-edit':
            $enabled=field($d,'active',1,true);
            if (!in_array($enabled,['0','1'],true)) throw new DomainException('台站状态无效。');
            query($db,'UPDATE stations SET active=?,name=?,notes=? WHERE id=?',[$enabled,field($d,'name',80),field($d,'notes',500),number($d['id']??0)]);go('stations');
        case 'card-add':
            $id=atomic($db,fn()=>recordCard($db,$d));unset($_SESSION['candidate']);go('card',['id'=>$id]);
        case 'card-edit':
            $id=number($d['id']??0);
            $card=cardInfo($db,$id);
            if ($card['scan_imported']) $d=array_replace($d,array_intersect_key($card,array_flip(['qso_date','band','mode'])));
            $qso=field($d,'qso_date',10);if ($qso!=='') checkedDate($qso);
            $res=query($db,"UPDATE cards SET qso_date=?,band=?,mode=?,recipient=?,address=?,postal=?,notes=?,updated_at=?,version=version+1 WHERE id=? AND version=? AND status IN ('received','draft')",[$qso,field($d,'band',32),field($d,'mode',24),field($d,'recipient',80),field($d,'address',360),field($d,'postal',20),field($d,'notes',500),timestamp(),$id,number($d['version']??0)]);
            if (!$res->rowCount()) throw new DomainException('记录已经变化，请刷新核对。');go('card',['id'=>$id]);
        case 'card-send':
            $id=number($d['id']??0);$date=checkedDate(field($d,'sent_date',10,true));
            if ($date>date('Y-m-d')) throw new DomainException('寄出日期不能晚于今天。');
            $res=query($db,"UPDATE cards SET status='sent',sent_date=?,carrier=?,tracking=?,updated_at=?,version=version+1 WHERE id=? AND status='draft' AND version=?",[$date,field($d,'carrier',60,true),field($d,'tracking',100),timestamp(),$id,number($d['version']??0)]);
            if (!$res->rowCount()) throw new DomainException('仅能交寄当前版本的待寄卡片。');go('card',['id'=>$id]);
        case 'card-sign':
            $id=number($d['id']??0);$res=query($db,"UPDATE cards SET status='delivered',updated_at=?,version=version+1 WHERE id=? AND status='sent'",[timestamp(),$id]);
            if (!$res->rowCount()) throw new DomainException('当前记录无法签收。');go('card',['id'=>$id]);
        case 'verify':
            $id=number($d['id']??0);$decision=field($d,'decision',10,true);
            if (!in_array($decision,['approved','rejected'],true)) throw new DomainException('审核决定无效。');
            atomic($db,function () use($db,$id,$decision,$d) {
                $m=one($db,'SELECT callsign,status,mime FROM members WHERE id=?',[$id]);
                if (!$m || $m['status']!=='pending' || !$m['mime']) throw new DomainException('请先核对待审核的执照。');
                if ($decision==='approved' && one($db,"SELECT id FROM members WHERE callsign=? AND status='approved'",[$m['callsign']])) throw new DomainException('此呼号已经关联其他核准账号。');
                query($db,'UPDATE members SET status=?,reason=? WHERE id=?',[$decision,field($d,'reason',240,$decision==='rejected'),$id]);
            });go('requests');
        case 'approve': go('card',['id'=>approveRequest($db,$d)]);
        case 'reject':
            $id=number($d['id']??0);
            $res=query($db,"UPDATE requests SET status='rejected',reason=? WHERE id=? AND status='pending'",[field($d,'reason',240,true),$id]);
            if (!$res->rowCount()) throw new DomainException('此申请已处理。');go('review',['id'=>$id]);
        case 'qrz-lookup':
            $call=callsign($d['callsign']??'');unset($_SESSION['candidate']);limitAttempts($db,'qrz-'.$u['id'],60,600);
            $_SESSION['candidate']=lookupCom($call)+['peer_call'=>$call,'direction'=>'out'];go('qrz');
        case 'qrz-config':
            mustAdmin($u);saveDirectorySettings(field($d,'username',80,true),field($d,'password',200,true));go('qrz');
        case 'new-user':
            mustAdmin($u);atomic($db,fn()=>createUser($db,$d,'operator',(int)$u['id']));go('accounts');
        case 'toggle-user':
            mustAdmin($u);$enabled=field($d,'enabled',1,true);if (!in_array($enabled,['0','1'],true)) throw new DomainException('账号状态无效。');
            query($db,"UPDATE users SET enabled=?,revision=revision+1 WHERE id=? AND role='operator' AND enabled<>?",[$enabled,number($d['id']??0),$enabled]);go('accounts');
        default: throw new DomainException('未知操作。');
    }
}

function postAction(PDO $db,array $u,array $m,array $d): never
{
    if (!is_string($d['csrf']??null) || !hash_equals($_SESSION['csrf'],$d['csrf'])) {http_response_code(403);throw new DomainException('表单已过期，请刷新。');}
    $action=field($d,'action',32,true);
    if ($action==='logout') {$_SESSION=[];session_regenerate_id(true);go($m?'member-login':'login');}
    if ($action==='setup') {
        if (!setupLocal()) throw new DomainException('首次设置须在服务器本机进行。');
        $id=atomic($db,function () use($db,$d) {
            if (one($db,'SELECT id FROM users LIMIT 1')) throw new DomainException('系统已启用。');
            return createUser($db,$d,'admin',null);
        });loginAs(one($db,'SELECT id,revision FROM users WHERE id=?',[$id]));go('home');
    }
    if (!one($db,'SELECT id FROM users LIMIT 1')) throw new DomainException('请先完成系统设置。');
    if ($action==='login' || $action==='member-login') {
        limitAttempts($db,$action,30,300);
        $sql=$action==='login'?'SELECT * FROM users WHERE username=? AND enabled=1':'SELECT id,password_hash,revision FROM members WHERE username=?';
        $row=one($db,$sql,[field($d,'username',32,true)]);$pw=$d['password']??'';
        if (!$row || !is_string($pw) || !password_verify($pw,$row['password_hash'])) throw new DomainException('登录名或密码不正确。');
        if ($action==='login') {loginAs($row);go('home');}
        loginMember((int)$row['id'],(int)$row['revision']);
    }
    if ($action==='register') {
        limitAttempts($db,'register',15,600);$address=field($d,'email',254);if ($address!=='') emailAddress($address);
        $id=registerMember($db,$d);loginMember($id,1,$address);
    }
    if ($action==='email-reset-request') requestRecoveryMail($db,$d);
    if ($action==='email-bind' || $action==='email-confirm') {
        if (!$m) {http_response_code(403);throw new DomainException('请先登录个人账号。');}
        if ($action==='email-confirm') {
            confirmMemberEmail($db,$m,$d);$_SESSION['mail_notice']='找回邮箱已验证。';
            $next=$_SESSION['mail_next']??null;unset($_SESSION['mail_next']);go($next==='apply'?'apply':'member-email');
        }
        limitAttempts($db,'email-bind-'.$m['id'],8,600);
        $row=one($db,'SELECT password_hash FROM members WHERE id=? AND revision=?',[$m['id'],$m['revision']]);
        if (!$row || !is_string($d['current_password']??null) || !password_verify($d['current_password'],$row['password_hash'])) throw new DomainException('当前个人密码不正确。');
        sendMemberChallenge($db,(int)$m['id'],(int)$m['revision'],'bind',field($d,'email',254,true));
        $_SESSION['mail_notice']='验证码已发送，请查收。';go('member-email');
    }
    if ($action==='member-key-issue' || $action==='member-key-assist') issueRecoveryReceipt($db,$u,$m,$d,$action==='member-key-assist');
    if ($action==='member-reset') {
        $id=redeemMemberKey($db,$d);
        if ((int)($_SESSION['member_id']??0)===$id) {
            session_regenerate_id(true);$_SESSION=['csrf'=>bin2hex(random_bytes(32))];
        }
        $_SESSION['password_reset_done']=true;go('member-login');
    }
    if (in_array($action,['proof','apply','cancel','member-sign'],true)) {
        if (!$m) {http_response_code(403);throw new DomainException('请先登录个人账号。');}
        if ($action==='apply') {limitAttempts($db,'apply-'.$m['id'],20,600);submitRequest($db,$m,$d);}
        elseif ($action==='proof') {
            $proof=readProof();if (!$proof || $m['status']==='approved') throw new DomainException('请核对执照资料。');
            storeProof($db,(int)$m['id'],$proof);
        } elseif ($action==='cancel') {
            $res=query($db,"UPDATE requests SET status='cancelled' WHERE id=? AND member_id=? AND status='pending'",[number($d['id']??0),$m['id']]);
            if (!$res->rowCount()) throw new DomainException('没有可撤回的申请。');
        } else {
            if ($m['status']!=='approved') throw new DomainException('请先完成呼号核对。');
            $res=query($db,"UPDATE cards SET status='delivered',updated_at=?,version=version+1 WHERE id=? AND status='sent' AND qsl_owner(peer_call)=?",[timestamp(),number($d['id']??0),$m['callsign']]);
            if (!$res->rowCount()) throw new DomainException('没有可由本人签收的记录。');
        }
        go('mine');
    }
    if (!$u) {http_response_code(403);throw new DomainException('请登录管理账号。');}
    staffAction($db,$u,$d,$action);
}

function accountPage(PDO $db): void
{
    titleBlock('账号管理','维护工作人员及账号服务。',linkTo('site-settings','站点设置').linkTo('updates','系统更新').linkTo('scan-settings','AI 模型设置').linkTo('mail-settings','邮件设置').linkTo('member-assist','协助个人账号恢复'));
    echo '<div class="split"><div>';panel('管理账号');
    foreach ($db->query('SELECT id,username,display_name,enabled,role FROM users ORDER BY id') as $u) {
        echo '<article class="station-card"><strong>'.h($u['display_name']).'</strong><p>'.h($u['username']).' · '.($u['role']==='admin'?'管理员':'工作人员').' · '.($u['enabled']?'启用':'停用').'</p>';
        if ($u['role']==='operator') echo formStart('toggle-user','accounts',[],['id'=>$u['id'],'enabled'=>$u['enabled']?'0':'1']).btn($u['enabled']?'停用':'恢复','secondary small').'</form>';
        echo '</article>';
    }
    echo '</section></div><aside>';panel('开通工作人员');echo formStart('new-user','accounts').input('username','登录名','','required').input('display_name','姓名或呼号','','required').input('password','初始密码（至少 10 个字符）','','type="password" required').btn('创建账号').'</form></section></aside></div>';
}

function qrzPage(array $u): void
{
    titleBlock('QRZ.COM 邮寄地址查询','从呼号目录核对台主的邮寄资料和 QSL 路径。');
    panel('按呼号查询');echo formStart('qrz-lookup','qrz').input('callsign','对方呼号','','required maxlength="32"').btn('查询地址').'</form>';
    if (!empty($_SESSION['candidate'])) {
        $c=$_SESSION['candidate'];echo '<p><strong>'.h($c['peer_call'].' · '.$c['recipient']).'</strong><br>'.nl2br(h($c['address'])).' '.h($c['postal']).'</p><p>'.h($c['note']).'</p>'.linkTo('new-card','带入发卡登记',['use_address'=>1]);
    }echo '</section>';
    if ($u['role']==='admin') {panel('XML 数据账号');echo formStart('qrz-config','qrz').input('username','QRZ.COM 用户名','','required').input('password','QRZ.COM 密码','','type="password" required').btn('保存配置').'</form></section>';}
}

$titles=['setup'=>'启用系统','login'=>'管理员登录','member-login'=>'个人登录','register'=>'注册','home'=>'管理工作台','stations'=>'托管台站','cards'=>'收发卡台账','new-card'=>'登记卡片','card'=>'卡片详情','labels'=>'标签管理','print'=>'打印标签','requests'=>'申请审核','review'=>'申请详情','verify'=>'核对呼号','proof-file'=>'电台执照','mine'=>'我的 QSL','apply'=>'申请卡片','accounts'=>'账号管理','reference'=>'呼号与卡局目录','qrz'=>'地址查询'];
$titles+=['member-recover'=>'找回个人密码','member-key'=>'个人密码恢复码','member-assist'=>'协助账号恢复','member-email'=>'找回邮箱','mail-settings'=>'邮件设置'];
$titles+=['agent'=>COPILOT_NAME,'scan'=>'AI 智能识卡','scan-image'=>'卡片图像','scan-settings'=>'AI 模型设置'];
$titles+=['install'=>'添加到主屏幕','site-settings'=>'站点设置','launch'=>'打开应用','updates'=>'系统更新'];
$u=[];$m=[];$view='login';$d=[];$error='';ob_start();
try {
    $route=rtrim(explode('?',$_SERVER['REQUEST_URI']??'',2)[0],'/');
    if (str_ends_with($route,'/'.HOTA_PUSH_PATH) || ($_GET['view']??'')==='hota-push') hotaPush(database());
    sessionInit();$db=database();$u=signedIn($db);$m=memberSession($db);
    $view=field($_GET,'view',24)?:($u?'home':($m?'mine':'login'));
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if (!in_array($method,['GET','HEAD','POST'],true)) {http_response_code(405);header('Allow: GET, HEAD, POST');exit;}
    if (!isset($titles[$view])) {http_response_code(404);throw new DomainException('找不到此页面。');}
    if ($view==='launch') launchFromHomeScreen($db,$method);
    if (!one($db,'SELECT id FROM users LIMIT 1') && !in_array($view,['reference','install'],true)) $view='setup';
    elseif ($view==='setup') go('login');
    if (in_array($view,['mine','apply','member-key','member-email'],true)) {if (!$m) {$_SESSION['member_next']=$view;go('member-login');}}
    elseif (!$u && !in_array($view,['login','member-login','member-recover','register','reference','setup','install'],true)) go('login');
    if (in_array($view,['accounts','member-assist','mail-settings','scan-settings','site-settings','updates'],true)) mustAdmin($u);
    if ($view==='updates' && $method==='GET' && ($_GET['status']??'')==='1') hotaStatus($db);
    if ($view==='site-settings' && $method==='GET' && ($_GET['status']??'')==='1') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['status'=>siteTlsState($db)['status']],JSON_THROW_ON_ERROR);
        exit;
    }
    if ($u && one($db,'SELECT 1 FROM scan_batches WHERE expires<=? LIMIT 1',[time()])) {
        query($db,'DELETE FROM scan_batches WHERE expires<=?',[time()]);
    }
    if ($view==='scan-image') scanImage($db,$u,$_GET);
    if ($method==='POST') {
        if (in_array($view,['scan','site-settings'],true) && !$_POST && !empty($_SERVER['CONTENT_LENGTH'])) throw new DomainException('上传未完成，请缩小文件或检查 PHP 的 post_max_size。');
        try {postAction($db,$u,$m,$_POST);}
        catch (DomainException $e) {
            $error=$e->getMessage();$d=$_POST;unset($d['api_key']);
            if (http_response_code()<400) http_response_code(422);
            if ($view==='scan-settings' && ($d['ajax']??'')==='1' && ($d['action']??'')==='ai-config') {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['message'=>$error],JSON_THROW_ON_ERROR);
                exit;
            }
        }
    }
    if ($view==='proof-file') {
        $file=one($db,'SELECT mime,proof FROM members WHERE id=? AND proof IS NOT NULL',[number($_GET['id']??0)]);
        if (!$file) throw new DomainException('无执照资料。');header('Content-Type: '.$file['mime']);
        if ($file['mime']==='application/pdf') header('Content-Disposition: attachment; filename="station-license.pdf"');
        if ($method!=='HEAD') echo $file['proof'];exit;
    }
    if ($view==='print') {printCardPage($db,$_GET);exit;}
    showHeader($view,$titles[$view],$u,$m);if ($error!=='') notice($error,'error');
    match($view) {
        'updates'=>updatesPage($db),
        'site-settings'=>siteSettingsPage($db,$d),'install'=>homeInstallPage($db,$u),
        'setup','login','member-login'=>loginPage($view,$d),'register'=>registerPage($d),'home'=>overview($db),
        'member-recover'=>recoverPage($d),'member-key'=>keyPage($db,$m),'member-assist'=>assistedRecoveryPage($db),
        'member-email'=>memberEmailPage($db,$m),'mail-settings'=>mailSettingsPage($db),
        'stations'=>stationsPage($db,$d),'cards'=>cardsPage($db),'new-card'=>newCardPage($db,$d),'card'=>cardPage($db,number($_GET['id']??0),$d),
        'labels'=>printDesk($db,$u,$d),'requests'=>reviewQueue($db),'review'=>reviewPage($db,number($_GET['id']??0)),
        'verify'=>verificationPage($db,number($_GET['id']??0)),'mine'=>minePage($db,$m),'apply'=>applyPage($db,$m,$d),
        'reference'=>referencePage($db,$_GET),'accounts'=>accountPage($db),'qrz'=>qrzPage($u),
        'agent'=>agentPage($db,$u,$d),'scan'=>scanPage($db,$u,$d),'scan-settings'=>aiSettingsPage($db)
    };showEnd();
} catch (Throwable $e) {
    ob_clean();$expected=$e instanceof DomainException;
    if (!$expected) error_log(APP_NAME.' '.get_class($e).' '.basename($e->getFile()).' '.$e->getLine());
    if (http_response_code()<400) http_response_code($expected?422:500);
    if (isset($_SESSION['csrf'])) {showHeader('','操作提示',$u,$m);notice($expected?$e->getMessage():'操作未完成，请检查服务日志。','error');showEnd();}
    else echo '服务暂不可用。';
}
