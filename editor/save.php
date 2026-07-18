<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

$body = json_decode(file_get_contents('php://input'), true);
$html = $body['html'] ?? '';
$path = $body['path'] ?? '';

if (!$html || !$path) {
    echo json_encode(['ok' => false, 'error' => 'Missing html or path']);
    exit;
}

$base    = '/home/evge/Desktop';
$absFile = $base . '/' . ltrim($path, '/');

// Resolve .. sequences without requiring the file to exist
$parts  = explode('/', $absFile);
$stack  = [];
foreach ($parts as $p) {
    if ($p === '' || $p === '.') continue;
    if ($p === '..') { array_pop($stack); } else { $stack[] = $p; }
}
$absFile = '/' . implode('/', $stack);

// Security: must be inside $base
if (strpos($absFile, $base . '/') !== 0) {
    echo json_encode(['ok' => false, 'error' => 'Path outside allowed directory']);
    exit;
}

// Security: only template files may be written through this endpoint.
// Without this check any reachable client could write a .php file into the
// web root and get it executed (RCE) — path traversal alone doesn't stop that.
$ext = strtolower(pathinfo($absFile, PATHINFO_EXTENSION));
if (!in_array($ext, ['html', 'txt'], true)) {
    echo json_encode(['ok' => false, 'error' => 'Only .html/.txt templates may be saved here']);
    exit;
}

$parent = dirname($absFile);
if (!is_dir($parent)) {
    mkdir($parent, 0755, true);
}

$result = file_put_contents($absFile, $html);
if ($result === false) {
    echo json_encode(['ok' => false, 'error' => 'Write failed']);
} else {
    echo json_encode(['ok' => true, 'saved' => $absFile]);
}
