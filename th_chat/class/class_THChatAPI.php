<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}
require_once libfile('class/THChatMessage', 'plugin/th_chat');
require_once libfile('class/THChatPage', 'plugin/th_chat');
require_once libfile('class/THChatOnline', 'plugin/th_chat');
require_once libfile('class/THChat', 'plugin/th_chat');

// The chat's JSON API: plugin.php?id=th_chat:api&action=open|older|poll|send|delete|members|upload|settings|profile.
// The constructor does the checks every action shares; each action is one method.
class THChatAPI
{
	// action => array(changes something, refused to banned members).
	// Actions that change something need a member, a POST and the formhash.
	private static $actions = array(
		'open' => array(false, false),
		'older' => array(false, false),
		'poll' => array(false, false),
		'send' => array(true, true),
		'delete' => array(true, true),
		'members' => array(false, false),
		'upload' => array(true, true),
		'settings' => array(true, false),
		'profile' => array(false, false),
	);

	// The notice, as array('html' => shown, 'raw' => what was typed, for its editor), in
	// common_syscache. (Before 5.0.0's settings review it was also the "notice" plugin setting.)
	const NOTICE_CACHE = 'th_chat_notice_raw';

	private $action;
	private $config;
	private $uid;
	private $is_mod;
	private $is_site_mod;
	private $messages; // THChatMessage

	public static function run($action)
	{
		THChatLanguage::prepare(false);
		header('Content-Type: application/json; charset=utf-8');
		if (!isset(self::$actions[$action])) {
			http_response_code(404);
			self::respond(array('ok' => false, 'error' => 'unknown action'));
		}
		$api = new self($action);
		$api->$action();
	}

	private function __construct($action)
	{
		global $_G;
		$this->action = $action;
		loadcache('plugin');
		$this->config = $_G['cache']['plugin']['th_chat'];
		$this->uid = intval($_G['uid']);
		// Moderators (admins, super moderators and section moderators) delete, ban and unban;
		// site moderators (admins and super moderators) also edit the notice and clear the chat.
		$this->is_mod = in_array($_G['adminid'], array(1, 2, 3));
		$this->is_site_mod = in_array($_G['adminid'], array(1, 2));
		$this->messages = new THChatMessage();
		list($changes_something, $refused_to_banned) = self::$actions[$action];
		if ($changes_something) {
			if ($this->uid < 1) {
				$this->error(lang('plugin/th_chat', 'login_required'));
			}
			if ($_SERVER['REQUEST_METHOD'] != 'POST' || !isset($_GET['formhash']) || $_GET['formhash'] !== formhash()) {
				$this->error(lang('plugin/th_chat', 'refresh_page'));
			}
			if ($refused_to_banned && THChatMessage::is_banned($this->uid, $_G['groupid'])) {
				$this->error(lang('plugin/th_chat', 'banned'));
			}
		} elseif (THChatPage::hidden_from_guest($this->config)) {
			$this->error('login');
		}
	}

	private static function respond($data)
	{
		if (is_array($data) && !empty($data['ok']) && (THChat::addons_have('badges') || THChat::addons_have('bots'))) {
			$badges = THChat::badges(self::member_uids($data));
			if ($badges) {
				// The add-ons' HTML after the names of the members in this answer (th_chat.js keeps it).
				$data['badges'] = $badges;
			}
		}
		if (is_array($data) && !empty($data['ok']) && THChat::addons_have('message_tags')) {
			$ids = array();
			foreach (isset($data['messages']) ? (array)$data['messages'] : array() as $message) {
				$ids[] = isset($message['id']) ? $message['id'] : 0;
			}
			foreach (isset($data['events']) ? (array)$data['events'] : array() as $event) {
				$ids[] = isset($event['message']['id']) ? $event['message']['id'] : 0;
			}
			$tags = THChat::message_tags($ids);
			if ($tags) {
				// The add-ons' HTML under these messages ('' = none any more).
				$data['tags'] = $tags;
			}
		}
		exit(json_encode($data));
	}

	// The members an answer shows: message authors, the online or private-chat list, the private
	// chat's partner, the member menu's member.
	private static function member_uids($data)
	{
		$uids = array();
		foreach (isset($data['messages']) ? (array)$data['messages'] : array() as $message) {
			$uids[] = isset($message['uid']) ? $message['uid'] : 0;
		}
		foreach (isset($data['events']) ? (array)$data['events'] : array() as $event) {
			$uids[] = isset($event['message']['uid']) ? $event['message']['uid'] : 0;
		}
		foreach (isset($data['sideList']['items']) ? (array)$data['sideList']['items'] : array() as $item) {
			$uids[] = isset($item['uid']) ? $item['uid'] : 0;
		}
		$uids[] = isset($data['partner']['uid']) ? $data['partner']['uid'] : 0;
		$uids[] = isset($data['member']['uid']) ? $data['member']['uid'] : 0;
		return $uids;
	}

