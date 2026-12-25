<?php
// Tests for GIFs (the GIF button, GIF search by KLIPY): the GIF message HTML, sending a GIF
// through the API as a member over HTTP, who may send them (gif_key, gif_groups), that GIF
// messages can't be edited, and how the forum card and th_chat_discord show them. Needs a test
// forum with th_chat 5.0.0 installed and a member named alice, served at $argv[2]
// (default http://127.0.0.1/). KLIPY itself isn't called: the search runs in the browser.
//
//   php tests/gif.php /path/to/discuz http://127.0.0.1/
//
// The settings are put back and the test's messages deleted at the end. Exit code 0 when every
// check passes.

$root = isset($argv[1]) ? $argv[1] : '/var/www/html';
define('BASE', isset($argv[2]) ? $argv[2] : 'http://127.0.0.1/');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost';
chdir($root);
require './source/class/class_core.php';
C::app()->init();
require_once libfile('function/cache');
require_once libfile('class/THChatPage', 'plugin/th_chat');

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

const GIF = 'https://static.klipy.com/ii/935d7ab9d8c6202580a668421940ec81/14/af/eUbp2uNc.webp';

// ---- the GIF message HTML ----

$html = THChatMessage::gif_html(GIF, 498, 300, 'Hello <b>"there"</b>');
check('a KLIPY GIF becomes an image', strpos($html, '<img class="thchat-gif" src="' . GIF . '" width="498" height="300"') === 0, $html);
check('its title is escaped', strpos($html, 'alt="Hello &lt;b&gt;&quot;there&quot;&lt;/b&gt;"') !== false, $html);
check('other media servers too (static1, static2)', THChatMessage::gif_html('https://static2.klipy.com/a/b.gif', 1, 1, '') !== '');
$bad = array(
	'http://static.klipy.com/a/b.gif',
	'https://static.klipy.com.example.com/a/b.gif',
	'https://example.com/static.klipy.com/a.gif',
	'https://static.klipy.com/a/b.svg',
	'https://static.klipy.com/a/b.gif?x=1"onerror="alert(1)',
	'https://static.klipy.com/a/b".gif',
	'javascript:alert(1)//static.klipy.com/a.gif',
	'',
);
$accepted = array_filter($bad, function ($url) {
	return THChatMessage::gif_html($url, 1, 1, '') !== '';
});
check('anything else is refused', !$accepted, array_values($accepted));
check('sizes are kept within 1-2000', strpos(THChatMessage::gif_html(GIF, 99999, -5, ''), 'width="2000" height="1"') !== false);
check('no title: "GIF"', strpos(THChatMessage::gif_html(GIF, 1, 1, '  '), 'alt="GIF"') !== false);
check('is_gif: a GIF', THChatMessage::is_gif($html));
check('is_gif: a GIF under a quote', THChatMessage::is_gif('[quota]<div class="thchat-quote">x: hi</div>[/quota]' . $html));
check('is_gif: not text quoting a GIF', !THChatMessage::is_gif('[quota]<div class="thchat-quote">x: ' . $html . '</div>[/quota]hello'));
check('is_gif: not text', !THChatMessage::is_gif('hello <img src="x" />'));

// ---- sending as a member ----

$alice = DB::fetch_first("SELECT uid, username, password, groupid FROM %t WHERE username='alice'", array('common_member'));
if (!$alice) {
	exit("No member named alice in this forum.\n");
}

// alice's login cookie and formhash, as the forum makes them.
$salt = 'GifTestS';
$real_authkey = $_G['authkey'];
$_G['authkey'] = md5($_G['config']['security']['authkey'] . $salt);
$_G['uid'] = $alice['uid'];
$_G['username'] = $alice['username'];
$pre = $_G['config']['cookie']['cookiepre'];
define('COOKIE', $pre . 'saltkey=' . $salt . '; ' . $pre . 'auth=' . rawurlencode(authcode($alice['password'] . "\t" . $alice['uid'], 'ENCODE')));
define('FORMHASH_ALICE', formhash());
$_G['authkey'] = $real_authkey;
$_G['uid'] = 0;
$_G['username'] = '';

function request($path, $post = null, $cookie = COOKIE)
{
	$ch = curl_init(BASE . $path);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120');
	if ($cookie !== '') {
		curl_setopt($ch, CURLOPT_COOKIE, $cookie);
	}
	if ($post !== null) {
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
	}
	$body = (string)curl_exec($ch);
	curl_close($ch);
	return $body;
}

function send($fields)
{
	$data = json_decode(request('plugin.php?id=th_chat:api&action=send&formhash=' . FORMHASH_ALICE, $fields + array('seq' => 0, 'lastId' => 0, 'toUid' => 0, 'room' => 0, 'replyId' => 0, 'command' => '')), true);
	return is_array($data) ? $data : array('ok' => false, 'error' => 'not JSON');
}

function newest_row()
{
	return DB::fetch_first("SELECT * FROM %t WHERE uid=%d ORDER BY id DESC LIMIT 1", array('th_chat_message', $GLOBALS['alice']['uid']));
}

$plugin = C::t('common_plugin')->fetch_by_identifier('th_chat');
$variables = array('gif_key', 'gif_groups', 'gif_filter', 'flood_delay', 'message_editing');
$saved = array();
foreach (DB::fetch_all("SELECT variable, value FROM %t WHERE pluginid=%d AND variable IN (%n)", array('common_pluginvar', $plugin['pluginid'], $variables)) as $row) {
	$saved[$row['variable']] = $row['value'];
}
check('the settings exist', count($saved) == count($variables), $saved);

function settings($values)
{
	global $plugin;
	foreach ($values as $variable => $value) {
		C::t('common_pluginvar')->update_by_variable($plugin['pluginid'], $variable, array('value' => $value));
	}
	updatecache('plugin');
}

