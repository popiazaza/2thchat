<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}
require_once libfile('class/THChatBot', 'plugin/th_chat');
require_once libfile('class/THChatSchema', 'plugin/th_chat');

// Reads and writes chat messages (th_chat_message, see class_THChatSchema.php) and turns them into
// plain data for th_chat.js, which builds the HTML.
class THChatMessage
{
	// ---- writing ----

	// Next change number. Every insert, edit, delete or read takes one, so clients can poll
	// for "everything after the last number I saw".
	public static function next_seq()
	{
		DB::query("UPDATE %t SET seq=LAST_INSERT_ID(seq+1) WHERE id=1", array('th_chat_seq'));
		$seq = intval(DB::result_first("SELECT LAST_INSERT_ID()"));
		if ($seq < 1) {
			// The counter row is missing (for example after a manual table copy); recreate it.
			$max = intval(DB::result_first("SELECT MAX(seq) FROM %t", array('th_chat_message')));
			DB::query("REPLACE INTO %t (id, seq) VALUES (1, %d)", array('th_chat_seq', $max + 1));
			$seq = $max + 1;
		}
		return $seq;
	}

	public static function insert($row)
	{
		$row += array(
			'uid' => 0,
			'to_uid' => 0,
			'type' => 'message',
			'html' => '',
			'reply_uid' => 0,
			'time' => TIMESTAMP,
			'unread' => 0,
			'ip' => '',
		);
		self::lock();
		$row['seq'] = self::next_seq();
		$id = DB::insert('th_chat_message', $row, true);
		self::unlock();
		return $id;
	}

	public static function update($id, $data)
	{
		self::lock();
		$data['seq'] = self::next_seq();
		DB::update('th_chat_message', $data, DB::field('id', $id));
		self::unlock();
	}

	// Writers take their change number and save the row one at a time. Otherwise a row could be
	// saved after one with a higher number, and a poll in between would never see it.
	private static function lock()
	{
		DB::result_first("SELECT GET_LOCK(%s, 5)", array(DB::table('th_chat_message') . '_write'));
	}

	private static function unlock()
	{
		DB::result_first("SELECT RELEASE_LOCK(%s)", array(DB::table('th_chat_message') . '_write'));
	}

	// Marks private messages from $sender_uid to $receiver_uid as read (up to message $up_to_id,
	// 0 = all): they no longer count in the receiver's unread number. The sender isn't told
	// (no read receipts), so the messages keep their change number. Returns true when something
	// changed.
	public static function mark_read($sender_uid, $receiver_uid, $up_to_id = 0)
	{
		$where = DB::format('`uid`=%d AND `to_uid`=%d AND `unread`=1', array($sender_uid, $receiver_uid)) . ($up_to_id ? DB::format(' AND `id`<=%d', array($up_to_id)) : '');
		DB::query("UPDATE %t SET `unread`=0 WHERE $where", array('th_chat_message'));
		return DB::affected_rows() > 0;
	}

	// ---- message text ----

	// Discuz's word filter with member group $groupid's settings, not the current visitor's.
	// Returns the filtered text, or false when it contains a banned word.
	public static function censor_as($groupid, $text)
	{
		global $_G;
		$cache_name = 'usergroup_' . intval($groupid);
		loadcache($cache_name);
		$saved = isset($_G['group']) ? $_G['group'] : array();
		$_G['group'] = isset($_G['cache'][$cache_name]) && is_array($_G['cache'][$cache_name]) ? $_G['cache'][$cache_name] : array();
		$_G['group'] += array('ignorecensor' => 0, 'allowposturl' => 3);
		try {
			$result = censor($text, NULL, TRUE);
		} finally {
			$_G['group'] = $saved;
		}
		return is_array($result) ? false : $result;
	}