	// Each action keeps the error shape th_chat.js expects from it.
	private function error($message)
	{
		if ($this->action == 'upload') {
			self::respond(array('error' => $message));
		}
		$data = array('ok' => false, 'error' => $message);
		if ($this->action == 'send') {
			$data['events'] = array();
		}
		self::respond($data);
	}

	private static function input($key)
	{
		return isset($_POST[$key]) ? $_POST[$key] : '';
	}

	private function unread_count()
	{
		return $this->uid ? intval(DB::result_first("SELECT count(*) FROM %t WHERE `to_uid`=%d AND `unread`=1 AND `deleted`=0", array('th_chat_message', $this->uid))) : 0;
	}

	// ---- open: a room's history, the side list (online members or private chats) and the notice ----

	private function open()
	{
		$uid = $this->uid;
		$room = $uid ? intval(self::input('room')) : 0;
		$list = $uid && self::input('list') ? 1 : 0;
		if ($room) {
			THChatMessage::mark_read($room, $uid);
		}
		// Read the change number first, so nothing changed while this request runs is missed by the next poll.
		$seq = intval(DB::result_first("SELECT seq FROM %t WHERE id=1", array('th_chat_seq')));
		$last_id = intval(DB::result_first("SELECT max(id) FROM %t", array('th_chat_message')));
		list($messages, $more) = $this->history_page($room, 0, $seq);
		$side_list = THChatOnline::get_list($this->config, $uid, $list);
		$partner = null;
		if ($room) {
			$bot = THChatBot::get($room);
			$member = $bot ? array('uid' => $bot['uid'], 'username' => $bot['name'], 'color' => $bot['color']) : DB::fetch_first("SELECT m.uid,m.username,g.color FROM %t m LEFT JOIN %t g ON m.groupid=g.groupid WHERE m.uid=%d", array('common_member', 'common_usergroup', $room));
			if ($member) {
				$partner = array('uid' => intval($member['uid']), 'name' => (string)$member['username'], 'color' => THChatMessage::safe_color($member['color']), 'avatar' => THChatBot::avatar_of($member['uid']));
			}
		}
		self::respond(array(
			'ok' => true,
			'seq' => $seq,
			'lastId' => $last_id,
			'room' => $room,
			'partner' => $partner,
			'messages' => $messages,
			'more' => $more,
			'sideList' => $side_list,
			'unread' => $this->unread_count(),
			'notice' => self::notice(),
			'noticeRaw' => $this->is_site_mod ? $this->notice_raw() : '',
		));
	}

	// One page of a room's history (as many messages as the chat opens with), oldest first, before
	// message $before_id (0 = the newest), and whether there are older ones. $max_seq: leave out
	// messages changed after it (open: the next poll brings them).
	private function history_page($room, $before_id, $max_seq = 0)
	{
		$limit = max(1, intval($this->config['initial_messages']));
		$rows = $this->messages->fetch_messages($this->uid, $room, 0, $limit + 1, true, $before_id);
		$more = count($rows) > $limit;
		$kept = array();
		foreach (array_slice($rows, 0, $limit) as $row) {
			if ($row['type'] == 'clear') {
				// Nothing before a clear is shown.
				$more = false;
			}
			if (!$max_seq || $row['seq'] <= $max_seq) {
				$kept[] = $row;
			}
		}
		return array($this->messages->history($kept, $this->uid, $this->is_mod), $more);
	}

	// ---- older: the page of a room's history before a message (scrolling back) ----

	private function older()
	{
		$room = $this->uid ? intval(self::input('room')) : 0;
		$before = intval(self::input('before'));
		if ($before < 1) {
			self::respond(array('ok' => false, 'error' => 'before'));
		}
		list($messages, $more) = $this->history_page($room, $before);
		self::respond(array('ok' => true, 'room' => $room, 'messages' => $messages, 'more' => $more));
	}

	// The notice as shown (HTML); a forum not upgraded yet still has it in the plugin settings.
	public static function notice()
	{
		global $_G;
		loadcache(self::NOTICE_CACHE);
		$saved = isset($_G['cache'][self::NOTICE_CACHE]) ? $_G['cache'][self::NOTICE_CACHE] : null;
		if (is_array($saved) && isset($saved['html'])) {
			return (string)$saved['html'];
		}
		return isset($_G['cache']['plugin']['th_chat']['notice']) ? (string)$_G['cache']['plugin']['th_chat']['notice'] : '';
	}

