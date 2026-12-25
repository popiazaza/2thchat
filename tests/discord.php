<?php
// Tests for the Discord bridge (th_chat_discord/class/class_THChatDiscord.php and its add-on
// file), run against the fake Discord API in tests/fake_discord.php. Needs a test forum with
// th_chat 5.0.0 and th_chat_discord installed:
//
//   php tests/discord.php /path/to/discuz
//
// It starts the fake API on 127.0.0.1:8099 and the fake Gateway on 127.0.0.1:8098, and changes test data in the forum's database (bridge
// settings in memory only, Discord links for uid 2 and 3, two word-filter entries, the bridge
// state); links and words are removed again at the end. Imported test messages stay in the chat.
// Exit code 0 when every check passes.

if (!defined('TH_CHAT_DISCORD_API')) {
	define('TH_CHAT_DISCORD_API', 'http://127.0.0.1:8099/api/v10');
}
// The fake Gateway (tests/fake_gateway.php), for the presence snapshot.
if (!defined('TH_CHAT_DISCORD_GATEWAY')) {
	define('TH_CHAT_DISCORD_GATEWAY', 'ws://127.0.0.1:8098/?v=10&encoding=json');
}
define('FAKE', 'http://127.0.0.1:8099');

$root = isset($argv[1]) ? $argv[1] : '/var/www/html';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost';
chdir($root);
require './source/class/class_core.php';
C::app()->init();
// Only the chat's own add-ons: other plugins' add-ons on the test forum (dit_checkin...) would
// add their badges and menu items to what these tests count.
$_G['setting']['plugins']['available'] = array_values(array_filter((array)$_G['setting']['plugins']['available'], function ($identifier) {
	return strpos($identifier, 'dit_') !== 0;
}));
require_once libfile('function/cache');
require_once libfile('class/THChatDiscord', 'plugin/th_chat_discord');
require_once libfile('class/THChatOnline', 'plugin/th_chat');
// The add-on is loaded like an enabled plugin, whatever its state in the test forum.
if (!in_array('th_chat_discord', $_G['setting']['plugins']['available'], true)) {
	$_G['setting']['plugins']['available'][] = 'th_chat_discord';
}

// ---- helpers ----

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

function fake($path, $data = null)
{
	$ch = curl_init(FAKE . $path);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	if ($data !== null) {
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
	}
	$out = curl_exec($ch);
	return json_decode((string)$out, true);
}

function requests($method = null)
{
	$all = fake('/_requests');
	return array_values(array_filter((array)$all, function ($request) use ($method) {
		return $method === null || $request['method'] == $method;
	}));
}

function state()
{
	return THChatDiscord::state();
}

function set_state($data)
{
	DB::update('th_chat_discord_state', $data, 'id=1');
}

function chat_count()
{
	return intval(DB::result_first("SELECT COUNT(*) FROM %t WHERE source='discord'", array('th_chat_message')));
}

function bridge_row($discord_id)
{
	return DB::fetch_first("SELECT * FROM %t WHERE discord_id=%s", array('th_chat_discord', $discord_id));
}

function chat_row($discord_id)
{
	return DB::fetch_first("SELECT n.* FROM %t d INNER JOIN %t n ON n.id=d.message_id WHERE d.discord_id=%s", array('th_chat_discord', 'th_chat_message', $discord_id));
}

// Message ids grow with the clock, like Discord's (and the fake's webhook messages).
$sequence = 0;
function msg($author, $content, $extra = array())
{
	global $sequence;
	$sequence = max($sequence + 1000, (int)(microtime(true) * 1000 - 1420070400000) << 22);
	return $extra + array(
		'id' => (string)$sequence,
		'type' => 0,
		'content' => $content,
		'author' => $author,
		'mentions' => array(),
		'attachments' => array(),
		'embeds' => array(),
		'timestamp' => gmdate('c'),
	);
}

// ---- set up ----

$server = proc_open(array(PHP_BINARY, '-S', '127.0.0.1:8099', __DIR__ . '/fake_discord.php'), array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', 8099); $i++) {
	usleep(100000);
}
$gateway_server = proc_open(array(PHP_BINARY, __DIR__ . '/fake_gateway.php', '8098'), array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $gateway_pipes);
for ($i = 0; $i < 50 && !($probe = @fsockopen('127.0.0.1', 8098)); $i++) {
	usleep(100000);
}
// (The probe is the fake Gateway's first client; closing it lets it take the next one.)
if ($probe) {
	fclose($probe);
}
fake('/_reset', array());

$ATYPE = 99;
$ALICE = array('id' => '900000000000000002', 'username' => 'alice_dc', 'global_name' => 'Alice D');
$BOB = array('id' => '900000000000000003', 'username' => 'bob_dc', 'global_name' => 'Bob D');
$STRANGER = array('id' => '900000000000000099', 'username' => 'stranger', 'global_name' => 'Stranger <b>');
$BOT = array('id' => '900000000000000077', 'username' => 'somebot', 'bot' => true);
$CHANNEL = '111111111111111111';

loadcache('plugin');
$_G['cache']['plugin']['th_chat_discord'] = array(
	'enabled' => 1,
	'webhook_url' => 'https://discord.com/api/webhooks/222222222222222222/' . str_repeat('T', 68),
	'bot_token' => 'test-token',
	'channel_id' => $CHANNEL,
	'unlinked_messages' => 0,
	'pull_interval' => 10,
	'fetch_limit' => 3,
);
$_G['cache']['plugin']['th_chat'] = array(
	'max_length' => 200,
	'keep_messages' => 0,
) + $_G['cache']['plugin']['th_chat'];
$config = &$_G['cache']['plugin']['th_chat_discord'];
$_G['siteurl'] = 'https://forum.test/';
// The forum's saved address (THChatDiscord::site_url()); a visitor's Host header can't change it.
$_G['setting']['discuzurl'] = 'https://forum.test/';
$_G['siteurl'] = 'https://evil.test/';
$_G['setting']['account_plugin_atypes']['dit_discordauth'] = $ATYPE;

DB::delete('common_member_account', DB::field('atype', $ATYPE));
DB::insert('common_member_account', array('uid' => 2, 'atype' => $ATYPE, 'account' => $ALICE['id'], 'bindname' => 'alice_dc'));
DB::insert('common_member_account', array('uid' => 3, 'atype' => $ATYPE, 'account' => $BOB['id'], 'bindname' => 'bob_dc'));
// Word filter: one banned word, one replaced word (before the first censor() call of this run).
DB::query("DELETE FROM %t WHERE find IN ('forbiddenword','darnit')", array('common_word'));
DB::insert('common_word', array('admin' => 'test', 'type' => 1, 'find' => 'forbiddenword', 'replacement' => '{BANNED}', 'extra' => ''));
DB::insert('common_word', array('admin' => 'test', 'type' => 1, 'find' => 'darnit', 'replacement' => '***', 'extra' => ''));
updatecache('censor');
DB::query("DELETE FROM %t", array('th_chat_discord'));
DB::query("UPDATE %t SET channel_id='', last_discord_id='', last_pull_at=0, next_pull_at=0, pull_fail_count=0, pull_error='', pull_lock_until=0, push_paused_until=0, push_error='' WHERE id=1", array('th_chat_discord_state'));
$alice_group = DB::result_first("SELECT groupid FROM %t WHERE uid=2", array('common_member'));

echo "# settings\n";
check('webhook URL is parsed', THChatDiscord::parse_webhook($config) === array('222222222222222222', str_repeat('T', 68)));
check('a non-Discord webhook URL is refused', THChatDiscord::parse_webhook(array('webhook_url' => 'https://evil.example/api/webhooks/222222222222222222/' . str_repeat('T', 68))) === null);
check('an http webhook URL is refused', THChatDiscord::parse_webhook(array('webhook_url' => 'http://discord.com/api/webhooks/222222222222222222/' . str_repeat('T', 68))) === null);

