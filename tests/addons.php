<?php
// Tests for the add-on API (th_chat/class/class_THChat.php). Needs a test forum with th_chat
// 5.0.0 installed and members uid 1 (admin), 2 and 3:
//
//   php tests/addons.php /path/to/discuz
//
// It writes two throwaway add-ons into source/plugin/ (removed again at the end), enables them
// for this run only, and posts a few test messages into the chat. Exit code 0 when every check
// passes.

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
require_once libfile('class/THChat', 'plugin/th_chat');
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

function row($id)
{
	return DB::fetch_first("SELECT * FROM %t WHERE id=%d", array('th_chat_message', $id));
}

// Acts as member $uid with admin rank $adminid (for commands and their access).
function act_as($uid, $adminid)
{
	global $_G;
	$member = DB::fetch_first("SELECT uid,username,groupid FROM %t WHERE uid=%d", array('common_member', $uid));
	$_G['uid'] = intval($uid);
	$_G['username'] = $member['username'];
	$_G['groupid'] = $member['groupid'];
	$_G['adminid'] = $adminid;
}

// ---- two add-ons: one that records everything, one that always fails ----

$addons = array(
	'thchat_test' => <<<'PHP'
<?php
class th_chat_addon_thchat_test
{
	public static $events = array();

	public static function on_message($message)
	{
		self::$events[] = array('message', intval($message['id']), $message['type'], $message['source']);
	}

	public static function on_edit($message)
	{
		self::$events[] = array('edit', intval($message['id']));
	}

	public static function on_delete($message)
	{
		self::$events[] = array('delete', intval($message['id']));
	}

	public static function on_poll($uid)
	{
		self::$events[] = array('poll', $uid);
	}

	public static function message_menu($viewer)
	{
		return array(
			array('label' => 'Thanks', 'command' => 'echo thanks {id} {uid}'),
			array('label' => 'Mine too', 'command' => 'echo mine {id}', 'own' => true, 'icon' => 'javascript:alert(1)'),
			array('label' => 'Broken', 'command' => '-not a command'),
		);
	}

	public static function message_tags($ids)
	{
		return array($ids[0] => '<b>3</b>', 999999999 => 'not asked for');
	}

	public static function before_message($message)
	{
		if ($message['text'] === 'secret answer') {
			return array('info' => 'taken ' . $message['uid'] . '>' . $message['to_uid']);
		}
		if ($message['text'] === 'refused answer') {
			return array('error' => 'refused');
		}
	}

	public static function commands()
	{
		return array(
			'echo' => array('usage' => ' text', 'description' => 'Posts the text', 'run' => array(__CLASS__, 'echo_command')),
			'modonly' => array('access' => 'mod', 'description' => 'For moderators', 'run' => array(__CLASS__, 'echo_command')),
			'refuse' => array('run' => function ($arguments, $context) {
				return array('error' => 'refused: ' . $arguments);
			}),
			'boom' => array('run' => function () {
				throw new Exception('boom');
			}),
			'ban' => array('run' => array(__CLASS__, 'echo_command')),
			'Bad Name' => array('run' => array(__CLASS__, 'echo_command')),
			'norun' => array('description' => 'no run'),
		);
	}

	public static function echo_command($arguments, $context)
	{
		$id = THChat::post(array('uid' => $context['uid'], 'to_uid' => $context['to_uid'], 'text' => $arguments, 'source' => 'test'));
		return is_array($id) ? $id : array('info' => 'posted ' . $id);
	}

	public static function badges($uids)
	{
		$badges = array();
		foreach ($uids as $uid) {
			$badges[$uid] = $uid == 2 ? '<b title="tip">T</b>' : '';
		}
		$badges[999999] = '<i>not asked</i>';
		return $badges;
	}

	public static function bots()
	{
		return array(
			'helper' => array('name' => 'HelperBot', 'avatar' => 'source/plugin/thchat_test/bot.svg', 'color' => '#ff0000', 'about' => 'Answers questions', 'online' => true),
			'quiet' => array('name' => 'QuietBot'),
			'Bad Key' => array('name' => 'x'),
			'noname' => array(),
		);
	}

	public static function bot_message($key, $message)
	{
		self::$events[] = array('bot', $key, intval($message['id']));
		if ($key === 'helper') {
			THChat::post(array('bot' => 'helper', 'to_uid' => $message['to_uid'] ? $message['uid'] : 0, 'text' => 'you said: ' . strip_tags($message['html'])));
		}
	}

	public static function member_menu($uid, $viewer)
	{
		return array(
			array('label' => 'Profile page', 'url' => 'home.php?mod=space&uid=' . $uid, 'new_tab' => true),
			array('label' => 'Roll', 'command' => 'echo rolled ' . $uid),
			array('html' => '<em>viewer ' . $viewer . '</em>'),
			array('label' => 'Tip…', 'fill' => '/tip @someone '),
			array('label' => 'Evil', 'url' => 'javascript:alert(1)'),
			array('label' => 'No action'),
			'not an item',
		);
	}

	public static function sources()
	{
		return array(
			'test' => array('label' => 'Test', 'color' => '#123456'),
			'test_icon' => array('label' => 'Icon', 'icon' => 'source/plugin/th_chat_testaddon/icon.svg'),
			'test_bad_icon' => array('label' => 'Bad', 'icon' => 'javascript:alert(1)'),
			'test_up_icon' => array('label' => 'Up', 'icon' => 'source/plugin/x/../../config/x.svg'),
		);
	}
}
PHP
,
	'thchat_broken' => <<<'PHP'
<?php
class th_chat_addon_thchat_broken
{
	public static function on_message($message)
	{
		throw new Exception('broken add-on');
	}

	public static function before_message($message)
	{
		throw new Exception('broken add-on');
	}

	public static function commands()
	{
		throw new Exception('broken add-on');
	}
}
PHP
,
);
// DISCUZ_PLUGIN($identifier) is '' (and stays so for this run) until the folder exists.
foreach ($addons as $identifier => $code) {
	@mkdir(DISCUZ_PLUGIN() . $identifier);
	file_put_contents(DISCUZ_PLUGIN() . $identifier . '/th_chat_addon.php', $code);
	$_G['setting']['plugins']['available'][] = $identifier;
}
// A disabled plugin with an add-on file is not loaded.
@mkdir(DISCUZ_PLUGIN() . 'thchat_off');
file_put_contents(DISCUZ_PLUGIN() . 'thchat_off/th_chat_addon.php', "<?php\nclass th_chat_addon_thchat_off {}\n");
ini_set('error_log', '/dev/null');
// Word filter: one banned word, one replaced word (before the first censor() call of this run,
// which keeps the list it read).
require_once libfile('function/cache');
DB::query("DELETE FROM %t WHERE admin='test' AND find IN ('addonbannedword', 'addonreplaced')", array('common_word'));
DB::insert('common_word', array('admin' => 'test', 'type' => 1, 'find' => 'addonbannedword', 'replacement' => '{BANNED}', 'extra' => ''));
DB::insert('common_word', array('admin' => 'test', 'type' => 1, 'find' => 'addonreplaced', 'replacement' => 'nice', 'extra' => ''));
updatecache('censor');

