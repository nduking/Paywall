<?php
ob_start();
setcookie('testcookie', 'hello');
header('X-Custom-Test: yes');
header('Content-Type: text/plain');
print_r(headers_list());
ob_end_flush();
exit;