	// What was typed for the notice (BBCode), for its editor.
	private function notice_raw()
	{
		global $_G;
		loadcache(self::NOTICE_CACHE);
		$saved = isset($_G['cache'][self::NOTICE_CACHE]) ? $_G['cache'][self::NOTICE_CACHE] : null;
		return is_array($saved) && isset($saved['raw']) ? (string)$saved['raw'] : '';
	}

	// The message delay (flood control) in seconds; values from before the settings review were
	// milliseconds.
	public static function message_delay($config)
	{
		$delay = isset($config['flood_delay']) ? intval($config['flood_delay']) : 1;
		return $delay >= 50 ? (int)ceil($delay / 1000) : max(0, $delay);
	}

	// ---- poll: every change after `seq` (new, edited, deleted or read messages) in the open room ----

	private function poll()
	{
		$uid = $this->uid;
		$seq = intval(self::input('seq'));
		$last_id = intval(self::input('lastId'));
		$room = $uid ? intval(self::input('room')) : 0;
		$list = $uid && self::input('list') ? 1 : 0;
		$side_list = (bool)self::input('includeSideList');
		// Most polls find nothing new: when the change number hasn't moved since the client's, one
		// read of it is all (no messages to fetch, nothing new to mark read).
		$changed = $seq < 1 || intval(DB::result_first("SELECT seq FROM %t WHERE id=1", array('th_chat_seq'))) > $seq;
		$rows = array();
		$events = array();
		$sound = array('general' => false, 'private' => false);
		if ($changed) {
			if ($room) {
				THChatMessage::mark_read($room, $uid);
			}
			$rows = $this->changes_since($room, $seq);
			list($events, $sound) = $this->messages->events($rows, $uid, $room, THChatMessage::user_settings($uid), $this->is_mod, $last_id);
		}
		$response = array(
			'ok' => true,
			'seq' => $rows ? intval($rows[0]['seq']) : $seq,
			'events' => $events,
			'sound' => $sound,
		);
		// The unread number changes with a change (a new or deleted private message), or when the
		// member reads a private chat in another tab: then it waits for the side list (15 seconds).
		if ($changed || $side_list) {
			$response['unread'] = $this->unread_count();
		}
		// The client asks for the side list every 15 seconds and when it switches lists.
		if ($side_list) {
			$response['sideList'] = THChatOnline::get_list($this->config, $uid, $list);
		}
		// Add-ons may check for news after a poll (th_chat_discord reads the Discord channel).
		THChat::poll_event($uid);
		self::respond($response);
	}

	// ---- send: a message or a slash command; answers with the changes since `seq`, like a poll ----