$first_id = intval(DB::result_first("SELECT max(id) FROM %t", array('th_chat_message')));
try {
	// No waiting between the test's messages.
	settings(array('gif_key' => 'not-a-real-key', 'gif_groups' => '', 'gif_filter' => 'high', 'flood_delay' => '0'));

	// The page's settings for th_chat.js
	$page = request('plugin.php?id=th_chat:chat_full&mobile=no');
	check('page: the GIF button for a member', strpos($page, 'id="thchat-gif-button"') !== false && strpos($page, '"gif":{"key":"not-a-real-key","filter":"high"') !== false);
	$guest_page = request('plugin.php?id=th_chat:chat_full&mobile=no', null, '');
	check('page: no GIF button for guests', strpos($guest_page, 'THChatConfig') !== false && strpos($guest_page, 'thchat-gif-button') === false && strpos($guest_page, '"gif":null') !== false);
	check('page: KLIPY never sees the uid', !preg_match('/"customer":"' . preg_quote((string)$alice['uid'], '/') . '"/', $page));

	$data = send(array('gifUrl' => GIF, 'gifWidth' => 400, 'gifHeight' => 225, 'gifTitle' => 'Hello'));
	$row = newest_row();
	check('send: a GIF is posted', !empty($data['ok']) && $row && $row['id'] > $first_id, $data);
	check('send: saved as the GIF image', $row && $row['html'] === THChatMessage::gif_html(GIF, 400, 225, 'Hello'), $row);
	check('send: BBCode for add-ons', $row && $row['raw'] === '[img]' . GIF . '[/img]' && $row['type'] === 'message', $row);
	$gif_id = $row ? intval($row['id']) : 0;
	$shown = $row ? (new THChatMessage())->message($row + array('name' => 'alice', 'color' => '', 'edit_name' => ''), $alice['uid'], false) : array();
	check('send: its author can\'t edit it', isset($shown['canEdit']) && $shown['canEdit'] === false && !isset($shown['raw']), $shown);
	// The phone theme's forum card shows "GIF" for it (the newest message).
	$card = THChatPage::card(1);
	check('card: "GIF"', isset($card['messages'][0]) && $card['messages'][0]['text'] === 'GIF', $card['messages']);

	settings(array('message_editing' => '3'));
	$data = send(array('text' => 'changed', 'command' => 'edit ' . $gif_id));
	check('edit: refused', empty($data['ok']) && $data['error'] === lang('plugin/th_chat', 'edit_not_allowed'), $data);
	check('edit: the GIF is unchanged', DB::result_first("SELECT html FROM %t WHERE id=%d", array('th_chat_message', $gif_id)) === $row['html']);

	$data = send(array('gifUrl' => GIF, 'gifWidth' => 1, 'gifHeight' => 1, 'replyId' => $gif_id, 'text' => 'ignored'));
	$reply = newest_row();
	check('send: a GIF replying to a message', !empty($data['ok']) && $reply['reply_id'] == $gif_id && THChatMessage::is_gif($reply['html']), $reply);

	$data = send(array('gifUrl' => 'https://example.com/a.gif', 'gifWidth' => 1, 'gifHeight' => 1));
	check('send: other images are refused', empty($data['ok']) && $data['error'] === lang('plugin/th_chat', 'gif_invalid'), $data);
	$data = send(array('gifUrl' => GIF, 'command' => 'notice'));
	check('send: a GIF never becomes the notice', !empty($data['ok']) && THChatMessage::is_gif(newest_row()['html']), $data);

	// Who may send GIFs
	settings(array('gif_groups' => serialize(array(intval($alice['groupid'])))));
	$data = send(array('gifUrl' => GIF));
	check('groups: alice\'s group may', !empty($data['ok']), $data);
	settings(array('gif_groups' => serialize(array(intval($alice['groupid']) == 1 ? 2 : 1))));
	$data = send(array('gifUrl' => GIF));
	check('groups: other groups only, refused', empty($data['ok']) && $data['error'] === lang('plugin/th_chat', 'gif_not_allowed'), $data);
	check('groups: no GIF button for her then', strpos(request('plugin.php?id=th_chat:chat_full&mobile=no'), 'thchat-gif-button') === false);
	settings(array('gif_groups' => '', 'gif_key' => ''));
	$data = send(array('gifUrl' => GIF));
	check('no key: refused', empty($data['ok']) && $data['error'] === lang('plugin/th_chat', 'gif_not_allowed'), $data);
	check('no key: no GIF button', strpos(request('plugin.php?id=th_chat:chat_full&mobile=no'), 'thchat-gif-button') === false);
	$data = send(array('text' => 'plain text still works'));
	check('no key: text messages still work', !empty($data['ok']) && newest_row()['raw'] === 'plain text still works', $data);

	// th_chat_discord sends it as an image.
	if (is_file(DISCUZ_ROOT . './source/plugin/th_chat_discord/class/class_THChatDiscord.php')) {
		require_once libfile('class/THChatDiscord', 'plugin/th_chat_discord');
		$gif_row = DB::fetch_first("SELECT n.*,m.username FROM %t n LEFT JOIN %t m ON m.uid=n.uid WHERE n.id=%d", array('th_chat_message', 'common_member', $gif_id));
		$payload = THChatDiscord::webhook_payload($gif_row);
		check('discord: posted as an image', isset($payload['embeds'][0]['image']['url']) && $payload['embeds'][0]['image']['url'] === GIF, $payload);
	}
} finally {
	settings($saved);
	DB::query("DELETE FROM %t WHERE id>%d AND uid=%d", array('th_chat_message', $first_id, $alice['uid']));
}

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
