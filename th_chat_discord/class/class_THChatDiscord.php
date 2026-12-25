<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}
require_once libfile('class/THChat', 'plugin/th_chat');
require_once libfile('class/THChatDiscordGateway', 'plugin/th_chat_discord');

// Bridges 2th Chat's general chat room with one Discord channel. th_chat_addon.php connects it
// to the chat (class_THChat.php in th_chat).
//
// Outbound: general-room messages are sent to a channel webhook, after the chat's own response
// has been sent, so posting never waits for Discord. Edits and deletes follow the webhook message.
// Inbound: a bot token reads the channel's new messages (plugin cron every minute, plus a
// throttled pull after chat polls) and posts them as chat messages with source 'discord'.
// Discord authors are matched to forum members through dit_discordauth's account links.
//
// The bot token and webhook URL are only used here; they are never sent to browsers.
//
// Tables:
// th_chat_discord        one row per message bridged to or from Discord. discord_id is unique,
//                        so a Discord message can't be imported twice. message_id 0 means it
//                        was skipped (skip_reason says why). Rows are kept 30 days.
// th_chat_discord_state  one row: the pull cursor, pull schedule/backoff and lock, and the
//                        webhook's pause after errors.
// th_chat_discord_presence  linked members online on Discord at the last presence snapshot
//                        (presence_snapshot()), for the chat's online list.
//
// Presence: every presence_interval minutes the cron visits Discord's Gateway for a few seconds
// (THChatDiscordGateway) and asks for the status of the members linked through dit_discordauth.
// The time, count and last error of the snapshot are kept in the syscache (PRESENCE_CACHE).
class THChatDiscord
{
	const API = 'https://discord.com/api/v10';
	// The source of the chat messages this bridge posts (THChat::post(), the chat's labels).
	const SOURCE = 'discord';
	const USER_AGENT = 'DiscordBot (https://github.com/popiazaza/2thchat, 5.0.0)';
	// Longer than the slowest pull: 2 pages x (10 s timeout + up to 2 s waiting out a short 429).
	const PULL_LOCK_SECONDS = 90;
	const MAX_PAGES = 2;
	const MAX_BACKOFF = 3600;
	// After 401/403/404 (bad token, missing permission, wrong channel or deleted webhook), wait at
	// least this long: repeated invalid requests get the server's IP blocked by Discord.
	const CONFIG_ERROR_BACKOFF = 600;
	const MAX_IMAGES = 4;
	const BRIDGE_ROWS_KEPT_FOR = 2592000; // th_chat_discord rows are kept 30 days
	// A member who hasn't linked Discord is reminded at most this many times in all.
	const MAX_REMINDERS = 3;
	// dit_discordauth's link button is on Discuz's account page.
	const LINK_PAGE = 'home.php?mod=spacecp&ac=account';
	const CRON_FILE = 'th_chat_discord:cron_th_chat_discord.php';
	// The last presence snapshot: array('at', 'error', 'count', 'guild_id', 'channel_id').
	const PRESENCE_CACHE = 'th_chat_discord_presence';
	// Linked members asked about per snapshot (100 per Gateway request).
	const PRESENCE_MAX_MEMBERS = 3000;
	// Discord user ids pinged per message (Discord's limit).
	const MAX_PINGS = 100;

	// ---- tables (install.php, upgrade.php) ----