	private function send()
	{
		global $_G;
		$config = $this->config;
		$uid = $this->uid;
		$is_mod = $this->is_mod;
		$delay = self::message_delay($config);
		if (!$is_mod && $delay) {
			$last_time = DB::result_first("SELECT `time` FROM %t WHERE `uid`=%d ORDER BY `id` DESC LIMIT 1", array('th_chat_message', $uid));
			if ($last_time > TIMESTAMP - $delay) {
				$this->error(lang('plugin/th_chat', 'too_fast'));
			}
		}
		$text = trim((string)self::input('text'));
		$raw = $text;
		$seq = intval(self::input('seq'));
		$last_id = intval(self::input('lastId'));
		$to_uid = intval(self::input('toUid'));
		$reply_id = intval(self::input('replyId'));
		$command = (string)self::input('command');
		// What the message box was doing: nothing (a new message), the notice, or editing a message.
		if ($command !== '' && $command !== 'notice' && !preg_match('/^edit [1-9][0-9]*$/', $command)) {
			$this->error(lang('plugin/th_chat', 'message_not_found'));
		}
		$type = 'message';
		$edit_id = 0;
		$clears_older = false;
		// A GIF from the GIF button instead of text: a new message (maybe a reply), never an edit.
		$gif = '';
		if ((string)self::input('gifUrl') !== '') {
			if (!THChatPage::gif_config($config)) {
				$this->error(lang('plugin/th_chat', 'gif_not_allowed'));
			}
			$gif = THChatMessage::gif_html(self::input('gifUrl'), self::input('gifWidth'), self::input('gifHeight'), self::input('gifTitle'));
			if ($gif === '') {
				$this->error(lang('plugin/th_chat', 'gif_invalid'));
			}
			$command = '';
			// As BBCode for add-ons (th_chat_discord posts it as an image).
			$text = $raw = '[img]' . self::input('gifUrl') . '[/img]';
		}
		if ($text === '') {
			$this->error(lang('plugin/th_chat', 'empty_message'));
		}
		if ($gif === '' && $command === '' && $text[0] === '/') {
			if (substr($text, 0, 2) === '//') {
				// "//text" posts "/text".
				$text = $raw = substr($text, 1);
			} else {
				list($type, $text) = $this->slash_command($text, $to_uid);
				if ($type === null) {
					$this->respond_changes($seq, $last_id, $text);
				}
				$to_uid = 0;
				$raw = null;
				$clears_older = $type == 'clear';
			}
		}
		if ($command == "notice") {
			if (!$this->is_site_mod) {
				$this->error(lang('plugin/th_chat', 'command_not_allowed', array('name' => 'notice')));
			}
			$type = 'notice';
			$to_uid = 0;
		} elseif ($command !== '') {
			$edit_id = intval(substr($command, 5));
			$edited = DB::fetch_first("SELECT * FROM %t WHERE id=%d", array('th_chat_message', $edit_id));
			if (!$edited || $edited['deleted']) {
				$this->error(lang('plugin/th_chat', 'message_not_found'));
			}
			if (!THChatMessage::may_edit($edited, $uid, $is_mod)) {
				$this->error(lang('plugin/th_chat', 'edit_not_allowed'));
			}
			$to_uid = intval($edited['to_uid']);
		}
		if ($gif === '' && mb_strlen($text) > $config['max_length']) {
			$this->error(lang('plugin/th_chat', 'message_too_long'));
		}
		if ($uid == $to_uid) {
			$this->error(lang('plugin/th_chat', 'message_to_self'));
		}
		// An add-on may take a new message before it is saved (a game's answer).
		if (!$edit_id && $type === 'message' && $gif === '' && $command === '' && THChat::addons_have('before_message')) {
			$taken = THChat::before_message(array('uid' => $uid, 'to_uid' => $to_uid, 'text' => $raw, 'reply_id' => $reply_id));
			if (isset($taken['error'])) {
				$this->error((string)$taken['error']);
			}
			if ($taken !== null) {
				$this->respond_changes($seq, $last_id, (string)$taken['info']);
			}
		}
		if ($gif !== '') {
			$text = $gif;
		} else {
			$censored = censor($text, NULL, TRUE);
			if (is_array($censored)) {
				$this->error(strpos($censored['message'], ' ') === false ? lang('message', $censored['message']) : $censored['message']);
			}
			$html_on = $config['allow_html'] && !empty($_G['group']['allowhtml']);
			// The group's link permission (censor() already refused links for 0, and made [url] plain
			// text for 2): 1 (links need a moderator) gets plain text too, and only 3 gets plain URLs
			// turned into links.
			$post_url = isset($_G['group']['allowposturl']) ? intval($_G['group']['allowposturl']) : 3;
			if ($post_url == 1) {
				$censored = preg_replace("/\[url(=((https?|ftp|gopher|news|telnet|rtsp|mms|callto|bctp|thunder|qqdl|synacast){1}:\/\/|www\.|mailto:|tel:|magnet:)?([^\r\n\[\"']+?))?\](.+?)\[\/url\]/is", '\\5', $censored);
			}
			$text_config = $config;
			if ($post_url != 3) {
				$text_config['auto_link_urls'] = 0;
			}
			$text = THChatMessage::bbcode_html($censored, $text_config, $config['allow_custom_bbcode'] ? $_G['groupid'] : 0, $html_on);
			if ($type == 'notice') {
				savecache(self::NOTICE_CACHE, array('html' => $text, 'raw' => $raw));
			}
			// Emoji are styled by th_chat.js when the message is shown.
			$text = $this->messages->link_mentions($text);
		}
		if ($edit_id) {
			// Editing keeps a reply's copy of the original (replies from before 5.0.0 kept one in html).
			if (preg_match('/\[quota\].*?\[\/quota\]/s', $edited['html'], $kept_quote)) {
				$text = $kept_quote[0] . $text;
			}
			THChatMessage::update($edit_id, array(
				'html' => $text,
				'raw' => $raw,
				'edit_time' => TIMESTAMP,
				'edit_uid' => $uid,
			));
			THChat::message_event('edit', $edit_id);
		} else {
			// A reply points at the message it replies to (replyId), and maybe the part of it that
			// was replied to (replyPart); the original is drawn from there when the reply is shown.
			$reply_uid = 0;
			$reply = array(0, '', 0);
			if ($reply_id > 0 && $type == 'message') {
				$reply = $this->messages->reply_to($reply_id, $uid, $to_uid, self::input('replyPart'));
				$reply_uid = $reply[2];
			}
			$row = array(
				'uid' => $uid,
				'to_uid' => $to_uid,
				'type' => $type,
				'html' => $text,
				// What was typed: to edit a message from, and the notice's editor starts from it.
				'raw' => in_array($type, array('message', 'notice'), true) ? $raw : null,
				'reply_uid' => $reply_uid,
				'unread' => $to_uid > 0 ? 1 : 0,
				'ip' => $_G['clientip'],
			);
			if ($reply[0]) {
				$row['reply_id'] = $reply[0];
				$row['reply_part'] = $reply[1];
			}
			$new_id = THChatMessage::insert($row);
			if ($clears_older) {
				DB::query("DELETE FROM %t WHERE to_uid=0 AND id<%d", array('th_chat_message', $new_id));
			} else {
				THChatMessage::trim($config, $uid, $to_uid);
			}
			THChat::message_event('message', $new_id);
		}
		$this->respond_changes($seq, $last_id);
	}

