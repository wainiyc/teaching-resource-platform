<?php
declare(strict_types=1);

/**
 * 林西县第二小学教学资源平台 · PHP 版公共引导
 * 所有请求统一带 X-App-Version；api 路径的 404/405 返回 JSON 并附版本与成因提示。
 */

const APP_VERSION  = '2.0.0';
const APP_BUILD    = '2026-11-10';
const APP_FEATURES = ['php-mysql', 'init-wizard-modal', 'non-video-preview', 'chunk-upload-4m', 'range-stream'];
const MAX_FILE_SIZE = 10 * 1024 * 1024 * 1024; // 10G = 10 * 1024 MB
const CHUNK_SIZE    = 4 * 1024 * 1024;          // 4MB 分片

define('BASE_DIR', dirname(__DIR__));
define('CONFIG_FILE', BASE_DIR . '/config.json');
define('STORAGE_DIR', BASE_DIR . '/storage');
define('FILES_DIR',  STORAGE_DIR . '/files');
define('CHUNKS_DIR', STORAGE_DIR . '/chunks');

header('X-App-Version: ' . APP_VERSION);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

mb_internal_encoding('UTF-8');
date_default_timezone_set('Asia/Shanghai');

function json_out(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ok(array $data = []): void
{
    json_out(['ok' => true] + $data);
}

function fail(string $msg, int $code = 400, array $extra = []): void
{
    json_out(['ok' => false, 'error' => $msg, 'version' => APP_VERSION] + $extra, $code);
}

function not_found(string $path, string $hint = '接口地址不存在，请检查是否为同级相对路径且不带前导斜杠'): void
{
    fail('接口不存在：api/' . $path, 404, ['hint' => $hint, 'version' => APP_VERSION]);
}

function method_not_allowed(string $allow): void
{
    fail('请求方法不允许，该接口仅支持 ' . $allow, 405, [
        'hint' => '请检查请求方法与接口路径是否匹配',
        'version' => APP_VERSION,
    ]);
}

function body(): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $raw = file_get_contents('php://input');
    $d = json_decode($raw ?: '[]', true);
    return $cache = (is_array($d) ? $d : []);
}

function body_key(string $k, $default = '')
{
    $b = body();
    return array_key_exists($k, $b) ? $b[$k] : $default;
}

function load_config(): ?array
{
    if (!is_file(CONFIG_FILE)) {
        return null;
    }
    $j = json_decode((string)file_get_contents(CONFIG_FILE), true);
    return is_array($j) ? $j : null;
}

function save_config(array $cfg): void
{
    $txt = json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if (file_put_contents(CONFIG_FILE, $txt, LOCK_EX) === false) {
        throw new RuntimeException('config.json 写入失败，请检查站点根目录写权限');
    }
    @chmod(CONFIG_FILE, 0600);
}

/** 用指定配置建立 PDO；$withDb=false 时连接不指定库名（用于建库/探测） */
function pdo_from(array $cfg, bool $withDb = true): PDO
{
    $d = $cfg['db'] ?? [];
    $dsn = 'mysql:host=' . ($d['host'] ?? '127.0.0.1')
        . ';port=' . ($d['port'] ?? '3306')
        . ($withDb ? ';dbname=' . ($d['name'] ?? '') : '')
        . ';charset=' . ($d['charset'] ?? 'utf8mb4');
    return new PDO($dsn, (string)($d['user'] ?? ''), (string)($d['pass'] ?? ''), [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 8,
    ]);
}

function db(?array $cfg = null): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $cfg = $cfg ?? load_config();
    if (!$cfg || empty($cfg['db'])) {
        throw new RuntimeException('系统尚未初始化，请先访问 init.html 完成初始化');
    }
    $pdo = pdo_from($cfg, true);
    return $pdo;
}

function session_on(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_name('LX2SESS');
        session_start([
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
        ]);
    }
}

function is_logged_in(): bool
{
    session_on();
    return !empty($_SESSION['admin']);
}

function require_login(): void
{
    if (!is_logged_in()) {
        fail('登录状态已失效，请重新登录', 401);
    }
}

function setting(PDO $pdo, string $k, $default = null)
{
    $s = $pdo->prepare('SELECT v FROM settings WHERE k = ?');
    $s->execute([$k]);
    $v = $s->fetchColumn();
    return $v === false ? $default : $v;
}

function set_setting(PDO $pdo, string $k, string $v): void
{
    $s = $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
    $s->execute([$k, $v]);
}

/** 唯一 ID：毫秒时间戳 + 随机数，用作实际存储文件名 */
function new_id(): string
{
    return (string)(int)round(microtime(true) * 1000)
        . str_pad((string)random_int(0, 99999), 5, '0', STR_PAD_LEFT);
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function ext_of(string $name): string
{
    return strtolower(pathinfo($name, PATHINFO_EXTENSION));
}

function mime_of(string $name): string
{
    $map = [
        'pdf' => 'application/pdf',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml',
        'bmp' => 'image/bmp',
        'txt' => 'text/plain', 'md' => 'text/markdown', 'csv' => 'text/csv',
        'log' => 'text/plain', 'json' => 'application/json',
        'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg',
        'm4a' => 'audio/mp4', 'aac' => 'audio/aac',
        'mp4' => 'video/mp4', 'webm' => 'video/webm', 'ogv' => 'video/ogg',
        'mov' => 'video/quicktime', 'm4v' => 'video/x-m4v', 'avi' => 'video/x-msvideo',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'zip' => 'application/zip', 'rar' => 'application/x-rar-compressed',
        '7z' => 'application/x-7z-compressed',
    ];
    return $map[ext_of($name)] ?? 'application/octet-stream';
}

function is_video_ext(string $ext): bool
{
    return in_array($ext, ['mp4', 'webm', 'ogv', 'mov', 'm4v', 'avi', 'mkv'], true);
}

/** U5：非视频可预览类型判定 */
function preview_type_of(string $ext): string
{
    if ($ext === 'pdf') return 'pdf';
    if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'bmp'], true)) return 'image';
    if (in_array($ext, ['txt', 'md', 'csv', 'log', 'json'], true)) return 'text';
    if (in_array($ext, ['mp3', 'wav', 'ogg', 'm4a', 'aac'], true)) return 'audio';
    return 'none';
}

function ensure_dirs(): void
{
    foreach ([STORAGE_DIR, FILES_DIR, CHUNKS_DIR] as $d) {
        if (!is_dir($d) && !@mkdir($d, 0755, true) && !is_dir($d)) {
            throw new RuntimeException('目录不可写：' . $d);
        }
    }
}

/** 清理超过 12 小时的分片残留目录 */
function clean_stale_chunks(): int
{
    if (!is_dir(CHUNKS_DIR)) return 0;
    $n = 0;
    foreach (glob(CHUNKS_DIR . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (filemtime($dir) < time() - 12 * 3600) {
            foreach (glob($dir . '/*') ?: [] as $f) @unlink($f);
            if (@rmdir($dir)) $n++;
        }
    }
    return $n;
}

function valid_upload_id(string $id): bool
{
    return (bool)preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id);
}

function human_size($bytes): string
{
    $b = (float)$bytes;
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    while ($b >= 1024 && $i < count($units) - 1) { $b /= 1024; $i++; }
    return ($i === 0 ? (string)(int)$b : number_format($b, 2)) . ' ' . $units[$i];
}
