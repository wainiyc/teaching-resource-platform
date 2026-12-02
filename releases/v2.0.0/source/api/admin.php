<?php
declare(strict_types=1);

/** 管理后台接口：登录鉴权、字典 CRUD、资源分片上传与管理、改密码 */

function admin_dispatch(array $p, string $m): void
{
    $head = $p[0] ?? '';
    $sub  = $p[1] ?? '';
    $tail = $p[2] ?? '';

    if ($head === 'session' && $m === 'GET') {
        ok(['logged_in' => is_logged_in()]);
    }
    if ($head === 'login' && $m === 'POST')  { admin_login(); }
    if ($head === 'logout' && $m === 'POST') {
        session_on();
        $_SESSION = [];
        @session_destroy();
        ok(['message' => '已退出登录']);
    }

    $dict = ['subjects' => 'subject_id', 'grades' => 'grade_id', 'categories' => 'category_id'];
    if (isset($dict[$head])) {
        if ($sub === '') {
            if ($m === 'GET')  { require_login(); dict_list($head); }
            if ($m === 'POST') { require_login(); dict_add($head); }
            method_not_allowed('GET / POST');
        }
        if ($tail === '') {
            if ($m === 'PUT')    { require_login(); dict_rename($head, $sub); }
            if ($m === 'DELETE') { require_login(); dict_delete($head, $dict[$head], $sub); }
            method_not_allowed('PUT / DELETE');
        }
    }

    if ($head === 'meta' && $m === 'GET') { admin_meta(); }
    if ($head === 'resources') {
        if ($sub === '') {
            if ($m === 'GET') { require_login(); admin_resources(); }
            method_not_allowed('GET');
        }
        if ($tail === '') {
            if ($m === 'PUT')    { require_login(); admin_resource_update($sub); }
            if ($m === 'DELETE') { require_login(); admin_resource_delete($sub); }
            method_not_allowed('PUT / DELETE');
        }
    }
    if ($head === 'upload') {
        require_login();
        if ($sub === 'check' && $m === 'POST')    upload_check();
        if ($sub === 'chunk' && $m === 'POST')    upload_chunk();
        if ($sub === 'complete' && $m === 'POST') upload_complete();
        if (in_array($sub, ['check', 'chunk', 'complete'], true)) method_not_allowed('POST');
    }
    if ($head === 'password' && $m === 'POST') { require_login(); admin_password(); }

    not_found('admin/' . implode('/', $p), '后台接口地址不存在，请检查路径与请求方法');
}

function admin_login(): void
{
    $cfg = load_config();
    if (!$cfg) fail('系统尚未初始化，请先访问 init.html', 409);
    $pdo  = db($cfg);
    $hash = (string)setting($pdo, 'admin_password_hash', '');
    if ($hash === '') $hash = password_hash('admin123', PASSWORD_DEFAULT);
    $pw = (string)(body()['password'] ?? '');
    if (!password_verify($pw, $hash)) fail('密码错误', 401);
    session_on();
    $_SESSION['admin']    = true;
    $_SESSION['login_at'] = time();
    ok(['message' => '登录成功']);
}

function admin_meta(): void
{
    require_login();
    $pdo = db();
    ok([
        'subjects'   => $pdo->query('SELECT id, name FROM subjects ORDER BY id')->fetchAll(),
        'grades'     => $pdo->query('SELECT id, name FROM grades ORDER BY id')->fetchAll(),
        'categories' => $pdo->query('SELECT id, name FROM categories ORDER BY id')->fetchAll(),
        'max_file_size' => MAX_FILE_SIZE,
        'chunk_size'    => CHUNK_SIZE,
        'version'       => APP_VERSION,
    ]);
}

function dict_list(string $table): void
{
    $pdo = db();
    $col = ['subjects' => 'subject_id', 'grades' => 'grade_id', 'categories' => 'category_id'][$table];
    $sql = "SELECT d.id, d.name, (SELECT COUNT(*) FROM resources r WHERE r.{$col} = d.id) AS cnt FROM {$table} d ORDER BY d.id";
    ok(['list' => $pdo->query($sql)->fetchAll()]);
}

function dict_add(string $table): void
{
    $name = trim((string)(body()['name'] ?? ''));
    if ($name === '') fail('名称不能为空');
    $pdo = db();
    $st  = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE name = ?");
    $st->execute([$name]);
    if ((int)$st->fetchColumn() > 0) fail('该名称已存在');
    $id = new_id();
    $pdo->prepare("INSERT INTO {$table} (id, name, created_at) VALUES (?, ?, ?)")->execute([$id, $name, now()]);
    ok(['id' => $id, 'message' => '已添加']);
}