	// The changed rows after $seq. When there are more than a room opens with (a laptop back from
	// sleep), the client is told to open the room again instead (reset): the rows in between would
	// be missing. (seq 0 asks for the newest rows.)
	private function changes_since($room, $seq)
	{
		$limit = max(1, intval($this->config['initial_messages']));
		$rows = $this->messages->fetch_messages($this->uid, $room, $seq, $limit + 1);
		if ($seq > 0 && count($rows) > $limit) {
			self::respond(array('ok' => true, 'reset' => true, 'seq' => $seq, 'events' => array()));
		}
		return $rows;
	}

	// Answers a send with the changes since `seq`, like a poll; $info is shown to the sender.
	private function respond_changes($seq, $last_id, $info = '')
	{
		$info = trim($info . ' ' . THChat::told());
		$room = intval(self::input('room'));
		$rows = $this->changes_since($room, $seq);
		list($events, $sound) = $this->messages->events($rows, $this->uid, $room, THChatMessage::user_settings($this->uid), $this->is_mod, $last_id);
		$response = array(
			'ok' => true,
			'seq' => $rows ? intval($rows[0]['seq']) : $seq,
			'events' => $events,
			'sound' => $sound,
		);
		if ($info !== '') {
			$response['info'] = $info;
		}
		self::respond($response);
	}

	// Ban durations: "30m", "1h", "1d", "7d" (any number of minutes, hours or days up to a year) or "perm".
	const BAN_DEFAULT = '1h';
	const BAN_FOREVER = 4294967295;