// ---- outbound conversion ----

echo "# outbound conversion\n";
$images = array();
$md = THChatDiscord::bbcode_to_markdown("[b]bold[/b] [i]it[/i] [u]under[/u] [s]gone[/s] [color=red]red[/color] [size=5]big[/size]\n"
	. "[url=forum.php?mod=viewthread&tid=1]a thread[/url] [url]https://example.com/x[/url] [url=javascript:alert(1)]bad[/url]\n"
	. "[img]source/plugin/th_chat/img_up/2_x.jpg[/img] [img]http://insecure.example/a.png[/img] [img]https://cdn.example/b.png[/img]\n"
	. "[code]x = 1[/code] [quote]quoted text[/quote] :) @everyone @here", $images);
check('bold, italic, underline, strike', strpos($md, '**bold**') !== false && strpos($md, '*it*') !== false && strpos($md, '__under__') !== false && strpos($md, '~~gone~~') !== false, $md);
check('unsupported tags are removed, their text kept', strpos($md, '[color') === false && strpos($md, '[size') === false && strpos($md, 'red') !== false && strpos($md, 'big') !== false, $md);
check('relative link becomes an absolute markdown link', strpos($md, '[a thread](https://forum.test/forum.php?mod=viewthread&tid=1)') !== false, $md);
check('bare [url] kept', strpos($md, 'https://example.com/x') !== false, $md);
$md_label = THChatDiscord::bbcode_to_markdown('[url=forum.php?mod=viewthread&tid=2]LINE Auth [for X5.0][/url]', $images);
check('a link\'s text keeps its [...] without backslashes', $md_label === '[LINE Auth [for X5.0]](https://forum.test/forum.php?mod=viewthread&tid=2)', $md_label);
check('javascript: link dropped', strpos($md, 'javascript') === false && strpos($md, 'bad') !== false, $md);
check('code and quote', strpos($md, '`x = 1`') !== false && strpos($md, '> quoted text') !== false, $md);
check('uploaded image becomes an absolute https URL', in_array('https://forum.test/source/plugin/th_chat/img_up/2_x.jpg', $images, true), $images);
check('https image kept, http image not embedded', in_array('https://cdn.example/b.png', $images, true) && !in_array('http://insecure.example/a.png', $images, true) && strpos($md, 'http://insecure.example/a.png') !== false, $images);
$smiley = null;
foreach ($images as $url) {
	if (strpos($url, '/static/image/smiley/') !== false) {
		$smiley = $url;
	}
}
check('smiley becomes an absolute https image URL', $smiley !== null && strpos($smiley, 'https://forum.test/') === 0 && strpos($md, ':)') === false, $images);
check('no relative URL anywhere', !preg_grep('~^(?!https://)~', $images), $images);

$payload = THChatDiscord::webhook_payload(array('id' => 1, 'uid' => 2, 'username' => 'alice', 'type' => 'message', 'to_uid' => 0, 'raw' => '@everyone hi <@123> [img]static/image/common/logo.png[/img]',
	'html' => '[quota]<div class="thchat-quote"><a class="thchat-mention thchat-user-3" data-name="bob">bob</a>: the quoted <b>words</b></div>[/quota]hi'));
check('no pings: allowed_mentions.parse is empty', $payload['allowed_mentions'] === array('parse' => array()), $payload);
check('a reply from before 5.0.0 as "> name: excerpt"', strpos($payload['content'], "> bob: the quoted words\n") === 0, $payload['content']);
// Replies point at their original (reply_id), drawn as it is now.
$original = THChatMessage::insert(array('uid' => 2, 'html' => 'the <b>original</b> words', 'raw' => 'the [b]original[/b] words'));
$reply_row = array('id' => 2, 'uid' => 3, 'username' => 'bob', 'type' => 'message', 'to_uid' => 0, 'raw' => 'yes', 'html' => 'yes', 'reply_id' => $original, 'reply_part' => '');
$reply_payload = THChatDiscord::webhook_payload($reply_row);
check('a reply as "> name: excerpt" of the original', strpos($reply_payload['content'], "> alice: the original words\nyes") === 0, $reply_payload['content']);
$reply_payload = THChatDiscord::webhook_payload(array('reply_part' => 'original words') + $reply_row);
check('a reply to part of it shows that part', strpos($reply_payload['content'], "> alice: “original words”\nyes") === 0, $reply_payload['content']);
THChatMessage::update($original, array('deleted' => 1));
$reply_payload = THChatDiscord::webhook_payload($reply_row);
check('a reply to a deleted message doesn\'t show it', $reply_payload['content'] === 'yes', $reply_payload['content']);
check('image as https embed', $payload['embeds'][0]['image']['url'] === 'https://forum.test/static/image/common/logo.png', $payload);
// Members without an avatar get Discuz's SVG one, which Discord can't show: then none is sent.
check('avatar URL is absolute, and never SVG', isset($payload['avatar_url']) ? preg_match('~^https?://~', $payload['avatar_url']) === 1 && stripos($payload['avatar_url'], '.svg') === false : stripos(avatar(2, 'middle', 1), '.svg') !== false, $payload);
check('username', $payload['username'] === 'alice');
$long = THChatDiscord::webhook_payload(array('id' => 1, 'uid' => 2, 'username' => 'alice', 'type' => 'message', 'to_uid' => 0, 'raw' => str_repeat('a', 2500), 'html' => ''));
check('content is cut to 2000 characters', mb_strlen($long['content']) == 2000, mb_strlen($long['content']));

echo "# webhook name rules\n";
check('"discord" is not allowed', THChatDiscord::webhook_name('DiscordFan', 5) === 'Disc0rdFan', THChatDiscord::webhook_name('DiscordFan', 5));
check('"clyde" is not allowed', stripos(THChatDiscord::webhook_name('clyde', 5), 'clyde') === false);
check('everyone/here are not allowed', THChatDiscord::webhook_name('everyone', 5) === 'everyone 5' && THChatDiscord::webhook_name('Here', 5) === 'Here 5');
check('@ # : ``` removed', THChatDiscord::webhook_name('a@b#c:d```e', 5) === 'abcde');
check('empty name gets a fallback', THChatDiscord::webhook_name('@@', 5) === 'Member 5');
check('at most 80 characters', mb_strlen(THChatDiscord::webhook_name(str_repeat('ก', 100), 5)) == 80);

// ---- outbound send / edit / delete ----

