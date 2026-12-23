<?php

declare(strict_types=1);

// Router of the PHP built-in server: without it, missing files with an extension (resized images) never reach Symfony.
if (is_file($_SERVER['DOCUMENT_ROOT'].parse_url((string) $_SERVER['REQUEST_URI'], \PHP_URL_PATH))) {
    return false;
}
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $_SERVER['DOCUMENT_ROOT'].'/index.php';

return require $_SERVER['SCRIPT_FILENAME'];
