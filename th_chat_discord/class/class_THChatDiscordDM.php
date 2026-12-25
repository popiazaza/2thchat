<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}
require_once libfile('class/THChatDiscord', 'plugin/th_chat_discord');

// Discord DMs from the bridge's bot to members who linked Discord (dit_discordauth), for what
// they would otherwise miss while away from the forum:
//   'chat'    private chat messages (on unless the member turns it off; text only if they ask)
//   'pm'      new forum private messages (the member opts in; no content, a link to the inbox)
//   'notice'  new forum notifications (the member opts in; their text and a link)
// Members choose in the chat's settings panel (th_chat_addon.php settings()).
//
// Nothing is sent from the request that caused it: chat messages are queued (on_message), forum
// PMs and notifications are noticed by the cron from Discuz's unread counters, and the cron sends
// at most one summary DM per member every SEND_EVERY seconds. Members with the chat open get
// nothing (the chat shows it). Discord's "can't send to this user" (50007: DMs closed, or no
// server in common with the bot) marks the member and stops for RETRY_CLOSED_AFTER.
//
// Tables:
// th_chat_discord_dm       the queue: one row per thing to tell a member.
// th_chat_discord_dm_user  per member: the DM channel, when DMs were refused, the last DM, and
//                          the forum's PM count / last notification seen.
class THChatDiscordDM
{
	const SETTINGS_ID = 'th_chat_discord';
	const SEND_EVERY = 300;
	const RETRY_CLOSED_AFTER = 259200; // 3 days
	const KEEP_QUEUED = 86400;
	const MEMBERS_PER_RUN = 20;
	const PREVIEWS = 5;
	const META_CACHE = 'th_chat_discord_dm';

	// ---- tables (THChatDiscord::create_tables()) ----

