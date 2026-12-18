<?php
/* Public photos of website products added in the admin (stored outside the website folder). */
require __DIR__ . '/_app.php';
$f = (string)($_GET['f'] ?? '');
if (!preg_match('/^[a-z0-9-]+\.(jpg|png|webp|gif)$/', $f)) { http_response_code(404); exit; }
$path = product_img_dir() . '/' . $f;
if (!is_file($path)) { http_response_code(404); exit; }
$types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
header('Content-Type: ' . $types[pathinfo($f, PATHINFO_EXTENSION)]);
header('Content-Length: ' . filesize($path));
header('Cache-Control: public, max-age=31536000, immutable');
header('X-Content-Type-Options: nosniff');
readfile($path);
