<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}
require_once libfile('class/THChatMessage', 'plugin/th_chat');
require_once libfile('class/THChatSchema', 'plugin/th_chat');
require_once libfile('class/THChatBot', 'plugin/th_chat');

/*
 * The chat's API for add-ons: other Discuz plugins that post to the chat, react to what happens
 * in it, or add slash commands and message labels.
 *
 * An add-on is an ordinary plugin with a file th_chat_addon.php in its folder that defines the
 * class th_chat_addon_<the plugin's identifier>. The chat loads it while the plugin is enabled.
 * Every method is optional:
 *
 *   on_message($message)  a message was saved: a member's message, a command's announcement, a
 *                         notice change, a clear, or another add-on's post ($message['type']:
 *                         message, bot, alert, notice or clear; 'source' is the posting add-on)
 *   on_edit($message)     a message was edited
 *   on_delete($message)   a moderator deleted a message
 *   on_poll($uid)         a chat checked for new messages (every few seconds while it is open)
 *   before_message($message)  a member is sending a new message, not saved yet: array('uid',
 *                         'to_uid', 'text' (as typed), 'reply_id'). Return nothing to let it
 *                         through, or take it: array('info' => text) (not saved; the member is
 *                         told the text) or array('error' => text) (refused). The first add-on
 *                         to take it wins. Not called for edits, the notice, GIFs or commands.
 *   commands()            slash commands, name => array(
 *                           'run'         => callable($arguments, $context): runs the command;
 *                                            returns array('error' => text) to refuse it, or
 *                                            array('info' => text) to tell the user something,
 *                                            or nothing. It posts with THChat::post() itself.
 *                                            $arguments is the text after the name; $context
 *                                            has 'uid' and 'to_uid' (the private chat it was
 *                                            typed in, 0 = general chat).
 *                           'access'      => 'all', 'member' (default), 'mod' or 'site_mod',
 *                           'usage'       => the arguments as shown after /name, e.g. ' @user',
 *                           'description' => one line for the command list and /help)
 *   sources()             labels for the messages it posts, source => array('label' => text,
 *                         'color' => '#5865F2', 'icon' => image URL, optional); shown above the
 *                         time like "Bot"; the icon marks its members in the online list
 *   settings($uid)        its part of the chat's settings panel for member $uid, or nothing:
 *                         array('title' => text, 'note' => text (optional), 'link' => array(url,
 *                         text) (optional), 'rows' => array(array('key' => [a-z0-9_]+,
 *                         'label' => text, 'choices' => array(value => label),
 *                         'default' => value), ...)). The member's choices are saved with their
 *                         chat settings; read them with THChat::user_setting().
 *   badges($uids)         HTML to show after these members' names (in messages, the online and
 *                         private-chat lists, the member menu): uid => html. Any HTML: an icon, a
 *                         tooltip, a link. It is shown as given, so escape what members typed.
 *                         Called with the members of each answer of the chat, so it must be quick.
 *   member_menu($uid, $viewer)  items for the member menu of $uid as seen by $viewer: a list of
 *                         array('label' => text, 'url' => link, 'icon' => image URL, 'new_tab' =>
 *                         bool) (a link), array('label' => text, 'command' => 'name arguments',
 *                         'icon' => ...) (a button that runs one of its slash commands),
 *                         array('label' => text, 'fill' => text, 'icon' => ...) (a button that
 *                         puts text in the message box, "/tip @alice ", for the member to finish),
 *                         or array('html' => any HTML).
 *   message_menu($viewer) items for the menu of members' messages, for member $viewer (asked once
 *                         when the chat page loads): array('label' => text, 'command' => 'name
 *                         arguments', 'icon' => image URL, 'own' => true to show it on the viewer's
 *                         own messages too). {id} and {uid} in the command become the message's id
 *                         and author. Shown on members' messages only (not bots', notices...).
 *   message_tags($ids)    HTML under these messages (id => html), such as "💖 3": called with the
 *                         messages of each answer of the chat, so it must be quick. After a change,
 *                         THChat::refresh_message($id) makes open chats draw the message again.
 *   bots()                its chat bots, key ([a-z0-9_], unique across add-ons) =>
 *                         array('name' => text, 'avatar' => image URL, 'color' => '#5865F2',
 *                         'about' => one line, shown as its group, 'online' => true to show it in
 *                         the online list). A bot needs no forum account: it posts with
 *                         THChat::post(array('bot' => key, ...)), in the general chat or to a
 *                         member (to_uid), and THChat::bot_uid(key) is its member number.
 *                         It can also post for someone without a forum account (a Discord user):
 *                         'as' => array('name' => their name, 'avatar' => picture URL) shows their
 *                         name and picture, with the bot's picture after the name.
 *   bot_message($key, $message)  a member wrote to your bot $key: a private message to it, or a
 *                         general-chat message that @mentions it. Answer with THChat::post(); slow
 *                         work goes to THChat::defer().
 *   online()              members it counts as online although they aren't on the chat page
 *                         (a bridge's members who are online on the other side), uid =>
 *                         array('source' => one of its sources, 'status' => 'online', 'idle' or
 *                         'dnd'). Called for every online list, so it must be quick.
 *
 * Bridges (add-ons that carry the chat to another service, like th_chat_discord) decide what to
 * send with bridgeable(), and offer their admin the list from bridge_sources(). Every add-on's
 * messages are sent unless the admin switches that source off, so an add-on that posts something
 * meant for the forum alone gives its message 'forum_only' => true.
 *
 * $message (events) is the th_chat_message row: id, uid, to_uid, type, html, raw, source, time...
 * THChat::tell($text) shows the member who sent the message (or ran the command) being handled a
 * short note, in the toast of the chat's answer to their send: "+5 credits for checking in".
 *
 * Event methods run inside the chat's request, so they must be quick; slow work (HTTP requests)
 * goes to THChat::defer(), which runs it after the response has been sent. An add-on's error is
 * logged and never breaks the chat.
 */