echo "# outbound send, edit, delete\n";
$id = THChatMessage::insert(array('uid' => 2, 'html' => 'hello <b>world</b>', 'raw' => 'hello [b]world[/b] @everyone'));
check('send works', THChatDiscord::push('send', $id) === true, state());
$posts = requests('POST');
$post = end($posts);
check('POST to the webhook with ?wait=true', $post && $post['path'] == '/api/v10/webhooks/222222222222222222/' . str_repeat('T', 68) && $post['query']['wait'] === 'true', $post);
check('content converted', $post['body']['content'] === 'hello **world** @everyone', $post['body']);
check('no bot token sent to the webhook', !isset($post['headers']['authorization']), $post['headers']);
check('User-Agent DiscordBot (url, version)', strpos($post['headers']['user-agent'], 'DiscordBot (') === 0, $post['headers']);
$link = DB::fetch_first("SELECT * FROM %t WHERE message_id=%d AND direction='out'", array('th_chat_discord', $id));
check('Discord message id stored', $link && preg_match('/^\d+$/', $link['discord_id']), $link);
$outbound_discord_id = $link['discord_id'];
check('sending twice does nothing', THChatDiscord::push('send', $id) === false && count(requests('POST')) == count($posts));
THChatMessage::update($id, array('raw' => 'edited [i]text[/i]', 'html' => 'edited <i>text</i>', 'edit_time' => TIMESTAMP, 'edit_uid' => 2));
check('edit works', THChatDiscord::push('edit', $id) === true);
$patch = requests('PATCH');
check('PATCH the webhook message, without name/avatar', $patch && $patch[0]['path'] == '/api/v10/webhooks/222222222222222222/' . str_repeat('T', 68) . '/messages/' . $outbound_discord_id && $patch[0]['body']['content'] === 'edited *text*' && !isset($patch[0]['body']['username']), $patch);
$id2 = THChatMessage::insert(array('uid' => 3, 'html' => 'to delete', 'raw' => 'to delete'));
THChatDiscord::push('send', $id2);
THChatMessage::update($id2, array('deleted' => 1));
check('delete works', THChatDiscord::push('delete', $id2) === true);
$delete = requests('DELETE');
check('DELETE the webhook message', count($delete) == 1 && strpos($delete[0]['path'], '/messages/') !== false, $delete);
$before = count(requests());
$pm = THChatMessage::insert(array('uid' => 2, 'to_uid' => 3, 'html' => 'private', 'raw' => 'private', 'unread' => 1));
$chat_notice = THChatMessage::insert(array('uid' => 1, 'type' => 'notice', 'html' => 'the chat notice'));
$only_here = THChatMessage::insert(array('uid' => 2, 'type' => 'bot', 'source' => 'code', 'forum_only' => 1, 'html' => 'a gift code for the forum'));
check('private messages, the notice and forum-only messages are not sent', THChatDiscord::push('send', $pm) === false && THChatDiscord::push('send', $chat_notice) === false && THChatDiscord::push('send', $only_here) === false && count(requests()) == $before);
$alert = THChatMessage::insert(array('uid' => 1, 'type' => 'alert', 'html' => 'alice was banned'));
check('the chat\'s own announcements are sent', THChatDiscord::push('send', $alert) === true);
$notice = THChatMessage::insert(array('uid' => 2, 'type' => 'bot', 'source' => 'thread', 'html' => 'New thread: <a target="_blank" href="forum.php?mod=viewthread&amp;tid=7">Hello &amp; [welcome]</a>'));
THChatDiscord::push('send', $notice);
$posts = requests('POST');
$post = end($posts);
check('thread notice sent with an absolute link', $post['body']['content'] === 'New thread: [Hello & [welcome]](https://forum.test/forum.php?mod=viewthread&tid=7)', $post['body']['content']);
check('link text: [...] pairs kept, no backslashes', THChatDiscord::link_label('LINE Auth 1.1.0 [for X5.0]') === 'LINE Auth 1.1.0 [for X5.0]');
check('link text: lone and nested brackets become look-alikes', THChatDiscord::link_label('a ] b [c [d] e') === 'a ］ b ［c [d] e' && THChatDiscord::link_label('[x [y] z]') === '［x [y] z］');
$new_member = THChatMessage::insert(array('uid' => 2, 'type' => 'bot', 'source' => 'newmember', 'html' => 'Welcome, carol!'));
check('an add-on nobody configured is sent too', THChatDiscord::push('send', $new_member) === true);

// The checklist on the Discord tab switches sources off by name.
THChatDiscord::save_skipped_sources(array('thread', 'newmember'));
$before = count(requests());
$notice2 = THChatMessage::insert(array('uid' => 2, 'type' => 'bot', 'source' => 'thread', 'html' => 'New thread'));
$member2 = THChatMessage::insert(array('uid' => 2, 'type' => 'bot', 'source' => 'newmember', 'html' => 'Welcome, dave!'));
check('a source switched off is not sent', THChatDiscord::push('send', $notice2) === false && THChatDiscord::push('send', $member2) === false && count(requests()) == $before);
check('members\' messages are sent anyway', THChatDiscord::push('send', THChatMessage::insert(array('uid' => 2, 'html' => 'still here', 'raw' => 'still here'))) === true);
THChatDiscord::save_skipped_sources(array('chat'));
$before = count(requests());
check('"chat" off: no ban announcements', THChatDiscord::push('send', THChatMessage::insert(array('uid' => 1, 'type' => 'alert', 'html' => 'bob was banned'))) === false && count(requests()) == $before);
check('skipped_sources always holds discord itself', in_array('discord', THChatDiscord::skipped_sources($config), true), THChatDiscord::skipped_sources($config));
THChatDiscord::save_skipped_sources(array('gone_addon'));
$list = THChatDiscord::checklist_sources($config);
check('the checklist keeps a switched-off source nothing else lists, never Discord', isset($list['gone_addon']) && isset($list['chat']) && !isset($list['discord']), array_keys($list));
THChatDiscord::save_skipped_sources(array());
// A forum not upgraded yet still has the list in the old skip_sources setting.
C::t('common_syscache')->delete_syscache(THChatDiscord::SKIP_CACHE);
check('before the upgrade: the old setting', in_array('thread', THChatDiscord::skipped_sources(array('skip_sources' => 'thread')), true));
THChatDiscord::save_skipped_sources(array());
check('after: the checklist, kept on its own', C::t('common_syscache')->fetch_syscache(THChatDiscord::SKIP_CACHE) === '' && !in_array('thread', THChatDiscord::skipped_sources(array('skip_sources' => 'thread')), true));

echo "# @mentions ping linked members\n";
$bob_name = DB::result_first("SELECT username FROM %t WHERE uid=3", array('common_member'));
list($pinged_text, $pinged) = THChatDiscord::ping_mentions(array('html' => '<a class="thchat-mention thchat-user-3" data-name="' . $bob_name . '">@' . $bob_name . '</a>'), 'hi @' . strtoupper($bob_name) . ', @' . $bob_name . 'by and @nobody');
check('an @mention of a linked member becomes a Discord mention (any case), longer names are left', $pinged_text === 'hi <@' . $BOB['id'] . '>, @' . $bob_name . 'by and @nobody' && $pinged === array($BOB['id']), array($pinged_text, $pinged));
list($unpinged_text, $unpinged) = THChatDiscord::ping_mentions(array('html' => 'hi @' . $bob_name), 'hi @' . $bob_name);
check('typed text alone pings nobody (only the chat\'s mention links count)', $unpinged_text === 'hi @' . $bob_name && $unpinged === array());
$id = THChatMessage::insert(array('uid' => 2, 'html' => 'hey <a class="thchat-mention thchat-user-3" data-name="' . $bob_name . '">@' . $bob_name . '</a> @everyone', 'raw' => 'hey @' . $bob_name . ' @everyone'));
THChatDiscord::push('send', $id);
$posts = requests('POST');
$post = end($posts);
check('the webhook pings only that member', $post['body']['content'] === 'hey <@' . $BOB['id'] . '> @everyone' && $post['body']['allowed_mentions'] === array('parse' => array(), 'users' => array($BOB['id'])), $post['body']);
$id = THChatMessage::insert(array('uid' => 2, 'html' => 'no mentions', 'raw' => 'no mentions'));
THChatDiscord::push('send', $id);
$posts = requests('POST');
$post = end($posts);
check('without mentions nobody is pinged', $post['body']['allowed_mentions'] === array('parse' => array()), $post['body']);

