<?php
// Tests for the th_chat_newmember add-on, through Discuz's own hook dispatch (hookscript()), the
// way member.php?mod=register's showmessage() calls it. Needs a test forum with th_chat 5.0.0 and
// th_chat_newmember installed and enabled, and a member uid 3:
//
//   php tests/newmember.php /path/to/discuz
//
// It posts test notices into the chat. Exit code 0 when every check passes.

$root = isset($argv[1]) ? $argv[1] : '/var/www/html';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost';
chdir($root);
require './source/class/class_core.php';
C::app()->init();
require_once libfile('class/THChat', 'plugin/th_chat');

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

function last_id()
{
	return intval(DB::result_first("SELECT MAX(id) FROM %t", array('th_chat_message')));
}

// The end of a registration: the new member is logged in, showmessage() runs the hooks.
function register_message($message)
{
	hookscript('register', 'member', 'messagefuncs', array('param' => array($message, 'index.php', array())));
}

check('the add-on is enabled', in_array('th_chat_newmember', (array)$_G['setting']['plugins']['available'], true));
check('Discuz registered the register message hook', !empty($_G['setting']['hookscript']['member']['register']['messagefuncs']), isset($_G['setting']['hookscript']['member']) ? $_G['setting']['hookscript']['member'] : 'none');

$_G['uid'] = 3;
$_G['clientip'] = '127.0.0.9';
$before = last_id();
register_message('register_email_verify');
register_message('register_manual_verify');
check('no notice while the registration waits for a check', last_id() == $before);

register_message('register_succeed');
$row = DB::fetch_first("SELECT * FROM %t WHERE id=%d", array('th_chat_message', last_id()));
check('a notice is posted when someone joins', last_id() > $before && $row['uid'] == 3 && $row['type'] == 'bot' && $row['source'] === 'newmember' && $row['to_uid'] == 0, $row);
check('with the default text', strpos($row['html'], lang('plugin/th_chat_newmember', 'default_message')) !== false || strpos($row['html'], dhtmlspecialchars(lang('plugin/th_chat_newmember', 'default_message'))) !== false, $row['html']);
check('and the member\'s IP', $row['ip'] === '127.0.0.9', $row['ip']);

$after = last_id();
register_message('register_succeed_location');
check('only one notice per registration', last_id() == $after);

// The admin's own message, with the member's details filled in.
$_G['cache']['plugin']['th_chat_newmember']['message'] = "Welcome {username} (#{uid}) to {forum}: [url={profile_url}]profile[/url]";
$posted = new ReflectionProperty('plugin_th_chat_newmember_member', 'posted');
$posted->setValue(null, false);
register_message('register_succeed');
$own = DB::fetch_first("SELECT * FROM %t WHERE id=%d", array('th_chat_message', last_id()));
$site = rtrim(!empty($_G['setting']['discuzurl']) ? $_G['setting']['discuzurl'] : $_G['siteurl'], '/') . '/';
check('{username}, {uid}, {forum} and {profile_url} are filled in', strpos($own['html'], 'Welcome ' . dhtmlspecialchars(getuserbyuid($_G['uid'])['username']) . ' (#' . $_G['uid'] . ') to ' . $_G['setting']['bbname']) !== false && strpos($own['html'], 'home.php?mod=space&amp;uid=' . $_G['uid']) !== false && strpos($own['html'], '{') === false, $own['html']);
unset($_G['cache']['plugin']['th_chat_newmember']['message']);

$messages = new THChatMessage();
$shown = $messages->message(DB::fetch_first("SELECT n.*,m.username AS name,g.color,'' AS edit_name FROM %t n LEFT JOIN %t m ON n.uid=m.uid LEFT JOIN %t g ON m.groupid=g.groupid WHERE n.id=%d", array('th_chat_message', 'common_member', 'common_usergroup', $row['id'])), 1, true);
check('shown with the add-on\'s label', $shown['tag'] === 'source' && $shown['tagLabel'] === lang('plugin/th_chat_newmember', 'label') && $shown['tagColor'] === '#2e7d32', $shown);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
