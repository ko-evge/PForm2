<?php
/**
 * Рекурсивный список .html файлов в директории.
 * POST { dir: "ims2/reports" } → [{path, name}]
 */
header('Content-Type: application/json');
$body = json_decode(file_get_contents('php://input'), true);
$rel  = trim($body['dir'] ?? '', '/');
$base = '/home/evge/Desktop';
$dir  = $base . '/' . $rel;

$real = realpath($dir);
if (!$real || (strpos($real, $base . '/') !== 0 && $real !== $base) || !is_dir($real)) {
    echo json_encode(['ok' => false, 'error' => 'Invalid directory']);
    exit;
}

$files = [];
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::LEAVES_ONLY
);
foreach ($it as $f) {
    if (preg_match('/\.html?$/i', $f->getFilename())) {
        $relPath = str_replace($base . '/', '', $f->getPathname());
        $shortName = str_replace($rel . '/', '', $relPath);
        $files[] = ['path' => $relPath, 'name' => $shortName];
    }
}
usort($files, fn($a, $b) => strcasecmp($a['name'], $b['name']));
echo json_encode(['ok' => true, 'dir' => $rel, 'files' => $files]);