	// BBCode typed in the chat as HTML, with the chat's settings: what discuzcode() may format,
	// plain URLs made links, and links to public threads showing the thread title.
	// $custom_groupid: the member group whose custom BBCodes apply (0 = none); $html_on: allow HTML.
	public static function bbcode_html($text, $config, $custom_groupid = 0, $html_on = false)
	{
		include_once DISCUZ_ROOT . '/source/function/function_discuzcode.php';
		if ($config['auto_link_urls']) {
			$text = preg_replace('/(?<=^|\s)((http|https):\/\/)([a-z0-9-]+\.)?[a-z0-9-]+(\.[a-z]{2,6}){1,3}(\/[a-z0-9.,_\/~#&=;%+?-]*)?/is', '[url]$0[/url]', $text);
		}
		$text = self::thread_titles($text, $html_on);
		// Members can't type their own quote markers.
		$text = preg_replace('/\[quota\](.*?)\[\/quota\]/s', '[quota]$1[[color=#fff][/color]/quota]', $text);
		$text = str_replace("[media]", "[media=x,320,180]", $text);
		// discuzcode() takes "off" switches; a negative group id makes it parse that group's custom BBCodes.
		$smilies_off = $config['allow_smilies'] ? 0 : 1;
		$bbcode_off = $config['allow_bbcode'] ? 0 : 1;
		// Extra and custom Discuz! Code are one setting (custom codes need the extra ones).
		$hidden_bbcode_off = $config['allow_custom_bbcode'] ? 0 : 1;
		$allow_bbcode = $custom_groupid ? -intval($custom_groupid) : 1;
		return discuzcode($text, $smilies_off, $bbcode_off, $html_on ? 1 : 0, 1, $allow_bbcode, $config['allow_images'], 1, 0, $hidden_bbcode_off, 0, $config['allow_media']);
	}

	// Links to forum threads show the thread title, but only for threads everyone may read.
	// $html_on: the message may contain HTML, so the title (stored escaped) stays escaped.
	public static function thread_titles($text, $html_on = false)
	{
		global $_G;
		preg_match_all('/\[url\]' . preg_quote($_G['siteurl'], '/') . '(.*?)\[\/url\]/s', $text, $urls, PREG_SET_ORDER);
		foreach ($urls as $url) {
			$tid = 0;
			if (preg_match('/tid=(\d+)/i', $url[0], $match)) {
				$tid = intval($match[1]);
			} elseif (is_array($_G['setting']['rewritestatus']) && in_array('forum_viewthread', $_G['setting']['rewritestatus']) && !empty($_G['setting']['rewriterule']['forum_viewthread'])) {
				preg_match_all('/(\{tid\})|(\{page\})|(\{prevpage\})/', $_G['setting']['rewriterule']['forum_viewthread'], $placeholders);
				$tid_group = array_search('{tid}', $placeholders[0]);
				if ($tid_group !== false) {
					$tid_group = $tid_group + 1;
					$rule_pattern = preg_quote($_G['setting']['rewriterule']['forum_viewthread'], '/');
					$rule_pattern = str_replace(array('\{tid\}', '\{page\}', '\{prevpage\}'), '(\d+?)', $rule_pattern);
					if (preg_match('/' . $rule_pattern . '/i', $url[0], $match)) {
						$tid = intval($match[$tid_group]);
					}
				}
			}
			if ($tid) {
				$thread = C::t('forum_thread')->fetch($tid);
				if ($thread && $thread['displayorder'] >= 0) {
					$forum = C::t('forum_forum')->fetch_info_by_fid($thread['fid']);
					$is_public = $forum && $forum['status'] == 1 && empty($forum['password']) && (empty($forum['viewperm']) || strpos("\t" . trim($forum['viewperm']) . "\t", "\t7\t") !== false);
					if ($is_public) {
						$subject = str_replace(array('[', ']'), array('&#91;', '&#93;'), $thread['subject']);
						$text = str_replace($url[0], '[url=' . $url[1] . ']' . ($html_on ? $subject : htmlspecialchars_decode($subject, ENT_QUOTES)) . '[/url]', $text);
					}
				}
			}
		}
		return $text;
	}

