<?php
declare(strict_types=1);

/**
 * 系统初始化：9 项配置（数据库 6 项 + 站点 3 项）由页面填写，不写死在后端。
 * step 接口供 init.html 的「实时滚动日志 + 步骤状态」弹窗逐步调用。
 */

const INIT_STEPS = [
    1 => '环境检测',
    2 => '连接数据库 / 创建数据库',
    3 => '创建数据表',
    4 => '写入基础数据与演示资源',
    5 => '写入系统配置',
    6 => '初始化完成',
];

function init_cfg(): array
{
    $b = body();
    return [
        'db' => [
            'host'    => trim((string)($b['db_host'] ?? '127.0.0.1')),
            'port'    => trim((string)($b['db_port'] ?? '3306')),
            'name'    => trim((string)($b['db_name'] ?? '')),
            'charset' => trim((string)($b['db_charset'] ?? 'utf8mb4')),
            'user'    => trim((string)($b['db_user'] ?? '')),
            'pass'    => (string)($b['db_pass'] ?? ''),
        ],
        'site' => [
            'name'          => trim((string)($b['site_name'] ?? '')) ?: '林西县第二小学教学资源平台',
            'footer_links'  => (string)($b['footer_links'] ?? ''),
            'contact_phone' => trim((string)($b['contact_phone'] ?? '')),
        ],
    ];
}

function init_validate(array $cfg): void
{
    $d = $cfg['db'];
    foreach (['host' => '数据库主机', 'port' => '端口', 'name' => '库名', 'user' => '用户名'] as $k => $label) {
        if ($d[$k] === '') fail($label . '不能为空');
    }
    if (!preg_match('/^[A-Za-z0-9_.-]+$/', $d['host'])) fail('数据库主机格式不正确');
    if (!ctype_digit($d['port']) || (int)$d['port'] < 1 || (int)$d['port'] > 65535) fail('端口必须是 1~65535 的数字');
    if (!preg_match('/^[A-Za-z0-9_]+$/', $d['name'])) fail('库名只能包含字母、数字和下划线');
    if (!in_array($d['charset'], ['utf8mb4', 'utf8'], true)) fail('字符集只支持 utf8mb4 或 utf8');
}

function db_error_hint(PDOException $e): string
{
    $m = $e->getMessage();
    if (stripos($m, 'could not find driver') !== false) return 'PHP 缺少 pdo_mysql 扩展，请在宝塔中安装';
    if (stripos($m, 'Access denied') !== false) return '数据库账号或密码错误';
    if (stripos($m, 'Unknown database') !== false) return '目标数据库不存在';
    if (stripos($m, 'Connection refused') !== false || stripos($m, 'No connection could be made') !== false) {
        return '数据库主机或端口不可达（服务未启动 / 端口被防火墙拦截）';
    }
    if (stripos($m, 'Unknown charset') !== false) return '该字符集不被 MySQL 支持';
    if (stripos($m, 'timed out') !== false) return '连接超时，请检查主机地址与网络';
    if (stripos($m, 'getaddrinfo') !== false || stripos($m, 'Name or service not known') !== false) {
        return '数据库主机名无法解析';
    }
    return $m;
}

function init_status(): void
{
    $cfg = load_config();
    $initialized = false;
    if ($cfg) {
        try {
            $pdo = db($cfg);
            $initialized = setting($pdo, 'initialized', '0') === '1';
        } catch (Throwable $e) {
            $initialized = false;
        }
    }
    ok([
        'initialized'   => $initialized,
        'config_exists' => is_file(CONFIG_FILE),
        'php_version'   => PHP_VERSION,
        'extensions'    => [
            'pdo_mysql' => extension_loaded('pdo_mysql'),
            'fileinfo'  => extension_loaded('fileinfo'),
            'json'      => extension_loaded('json'),
            'mbstring'  => extension_loaded('mbstring'),
        ],
        'writable'      => is_writable(BASE_DIR),
        'upload_limits' => [
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size'       => ini_get('post_max_size'),
            'max_execution_time'  => ini_get('max_execution_time'),
        ],
        'site' => $cfg['site'] ?? [
            'name'          => '林西县第二小学教学资源平台',
            'footer_links'  => '',
            'contact_phone' => '',
        ],
        'steps'      => INIT_STEPS,
        'table_list' => [
            ['name' => 'subjects',   'desc' => '学科'],
            ['name' => 'grades',     'desc' => '年级'],
            ['name' => 'categories', 'desc' => '资源分类（内容类型）'],
            ['name' => 'resources',  'desc' => '资源主表'],
            ['name' => 'settings',   'desc' => '系统设置'],
        ],
    ]);
}