class THChat
{
	const API_VERSION = 1;
	const ADDON_FILE = 'th_chat_addon.php';
	// The chat itself in bridge_sources(); add-ons can't use it as their source.
	const CHAT_SOURCE = 'chat';
	// Commands of the chat itself; add-ons can't replace them.
	const BUILT_IN_COMMANDS = 'msg ban unban notice clear help';

	private static $addons = null;
	private static $sources = null;
	private static $deferred = array();
	// Whether the response could be ended before the deferred jobs ran (null = not tried yet).
	private static $released = null;
	// Notes for the member whose send is being answered (tell()).
	private static $told = array();

	// ---- add-ons ----

	// identifier => class of the enabled add-ons.
	public static function addons()
	{
		global $_G;
		if (self::$addons !== null) {
			return self::$addons;
		}
		self::$addons = array();
		$enabled = isset($_G['setting']['plugins']['available']) ? (array)$_G['setting']['plugins']['available'] : array();
		foreach ($enabled as $identifier) {
			if ($identifier === 'th_chat' || !preg_match('/^[a-z0-9_]{1,40}$/', $identifier)) {
				continue;
			}
			$folder = DISCUZ_PLUGIN($identifier);
			$file = $folder . '/' . self::ADDON_FILE;
			if ($folder === '' || !is_file($file)) {
				continue;
			}
			include_once $file;
			$class = 'th_chat_addon_' . $identifier;
			if (class_exists($class, false)) {
				self::$addons[$identifier] = $class;
			}
		}
		return self::$addons;
	}

	// Calls $method(...$args) on every add-on that has it. Returns identifier => result.
	private static function call_addons($method, $args = array())
	{
		$results = array();
		foreach (self::addons() as $identifier => $class) {
			if (!method_exists($class, $method)) {
				continue;
			}
			try {
				$results[$identifier] = call_user_func_array(array($class, $method), $args);
			} catch (Throwable $e) {
				self::log($identifier, $method, $e);
			}
		}
		return $results;
	}

