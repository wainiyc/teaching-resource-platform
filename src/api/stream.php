<?php
declare(strict_types=1);

/**
 * 文件流式输出：
 *  api/files/<id>     视频播放（Range，可拖动进度条）
 *  api/preview/<id>   U5 非视频预览（Range，inline，正确 Content-Type）
 *  api/download/<id>  下载（计数 +1）
 */

function stream_file(string $id, string $mode): void
{
    $cfg = load_config();
    if (!$cfg) fail('系统尚未初始化，请先访问 init.html', 409);
    $pdo = db($cfg);

    $st = $pdo->prepare('SELECT * FROM resources WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) fail('资源不存在或已删除', 404);

    $ext      = (string)$r['file_ext'];
    $origName = (string)$r['file_name'];
    $url      = (string)($r['external_url'] ?? '');
    $stored   = (string)$r['stored_name'];
    $path     = $stored !== '' ? FILES_DIR . '/' . basename($stored) : '';

    if ($mode === 'preview' && preview_type_of($ext) === 'none') {
        fail('该格式暂不支持在线预览，请下载后查看', 415, ['preview_type' => 'none']);
    }

    // 每次下载计数 +1；Range 分段请求只在首段计数，避免重复累加
    if ($mode === 'download') {
        $range = $_SERVER['HTTP_RANGE'] ?? '';
        if ($range === '' || strpos($range, 'bytes=0-') === 0) {
            $pdo->prepare('UPDATE resources SET downloads = downloads + 1 WHERE id = ?')->execute([$id]);
        }
    }

    if ($path === '' || !is_file($path)) {
        if ($url !== '') {
            header('Location: ' . $url, true, 302);
            exit;
        }
        fail('该资源没有可访问的文件（演示占位数据）', 404);
    }

    $size  = filesize($path);
    $mime  = (string)$r['mime'] ?: mime_of($origName);
    $disp  = $mode === 'download' ? 'attachment' : 'inline';
    $safe  = str_replace(['"', "\r", "\n"], '', $origName);
    $ascii = preg_replace('/[^\x20-\x7E]/', '_', $safe);

    header('Content-Type: ' . $mime);
    header('Content-Disposition: ' . $disp . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($safe));
    header('Accept-Ranges: bytes');

    $start   = 0;
    $end     = $size - 1;
    $partial = false;
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
        if ($m[1] !== '') $start = (int)$m[1];
        if ($m[2] !== '') $end = min((int)$m[2], $size - 1);
        if ($start > $end || $start >= $size) {
            header('Content-Range: bytes */' . $size);
            http_response_code(416);
            exit;
        }
        $partial = true;
    }
    $length = $end - $start + 1;
    if ($partial) {
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
    header('Content-Length: ' . $length);

    while (ob_get_level() > 0) @ob_end_clean();
    @set_time_limit(0);
    $fp = fopen($path, 'rb');
    if (!$fp) fail('文件读取失败', 500);
    fseek($fp, $start);
    $left = $length;
    while ($left > 0 && !feof($fp)) {
        $buf = fread($fp, min(1024 * 1024, $left));
        if ($buf === false || $buf === '') break;
        echo $buf;
        $left -= strlen($buf);
        @ob_flush();
        @flush();
        if (connection_aborted()) break;
    }
    fclose($fp);
    exit;
}
