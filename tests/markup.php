<?php
// Tests for the upgrade of message HTML saved by older versions (THChatSchema::current_markup()
// and migrate_message_html()). Needs a test forum with th_chat 5.0.0 installed:
//
//   php tests/markup.php /path/to/discuz
//
// Adds a few old-style messages to th_chat_message and deletes them again at the end.
// Exit code 0 when every check passes.

$root = isset($argv[1]) ? $argv[1] : '/var/www/html';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost';
chdir($root);
require './source/class/class_core.php';
C::app()->init();
require_once libfile('class/THChatSchema', 'plugin/th_chat');
require_once libfile('class/THChatMessage', 'plugin/th_chat');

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

echo "# current_markup()\n";
$cases = array(
	'3.x mention' => array(
		'hi <a class="nzuserat nzat_2" onclick="nzAt(\'alice\');" style="color:#FF0000">@alice</a> ',
		'hi <a class="thchat-mention thchat-user-2" data-name="alice" style="color:#FF0000">@alice</a> ',
	),
	'3.x mention with escaped quotes' => array(
		'<a class="nzuserat nzat_2" onclick="nzAt(\\\'alice\\\');">@alice</a>',
		'<a class="thchat-mention thchat-user-2" data-name="alice">@alice</a>',
	),
	'5.0.0 development mention' => array(
		'<a class="nzuserat nzat_12" data-name="bob">@bob</a>',
		'<a class="thchat-mention thchat-user-12" data-name="bob">@bob</a>',
	),
	'quote block' => array(
		'[quota]<div class="nzblockquote"><a class="nzuserat nzat_3" onclick="nzAt(\'bob\');">bob</a>: hi</div>[/quota]reply',
		'[quota]<div class="thchat-quote"><a class="thchat-mention thchat-user-3" data-name="bob">bob</a>: hi</div>[/quota]reply',
	),
	'emoji and edit mark' => array(
		'<span class="nzemojit">😀</span> x <span class="nztag3" title="t">edited</span>',
		'<span class="thchat-emoji">😀</span> x <span class="thchat-edited" title="t">edited</span>',
	),
	'1.x/2.x mention' => array(
		'@<a class="nzca"><font color="red">alice</font></a> hi',
		'@<a class="thchat-mention"><font color="red">alice</font></a> hi',
	),
	'profile window link' => array(
		'<a class="nzuserat2 nzat_3" onclick="showWindow(\'th_chat_profile\', \'plugin.php?id=th_chat:window&view=profile&uid=3\');return false;">bob</a>',
		'<a class="thchat-username thchat-user-3" data-act="profile" data-uid="3">bob</a>',
	),
	'private chat link' => array(
		'<span class="nztag" onclick="nzTouid(5)">x</span>',
		'<span class="thchat-tag" data-act="private" data-uid="5">x</span>',
	),
	'Discord relay name' => array(
		'<b class="nzdiscordname">Stranger:</b> hi',
		'<b class="thchat-discord-name">Stranger:</b> hi',
	),
	'old row id' => array('<span id="nzchatcontent5">x</span>', '<span>x</span>'),
	'current markup is left alone' => array(
		'<a class="thchat-mention thchat-user-2" data-name="alice">@alice</a> class="nz" typed &quot;nzAt(&quot;',
		'<a class="thchat-mention thchat-user-2" data-name="alice">@alice</a> class="nz" typed &quot;nzAt(&quot;',
	),
	'other classes are kept' => array('<div class="quote nzblockquote x"><img class="zoom"></div>', '<div class="quote thchat-quote x"><img class="zoom"></div>'),
);
foreach ($cases as $name => $case) {
	$result = THChatSchema::current_markup($case[0]);
	check($name, $result === $case[1], $result);
	check($name . ' (unchanged the second time)', THChatSchema::current_markup($result) === $result);
}

echo "# migrate_message_html()\n";
$ids = array();
foreach ($cases as $case) {
	$ids[] = THChatMessage::insert(array('uid' => 1, 'html' => $case[0], 'ip' => '127.0.0.1'));
}
$changed = THChatSchema::migrate_message_html();
$rows = DB::fetch_all("SELECT id, html FROM %t WHERE %i ORDER BY id", array('th_chat_message', DB::field('id', $ids)));
$expected = array_values(array_map(function ($case) {
	return $case[1];
}, $cases));
check('every old row is rewritten', array_column($rows, 'html') === $expected, $rows);
check('rows are counted', $changed >= count($cases) - 1, $changed);
check('a second run changes nothing', THChatSchema::migrate_message_html() === 0);
check('the mention is found for notifications', THChatMessage::mentions(array('reply_uid' => 0, 'html' => $rows[0]['html']), 2) && !THChatMessage::mentions(array('reply_uid' => 0, 'html' => $rows[0]['html']), 1));
DB::delete('th_chat_message', DB::field('id', $ids));

echo "\n# link_mentions()\n";
$alice = DB::fetch_first("SELECT m.uid,m.username,g.color FROM %t m LEFT JOIN %t g ON m.groupid=g.groupid WHERE m.uid=2", array('common_member', 'common_usergroup'));
$alice_link = THChatMessage::user_link($alice['uid'], $alice['username'], $alice['color'], '@');
$messages = new THChatMessage();
foreach (array(
	'hi @alice' => 'hi ' . $alice_link,
	'@alice, look' => $alice_link . ', look',
	'@alice* and @alice%' => $alice_link . '* and ' . $alice_link . '%',
	'@nobody_here hi' => '@nobody_here hi',
	'<a href="x">@alice</a>' => '<a href="x">@alice</a>',
) as $html => $linked) {
	check('link_mentions: ' . $html, $messages->link_mentions($html) === $linked, $messages->link_mentions($html));
}

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
