<?php
declare(strict_types=1);

/**
 * 单入口路由：站点所有 api/xxx 相对路径请求都重写到这里。
 * 既支持 PATH_INFO / REQUEST_URI 解析，也支持 Nginx rewrite 传入的 __path 参数。
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/init.php';
require_once __DIR__ . '/portal.php';
require_once __DIR__ . '/admin.php';
require_once __DIR__ . '/stream.php';

$uri     = $_SERVER['REQUEST_URI'] ?? '';
$path    = (string)(parse_url($uri, PHP_URL_PATH) ?? '');
$pos     = strrpos($path, '/api/');
$fromUri = $pos !== false ? trim(substr($path, $pos + 5), '/') : '';
$fromGet = trim((string)($_GET['__path'] ?? ''), '/');
// 宝塔伪静态常见两种写法：直接 rewrite 传 __path，或 try_files 内部转发靠 REQUEST_URI
$p = ($fromGet !== '' && $fromGet !== 'index.php') ? $fromGet : (($fromUri === 'index.php') ? '' : $fromUri);
$method  = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$parts   = $p === '' ? [] : explode('/', $p);
$head    = $parts[0] ?? '';
$sub     = $parts[1] ?? '';
$id      = $parts[1] ?? '';

function need_method(string $actual, string $allow): void
{
    if ($actual !== $allow) method_not_allowed($allow);
}

try {
    if ($p === '' || $head === 'version') {
        need_method($method, 'GET');
        ok([
            'version'  => APP_VERSION,
            'build'    => APP_BUILD,
            'features' => APP_FEATURES,
            'php'      => PHP_VERSION,
        ]);
    }

    if ($head === 'init') {
        if ($sub === 'status') { need_method($method, 'GET');  init_status(); }
        if ($sub === 'test')   { need_method($method, 'POST'); init_test(); }
        if ($sub === 'step')   { need_method($method, 'POST'); init_step(); }
        if ($sub === 'run')    { need_method($method, 'POST'); init_run(); }
        not_found($p, '初始化接口仅支持 status / test / step / run');
    }

    if ($head === 'meta')      { need_method($method, 'GET'); portal_meta(); }
    if ($head === 'resources') { need_method($method, 'GET'); portal_resources(); }

    if (in_array($head, ['files', 'preview', 'download'], true)) {
        need_method($method, 'GET');
        if ($id === '') not_found($p, '缺少资源 ID');
        stream_file($id, $head);
    }

    if ($head === 'admin') {
        admin_dispatch(array_slice($parts, 1), $method);
    }

    not_found($p);
} catch (PDOException $e) {
    fail('数据库错误：' . $e->getMessage(), 500, ['hint' => '请检查数据库服务与 init.html 中填写的连接信息']);
} catch (Throwable $e) {
    fail('服务器内部错误：' . $e->getMessage(), 500);
}
