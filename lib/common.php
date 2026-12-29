<?php
declare(strict_types=1);
function atomic(PDO $db, callable $work): mixed
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $result = $work();
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}

function query(PDO $db, string $sql, array $args = []): PDOStatement
{
    $stmt = $db->prepare($sql);
    $stmt->execute($args);
    return $stmt;
}

function one(PDO $db, string $sql, array $args = []): array
{
    return query($db, $sql, $args)->fetch() ?: [];
}

function timestamp(): string { return date('Y-m-d H:i:s'); }
function field(array $data, string $key, int $max, bool $required = false): string
{
    $value = $data[$key] ?? '';
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) throw new DomainException('输入格式无效。');
    $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
    if (($required && $value === '') || mb_strlen($value) > $max || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
        throw new DomainException('请检查必填项和字段长度。');
    }
    return $value;
}

function number(mixed $value, int $max = PHP_INT_MAX): int
{
    $n = filter_var($value, FILTER_VALIDATE_INT);
    if (!$n || $n < 1 || $n > $max) throw new DomainException('请输入范围内的正整数。');
    return $n;
}

function requestKey(array $data): string
{
    $key = field($data, 'request_key', 32, true);
    if (!preg_match('/^[0-9a-f]{32}$/D', $key)) throw new DomainException('操作凭据已失效，请刷新页面。');
    return $key;
}

function checkedDate(string $value): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) throw new DomainException('请填写有效的日期。');
    return $value;
}

function requestIsHttps(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS'])!=='off') return true;
    // 反代必须覆盖客户端提供的 X-Forwarded-Proto。仅信任回环和显式列出的代理 IP。
    $remote=$_SERVER['REMOTE_ADDR']??'';
    $trusted=array_map('trim',explode(',',(string)getenv('QSL_ADMIN_TRUSTED_PROXIES')));
    return $remote!=='' && (in_array($remote,['127.0.0.1','::1'],true) || in_array($remote,$trusted,true))
        && strtolower(trim($_SERVER['HTTP_X_FORWARDED_PROTO']??''))==='https';
}

function sessionInit(): void
{
    $dir = dataDirectory().'/sessions';
    if (!is_dir($dir) && !mkdir($dir, 0700) && !is_dir($dir)) throw new RuntimeException('无法创建会话目录。');
    session_save_path($dir);
    session_name(getenv('QSL_ADMIN_SESSION_NAME')?:'qsl_admin_private');
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params(['lifetime'=>0,'path'=>'/','httponly'=>true,'samesite'=>'Lax','secure'=>requestIsHttps()]);
    session_start();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function signedIn(PDO $db): array
{
    if (empty($_SESSION['uid'])) return [];
    $user = one($db,'SELECT id,username,display_name,role,revision FROM users WHERE id=? AND enabled=1',[$_SESSION['uid']]);
    if (!$user || (int)$user['revision'] !== (int)($_SESSION['revision'] ?? 0)) {
        unset($_SESSION['uid'], $_SESSION['revision']);
        return [];
    }
    return $user;
}

function loginAs(array $user): void
{
    session_regenerate_id(true);
    $_SESSION = ['uid'=>(int)$user['id'],'revision'=>(int)$user['revision'],'csrf'=>bin2hex(random_bytes(32))];
}

function limitAttempts(PDO $db, string $name, int $limit, int $period): void
{
    $key = hash('sha256', $name.'|'.($_SERVER['REMOTE_ADDR'] ?? ''));
    atomic($db, function () use ($db,$key,$limit,$period) {
        $now = time();
        query($db,'DELETE FROM throttle WHERE until_ts<=?',[$now]);
        $current = one($db,'SELECT hits FROM throttle WHERE bucket=?',[$key]);
        if ((int)($current['hits'] ?? 0) >= $limit) throw new DomainException('提交过于频繁，请稍后再试。');
        query($db,'INSERT INTO throttle VALUES(?,1,?) ON CONFLICT(bucket) DO UPDATE SET hits=hits+1',[$key,$now+$period]);
    });
}

function newAccountPassword(mixed $password): string
{
    if (!is_string($password) || !mb_check_encoding($password,'UTF-8') || mb_strlen($password)<10 || strlen($password)>72 || str_contains($password,"\0")) {
        throw new DomainException('密码至少 10 个字符，最多 72 字节。');
    }
    return $password;
}

function createUser(PDO $db, array $data, string $role, ?int $actor): int
{
    $name = field($data,'username',32,true);
    if (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/D', $name)) throw new DomainException('登录名需为 3 至 32 位字母、数字、点、横线或下划线。');
    $label = field($data,'display_name',60,true);
    $password=newAccountPassword($data['password']??null);
    if (one($db,'SELECT id FROM users WHERE username=?',[$name])) throw new DomainException('这个登录名已被使用。');
    query($db,'INSERT INTO users(username,display_name,password_hash,role) VALUES(?,?,?,?)',[$name,$label,password_hash($password,PASSWORD_DEFAULT),$role]);
    $id = (int)$db->lastInsertId();
    return $id;
}
