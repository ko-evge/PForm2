<?php
header('Content-Type: application/json');
$body = json_decode(file_get_contents('php://input'), true);
$rel  = trim($body['path'] ?? '', '/');
$base = '/home/evge/Desktop';
$dir  = $base . '/' . $rel;

// Security
$real = realpath($dir);
// strpos с '/' предотвращает совпадение с /home/evge/Desktop2/
if (!$real || strpos($real, $base . '/') !== 0 && $real !== $base || !is_dir($real)) {
    echo json_encode(['ok' => false, 'error' => 'Invalid directory']);
    exit;
}

$items = [];
// Parent
if ($real !== $base) {
    $items[] = ['name' => '..', 'type' => 'dir'];
}

foreach (scandir($real) as $f) {
    if ($f === '.' || $f === '..') continue;
    $full = $real . '/' . $f;
    if (is_dir($full)) {
        $items[] = ['name' => $f, 'type' => 'dir'];
    } elseif (preg_match('/\.html?$/i', $f)) {
        $items[] = ['name' => $f, 'type' => 'file'];
    }
}

// Dirs first, then files
usort($items, function($a, $b) {
    if ($a['type'] !== $b['type']) return $a['type'] === 'dir' ? -1 : 1;
    return strcasecmp($a['name'], $b['name']);
});

$relPath = str_replace($base . '/', '', $real);
echo json_encode(['ok' => true, 'path' => $relPath, 'items' => $items]);