	// Turns "@username" into a mention link. $text is HTML (discuzcode output), so only
	// text outside tags and outside existing links is touched.
	public function link_mentions($text)
	{
		if (strpos($text, '@') === false) {
			return $text;
		}
		$parts = preg_split('/(<[^>]*>)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
		$in_link = 0;
		foreach ($parts as $i => $part) {
			if ($part === '') {
				continue;
			}
			if ($part[0] === '<') {
				if (preg_match('/^<a[\s>]/i', $part)) {
					$in_link++;
				} elseif (preg_match('/^<\/a>/i', $part)) {
					$in_link = max(0, $in_link - 1);
				}
				continue;
			}
			if ($in_link || strpos($part, '@') === false) {
				continue;
			}
			// Discuz usernames can't contain , * or %, so "@name," mentions name.
			$parts[$i] = preg_replace_callback('/@([^\s<>"\'&@,*%]+)/u', array($this, 'mention_link'), $part);
		}
		return implode('', $parts);
	}

	// preg_replace_callback() callback of link_mentions(): $match[1] is the username.
	private function mention_link($match)
	{
		$member = DB::fetch_first("SELECT m.uid,m.username,g.color FROM %t m LEFT JOIN %t g ON m.groupid=g.groupid WHERE m.username=%s LIMIT 1", array('common_member', 'common_usergroup', $match[1]));
		if (!$member) {
			$bot = THChatBot::by_name($match[1]);
			return $bot ? self::user_link($bot['uid'], $bot['name'], $bot['color'], '@') : $match[0];
		}
		return self::user_link($member['uid'], $member['username'], $member['color'], '@');
	}

	// A mention-style link. th_chat.js handles clicks on .thchat-mention (data-name).
	public static function user_link($uid, $username, $color, $prefix = '')
	{
		return '<a class="thchat-mention thchat-user-' . intval($uid) . '" data-name="' . dhtmlspecialchars($username) . '"' . self::color_attr($color) . '>' . $prefix . dhtmlspecialchars($username) . '</a>';
	}

	// The retention settings, run after a message is posted. keep_messages: messages kept in the
	// general chat. keep_private_messages: messages kept per private chat (0 = all, like Discuz's
	// own private messages); unread private messages are never deleted. Each run deletes at most
	// $batch rows, so a large first clean-up is spread over the next posts.
	public static function trim($config, $uid = 0, $to_uid = 0, $batch = 500)
	{
		$uid = intval($uid);
		$to_uid = intval($to_uid);
		if ($to_uid > 0) {
			$keep = isset($config['keep_private_messages']) ? intval($config['keep_private_messages']) : 0;
			$where = DB::format('((uid=%d AND to_uid=%d) OR (uid=%d AND to_uid=%d))', array($uid, $to_uid, $to_uid, $uid));
		} else {
			$keep = isset($config['keep_messages']) ? intval($config['keep_messages']) : 0;
			// Every general-chat row has unread=0, so this reads the (to_uid, unread) index in id order.
			$where = 'to_uid=0 AND unread=0';
		}
		if ($keep < 1) {
			return 0;
		}
		// The newest row that falls outside the limit.
		$last_old = intval(DB::result_first("SELECT id FROM %t WHERE $where ORDER BY id DESC LIMIT %d,1", array('th_chat_message', $keep)));
		if (!$last_old) {
			return 0;
		}
		DB::query("DELETE FROM %t WHERE $where AND unread=0 AND id<=%d ORDER BY id LIMIT %d", array('th_chat_message', $last_old, max(1, intval($batch))));
		return DB::affected_rows();
	}

	public static function strip_old_quote($text)
	{
		return preg_replace('/\[quota\].*?\[\/quota\]/s', '', $text);
	}

	// ---- GIFs (the GIF button, KLIPY) ----

	// GIFs only come from KLIPY's media servers (static.klipy.com, static1..., static2...).
	const GIF_URL = '~^https://static[0-9]*\.klipy\.com/[A-Za-z0-9/_.-]+\.(?:gif|webp)$~';

	// A GIF message's HTML, or '' when $url isn't a KLIPY GIF. Not BBCode: GIFs show even where
	// the chat doesn't allow images, since they can only come from KLIPY.
	public static function gif_html($url, $width, $height, $title)
	{
		$url = (string)$url;
		if (strlen($url) > 500 || !preg_match(self::GIF_URL, $url)) {
			return '';
		}
		$width = max(1, min(2000, intval($width)));
		$height = max(1, min(2000, intval($height)));
		$title = trim(preg_replace('/\s+/u', ' ', (string)$title));
		$title = $title === '' ? 'GIF' : mb_substr($title, 0, 100, 'UTF-8');
		return '<img class="thchat-gif" src="' . dhtmlspecialchars($url) . '" width="' . $width . '" height="' . $height . '" alt="' . dhtmlspecialchars($title) . '" loading="lazy" />';
	}

	// Whether a message is a GIF (with or without a quote above it).
	public static function is_gif($html)
	{
		return (bool)preg_match('/^<img class="thchat-gif" [^>]*\/>$/', self::strip_old_quote((string)$html));
	}

	// ---- reading ----

	// The one query every endpoint uses to read messages for $viewer.
	// $room = 0 is the general room, otherwise the uid of the private-chat partner.
	// $history = true loads the history of a room (newest $limit messages); false returns every
	// row changed after change number $after_seq that the viewer may see, including private
	// messages from other rooms (for sounds) and rows that were edited, deleted or read.
	public function fetch_messages($viewer, $room, $after_seq, $limit, $history = false, $before_id = 0)
	{
		$viewer = intval($viewer);
		$room = intval($room);
		$limit = max(1, intval($limit));
		if ($history) {
			if ($room) {
				$where = DB::format('((n.uid=%d AND n.to_uid=%d) OR (n.uid=%d AND n.to_uid=%d))', array($room, $viewer, $viewer, $room));
			} else {
				$where = 'n.to_uid=0';
			}
			$where .= ' AND n.deleted=0';
			if ($before_id > 0) {
				$where .= DB::format(' AND n.id<%d', array($before_id));
			}
			$order = 'n.id DESC';
		} else {
			if ($room) {
				$where = DB::format('(n.to_uid=0 OR n.to_uid=%d OR (n.uid=%d AND n.to_uid=%d))', array($viewer, $viewer, $room));
			} elseif ($viewer) {
				$where = DB::format('(n.to_uid=0 OR n.to_uid=%d)', array($viewer));
			} else {
				$where = 'n.to_uid=0';
			}
			$where .= DB::format(' AND n.seq>%d', array($after_seq));
			$order = 'n.seq DESC';
		}
		// Columns of later versions (as_name) must be there before they are read.
		THChatSchema::ensure();
		$rows = array();
		// With each reply, the message it replies to (orig_*: see reply()).
		$query = DB::query("SELECT n.*,m.username AS name,g.color,e.username AS edit_name,
o.id AS orig_id,o.uid AS orig_uid,o.to_uid AS orig_to_uid,o.type AS orig_type,o.html AS orig_html,o.deleted AS orig_deleted,o.as_name AS orig_as_name,om.username AS orig_name,og.color AS orig_color
FROM " . DB::table('th_chat_message') . " n
LEFT JOIN " . DB::table('common_member') . " m ON n.uid=m.uid
LEFT JOIN " . DB::table('common_usergroup') . " g ON m.groupid=g.groupid
LEFT JOIN " . DB::table('common_member') . " e ON n.edit_uid=e.uid
LEFT JOIN " . DB::table('th_chat_message') . " o ON n.reply_id>0 AND o.id=n.reply_id
LEFT JOIN " . DB::table('common_member') . " om ON o.uid=om.uid
LEFT JOIN " . DB::table('common_usergroup') . " og ON om.groupid=og.groupid
WHERE $where
ORDER BY $order LIMIT $limit");
		while ($row = DB::fetch($query)) {
			// Bots have no forum account: their name and colour come from THChatBot.
			THChatBot::fill($row, array('uid' => array('name', 'color'), 'orig_uid' => array('orig_name', 'orig_color')));
			// A bot's message for someone else shows their name.
			if (isset($row['as_name']) && $row['as_name'] !== '') {
				$row['name'] = $row['as_name'];
			}
			if (isset($row['orig_as_name']) && $row['orig_as_name'] !== '' && $row['orig_as_name'] !== null) {
				$row['orig_name'] = $row['orig_as_name'];
			}
			$rows[] = $row;
		}
		return $rows;
	}

	// Whether $viewer may edit message $row. message_editing: 0 nobody, 1 moderators, 2 moderators
	// their own, 3 everyone their own; private messages only by their sender.
	public static function may_edit($row, $viewer, $is_mod)
	{
		global $_G;
		loadcache('plugin');
		$viewer = intval($viewer);
		$own = $viewer > 0 && $row['uid'] == $viewer;
		$mode = intval($_G['cache']['plugin']['th_chat']['message_editing']);
		if (!($mode == 1 ? $is_mod : ($mode == 2 ? $is_mod && $own : $mode == 3 && $own)) || !$viewer) {
			return false;
		}
		// Add-ons' messages (Discord and so on): the edit wouldn't reach where they came from. GIFs
		// have no text to edit.
		$source = isset($row['source']) ? (string)$row['source'] : '';
		return ($row['to_uid'] == 0 || $own) && empty($row['deleted']) && !in_array($row['type'], array('notice', 'clear'), true) && $source === '' && !self::is_gif($row['html']);
	}

	// One message row as data for the client.
	public function message($row, $viewer, $is_mod)
	{
		global $_G;
		$uid = intval($row['uid']);
		$own = $uid == $viewer && $viewer > 0;
		$clear = $row['type'] == 'clear';
		$source = isset($row['source']) ? (string)$row['source'] : '';
		$can_edit = self::may_edit($row, $viewer, $is_mod);
		$message = array(
			'id' => intval($row['id']),
			'uid' => $uid,
			'name' => (string)$row['name'],
			'color' => self::safe_color($row['color']),
			'avatar' => THChatBot::avatar_of($uid),
			'time' => intval($row['time']),
			'toUid' => intval($row['to_uid']),
			'html' => $clear ? '' : preg_replace('/\[quota\](.*?)\[\/quota\]/s', '$1', (string)$row['html']),
			'tag' => in_array($row['type'], array('alert', 'notice'), true) ? 'alert' : ($row['type'] == 'bot' ? 'bot' : ''),
			'source' => $source,
			'clear' => $clear,
			'canEdit' => $can_edit,
			'canDelete' => !$clear && $is_mod,
		);
		if (isset($row['as_name']) && $row['as_name'] !== '') {
			// Posted by a bot for someone else: their picture, and the bot's after the name.
			$bot = THChatBot::get($uid);
			$message['avatar'] = $row['as_avatar'] !== '' ? (string)$row['as_avatar'] : THChatBot::avatar_of($uid);
			$message['via'] = array('name' => $bot ? $bot['name'] : '', 'icon' => $bot ? $bot['avatar'] : '');
		}
		if ($source !== '' && $message['tag'] !== 'alert') {
			// The add-on's label (THChat::sources()) instead of "Bot".
			require_once libfile('class/THChat', 'plugin/th_chat');
			$sources = THChat::sources();
			if (isset($sources[$source])) {
				$message['tag'] = 'source';
				$message['tagLabel'] = $sources[$source]['label'];
				$message['tagColor'] = $sources[$source]['color'];
			}
		}
		if ($row['edit_time']) {
			$message['edited'] = array(
				'time' => intval($row['edit_time']),
				'by' => $row['edit_uid'] != $uid ? (string)$row['edit_name'] : '',
			);
		}
		if ($can_edit && $row['raw'] !== null) {
			// What the member typed, so editing starts from the BBCode instead of the HTML.
			$message['raw'] = (string)$row['raw'];
		}
		if (!$own && $viewer && self::mentions($row, $viewer)) {
			$message['mention'] = true;
		}
		if (!empty($row['reply_id'])) {
			$message['reply'] = self::reply($row, $viewer);
		}
		return $message;
	}

	// ---- replies (quotes) ----

	// What a reply shows of the message it replies to, from a fetch_messages() row (its orig_*
	// columns): array('id', 'state' => 'ok'|'deleted'|'gone', and when ok: 'uid', 'name',
	// 'color', 'text', 'kind' => 'text'|'image'|'gif', 'partial'). The original is shown as it
	// is now: edited text, or 'deleted' once a moderator removed it (its text is no longer sent).
	// 'gone': trimmed by the retention settings, or a private message the viewer may not see.
	public static function reply($row, $viewer)
	{
		$reply = array('id' => intval($row['reply_id']), 'state' => 'gone');
		if (empty($row['orig_id'])) {
			return $reply;
		}
		if ($row['orig_to_uid'] != 0 && $row['orig_uid'] != $viewer && $row['orig_to_uid'] != $viewer) {
			return $reply;
		}
		if ($row['orig_deleted'] || in_array($row['orig_type'], array('notice', 'clear'), true)) {
			$reply['state'] = 'deleted';
			return $reply;
		}
		$excerpt = self::excerpt($row['orig_html']);
		$partial = isset($row['reply_part']) && $row['reply_part'] !== '';
		return array_merge($reply, array(
			'state' => 'ok',
			'uid' => intval($row['orig_uid']),
			'name' => (string)$row['orig_name'],
			'color' => self::safe_color($row['orig_color']),
			'text' => $partial ? (string)$row['reply_part'] : $excerpt['text'],
			'kind' => $partial ? 'text' : $excerpt['kind'],
			'partial' => $partial,
		));
	}

	// A message as one line of plain text: array('text', 'kind' => 'text'|'image'|'gif'). Its
	// own quote is left out; a picture alone is 'image', a GIF 'gif'. $limit characters at most
	// (0 = all of it).
	public static function excerpt($html, $limit = 150)
	{
		$html = self::strip_old_quote((string)$html);
		if (self::is_gif($html)) {
			return array('text' => '', 'kind' => 'gif');
		}
		$has_image = stripos($html, '<img') !== false;
		$text = preg_replace('/<img[^>]*>/i', ' ', $html);
		$text = preg_replace('/<br\s*\/?>/i', ' ', $text);
		$text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
		$text = trim(preg_replace('/\s+/u', ' ', $text));
		if ($text === '' && $has_image) {
			return array('text' => '', 'kind' => 'image');
		}
		if ($limit > 0 && mb_strlen($text, 'UTF-8') > $limit) {
			$text = mb_substr($text, 0, $limit, 'UTF-8') . '…';
		}
		return array('text' => $text, 'kind' => 'text');
	}

	// For a new reply in the room ($to_uid: 0 = general chat, else the private chat with them):
	// array(reply_id, reply_part, author uid) when $viewer may reply to message $reply_id there,
	// else array(0, '', 0). A private message can only be replied to in its own private chat, so
	// a reply never shows it to anyone else. $part: the part the member replies to; it is kept only
	// when the message really says it (no putting words in someone's mouth).
	public function reply_to($reply_id, $viewer, $to_uid, $part = '')
	{
		$none = array(0, '', 0);
		$original = $reply_id > 0 ? DB::fetch_first("SELECT uid,to_uid,html,type,deleted FROM %t WHERE id=%d", array('th_chat_message', $reply_id)) : null;
		if (!$original || $original['deleted'] || in_array($original['type'], array('notice', 'clear'), true)) {
			return $none;
		}
		if ($original['to_uid'] != 0) {
			$pair = array(intval($original['uid']), intval($original['to_uid']));
			sort($pair);
			$room = array(intval($viewer), intval($to_uid));
			sort($room);
			if ($to_uid == 0 || $pair !== $room) {
				return $none;
			}
		}
		$part = trim(preg_replace('/\s+/u', ' ', (string)$part));
		if ($part !== '') {
			$whole = self::excerpt($original['html'], 0);
			$part = mb_substr($part, 0, 300, 'UTF-8');
			if ($whole['kind'] !== 'text' || mb_stripos($whole['text'], $part, 0, 'UTF-8') === false) {
				$part = '';
			}
		}
		return array(intval($reply_id), $part, intval($original['uid']));
	}

	// Messages for opening a room, oldest first.
	public function history($rows, $viewer, $is_mod)
	{
		$messages = array();
		foreach ($rows as $row) {
			$messages[] = $this->message($row, $viewer, $is_mod);
			if ($row['type'] == 'clear') {
				break;
			}
		}
		return array_reverse($messages);
	}

	// Turns rows from fetch_messages(..., false) into events for the open room, oldest change
	// first, plus which notification sounds to play. $last_id is the newest message id the
	// client has seen: only rows above it are new (and may make a sound).
	public function events($rows, $viewer, $room, $settings, $is_mod, $last_id)
	{
		$events = array();
		$sound = array('general' => false, 'private' => false);
		foreach (array_reverse($rows) as $row) {
			$is_new = $row['id'] > $last_id;
			$from_other = $row['uid'] != $viewer;
			$in_room = $room ? ($row['to_uid'] != 0 && ($row['uid'] == $room || $row['to_uid'] == $room)) : $row['to_uid'] == 0;
			// Being @mentioned or replied to plays the private-message sound, in any room.
			if ($is_new && $from_other && !$row['deleted'] && $viewer && self::mentions($row, $viewer)) {
				$sound['private'] = true;
			}
			if (!$in_room) {
				// A private message for another room, or a general message while a private room is open.
				if ($is_new && $from_other && !$row['deleted']) {
					$sound[$row['to_uid'] == 0 ? 'general' : 'private'] = true;
				}
				continue;
			}
			if ($row['deleted']) {
				$events[] = array('type' => 'delete', 'id' => intval($row['id']));
				continue;
			}
			if ($row['type'] == 'notice' && $is_new) {
				$events[] = array('type' => 'notice', 'html' => (string)$row['html'], 'raw' => (string)$row['raw']);
			}
			if ($is_new && $from_other) {
				$sound[$row['to_uid'] == 0 ? 'general' : 'private'] = true;
			}
			$events[] = array('type' => 'message', 'message' => $this->message($row, $viewer, $is_mod));
		}
		$sound['general'] = $sound['general'] && !empty($settings['sound_general']);
		$sound['private'] = $sound['private'] && !empty($settings['sound_private']);
		return array($events, $sound);
	}

	// True when message row $row @mentions or replies to member $uid.
	public static function mentions($row, $uid)
	{
		if ($row['reply_uid'] == $uid) {
			return true;
		}
		// Mention links carry the class thchat-user-<uid>; an old copied quote is left out (reply_uid covers it).
		return (bool)preg_match('/\bthchat-user-' . intval($uid) . '\b/', self::strip_old_quote((string)$row['html']));
	}

	// The member's saved chat settings (sounds on by default). THChatPage::settings_with_defaults()
	// adds the forum's defaults for the look of the chat.
	public static function user_settings($uid)
	{
		$settings = null;
		if ($uid) {
			$row = DB::fetch_first("SELECT settings FROM %t WHERE uid=%d", array('th_chat_user', $uid));
			if ($row) {
				$settings = json_decode((string)$row['settings'], true);
			}
		}
		if (!is_array($settings)) {
			$settings = array();
		}
		return $settings + array('sound_general' => 1, 'sound_private' => 1);
	}

	public static function save_user($uid, $data)
	{
		if (DB::result_first("SELECT uid FROM %t WHERE uid=%d", array('th_chat_user', $uid))) {
			DB::update('th_chat_user', $data, DB::field('uid', $uid));
		} else {
			DB::insert('th_chat_user', $data + array('uid' => $uid, 'settings' => '', 'ban_until' => 0));
		}
	}

	// Chat ban (th_chat_user.ban_until is an expiry timestamp) or a Discuz banned group.
	public static function is_banned($uid, $groupid)
	{
		if (in_array(intval($groupid), array(4, 5, 6), true)) {
			return true;
		}
		$ban_until = DB::result_first("SELECT ban_until FROM %t WHERE uid=%d", array('th_chat_user', $uid));
		return $ban_until > TIMESTAMP;
	}

	public static function safe_color($color)
	{
		return preg_match('/^#?[0-9a-zA-Z]{1,20}$/', (string)$color) ? (string)$color : '';
	}

	private static function color_attr($color)
	{
		$color = self::safe_color($color);
		return $color !== '' ? ' style="color:' . $color . '"' : '';
	}
}