echo "# the add-on: chat events reach the bridge\n";
// What the chat API and THChat::post() do after saving: tell the add-ons, which queue the push.
$sent = function ($id) {
	THChat::message_event('message', $id);
	THChat::run_deferred();
	return (bool)DB::result_first("SELECT id FROM %t WHERE message_id=%d AND direction='out'", array('th_chat_discord', $id));
};
$typed = THChatMessage::insert(array('uid' => 2, 'html' => 'typed in the chat', 'raw' => 'typed in the chat'));
check('a typed message is sent after the response', $sent($typed));
$thread = THChat::post(array('uid' => 2, 'type' => 'bot', 'source' => 'thread', 'html' => 'New thread: x'));
THChat::run_deferred();
check('a thread notice (th_chat_threadnotice) is sent', is_int($thread) && DB::result_first("SELECT id FROM %t WHERE message_id=%d AND direction='out'", array('th_chat_discord', $thread)));
$before = count(requests());
$private = THChatMessage::insert(array('uid' => 2, 'to_uid' => 3, 'html' => 'private', 'raw' => 'private', 'unread' => 1));
$from_discord = THChatMessage::insert(array('uid' => 2, 'html' => 'came from Discord', 'source' => 'discord'));
check('private messages and what came from Discord are not sent', !$sent($private) && !$sent($from_discord) && count(requests()) == $before);
$other_addon = THChat::post(array('uid' => 2, 'type' => 'bot', 'source' => 'other', 'html' => 'another add-on'));
THChat::run_deferred();
check('an add-on the bridge has never heard of is sent', is_int($other_addon) && DB::result_first("SELECT id FROM %t WHERE message_id=%d AND direction='out'", array('th_chat_discord', $other_addon)));
$kept_here = THChat::post(array('uid' => 2, 'type' => 'bot', 'source' => 'other', 'forum_only' => true, 'html' => 'for the forum alone'));
THChat::run_deferred();
check('a forum-only message stays here', is_int($kept_here) && !DB::result_first("SELECT id FROM %t WHERE message_id=%d AND direction='out'", array('th_chat_discord', $kept_here)));
THChatMessage::update($typed, array('html' => 'typed and edited', 'raw' => 'typed and edited', 'edit_time' => TIMESTAMP, 'edit_uid' => 2));
THChat::message_event('edit', $typed);
THChat::run_deferred();
check('an edit follows', count(requests('PATCH')) == 2);
THChatMessage::update($typed, array('deleted' => 1));
THChat::message_event('delete', $typed);
THChat::run_deferred();
check('a delete follows', count(requests('DELETE')) == 2);
$config['enabled'] = 0;
$before = count(requests());
check('bridge off: nothing is sent', !$sent(THChatMessage::insert(array('uid' => 2, 'html' => 'bridge off', 'raw' => 'bridge off'))) && count(requests()) == $before);
$config['enabled'] = 1;

echo "# reminders to link Discord\n";
// uid 1 (admin) has no linked Discord account; alice (2) and bob (3) do. bob sends the reminders.
DB::query("DELETE FROM %t", array('th_chat_discord_reminder'));
$config['reminder_days'] = 7;
$reminders = function ($uid) {
	return DB::fetch_all("SELECT * FROM %t WHERE to_uid=%d AND uid=%d AND source='discord' AND type='bot' AND id>%d ORDER BY id", array('th_chat_message', $uid, THChat::bot_uid('discord'), $GLOBALS['reminder_start']));
};
check('the add-on has its own bot, "Discord", which sends the reminders', THChat::bot_uid('discord') > THChatBot::BASE && THChatDiscord::reminder_sender($config) === THChat::bot_uid('discord'));
$GLOBALS['reminder_start'] = intval(DB::result_first("SELECT MAX(id) FROM %t", array('th_chat_message')));
$type_as = function ($uid, $text) {
	$id = THChatMessage::insert(array('uid' => $uid, 'html' => $text, 'raw' => $text));
	THChat::message_event('message', $id);
	THChat::run_deferred();
	return $id;
};
$type_as(1, 'hello, I have no Discord');
$got = $reminders(1);
check('an unlinked member gets a private chat message from the sender', count($got) == 1 && strpos($got[0]['html'], 'href="home.php?mod=spacecp&amp;ac=account"') !== false && $got[0]['unread'] == 1, $got);
check('the reminder is not sent to Discord', $got && !DB::result_first("SELECT id FROM %t WHERE message_id=%d AND direction='out'", array('th_chat_discord', $got[0]['id'])));
$type_as(1, 'hello again');
check('not again within the interval', count($reminders(1)) == 1);
DB::query("UPDATE %t SET sent_at=sent_at-%d WHERE uid=1", array('th_chat_discord_reminder', 8 * 86400));
$type_as(1, 'a week later');
check('again after the interval', count($reminders(1)) == 2);
DB::query("UPDATE %t SET sent_at=0, sent_count=%d WHERE uid=1", array('th_chat_discord_reminder', THChatDiscord::MAX_REMINDERS));
$type_as(1, 'much later');
check('no more after ' . THChatDiscord::MAX_REMINDERS . ' reminders', count($reminders(1)) == 2);
$type_as(2, 'alice is linked');
check('a linked member is never reminded', !$reminders(2) && !DB::result_first("SELECT uid FROM %t WHERE uid=2", array('th_chat_discord_reminder')));
DB::query("DELETE FROM %t", array('th_chat_discord_reminder'));
$id = THChatMessage::insert(array('uid' => 1, 'to_uid' => 2, 'html' => 'a private message', 'raw' => 'a private message', 'unread' => 1));
THChat::message_event('message', $id);
check('private messages don\'t trigger it', !DB::result_first("SELECT uid FROM %t WHERE uid=1", array('th_chat_discord_reminder')));
$admin_settings = DB::result_first("SELECT settings FROM %t WHERE uid=1", array('th_chat_user'));
$group = THChatDiscordDM::settings_group(1);
check('an unlinked member can switch the reminders off in the chat settings', $group && array_column($group['rows'], 'default', 'key') === array('link_reminder' => '1') && $group['link'][0] === THChatDiscord::LINK_PAGE, $group);
THChatMessage::save_user(1, array('settings' => json_encode(array('addons' => array('th_chat_discord' => array('link_reminder' => '0'))))));
DB::query("DELETE FROM %t", array('th_chat_discord_reminder'));
$type_as(1, 'please stop');
check('switched off: no reminder', count($reminders(1)) == 2 && !DB::result_first("SELECT uid FROM %t WHERE uid=1", array('th_chat_discord_reminder')));
DB::update('th_chat_user', array('settings' => (string)$admin_settings), 'uid=1');

echo "# the Discord icon after names, and the member menu\n";
$badges = THChat::badges(array(1, 2, 3));
check('linked members get the Discord icon after their name', isset($badges[2], $badges[3]) && !isset($badges[1]) && strpos($badges[2], 'th_chat_discord/static/discord.svg') !== false && strpos($badges[2], 'title="' . lang('plugin/th_chat_discord', 'badge_linked') . '"') !== false, $badges);
$menu = THChat::member_menu(1, 1);
check('your own menu, not linked: a link to link Discord', count($menu) == 1 && $menu[0]['url'] === THChatDiscord::LINK_PAGE && $menu[0]['icon'] === 'source/plugin/th_chat_discord/static/discord.svg', $menu);
check('nothing in other members\' menus, or once linked', THChat::member_menu(1, 2) === array() && THChat::member_menu(2, 2) === array());
$config['reminder_days'] = 0;
$type_as(1, 'reminders off');
check('0 days: no reminders', count($reminders(1)) == 2);
$config['reminder_days'] = 7;
$config['channel_id'] = '';
check('no reminders while Discord messages can\'t come in', THChatDiscord::remind_to_link(array('uid' => 1)) === 0);
$config['channel_id'] = $CHANNEL;
DB::query("DELETE FROM %t", array('th_chat_discord_reminder'));
DB::query("DELETE FROM %t WHERE id>%d AND (to_uid=1 OR uid IN (1,2))", array('th_chat_message', $GLOBALS['reminder_start']));
$config['reminder_days'] = 0;

echo "# outbound rate limit\n";
fake('/_fail', array('status' => 429, 'retry_after' => 20, 'count' => 2, 'match' => 'POST'));
$id3 = THChatMessage::insert(array('uid' => 2, 'html' => 'rate limited', 'raw' => 'rate limited'));
$before = count(requests());
check('429 on send fails', THChatDiscord::push('send', $id3) === false);
$s = state();
check('429 retry_after pauses sending', $s['push_paused_until'] >= time() + 19 && strpos($s['push_error'], '429') !== false, $s);
$before = count(requests());
check('while paused, nothing is sent', THChatDiscord::push('send', $id3) === false && count(requests()) == $before);
fake('/_fail', array());
set_state(array('push_paused_until' => 0));
check('the admin test message clears the pause', THChatDiscord::test_webhook('test') === '' && state()['push_error'] === '');