	// Runs a command typed as "/name arguments": the moderator commands /ban, /unban and /clear,
	// or an add-on's command (THChat::commands()). The chat box handles /msg, /notice and /help
	// itself (th_chat.js), so they never reach the server. Errors are answered here; otherwise
	// returns array(type, text) of the chat message that announces a moderator command (BBCode,
	// in the language of the moderator's request), or array(null, info) after an add-on's command.
	// $to_uid: the private chat the command was typed in (0 = general chat).
	private function slash_command($text, $to_uid)
	{
		global $_G;
		$arguments = preg_split('/\s+/', substr($text, 1));
		$name = strtolower(array_shift($arguments));
		$result = THChat::run_command($name, trim(substr($text, strlen($name) + 1)), array('uid' => $this->uid, 'to_uid' => $to_uid));
		if ($result !== null) {
			if (!empty($result['error'])) {
				$this->error((string)$result['error']);
			}
			return array(null, isset($result['info']) ? (string)$result['info'] : '');
		}
		$user = '@' . lang('plugin/th_chat', 'command_user');
		$usages = array(
			'ban' => '/ban ' . $user . ' [30m|1h|1d|7d|perm]',
			'unban' => '/unban ' . $user,
			'clear' => '/clear',
		);
		if (!isset($usages[$name])) {
			$this->error(lang('plugin/th_chat', 'unknown_command', array('name' => $name)));
		}
		if (!$this->is_mod || ($name == 'clear' && !$this->is_site_mod)) {
			$this->error(lang('plugin/th_chat', 'command_not_allowed', array('name' => $name)));
		}
		$max_arguments = array('ban' => 2, 'unban' => 1, 'clear' => 0);
		if (count($arguments) > $max_arguments[$name] || ($name != 'clear' && !$arguments)) {
			$this->error(lang('plugin/th_chat', 'command_usage', array('usage' => $usages[$name])));
		}
		if ($name == 'clear') {
			return array('clear', lang('plugin/th_chat', 'notice_clear'));
		}
		$seconds = 0;
		if ($name == 'ban') {
			$seconds = self::ban_seconds(isset($arguments[1]) ? $arguments[1] : self::BAN_DEFAULT);
			if ($seconds === false) {
				$this->error(lang('plugin/th_chat', 'bad_duration'));
			}
		}
		// The exact username, with or without the @ (compared the way the database compares usernames).
		$username = preg_replace('/^@/', '', $arguments[0]);
		$target = $username === '' ? null : DB::fetch_first("SELECT m.uid,m.username,m.adminid,n.ban_until FROM %t m LEFT JOIN %t n ON m.uid=n.uid WHERE m.username=%s", array('common_member', 'th_chat_user', $username));
		if (!$target) {
			$this->error(lang('plugin/th_chat', 'member_not_found', array('name' => $username)));
		}
		// Staff can only ban or unban members of a lower rank (adminid 1 > 2 > 3 > 0), never themselves.
		if ($target['uid'] == $this->uid || ($target['adminid'] > 0 && $target['adminid'] <= $_G['adminid'])) {
			$this->error(lang('plugin/th_chat', $name == 'ban' ? 'ban_not_allowed' : 'unban_not_allowed'));
		}
		if ($name == 'unban') {
			if ($target['ban_until'] <= TIMESTAMP) {
				$this->error(lang('plugin/th_chat', 'not_banned', array('name' => $target['username'])));
			}
			THChatMessage::save_user($target['uid'], array('ban_until' => 0));
			return array('alert', lang('plugin/th_chat', 'notice_unban', array('username' => $target['username'])));
		}
		$ban_until = $seconds ? TIMESTAMP + $seconds : self::BAN_FOREVER;
		THChatMessage::save_user($target['uid'], array('ban_until' => $ban_until));
		return array('alert', $seconds
			? lang('plugin/th_chat', 'notice_ban_until', array('username' => $target['username'], 'time' => date("d/m/Y H:i:s", $ban_until)))
			: lang('plugin/th_chat', 'notice_ban_forever', array('username' => $target['username'])));
	}

	// Seconds for a ban duration (0 = forever), or false when it isn't one.
	private static function ban_seconds($duration)
	{
		$duration = strtolower($duration);
		if ($duration === 'perm') {
			return 0;
		}
		$units = array('m' => 60, 'h' => 3600, 'd' => 86400);
		if (!preg_match('/^([1-9][0-9]{0,5})([mhd])$/', $duration, $match)) {
			return false;
		}
		$seconds = intval($match[1]) * $units[$match[2]];
		return $seconds <= 366 * 86400 ? $seconds : false;
	}

	// ---- delete: a moderator removes message `messageId` (from the message menu) ----
	// (Not `id`: Discuz merges POST fields into $_GET, where id is the plugin.)

	private function delete()
	{
		if (!$this->is_mod) {
			$this->error(lang('plugin/th_chat', 'delete_not_allowed'));
		}
		$id = intval(self::input('messageId'));
		$message = DB::fetch_first("SELECT id,uid,to_uid,deleted FROM %t WHERE id=%d", array('th_chat_message', $id));
		// A private message: only for a moderator in that chat, or a site moderator.
		$private_other = $message && $message['to_uid'] != 0 && !in_array($this->uid, array(intval($message['uid']), intval($message['to_uid'])), true);
		if (!$message || $message['deleted'] || ($private_other && !$this->is_site_mod)) {
			$this->error(lang('plugin/th_chat', 'message_not_found'));
		}
		// Kept (but never shown) until old messages are trimmed; the change number tells open chats.
		THChatMessage::update($id, array('deleted' => 1));
		THChat::message_event('delete', $id);
		self::respond(array(
			'ok' => true,
			'info' => lang('plugin/th_chat', 'deleted'),
			'events' => array(array('type' => 'delete', 'id' => $id)),
		));
	}

	// ---- members: up to 8 members whose username starts with `q`, for the @mention list ----