/** U3：测试数据库连接，结果由前端以弹窗呈现；不写配置、不建库建表 */
function init_test(): void
{
    $cfg = init_cfg();
    init_validate($cfg);
    $t0 = microtime(true);
    try {
        // 宝塔单库权限账号优先直连目标库，失败再退到服务器级连接判断原因
        $pdo = null;
        $exists = true;
        $directOk = true;
        try {
            $pdo = pdo_from($cfg, true);
        } catch (PDOException $e1) {
            $directOk = false;
            $srv = pdo_from($cfg, false);
            $st  = $srv->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
            $st->execute([$cfg['db']['name']]);
            $exists = (bool)$st->fetchColumn();
            $pdo = $srv;
        }
        $ver = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
        $elapsed = round((microtime(true) - $t0) * 1000, 1);
        ok([
            'connected'       => $directOk || !$exists,
            'server_version'  => $ver,
            'database'        => $cfg['db']['name'],
            'charset'         => $cfg['db']['charset'],
            'database_exists' => $exists,
            'elapsed_ms'      => $elapsed,
            'message'         => $directOk
                ? '数据库连接成功，目标库已存在，可以直接开始初始化'
                : ($exists
                    ? '服务器连接成功，但当前账号无法直连目标库，请检查该账号对目标库的权限'
                    : '数据库连接成功；目标库尚不存在，开始初始化时将自动创建'),
        ]);
    } catch (PDOException $e) {
        json_out([
            'ok'        => false,
            'connected' => false,
            'error'     => db_error_hint($e),
            'detail'    => $e->getMessage(),
            'message'   => '数据库连接失败：' . db_error_hint($e),
        ], 200);
    }
}

function init_step(): void
{
    $b = body();
    $n = (int)($b['step'] ?? 0);
    if ($n < 1 || $n > 6) fail('步骤编号无效');
    $cfg = init_cfg();
    init_validate($cfg);
    $r = run_step($n, $cfg);
    json_out(array_merge(['ok' => $r['ok']], $r), 200);
}

/** 兼容原接口清单的 api/init/run：一次执行全部步骤，返回分步结果 */
function init_run(): void
{
    $cfg = init_cfg();
    init_validate($cfg);
    $steps = [];
    for ($n = 1; $n <= 6; $n++) {
        $r = run_step($n, $cfg);
        $steps[] = $r;
        if (!$r['ok']) break;
    }
    json_out(['ok' => true, 'steps' => $steps, 'finished' => count($steps) === 6 && $steps[5]['ok']], 200);
}

