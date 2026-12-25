<?php
// Tests for the "show the chat to guests" setting (show_to_guests and guest_message), as a guest
// over HTTP against the forum itself, and for the setting derived on upgrade. Needs a test forum
// with th_chat 5.0.0 installed, served at $argv[2] (default http://127.0.0.1/):
//
//   php tests/guests.php /path/to/discuz http://127.0.0.1/
//
// The two settings are put back at the end. Exit code 0 when every check passes.

$root = isset($argv[1]) ? $argv[1] : '/var/www/html';
define('BASE', isset($argv[2]) ? $argv[2] : 'http://127.0.0.1/');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost';
chdir($root);
require './source/class/class_core.php';
C::app()->init();
require_once libfile('function/cache');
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

// A guest's request; $phone asks for the phone theme.
function get($path, $phone = false, $post = null)
{
	$ch = curl_init(BASE . $path);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_USERAGENT, $phone ? 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/120 Mobile Safari/537.36' : 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120');
	if ($post !== null) {
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
	}
	$body = (string)curl_exec($ch);
	curl_close($ch);
	return $body;
}

$plugin = C::t('common_plugin')->fetch_by_identifier('th_chat');
$saved = array();
foreach (DB::fetch_all("SELECT variable, value FROM %t WHERE pluginid=%d AND variable IN ('show_to_guests', 'guest_message')", array('common_pluginvar', $plugin['pluginid'])) as $row) {
	$saved[$row['variable']] = $row['value'];
}
check('the setting exists', isset($saved['show_to_guests']), $saved);

function settings($show, $message)
{
	global $plugin;
	C::t('common_pluginvar')->update_by_variable($plugin['pluginid'], 'show_to_guests', array('value' => $show));
	C::t('common_pluginvar')->update_by_variable($plugin['pluginid'], 'guest_message', array('value' => $message));
	updatecache('plugin');
	// Discuz caches the pages' compiled templates, not their output: no other cache to clear.
}

try {
	// ---- shown to guests ----
	settings('1', 'GUESTNOTE please log in');
	$api = json_decode(get('plugin.php?id=th_chat:api&action=open', false, array('room' => 0)), true);
	check('shown: a guest can read the chat', !empty($api['ok']) && isset($api['messages']), $api);
	$index = get('forum.php?mobile=no');
	check('shown: the chat is on the forum index', strpos($index, 'id="thchat"') !== false && strpos($index, 'GUESTNOTE') === false);
	$card = get('forum.php?mobile=2', true);
	check('shown: the phone card lists messages', strpos($card, 'thchat-card-messages') !== false && strpos($card, 'GUESTNOTE') === false);

	// ---- hidden, with a message ----
	settings('0', 'GUESTNOTE please log in');
	$api = json_decode(get('plugin.php?id=th_chat:api&action=open', false, array('room' => 0)), true);
	check('hidden: the API refuses guests', isset($api['ok']) && $api['ok'] === false && $api['error'] === 'login' && !isset($api['messages']), $api);
	$api = json_decode(get('plugin.php?id=th_chat:api&action=poll', false, array('room' => 0, 'seq' => 0)), true);
	check('hidden: polling too', isset($api['ok']) && $api['ok'] === false && !isset($api['events']), $api);
	$index = get('forum.php?mobile=no');
	check('hidden: the forum index shows the message, not the chat', strpos($index, 'GUESTNOTE') !== false && strpos($index, 'id="thchat"') === false && strpos($index, 'THChatConfig') === false);
	$full = get('plugin.php?id=th_chat:chat_full&mobile=no');
	check('hidden: the full page shows the message', strpos($full, 'GUESTNOTE') !== false && strpos($full, 'THChatConfig') === false);
	$card = get('forum.php?mobile=2', true);
	check('hidden: the phone card shows the message, no messages', strpos($card, 'GUESTNOTE') !== false && strpos($card, 'thchat-card-messages') === false);
	$phone = get('plugin.php?id=th_chat:chat_full&mobile=2', true);
	check('hidden: the phone chat shows the message', strpos($phone, 'GUESTNOTE') !== false && strpos($phone, 'THChatConfig') === false);

	// ---- hidden, nothing to show ----
	settings('0', '');
	$index = get('forum.php?mobile=no');
	check('hidden, no message: nothing on the forum index', strpos($index, 'thchat') === false);
	$card = get('forum.php?mobile=2', true);
	check('hidden, no message: no phone card', strpos($card, 'thchat-card') === false);
	$full = get('plugin.php?id=th_chat:chat_full&mobile=no');
	check('hidden, no message: the full page asks to log in', strpos($full, 'THChatConfig') === false && (strpos($full, 'member.php?mod=logging') !== false || strpos($full, 'login') !== false));
} finally {
	foreach ($saved as $variable => $value) {
		C::t('common_pluginvar')->update_by_variable($plugin['pluginid'], $variable, array('value' => $value));
	}
	updatecache('plugin');
}

// ---- upgrade: a message for guests used to mean "hide the chat from guests" ----
$fake = 65000; // pluginid is a smallint
$cases = array(
	'3.x with a message' => array(array('guest_show' => 'Please log in'), '0'),
	'3.x without one' => array(array('guest_show' => ''), null),
	'5.0.0 dev with a message' => array(array('guest_message' => 'Please log in'), '0'),
	'already has the setting' => array(array('guest_message' => 'Please log in', 'show_to_guests' => '1'), null),
);
foreach ($cases as $name => $case) {
	DB::query("DELETE FROM %t WHERE pluginid=%d", array('common_pluginvar', $fake));
	foreach ($case[0] as $variable => $value) {
		DB::insert('common_pluginvar', array('pluginid' => $fake, 'variable' => $variable, 'value' => $value, 'type' => 'text', 'title' => $variable));
	}
	C::t('common_syscache')->delete_syscache('th_chat_renamed_settings');
	THChatSchema::save_renamed_settings($fake);
	$values = C::t('common_syscache')->fetch_syscache('th_chat_renamed_settings');
	$got = is_array($values) && isset($values['show_to_guests']) ? $values['show_to_guests'] : null;
	check("upgrade, $name: show_to_guests " . ($case[1] === null ? 'left as it is' : '= ' . $case[1]), $got === $case[1], $values);
}
DB::query("DELETE FROM %t WHERE pluginid=%d", array('common_pluginvar', $fake));
C::t('common_syscache')->delete_syscache('th_chat_renamed_settings');

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