// ---- inbound ----

echo "# inbound: first run\n";
fake('/_messages', array('messages' => array(msg($ALICE, 'old message 1'), msg($ALICE, 'old message 2'))));
$count = chat_count();
$result = THChatDiscord::pull('test');
check('first run only stores the newest id', $result['status'] == 'started' && chat_count() == $count, $result);
$get = requests('GET');
check('first run asks for 1 message, with the bot token', end($get)['query'] == array('limit' => '1') && end($get)['headers']['authorization'] === 'Bot test-token', end($get));
$first_cursor = state()['last_discord_id'];
check('cursor is the newest message', $first_cursor === (string)$sequence && state()['channel_id'] === $CHANNEL, state());
check('next pull is scheduled', state()['next_pull_at'] >= time() + 9);
check('not due yet: no request', THChatDiscord::pull('test')['status'] == 'wait');

echo "# inbound: import\n";
$incoming = array();
$incoming['linked'] = msg($ALICE, "hi <@900000000000000003> and <@900000000000000099>, see https://example.com/a?b=1&c=2. http://plain.example <:pepe:123456>", array('mentions' => array($BOB, $STRANGER)));
$incoming['xss'] = msg($ALICE, '<script>alert(1)</script> "quotes" \'single\' <img src=x onerror=alert(1)>');
$incoming['bot'] = msg($BOT, 'I am a bot');
// What our own webhook posts shows up in the channel too.
$incoming['own'] = msg(array('id' => '222222222222222222', 'username' => 'alice', 'bot' => true), 'hello from the forum', array('webhook_id' => '222222222222222222'));
$incoming['system'] = msg($ALICE, '', array('type' => 7));
$incoming['unlinked'] = msg($STRANGER, 'who am I');
$incoming['files'] = msg($ALICE, '', array(
	'attachments' => array(
		array('id' => '1', 'filename' => 'cat.png', 'content_type' => 'image/png', 'url' => 'https://cdn.discordapp.com/attachments/1/2/cat.png', 'proxy_url' => 'https://media.discordapp.net/attachments/1/2/cat.png'),
		array('id' => '2', 'filename' => 'notes.txt', 'content_type' => 'text/plain', 'url' => 'https://cdn.discordapp.com/attachments/1/3/notes.txt', 'proxy_url' => 'https://media.discordapp.net/attachments/1/3/notes.txt'),
	),
	'embeds' => array(
		array('type' => 'image', 'url' => 'http://tracker.example/pixel.png', 'thumbnail' => array('url' => 'http://tracker.example/pixel.png', 'proxy_url' => 'https://images-ext-1.discordapp.net/external/abc/pixel.png')),
		array('type' => 'rich', 'image' => array('url' => 'https://tracker.example/x.png', 'proxy_url' => 'http://not-https.example/x.png')),
	),
));
$incoming['reply'] = msg($BOB, 'replying', array('type' => 19, 'message_reference' => array('message_id' => $outbound_discord_id), 'referenced_message' => array('id' => $outbound_discord_id, 'content' => 'edited *text*', 'author' => array('id' => '222222222222222222', 'username' => 'alice', 'bot' => true), 'webhook_id' => '222222222222222222')));
fake('/_messages', array('messages' => array_values($incoming)));
set_state(array('next_pull_at' => 0));
$getsbefore = count(requests('GET'));
$result = THChatDiscord::pull('test');
check('page 1: fetch_limit 3 per request, at most 2 requests', $result['status'] == 'ok' && count(requests('GET')) - $getsbefore == 2, array($result, count(requests('GET')) - $getsbefore));
check('more pages waiting: the next pull may run right away', state()['next_pull_at'] <= time(), state());
$r2 = THChatDiscord::pull('test');
check('the next pull imports the rest', $r2['status'] == 'ok', $r2);
check('our own webhook messages are skipped', bridge_row($incoming['own']['id'])['skip_reason'] === 'webhook' && !chat_row($incoming['own']['id']), bridge_row($incoming['own']['id']));
check('cursor at the newest message', state()['last_discord_id'] === (string)$sequence, state());

$row = chat_row($incoming['linked']['id']);
check('linked author posts as the forum member', $row && $row['uid'] == 2 && $row['source'] === 'discord' && $row['to_uid'] == 0, $row);
check('mention of a linked member becomes a mention link', strpos($row['html'], 'thchat-user-3') !== false && strpos($row['html'], '@bob') !== false, $row['html']);
check('mention of an unlinked user is plain text', strpos($row['html'], '@Stranger &lt;b&gt;') !== false, $row['html']);
check('https link is clickable, & escaped', strpos($row['html'], '<a href="https://example.com/a?b=1&amp;c=2" target="_blank" rel="nofollow noopener noreferrer">') !== false && strpos($row['html'], 'c=2</a>.') !== false, $row['html']);
check('http link is not linked', strpos($row['html'], 'http://plain.example') !== false && strpos($row['html'], 'href="http://plain') === false, $row['html']);
check('custom emoji as :name:', strpos($row['html'], ':pepe:') !== false, $row['html']);
$row = chat_row($incoming['xss']['id']);
check('content is escaped as text', $row && strpos($row['html'], '<script') === false && strpos($row['html'], '<img') === false && strpos($row['html'], '&lt;script&gt;') !== false && strpos($row['html'], '&quot;quotes&quot;') !== false && strpos($row['html'], '&#039;single&#039;') !== false, $row ? $row['html'] : null);
check('bots are skipped', bridge_row($incoming['bot']['id'])['skip_reason'] === 'bot' && !chat_row($incoming['bot']['id']));
check('system messages are skipped', bridge_row($incoming['system']['id'])['skip_reason'] === 'type');
check('unlinked authors are skipped when that is set', bridge_row($incoming['unlinked']['id'])['skip_reason'] === 'unlinked' && !chat_row($incoming['unlinked']['id']));
$row = chat_row($incoming['files']['id']);
check('image attachment uses proxy_url', $row && strpos($row['html'], 'src="https://media.discordapp.net/attachments/1/2/cat.png"') !== false && strpos($row['html'], 'cdn.discordapp.com/attachments/1/2/cat.png') === false, $row ? $row['html'] : null);
check('other attachments are links', strpos($row['html'], 'href="https://cdn.discordapp.com/attachments/1/3/notes.txt"') !== false);
check('embed image uses proxy_url, never the original URL', strpos($row['html'], 'images-ext-1.discordapp.net/external/abc/pixel.png') !== false && strpos($row['html'], 'tracker.example') === false && strpos($row['html'], 'not-https') === false, $row['html']);
$row = chat_row($incoming['reply']['id']);
$replied_id = intval(DB::result_first("SELECT message_id FROM %t WHERE discord_id=%s", array('th_chat_discord', $outbound_discord_id)));
check('a reply to a forum message is a reply to it and notifies its author', $row && $row['uid'] == 3 && $replied_id > 0 && $row['reply_id'] == $replied_id && $row['reply_uid'] == 2 && strpos($row['html'], '[quota]') === false, $row);

echo "# inbound: no duplicates\n";
$count = chat_count();
set_state(array('last_discord_id' => $first_cursor, 'next_pull_at' => 0));
THChatDiscord::pull('test');
set_state(array('next_pull_at' => 0));
THChatDiscord::pull('test');
check('re-reading the same messages imports nothing', chat_count() == $count, array(chat_count(), $count));
check('each Discord message is stored once', intval(DB::result_first("SELECT COUNT(*) FROM %t WHERE discord_id=%s", array('th_chat_discord', $incoming['linked']['id']))) == 1);
$result = THChatDiscord::import($incoming['linked'], $config);
check('importing a known message again reports a duplicate', $result === 'duplicate', $result);