function run_step(int $n, array $cfg): array
{
    $title = INIT_STEPS[$n];
    $lines = [];
    try {
        switch ($n) {
            case 1:
                $lines[] = 'PHP 版本：' . PHP_VERSION . (PHP_VERSION_ID >= 80000 ? '（满足 PHP 8.x 要求）' : '（建议 PHP 8.x）');
                foreach (['pdo_mysql' => 'PDO MySQL 驱动', 'fileinfo' => 'fileinfo 文件类型检测', 'json' => 'JSON', 'mbstring' => 'mbstring 多字节'] as $ext => $label) {
                    $on = extension_loaded($ext);
                    $lines[] = ($on ? '[通过] ' : '[警告] ') . $label . '：' . ($on ? '已启用' : '未启用');
                    if (!$on && $ext === 'pdo_mysql') {
                        throw new RuntimeException('缺少 pdo_mysql 扩展，无法连接 MySQL，请在宝塔的 PHP 设置中安装后重试');
                    }
                }
                ensure_dirs();
                $lines[] = '[通过] 存储目录可写：storage / files / chunks';
                $lines[] = '当前 PHP 上传限制：upload_max_filesize=' . ini_get('upload_max_filesize')
                    . '，post_max_size=' . ini_get('post_max_size')
                    . '，max_execution_time=' . ini_get('max_execution_time');
                $lines[] = '提示：10G 上传采用 4MB 分片，不受单次 upload_max_filesize 限制；宝塔部署时仍建议按部署说明调大以上参数。';
                $lines[] = '[通过] 清理 12 小时前的分片残留：' . clean_stale_chunks() . ' 个';
                break;

            case 2:
                $lines[] = '尝试直连目标库 ' . $cfg['db']['name'] . '（宝塔单库权限账号优先直连）…';
                try {
                    $pdo = pdo_from($cfg, true);
                    $lines[] = '[通过] 直连目标库成功，无需执行 CREATE DATABASE';
                } catch (PDOException $e) {
                    $lines[] = '直连失败：' . db_error_hint($e);
                    $lines[] = '尝试连接 MySQL 服务器并创建数据库…';
                    $srv = pdo_from($cfg, false);
                    $db  = $cfg['db']['name'];
                    $cs  = $cfg['db']['charset'];
                    $srv->exec("CREATE DATABASE IF NOT EXISTS `{$db}` CHARACTER SET {$cs} COLLATE {$cs}_unicode_ci");
                    $lines[] = '[通过] 已创建数据库 ' . $db . '（' . $cs . '）';
                    $pdo = pdo_from($cfg, true);
                }
                $lines[] = 'MySQL 服务器版本：' . (string)$pdo->query('SELECT VERSION()')->fetchColumn();
                break;

            case 3:
                $pdo = pdo_from($cfg, true);
                $tables = [
                    'subjects'   => 'CREATE TABLE IF NOT EXISTS subjects (id VARCHAR(64) NOT NULL PRIMARY KEY, name VARCHAR(100) NOT NULL, created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                    'grades'     => 'CREATE TABLE IF NOT EXISTS grades (id VARCHAR(64) NOT NULL PRIMARY KEY, name VARCHAR(100) NOT NULL, created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                    'categories' => 'CREATE TABLE IF NOT EXISTS categories (id VARCHAR(64) NOT NULL PRIMARY KEY, name VARCHAR(100) NOT NULL, created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                    'resources'  => 'CREATE TABLE IF NOT EXISTS resources ('
                        . 'id VARCHAR(64) NOT NULL PRIMARY KEY,'
                        . 'name VARCHAR(255) NOT NULL,'
                        . 'sharer VARCHAR(100) NOT NULL DEFAULT \'\','
                        . 'category_id VARCHAR(64) NOT NULL DEFAULT \'\','
                        . 'grade_id VARCHAR(64) NOT NULL DEFAULT \'\','
                        . 'subject_id VARCHAR(64) NOT NULL DEFAULT \'\','
                        . 'file_name VARCHAR(255) NOT NULL DEFAULT \'\','
                        . 'stored_name VARCHAR(255) NOT NULL DEFAULT \'\','
                        . 'file_ext VARCHAR(20) NOT NULL DEFAULT \'\','
                        . 'file_size BIGINT NOT NULL DEFAULT 0,'
                        . 'mime VARCHAR(120) NOT NULL DEFAULT \'\','
                        . 'quick_hash VARCHAR(64) NOT NULL DEFAULT \'\','
                        . 'content_hash VARCHAR(64) NOT NULL DEFAULT \'\','
                        . 'external_url VARCHAR(500) DEFAULT NULL,'
                        . 'downloads INT NOT NULL DEFAULT 0,'
                        . 'created_at DATETIME NOT NULL,'
                        . 'INDEX idx_category (category_id),'
                        . 'INDEX idx_hash (content_hash),'
                        . 'INDEX idx_quick (quick_hash, file_size)'
                        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                    'settings'   => 'CREATE TABLE IF NOT EXISTS settings (k VARCHAR(64) NOT NULL PRIMARY KEY, v TEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                ];
                foreach ($tables as $name => $sql) {
                    $pdo->exec($sql);
                    $lines[] = '[通过] 数据表 ' . $name . ' 已就绪（CREATE TABLE IF NOT EXISTS，重复执行安全）';
                }
                break;

            case 4:
                $pdo = pdo_from($cfg, true);
                ensure_dirs();
                $cnt = (int)$pdo->query('SELECT COUNT(*) FROM resources')->fetchColumn();
                if ($cnt > 0) {
                    $lines[] = '[跳过] 已存在 ' . $cnt . ' 条资源，保持原数据不变（幂等）';
                    break;
                }
                $subjects   = ['语文', '数学', '英语', '科学', '道德与法治', '音乐', '美术', '体育'];
                $grades     = ['一年级', '二年级', '三年级', '四年级', '五年级', '六年级'];
                $categories = ['课件', '教案', '试卷', '素材', '微课'];
                $ins = $pdo->prepare('INSERT IGNORE INTO subjects (id, name, created_at) VALUES (?, ?, ?)');
                foreach ($subjects as $i => $v)   $ins->execute(['sub_' . ($i + 1), $v, now()]);
                foreach ($grades as $i => $v)     $pdo->prepare('INSERT IGNORE INTO grades (id, name, created_at) VALUES (?, ?, ?)')->execute(['gra_' . ($i + 1), $v, now()]);
                foreach ($categories as $i => $v) $pdo->prepare('INSERT IGNORE INTO categories (id, name, created_at) VALUES (?, ?, ?)')->execute(['cat_' . ($i + 1), $v, now()]);
                $lines[] = '[通过] 基础字典：学科 ' . count($subjects) . ' 条、年级 ' . count($grades) . ' 条、分类 ' . count($categories) . ' 条';

                $types = ['pdf', 'svg', 'txt', 'md', 'csv', 'docx'];
                $videoA = 'https://interactive-examples.mdn.mozilla.net/media/cc0-videos/flower.mp4';
                $videoB = 'https://interactive-examples.mdn.mozilla.net/media/cc0-videos/flower.webm';
                $rins = $pdo->prepare('INSERT INTO resources '
                    . '(id, name, sharer, category_id, grade_id, subject_id, file_name, stored_name, file_ext, file_size, mime, quick_hash, content_hash, external_url, downloads, created_at) '
                    . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,?)');
                for ($i = 1; $i <= 30; $i++) {
                    $isVideo = $i <= 8;
                    $cat  = $isVideo ? 'cat_5' : 'cat_' . (($i - 9) % 4 + 1);
                    $gra  = 'gra_' . (($i - 1) % 6 + 1);
                    $subj = 'sub_' . (($i - 1) % 8 + 1);
                    $name = ($isVideo ? '微课视频' : $categories[($i - 9) % 4]) . ' · ' . $subjects[($i - 1) % 8] . $grades[($i - 1) % 6] . ' 演示 ' . str_pad((string)$i, 2, '0', STR_PAD_LEFT);
                    if ($isVideo) {
                        $ext = $i % 2 === 0 ? 'webm' : 'mp4';
                        $fileName = $name . '.' . $ext;
                        $rins->execute([
                            'demo_' . $i, $name, '演示教师', $cat, $gra, $subj,
                            $fileName, '', $ext, 0, mime_of($fileName),
                            'demo-quick-' . $i, 'demo-video-' . $i,
                            $i % 2 === 0 ? $videoB : $videoA, now(),
                        ]);
                    } else {
                        $ext = $types[($i - 9) % count($types)];
                        $content = demo_content($ext, $name);
                        $stored  = new_id() . '.' . $ext;
                        file_put_contents(FILES_DIR . '/' . $stored, $content);
                        $fileName = $name . '.' . $ext;
                        $rins->execute([
                            'demo_' . $i, $name, '演示教师', $cat, $gra, $subj,
                            $fileName, $stored, $ext, strlen($content), mime_of($fileName),
                            'demo-quick-' . $i, hash('sha256', $content . $stored),
                            null, now(),
                        ]);
                    }
                }
                $lines[] = '[通过] 已写入 30 条演示资源（含 8 条视频，视频为 MDN 外链示例）';
                $lines[] = '演示文件覆盖 PDF / SVG 图片 / 文本 / Markdown / CSV / Office 占位，可直接体验非视频预览与「暂不支持预览」提示';
                break;

            case 5:
                $pdo = pdo_from($cfg, true);
                set_setting($pdo, 'admin_password_hash', password_hash('admin123', PASSWORD_DEFAULT));
                set_setting($pdo, 'initialized', '1');
                set_setting($pdo, 'init_version', APP_VERSION);
                set_setting($pdo, 'init_at', now());
                $lines[] = '[通过] settings 表写入：后台初始密码 admin123（可在后台修改）、初始化标记、版本与时间';
                $config = [
                    'db'             => $cfg['db'],
                    'site'           => $cfg['site'],
                    'secret_key'     => bin2hex(random_bytes(32)),
                    'initialized_at' => now(),
                    'version'        => APP_VERSION,
                ];
                save_config($config);
                $lines[] = '[通过] config.json 已写入（权限 600，含随机 secret_key），连接信息不写死在后端代码里';
                break;

            case 6:
                $lines[] = '[通过] 全部步骤执行完毕，系统已就绪';
                $lines[] = '后台初始密码：admin123，登录后请立即修改';
                break;
        }
        return [
            'ok'    => true,
            'step'  => $n,
            'title' => $title,
            'lines' => $lines,
            'entries' => $n === 6 ? [
                ['label' => '前往前台资源展示', 'url' => 'index.html'],
                ['label' => '前往管理后台',     'url' => 'admin.html'],
            ] : [],
        ];
    } catch (Throwable $e) {
        $hint = $e instanceof PDOException ? db_error_hint($e) : $e->getMessage();
        $lines[] = '[失败] ' . $hint;
        return [
            'ok'    => false,
            'step'  => $n,
            'title' => $title,
            'lines' => $lines,
            'error' => $hint,
            'entries' => [],
        ];
    }
}

function demo_content(string $ext, string $name): string
{
    if ($ext === 'pdf') return tiny_pdf($name);
    if ($ext === 'svg') {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="640" height="360" viewBox="0 0 640 360">'
            . '<rect width="640" height="360" fill="#e8f2ff"/>'
            . '<rect x="40" y="40" width="560" height="280" rx="18" fill="#3b7ddd"/>'
            . '<text x="320" y="170" font-size="30" fill="#ffffff" text-anchor="middle" font-family="sans-serif">教学资源平台</text>'
            . '<text x="320" y="220" font-size="18" fill="#dce9ff" text-anchor="middle" font-family="sans-serif">演示图片资源 · SVG</text>'
            . '</svg>';
    }
    if ($ext === 'md')  return "# {$name}\n\n这是平台初始化时生成的演示资源，用于体验非视频类文件在线预览。\n\n- 可在后台删除后上传真实文件\n- 预览不会计入下载次数\n";
    if ($ext === 'csv') return "字段,内容\n资源名称,{$name}\n所属平台,林西县第二小学教学资源平台\n";
    if ($ext === 'docx') return "[演示占位文件] {$name}\n\n此格式暂不支持在线预览，请下载后查看。\n真实上传的 Word 文件同样只提供下载。";
    return "{$name}\n\n林西县第二小学教学资源平台 · 演示资源\n用于体验非视频类文件在线预览与下载计数。\n";
}

function tiny_pdf(string $title): string
{
    $text = preg_replace('/[^\x20-\x7E]/', '', $title);
    $text = substr(str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], (string)$text), 0, 60);
    $content = "BT /F1 18 Tf 50 760 Td ({$text}) Tj ET";
    $objs = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
        '<< /Length ' . strlen($content) . " >>\nstream\n{$content}\nendstream",
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    ];
    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objs as $i => $o) {
        $offsets[] = strlen($pdf);
        $pdf .= ($i + 1) . " 0 obj\n{$o}\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
    foreach ($offsets as $off) $pdf .= sprintf("%010d 00000 n \n", $off);
    $pdf .= 'trailer' . "\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    return $pdf;
}
