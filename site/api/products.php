<?php
/* Website products added in the admin, as a script that adds them to window.PRODUCTS.
   Loaded on every page right after data.js. Never breaks the page: on any problem it adds nothing. */
header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: public, max-age=60');
$list = [];
try {
  require __DIR__ . '/_app.php';
  if (db_configured()) $list = db_website_products();
} catch (Throwable $e) { $list = []; }
echo 'window.PRODUCTS && window.PRODUCTS.push(...' . json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ");\n";
