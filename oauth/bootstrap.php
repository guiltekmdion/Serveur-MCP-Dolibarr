<?php
/** Points d’accès sans session. Les pages de consentement et de révocation passent par main.inc.php. */
use Dolibarr\McpServer\OAuth\Server;
use Dolibarr\McpServer\OAuth\Settings;

define('NOSESSION', 1);
define('NOCSRFCHECK', 1);
define('NOTOKENRENEWAL', 1);
define('NOREQUIREHTML', 1);
define('NOREQUIREMENU', 1);
define('NOREQUIREAJAX', 1);
if (!(include __DIR__.'/../../../master.inc.php') || !is_readable(__DIR__.'/../vendor/autoload.php')) {
    http_response_code(503);
    exit;
}
require_once __DIR__.'/../vendor/autoload.php';
if (!Settings::enabled()) {
    Server::error('not_found', 404);
}
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
