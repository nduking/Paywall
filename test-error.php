<?php
// Developer test script: command line only. Never reachable from the web.
if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 404 );
	exit;
}
ini_set('display_errors', 1);
ini_set('html_errors', 0);
error_reporting(E_ALL);

try {
    require_once 'test-high-traffic-metering.php';
} catch (Throwable $t) {
    header('Content-Type: text/plain');
    echo "FATAL ERROR CAUGHT:\n";
    echo $t->getMessage() . "\n";
    echo "File: " . $t->getFile() . "\n";
    echo "Line: " . $t->getLine() . "\n";
    echo "\nTrace:\n" . $t->getTraceAsString() . "\n";
}
exit;