	private static function log($identifier, $method, $e)
	{
		error_log('th_chat add-on ' . $identifier . '::' . $method . ': ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
	}

	private static function listened($event)
	{
		foreach (self::addons() as $class) {
			if (method_exists($class, 'on_' . $event)) {
				return true;
			}
		}
		return false;
	}

	// Tells the add-ons about message $id: $event is 'message', 'edit' or 'delete'.
	public static function message_event($event, $id)
	{
		if ($event === 'message' && self::addons_have('bot_message')) {
			self::bot_event($id);
		}
		if (!self::listened($event)) {
			return;
		}
		$row = DB::fetch_first("SELECT * FROM %t WHERE id=%d", array('th_chat_message', $id));
		if ($row) {
			self::call_addons('on_' . $event, array($row));
		}
	}

	// A new message to a bot: a private message to it, or a general-chat message @mentioning it,
	// from a member (bots don't talk to bots). The bot's add-on gets bot_message($key, $row).
	private static function bot_event($id)
	{
		$row = DB::fetch_first("SELECT * FROM %t WHERE id=%d", array('th_chat_message', $id));
		if (!$row || $row['deleted'] || THChatBot::is_bot($row['uid']) || $row['type'] !== 'message') {
			return;
		}
		$uids = array();
		if (THChatBot::is_bot($row['to_uid'])) {
			$uids[] = intval($row['to_uid']);
		} elseif ($row['to_uid'] == 0 && preg_match_all('/class="thchat-mention thchat-user-(\d+)"/', (string)$row['html'], $matches)) {
			$uids = array_unique(array_map('intval', $matches[1]));
		}
		$addons = self::addons();
		foreach ($uids as $uid) {
			$bot = THChatBot::get($uid);
			if (!$bot || !$bot['active'] || !isset($addons[$bot['addon']]) || !method_exists($addons[$bot['addon']], 'bot_message')) {
				continue;
			}
			try {
				call_user_func(array($addons[$bot['addon']], 'bot_message'), $bot['key'], $row);
			} catch (Throwable $e) {
				self::log($bot['addon'], 'bot_message', $e);
			}
		}
	}

	// The add-ons' bots (bots()), checked: key => array('addon', 'name', 'avatar', 'color',
	// 'about', 'online'). THChatBot keeps them in th_chat_bot.
	public static function addon_bots()
	{
		$bots = array();
		foreach (self::call_addons('bots') as $identifier => $list) {
			foreach ((array)$list as $key => $info) {
				$key = (string)$key;
				if (!preg_match('/^[a-z0-9_]{1,30}$/', $key) || isset($bots[$key]) || !is_array($info) || trim(isset($info['name']) ? (string)$info['name'] : '') === '') {
					continue;
				}
				$bots[$key] = array(
					'addon' => $identifier,
					'name' => mb_substr(trim((string)$info['name']), 0, 50, 'UTF-8'),
					'avatar' => isset($info['avatar']) ? self::safe_icon($info['avatar']) : '',
					'color' => isset($info['color']) ? THChatMessage::safe_color($info['color']) : '',
					'about' => isset($info['about']) ? mb_substr(trim((string)$info['about']), 0, 100, 'UTF-8') : '',
					'online' => !empty($info['online']),
				);
			}
		}
		return $bots;
	}

	// Bot $key's member number (0 = no such bot).
	public static function bot_uid($key)
	{
		return THChatBot::uid($key);
	}

	// Shows the member whose message (or command) this request answers a short note (a toast).
	// Elsewhere (a cron, a page) it does nothing.
	public static function tell($text)
	{
		$text = trim((string)$text);
		if ($text !== '' && count(self::$told) < 5) {
			self::$told[] = $text;
		}
	}

	// The notes of tell() so far, as one line (and forgets them).
	public static function told()
	{
		$told = implode(' ', self::$told);
		self::$told = array();
		return $told;
	}

	// A member's new message before it is saved (see before_message at the top): null to save
	// it, or the first add-on's array('info' => text) or array('error' => text) that takes it.
	public static function before_message($message)
	{
		foreach (self::addons() as $identifier => $class) {
			if (!method_exists($class, 'before_message')) {
				continue;
			}
			try {
				$result = call_user_func(array($class, 'before_message'), $message);
			} catch (Throwable $e) {
				self::log($identifier, 'before_message', $e);
				continue;
			}
			if (is_array($result) && (isset($result['info']) || isset($result['error']))) {
				return $result;
			}
		}
		return null;
	}

	// After a chat poll by member $uid (0 = guest).
	public static function poll_event($uid)
	{
		self::call_addons('on_poll', array(intval($uid)));
	}

	// ---- posting ----

	// Posts a message and returns its id, or array('error' => text). $message:
	//   uid      the author (required): a member, or a member account made for a bot
	//   to_uid   0 (default) for the general chat, otherwise a private message to that member
	//   type     'message' (default), 'bot' or 'alert': the label shown with it
	//   source   the add-on's name (letters, digits and _, up to 10, not 'chat'), shown with its
	//            sources() label; messages with a source can't be edited in the chat
	//   text     BBCode, filtered and formatted like a member's message: the word filter of the
	//            author's member group, the chat's BBCode settings, @mentions linked
	//   html     instead of text: finished HTML (the add-on escapes everything it didn't write)
	//   raw      with html: the original text, kept with the message
	//   forum_only  true: bridges never send this message outside the forum (see bridgeable())
	//   reply_id    the chat message this one replies to; shown as a reply to it (reply_uid: its
	//               author, who is then notified)
	//   time, reply_uid, ip   optional
	public static function post($message)
	{
		global $_G;
		loadcache('plugin');
		$config = $_G['cache']['plugin']['th_chat'];
		if (isset($message['bot'])) {
			$uid = THChatBot::uid($message['bot']);
			if (!$uid) {
				return array('error' => 'no bot ' . $message['bot']);
			}
			$member = array('uid' => $uid, 'groupid' => 0);
		} else {
			$uid = isset($message['uid']) ? intval($message['uid']) : 0;
			$member = $uid > 0 && !THChatBot::is_bot($uid) ? DB::fetch_first("SELECT uid,groupid FROM %t WHERE uid=%d", array('common_member', $uid)) : null;
			if (!$member) {
				return array('error' => 'no member ' . $uid);
			}
		}
		$to_uid = isset($message['to_uid']) ? intval($message['to_uid']) : 0;
		if ($to_uid == $uid) {
			return array('error' => lang('plugin/th_chat', 'message_to_self'));
		}
		$type = isset($message['type']) && in_array($message['type'], array('message', 'bot', 'alert'), true) ? $message['type'] : 'message';
		$source = isset($message['source']) ? substr(preg_replace('/[^a-z0-9_]/', '', strtolower((string)$message['source'])), 0, 10) : '';
		if (isset($message['html'])) {
			$html = (string)$message['html'];
			$raw = isset($message['raw']) ? (string)$message['raw'] : null;
		} else {
			$raw = trim(isset($message['text']) ? (string)$message['text'] : '');
			// Bots' words aren't filtered (an add-on wrote them).
			$text = $member['groupid'] ? THChatMessage::censor_as($member['groupid'], $raw) : $raw;
			if ($text === false) {
				return array('error' => lang('plugin/th_chat', 'censored'));
			}
			$html = THChatMessage::bbcode_html($text, $config, $config['allow_custom_bbcode'] ? $member['groupid'] : 0);
			$messages = new THChatMessage();
			$html = $messages->link_mentions($html);
		}
		if (trim($html) === '') {
			return array('error' => lang('plugin/th_chat', 'empty_message'));
		}
		$row = array(
			'uid' => $uid,
			'to_uid' => $to_uid,
			'type' => $type,
			'html' => $html,
			'raw' => $raw,
			'reply_uid' => isset($message['reply_uid']) ? intval($message['reply_uid']) : 0,
			'time' => isset($message['time']) ? intval($message['time']) : TIMESTAMP,
			'unread' => $to_uid > 0 ? 1 : 0,
			'source' => $source,
			'ip' => isset($message['ip']) ? (string)$message['ip'] : '',
		);
		// Only written when asked for (the column defaults to 0), so a forum still on a 5.0.0
		// development build without the column (no upgrade run yet) can post everything else.
		if (!empty($message['forum_only'])) {
			$row['forum_only'] = 1;
		}
		if (!empty($message['reply_id'])) {
			$row['reply_id'] = intval($message['reply_id']);
		}
		// A bot's message for someone else: their name and picture.
		if (isset($message['bot'], $message['as']['name']) && THChatBot::is_bot($uid)) {
			// Shown as text (escaped), never as HTML.
			$as_name = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$message['as']['name'])), 0, 50, 'UTF-8');
			if ($as_name !== '') {
				$row['as_name'] = $as_name;
				$row['as_avatar'] = isset($message['as']['avatar']) ? self::safe_icon($message['as']['avatar']) : '';
			}
		}
		$id = THChatMessage::insert($row);
		THChatMessage::trim($config, $uid, $to_uid);
		self::message_event('message', $id);
		return $id;
	}

	// ---- slash commands and labels ----

	// Slash commands of the add-ons, name => command (see the top), with 'access', 'usage' and
	// 'description' filled in. $allowed_only: only those the current visitor may use.
	public static function commands($allowed_only = true)
	{
		$commands = array();
		$built_in = explode(' ', self::BUILT_IN_COMMANDS);
		foreach (self::call_addons('commands') as $list) {
			foreach ((array)$list as $name => $command) {
				$name = strtolower((string)$name);
				if (!preg_match('/^[a-z][a-z0-9_]{0,19}$/', $name) || in_array($name, $built_in, true) || isset($commands[$name]) || !is_array($command) || !isset($command['run']) || !is_callable($command['run'])) {
					continue;
				}
				$command += array('access' => 'member', 'usage' => '', 'description' => '');
				if (!$allowed_only || self::may($command['access'])) {
					$commands[$name] = $command;
				}
			}
		}
		return $commands;
	}

	// Whether the current visitor may use a command with this access.
	public static function may($access)
	{
		global $_G;
		switch ($access) {
			case 'all':
				return true;
			case 'mod':
				return in_array($_G['adminid'], array(1, 2, 3));
			case 'site_mod':
				return in_array($_G['adminid'], array(1, 2));
			default:
				return $_G['uid'] > 0;
		}
	}

	// Runs add-on command $name for the current visitor. Returns array('info' => text) (or an
	// empty array), array('error' => text), or null when no add-on has that command.
	public static function run_command($name, $arguments, $context)
	{
		$all = self::commands(false);
		if (!isset($all[$name])) {
			return null;
		}
		if (!self::may($all[$name]['access'])) {
			return array('error' => lang('plugin/th_chat', 'command_not_allowed', array('name' => $name)));
		}
		try {
			$result = call_user_func($all[$name]['run'], (string)$arguments, $context);
		} catch (Throwable $e) {
			self::log('command', $name, $e);
			return array('error' => lang('plugin/th_chat', 'command_failed', array('name' => $name)));
		}
		return is_array($result) ? $result : array();
	}

	// Labels of the add-ons' messages: source => array('label' => text, 'color' => colour).
	public static function sources()
	{
		if (self::$sources !== null) {
			return self::$sources;
		}
		self::$sources = array();
		foreach (self::call_addons('sources') as $list) {
			foreach ((array)$list as $source => $label) {
				if (is_array($label) && isset($label['label']) && !isset(self::$sources[$source])) {
					self::$sources[$source] = array(
						'label' => (string)$label['label'],
						'color' => isset($label['color']) ? THChatMessage::safe_color($label['color']) : '',
						'icon' => isset($label['icon']) ? self::safe_icon($label['icon']) : '',
					);
				}
			}
		}
		return self::$sources;
	}

	// An icon URL from an add-on: a file in a plugin's folder, or https.
	private static function safe_icon($url)
	{
		$url = trim((string)$url);
		if (preg_match('~^source/plugin/[a-z0-9_]+/[\w./-]+\.(?:svg|png|gif|webp)$~i', $url) && strpos($url, '..') === false) {
			return $url;
		}
		return preg_match('~^https://[^\s"\'<>]+$~i', $url) ? $url : '';
	}

	// Members the add-ons count as online although they aren't on the chat page: uid =>
	// array('source' => source, 'status' => 'online'|'idle'|'dnd'). The first add-on to name a
	// member wins.
	public static function online_members()
	{
		$members = array();
		foreach (self::call_addons('online') as $list) {
			foreach ((array)$list as $uid => $info) {
				$uid = intval($uid);
				if ($uid < 1 || isset($members[$uid]) || !is_array($info)) {
					continue;
				}
				$status = isset($info['status']) ? (string)$info['status'] : 'online';
				$members[$uid] = array(
					'source' => isset($info['source']) ? (string)$info['source'] : '',
					'status' => in_array($status, array('online', 'idle', 'dnd'), true) ? $status : 'online',
				);
			}
		}
		return $members;
	}

	// ---- add-ons' HTML after names, and items in the member menu ----

	// Whether an add-on has $method (so the chat can skip work nobody needs).
	public static function addons_have($method)
	{
		foreach (self::addons() as $class) {
			if (method_exists($class, $method)) {
				return true;
			}
		}
		return false;
	}

	// uid => the add-ons' HTML after that member's name (each add-on's part in a
	// <span class="thchat-badge" data-addon="...">), for the members in $uids.
	public static function badges($uids)
	{
		$uids = array_values(array_unique(array_filter(array_map('intval', (array)$uids))));
		$badges = array();
		if (!$uids) {
			return $badges;
		}
		foreach ($uids as $uid) {
			if (THChatBot::get($uid)) {
				$badges[$uid] = '<span class="thchat-badge thchat-bot-tag" data-addon="th_chat">' . dhtmlspecialchars(lang('plugin/th_chat', 'bot_tag')) . '</span>';
			}
		}
		foreach (self::call_addons('badges', array($uids)) as $identifier => $list) {
			foreach ((array)$list as $uid => $html) {
				$uid = intval($uid);
				if (!in_array($uid, $uids, true) || !is_string($html) || trim($html) === '') {
					continue;
				}
				$badges[$uid] = (isset($badges[$uid]) ? $badges[$uid] : '') . '<span class="thchat-badge" data-addon="' . dhtmlspecialchars($identifier) . '">' . $html . '</span>';
			}
		}
		return $badges;
	}

	// The add-ons' items for the member menu of $uid as seen by $viewer, checked: array('html')
	// or array('label', 'url' | 'command', 'icon', 'new_tab').
	public static function member_menu($uid, $viewer)
	{
		$items = array();
		foreach (self::call_addons('member_menu', array($uid, $viewer)) as $identifier => $list) {
			foreach ((array)$list as $item) {
				if (!is_array($item)) {
					continue;
				}
				if (isset($item['html']) && is_string($item['html']) && trim($item['html']) !== '') {
					$items[] = array('addon' => $identifier, 'html' => $item['html']);
					continue;
				}
				if (!isset($item['label']) || (string)$item['label'] === '') {
					continue;
				}
				$clean = array('addon' => $identifier, 'label' => (string)$item['label'], 'icon' => isset($item['icon']) ? self::safe_icon($item['icon']) : '');
				if (isset($item['url']) && preg_match('~^(?:https?://|[a-z]+\.php(?:\?|$)|/)~i', (string)$item['url'])) {
					$clean['url'] = (string)$item['url'];
					$clean['new_tab'] = !empty($item['new_tab']);
				} elseif (isset($item['command']) && preg_match('~^[a-z0-9_]{1,30}(?:\s.*)?$~is', (string)$item['command'])) {
					$clean['command'] = (string)$item['command'];
				} elseif (isset($item['fill']) && trim((string)$item['fill']) !== '') {
					$clean['fill'] = mb_substr((string)$item['fill'], 0, 200, 'UTF-8');
				} else {
					continue;
				}
				$items[] = $clean;
			}
		}
		return $items;
	}

	// The add-ons' items for the menu of members' messages (message_menu() at the top), checked.
	public static function message_menu($viewer)
	{
		$items = array();
		foreach (self::call_addons('message_menu', array(intval($viewer))) as $identifier => $list) {
			foreach ((array)$list as $item) {
				if (!is_array($item) || !isset($item['label'], $item['command']) || (string)$item['label'] === '' || !preg_match('~^[a-z0-9_]{1,30}(?:\s.*)?$~is', (string)$item['command'])) {
					continue;
				}
				$items[] = array(
					'addon' => $identifier,
					'label' => (string)$item['label'],
					'command' => (string)$item['command'],
					'icon' => isset($item['icon']) ? self::safe_icon($item['icon']) : '',
					'own' => !empty($item['own']),
				);
			}
		}
		return $items;
	}

	// id => the add-ons' HTML under message id (each add-on's part in a
	// <span class="thchat-tag" data-addon="...">; '' for none), for the messages in $ids.
	public static function message_tags($ids)
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', (array)$ids))));
		if (!$ids) {
			return array();
		}
		$tags = array_fill_keys($ids, '');
		foreach (self::call_addons('message_tags', array($ids)) as $identifier => $list) {
			foreach ((array)$list as $id => $html) {
				if (isset($tags[$id]) && is_string($html) && trim($html) !== '') {
					$tags[$id] .= '<span class="thchat-tag" data-addon="' . $identifier . '">' . $html . '</span>';
				}
			}
		}
		return $tags;
	}

	// Makes open chats fetch message $id again (its tags changed): a new change number.
	public static function refresh_message($id)
	{
		THChatMessage::update(intval($id), array());
	}

	// ---- add-ons' settings in the chat's settings panel ----

	// identifier => array('title', 'note', 'link', 'rows' => array(key => array('label',
	// 'choices' => array(value => label), 'default'))), checked and cleaned.
	public static function addon_settings($uid)
	{
		$groups = array();
		foreach (self::call_addons('settings', array($uid)) as $identifier => $group) {
			if (!is_array($group) || !isset($group['title'])) {
				continue;
			}
			$rows = array();
			foreach (isset($group['rows']) ? (array)$group['rows'] : array() as $row) {
				if (!is_array($row) || !isset($row['key'], $row['choices']) || !preg_match('/^[a-z0-9_]{1,30}$/', $row['key']) || !is_array($row['choices']) || !$row['choices']) {
					continue;
				}
				$choices = array();
				foreach ($row['choices'] as $value => $label) {
					$choices[(string)$value] = (string)$label;
				}
				$default = isset($row['default']) ? (string)$row['default'] : '';
				$rows[$row['key']] = array(
					'label' => isset($row['label']) ? (string)$row['label'] : $row['key'],
					'choices' => $choices,
					'default' => isset($choices[$default]) ? $default : (string)key($choices),
				);
			}
			$link = null;
			if (isset($group['link'][0], $group['link'][1]) && preg_match('~^(?:https://|[a-z]+\.php\?)~i', (string)$group['link'][0])) {
				$link = array((string)$group['link'][0], (string)$group['link'][1]);
			}
			$groups[$identifier] = array(
				'title' => (string)$group['title'],
				'note' => isset($group['note']) ? (string)$group['note'] : '',
				'link' => $link,
				'rows' => $rows,
			);
		}
		return $groups;
	}

	// Member $uid's choice for an add-on's setting (its settings() row $key), or $default.
	public static function user_setting($uid, $identifier, $key, $default = null)
	{
		$settings = THChatMessage::user_settings($uid);
		return isset($settings['addons'][$identifier][$key]) ? (string)$settings['addons'][$identifier][$key] : $default;
	}

	// The setting's name in the settings panel and the API ("addon:<identifier>:<key>").
	public static function setting_name($identifier, $key)
	{
		return 'addon:' . $identifier . ':' . $key;
	}

	// ---- bridges (add-ons that carry the chat to another service) ----

	// Whether a bridge may send this message (a th_chat_message row) outside the forum. $skip:
	// the source names its admin switched off, from the list in bridge_sources(); a bridge also
	// puts its own source in there, so what it brought in doesn't go back out.
	//
	// Members' messages in the general chat are always sent. Add-ons' messages are too, unless
	// their source is switched off or the add-on marked the message 'forum_only'. Private
	// messages, the notice and /clear never leave the forum.
	public static function bridgeable($row, $skip = array())
	{
		if (!$row || !empty($row['deleted']) || intval($row['to_uid']) != 0 || !empty($row['forum_only'])) {
			return false;
		}
		$source = isset($row['source']) ? (string)$row['source'] : '';
		$type = isset($row['type']) ? (string)$row['type'] : 'message';
		if ($source === '') {
			// Typed in the chat; 'alert' is the chat's own announcement of a ban or unban.
			return $type === 'message' || ($type === 'alert' && !in_array(self::CHAT_SOURCE, $skip, true));
		}
		return in_array($type, array('message', 'bot', 'alert'), true) && !in_array($source, $skip, true);
	}

	// What a bridge offers its admin to switch off, source => array('label' => text, 'color' =>
	// colour): the chat's own announcements, then the enabled add-ons that post messages, then
	// any other source still in the chat (an add-on that has since been removed).
	public static function bridge_sources()
	{
		$list = array(self::CHAT_SOURCE => array('label' => lang('plugin/th_chat', 'source_chat'), 'color' => ''));
		foreach (self::sources() as $source => $info) {
			if ($source !== '' && !isset($list[$source])) {
				$list[$source] = $info;
			}
		}
		// Only among the newest messages (a range of the primary key), not a scan of the table.
		$newest = intval(DB::result_first("SELECT MAX(id) FROM %t", array('th_chat_message')));
		foreach (DB::fetch_all("SELECT DISTINCT source FROM %t WHERE id>%d AND source<>''", array('th_chat_message', $newest - 5000)) as $row) {
			if (!isset($list[$row['source']])) {
				$list[$row['source']] = array('label' => $row['source'], 'color' => '');
			}
		}
		return $list;
	}

	// ---- running after the response ----

	// Runs call_user_func_array($callable, $args) when the script ends, after the response has
	// been sent to the browser, so the chat never waits for it.
	public static function defer($callable, $args = array())
	{
		if (!self::$deferred) {
			register_shutdown_function(array(__CLASS__, 'run_deferred'));
		}
		self::$deferred[] = array($callable, $args);
	}

	// Whether the browser already has the response: true, false (the deferred jobs run while it
	// may still be waiting, so they should use short timeouts), or null outside deferred jobs.
	public static function response_released()
	{
		return self::$released;
	}

	public static function run_deferred()
	{
		$jobs = self::$deferred;
		self::$deferred = array();
		if (!$jobs) {
			return;
		}
		self::$released = self::release_client();
		@set_time_limit(120);
		foreach ($jobs as $job) {
			try {
				call_user_func_array($job[0], $job[1]);
			} catch (Throwable $e) {
				self::log('defer', is_array($job[0]) ? implode('::', array_map('strval', $job[0])) : 'job', $e);
			}
		}
	}

	// Ends the response to the browser. Returns false when that isn't possible.
	private static function release_client()
	{
		if (PHP_SAPI === 'cli') {
			return true;
		}
		ignore_user_abort(true);
		if (function_exists('fastcgi_finish_request')) {
			return fastcgi_finish_request();
		}
		if (function_exists('litespeed_finish_request')) {
			litespeed_finish_request();
			return true;
		}
		// Apache mod_php and others: send what was output with its length, so the browser
		// treats the response as complete while this script carries on.
		if (headers_sent() || ini_get('zlib.output_compression')) {
			while (ob_get_level() > 0 && @ob_end_flush()) {
			}
			flush();
			return false;
		}
		$body = '';
		while (ob_get_level() > 0) {
			$part = ob_get_clean();
			if ($part === false) {
				break;
			}
			$body = $part . $body;
		}
		header_remove('Content-Encoding');
		header('Content-Length: ' . strlen($body));
		header('Connection: close');
		echo $body;
		flush();
		return true;
	}
}