try {
	$loaded = THChat::addons();
	check('enabled add-ons are loaded', isset($loaded['thchat_test'], $loaded['thchat_broken']), array_keys($loaded));
	check('disabled plugins are not loaded', !isset($loaded['thchat_off']) && !class_exists('th_chat_addon_thchat_off', false));

	// ---- posting ----
	act_as(1, 1);
	th_chat_addon_thchat_test::$events = array();
	$id = THChat::post(array('uid' => 2, 'text' => '[b]hello[/b] @admin', 'source' => 'test'));
	$row = is_int($id) ? row($id) : null;
	check('post() returns the new id', is_int($id) && $row, $id);
	check('text is formatted like a member\'s message', $row && strpos($row['html'], '<strong>hello</strong>') !== false && strpos($row['html'], 'thchat-mention') !== false, $row ? $row['html'] : '');
	check('source and author are saved', $row && $row['source'] === 'test' && $row['uid'] == 2 && $row['to_uid'] == 0 && $row['raw'] === '[b]hello[/b] @admin', $row);
	check('on_message gets the new row', in_array(array('message', $id, 'message', 'test'), th_chat_addon_thchat_test::$events, true), th_chat_addon_thchat_test::$events);
	check('a failing add-on doesn\'t stop the others or the post', is_int($id));

	$html_id = THChat::post(array('uid' => 3, 'html' => '<i>as is</i> &lt;b&gt;', 'type' => 'bot', 'source' => 'Test!'));
	$html_row = row($html_id);
	check('html is saved as given', $html_row && $html_row['html'] === '<i>as is</i> &lt;b&gt;' && $html_row['type'] == 'bot', $html_row);
	check('source is cleaned to letters and digits', $html_row && $html_row['source'] === 'test', $html_row);

	$private = THChat::post(array('uid' => 2, 'to_uid' => 3, 'text' => 'psst'));
	$private_row = row($private);
	check('private message to a member is unread', $private_row && $private_row['to_uid'] == 3 && $private_row['unread'] == 1, $private_row);
	check('no message to yourself', is_array(THChat::post(array('uid' => 2, 'to_uid' => 2, 'text' => 'x'))));
	check('no message from an unknown member', is_array(THChat::post(array('uid' => 99999999, 'text' => 'x'))));
	check('no empty message', is_array(THChat::post(array('uid' => 2, 'text' => '  '))));
	check('unknown type posts a plain message', row(THChat::post(array('uid' => 2, 'text' => 't', 'type' => 'clear')))['type'] === 'message');

	$banned = THChat::post(array('uid' => 2, 'text' => 'an addonbannedword here'));
	check('the word filter refuses banned words', is_array($banned) && !empty($banned['error']), $banned);
	$replaced = THChat::post(array('uid' => 2, 'text' => 'so addonreplaced'));
	check('the word filter replaces words', is_int($replaced) && strpos(row($replaced)['html'], 'so nice') !== false, is_int($replaced) ? row($replaced)['html'] : $replaced);

	// ---- labels and editing ----
	$messages = new THChatMessage();
	$shown = $messages->message(DB::fetch_first("SELECT n.*,m.username AS name,g.color,e.username AS edit_name FROM %t n LEFT JOIN %t m ON n.uid=m.uid LEFT JOIN %t g ON m.groupid=g.groupid LEFT JOIN %t e ON n.edit_uid=e.uid WHERE n.id=%d", array('th_chat_message', 'common_member', 'common_usergroup', 'common_member', $html_id)), 3, true);
	check('the add-on\'s label replaces "Bot"', $shown['tag'] === 'source' && $shown['tagLabel'] === 'Test' && $shown['tagColor'] === '#123456', $shown);
	check('messages with a source can\'t be edited', $shown['canEdit'] === false, $shown);
	$sources = THChat::sources();
	check('sources() lists the labels', isset($sources['test']) && $sources['test'] == array('label' => 'Test', 'color' => '#123456', 'icon' => ''), $sources);
	check('source icons: a file in a plugin folder is kept; other URLs and ../ are dropped', $sources['test_icon']['icon'] === 'source/plugin/th_chat_testaddon/icon.svg' && $sources['test_bad_icon']['icon'] === '' && $sources['test_up_icon']['icon'] === '', $sources);

	// ---- badges and the member menu ----
	$badges = THChat::badges(array(2, 3, 0));
	check('badges: the add-on\'s HTML after a name, wrapped with its name; empty ones left out', isset($badges[2]) && $badges[2] === '<span class="thchat-badge" data-addon="thchat_test"><b title="tip">T</b></span>' && !isset($badges[3]), $badges);
	check('badges: only for the members asked about', array_keys($badges) == array(2), $badges);
	$menu = THChat::member_menu(3, 2);
	check('member menu: a link, a command button, HTML and a fill-the-box item are kept; a javascript: link and items with nothing to do are dropped', count($menu) == 4
		&& $menu[0] == array('addon' => 'thchat_test', 'label' => 'Profile page', 'icon' => '', 'url' => 'home.php?mod=space&uid=3', 'new_tab' => true)
		&& $menu[1] == array('addon' => 'thchat_test', 'label' => 'Roll', 'icon' => '', 'command' => 'echo rolled 3')
		&& $menu[2] == array('addon' => 'thchat_test', 'html' => '<em>viewer 2</em>')
		&& $menu[3] == array('addon' => 'thchat_test', 'label' => 'Tip…', 'icon' => '', 'fill' => '/tip @someone '), $menu);

	// ---- bots ----
	require_once libfile('class/THChatOnline', 'plugin/th_chat');
	$bots = THChat::addon_bots();
	check('bots: valid ones registered, a bad key or no name dropped', isset($bots['helper'], $bots['quiet']) && !isset($bots['Bad Key']) && !isset($bots['noname']) && $bots['helper']['addon'] == 'thchat_test' && $bots['helper']['online'] && !$bots['quiet']['online'], $bots);
	$helper = THChat::bot_uid('helper');
	check('a bot has a member number above every member', $helper > THChatBot::BASE && THChat::bot_uid('nosuch') === 0, $helper);
	$bot_id = THChat::post(array('bot' => 'helper', 'text' => 'hello from a bot'));
	$row = DB::fetch_first("SELECT * FROM %t WHERE id=%d", array('th_chat_message', $bot_id));
	check('a bot posts in the general chat', is_numeric($bot_id) && $row['uid'] == $helper && $row['to_uid'] == 0, $bot_id);
	check('no such bot: refused', THChat::post(array('bot' => 'nosuch', 'text' => 'x')) == array('error' => 'no bot nosuch'));
	$shown = null;
	foreach ($messages->fetch_messages(2, 0, 0, 50) as $fetched) {
		if ($fetched['id'] == $bot_id) {
			$shown = $messages->message($fetched, 2, false);
		}
	}
	check('its message has its name, colour and picture', $shown && $shown['name'] === 'HelperBot' && $shown['color'] === '#ff0000' && $shown['avatar'] === 'source/plugin/thchat_test/bot.svg', $shown);
	$badges = THChat::badges(array($helper));
	check('a BOT tag after its name', isset($badges[$helper]) && strpos($badges[$helper], 'thchat-bot-tag') !== false, $badges);
	th_chat_addon_thchat_test::$events = array();
	$private_id = THChat::post(array('bot' => 'helper', 'to_uid' => 2, 'text' => 'a private hello'));
	$private_list = THChatOnline::get_list(array('initial_messages' => 20), 2, 1);
	$partners = array_column($private_list['items'], null, 'uid');
	check('a bot writes privately: the private-chat list of the member has it, unread', isset($partners[$helper]) && $partners[$helper]['name'] === 'HelperBot' && $partners[$helper]['unread'] >= 1 && $partners[$helper]['avatar'] === 'source/plugin/thchat_test/bot.svg', $private_list['items']);
	$to_bot = THChatMessage::insert(array('uid' => 2, 'to_uid' => $helper, 'html' => 'what time is it', 'raw' => 'what time is it', 'unread' => 1));
	THChat::message_event('message', $to_bot);
	$answer = DB::fetch_first("SELECT * FROM %t WHERE uid=%d AND to_uid=2 ORDER BY id DESC LIMIT 1", array('th_chat_message', $helper));
	check('a member writes to the bot: its add-on gets it and answers in the private chat', in_array(array('bot', 'helper', $to_bot), th_chat_addon_thchat_test::$events) && $answer && $answer['html'] === 'you said: what time is it', array(th_chat_addon_thchat_test::$events, $answer));
	check('the bot own messages do not reach it again (no bot loops)', count(array_filter(th_chat_addon_thchat_test::$events, function ($event) { return $event[0] === 'bot'; })) == 1);
	$linked = $messages->link_mentions('hi @HelperBot and @QuietBot');
	check('@mentions of bots become mention links', strpos($linked, 'thchat-user-' . $helper . '"') !== false && strpos($linked, 'thchat-user-' . THChat::bot_uid('quiet') . '"') !== false, $linked);
	th_chat_addon_thchat_test::$events = array();
	$mention_id = THChatMessage::insert(array('uid' => 2, 'html' => $linked, 'raw' => 'hi @HelperBot and @QuietBot'));
	THChat::message_event('message', $mention_id);
	check('an @mention in the general chat reaches the add-on of both bots', in_array(array('bot', 'helper', $mention_id), th_chat_addon_thchat_test::$events) && in_array(array('bot', 'quiet', $mention_id), th_chat_addon_thchat_test::$events), th_chat_addon_thchat_test::$events);
	$online = THChatOnline::get_list(array('initial_messages' => 20), 0, 0);
	$online_uids = array_column($online['items'], 'uid');
	check('a bot set to show online is in the online list, the other is not; both counted right', in_array($helper, $online_uids) && !in_array(THChat::bot_uid('quiet'), $online_uids) && THChatOnline::count_online(array()) == $online['total'], $online_uids);
	check('the list shows its "about" line under its name, under the Bots heading', (function () use ($online, $helper) {
		foreach ($online['items'] as $item) {
			if ($item['uid'] == $helper) {
				return $item['about'] === 'Answers questions' && $item['group'] === lang('plugin/th_chat', 'online_bots');
			}
		}
		return false;
	})());
	DB::query("DELETE FROM %t WHERE uid=%d OR to_uid=%d", array('th_chat_message', $helper, $helper));
	DB::delete('th_chat_message', DB::field('id', $mention_id));

	// ---- events ----
	th_chat_addon_thchat_test::$events = array();
	THChat::message_event('edit', $id);
	THChat::message_event('delete', $id);
	THChat::poll_event(2);
	check('edit, delete and poll events', th_chat_addon_thchat_test::$events == array(array('edit', $id), array('delete', $id), array('poll', 2)), th_chat_addon_thchat_test::$events);

	// ---- commands ----
	act_as(2, 0);
	$commands = THChat::commands();
	check('a member gets the member commands', isset($commands['echo'], $commands['refuse'], $commands['boom']) && !isset($commands['modonly']), array_keys($commands));
	check('built-in names, bad names and commands without run are left out', !isset($commands['ban']) && !isset($commands['bad name']) && !isset($commands['norun']));
	check('defaults are filled in', $commands['refuse']['access'] === 'member' && $commands['refuse']['usage'] === '' && $commands['echo']['usage'] === ' text');
	$result = THChat::run_command('echo', 'from a command', array('uid' => 2, 'to_uid' => 0));
	$last = DB::fetch_first("SELECT * FROM %t ORDER BY id DESC LIMIT 1", array('th_chat_message'));
	check('run_command runs it', isset($result['info']) && $last['html'] === 'from a command' && $last['source'] === 'test', array($result, $last));
	$result = THChat::run_command('modonly', '', array('uid' => 2, 'to_uid' => 0));
	check('commands are refused without the access', isset($result['error']) && strpos($result['error'], '/modonly') !== false, $result);
	$result = THChat::run_command('refuse', 'because', array('uid' => 2, 'to_uid' => 0));
	check('a command can refuse', $result == array('error' => 'refused: because'), $result);
	$result = THChat::run_command('boom', '', array('uid' => 2, 'to_uid' => 0));
	check('a failing command gives an error, not a crash', isset($result['error']) && strpos($result['error'], '/boom') !== false, $result);
	check('unknown commands return null', THChat::run_command('nope', '', array('uid' => 2, 'to_uid' => 0)) === null);
	act_as(0, 0);
	check('guests get no member commands', !THChat::commands());
	act_as(3, 3);
	check('moderators get the moderator commands', isset(THChat::commands()['modonly']));
	$chat = THChatPage::chat();
	$config = json_decode($chat['js'], true);
	$names = array_map(function ($command) {
		return $command['name'];
	}, $config['addonCommands']);
	check('the page sends the commands to th_chat.js', in_array('echo', $names, true) && in_array('modonly', $names, true) && !in_array('ban', $names, true), $config['addonCommands']);

	// ---- after the response ----
	$ran = array();
	THChat::defer(function ($a, $b) use (&$ran) {
		$ran[] = $a + $b;
	}, array(1, 2));
	THChat::defer(function () {
		throw new Exception('a failing job');
	});
	THChat::defer(function () use (&$ran) {
		$ran[] = THChat::response_released();
	});
	// ---- before_message: an add-on takes a new message before it is saved ----
	check('before_message: an add-on takes a message (past a failing one)', THChat::before_message(array('uid' => 2, 'to_uid' => 0, 'text' => 'secret answer', 'reply_id' => 0)) === array('info' => 'taken 2>0'));
	check('before_message: or refuses it', THChat::before_message(array('uid' => 2, 'to_uid' => 0, 'text' => 'refused answer', 'reply_id' => 0)) === array('error' => 'refused'));
	check('before_message: other messages go through', THChat::before_message(array('uid' => 2, 'to_uid' => 0, 'text' => 'hello', 'reply_id' => 0)) === null);

	// ---- the message menu and tags ----
	$menu = THChat::message_menu(2);
	check('message_menu: items checked (a bad command and a bad icon dropped)', count($menu) == 2 && $menu[0]['command'] === 'echo thanks {id} {uid}' && !$menu[0]['own'] && $menu[1]['own'] && $menu[1]['icon'] === '', $menu);
	$tagged = THChat::message_tags(array($id, $id, 0));
	check('message_tags: id => html in its own span, only for the ids asked', count($tagged) == 1 && strpos($tagged[$id], 'data-addon="thchat_test"><b>3</b>') !== false, $tagged);
	$seq = intval(DB::result_first("SELECT seq FROM %t WHERE id=%d", array('th_chat_message', $id)));
	THChat::refresh_message($id);
	check('refresh_message: a new change number', intval(DB::result_first("SELECT seq FROM %t WHERE id=%d", array('th_chat_message', $id))) > $seq);

	// ---- tell(): notes for the sender ----
	THChat::told();
	THChat::tell('+5 credits');
	THChat::tell('  ');
	THChat::tell('streak 3');
	check('tell(): notes for the sender as one line, then forgotten', THChat::told() === '+5 credits streak 3' && THChat::told() === '');

	THChat::run_deferred();
	check('deferred jobs run in order, past a failing one', $ran === array(3, true), $ran);
} finally {
	foreach (array_merge(array_keys($addons), array('thchat_off')) as $identifier) {
		@unlink(DISCUZ_PLUGIN() . $identifier . '/th_chat_addon.php');
		@rmdir(DISCUZ_PLUGIN() . $identifier);
	}
	DB::query("DELETE FROM %t WHERE admin='test' AND find IN ('addonbannedword', 'addonreplaced')", array('common_word'));
	updatecache('censor');
}

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