	private function members()
	{
		if ($this->uid < 1) {
			$this->error(lang('plugin/th_chat', 'login_required'));
		}
		$prefix = trim((string)self::input('q'));
		$members = array();
		// Usernames are short; a longer prefix can't match anything.
		if ($prefix !== '' && mb_strlen($prefix) <= 32) {
			// A prefix match, which can use the username index; \, % and _ in the prefix match themselves.
			$rows = DB::fetch_all("SELECT m.uid,m.username,g.color FROM %t m LEFT JOIN %t g ON m.groupid=g.groupid WHERE m.username LIKE %s ORDER BY m.username LIMIT 8", array('common_member', 'common_usergroup', addcslashes($prefix, '\\%_') . '%'));
			foreach ($rows as $row) {
				$members[] = array(
					'uid' => intval($row['uid']),
					'name' => (string)$row['username'],
					'color' => THChatMessage::safe_color($row['color']),
					'avatar' => avatar($row['uid'], 'small', 1),
				);
			}
			$lower = mb_strtolower($prefix, 'UTF-8');
			foreach (THChatBot::all() as $bot) {
				if ($bot['active'] && count($members) < 10 && mb_strpos(mb_strtolower($bot['name'], 'UTF-8'), $lower) === 0) {
					$members[] = array('uid' => $bot['uid'], 'name' => $bot['name'], 'color' => $bot['color'], 'avatar' => THChatBot::avatar($bot['uid']));
				}
			}
		}
		self::respond(array('ok' => true, 'members' => $members));
	}

	// ---- upload: an image for the message box; answers with its URL ----