	// Safe to run again: a 5.0.0 development build of th_chat may have made these tables already.
	public static function create_tables()
	{
		DB::query("CREATE TABLE IF NOT EXISTS " . DB::table('th_chat_discord') . " (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`discord_id` varchar(20) NOT NULL,
		`message_id` int(10) unsigned NOT NULL DEFAULT 0,
		`direction` varchar(3) NOT NULL DEFAULT '',
		`skip_reason` varchar(20) NOT NULL DEFAULT '',
		`time` int(10) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY (`id`),
		UNIQUE KEY `discord_id` (`discord_id`),
		KEY `message_id` (`message_id`),
		KEY `time` (`time`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		DB::query("CREATE TABLE IF NOT EXISTS " . DB::table('th_chat_discord_state') . " (
		`id` tinyint(3) unsigned NOT NULL,
		`channel_id` varchar(20) NOT NULL DEFAULT '',
		`last_discord_id` varchar(20) NOT NULL DEFAULT '',
		`last_pull_at` int(10) unsigned NOT NULL DEFAULT 0,
		`next_pull_at` int(10) unsigned NOT NULL DEFAULT 0,
		`pull_fail_count` smallint(5) unsigned NOT NULL DEFAULT 0,
		`pull_error` varchar(255) NOT NULL DEFAULT '',
		`pull_lock_until` int(10) unsigned NOT NULL DEFAULT 0,
		`push_paused_until` int(10) unsigned NOT NULL DEFAULT 0,
		`push_error` varchar(255) NOT NULL DEFAULT '',
		PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		DB::query("INSERT IGNORE INTO %t (id) VALUES (1)", array('th_chat_discord_state'));
		// When each member was last reminded to link their Discord account, and how often.
		DB::query("CREATE TABLE IF NOT EXISTS " . DB::table('th_chat_discord_reminder') . " (
		`uid` mediumint(8) unsigned NOT NULL,
		`sent_at` int(10) unsigned NOT NULL DEFAULT 0,
		`sent_count` tinyint(3) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY (`uid`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		// The DM queue and per-member DM state (class_THChatDiscordDM.php).
		require_once libfile('class/THChatDiscordDM', 'plugin/th_chat_discord');
		THChatDiscordDM::create_tables();
		DB::query("CREATE TABLE IF NOT EXISTS " . DB::table('th_chat_discord_presence') . " (
		`uid` mediumint(8) unsigned NOT NULL,
		`status` varchar(10) NOT NULL DEFAULT '',
		`seen_at` int(10) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY (`uid`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}

	// ---- settings ----

	public static function config()
	{
		return self::plugin_config('th_chat_discord');
	}

	public static function chat_config()
	{
		return self::plugin_config('th_chat');
	}

	private static function plugin_config($identifier)
	{
		global $_G;
		loadcache('plugin');
		return isset($_G['cache']['plugin'][$identifier]) && is_array($_G['cache']['plugin'][$identifier]) ? $_G['cache']['plugin'][$identifier] : array();
	}

	public static function enabled($config)
	{
		return !empty($config['enabled']);
	}

	// array(id, token) from the webhook URL setting, or null. Only discord.com webhook URLs are
	// accepted; requests are always made to the API base, never to the URL as typed.
	public static function parse_webhook($config)
	{
		$url = isset($config['webhook_url']) ? trim($config['webhook_url']) : '';
		if (preg_match('#^https://(?:(?:ptb|canary)\.)?discord(?:app)?\.com/api(?:/v\d+)?/webhooks/(\d{15,25})/([\w-]{20,200})/?(?:\?.*)?$#', $url, $match)) {
			return array($match[1], $match[2]);
		}
		return null;
	}

	public static function channel_id($config)
	{
		$channel = isset($config['channel_id']) ? trim($config['channel_id']) : '';
		return preg_match('/^\d{15,25}$/', $channel) ? $channel : '';
	}

	public static function bot_token($config)
	{
		return isset($config['bot_token']) ? trim($config['bot_token']) : '';
	}

	public static function outbound_ready($config)
	{
		return self::enabled($config) && self::parse_webhook($config) !== null;
	}

	public static function inbound_ready($config)
	{
		return self::enabled($config) && self::bot_token($config) !== '' && self::channel_id($config) !== '';
	}

	private static function pull_cooldown($config)
	{
		$seconds = isset($config['pull_interval']) ? intval($config['pull_interval']) : 10;
		return max(5, $seconds ? $seconds : 10);
	}

	// 50 per request; fetch_limit is only set by the tests, to see more than one page.
	private static function fetch_limit($config)
	{
		return isset($config['fetch_limit']) ? max(1, min(100, intval($config['fetch_limit']))) : 50;
	}

	// Minutes between presence snapshots; 0 = off (the online list shows no Discord members).
	public static function presence_interval($config)
	{
		$minutes = isset($config['presence_interval']) ? intval($config['presence_interval']) : 0;
		return $minutes > 0 ? max(5, min(60, $minutes)) : 0;
	}

	public static function presence_ready($config)
	{
		return self::inbound_ready($config) && self::presence_interval($config) > 0 && self::auth_account_type() > 0;
	}

	public static function reminders_on($config)
	{
		return self::reminder_days($config) > 0 && self::reminder_sender($config) > 0 && self::auth_account_type() > 0 && self::inbound_ready($config);
	}

	// ---- the Discord icon after linked members' names ----

	// uid => the Discord icon for linked members; its tooltip has their Discord status when known.
	public static function badges($uids)
	{
		$account_type = self::auth_account_type();
		if (!$account_type || !self::enabled(self::config()) || !$uids) {
			return array();
		}
		$statuses = self::online_statuses();
		$badges = array();
		foreach (DB::fetch_all("SELECT uid FROM %t WHERE atype=%d AND uid IN (%n)", array('common_member_account', $account_type, $uids)) as $row) {
			$uid = intval($row['uid']);
			$title = lang('plugin/th_chat_discord', isset($statuses[$uid]) ? 'badge_' . $statuses[$uid] : 'badge_linked');
			$badges[$uid] = '<img src="source/plugin/th_chat_discord/static/discord.svg" alt="Discord" title="' . dhtmlspecialchars($title) . '" />';
		}
		return $badges;
	}

	// ---- reminders to link Discord ----

	// The add-on's own bot (th_chat_addon.php bots()); 0 turns reminders off.
	public static function reminder_sender($config)
	{
		return THChat::bot_uid(self::SOURCE);
	}

	// A Discord user's picture: their avatar on Discord's CDN, or Discord's default one.
	public static function author_avatar($author)
	{
		$id = isset($author['id']) ? (string)$author['id'] : '';
		if (!preg_match('/^\d{1,20}$/', $id)) {
			return '';
		}
		if (!empty($author['avatar']) && preg_match('/^(?:a_)?[0-9a-f]{32}$/', (string)$author['avatar'])) {
			return 'https://cdn.discordapp.com/avatars/' . $id . '/' . $author['avatar'] . '.png?size=64';
		}
		return 'https://cdn.discordapp.com/embed/avatars/' . (intval($id) >> 22) % 6 . '.png';
	}

	public static function reminder_days($config)
	{
		return isset($config['reminder_days']) ? max(0, intval($config['reminder_days'])) : 0;
	}

	// After member $message['uid'] wrote in the general chat: if they haven't linked a Discord
	// account, a private message in the chat (from the reminder sender) says how. Sent the first
	// time, then at most once every reminder_days days, and MAX_REMINDERS times in all; never
	// once they have linked. Returns the private message's id, or 0.
	public static function remind_to_link($message)
	{
		$config = self::config();
		$uid = intval($message['uid']);
		$days = self::reminder_days($config);
		$account_type = self::auth_account_type();
		// Linking only matters when Discord messages come into the chat.
		if ($uid < 1 || $days < 1 || !$account_type || !self::inbound_ready($config)) {
			return 0;
		}
		$sender = self::reminder_sender($config);
		if (!$sender || $sender == $uid) {
			return 0;
		}
		if (THChat::user_setting($uid, 'th_chat_discord', 'link_reminder', '1') !== '1') {
			return 0;
		}
		if (DB::result_first("SELECT uid FROM %t WHERE uid=%d AND atype=%d", array('common_member_account', $uid, $account_type))) {
			return 0;
		}
		// Claimed before sending, so two quick messages can't both get one.
		DB::query("INSERT IGNORE INTO %t (uid, sent_at, sent_count) VALUES (%d, %d, 1)", array('th_chat_discord_reminder', $uid, TIMESTAMP));
		if (!DB::affected_rows()) {
			DB::query("UPDATE %t SET sent_at=%d, sent_count=sent_count+1 WHERE uid=%d AND sent_at<=%d AND sent_count<%d",
				array('th_chat_discord_reminder', TIMESTAMP, $uid, TIMESTAMP - $days * 86400, self::MAX_REMINDERS));
			if (!DB::affected_rows()) {
				return 0;
			}
		}
		$text = lang('plugin/th_chat_discord', 'reminder_text');
		$link = lang('plugin/th_chat_discord', 'reminder_link');
		$id = THChat::post(array(
			'bot' => self::SOURCE,
			'to_uid' => $uid,
			'type' => 'bot',
			'source' => self::SOURCE,
			'html' => dhtmlspecialchars($text) . ' <a href="' . dhtmlspecialchars(self::LINK_PAGE) . '" target="_blank">' . dhtmlspecialchars($link) . '</a>',
			'raw' => $text . ' ' . $link . ': ' . self::LINK_PAGE,
		));
		return is_int($id) ? $id : 0;
	}

	// The API base URL. Tests point it at a fake server by defining TH_CHAT_DISCORD_API.
	public static function api_base()
	{
		return defined('TH_CHAT_DISCORD_API') ? rtrim(TH_CHAT_DISCORD_API, '/') : self::API;
	}

	// The dit_discordauth account type in common_member_account (0 when it isn't installed).
	public static function auth_account_type()
	{
		global $_G;
		return !empty($_G['setting']['account_plugin_atypes']['dit_discordauth']) ? intval($_G['setting']['account_plugin_atypes']['dit_discordauth']) : 0;
	}

	// ---- state ----

	public static function state()
	{
		$state = DB::fetch_first("SELECT * FROM %t WHERE id=1", array('th_chat_discord_state'));
		if (!$state) {
			DB::query("INSERT IGNORE INTO %t (id) VALUES (1)", array('th_chat_discord_state'));
			$state = DB::fetch_first("SELECT * FROM %t WHERE id=1", array('th_chat_discord_state'));
		}
		return $state;
	}

	private static function save_state($data)
	{
		DB::update('th_chat_discord_state', $data, 'id=1');
	}

	// Atomic: only one pull runs at a time, across requests and the cron.
	private static function lock_pull($now)
	{
		DB::query("UPDATE %t SET pull_lock_until=%d WHERE id=1 AND pull_lock_until<%d", array('th_chat_discord_state', $now + self::PULL_LOCK_SECONDS, $now));
		return DB::affected_rows() > 0;
	}

	private static function unlock_pull()
	{
		self::save_state(array('pull_lock_until' => 0));
	}

	// Seconds per Discord request: short while the browser may still be waiting for the response.
	private static function request_timeout()
	{
		return THChat::response_released() === false ? 3 : 10;
	}

	// ---- HTTP ----

	// One request to the Discord API. $path starts with '/'. $as_bot adds the bot token (webhook
	// requests carry their token in the path). A short 429 is waited out once.
	// Returns array('status' => int, 'json' => mixed, 'headers' => array, 'error' => string).
	public static function request($method, $path, $body = null, $as_bot = true)
	{
		if (!function_exists('curl_init')) {
			return array('status' => 0, 'json' => null, 'headers' => array(), 'error' => 'PHP cURL extension missing');
		}
		$headers = array('User-Agent: ' . self::USER_AGENT, 'Accept: application/json');
		if ($as_bot) {
			$headers[] = 'Authorization: Bot ' . self::bot_token(self::config());
		}
		for ($attempt = 0; $attempt < 2; $attempt++) {
			$response = self::http_request($method, self::api_base() . $path, $headers, $body);
			if ($response['status'] == 429 && $attempt == 0) {
				$wait = self::retry_after($response);
				if ($wait <= 2) {
					usleep((int)ceil($wait * 1000000));
					continue;
				}
			}
			return $response;
		}
		return $response;
	}

	private static function http_request($method, $url, $headers, $body)
	{
		$response_headers = array();
		$curl = curl_init($url);
		$timeout = self::request_timeout();
		$options = array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_TIMEOUT => $timeout,
			CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_HEADERFUNCTION => function ($curl, $line) use (&$response_headers) {
				$parts = explode(':', $line, 2);
				if (count($parts) == 2) {
					$response_headers[strtolower(trim($parts[0]))] = trim($parts[1]);
				}
				return strlen($line);
			},
		);
		// https only; plain http is allowed for the fake API of the tests.
		if (defined('CURLOPT_PROTOCOLS_STR')) {
			$options[CURLOPT_PROTOCOLS_STR] = defined('TH_CHAT_DISCORD_API') ? 'https,http' : 'https';
		} else {
			$options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS | (defined('TH_CHAT_DISCORD_API') ? CURLPROTO_HTTP : 0);
		}
		if ($body !== null) {
			$options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			$headers[] = 'Content-Type: application/json';
		}
		$options[CURLOPT_HTTPHEADER] = $headers;
		curl_setopt_array($curl, $options);
		$response_body = curl_exec($curl);
		$status = $response_body === false ? 0 : intval(curl_getinfo($curl, CURLINFO_HTTP_CODE));
		$error = $response_body === false ? curl_error($curl) : '';
		return array(
			'status' => $status,
			'json' => $response_body === false || $response_body === '' ? null : json_decode((string)$response_body, true),
			'headers' => $response_headers,
			'error' => $error,
		);
	}

	// Seconds to wait after a 429 (JSON retry_after, else the Retry-After header).
	private static function retry_after($response)
	{
		if (isset($response['json']['retry_after'])) {
			return max(0, (float)$response['json']['retry_after']);
		}
		if (isset($response['headers']['retry-after'])) {
			return max(0, (float)$response['headers']['retry-after']);
		}
		return 5;
	}

	private static function describe_error($response)
	{
		if ($response['status'] == 0) {
			return 'network: ' . $response['error'];
		}
		$text = 'HTTP ' . $response['status'];
		if ($response['status'] == 429) {
			$text .= ' retry after ' . round(self::retry_after($response), 1) . 's';
		} elseif (isset($response['json']['message'])) {
			$text .= ': ' . $response['json']['message'];
		}
		return cutstr($text, 250, '');
	}

	// ---- presence: linked members online on Discord ----

	public static function presence_meta()
	{
		global $_G;
		loadcache(self::PRESENCE_CACHE);
		$meta = isset($_G['cache'][self::PRESENCE_CACHE]) && is_array($_G['cache'][self::PRESENCE_CACHE]) ? $_G['cache'][self::PRESENCE_CACHE] : array();
		return array_merge(array('at' => 0, 'error' => '', 'count' => 0, 'guild_id' => '', 'channel_id' => ''), $meta);
	}

	private static function save_presence_meta($meta)
	{
		global $_G;
		savecache(self::PRESENCE_CACHE, $meta);
		$_G['cache'][self::PRESENCE_CACHE] = $meta;
	}

	// Asks Discord which linked members are online, idle or on do-not-disturb, and saves them for
	// the online list. Runs from the cron every presence_interval minutes; $force (admin button)
	// skips the schedule. Returns array('status' => 'ok'|'wait'|'busy'|'off'|'error', 'count' => n,
	// 'error' => text).
	public static function presence_snapshot($force = false)
	{
		$config = self::config();
		if (!self::presence_ready($config)) {
			return array('status' => 'off', 'count' => 0, 'error' => '');
		}
		$meta = self::presence_meta();
		$now = time();
		// A little early is fine: the cron runs on whole minutes.
		if (!$force && $meta['at'] > 0 && $meta['at'] + self::presence_interval($config) * 60 - 30 > $now) {
			return array('status' => 'wait', 'count' => 0, 'error' => '');
		}
		if (discuz_process::islocked('th_chat_discord_presence', 60)) {
			return array('status' => 'busy', 'count' => 0, 'error' => '');
		}
		try {
			$result = self::presence_snapshot_locked($config, $meta, $now);
		} finally {
			discuz_process::unlock('th_chat_discord_presence');
		}
		return $result;
	}

	private static function presence_snapshot_locked($config, $meta, $now)
	{
		$channel_id = self::channel_id($config);
		// The channel's server, asked once (again when the channel setting changes).
		if ($meta['guild_id'] === '' || $meta['channel_id'] !== $channel_id) {
			$response = self::request('GET', '/channels/' . $channel_id);
			if ($response['status'] != 200 || empty($response['json']['guild_id'])) {
				return self::presence_failed($meta, $now, self::describe_error($response));
			}
			$meta['guild_id'] = (string)$response['json']['guild_id'];
			$meta['channel_id'] = $channel_id;
		}
		$linked = array();
		foreach (DB::fetch_all("SELECT uid, account FROM %t WHERE atype=%d ORDER BY uid LIMIT %d", array('common_member_account', self::auth_account_type(), self::PRESENCE_MAX_MEMBERS)) as $row) {
			if (preg_match('/^\d{1,20}$/', (string)$row['account'])) {
				$linked[(string)$row['account']] = intval($row['uid']);
			}
		}
		// Inside a visitor's page (the response can't be sent first), don't keep them waiting long.
		$result = THChatDiscordGateway::statuses(self::bot_token($config), $meta['guild_id'], array_keys($linked), THChat::response_released() === false ? 5 : 20);
		if (!$result['ok']) {
			$error = $result['error'];
			if ($result['close_code'] == 4014) {
				$error = lang('plugin/th_chat_discord', 'presence_intents_missing');
			} elseif ($result['close_code'] == 4004) {
				$error = lang('plugin/th_chat_discord', 'presence_bad_token');
			}
			return self::presence_failed($meta, $now, $error);
		}
		DB::query("DELETE FROM %t", array('th_chat_discord_presence'));
		foreach ($result['statuses'] as $discord_id => $status) {
			if (isset($linked[$discord_id])) {
				DB::query("REPLACE INTO %t (uid, status, seen_at) VALUES (%d, %s, %d)", array('th_chat_discord_presence', $linked[$discord_id], $status, $now));
			}
		}
		$meta['at'] = $now;
		$meta['error'] = '';
		$meta['count'] = count(array_intersect_key($result['statuses'], $linked));
		self::save_presence_meta($meta);
		return array('status' => 'ok', 'count' => $meta['count'], 'error' => '');
	}

	// The snapshot failed: the online list keeps the last one until it gets too old
	// (online_statuses()), and the next try waits for the next interval.
	private static function presence_failed($meta, $now, $error)
	{
		$meta['at'] = $now;
		$meta['error'] = cutstr((string)$error, 250, '');
		self::save_presence_meta($meta);
		return array('status' => 'error', 'count' => 0, 'error' => $meta['error']);
	}

	// Linked members online on Discord, for the chat's online list: uid => 'online'|'idle'|'dnd'.
	// Empty while presence is off, or when the last good snapshot is older than two intervals.
	public static function online_statuses()
	{
		$statuses = array();
		$config = self::config();
		if (!self::presence_ready($config)) {
			return $statuses;
		}
		$fresh = time() - 2 * self::presence_interval($config) * 60 - 120;
		foreach (DB::fetch_all("SELECT uid, status FROM %t WHERE seen_at>%d", array('th_chat_discord_presence', $fresh)) as $row) {
			$statuses[intval($row['uid'])] = (string)$row['status'];
		}
		return $statuses;
	}

	// ---- inbound ----

	public static function after_poll()
	{
		$config = self::config();
		if (!self::inbound_ready($config)) {
			return;
		}
		$state = self::state();
		$now = time();
		if ($state && $state['next_pull_at'] <= $now && $state['pull_lock_until'] < $now) {
			THChat::defer(array(__CLASS__, 'pull'), array('poll'));
		}
	}

	// The plugin cron (cron/cron_th_chat_discord.php).
	public static function cron()
	{
		$config = self::config();
		DB::query("DELETE FROM %t WHERE `time`<%d", array('th_chat_discord', time() - self::BRIDGE_ROWS_KEPT_FOR));
		require_once libfile('class/THChatDiscordDM', 'plugin/th_chat_discord');
		if (THChatDiscordDM::ready($config)) {
			self::run_every_minute();
			THChat::defer(array('THChatDiscordDM', 'run'));
		}
		if (!self::inbound_ready($config)) {
			return;
		}
		self::run_every_minute();
		THChat::defer(array(__CLASS__, 'pull'), array('cron'));
		if (self::presence_ready($config)) {
			THChat::defer(array(__CLASS__, 'presence_snapshot'));
		}
	}

	// Discuz plugin crons can list at most 12 minutes per hour, so the cron file runs every 5
	// minutes and moves its own next run to the next minute while there is work for it.
	private static function run_every_minute()
	{
		$next = time() + 60 - time() % 60;
		DB::query("UPDATE %t SET nextrun=%d WHERE filename=%s AND available>0 AND nextrun>%d", array('common_cron', $next, self::CRON_FILE, $next));
	}

	// Reads new messages from the channel and imports them. $force skips the schedule (admin
	// button) but never the lock. Returns array('status' => ..., 'imported' => n).
	public static function pull($trigger = 'cron', $force = false)
	{
		$config = self::config();
		if (!self::inbound_ready($config)) {
			return array('status' => 'off', 'imported' => 0);
		}
		$now = time();
		$state = self::state();
		if (!$force && $state['next_pull_at'] > $now) {
			return array('status' => 'wait', 'imported' => 0);
		}
		if (!self::lock_pull($now)) {
			return array('status' => 'busy', 'imported' => 0);
		}
		try {
			return self::pull_locked($config, self::state(), $now);
		} finally {
			self::unlock_pull();
		}
	}

	private static function pull_locked($config, $state, $now)
	{
		$channel = self::channel_id($config);
		$limit = self::fetch_limit($config);
		$cooldown = self::pull_cooldown($config);
		$cursor = $state['channel_id'] === $channel ? (string)$state['last_discord_id'] : '';
		if ($cursor === '') {
			// First pull (or a new channel): start from the newest message, without importing history.
			$response = self::request('GET', '/channels/' . $channel . '/messages?limit=1');
			if ($response['status'] != 200 || !is_array($response['json'])) {
				return self::pull_failed($response, $state, $cooldown);
			}
			$newest = isset($response['json'][0]['id']) ? (string)$response['json'][0]['id'] : self::snowflake_for_time($now);
			self::save_state(array(
				'channel_id' => $channel,
				'last_discord_id' => $newest,
				'last_pull_at' => $now,
				'next_pull_at' => $now + $cooldown,
				'pull_fail_count' => 0,
				'pull_error' => '',
			));
			return array('status' => 'started', 'imported' => 0);
		}
		$imported = 0;
		$more = false;
		for ($page = 0; $page < self::MAX_PAGES; $page++) {
			$response = self::request('GET', '/channels/' . $channel . '/messages?limit=' . $limit . '&after=' . $cursor);
			if ($response['status'] != 200 || !is_array($response['json'])) {
				return self::pull_failed($response, $state, $cooldown, $imported);
			}
			$messages = array_filter($response['json'], function ($message) {
				return is_array($message) && isset($message['id']) && preg_match('/^\d{1,20}$/', (string)$message['id']);
			});
			usort($messages, function ($a, $b) {
				return self::compare_ids($a['id'], $b['id']);
			});
			foreach ($messages as $message) {
				if (self::compare_ids($message['id'], $cursor) <= 0) {
					continue;
				}
				if (self::import($message, $config) === 'imported') {
					$imported++;
				}
				$cursor = (string)$message['id'];
			}
			self::save_state(array('last_discord_id' => $cursor));
			$more = count($response['json']) >= $limit;
			if (!$more) {
				break;
			}
		}
		self::save_state(array(
			'last_pull_at' => $now,
			// More pages waiting: the next poll or cron run carries on straight away.
			'next_pull_at' => $more ? $now : $now + $cooldown,
			'pull_fail_count' => 0,
			'pull_error' => '',
		));
		return array('status' => 'ok', 'imported' => $imported);
	}

	// Always moves next_pull_at forward: exponential backoff from the interval, at least the
	// 429 retry_after, at least CONFIG_ERROR_BACKOFF for 401/403/404.
	private static function pull_failed($response, $state, $cooldown, $imported = 0)
	{
		$now = time();
		$pull_fail_count = intval($state['pull_fail_count']) + 1;
		$delay = min(self::MAX_BACKOFF, $cooldown * pow(2, min($pull_fail_count, 12)));
		if ($response['status'] == 429) {
			$delay = max($delay, (int)ceil(self::retry_after($response)));
		} elseif (in_array($response['status'], array(401, 403, 404), true)) {
			$delay = max($delay, self::CONFIG_ERROR_BACKOFF);
		}
		self::save_state(array(
			'last_pull_at' => $now,
			'next_pull_at' => $now + $delay,
			'pull_fail_count' => min(65535, $pull_fail_count),
			'pull_error' => self::describe_error($response),
		));
		return array('status' => 'error', 'imported' => $imported, 'error' => self::describe_error($response), 'retry_in' => $delay);
	}

	// Imports one Discord message. Returns 'imported', 'duplicate' or why it was skipped.
	public static function import($message, $config)
	{
		$discord_id = (string)$message['id'];
		$author = isset($message['author']) && is_array($message['author']) ? $message['author'] : array();
		$skip_reason = '';
		if (!empty($message['webhook_id'])) {
			// Includes our own webhook's messages.
			$skip_reason = 'webhook';
		} elseif (!empty($author['bot']) || !empty($author['system'])) {
			$skip_reason = 'bot';
		} elseif (!in_array(intval(isset($message['type']) ? $message['type'] : 0), array(0, 19), true)) {
			// Joins, pins, boosts and other system messages. 19 = a reply.
			$skip_reason = 'type';
		}
		// The unique key claims the message, so it is imported at most once.
		if (!self::record_bridged($discord_id, 0, 'in', $skip_reason)) {
			return 'duplicate';
		}
		if ($skip_reason === '') {
			$result = self::create_chat_message($message, $author, $config);
			if (is_array($result)) {
				DB::update('th_chat_discord', array('message_id' => $result[0]), DB::field('discord_id', $discord_id));
				return 'imported';
			}
			$skip_reason = $result;
			DB::update('th_chat_discord', array('skip_reason' => $skip_reason), DB::field('discord_id', $discord_id));
		}
		return $skip_reason;
	}

	// Discord user id => user, for the users a Discord message mentions.
	private static function mentioned_users($message)
	{
		$mentions = array();
		foreach (!empty($message['mentions']) && is_array($message['mentions']) ? $message['mentions'] : array() as $user) {
			if (isset($user['id'])) {
				$mentions[(string)$user['id']] = $user;
			}
		}
		return $mentions;
	}

	// Saves Discord message $message as a chat message. Returns array(new id) or why it was skipped.
	private static function create_chat_message($message, $author, $config)
	{
		$member = null;
		$as = null;
		$account_type = self::auth_account_type();
		if ($account_type && !empty($author['id'])) {
			$account = DB::fetch_first("SELECT uid FROM %t WHERE account=%s AND atype=%d", array('common_member_account', (string)$author['id'], $account_type));
			if ($account) {
				$member = DB::fetch_first("SELECT uid,username,groupid FROM %t WHERE uid=%d", array('common_member', $account['uid']));
			}
		}
		if (!$member) {
			// Not linked to a forum account: the Discord bot posts it for them, with their Discord
			// name and picture (or it is skipped, setting unlinked_messages). The word filter is a
			// guest's.
			$bot_uid = !empty($config['unlinked_messages']) ? THChat::bot_uid(self::SOURCE) : 0;
			if (!$bot_uid) {
				return 'unlinked';
			}
			$member = array('uid' => $bot_uid, 'groupid' => 7);
			$as = array('name' => self::display_name($author), 'avatar' => self::author_avatar($author));
		} elseif (THChatMessage::is_banned($member['uid'], $member['groupid'])) {
			// The forum's chat rules apply as if the member had typed the message in the chat.
			return 'banned';
		}
		$content = str_replace(array("\r\n", "\r"), "\n", isset($message['content']) ? (string)$message['content'] : '');
		$content = preg_replace('~<(https?://[^\s>]+)>~', '$1', $content);
		$mentions = self::mentioned_users($message);
		$plain_text = self::plain_text($content, $mentions);
		$chat_config = self::chat_config();
		$max_length = isset($chat_config['max_length']) ? intval($chat_config['max_length']) : 0;
		if ($max_length > 0 && mb_strlen($plain_text, 'UTF-8') > $max_length) {
			return 'too_long';
		}
		$censored = THChatMessage::censor_as($member['groupid'], $content);
		if ($censored === false) {
			return 'censored';
		}
		$content = $censored;
		if ($as) {
			$as['name'] = THChatMessage::censor_as($member['groupid'], $as['name']);
			if ($as['name'] === false) {
				return 'censored';
			}
		}

		$html = trim($content) !== '' ? self::render_text($content, $mentions) : '';
		$images = self::render_attachments($message);
		if ($html === '' && $images === '') {
			return 'empty';
		}
		if ($images !== '') {
			$html .= ($html !== '' ? '<br />' : '') . $images;
		}
		list($old_quote, $reply_id, $reply_uid) = self::render_reply($message);
		$time = time();
		if (!empty($message['timestamp']) && ($sent_time = strtotime($message['timestamp'])) && $sent_time < $time) {
			$time = $sent_time;
		}
		$id = THChat::post(($as ? array('bot' => self::SOURCE, 'as' => $as) : array('uid' => intval($member['uid']))) + array(
			'html' => $old_quote . $html,
			'raw' => isset($message['content']) ? (string)$message['content'] : '',
			'reply_id' => $reply_id,
			'reply_uid' => $reply_uid,
			'time' => $time,
			'source' => self::SOURCE,
		));
		return is_array($id) ? 'error' : array($id);
	}

	// Adds a th_chat_discord row; false when that Discord message already has one (unique key).
	// SET syntax: Discuz's query filter rejects "th_chat_discord (" because it contains "ord(".
	private static function record_bridged($discord_id, $message_id, $direction, $skip_reason)
	{
		DB::query("INSERT IGNORE INTO %t SET discord_id=%s, message_id=%d, direction=%s, skip_reason=%s, `time`=%d", array('th_chat_discord', $discord_id, $message_id, $direction, $skip_reason, time()));
		return DB::affected_rows() > 0;
	}

	public static function display_name($user)
	{
		foreach (array('global_name', 'username') as $key) {
			if (!empty($user[$key])) {
				$name = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$user[$key]));
				if ($name !== '') {
					return mb_substr($name, 0, 32, 'UTF-8');
				}
			}
		}
		return 'Discord';
	}

	private static function escape_html($text)
	{
		return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
	}

	// Discord markup for user, role and channel mentions and custom emoji.
	const MARKUP_TOKEN_PATTERN = '/(<@!?\d+>|<@&\d+>|<#\d+>|<a?:\w{1,32}:\d+>)/';

	// The content with mentions and custom emoji as text (for length checks and quotes).
	public static function plain_text($content, $mentions)
	{
		return preg_replace_callback(self::MARKUP_TOKEN_PATTERN, function ($match) use ($mentions) {
			return self::markup_token_text($match[1], $mentions);
		}, $content);
	}

	private static function markup_token_text($token, $mentions)
	{
		if (preg_match('/^<@!?(\d+)>$/', $token, $match)) {
			return '@' . (isset($mentions[$match[1]]) ? self::display_name($mentions[$match[1]]) : 'unknown');
		}
		if (preg_match('/^<a?:(\w+):\d+>$/', $token, $match)) {
			return ':' . $match[1] . ':';
		}
		return $token[1] == '#' ? '#channel' : '@role';
	}

	// Plain text to HTML: escaped, https links clickable, mentions of linked members as mention
	// links (so they are notified like a forum @mention).
	public static function render_text($content, $mentions)
	{
		$account_type = self::auth_account_type();
		$parts = preg_split(self::MARKUP_TOKEN_PATTERN, $content, -1, PREG_SPLIT_DELIM_CAPTURE);
		$html = '';
		foreach ($parts as $i => $part) {
			if ($i % 2 == 0) {
				$html .= self::linkify($part);
				continue;
			}
			if ($account_type && preg_match('/^<@!?(\d+)>$/', $part, $match)) {
				$member = DB::fetch_first("SELECT m.uid,m.username,g.color FROM %t a INNER JOIN %t m ON m.uid=a.uid LEFT JOIN %t g ON g.groupid=m.groupid WHERE a.account=%s AND a.atype=%d", array('common_member_account', 'common_member', 'common_usergroup', $match[1], $account_type));
				if ($member) {
					$html .= THChatMessage::user_link($member['uid'], $member['username'], $member['color'], '@');
					continue;
				}
			}
			$html .= self::escape_html(self::markup_token_text($part, $mentions));
		}
		return nl2br($html, false);
	}

	private static function linkify($text)
	{
		$parts = preg_split('~(https://[^\s<>"\']+)~', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
		$html = '';
		foreach ($parts as $i => $part) {
			if ($i % 2 == 0) {
				$html .= self::escape_html($part);
				continue;
			}
			$tail = '';
			if (preg_match('~[.,!?;:)\]]+$~', $part, $match)) {
				$tail = $match[0];
				$part = substr($part, 0, -strlen($tail));
			}
			$html .= '<a href="' . self::escape_html($part) . '" target="_blank" rel="nofollow noopener noreferrer">' . self::escape_html($part) . '</a>' . self::escape_html($tail);
		}
		return $html;
	}

	// Discord's links to uploaded files stop working after about a day, so uploaded pictures are
	// kept on the forum, in 2th Chat's upload folder (cleaned up with it). The picture's URL, or ''
	// when it can't be kept (then the Discord link is used).
	const KEEP_IMAGE_BYTES = 8388608;

	private static function keep_image($file)
	{
		$url = isset($file['url']) ? (string)$file['url'] : '';
		if (!preg_match('~^https://(cdn\.discordapp\.com|media\.discordapp\.net)/~i', $url) || (isset($file['size']) && intval($file['size']) > self::KEEP_IMAGE_BYTES) || !function_exists('curl_init')) {
			return '';
		}
		$curl = curl_init($url);
		$timeout = self::request_timeout();
		curl_setopt_array($curl, array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => $timeout,
			CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_MAXFILESIZE => self::KEEP_IMAGE_BYTES,
			CURLOPT_USERAGENT => self::USER_AGENT,
		));
		$data = curl_exec($curl);
		if ($data === false || intval(curl_getinfo($curl, CURLINFO_HTTP_CODE)) != 200 || strlen($data) > self::KEEP_IMAGE_BYTES) {
			return '';
		}
		// The file type comes from the image data, as for pictures uploaded in the chat.
		$extensions = array(IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp');
		$image = @getimagesizefromstring($data);
		if (!$image || !isset($extensions[$image[2]])) {
			return '';
		}
		$dir = DISCUZ_PLUGIN('th_chat') . '/img_up';
		if (!is_dir($dir)) {
			@mkdir($dir, 0755);
			@touch($dir . '/index.htm');
		}
		$name = 'discord_' . date('YmdHis') . '_' . random(6) . '.' . $extensions[$image[2]];
		if (@file_put_contents($dir . '/' . $name, $data) === false) {
			return '';
		}
		@chmod($dir . '/' . $name, 0644);
		return 'source/plugin/th_chat/img_up/' . $name;
	}

	// Attachments and embed images. Images load through Discord's media proxy (proxy_url), so
	// readers' IP addresses aren't sent to the sites the images came from.
	public static function render_attachments($message)
	{
		$parts = array();
		$seen = array();
		$image_count = 0;
		$add_image = function ($url, $alt, $kept = false) use (&$parts, &$seen, &$image_count) {
			if ((!$kept && !self::is_https($url)) || isset($seen[$url]) || $image_count >= self::MAX_IMAGES) {
				return;
			}
			$seen[$url] = true;
			$image_count++;
			$parts[] = '<a href="' . self::escape_html($url) . '" target="_blank" rel="nofollow noopener noreferrer"><img src="' . self::escape_html($url) . '" alt="' . self::escape_html($alt) . '" loading="lazy" /></a>';
		};
		if (!empty($message['attachments']) && is_array($message['attachments'])) {
			foreach ($message['attachments'] as $file) {
				$name = isset($file['filename']) ? (string)$file['filename'] : 'file';
				$type = isset($file['content_type']) ? (string)$file['content_type'] : '';
				if (strpos($type, 'image/') === 0 && !empty($file['proxy_url'])) {
					$kept = $image_count < self::MAX_IMAGES ? self::keep_image($file) : '';
					$add_image($kept !== '' ? $kept : (string)$file['proxy_url'], $name, $kept !== '');
				} elseif (!empty($file['url']) && self::is_https((string)$file['url'])) {
					$parts[] = '<a href="' . self::escape_html($file['url']) . '" target="_blank" rel="nofollow noopener noreferrer">📎 ' . self::escape_html($name) . '</a>';
				}
			}
		}
		if (!empty($message['embeds']) && is_array($message['embeds'])) {
			foreach ($message['embeds'] as $embed) {
				$type = isset($embed['type']) ? $embed['type'] : '';
				if (in_array($type, array('image', 'gifv'), true) && !empty($embed['thumbnail']['proxy_url'])) {
					$add_image((string)$embed['thumbnail']['proxy_url'], 'image');
				} elseif (!empty($embed['image']['proxy_url'])) {
					$add_image((string)$embed['image']['proxy_url'], 'image');
				}
			}
		}
		if (!empty($message['sticker_items']) && is_array($message['sticker_items'])) {
			foreach ($message['sticker_items'] as $sticker) {
				if (!empty($sticker['name'])) {
					$parts[] = self::escape_html('[' . $sticker['name'] . ']');
				}
			}
		}
		return implode('<br />', $parts);
	}

	// A Discord reply: array(copied block, reply_id, reply_uid). When the replied-to message is in
	// the chat (it came from or went to the forum), a reply to it, and its author is notified.
	// Otherwise (a Discord message the chat never got) a copy of it, the way replies were kept
	// before 5.0.0.
	private static function render_reply($message)
	{
		if (empty($message['referenced_message']) || !is_array($message['referenced_message']) || empty($message['referenced_message']['id'])) {
			return array('', 0, 0);
		}
		$replied = $message['referenced_message'];
		$row = DB::fetch_first("SELECT m.id,m.uid,u.username,g.color FROM %t d INNER JOIN %t m ON m.id=d.message_id LEFT JOIN %t u ON u.uid=m.uid LEFT JOIN %t g ON g.groupid=u.groupid WHERE d.discord_id=%s AND m.deleted=0", array('th_chat_discord', 'th_chat_message', 'common_member', 'common_usergroup', (string)$replied['id']));
		if ($row && $row['username'] !== null) {
			return array('', intval($row['id']), intval($row['uid']));
		}
		$mentions = self::mentioned_users($replied);
		$excerpt = trim(preg_replace('/\s+/u', ' ', self::plain_text(isset($replied['content']) ? (string)$replied['content'] : '', $mentions)));
		if ($excerpt === '' && !empty($replied['attachments'])) {
			$excerpt = '📎';
		}
		$excerpt = mb_strlen($excerpt, 'UTF-8') > 100 ? mb_substr($excerpt, 0, 100, 'UTF-8') . '…' : $excerpt;
		$name = self::escape_html(self::display_name(isset($replied['author']) ? $replied['author'] : array()));
		return array('[quota]<div class="thchat-quote">' . $name . ': ' . self::escape_html($excerpt) . '</div>[/quota]', 0, 0);
	}

	// Snowflakes are up to 20 digits: compare as strings by length, then digits.
	public static function compare_ids($a, $b)
	{
		$a = (string)$a;
		$b = (string)$b;
		return strlen($a) == strlen($b) ? strcmp($a, $b) : (strlen($a) < strlen($b) ? -1 : 1);
	}

	// A snowflake for a Unix time (used as the cursor when the channel is empty).
	public static function snowflake_for_time($time)
	{
		return (string)((intval($time) * 1000 - 1420070400000) << 22);
	}

	// ---- outbound ----

	// After a general-room message is saved ('send'), edited ('edit') or deleted ('delete').
	public static function queue($action, $id)
	{
		if (in_array($action, array('send', 'edit', 'delete'), true) && $id > 0 && self::outbound_ready(self::config())) {
			THChat::defer(array(__CLASS__, 'push'), array($action, intval($id)));
		}
	}

	// Sends, edits or deletes the webhook message of chat message $id. Returns true on success.
	public static function push($action, $id)
	{
		$config = self::config();
		$webhook = self::parse_webhook($config);
		if (!self::enabled($config) || !$webhook) {
			return false;
		}
		$state = self::state();
		if ($state['push_paused_until'] > time()) {
			// Discord asked us to slow down, or the webhook is broken: drop until then.
			return false;
		}
		$path = '/webhooks/' . $webhook[0] . '/' . $webhook[1];
		if ($action == 'send') {
			$row = self::outbound_row($id, $config);
			if (!$row || DB::result_first("SELECT id FROM %t WHERE message_id=%d AND direction='out'", array('th_chat_discord', $id))) {
				return false;
			}
			$payload = self::webhook_payload($row);
			if (!$payload) {
				return false;
			}
			$response = self::request('POST', $path . '?wait=true', $payload, false);
			if ($response['status'] == 200 && isset($response['json']['id']) && preg_match('/^\d{1,20}$/', (string)$response['json']['id'])) {
				self::record_bridged((string)$response['json']['id'], $id, 'out', '');
				self::push_succeeded($state);
				return true;
			}
			return self::push_failed($response);
		}
		$discord_id = DB::result_first("SELECT discord_id FROM %t WHERE message_id=%d AND direction='out'", array('th_chat_discord', $id));
		if (!$discord_id) {
			return false;
		}
		if ($action == 'edit') {
			$row = self::outbound_row($id, $config);
			$payload = $row ? self::webhook_payload($row) : null;
			if (!$payload) {
				return false;
			}
			// A webhook message's name and avatar can't be changed.
			unset($payload['username'], $payload['avatar_url']);
			$response = self::request('PATCH', $path . '/messages/' . $discord_id, $payload, false);
			if ($response['status'] == 200) {
				self::push_succeeded($state);
				return true;
			}
		} else {
			$response = self::request('DELETE', $path . '/messages/' . $discord_id, null, false);
			if ($response['status'] == 204 || $response['status'] == 404) {
				// 404: already deleted on Discord.
				self::push_succeeded($state);
				return true;
			}
		}
		return self::push_failed($response);
	}

	// Admin page: posts $text through the webhook, even while sending is paused, and clears the
	// pause when it works. Returns '' on success, else the error.
	public static function test_webhook($text)
	{
		$webhook = self::parse_webhook(self::config());
		if (!$webhook) {
			return 'no webhook';
		}
		$response = self::request('POST', '/webhooks/' . $webhook[0] . '/' . $webhook[1] . '?wait=true', array(
			'content' => $text,
			'username' => '2th Chat',
			'allowed_mentions' => array('parse' => array()),
		), false);
		if ($response['status'] == 200) {
			self::save_state(array('push_paused_until' => 0, 'push_error' => ''));
			return '';
		}
		self::push_failed($response);
		return self::describe_error($response);
	}

	private static function push_succeeded($state)
	{
		if ($state['push_error'] !== '') {
			self::save_state(array('push_error' => ''));
		}
	}

	private static function push_failed($response)
	{
		$delay = 0;
		if ($response['status'] == 429) {
			$delay = (int)ceil(self::retry_after($response));
		} elseif (in_array($response['status'], array(401, 403, 404), true)) {
			$delay = self::CONFIG_ERROR_BACKOFF;
		} elseif ($response['status'] == 0 || $response['status'] >= 500) {
			$delay = 30;
		}
		$data = array('push_error' => self::describe_error($response));
		if ($delay > 0) {
			$data['push_paused_until'] = time() + $delay;
		}
		self::save_state($data);
		return false;
	}

	// The chat row to send, or null: THChat::bridgeable() decides (members' messages and every
	// add-on's, but no private messages, notices or messages marked forum-only), minus the
	// sources switched off in the settings and anything that came from Discord in the first place.
	private static function outbound_row($id, $config)
	{
		$row = DB::fetch_first("SELECT n.*,m.username FROM %t n LEFT JOIN %t m ON m.uid=n.uid WHERE n.id=%d", array('th_chat_message', 'common_member', $id));
		if ($row) {
			THChatBot::fill($row, array('uid' => array('username')));
		}
		if (!$row || $row['uid'] < 1 || $row['username'] === null) {
			return null;
		}
		return THChat::bridgeable($row, self::skipped_sources($config)) ? $row : null;
	}

	// Where the Discord tab's checklist keeps the sources not sent (common_syscache): "a,b".
	const SKIP_CACHE = 'th_chat_discord_skip';

	// The sources not sent to Discord: the Discord tab's checklist, plus this bridge's own messages.
	// (Before 5.0.0's settings review the list was the skip_sources setting; a forum not upgraded
	// yet still has it there.)
	public static function skipped_sources($config)
	{
		$saved = C::t('common_syscache')->fetch_syscache(self::SKIP_CACHE);
		$setting = is_string($saved) ? $saved : (isset($config['skip_sources']) ? (string)$config['skip_sources'] : '');
		$skip = preg_split('/[^a-z0-9_]+/', strtolower($setting), -1, PREG_SPLIT_NO_EMPTY);
		$skip[] = self::SOURCE;
		return array_values(array_unique($skip));
	}

	// The Discord tab's checklist: THChat::bridge_sources(), plus the sources switched off that
	// it doesn't list any more (their add-on is off and they have no recent messages), so saving
	// the checklist keeps them off. Discord's own messages are never sent back, so not listed.
	public static function checklist_sources($config)
	{
		$list = THChat::bridge_sources();
		foreach (self::skipped_sources($config) as $source) {
			if (!isset($list[$source])) {
				$list[$source] = array('label' => $source, 'color' => '');
			}
		}
		unset($list[self::SOURCE]);
		return $list;
	}

	// Saves the sources to skip (the Discord tab's checklist); $skip is a list of source names.
	public static function save_skipped_sources($skip)
	{
		$clean = array();
		foreach ((array)$skip as $source) {
			$source = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$source));
			if ($source !== '' && $source !== self::SOURCE && !in_array($source, $clean, true)) {
				$clean[] = $source;
			}
		}
		C::t('common_syscache')->insert_syscache(self::SKIP_CACHE, implode(',', $clean));
		return $clean;
	}

	// "name: excerpt" of the message chat row $row replies to (reply_id), or '' (not a reply, or
	// the original was deleted).
	private static function replied_excerpt($row)
	{
		if (empty($row['reply_id'])) {
			return '';
		}
		$original = DB::fetch_first("SELECT n.html,n.deleted,n.type,m.username FROM %t n LEFT JOIN %t m ON m.uid=n.uid WHERE n.id=%d", array('th_chat_message', 'common_member', $row['reply_id']));
		if (!$original || $original['deleted'] || in_array($original['type'], array('notice', 'clear'), true)) {
			return '';
		}
		if (isset($row['reply_part']) && $row['reply_part'] !== '') {
			$text = '“' . $row['reply_part'] . '”';
		} else {
			$excerpt = THChatMessage::excerpt($original['html']);
			$text = $excerpt['kind'] === 'text' ? $excerpt['text'] : ($excerpt['kind'] === 'gif' ? 'GIF' : '📎');
		}
		return trim((string)$original['username'] . ': ' . $text);
	}

	// The webhook payload for a chat row, or null when there is nothing to send.
	public static function webhook_payload($row)
	{
		$images = array();
		if ($row['type'] == 'bot') {
			$content = self::html_to_markdown(THChatMessage::strip_old_quote((string)$row['html']));
		} else {
			$raw = $row['raw'] !== null ? (string)$row['raw'] : html_entity_decode(strip_tags(THChatMessage::strip_old_quote((string)$row['html'])), ENT_QUOTES, 'UTF-8');
			$content = self::bbcode_to_markdown($raw, $images);
		}
		// The message it replies to, as "> name: excerpt".
		$replied = self::replied_excerpt($row);
		if ($replied !== '') {
			$content = '> ' . $replied . "\n" . $content;
		} elseif (preg_match('/\[quota\](.*?)\[\/quota\]/s', (string)$row['html'], $match)) {
			// A reply from before 5.0.0, with a copy of the original.
			$copied = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('/<img[^>]*>/i', ' ', $match[1])), ENT_QUOTES, 'UTF-8')));
			if ($copied !== '') {
				$copied = mb_strlen($copied, 'UTF-8') > 150 ? mb_substr($copied, 0, 150, 'UTF-8') . '…' : $copied;
				$content = '> ' . $copied . "\n" . $content;
			}
		}
		$content = trim($content);
		if (mb_strlen($content, 'UTF-8') > 2000) {
			$content = mb_substr($content, 0, 1999, 'UTF-8') . '…';
		}
		if ($content === '' && !$images) {
			return null;
		}
		list($content, $pinged) = self::ping_mentions($row, $content);
		$payload = array(
			'content' => $content,
			'username' => self::webhook_name($row['username'], $row['uid']),
			'avatar_url' => self::absolute_url(THChatBot::avatar_of($row['uid'], 'middle')),
			// Only the members it @mentions are pinged: never @everyone, @here or roles.
			'allowed_mentions' => $pinged ? array('parse' => array(), 'users' => $pinged) : array('parse' => array()),
		);
		if ($payload['avatar_url'] === '' || preg_match('~\.svg(?:[?#]|$)~i', $payload['avatar_url'])) {
			// Discord can't show SVG avatars (like Discuz's default one); it uses the webhook's own.
			unset($payload['avatar_url']);
		}
		if ($images) {
			$payload['embeds'] = array();
			foreach ($images as $url) {
				$payload['embeds'][] = array('image' => array('url' => $url));
			}
		}
		return $payload;
	}

	// @mentions of members linked to Discord become Discord mentions, which ping them: the chat's
	// mention links (class thchat-user-<uid>, THChatMessage::link_mentions()) say who, and their
	// @name in $content is replaced by <@discord id>. Returns array(content, pinged ids).
	public static function ping_mentions($row, $content)
	{
		$account_type = self::auth_account_type();
		if (!$account_type || !preg_match_all('/class="thchat-mention thchat-user-(\d+)"/', (string)$row['html'], $matches)) {
			return array($content, array());
		}
		$uids = array_values(array_unique(array_map('intval', $matches[1])));
		$pinged = array();
		foreach (DB::fetch_all("SELECT a.account, m.username FROM %t a INNER JOIN %t m ON m.uid=a.uid WHERE a.uid IN (%n) AND a.atype=%d", array('common_member_account', 'common_member', $uids, $account_type)) as $member) {
			$id = (string)$member['account'];
			if (!preg_match('/^\d{1,20}$/', $id) || count($pinged) >= self::MAX_PINGS) {
				continue;
			}
			// The name ends where a forum mention ends (link_mentions()).
			$pattern = '/@' . preg_quote((string)$member['username'], '/') . '(?=$|[\s<>"\'&@,*%])/iu';
			$content = preg_replace($pattern, '<@' . $id . '>', $content, -1, $count);
			if ($count) {
				$pinged[] = $id;
			}
		}
		return array($content, $pinged);
	}

	// Webhook names must be 1-80 characters and can't contain "discord" or "clyde" (Discord
	// rejects the message otherwise), nor @ # : ```, nor be "everyone" or "here".
	public static function webhook_name($name, $uid)
	{
		$name = preg_replace('/[\x00-\x1F\x7F@#:`]+/u', '', (string)$name);
		$name = preg_replace_callback('/discord|clyde/i', function ($match) {
			// Discord -> Disc0rd, Clyde -> Clyd3
			return preg_replace(array('/o/', '/O/', '/e/', '/E/'), array('0', '0', '3', '3'), $match[0]);
		}, $name);
		$name = trim($name);
		if (in_array(strtolower($name), array('everyone', 'here'), true)) {
			$name .= ' ' . intval($uid);
		}
		if ($name === '') {
			$name = 'Member ' . intval($uid);
		}
		return mb_substr($name, 0, 80, 'UTF-8');
	}

	// What a member typed (Discuz BBCode) as Discord markdown. Images and smilies are collected
	// into $images as absolute https URLs (others are dropped: Discord can't show relative URLs).
	public static function bbcode_to_markdown($text, &$images)
	{
		$text = str_replace(array("\r\n", "\r"), "\n", (string)$text);
		// Finished markdown is swapped out for placeholders, so later steps can't change it.
		$protected = array();
		$protect = function ($markdown) use (&$protected) {
			$protected[] = $markdown;
			return "\x01" . (count($protected) - 1) . "\x01";
		};
		$text = preg_replace_callback('~\[code\](.*?)\[/code\]~is', function ($match) use ($protect) {
			$code = trim(str_replace("```", "`\u{200B}`\u{200B}`", $match[1]), "\n");
			return $protect(strpos($code, "\n") === false && strpos($code, '`') === false ? '`' . $code . '`' : "```\n" . $code . "\n```");
		}, $text);
		$add_image = function ($url) use (&$images) {
			if (count($images) < self::MAX_IMAGES && !in_array($url, $images, true)) {
				$images[] = $url;
			}
		};
		$text = preg_replace_callback('~\[img(?:=[^\]]*)?\](.*?)\[/img\]~is', function ($match) use ($add_image) {
			$url = self::https_url($match[1]);
			if ($url !== '') {
				$add_image($url);
				return '';
			}
			// An http image can still be opened as a link.
			$url = self::absolute_url($match[1]);
			return preg_match('~^http://~i', $url) ? $url : '';
		}, $text);
		$text = preg_replace_callback('~\[url=([^\]]+)\](.*?)\[/url\]~is', function ($match) use ($protect) {
			$url = self::absolute_url($match[1]);
			$label = trim(strip_tags($match[2]));
			if ($url === '') {
				return $label;
			}
			if ($label === '' || $label === $url || $label === $match[1]) {
				return $protect($url);
			}
			return $protect('[' . self::link_label($label) . ']('. str_replace(array('(', ')', ' '), array('%28', '%29', '%20'), $url) . ')');
		}, $text);
		$text = preg_replace_callback('~\[url\](.*?)\[/url\]~is', function ($match) use ($protect) {
			$url = self::absolute_url($match[1]);
			return $url !== '' ? $protect($url) : '';
		}, $text);
		// After links, so a smiley code inside a URL stays part of the URL.
		$text = self::replace_smilies($text, $add_image);
		$text = preg_replace_callback('~\[quote\](.*?)\[/quote\]~is', function ($match) {
			return "\n" . preg_replace('/^/m', '> ', trim($match[1])) . "\n";
		}, $text);
		$markdown_marks = array('b' => '**', 'i' => '*', 'u' => '__', 's' => '~~');
		foreach ($markdown_marks as $tag => $mark) {
			$text = preg_replace('~\[' . $tag . '\](.*?)\[/' . $tag . '\]~is', $mark . '$1' . $mark, $text);
		}
		// Formatting Discord can't show: keep the text inside.
		$text = preg_replace('~\[/?(?:color|size|font|align|backcolor|float|indent|p|list|\*|hr|table|tr|td|th|hide|free|media|audio|flash|sup|sub|email|qq|i|b|u|s|quote|code|url|img)(?:=[^\]]*)?\]~i', '', $text);
		$text = preg_replace_callback("~\x01(\d+)\x01~", function ($match) use ($protected) {
			return $protected[$match[1]];
		}, $text);
		return trim(preg_replace("/\n{3,}/", "\n\n", $text));
	}

	// Discuz smilies (codes like :) or {:2_30:}) become images, removed from the text.
	private static function replace_smilies($text, $add_image)
	{
		global $_G;
		loadcache(array('smilies', 'smileytypes'));
		$smilies = isset($_G['cache']['smilies']) ? $_G['cache']['smilies'] : null;
		if (empty($smilies['searcharray']) || !is_array($smilies['searcharray'])) {
			return $text;
		}
		foreach ($smilies['searcharray'] as $key => $pattern) {
			if (!@preg_match($pattern, $text)) {
				continue;
			}
			$file = isset($smilies['replacearray'][$key]) ? (string)$smilies['replacearray'][$key] : '';
			if (preg_match('/src="([^"]+)"/', $file, $match)) {
				// discuzcode() already turned the cached names into <img> tags in this request.
				$url = $match[1];
			} else {
				$type = isset($smilies['typearray'][$key]) ? $smilies['typearray'][$key] : 0;
				$dir = isset($_G['cache']['smileytypes'][$type]['directory']) ? $_G['cache']['smileytypes'][$type]['directory'] : '';
				$url = STATICURL . 'image/smiley/' . $dir . '/' . $file;
			}
			$url = self::https_url($url);
			if ($url !== '') {
				$add_image($url);
			}
			$text = preg_replace($pattern, '', $text);
		}
		return $text;
	}

	// Thread notices (HTML with links) as markdown with absolute links.
	public static function html_to_markdown($html)
	{
		$html = preg_replace_callback('~<a\s[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)</a>~is', function ($match) {
			$url = self::absolute_url($match[2]);
			$label = trim(html_entity_decode(strip_tags($match[3]), ENT_QUOTES, 'UTF-8'));
			if ($url === '') {
				return htmlspecialchars($label, ENT_NOQUOTES, 'UTF-8');
			}
			return htmlspecialchars('[' . self::link_label($label) . '](' . str_replace(array('(', ')', ' '), array('%28', '%29', '%20'), $url) . ')', ENT_NOQUOTES, 'UTF-8');
		}, (string)$html);
		$html = preg_replace('~<br\s*/?>~i', "\n", $html);
		return trim(html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'));
	}

	// A link's text for Discord: it may hold [...] pairs (not nested), which Discord shows as they
	// are, but no lone [ or ]: those become full-width look-alikes. (A backslash escape isn't
	// undone in a link's text; Discord would show it.)
	public static function link_label($label)
	{
		$parts = preg_split('/(\[[^\[\]]*\])/u', (string)$label, -1, PREG_SPLIT_DELIM_CAPTURE);
		foreach ($parts as $i => $part) {
			if ($i % 2 == 0) {
				$parts[$i] = str_replace(array('[', ']'), array('［', '］'), $part);
			}
		}
		return implode('', $parts);
	}

	// Absolute http(s) URL for a forum URL (relative ones are made absolute with the site URL),
	// or '' for other schemes.
	public static function absolute_url($url)
	{
		$url = trim(html_entity_decode((string)$url, ENT_QUOTES, 'UTF-8'));
		if ($url === '' || preg_match('/[\s<>"]/', $url)) {
			return '';
		}
		if (preg_match('~^https?://~i', $url)) {
			return $url;
		}
		if (substr($url, 0, 2) == '//') {
			return 'https:' . $url;
		}
		if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $url)) {
			return '';
		}
		if ($url[0] == '/') {
			$parts = parse_url(self::site_url());
			return isset($parts['scheme'], $parts['host']) ? $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $url : '';
		}
		return self::site_url() . preg_replace('~^(\./)+~', '', $url);
	}

	// The forum's address, with a slash at the end: as saved with the forum's settings, not this
	// request's (crons run in any visitor's request, and its Host header may be anything).
	public static function site_url()
	{
		global $_G;
		$url = !empty($_G['setting']['discuzurl']) ? $_G['setting']['discuzurl'] : $_G['siteurl'];
		return rtrim((string)$url, '/') . '/';
	}

	public static function https_url($url)
	{
		$url = self::absolute_url($url);
		return self::is_https($url) ? $url : '';
	}

	private static function is_https($url)
	{
		return (bool)preg_match('~^https://[^\s<>"]+$~i', (string)$url);
	}
}
