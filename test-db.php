<?php
// Developer test script: command line only. Never reachable from the web.
if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 404 );
	exit;
}
define('WP_USE_THEMES', false);
require_once __DIR__ . '/../../../wp-load.php';
$pages = get_pages();
echo "PAGES:\n";
foreach($pages as $p) {
    echo "ID: " . $p->ID . "\n";
    echo "Slug: " . $p->post_name . "\n";
    echo "Title: " . $p->post_title . "\n";
    echo "Content: " . $p->post_content . "\n";
    echo "---------------------------------\n";
}
echo "OPTIONS:\n";
echo "show_on_front: " . get_option('show_on_front') . "\n";
echo "page_on_front: " . get_option('page_on_front') . "\n";