echo "# inbound: chat rules\n";
THChatMessage::save_user(3, array('ban_until' => TIMESTAMP + 3600));
$banned = msg($BOB, 'I am banned');
DB::update('common_member', array('groupid' => 4), 'uid=2');
$group = msg($ALICE, 'my group is banned');
$censored = msg($ALICE, 'this has a forbiddenword in it');
$replaced = msg($ALICE, 'oh darnit');
$toolong = msg($ALICE, str_repeat('long ', 41));
$mention_ok = msg($ALICE, '<@900000000000000003> short', array('mentions' => array($BOB)));
$results = array();
foreach (array('banned' => $banned, 'group' => $group) as $k => $x) {
	$results[$k] = THChatDiscord::import($x, $config);
}
DB::update('common_member', array('groupid' => $alice_group), 'uid=2');
foreach (array('censored' => $censored, 'replaced' => $replaced, 'toolong' => $toolong, 'mention_ok' => $mention_ok) as $k => $x) {
	$results[$k] = THChatDiscord::import($x, $config);
}
THChatMessage::save_user(3, array('ban_until' => 0));
check('chat-banned member is skipped', $results['banned'] === 'banned', $results);
check('member of a banned group (4/5/6) is skipped', $results['group'] === 'banned', $results);
check('banned word: skipped', $results['censored'] === 'censored', $results);
$row = chat_row($replaced['id']);
check('replaced word: filtered', $results['replaced'] === 'imported' && strpos($row['html'], 'darnit') === false && strpos($row['html'], '***') !== false, $row);
check('longer than max_length: skipped', $results['toolong'] === 'too_long', $results);
check('length counts a mention as @name, not <@id>', $results['mention_ok'] === 'imported', $results);

echo "# inbound: the Discord bot posts for unlinked users\n";
$config['unlinked_messages'] = 1;
$relayed = msg($STRANGER + array('avatar' => str_repeat('a', 32)), 'hello from <b>discord</b>');
$result = THChatDiscord::import($relayed, $config);
$row = chat_row($relayed['id']);
check('posted by the Discord bot under their Discord name and picture', $result === 'imported' && $row['uid'] == THChat::bot_uid('discord') && $row['as_name'] === 'Stranger <b>' && $row['as_avatar'] === 'https://cdn.discordapp.com/avatars/' . $STRANGER['id'] . '/' . str_repeat('a', 32) . '.png?size=64' && $row['html'] === 'hello from &lt;b&gt;discord&lt;/b&gt;', $row);
$shown = null;
foreach ((new THChatMessage())->fetch_messages(1, 0, 0, 20) as $fetched) {
	if ($fetched['id'] == $row['id']) {
		$shown = (new THChatMessage())->message($fetched, 1, false);
	}
}
check('the chat shows their name and picture, with the bot\'s icon after the name', $shown && $shown['name'] === 'Stranger <b>' && $shown['avatar'] === $row['as_avatar'] && $shown['via'] === array('name' => 'Discord', 'icon' => 'source/plugin/th_chat_discord/static/discord.svg'), $shown);
$plain = THChatDiscord::import(msg(array('id' => '900000000000000123', 'username' => 'noavatar'), 'hi'), $config);
check('no Discord avatar: Discord\'s default picture', $plain === 'imported' && strpos(DB::result_first("SELECT as_avatar FROM %t ORDER BY id DESC LIMIT 1", array('th_chat_message')), 'https://cdn.discordapp.com/embed/avatars/') === 0);
$config['unlinked_messages'] = 0;

echo "# client data\n";
$chat_messages = new THChatMessage();
$mention_row = DB::fetch_first("SELECT n.*,m.username AS name,g.color,'' AS edit_name FROM %t n LEFT JOIN %t m ON m.uid=n.uid LEFT JOIN %t g ON g.groupid=m.groupid WHERE n.id=%d", array('th_chat_message', 'common_member', 'common_usergroup', chat_row($incoming['linked']['id'])['id']));
$data = $chat_messages->message($mention_row, 1, true);
check('message() gives Discord messages the add-on\'s label', $data['tag'] === 'source' && $data['tagLabel'] !== '' && $data['tagColor'] === '#5865F2' && $data['source'] === 'discord', $data);
check('Discord messages are not editable in the forum', $data['canEdit'] === false && !isset($data['raw']), $data);
check('mentioned member gets the mention flag', $chat_messages->message($mention_row, 3, false)['mention'] === true);

echo "# backoff and lock\n";
set_state(array('next_pull_at' => 0, 'pull_fail_count' => 0));
fake('/_fail', array('status' => 429, 'retry_after' => 30, 'count' => 2, 'match' => 'GET'));
$result = THChatDiscord::pull('test');
$s = state();
check('429: the pull fails', $result['status'] == 'error', $result);
check('429: next_pull_at honours retry_after', $s['next_pull_at'] >= time() + 30 - 1 && $s['pull_fail_count'] == 1 && strpos($s['pull_error'], '429') !== false, $s);
check('429: last_pull_at recorded', $s['last_pull_at'] >= time() - 2, $s);
check('429: lock released', $s['pull_lock_until'] == 0, $s);
$before = count(requests());
check('during backoff: no request at all', THChatDiscord::pull('test')['status'] == 'wait' && count(requests()) == $before);
fake('/_fail', array('status' => 429, 'retry_after' => 0.3, 'count' => 1, 'match' => 'GET'));
set_state(array('next_pull_at' => 0));
$before = count(requests('GET'));
$result = THChatDiscord::pull('test');
check('a short 429 is waited out once and retried', $result['status'] == 'ok' && count(requests('GET')) - $before == 2 && state()['pull_fail_count'] == 0, array($result, count(requests('GET')) - $before));
fake('/_fail', array('status' => 500, 'count' => 3, 'match' => 'GET'));
$delays = array();
for ($i = 0; $i < 3; $i++) {
	set_state(array('next_pull_at' => 0));
	THChatDiscord::pull('test');
	$delays[] = state()['next_pull_at'] - time();
}
check('exponential backoff on repeated errors', $delays[0] < $delays[1] && $delays[1] < $delays[2] && $delays[0] >= 19, $delays);
$config['bot_token'] = 'wrong-token';
set_state(array('next_pull_at' => 0, 'pull_fail_count' => 0));
THChatDiscord::pull('test');
$s = state();
check('401 (bad token): wait at least 10 minutes', $s['next_pull_at'] >= time() + 599 && strpos($s['pull_error'], '401') !== false, $s);
$config['bot_token'] = 'test-token';
set_state(array('next_pull_at' => 0, 'pull_lock_until' => time() + 60));
$before = count(requests());
check('while locked, a second pull does nothing (even forced)', THChatDiscord::pull('test')['status'] == 'busy' && THChatDiscord::pull('test', true)['status'] == 'busy' && count(requests()) == $before);
set_state(array('pull_lock_until' => time() - 1));
check('an expired lock is taken over', THChatDiscord::pull('test')['status'] == 'ok' && state()['pull_lock_until'] == 0);
// Two processes racing for the lock: exactly one wins.
$wins = 0;
set_state(array('pull_lock_until' => 0));
$now = time();
foreach (array(1, 2) as $i) {
	DB::query("UPDATE %t SET pull_lock_until=%d WHERE id=1 AND pull_lock_until<%d", array('th_chat_discord_state', $now + 90, $now));
	$wins += DB::affected_rows();
}
check('the lock is atomic (one winner)', $wins == 1);
set_state(array('pull_lock_until' => 0));
check('a new channel starts again without importing history', (function () use (&$config) {
	$config['channel_id'] = '333333333333333333';
	set_state(array('next_pull_at' => 0));
	$count = chat_count();
	$result = THChatDiscord::pull('test');
	$ok = $result['status'] == 'started' && chat_count() == $count && state()['channel_id'] === '333333333333333333';
	$config['channel_id'] = '111111111111111111';
	return $ok;
})());

