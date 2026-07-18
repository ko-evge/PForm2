<?php
header('Content-Type: application/json');
$body = json_decode(file_get_contents('php://input'), true);
$path = $body['path'] ?? '';
if (!$path) { echo json_encode(['ok' => false, 'error' => 'Missing path']); exit; }

$base = '/home/evge/Desktop';
$absFile = realpath($base . '/' . ltrim($path, '/'));
if (!$absFile || strpos($absFile, $base . '/') !== 0 || !is_readable($absFile)) {
    echo json_encode(['ok' => false, 'error' => 'File not found or not readable']);
    exit;
}
echo json_encode(['ok' => true, 'html' => file_get_contents($absFile), 'path' => $path]);
