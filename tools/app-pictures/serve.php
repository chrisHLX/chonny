<?php

// Serves the anonymised pages (storage/app/app-pictures/anon) to the browser that takes the pictures,
// with the icons they point at under /storage. From the repo root:
//   php -S 127.0.0.1:8377 tools/app-pictures/serve.php
// ?tab=damage opens that tab of a game card; &open=Your Hunter opens that player's row instead of yours.
$root = dirname(__DIR__, 2).'/';
$path = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if (str_contains($path, '..')) {
    http_response_code(404);
    exit;
}
$file = match (true) {
    str_starts_with($path, '/anon/') => $root.'storage/app/app-pictures'.$path,
    str_starts_with($path, '/storage/') => $root.'storage/app/public/'.substr($path, 9),
    default => $root.'public'.$path,
};
if (! is_file($file)) {
    http_response_code(404);
    exit;
}
$ext = pathinfo($file, PATHINFO_EXTENSION);
header('Content-Type: '.(['html' => 'text/html; charset=utf-8', 'css' => 'text/css', 'js' => 'text/javascript', 'svg' => 'image/svg+xml', 'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream'));
$body = file_get_contents($file);
if ($ext === 'html' && ! empty($_GET['tab'])) {
    $body = preg_replace('/onload="showTab\(\'\w+\'\)/', 'onload="showTab(\''.preg_replace('/\W/', '', $_GET['tab']).'\')', $body);
}
if ($ext === 'html' && ! empty($_GET['open'])) {
    $body .= '<script>document.querySelectorAll("tr.pl").forEach((r, i) => { const wanted = r.innerText.includes('.json_encode($_GET['open']).'); const shown = r.nextElementSibling.style.display !== "none"; if (wanted !== shown) r.click(); });</script>';
}
echo $body;
