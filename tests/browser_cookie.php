<?php
// For tests/browser.js on a test forum: prints the cookies that sign member <uid> in, as one
// "name=value; name=value" line.
//
//   php tests/browser_cookie.php /path/to/discuz <uid>
//
// Command line only. Never put this file where the web server can run it.
if (PHP_SAPI !== 'cli') {
	exit('Command line only');
}
// (Constants: Discuz's start-up clears global variables.)
define('THCHAT_TEST_ROOT', isset($argv[1]) ? $argv[1] : '/var/www/html');
define('THCHAT_TEST_UID', isset($argv[2]) ? intval($argv[2]) : 0);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost';
chdir(THCHAT_TEST_ROOT);
require './source/class/class_core.php';
C::app()->init();
$member = THCHAT_TEST_UID ? getuserbyuid(THCHAT_TEST_UID, 1) : null;
if (!$member) {
	fwrite(STDERR, 'No member ' . THCHAT_TEST_UID . "\n");
	exit(1);
}
// Discuz signs the auth cookie with a key made from the saltkey cookie: pick one and sign with it.
$salt = substr(md5(random_bytes(16)), 0, 8);
$_G['authkey'] = md5($_G['config']['security']['authkey'] . $salt);
$pre = $_G['config']['cookie']['cookiepre'];
echo $pre . 'saltkey=' . $salt . '; ' . $pre . 'auth=' . rawurlencode(authcode($member['password'] . "\t" . $member['uid'], 'ENCODE')), "\n";