echo "# presence: the Gateway client\n";
$GUILD = '900000000000000500';
$result = THChatDiscordGateway::statuses('test-token', $GUILD, array('900000000000000002', '900000000000000003', '900000000000000004', '900000000000000005', '900000000000000006'));
check('online, idle and dnd; offline members and strangers left out', $result['ok'] && $result['statuses'] === array('900000000000000002' => 'online', '900000000000000003' => 'idle', '900000000000000004' => 'dnd'), $result);
$many = array('900000000000000002');
for ($i = 1; $i <= 250; $i++) {
	$many[] = (string)(800000000000000000 + $i);
}
$result = THChatDiscordGateway::statuses('test-token', $GUILD, $many);
check('more than 100 members: asked in batches', $result['ok'] && $result['statuses'] === array('900000000000000002' => 'online'), $result);
$result = THChatDiscordGateway::statuses('no-intents', $GUILD, array('900000000000000002'));
check('intents not switched on: close code 4014', !$result['ok'] && $result['close_code'] == 4014, $result);
$result = THChatDiscordGateway::statuses('wrong-token', $GUILD, array('900000000000000002'));
check('a bad token: close code 4004', !$result['ok'] && $result['close_code'] == 4004, $result);
$result = THChatDiscordGateway::statuses('test-token', '900000000000000501', array('900000000000000002'));
check('the bot is not in that server: an error', !$result['ok'] && strpos($result['error'], 'not in the Discord server') !== false, $result);
$result = THChatDiscordGateway::statuses('test-token', $GUILD, array());
check('nobody to ask: nothing to do', $result['ok'] && $result['statuses'] === array());

echo "# presence: snapshot and online list\n";
$reset_presence = function () {
	global $_G;
	DB::query("DELETE FROM %t", array('th_chat_discord_presence'));
	savecache(THChatDiscord::PRESENCE_CACHE, array());
	$_G['cache'][THChatDiscord::PRESENCE_CACHE] = array();
};
$reset_presence();
$config['presence_interval'] = 0;
check('off by default: no snapshot, nobody listed', THChatDiscord::presence_snapshot()['status'] == 'off' && THChatDiscord::online_statuses() === array());
$config['presence_interval'] = 10;
// Alice (uid 2) and Bob (uid 3) are linked; the fake Gateway has them online and idle.
DB::query("DELETE FROM %t WHERE uid IN (2,3)", array('th_chat_online'));
$snapshot = THChatDiscord::presence_snapshot();
check('snapshot: linked members online on Discord are saved', $snapshot['status'] == 'ok' && $snapshot['count'] == 2 && THChatDiscord::online_statuses() === array(2 => 'online', 3 => 'idle'), array($snapshot, THChatDiscord::online_statuses()));
$meta = THChatDiscord::presence_meta();
check('the channel\'s server is remembered', $meta['guild_id'] === $GUILD && $meta['channel_id'] === $CHANNEL && $meta['error'] === '', $meta);
check('the next snapshot waits for the interval', THChatDiscord::presence_snapshot()['status'] == 'wait');
check('the add-on hands them to the chat', THChat::online_members() === array(2 => array('source' => 'discord', 'status' => 'online'), 3 => array('source' => 'discord', 'status' => 'idle')), THChat::online_members());
$list = THChatOnline::get_list(THChatDiscord::chat_config(), 0, 0);
$listed = array();
foreach ($list['items'] as $item) {
	$listed[$item['uid']] = $item;
}
check('the online list has them, with the Discord icon and status', isset($listed[2]['via'], $listed[3]['via']) && $listed[2]['via']['status'] == 'online' && $listed[3]['via']['status'] == 'idle' && $listed[2]['via']['icon'] === 'source/plugin/th_chat_discord/static/discord.svg' && $listed[2]['via']['label'] !== '', isset($listed[2]) ? $listed[2] : $list);
check('and counts them', THChatOnline::count_online(THChatDiscord::chat_config()) == $list['total'] && $list['total'] >= 2, array(THChatOnline::count_online(THChatDiscord::chat_config()), $list['total']));
$config['bot_token'] = 'no-intents';
$snapshot = THChatDiscord::presence_snapshot(true);
$config['bot_token'] = 'test-token';
check('intents missing: the admin is told how to fix it, the last list stays', $snapshot['status'] == 'error' && $snapshot['error'] === lang('plugin/th_chat_discord', 'presence_intents_missing') && THChatDiscord::online_statuses() === array(2 => 'online', 3 => 'idle'), $snapshot);
DB::query("UPDATE %t SET seen_at=%d", array('th_chat_discord_presence', time() - 3 * 600));
check('a snapshot older than two intervals is not shown', THChatDiscord::online_statuses() === array());
$config['presence_interval'] = 0;
$reset_presence();

echo "# DMs: settings\n";
require_once libfile('class/THChatDiscordDM', 'plugin/th_chat_discord');
$CLOSED = '900000000000000088';
$saved_settings = array();
foreach (array(2, 3, 4, 5) as $member) {
	$saved_settings[$member] = DB::result_first("SELECT settings FROM %t WHERE uid=%d", array('th_chat_user', $member));
}
$dm_settings = function ($uid, $values) {
	THChatMessage::save_user($uid, array('settings' => json_encode(array('addons' => array('th_chat_discord' => $values)))));
};
$dm_reset = function () {
	DB::query("DELETE FROM %t", array('th_chat_discord_dm'));
	DB::query("DELETE FROM %t", array('th_chat_discord_dm_user'));
	savecache(THChatDiscordDM::META_CACHE, array());
	global $_G;
	$_G['cache'][THChatDiscordDM::META_CACHE] = array();
};
$dm_posts = function () {
	return array_values(array_filter(requests('POST'), function ($request) {
		return strpos($request['path'], '/api/v10/channels/7') === 0;
	}));
};
$queued = function ($uid) {
	return DB::fetch_all("SELECT * FROM %t WHERE uid=%d ORDER BY id", array('th_chat_discord_dm', $uid));
};
DB::insert('common_member_account', array('uid' => 4, 'atype' => $ATYPE, 'account' => $CLOSED, 'bindname' => 'closed_dc'));
DB::query("DELETE FROM %t WHERE uid IN (2,3,4,5)", array('th_chat_online'));
$dm_reset();
$config['dm_enabled'] = 0;
check('DMs off: no settings group', THChatDiscordDM::settings_group(3) === null);
$config['dm_enabled'] = 1;
$group = THChatDiscordDM::settings_group(3);
check('a linked member gets four switches', $group && array_column($group['rows'], 'default', 'key') === array('dm_chat' => '1', 'dm_preview' => '0', 'dm_pm' => '0', 'dm_notice' => '0'), $group);
$group = THChatDiscordDM::settings_group(5);
check('an unlinked member gets a link to link Discord', $group && empty($group['rows']) && $group['link'][0] === THChatDiscord::LINK_PAGE, $group);
$groups = THChat::addon_settings(3);
check('the chat\'s settings panel gets them', isset($groups['th_chat_discord']['rows']['dm_chat']['choices']['1']), $groups);