function dict_rename(string $table, string $id): void
{
    $name = trim((string)(body()['name'] ?? ''));
    if ($name === '') fail('名称不能为空');
    $pdo = db();
    $st  = $pdo->prepare("UPDATE {$table} SET name = ? WHERE id = ?");
    $st->execute([$name, $id]);
    if ($st->rowCount() === 0) fail('未找到该条目', 404);
    // 资源表只存字典 ID，列表 JOIN 取名称，改名后自动显示新名称
    ok(['message' => '已修改，关联资源自动显示新名称']);
}

function dict_delete(string $table, string $col, string $id): void
{
    $pdo = db();
    $st  = $pdo->prepare("SELECT COUNT(*) FROM resources WHERE {$col} = ?");
    $st->execute([$id]);
    if ((int)$st->fetchColumn() > 0) fail('该条目下仍存在资源，禁止删除', 409);
    $pdo->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$id]);
    ok(['message' => '已删除']);
}

function admin_resources(): void
{
    $pdo = db();
    $q        = trim((string)($_GET['q'] ?? ''));
    $category = trim((string)($_GET['category'] ?? ''));
    $page     = max(1, (int)($_GET['page'] ?? 1));
    $size     = 10; // 后台固定每页 10 条，不区分断点

    $where = []; $params = [];
    if ($q !== '') {
        $where[] = '(r.name LIKE ? OR r.sharer LIKE ? OR s.name LIKE ? OR c.name LIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like);
    }
    if ($category !== '') { $where[] = 'r.category_id = ?'; $params[] = $category; }
    $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $cs = $pdo->prepare('SELECT COUNT(*) FROM resources r '
        . 'LEFT JOIN subjects s ON s.id = r.subject_id '
        . 'LEFT JOIN categories c ON c.id = r.category_id ' . $w);
    $cs->execute($params);
    $total = (int)$cs->fetchColumn();
    $pages = (int)ceil($total / $size);
    if ($pages > 0 && $page > $pages) $page = $pages;

    $st = $pdo->prepare('SELECT r.*, s.name AS subject_name, g.name AS grade_name, c.name AS category_name '
        . 'FROM resources r '
        . 'LEFT JOIN subjects s ON s.id = r.subject_id '
        . 'LEFT JOIN grades g ON g.id = r.grade_id '
        . 'LEFT JOIN categories c ON c.id = r.category_id '
        . $w . ' ORDER BY r.created_at DESC, r.id DESC LIMIT 10 OFFSET ' . (($page - 1) * $size));
    $st->execute($params);
    $list = [];
    foreach ($st->fetchAll() as $r) {
        $r['file_size_text'] = human_size($r['file_size']);
        $list[] = $r;
    }
    ok(['list' => $list, 'total' => $total, 'page' => $page, 'pages' => $pages, 'page_size' => $size]);
}

function admin_resource_update(string $id): void
{
    $b = body();
    $pdo = db();
    $fields = []; $params = [];
    foreach (['name' => 'name', 'sharer' => 'sharer', 'category_id' => 'category_id', 'grade_id' => 'grade_id', 'subject_id' => 'subject_id'] as $k => $col) {
        if (array_key_exists($k, $b)) { $fields[] = $col . ' = ?'; $params[] = trim((string)$b[$k]); }
    }
    if (!$fields) fail('没有可修改的字段');
    if (isset($b['name']) && trim((string)$b['name']) === '') fail('资源名称不能为空');
    // 只允许改文字信息，不替换已上传的文件本身
    $params[] = $id;
    $st = $pdo->prepare('UPDATE resources SET ' . implode(', ', $fields) . ' WHERE id = ?');
    $st->execute($params);
    if ($st->rowCount() === 0) fail('未找到该资源', 404);
    ok(['message' => '已修改（文件本身不变）']);
}