	public static function create_tables()
	{
		DB::query("CREATE TABLE IF NOT EXISTS " . DB::table('th_chat_discord_dm') . " (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`uid` mediumint(8) unsigned NOT NULL,
		`kind` varchar(10) NOT NULL DEFAULT '',
		`from_uid` mediumint(8) unsigned NOT NULL DEFAULT 0,
		`preview` varchar(300) NOT NULL DEFAULT '',
		`created` int(10) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY (`id`),
		KEY `uid` (`uid`),
		KEY `created` (`created`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		DB::query("CREATE TABLE IF NOT EXISTS " . DB::table('th_chat_discord_dm_user') . " (
		`uid` mediumint(8) unsigned NOT NULL,
		`channel_id` varchar(20) NOT NULL DEFAULT '',
		`closed_at` int(10) unsigned NOT NULL DEFAULT 0,
		`last_sent` int(10) unsigned NOT NULL DEFAULT 0,
		`last_pm` smallint(6) unsigned NOT NULL DEFAULT 0,
		`last_notice_id` bigint(20) unsigned NOT NULL DEFAULT 0,
		`watching` tinyint(1) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY (`uid`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}

	// ---- settings ----

	public static function ready($config = null)
	{
		$config = $config === null ? THChatDiscord::config() : $config;
		return THChatDiscord::enabled($config) && !empty($config['dm_enabled']) && THChatDiscord::bot_token($config) !== '' && THChatDiscord::auth_account_type() > 0;
	}

	// The member's choice for $key (dm_chat, dm_preview, dm_pm, dm_notice), with its default.
	public static function wants($uid, $key)
	{
		$defaults = array('dm_chat' => '1', 'dm_preview' => '0', 'dm_pm' => '0', 'dm_notice' => '0');
		return THChat::user_setting($uid, self::SETTINGS_ID, $key, $defaults[$key]) === '1';
	}

	public static function discord_id($uid)
	{
		$account = DB::result_first("SELECT account FROM %t WHERE uid=%d AND atype=%d", array('common_member_account', $uid, THChatDiscord::auth_account_type()));
		return preg_match('/^\d{1,20}$/', (string)$account) ? (string)$account : '';
	}

	// The add-on's part of the chat's settings panel (th_chat_addon.php settings()): the DM
	// switches for linked members; for the others, a link to link Discord and, while the chat
	// sends link reminders, a switch to stop them.
	public static function settings_group($uid)
	{
		$config = THChatDiscord::config();
		$dm = self::ready($config);
		$reminders = THChatDiscord::reminders_on($config);
		if (!$uid || (!$dm && !$reminders)) {
			return null;
		}
		$text = function ($key) {
			return lang('plugin/th_chat_discord', $key);
		};
		$on_off = array('1' => $text('dm_on'), '0' => $text('dm_off'));
		if (self::discord_id($uid) === '') {
			return array(
				'title' => $text('dm_title'),
				'note' => $text($dm ? 'dm_link_note' : 'link_note'),
				'link' => array(THChatDiscord::LINK_PAGE, $text('dm_link')),
				'rows' => $reminders ? array(array('key' => 'link_reminder', 'label' => $text('link_reminder'), 'choices' => $on_off, 'default' => '1')) : array(),
			);
		}
		if (!$dm) {
			return null;
		}
		$user = DB::fetch_first("SELECT closed_at FROM %t WHERE uid=%d", array('th_chat_discord_dm_user', $uid));
		return array(
			'title' => $text('dm_title'),
			'note' => $user && $user['closed_at'] > 0 ? $text('dm_closed_note') : '',
			'rows' => array(
				array('key' => 'dm_chat', 'label' => $text('dm_chat'), 'choices' => $on_off, 'default' => '1'),
				array('key' => 'dm_preview', 'label' => $text('dm_preview'), 'choices' => $on_off, 'default' => '0'),
				array('key' => 'dm_pm', 'label' => $text('dm_pm'), 'choices' => $on_off, 'default' => '0'),
				array('key' => 'dm_notice', 'label' => $text('dm_notice'), 'choices' => $on_off, 'default' => '0'),
			),
		);
	}

	// ---- queue ----

	public static function on_private_message($message)
	{
		$uid = intval($message['to_uid']);
		if ($uid < 1 || $message['type'] !== 'message' || !self::ready() || !self::wants($uid, 'dm_chat') || self::discord_id($uid) === '') {
			return;
		}
		$preview = self::wants($uid, 'dm_preview') ? self::excerpt($message['html']) : '';
		DB::insert('th_chat_discord_dm', array('uid' => $uid, 'kind' => 'chat', 'from_uid' => intval($message['uid']), 'preview' => $preview, 'created' => time()));
	}

	// HTML as one line of text, at most 150 characters.
	private static function excerpt($html)
	{
		$excerpt = THChatMessage::excerpt((string)$html);
		if ($excerpt['text'] === '' && $excerpt['kind'] !== 'text') {
			return $excerpt['kind'] === 'gif' ? '[GIF]' : '[' . lang('plugin/th_chat_discord', 'dm_image') . ']';
		}
		return mb_substr((string)$excerpt['text'], 0, 150, 'UTF-8');
	}

	// Forum PMs and notifications of members who asked for them, from Discuz's counters. The
	// first look at a member only notes where things stand, so old unread items aren't sent.
	public static function collect()
	{
		$atype = THChatDiscord::auth_account_type();
		$rows = DB::fetch_all("SELECT a.uid, m.newpm, u.settings, d.uid AS known, d.last_pm, d.last_notice_id FROM %t a
			INNER JOIN %t m ON m.uid=a.uid
			INNER JOIN %t u ON u.uid=a.uid
			LEFT JOIN %t d ON d.uid=a.uid
			WHERE a.atype=%d AND (u.settings LIKE %s OR u.settings LIKE %s)",
			array('common_member_account', 'common_member', 'th_chat_user', 'th_chat_discord_dm_user', $atype, '%"dm_pm":"1"%', '%"dm_notice":"1"%'));
		$now = time();
		foreach ($rows as $row) {
			$uid = intval($row['uid']);
			$state = array('watching' => 1);
			$first = $row['known'] === null;
			if (self::wants($uid, 'dm_pm')) {
				$newpm = intval($row['newpm']);
				if (!$first && $newpm > intval($row['last_pm'])) {
					DB::insert('th_chat_discord_dm', array('uid' => $uid, 'kind' => 'pm', 'preview' => (string)($newpm - intval($row['last_pm'])), 'created' => $now));
				}
				$state['last_pm'] = $newpm;
			}
			if (self::wants($uid, 'dm_notice')) {
				$last = $first ? 0 : intval($row['last_notice_id']);
				if ($first) {
					$last = intval(DB::result_first("SELECT MAX(id) FROM %t WHERE uid=%d", array('home_notification', $uid)));
				} else {
					foreach (DB::fetch_all("SELECT id, note FROM %t WHERE uid=%d AND `new`=1 AND id>%d ORDER BY id LIMIT 10", array('home_notification', $uid, $last)) as $notice) {
						DB::insert('th_chat_discord_dm', array('uid' => $uid, 'kind' => 'notice', 'preview' => self::excerpt($notice['note']), 'created' => $now));
						$last = max($last, intval($notice['id']));
					}
				}
				$state['last_notice_id'] = $last;
			}
			self::save_user($uid, $state);
		}
	}

	private static function save_user($uid, $data)
	{
		DB::query("INSERT IGNORE INTO %t (uid) VALUES (%d)", array('th_chat_discord_dm_user', $uid));
		DB::update('th_chat_discord_dm_user', $data, DB::field('uid', $uid));
	}

	// ---- sending ----

	public static function meta()
	{
		global $_G;
		loadcache(self::META_CACHE);
		$meta = isset($_G['cache'][self::META_CACHE]) && is_array($_G['cache'][self::META_CACHE]) ? $_G['cache'][self::META_CACHE] : array();
		return array_merge(array('paused_until' => 0, 'error' => '', 'last_sent' => 0, 'sent_today' => 0, 'day' => ''), $meta);
	}

	private static function save_meta($meta)
	{
		global $_G;
		savecache(self::META_CACHE, $meta);
		$_G['cache'][self::META_CACHE] = $meta;
	}

	// The cron's job: collect, then send what is due. Returns the number of DMs sent.
	public static function run()
	{
		if (!self::ready() || discuz_process::islocked('th_chat_discord_dm', 120)) {
			return 0;
		}
		try {
			return self::run_locked();
		} finally {
			discuz_process::unlock('th_chat_discord_dm');
		}
	}

	private static function run_locked()
	{
		$now = time();
		DB::query("DELETE FROM %t WHERE created<%d", array('th_chat_discord_dm', $now - self::KEEP_QUEUED));
		self::collect();
		$meta = self::meta();
		if ($meta['paused_until'] > $now) {
			return 0;
		}
		$sent = 0;
		$uids = array_map('intval', array_column(DB::fetch_all("SELECT DISTINCT q.uid FROM %t q LEFT JOIN %t d ON d.uid=q.uid WHERE d.last_sent IS NULL OR d.last_sent<%d LIMIT %d", array('th_chat_discord_dm', 'th_chat_discord_dm_user', $now - self::SEND_EVERY, self::MEMBERS_PER_RUN)), 'uid'));
		foreach ($uids as $uid) {
			$result = self::send_to($uid, $now);
			if ($result === 'sent') {
				$sent++;
			} elseif ($result === 'stop') {
				break;
			}
		}
		$meta = self::meta();
		if ($sent) {
			$day = date('Ymd', $now);
			$meta['sent_today'] = ($meta['day'] === $day ? intval($meta['sent_today']) : 0) + $sent;
			$meta['day'] = $day;
			$meta['last_sent'] = $now;
			self::save_meta($meta);
		}
		return $sent;
	}

	// One summary DM to $uid. Returns 'sent', 'skipped' or 'stop' (Discord said to wait).
	private static function send_to($uid, $now)
	{
		$items = DB::fetch_all("SELECT * FROM %t WHERE uid=%d ORDER BY id", array('th_chat_discord_dm', $uid));
		$ids = array_column($items, 'id');
		$drop = function () use ($ids) {
			if ($ids) {
				DB::query("DELETE FROM %t WHERE id IN (%n)", array('th_chat_discord_dm', $ids));
			}
		};
		$user = DB::fetch_first("SELECT * FROM %t WHERE uid=%d", array('th_chat_discord_dm_user', $uid));
		$discord_id = self::discord_id($uid);
		// Unlinked since, Discord refused lately, or the chat is open: the chat shows it already.
		if (!$items || $discord_id === '' || ($user && $user['closed_at'] > $now - self::RETRY_CLOSED_AFTER) || self::in_chat($uid, $now)) {
			$drop();
			return 'skipped';
		}
		$content = self::compose($uid, $items);
		$channel_id = $user ? (string)$user['channel_id'] : '';
		if ($channel_id === '') {
			$response = THChatDiscord::request('POST', '/users/@me/channels', array('recipient_id' => $discord_id));
			if ($response['status'] != 200 || empty($response['json']['id'])) {
				return self::failed($uid, $response, $drop);
			}
			$channel_id = (string)$response['json']['id'];
			self::save_user($uid, array('channel_id' => $channel_id));
		}
		$response = THChatDiscord::request('POST', '/channels/' . $channel_id . '/messages', array(
			'content' => $content,
			'allowed_mentions' => array('parse' => array()),
		));
		if ($response['status'] == 200) {
			$drop();
			self::save_user($uid, array('last_sent' => $now, 'closed_at' => 0));
			return 'sent';
		}
		return self::failed($uid, $response, $drop);
	}

	private static function failed($uid, $response, $drop)
	{
		$meta = self::meta();
		$code = isset($response['json']['code']) ? intval($response['json']['code']) : 0;
		if ($code == 50007 || $code == 50278) {
			// DMs closed, or no server in common with the bot: tell the member, retry later.
			$drop();
			self::save_user($uid, array('closed_at' => time()));
			return 'skipped';
		}
		if ($response['status'] == 404) {
			// The DM channel is gone: open a new one next time.
			self::save_user($uid, array('channel_id' => ''));
		}
		$meta['error'] = cutstr('HTTP ' . $response['status'] . (isset($response['json']['message']) ? ': ' . $response['json']['message'] : ($response['error'] !== '' ? ': ' . $response['error'] : '')), 250, '');
		if ($response['status'] == 401 || $response['status'] == 403) {
			// A wrong token or missing permission: every DM would fail the same way.
			$meta['paused_until'] = time() + THChatDiscord::CONFIG_ERROR_BACKOFF;
			self::save_meta($meta);
			return 'stop';
		}
		if ($response['status'] == 429 || $response['status'] == 0 || $response['status'] >= 500) {
			$wait = $response['status'] == 429 && isset($response['json']['retry_after']) ? (int)ceil((float)$response['json']['retry_after']) : 60;
			$meta['paused_until'] = time() + max(30, min(3600, $wait));
			self::save_meta($meta);
			return 'stop';
		}
		self::save_meta($meta);
		return 'skipped';
	}

	// Whether $uid has the chat open (THChatOnline's record; invisible or not).
	private static function in_chat($uid, $now)
	{
		return (bool)DB::result_first("SELECT uid FROM %t WHERE uid=%d AND lastactivity>%d", array('th_chat_online', $uid, $now - 120));
	}

	// The DM: one line per kind, with links.
	public static function compose($uid, $items)
	{
		global $_G;
		$text = function ($key, $vars = array()) {
			return lang('plugin/th_chat_discord', $key, $vars);
		};
		$site = THChatDiscord::site_url();
		$by_kind = array('chat' => array(), 'pm' => array(), 'notice' => array());
		foreach ($items as $item) {
			if (isset($by_kind[$item['kind']])) {
				$by_kind[$item['kind']][] = $item;
			}
		}
		$lines = array('**' . strip_tags((string)$_G['setting']['bbname']) . '**');
		if ($by_kind['chat']) {
			$senders = array();
			foreach ($by_kind['chat'] as $item) {
				$senders[intval($item['from_uid'])] = true;
			}
			$names = array_column(DB::fetch_all("SELECT uid, username FROM %t WHERE uid IN (%n)", array('common_member', array_keys($senders))), 'username', 'uid');
			foreach (array_keys($senders) as $sender) {
				if ($bot = THChatBot::get($sender)) {
					$names[$sender] = $bot['name'];
				}
			}
			$lines[] = $text('dm_chat_line', array('count' => count($by_kind['chat']), 'names' => implode(', ', array_slice(array_values($names), 0, 5))));
			$previews = 0;
			foreach ($by_kind['chat'] as $item) {
				if ($item['preview'] !== '' && $previews < self::PREVIEWS) {
					$name = isset($names[$item['from_uid']]) ? $names[$item['from_uid']] : '?';
					$lines[] = '> ' . $name . ': ' . self::plain($item['preview']);
					$previews++;
				}
			}
			// One sender: straight into that private chat.
			$link = $site . 'plugin.php?id=th_chat:chat_full' . (count($senders) == 1 ? '#private-' . key($senders) : '');
			$lines[] = $text('dm_open_chat') . ' ' . $link;
		}
		if ($by_kind['pm']) {
			$count = 0;
			foreach ($by_kind['pm'] as $item) {
				$count += max(1, intval($item['preview']));
			}
			$lines[] = $text('dm_pm_line', array('count' => $count)) . ' ' . $site . 'home.php?mod=space&do=pm';
		}
		if ($by_kind['notice']) {
			$lines[] = $text('dm_notice_line', array('count' => count($by_kind['notice'])));
			foreach (array_slice($by_kind['notice'], 0, self::PREVIEWS) as $item) {
				$lines[] = '• ' . self::plain($item['preview']);
			}
			$lines[] = $text('dm_open_notices') . ' ' . $site . 'home.php?mod=space&do=notice';
		}
		return mb_substr(implode("\n", $lines), 0, 1990, 'UTF-8');
	}

	// Text with Discord's markdown characters escaped, on one line.
	private static function plain($text)
	{
		$text = trim(preg_replace('/\s+/u', ' ', html_entity_decode((string)$text, ENT_QUOTES, 'UTF-8')));
		return preg_replace('/([\\\\*_~`|>\[\]()#-])/', '\\\\$1', $text);
	}

	// For the admin page: queued items, members whose DMs are closed.
	public static function counts()
	{
		return array(
			'queued' => intval(DB::result_first("SELECT COUNT(*) FROM %t", array('th_chat_discord_dm'))),
			'closed' => intval(DB::result_first("SELECT COUNT(*) FROM %t WHERE closed_at>%d", array('th_chat_discord_dm_user', time() - self::RETRY_CLOSED_AFTER))),
		);
	}
}
