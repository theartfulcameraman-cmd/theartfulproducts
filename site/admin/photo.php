<?php
/* Streams an order photo to the logged-in admin. Photos are stored outside the website folder. */
require __DIR__ . '/_admin.php';
if (admin_ready()) { http_response_code(404); exit; }
require_login();
$ph = order_photo((int)($_GET['id'] ?? 0));
$path = $ph ? photo_dir() . '/' . basename($ph['file']) : '';
if (!$ph || !is_file($path)) { http_response_code(404); exit('Photo not found'); }
header('Content-Type: ' . (isset(PHOTO_TYPES[$ph['mime']]) ? $ph['mime'] : 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
if (!empty($_GET['download'])) header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '', $ph['file']) . '"');
readfile($path);
