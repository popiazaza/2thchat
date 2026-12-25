<?php
// Tests for the chat's own online tracking (th_chat_online, class_THChatOnline.php). Needs a test
// forum with th_chat 5.0.0 installed:
//
//   php tests/online.php /path/to/discuz
//
// It uses members 4 and 5 and removes their th_chat_online rows again at the end. Exit code 0
// when every check passes.

$root = isset($argv[1]) ? $argv[1] : '/var/www/html';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost';
chdir($root);
require './source/class/class_core.php';
C::app()->init();
require_once libfile('class/THChatOnline', 'plugin/th_chat');
require_once libfile('class/THChatSchema', 'plugin/th_chat');

$failures = 0;
$passes = 0;
function check($name, $ok, $detail = '')
{
	global $failures, $passes;
	if ($ok) {
		$passes++;
		echo "ok   - $name\n";
	} else {
		$failures++;
		echo "FAIL - $name" . ($detail !== '' ? "\n       " . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) : '') . "\n";
	}
}

function row($uid)
{
	return DB::fetch_first("SELECT * FROM %t WHERE uid=%d", array('th_chat_online', $uid));
}

function listed($config)
{
	$uids = array();
	foreach (THChatOnline::get_list($config, 0, 0)['items'] as $item) {
		$uids[] = $item['uid'];
	}
	return $uids;
}

// Signs in as $uid for this process, the way Discuz does for a request.
function act_as($uid, $invisible = 0)
{
	global $_G;
	$member = getuserbyuid($uid, 1);
	$_G['uid'] = $uid;
	$_G['member'] = array('uid' => $uid, 'username' => $member['username'], 'groupid' => $member['groupid'], 'invisible' => $invisible);
}

loadcache('plugin');
$config = array('initial_messages' => 20) + (array)$_G['cache']['plugin']['th_chat'];
check('th_chat_online exists (install and upgrade make it)', THChatSchema::table_exists('th_chat_online'));
check('uninstall drops it', in_array('th_chat_online', THChatSchema::tables(), true));
DB::query("DELETE FROM %t WHERE uid IN (4,5)", array('th_chat_online'));

echo "# tracking\n";
$session_before = DB::fetch_all("SELECT * FROM %t WHERE uid=4", array('common_session'));
act_as(4);
THChatOnline::get_list($config, 4, 0);
$row = row(4);
check('asking for the list marks the member as having the chat open', $row && $row['lastactivity'] >= TIMESTAMP - 2 && $row['invisible'] == 0, $row);
check('Discuz\'s sessions are left alone', DB::fetch_all("SELECT * FROM %t WHERE uid=4", array('common_session')) == $session_before);
check('the member is listed and counted', in_array(4, listed($config)) && THChatOnline::count_online($config) == count(listed($config)));
DB::update('th_chat_online', array('lastactivity' => TIMESTAMP - 10), DB::field('uid', 4));
THChatOnline::touch(4);
check('within 30 seconds the row isn\'t rewritten', row(4)['lastactivity'] == TIMESTAMP - 10);
DB::update('th_chat_online', array('lastactivity' => TIMESTAMP - 40), DB::field('uid', 4));
THChatOnline::touch(4);
check('after 30 seconds it is', row(4)['lastactivity'] == TIMESTAMP);
check('guests aren\'t tracked', (function () use ($config) {
	$count = DB::result_first("SELECT COUNT(*) FROM %t", array('th_chat_online'));
	THChatOnline::get_list($config, 0, 0);
	return DB::result_first("SELECT COUNT(*) FROM %t", array('th_chat_online')) == $count;
})());

echo "# invisible and gone\n";
act_as(5, 1);
THChatOnline::touch(5);
check('an invisible member is recorded as invisible', row(5)['invisible'] == 1);
check('and is neither listed nor counted', !in_array(5, listed($config)) && THChatOnline::count_online($config) == count(listed($config)));
act_as(5, 0);
THChatOnline::touch(5);
check('becoming visible shows them at once', row(5)['invisible'] == 0 && in_array(5, listed($config)));
DB::update('th_chat_online', array('lastactivity' => TIMESTAMP - 1000), DB::field('uid', 5));
check('a member whose chat stopped asking drops off', !in_array(5, listed($config)) && in_array(4, listed($config)));

echo "# files replaced without running the upgrade\n";
// A fresh process, so ensure() checks again: the table is gone and the schema cache is old.
DB::query("DROP TABLE IF EXISTS %t", array('th_chat_online'));
C::t('common_syscache')->delete_syscache(THChatSchema::VERSION_CACHE);
$out = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('chdir(' . var_export($root, true) . '); $_SERVER["REMOTE_ADDR"]="127.0.0.1"; require "./source/class/class_core.php"; C::app()->init(); require_once libfile("class/THChatOnline", "plugin/th_chat"); THChatOnline::count_online(array("poll_interval" => 3000, "online_bot_uids" => "")); echo "done";'));
check('the chat makes its new table itself', trim((string)$out) === 'done' && THChatSchema::table_exists('th_chat_online'), $out);

DB::query("DELETE FROM %t WHERE uid IN (4,5)", array('th_chat_online'));
echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