function admin_resource_delete(string $id): void
{
    $pdo = db();
    $st  = $pdo->prepare('SELECT stored_name FROM resources WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) fail('未找到该资源', 404);
    $pdo->prepare('DELETE FROM resources WHERE id = ?')->execute([$id]);
    if ($row['stored_name'] !== '') {
        $f = FILES_DIR . '/' . basename((string)$row['stored_name']);
        if (is_file($f)) @unlink($f);
    }
    ok(['message' => '已删除']);
}

/** 选中文件后立即判重：前端 FNV-1a 首尾 4MB 快速指纹 + 大小 */
function upload_check(): void
{
    $b    = body();
    $qh   = (string)($b['quick_hash'] ?? '');
    $size = (int)($b['size'] ?? 0);
    if ($qh === '') fail('缺少文件指纹');
    $pdo = db();
    $st  = $pdo->prepare('SELECT id, name FROM resources WHERE quick_hash = ? AND file_size = ? LIMIT 1');
    $st->execute([$qh, $size]);
    $hit = $st->fetch();
    ok([
        'exists'  => (bool)$hit,
        'name'    => $hit['name'] ?? '',
        'message' => $hit ? '该文件已存在，不允许重复上传' : '校验通过，可以上传',
    ]);
}

/** 4MB 分片上传：单片失败由前端自动重试 2 次；upload_id 正则校验防目录穿越 */
function upload_chunk(): void
{
    ensure_dirs();
    clean_stale_chunks();
    $uid   = (string)($_POST['upload_id'] ?? '');
    $index = (int)($_POST['index'] ?? -1);
    $total = (int)($_POST['total'] ?? 0);
    if (!valid_upload_id($uid)) fail('upload_id 非法');
    if ($index < 0 || $total < 1 || $index >= $total) fail('分片序号或总数不正确');
    if (!isset($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
        fail('分片上传失败（错误码 ' . (int)($_FILES['chunk']['error'] ?? -1) . '）', 400);
    }
    $dir = CHUNKS_DIR . '/' . $uid;
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) fail('分片目录不可写');
    $dest = $dir . '/' . $index . '.part';
    if (!move_uploaded_file($_FILES['chunk']['tmp_name'], $dest)) fail('分片保存失败');
    ok(['index' => $index, 'received' => true]);
}

/** 全部分片完成后流式合并，同步计算 SHA-256 完整哈希并精确判重 */
function upload_complete(): void
{
    ensure_dirs();
    $b     = body();
    $uid   = (string)($b['upload_id'] ?? '');
    $total = (int)($b['total'] ?? 0);
    $size  = (int)($b['size'] ?? 0);
    $orig  = (string)($b['file_name'] ?? '');
    $name  = trim((string)($b['name'] ?? ''));
    if (!valid_upload_id($uid)) fail('upload_id 非法');
    if ($total < 1) fail('缺少分片总数');
    if ($size > MAX_FILE_SIZE) fail('单个文件超过 10G 上限，不允许上传');
    foreach (['name' => '资源名称', 'sharer' => '分享人', 'category_id' => '资源分类', 'grade_id' => '年级', 'subject_id' => '学科'] as $k => $label) {
        if (trim((string)($b[$k] ?? '')) === '') fail($label . '不能为空');
    }
    $pdo = db();
    $dir = CHUNKS_DIR . '/' . $uid;
    for ($i = 0; $i < $total; $i++) {
        if (!is_file($dir . '/' . $i . '.part')) fail('缺少第 ' . ($i + 1) . ' 片，请重试上传');
    }
    $ext    = ext_of($orig);
    $stored = new_id() . ($ext === '' ? '' : '.' . $ext);
    $dest   = FILES_DIR . '/' . $stored;
    $out    = fopen($dest, 'wb');
    if (!$out) fail('目标文件不可写');
    $ctx = hash_init('sha256');
    for ($i = 0; $i < $total; $i++) {
        $in = fopen($dir . '/' . $i . '.part', 'rb');
        while (!feof($in)) {
            $buf = fread($in, 1024 * 1024);
            if ($buf === false || $buf === '') break;
            fwrite($out, $buf);
            hash_update($ctx, $buf);
        }
        fclose($in);
    }
    fclose($out);
    $hash     = hash_final($ctx);
    $realSize = filesize($dest);

    $st = $pdo->prepare('SELECT id, name FROM resources WHERE content_hash = ? LIMIT 1');
    $st->execute([$hash]);
    $hit = $st->fetch();
    if ($hit) {
        @unlink($dest);
        admin_clean_chunks($dir);
        ok(['exists' => true, 'name' => $hit['name'], 'message' => '文件内容已存在（SHA-256 判重），不允许重复上传']);
    }

    $id = new_id();
    $ins = $pdo->prepare('INSERT INTO resources '
        . '(id, name, sharer, category_id, grade_id, subject_id, file_name, stored_name, file_ext, file_size, mime, quick_hash, content_hash, external_url, downloads, created_at) '
        . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NULL,0,?)');
    $ins->execute([
        $id, $name, trim((string)$b['sharer']), trim((string)$b['category_id']),
        trim((string)$b['grade_id']), trim((string)$b['subject_id']),
        $orig, $stored, $ext, $realSize, mime_of($orig),
        (string)($b['quick_hash'] ?? ''), $hash, now(),
    ]);
    admin_clean_chunks($dir);
    ok(['exists' => false, 'id' => $id, 'message' => '上传完成，已写入资源库']);
}

function admin_clean_chunks(string $dir): void
{
    foreach (glob($dir . '/*.part') ?: [] as $f) @unlink($f);
    @rmdir($dir);
}

function admin_password(): void
{
    $b   = body();
    $old = (string)($b['old'] ?? '');
    $new = (string)($b['new'] ?? '');
    if (strlen($new) < 6) fail('新密码至少 6 位');
    $pdo  = db();
    $hash = (string)setting($pdo, 'admin_password_hash', '');
    if ($hash === '') $hash = password_hash('admin123', PASSWORD_DEFAULT);
    if (!password_verify($old, $hash)) fail('原密码错误', 401);
    set_setting($pdo, 'admin_password_hash', password_hash($new, PASSWORD_DEFAULT));
    ok(['message' => '密码已修改']);
}