	private function upload()
	{
		global $_G;
		$config = $this->config;
		if (!THChatPage::can_upload($config)) {
			$this->error(lang('plugin/th_chat', 'image_disabled'));
		}
		$dir = dirname(__DIR__) . '/img_up';
		if (!empty($config['image_cleanup_days']) && $config['image_cleanup_days'] > 0) {
			$lock_file = DISCUZ_ROOT . './data/th_chat_cleanup.lock';
			if (!is_file($lock_file) || filemtime($lock_file) < TIMESTAMP - 3600) {
				@touch($lock_file);
				self::cleanup_images($dir, intval($config['image_cleanup_days']));
			}
		}

		$max_size = 0;
		if (!empty($_G['group']['maxattachsize'])) {
			$max_size = intval($_G['group']['maxattachsize']);
		} else {
			$max_size = @ini_get('upload_max_filesize');
			$unit = strtolower(substr($max_size, -1, 1));
			$max_size = intval($max_size);
			if ($unit == 'k') {
				$max_size = $max_size * 1024;
			} elseif ($unit == 'm') {
				$max_size = $max_size * 1024 * 1024;
			} elseif ($unit == 'g') {
				$max_size = $max_size * 1024 * 1024 * 1024;
			}
		}
		$today_count = 0;
		$today_size = 0;
		foreach (glob($dir . '/' . $this->uid . '_' . date('Ymd', TIMESTAMP) . '*') as $filename) {
			$today_count++;
			$today_size += filesize($filename);
		}
		if ($_G['group']['maxattachnum'] && $today_count >= $_G['group']['maxattachnum']) {
			$this->error(lang('plugin/th_chat', 'image_daily_count', array('count' => intval($_G['group']['maxattachnum']))));
		}
		if ($_G['group']['maxsizeperday'] && $today_size >= $_G['group']['maxsizeperday']) {
			$this->error(lang('plugin/th_chat', 'image_daily_size', array('size' => sizecount($_G['group']['maxsizeperday']))));
		}

		$file = isset($_FILES['pictures']) ? $_FILES['pictures'] : null;
		if (!$file || is_array($file['error'])) {
			$this->error(lang('plugin/th_chat', 'image_no_file'));
		}
		if ($file['error'] == UPLOAD_ERR_INI_SIZE || $file['error'] == UPLOAD_ERR_FORM_SIZE) {
			$this->error(lang('plugin/th_chat', 'image_too_large'));
		}
		if ($file['error'] != UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
			$this->error(lang('plugin/th_chat', 'image_upload_failed'));
		}
		if ($file['size'] < 1 || ($max_size && $file['size'] > $max_size)) {
			$this->error(lang('plugin/th_chat', 'image_max_size', array('size' => sizecount($max_size))));
		}
		// The file type comes from the image data, never from the file name.
		$extensions = array(IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp');
		$image = @getimagesize($file['tmp_name']);
		if (!$image || !isset($extensions[$image[2]]) || $image[0] < 1 || $image[1] < 1) {
			$this->error(lang('plugin/th_chat', 'image_bad_type'));
		}
		if (!is_dir($dir)) {
			@mkdir($dir, 0755);
			@touch($dir . '/index.htm');
		}
		$name = $this->uid . '_' . date('YmdHis', TIMESTAMP) . '_' . random(6) . '.' . $extensions[$image[2]];
		if (!@move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
			$this->error(lang('plugin/th_chat', 'image_save_failed'));
		}
		@chmod($dir . '/' . $name, 0644);
		self::respond(array('url' => $_G['siteurl'] . 'source/plugin/th_chat/img_up/' . $name));
	}

	private static function cleanup_images($dir, $days)
	{
		if ($days <= 0 || !is_dir($dir)) {
			return;
		}
		$cutoff_time = TIMESTAMP - ($days * 86400);
		foreach (glob($dir . '/*') as $file) {
			if (is_file($file) && basename($file) != 'index.htm' && filemtime($file) < $cutoff_time) {
				@unlink($file);
			}
		}
	}

	// ---- profile: a member's card for the member menu (th_chat.js showProfile) ----

	private function profile()
	{
		global $_G;
		if ($this->uid < 1) {
			$this->error(lang('plugin/th_chat', 'login_required'));
		}
		$uid = intval(self::input('uid'));
		$bot = THChatBot::get($uid);
		if ($bot) {
			// A bot: what its add-on says about it, and no forum pages or bans.
			self::respond(array('ok' => true, 'member' => array(
				'uid' => $uid,
				'name' => $bot['name'],
				'color' => $bot['color'],
				'group' => $bot['about'],
				'avatar' => THChatBot::avatar($uid),
				'self' => false,
				'bot' => true,
				'bannedUntil' => 0,
				'canBan' => false,
				'extra' => THChat::member_menu($uid, $this->uid),
			)));
		}
		$member = $uid > 0 ? DB::fetch_first("SELECT m.uid,m.username,m.adminid,g.grouptitle,g.color,n.ban_until FROM %t m LEFT JOIN %t g ON m.groupid=g.groupid LEFT JOIN %t n ON m.uid=n.uid WHERE m.uid=%d", array('common_member', 'common_usergroup', 'th_chat_user', $uid)) : null;
		if (!$member) {
			$this->error(lang('plugin/th_chat', 'member_not_found', array('name' => 'UID ' . $uid)));
		}
		$is_self = $uid == $this->uid;
		$ban_until = intval($member['ban_until']);
		self::respond(array('ok' => true, 'member' => array(
			'uid' => $uid,
			'name' => (string)$member['username'],
			'color' => THChatMessage::safe_color($member['color']),
			'group' => trim(strip_tags((string)$member['grouptitle'])),
			'avatar' => avatar($uid, 'middle', 1),
			'self' => $is_self,
			// 0 = not banned, -1 = banned for good, otherwise until that time.
			'bannedUntil' => $ban_until > TIMESTAMP ? ($ban_until == self::BAN_FOREVER ? -1 : $ban_until) : 0,
			// Staff can only ban members of a lower rank (adminid 1 > 2 > 3 > 0); the ban
			// command checks it again.
			'canBan' => $this->is_mod && !$is_self && ($member['adminid'] == 0 || $member['adminid'] > $_G['adminid']),
			'extra' => THChat::member_menu($uid, $this->uid),
		)));
	}

	// ---- settings: saved from the settings panel; answers with the saved values ----

	private function settings()
	{
		$settings = array();
		$settings['sound_general'] = self::input('sound_general') == 1 ? 1 : 0;
		$settings['sound_private'] = self::input('sound_private') == 1 ? 1 : 0;
		if (in_array(self::input('theme'), THChatPage::$themes, true)) {
			$settings['theme'] = self::input('theme');
		}
		if (in_array(self::input('font_size'), THChatPage::$font_sizes, true)) {
			$settings['font_size'] = self::input('font_size');
		}
		if (in_array(self::input('chat_height'), THChatPage::$chat_heights, true)) {
			$settings['chat_height'] = self::input('chat_height');
		}
		// The add-ons' settings (THChat::addon_settings()): only their own choices are kept, and a
		// setting that isn't sent keeps its saved value.
		$saved = THChatMessage::user_settings($this->uid);
		foreach (THChat::addon_settings($this->uid) as $identifier => $group) {
			foreach ($group['rows'] as $key => $row) {
				$value = (string)self::input(THChat::setting_name($identifier, $key));
				if (isset($row['choices'][$value])) {
					$settings['addons'][$identifier][$key] = $value;
				} elseif (isset($saved['addons'][$identifier][$key])) {
					$settings['addons'][$identifier][$key] = $saved['addons'][$identifier][$key];
				}
			}
		}
		THChatMessage::save_user($this->uid, array('settings' => json_encode($settings)));
		self::respond(array('ok' => true, 'info' => lang('plugin/th_chat', 'settings_saved'), 'settings' => $settings));
	}
}
