<?php

/*
 * Router for PHP's built-in server, for looking at the site locally (docs/tools.md, "V2"):
 *
 *     php -S 127.0.0.1:8321 -t public tools/local-router.php
 *
 * Plain `php -S -t public` answers any address with a file extension itself, so Your Games' pages
 * (/wow/coach/page/x.html) come back Not Found. Real files in public/ are served as they are;
 * everything else goes to Laravel.
 */
$public = dirname(__DIR__).'/public';
$path = urldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if ($path !== '/' && is_file($public.$path)) {
    return false;
}
chdir($public);
$_SERVER['SCRIPT_FILENAME'] = $public.'/index.php';
require $public.'/index.php';
