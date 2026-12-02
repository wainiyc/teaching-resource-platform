<?php
declare(strict_types=1);

/** 前台公开接口：api/meta、api/resources */

function portal_meta(): void
{
    $cfg = load_config();
    if (!$cfg) {
        ok([
            'initialized' => false,
            'site'        => ['name' => '林西县第二小学教学资源平台', 'footer_links' => '', 'contact_phone' => ''],
            'total'       => 0,
            'subjects'    => [], 'grades' => [], 'categories' => [],
            'version'     => APP_VERSION,
            'hint'        => '系统尚未初始化，请先访问 init.html',
        ]);
    }
    $pdo = db($cfg);
    ok([
        'initialized' => true,
        'site'        => $cfg['site'] ?? ['name' => '林西县第二小学教学资源平台', 'footer_links' => '', 'contact_phone' => ''],
        'total'       => (int)$pdo->query('SELECT COUNT(*) FROM resources')->fetchColumn(),
        'subjects'    => $pdo->query('SELECT id, name FROM subjects ORDER BY id')->fetchAll(),
        'grades'      => $pdo->query('SELECT id, name FROM grades ORDER BY id')->fetchAll(),
        'categories'  => $pdo->query('SELECT id, name FROM categories ORDER BY id')->fetchAll(),
        'version'     => APP_VERSION,
    ]);
}

function portal_resources(): void
{
    $cfg = load_config();
    if (!$cfg) {
        ok(['initialized' => false, 'list' => [], 'total' => 0, 'pages' => 0, 'page' => 1, 'page_size' => 8]);
    }
    $pdo = db($cfg);

    $q        = trim((string)($_GET['q'] ?? ''));
    $category = trim((string)($_GET['category'] ?? ''));
    $grade    = trim((string)($_GET['grade'] ?? ''));
    $subject  = trim((string)($_GET['subject'] ?? ''));
    $page     = max(1, (int)($_GET['page'] ?? 1));
    $size     = (int)($_GET['page_size'] ?? 8);
    $size     = ($size === 4 || $size === 8) ? $size : 8; // 手机 4 / 电脑 8

    $where  = [];
    $params = [];
    if ($q !== '') {
        $where[] = '(r.name LIKE ? OR r.sharer LIKE ? OR s.name LIKE ? OR c.name LIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like);
    }
    foreach (['category' => 'r.category_id', 'grade' => 'r.grade_id', 'subject' => 'r.subject_id'] as $k => $col) {
        if (${$k} !== '') {
            $where[] = $col . ' = ?';
            $params[] = ${$k};
        }
    }
    $sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $countSql = 'SELECT COUNT(*) FROM resources r '
        . 'LEFT JOIN subjects s ON s.id = r.subject_id '
        . 'LEFT JOIN categories c ON c.id = r.category_id '
        . $sqlWhere;
    $cs = $pdo->prepare($countSql);
    $cs->execute($params);
    $total = (int)$cs->fetchColumn();
    $pages = (int)ceil($total / $size);
    if ($pages > 0 && $page > $pages) $page = $pages;
    $offset = ($page - 1) * $size;

    $sql = 'SELECT r.*, s.name AS subject_name, g.name AS grade_name, c.name AS category_name '
        . 'FROM resources r '
        . 'LEFT JOIN subjects s ON s.id = r.subject_id '
        . 'LEFT JOIN grades g ON g.id = r.grade_id '
        . 'LEFT JOIN categories c ON c.id = r.category_id '
        . $sqlWhere . ' ORDER BY r.created_at DESC, r.id DESC LIMIT ' . $size . ' OFFSET ' . $offset;
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll();

    $list = [];
    foreach ($rows as $r) {
        $ext      = (string)$r['file_ext'];
        $url      = (string)($r['external_url'] ?? '');
        $isVideo  = is_video_ext($ext) || ($url !== '' && preg_match('/\.(mp4|webm|ogv|mov|m4v)(\?|$)/i', $url));
        $ptype    = $isVideo ? 'video' : preview_type_of($ext);
        $list[] = [
            'id'          => $r['id'],
            'name'        => $r['name'],
            'sharer'      => $r['sharer'],
            'category'    => $r['category_name'] ?? '',
            'grade'       => $r['grade_name'] ?? '',
            'subject'     => $r['subject_name'] ?? '',
            'file_name'   => $r['file_name'],
            'file_ext'    => $ext,
            'file_size'   => (int)$r['file_size'],
            'file_size_text' => human_size($r['file_size']),
            'created_at'  => $r['created_at'],
            'is_video'    => $isVideo,
            'preview_type'=> $ptype,
            'can_preview' => !$isVideo && $ptype !== 'none',
            'external_url'=> $url,
        ];
    }

    ok([
        'initialized' => true,
        'list'        => $list,
        'total'       => $total,
        'page'        => $page,
        'pages'       => $pages,
        'page_size'   => $size,
    ]);
}
