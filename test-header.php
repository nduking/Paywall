<?php
// Developer test script: command line only. Never reachable from the web.
if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 404 );
	exit;
}
ob_start();
setcookie('testcookie', 'hello');
header('X-Custom-Test: yes');
header('Content-Type: text/plain');
print_r(headers_list());
ob_end_flush();
exit;