echo "# DMs: private chat messages\n";
$dm_settings(3, array());
THChatDiscordDM::on_private_message(array('uid' => 2, 'to_uid' => 3, 'type' => 'message', 'html' => 'secret <b>hi</b>'));
$rows = $queued(3);
check('a private message is queued for the receiver, without its text by default', count($rows) == 1 && $rows[0]['kind'] === 'chat' && $rows[0]['from_uid'] == 2 && $rows[0]['preview'] === '', $rows);
$dm_settings(3, array('dm_preview' => '1'));
THChatDiscordDM::on_private_message(array('uid' => 2, 'to_uid' => 3, 'type' => 'message', 'html' => 'second <b>one</b>'));
$rows = $queued(3);
check('with "show the message" on, its text', count($rows) == 2 && $rows[1]['preview'] === 'second one', $rows);
$dm_settings(4, array('dm_chat' => '0'));
THChatDiscordDM::on_private_message(array('uid' => 2, 'to_uid' => 4, 'type' => 'message', 'html' => 'x'));
check('switched off: nothing queued', !$queued(4));
THChatDiscordDM::on_private_message(array('uid' => 2, 'to_uid' => 5, 'type' => 'message', 'html' => 'x'));
check('unlinked receiver: nothing queued', !$queued(5));
$before = count($dm_posts());
$sent = THChatDiscordDM::run();
$posts = $dm_posts();
$post = end($posts);
$alice_name = DB::result_first("SELECT username FROM %t WHERE uid=2", array('common_member'));
check('one summary DM', $sent == 1 && count($posts) == $before + 1, $sent);
check('it names the sender, shows the text asked for, and links into that private chat', strpos($post['body']['content'], $alice_name) !== false && strpos($post['body']['content'], ': second one') !== false && strpos($post['body']['content'], 'secret') === false && strpos($post['body']['content'], 'plugin.php?id=th_chat:chat_full#private-2') !== false, $post['body']['content']);
check('nobody is pinged', $post['body']['allowed_mentions'] === array('parse' => array()));
check('the DM channel was opened for that Discord user', (function () use ($BOB) {
	foreach (requests('POST') as $request) {
		if ($request['path'] == '/api/v10/users/@me/channels' && $request['body']['recipient_id'] === $BOB['id']) {
			return true;
		}
	}
	return false;
})());
check('the queue is empty and the channel kept', !$queued(3) && DB::result_first("SELECT channel_id FROM %t WHERE uid=3", array('th_chat_discord_dm_user', 3)) === '7' . substr($BOB['id'], -17));
THChatDiscordDM::on_private_message(array('uid' => 2, 'to_uid' => 3, 'type' => 'message', 'html' => 'third'));
check('at most one DM per member every 5 minutes', THChatDiscordDM::run() == 0 && count($queued(3)) == 1);
DB::update('th_chat_discord_dm_user', array('last_sent' => time() - 400), DB::field('uid', 3));
DB::insert('th_chat_online', array('uid' => 3, 'invisible' => 0, 'lastactivity' => time()), false, true);
check('with the chat open: nothing sent, the queue dropped', THChatDiscordDM::run() == 0 && !$queued(3) && count($dm_posts()) == count($posts));
DB::query("DELETE FROM %t WHERE uid=3", array('th_chat_online'));

echo "# DMs: closed DMs and rate limits\n";
$dm_settings(4, array());
THChatDiscordDM::on_private_message(array('uid' => 2, 'to_uid' => 4, 'type' => 'message', 'html' => 'x'));
THChatDiscordDM::run();
$closed = DB::fetch_first("SELECT * FROM %t WHERE uid=4", array('th_chat_discord_dm_user'));
check('DMs closed (50007): the member is marked, the queue dropped', $closed && $closed['closed_at'] > 0 && !$queued(4), $closed);
check('and their settings say why', THChatDiscordDM::settings_group(4)['note'] === lang('plugin/th_chat_discord', 'dm_closed_note'));
THChatDiscordDM::on_private_message(array('uid' => 2, 'to_uid' => 4, 'type' => 'message', 'html' => 'y'));
$count = count($dm_posts());
THChatDiscordDM::run();
check('no tries while marked', count($dm_posts()) == $count && !$queued(4));
DB::update('th_chat_discord_dm_user', array('last_sent' => 0), DB::field('uid', 3));
THChatDiscordDM::on_private_message(array('uid' => 2, 'to_uid' => 3, 'type' => 'message', 'html' => 'z'));
fake('/_fail', array('status' => 429, 'retry_after' => 30, 'count' => 1, 'match' => 'POST'));
THChatDiscordDM::run();
$meta = THChatDiscordDM::meta();
check('a 429 pauses the DMs and keeps the queue', $meta['paused_until'] > time() && count($queued(3)) == 1, $meta);
check('while paused nothing is sent', THChatDiscordDM::run() == 0);
$meta['paused_until'] = 0;
savecache(THChatDiscordDM::META_CACHE, $meta);
$_G['cache'][THChatDiscordDM::META_CACHE] = $meta;
check('then it goes out', THChatDiscordDM::run() == 1 && !$queued(3));

echo "# DMs: forum PMs and notifications\n";
$dm_reset();
$dm_settings(3, array('dm_pm' => '1', 'dm_notice' => '1'));
$bob_newpm = intval(DB::result_first("SELECT newpm FROM %t WHERE uid=3", array('common_member')));
DB::insert('home_notification', array('uid' => 3, 'type' => 'system', 'new' => 1, 'note' => 'an <b>old</b> one', 'dateline' => time()));
THChatDiscordDM::collect();
check('the first look only notes where things stand', !$queued(3) && DB::result_first("SELECT watching FROM %t WHERE uid=3", array('th_chat_discord_dm_user')) == 1);
DB::update('common_member', array('newpm' => $bob_newpm + 2), DB::field('uid', 3));
$notice_id = DB::insert('home_notification', array('uid' => 3, 'type' => 'system', 'new' => 1, 'note' => 'Your thread got a <a href="x">reply</a>', 'dateline' => time()), true);
$sent = THChatDiscordDM::run();
$posts = $dm_posts();
$post = end($posts);
check('new forum PMs and notifications go out in one DM', $sent == 1 && strpos($post['body']['content'], lang('plugin/th_chat_discord', 'dm_pm_line', array('count' => 2))) !== false && strpos($post['body']['content'], 'Your thread got a reply') !== false && strpos($post['body']['content'], 'old') === false, $post['body']['content']);
check('with links to the inbox and the notifications', strpos($post['body']['content'], 'home.php?mod=space&do=pm') !== false && strpos($post['body']['content'], 'home.php?mod=space&do=notice') !== false);
DB::update('common_member', array('newpm' => $bob_newpm), DB::field('uid', 3));
DB::query("DELETE FROM %t WHERE uid=3 AND type='system' AND note IN (%n)", array('home_notification', array('an <b>old</b> one', 'Your thread got a <a href="x">reply</a>')));

$config['dm_enabled'] = 0;
$dm_reset();
foreach ($saved_settings as $member => $value) {
	if ($value === false || $value === null) {
		DB::delete('th_chat_user', DB::field('uid', $member));
	} else {
		DB::update('th_chat_user', array('settings' => $value), DB::field('uid', $member));
	}
}

echo "# cron\n";
// Registered by Discuz when the plugin is installed or upgraded (cron_create()).
$cron = DB::fetch_first("SELECT * FROM %t WHERE filename=%s", array('common_cron', 'th_chat_discord:cron_th_chat_discord.php'));
check('plugin cron registered', $cron && $cron['type'] == 'plugin' && $cron['minute'] === "0\t5\t10\t15\t20\t25\t30\t35\t40\t45\t50\t55", $cron);
DB::update('common_cron', array('available' => 1, 'nextrun' => time() + 300), DB::field('cronid', $cron['cronid']));
THChatDiscord::cron();
$next = DB::result_first("SELECT nextrun FROM %t WHERE cronid=%d", array('common_cron', $cron['cronid']));
check('cron moves its next run to the next minute', $next > time() && $next <= time() + 60, $next - time());

// ---- clean up ----
DB::delete('common_member_account', DB::field('atype', $ATYPE));
DB::query("DELETE FROM %t WHERE find IN ('forbiddenword','darnit')", array('common_word'));
updatecache('censor');
set_state(array('next_pull_at' => 0, 'pull_fail_count' => 0, 'pull_error' => '', 'pull_lock_until' => 0, 'push_paused_until' => 0, 'push_error' => ''));
proc_terminate($server);
proc_terminate($gateway_server);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
