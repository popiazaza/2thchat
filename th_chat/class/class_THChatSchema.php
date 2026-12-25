<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}
/*
 * Database tables (5.0.0+). Used by install.php, upgrade.php and uninstall.php.
 *
 * th_chat_message  every chat message, newest change last.
 *   seq        change number: set when a row is inserted, edited, deleted or read.
 *              Clients poll for rows with seq > the last one they saw.
 *   to_uid     0 = general room, otherwise the receiver of a private message.
 *   type       message | alert | bot | notice | clear
 *   html       the message as HTML (discuzcode output); raw = what the member typed.
 *   reply_uid  author of the message this one replies to, so they can be notified.
 *   deleted    removed by a moderator; the row is kept until old rows are trimmed.
 *   unread     a private message the receiver hasn't opened yet.
 *   source     '' = posted in the chat, otherwise the add-on that posted it (THChat::post(),
 *              for example 'discord' from th_chat_discord).
 *   forum_only the add-on asked for this message to stay in the forum: bridges (th_chat_discord)
 *              never send it anywhere else (THChat::bridgeable()).
 *   reply_id   the message this one replies to (0 = none). The reply shows the original as it is
 *              now, so its edits show and a deleted original shows as deleted. Before 5.0.0
 *              replies kept a copy of the original in html, inside [quota]...[/quota].
 *   reply_part the part of the original replied to, as plain text ('' = all of it).
 *   as_name, as_avatar  a bot's message for someone else (THChat::post() 'as'): their name and
 *              picture, shown instead of the bot's ('' = the bot's own message).
 * th_chat_user     per-member chat settings (JSON) and chat ban expiry (ban_until).
 * th_chat_seq      one row holding the last change number.
 * th_chat_bot      the add-ons' bots (class_THChatBot.php): a bot's member number is
 *                  THChatBot::BASE + its id.
 * th_chat_online   members with the chat open: when their chat last asked for the online list,
 *                  and whether they are invisible (THChatOnline). The chat's own record, apart
 *                  from Discuz's sessions (which may live in Redis, or be switched off).
 * Add-ons keep their own tables (th_chat_discord's are th_chat_discord and th_chat_discord_state).
 */
class THChatSchema
{
	// Goes up when create_tables() makes a new table, so ensure() makes it on forums where the
	// files were replaced without running the upgrade.
	const VERSION = 4;
	const VERSION_CACHE = 'th_chat_schema';

	// Makes the tables when the files are newer than the database (one cached value per request).
	public static function ensure()
	{
		global $_G;
		static $checked = false;
		if ($checked) {
			return;
		}
		$checked = true;
		loadcache(self::VERSION_CACHE);
		if (isset($_G['cache'][self::VERSION_CACHE]) && intval($_G['cache'][self::VERSION_CACHE]) >= self::VERSION) {
			return;
		}
		self::create_tables();
	}


	public static function create_tables()
	{
		DB::query("CREATE TABLE IF NOT EXISTS " . DB::table('th_chat_message') . " (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`seq` bigint(20) unsigned NOT NULL DEFAULT 0,
		`uid` mediumint(8) unsigned NOT NULL DEFAULT 0,
		`to_uid` mediumint(8) unsigned NOT NULL DEFAULT 0,
		`type` varchar(10) NOT NULL DEFAULT 'message',
		`html` mediumtext NOT NULL,
		`raw` text NULL,
		`reply_uid` mediumint(8) unsigned NOT NULL DEFAULT 0,
		`time` int(10) unsigned NOT NULL DEFAULT 0,
		`edit_time` int(10) unsigned NOT NULL DEFAULT 0,
		`edit_uid` mediumint(8) unsigned NOT NULL DEFAULT 0,
		`deleted` tinyint(1) NOT NULL DEFAULT 0,
		`unread` tinyint(1) NOT NULL DEFAULT 0,
		`ip` varchar(45) NOT NULL DEFAULT '',
		`source` varchar(10) NOT NULL DEFAULT '',
		`forum_only` tinyint(1) NOT NULL DEFAULT 0,
		`reply_id` int(10) unsigned NOT NULL DEFAULT 0,
		`reply_part` varchar(300) NOT NULL DEFAULT '',
		`as_name` varchar(50) NOT NULL DEFAULT '',
		`as_avatar` varchar(255) NOT NULL DEFAULT '',
		PRIMARY KEY (`id`),
		KEY `seq` (`seq`),
		KEY `to_uid_unread` (`to_uid`, `unread`),
		KEY `uid_to_uid` (`uid`, `to_uid`, `id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		DB::query("CREATE TABLE IF NOT EXISTS " . DB::table('th_chat_user') . " (
		`uid` mediumint(8) unsigned NOT NULL,
		`settings` text NULL,
		`ban_until` int(10) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY (`uid`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		DB::query("CREATE TABLE IF NOT EXISTS " . DB::table('th_chat_seq') . " (
		`id` tinyint(3) unsigned NOT NULL,
		`seq` bigint(20) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		DB::query("CREATE TABLE IF NOT EXISTS " . DB::table('th_chat_bot') . " (
		`id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
		`bot_key` varchar(30) NOT NULL,
		`addon` varchar(40) NOT NULL DEFAULT '',
		`name` varchar(50) NOT NULL DEFAULT '',
		`avatar` varchar(255) NOT NULL DEFAULT '',
		`color` varchar(20) NOT NULL DEFAULT '',
		`about` varchar(100) NOT NULL DEFAULT '',
		`online` tinyint(1) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY (`id`),
		UNIQUE KEY `bot_key` (`bot_key`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		DB::query("CREATE TABLE IF NOT EXISTS " . DB::table('th_chat_online') . " (
		`uid` mediumint(8) unsigned NOT NULL,
		`invisible` tinyint(1) unsigned NOT NULL DEFAULT 0,
		`lastactivity` int(10) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY (`uid`),
		KEY `lastactivity` (`lastactivity`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		self::upgrade_dev_tables();
		$max_seq = intval(DB::result_first("SELECT MAX(seq) FROM %t", array('th_chat_message')));
		DB::query("INSERT INTO %t (id, seq) VALUES (1, %d) ON DUPLICATE KEY UPDATE seq=GREATEST(seq, VALUES(seq))", array('th_chat_seq', $max_seq));
		savecache(self::VERSION_CACHE, self::VERSION);
	}

	// Columns renamed during 5.0.0 development: table => array(old name => new definition).
	private static $renamed_columns = array(
		'th_chat_message' => array(
			'touid' => "`to_uid` mediumint(8) unsigned NOT NULL DEFAULT 0",
			'quote_uid' => "`reply_uid` mediumint(8) unsigned NOT NULL DEFAULT 0",
			'text' => "`html` mediumtext NOT NULL",
		),
		'th_chat_user' => array(
			'setting' => "`settings` text NULL",
			'ban' => "`ban_until` int(10) unsigned NOT NULL DEFAULT 0",
		),
	);

	// Keys renamed with those columns: table => array(old key => new key definition).
	private static $renamed_keys = array(
		'th_chat_message' => array(
			'touid_unread' => "KEY `to_uid_unread` (`to_uid`, `unread`)",
			'uid_touid' => "KEY `uid_to_uid` (`uid`, `to_uid`, `id`)",
		),
	);

	// Brings tables made by 5.0.0 development installs (and by migrate_from_3()) up to the
	// definitions above. Each change is only made when the old column or key is still there,
	// so this is safe to run on every upgrade.
	private static function upgrade_dev_tables()
	{
		$columns = self::table_columns('th_chat_message');
		if (empty($columns['source'])) {
			DB::query("ALTER TABLE " . DB::table('th_chat_message') . " ADD `source` varchar(10) NOT NULL DEFAULT '' AFTER `ip`");
		}
		if (empty($columns['forum_only'])) {
			DB::query("ALTER TABLE " . DB::table('th_chat_message') . " ADD `forum_only` tinyint(1) NOT NULL DEFAULT 0 AFTER `source`");
		}
		if (empty($columns['reply_id'])) {
			DB::query("ALTER TABLE " . DB::table('th_chat_message') . " ADD `reply_id` int(10) unsigned NOT NULL DEFAULT 0 AFTER `forum_only`, ADD `reply_part` varchar(300) NOT NULL DEFAULT '' AFTER `reply_id`");
		}
		if (empty($columns['as_name'])) {
			DB::query("ALTER TABLE " . DB::table('th_chat_message') . " ADD `as_name` varchar(50) NOT NULL DEFAULT '' AFTER `reply_part`, ADD `as_avatar` varchar(255) NOT NULL DEFAULT '' AFTER `as_name`");
		}
		foreach (self::$renamed_columns as $table => $renames) {
			$columns = self::table_columns($table);
			$changes = array();
			foreach ($renames as $old => $definition) {
				if (!empty($columns[$old])) {
					$changes[] = "CHANGE `$old` $definition";
				}
			}
			if ($changes) {
				DB::query("ALTER TABLE " . DB::table($table) . " " . implode(', ', $changes));
			}
		}
		foreach (self::$renamed_keys as $table => $renames) {
			$keys = self::table_keys($table);
			$changes = array();
			foreach ($renames as $old => $definition) {
				if (!empty($keys[$old])) {
					$changes[] = "DROP KEY `$old`";
					$changes[] = "ADD $definition";
				}
			}
			if ($changes) {
				DB::query("ALTER TABLE " . DB::table($table) . " " . implode(', ', $changes));
			}
		}
	}

	// Every table this plugin owns (uninstall.php drops them; newz_* are the 3.x names).
	public static function tables()
	{
		return array('th_chat_message', 'th_chat_user', 'th_chat_seq', 'th_chat_online', 'th_chat_bot', 'newz_data', 'newz_nick');
	}

	public static function table_exists($table)
	{
		return (bool)DB::fetch_first("SHOW TABLES LIKE %s", array(DB::table($table)));
	}

	public static function table_keys($table)
	{
		$keys = array();
		$query = DB::query("SHOW INDEX FROM " . DB::table($table));
		while ($row = DB::fetch($query)) {
			$keys[$row['Key_name']] = true;
		}
		return $keys;
	}

	public static function table_columns($table)
	{
		$columns = array();
		$query = DB::query("SHOW COLUMNS FROM " . DB::table($table));
		while ($row = DB::fetch($query)) {
			$columns[$row['Field']] = true;
		}
		return $columns;
	}

	// Moves 3.x tables (newz_data, newz_nick) to the 5.0.0 tables, keeping message ids.
	// The 3.x columns touid, text, setting and ban get their 5.0.0 names in create_tables().
	public static function migrate_from_3()
	{
		if (self::table_exists('newz_data') && !self::table_exists('th_chat_message')) {
			// 3.x escaped messages twice, storing \' and \" (visible backslashes, broken @mention links).
			DB::query("UPDATE %t SET `text`=REPLACE(REPLACE(`text`, %s, %s), %s, %s) WHERE `text` LIKE %s", array('newz_data', "\\'", "'", '\\"', '"', '%\\\\%'));
			// 3.x saved @mentions and quotes with links to the old profile window (profile.inc.php).
			DB::query("UPDATE %t SET `text`=REPLACE(`text`, %s, %s) WHERE `text` LIKE %s", array('newz_data', 'plugin.php?id=th_chat:profile&uid=', 'plugin.php?id=th_chat:window&view=profile&uid=', '%th_chat:profile&uid=%'));
			// Edit, delete and notice marker rows are replaced by the change number.
			DB::query("DELETE FROM %t WHERE `ip` IN ('edit','delete','notice')", array('newz_data'));
			DB::query("ALTER TABLE " . DB::table('newz_data') . " RENAME TO " . DB::table('th_chat_message'));
			$columns = self::table_columns('th_chat_message');
			$column_changes = array();
			if (empty($columns['seq'])) $column_changes[] = "ADD `seq` bigint(20) unsigned NOT NULL DEFAULT 0 AFTER `id`";
			if (empty($columns['type'])) $column_changes[] = "ADD `type` varchar(10) NOT NULL DEFAULT 'message' AFTER `touid`";
			if (empty($columns['raw'])) $column_changes[] = "ADD `raw` text NULL AFTER `text`";
			if (empty($columns['reply_uid'])) $column_changes[] = "ADD `reply_uid` mediumint(8) unsigned NOT NULL DEFAULT 0 AFTER `raw`";
			if (empty($columns['edit_time'])) $column_changes[] = "ADD `edit_time` int(10) unsigned NOT NULL DEFAULT 0 AFTER `time`";
			if (empty($columns['edit_uid'])) $column_changes[] = "ADD `edit_uid` mediumint(8) unsigned NOT NULL DEFAULT 0 AFTER `edit_time`";
			if (empty($columns['deleted'])) $column_changes[] = "ADD `deleted` tinyint(1) NOT NULL DEFAULT 0 AFTER `edit_uid`";
			$column_changes[] = "MODIFY `id` int(10) unsigned NOT NULL AUTO_INCREMENT";
			$column_changes[] = "MODIFY `touid` mediumint(8) unsigned NOT NULL DEFAULT 0";
			$column_changes[] = "MODIFY `unread` tinyint(1) NOT NULL DEFAULT 0";
			$column_changes[] = "MODIFY `ip` varchar(45) NOT NULL DEFAULT ''";
			DB::query("ALTER TABLE " . DB::table('th_chat_message') . " " . implode(', ', $column_changes));
			DB::query("UPDATE %t SET `type`='clear', `ip`='' WHERE `ip`='clear'", array('th_chat_message'));
			if (!empty($columns['icon'])) {
				DB::query("UPDATE %t SET `type`=`icon` WHERE `icon` IN ('alert','bot') AND `type`='message'", array('th_chat_message'));
				DB::query("ALTER TABLE " . DB::table('th_chat_message') . " DROP `icon`");
			}
			DB::query("UPDATE %t SET `seq`=`id`", array('th_chat_message'));
			$keys = self::table_keys('th_chat_message');
			$key_changes = array();
			foreach (array('touid_unread', 'uid_touid', 'to_uid_unread', 'uid_to_uid') as $key) {
				if (!empty($keys[$key])) {
					$key_changes[] = "DROP KEY `$key`";
				}
			}
			$key_changes[] = "ADD KEY `seq` (`seq`)";
			$key_changes[] = "ADD KEY `to_uid_unread` (`touid`, `unread`)";
			$key_changes[] = "ADD KEY `uid_to_uid` (`uid`, `touid`, `id`)";
			DB::query("ALTER TABLE " . DB::table('th_chat_message') . " " . implode(', ', $key_changes));
		}
		if (self::table_exists('newz_nick') && !self::table_exists('th_chat_user')) {
			DB::query("ALTER TABLE " . DB::table('newz_nick') . " RENAME TO " . DB::table('th_chat_user'));
			DB::query("ALTER TABLE " . DB::table('th_chat_user') . " MODIFY `setting` text NULL");
		}
		self::create_tables();
	}

	// ---- message HTML saved by older versions ----

	// Classes in saved message HTML (old => new). Older versions wrote mentions, quotes, emoji
	// and edit marks with nz* classes; 1.x/2.x wrote mentions as <a class="nzca">.
	private static $renamed_classes = array(
		'nzuserat' => 'thchat-mention',
		'nzuserat2' => 'thchat-username',
		'nzca' => 'thchat-mention',
		'nzblockquote' => 'thchat-quote',
		'nzemojit' => 'thchat-emoji',
		'nztag' => 'thchat-tag',
		'nztag3' => 'thchat-edited',
		'nzdiscordname' => 'thchat-discord-name',
	);

	const HTML_BATCH_SIZE = 2000;

	// Rewrites message HTML saved by older versions to the current markup: the classes above,
	// nzat_<uid> -> thchat-user-<uid>, and inline handlers to the data attributes th_chat.js
	// handles (onclick="nzAt('name')" -> data-name, the profile window -> data-act="profile",
	// nzTouid(uid) -> data-act="private"). Works through the table in id ranges, only reads rows
	// that still have old markup, and changes nothing the second time, so it is safe to run on
	// every upgrade. Returns the number of rows changed.
	public static function migrate_message_html()
	{
		$max_id = intval(DB::result_first("SELECT MAX(id) FROM %t", array('th_chat_message')));
		$changed = 0;
		for ($from = 0; $from < $max_id; $from += self::HTML_BATCH_SIZE) {
			// Old class names and ids start right after a quote or a space; nzAt(/nzTouid( are the handlers.
			$rows = DB::fetch_all("SELECT id, html FROM %t WHERE id>%d AND id<=%d AND (html LIKE %s OR html LIKE %s OR html LIKE %s)", array('th_chat_message', $from, $from + self::HTML_BATCH_SIZE, '%"nz%', '% nz%', '%nzAt(%'));
			foreach ($rows as $row) {
				$html = self::current_markup($row['html']);
				if ($html !== $row['html']) {
					DB::update('th_chat_message', array('html' => $html), DB::field('id', $row['id']));
					$changed++;
				}
			}
		}
		return $changed;
	}

	// One message's HTML with the old markup replaced (see migrate_message_html()).
	public static function current_markup($html)
	{
		// 3.x mentions and quote authors: onclick="nzAt('name');" (escaped quotes in rows 3.x
		// saved twice-escaped).
		$html = preg_replace('/\son[cC]lick="nzAt\(\\\\?\'(.*?)\\\\?\'\);?"/', ' data-name="$1"', $html);
		// Links to the profile window, with the 3.x (profile.inc.php) or the current URL.
		$html = preg_replace('/\son[cC]lick="showWindow\(\\\\?\'th_chat_profile\\\\?\',\s*\\\\?\'plugin\.php\?id=th_chat:(?:window&(?:amp;)?view=profile|profile)&(?:amp;)?uid=(\d+)\\\\?\'\);?(?:return false;)?"/', ' data-act="profile" data-uid="$1"', $html);
		$html = preg_replace('/\son[cC]lick="nzTouid\((\d+)\);?"/', ' data-act="private" data-uid="$1"', $html);
		// Ids of older versions' chat rows, in case one was saved; they would clash with the chat's own.
		$html = preg_replace('/\sid="nz[^"]*"/', '', $html);
		return preg_replace_callback('/\sclass="([^"]*)"/', function ($match) {
			$classes = array();
			foreach (preg_split('/\s+/', trim($match[1])) as $class) {
				if (isset(self::$renamed_classes[$class])) {
					$class = self::$renamed_classes[$class];
				} elseif (preg_match('/^nzat_(\d+)$/', $class, $uid)) {
					$class = 'thchat-user-' . $uid[1];
				}
				$classes[] = $class;
			}
			return ' class="' . implode(' ', $classes) . '"';
		}, $html);
	}

	// ---- settings renamed in 5.0.0 ----

	// Old plugin setting variable => new one.
	public static $renamed_settings = array(
		'chat_init' => 'initial_messages',
		'chat_log' => 'keep_messages',
		'chat_bg' => 'background_image',
		'chat_delay' => 'flood_delay',
		'guest_show' => 'guest_message',
		'chat_strlen' => 'max_length',
		'usehtml' => 'allow_html',
		'useemo' => 'allow_smilies',
		'usedzc' => 'allow_bbcode',
		'usemore' => 'allow_custom_bbcode',
		'useimg' => 'allow_images',
		'mediacode' => 'allow_media',
		'autourl' => 'auto_link_urls',
		'editmsg' => 'message_editing',
		'new_post' => 'thread_notice_new',
		'edit_post' => 'thread_notice_edit',
		'category_post' => 'thread_notice_forums',
		'show_category' => 'thread_notice_forum_name',
	);

	const RENAMED_SETTINGS_CACHE = 'th_chat_renamed_settings';

	// Settings that moved to the th_chat_threadnotice plugin in 5.0.0: th_chat name => its name.
	// Their values wait in common_syscache until that plugin is installed (its install.php).
	private static $moved_settings = array(
		'thread_notice_new' => 'new_thread',
		'thread_notice_edit' => 'edited_thread',
		'thread_notice_forums' => 'forums',
		'thread_notice_forum_name' => 'forum_name',
	);

	const MOVED_SETTINGS_CACHE = 'th_chat_threadnotice_settings';

	// Settings that are new in 5.0.0 but follow from older ones (restore_renamed_settings() sets them).
	private static $derived_settings = array('show_to_guests', 'background_fit', 'allow_custom_bbcode', 'flood_delay');

	// Called by upgrade_check.php, which Discuz runs before it imports the new settings list and
	// deletes the settings whose names are gone. Keeps their values (under the new names) in
	// common_syscache for restore_renamed_settings(), and the thread notice settings for the
	// th_chat_threadnotice plugin.
	public static function save_renamed_settings($pluginid)
	{
		$values = $moved = $current = array();
		foreach (DB::fetch_all("SELECT variable, value FROM %t WHERE pluginid=%d", array('common_pluginvar', $pluginid)) as $row) {
			$current[$row['variable']] = $row['value'];
			$name = isset(self::$renamed_settings[$row['variable']]) ? self::$renamed_settings[$row['variable']] : $row['variable'];
			if (isset(self::$moved_settings[$name])) {
				$moved[self::$moved_settings[$name]] = $row['value'];
			} elseif (isset(self::$renamed_settings[$row['variable']])) {
				$values[$name] = $row['value'];
			}
		}
		// Before show_to_guests, a message for guests (guest_show, then guest_message) hid the chat from them.
		$guest_message = isset($values['guest_message']) ? $values['guest_message'] : (isset($current['guest_message']) ? $current['guest_message'] : '');
		if (!isset($current['show_to_guests']) && trim((string)$guest_message) !== '') {
			$values['show_to_guests'] = '0';
		}
		// The settings review of 5.0.0:
		// - the notice is kept with its editor's copy (THChatAPI::NOTICE_CACHE), not as a setting;
		$notice = isset($current['notice']) ? $current['notice'] : (isset($current['welcometext']) ? $current['welcometext'] : null);
		if ($notice !== null) {
			loadcache('th_chat_notice_raw');
			$saved = getglobal('cache/th_chat_notice_raw');
			if (!is_array($saved) || !isset($saved['html']) || $saved['html'] !== (string)$notice) {
				savecache('th_chat_notice_raw', array('html' => (string)$notice, 'raw' => (string)$notice));
			}
		}
		// - one background choice: tile when it repeated both ways, else fill;
		$repeat = isset($current['background_repeat']) ? $current['background_repeat'] : (isset($current['chat_bgrepeat']) ? $current['chat_bgrepeat'] : null);
		if ($repeat !== null) {
			$values['background_fit'] = $repeat == 4 ? 'tile' : 'cover';
		}
		// - extra and custom Discuz! Code are one setting: off when extra codes were off;
		$extra = isset($current['allow_extra_bbcode']) ? $current['allow_extra_bbcode'] : (isset($current['useunshowdzc']) ? $current['useunshowdzc'] : null);
		if ($extra !== null && !$extra) {
			$values['allow_custom_bbcode'] = '0';
		}
		// - the message delay is in seconds (it was milliseconds).
		$delay = isset($values['flood_delay']) ? $values['flood_delay'] : (isset($current['flood_delay']) ? $current['flood_delay'] : null);
		if ($delay !== null && intval($delay) >= 50) {
			$values['flood_delay'] = (string)(int)ceil(intval($delay) / 1000);
		}
		if ($values) {
			C::t('common_syscache')->insert_syscache(self::RENAMED_SETTINGS_CACHE, $values);
		}
		if ($moved) {
			C::t('common_syscache')->insert_syscache(self::MOVED_SETTINGS_CACHE, $moved);
		}
	}

	// Called by upgrade.php once the new settings exist. Returns true when values were restored.
	public static function restore_renamed_settings($pluginid)
	{
		$values = C::t('common_syscache')->fetch_syscache(self::RENAMED_SETTINGS_CACHE);
		if (!is_array($values) || !$values) {
			return false;
		}
		foreach ($values as $variable => $value) {
			if (in_array($variable, self::$renamed_settings, true) || in_array($variable, self::$derived_settings, true)) {
				C::t('common_pluginvar')->update_by_variable($pluginid, $variable, array('value' => $value));
			}
		}
		C::t('common_syscache')->delete_syscache(self::RENAMED_SETTINGS_CACHE);
		return true;
	}

	// ---- files of older versions ----

	// Files that older versions shipped and this version doesn't, by folder (relative to the
	// plugin folder). Forums upgrade by uploading the new folder over the old one, so without
	// this the old endpoints, old jQuery copies and player.swf would stay reachable.
	// Built from the files of every released version (master) and of 4.0.0-wip. Exact paths
	// only: img_up/ (uploaded images) and anything else in the folder are never touched.
	private static $obsolete = array(
		'' => '.htaccess admin_discord.inc.php bulletproof.php chat.class.php command.inc.php credit.inc.php delete.inc.php'
			. ' discord.inc.php discuz_plugin_th_chat.xml functions.php functions.php.bak geoiploc.php'
			. ' img.inc.php include.php jba.js jquery.1.6.4.min.js name.inc.php new.inc.php newinit.inc.php'
			. ' online.php popup.inc.php post.inc.php profile.inc.php setting.inc.php'
			// 5.0.0 development builds: the member and settings windows, now menus in the chat.
			. ' window.inc.php',
		'addons' => 'block_thchat.php',
		// 5.0.0 development builds had the Discord bridge here; it is the th_chat_discord plugin now.
		'class' => 'class_EmojiPattern.php class_THChatDiscord.php',
		'cron' => 'cron_th_chat_discord.php',
		'images' => '1.mp3 2.mp3 3.mp3 4.mp3 addbuddy.gif addfriend.png alert.png av.gif avatar.png b.gif bg.png'
			. ' bot.png cancel.png cancel_h.png cd.gif chat.svg clear.png color.gif edit.gif emo.gif emoji.png'
			. ' error.gif error3.gif frame_on.gif frame_on3.gif fullscreen.png home.gif i.gif img.gif img.png'
			. ' link.gif loader.gif loading.svg mac-4.png message.png msn.mp3 name.png not_found.jpg player.swf'
			. ' pm.png pmto.gif pre.gif private.png private_dark.png reload.png settings.png settings.svg u.gif'
			. ' userinfo.gif useroff.gif useron.gif useron_2.gif zoomin.gif',
		'images/device' => 'Thumbs.db benq-siemens.png blackberry.png dell.png google-nexusone.png htc.png ipad.png'
			. ' iphone.png lg.png motorola.png nintendo.png nintendods.png nintendodsi.png nintendowii.png'
			. ' nokia.png olpc.png palm.png playstation.png samsung.png sonyericsson.png',
		'images/flag' => '00.png ad.png ae.png af.png ag.png ai.png al.png am.png an.png ao.png ar.png as.png at.png'
			. ' au.png aw.png ax.png az.png ba.png bb.png bd.png be.png bf.png bg.png bh.png bi.png bj.png'
			. ' bm.png bn.png bo.png br.png bs.png bt.png bv.png bw.png by.png bz.png ca.png catalonia.png'
			. ' cc.png cd.png cf.png cg.png ch.png ci.png ck.png cl.png cm.png cn.png co.png cr.png cs.png'
			. ' cu.png cv.png cx.png cy.png cz.png de.png dj.png dk.png dm.png do.png dz.png ec.png ee.png'
			. ' eg.png eh.png england.png er.png es.png et.png europeanunion.png fam.png fi.png fj.png fk.png'
			. ' fm.png fo.png fr.png ga.png gb.png gd.png ge.png gf.png gh.png gi.png gl.png gm.png gn.png'
			. ' gp.png gq.png gr.png gs.png gt.png gu.png gw.png gy.png hk.png hm.png hn.png hr.png ht.png'
			. ' hu.png id.png ie.png il.png in.png io.png iq.png ir.png is.png it.png jm.png jo.png jp.png'
			. ' ke.png kg.png kh.png ki.png km.png kn.png kp.png kr.png kw.png ky.png kz.png la.png lb.png'
			. ' lc.png li.png lk.png lr.png ls.png lt.png lu.png lv.png ly.png ma.png mc.png md.png me.png'
			. ' mg.png mh.png mk.png ml.png mm.png mn.png mo.png mp.png mq.png mr.png ms.png mt.png mu.png'
			. ' mv.png mw.png mx.png my.png mz.png na.png nc.png ne.png nf.png ng.png ni.png nl.png no.png'
			. ' np.png nr.png nu.png nz.png om.png pa.png pe.png pf.png pg.png ph.png pk.png pl.png pm.png'
			. ' pn.png pr.png ps.png pt.png pw.png py.png qa.png re.png ro.png rs.png ru.png rw.png sa.png'
			. ' sb.png sc.png scotland.png sd.png se.png sg.png sh.png si.png sj.png sk.png sl.png sm.png sn.png'
			. ' so.png sr.png st.png sv.png sy.png sz.png tc.png td.png tf.png tg.png th.png tj.png tk.png'
			. ' tl.png tm.png tn.png to.png tr.png tt.png tv.png tw.png tz.png ua.png ug.png um.png us.png'
			. ' uy.png uz.png va.png vc.png ve.png vg.png vi.png vn.png vu.png wales.png wf.png ws.png ye.png'
			. ' yt.png za.png zm.png zw.png',
		'images/net' => '360se.png Thumbs.db abolimba.png abrowse.png acoobrowser.png amaya.png amiga-aweb.png'
			. ' amigavoyager.png aol.png arora.png avantbrowser.png beonex.png blackberry.png blackbird.png'
			. ' blazer.png bolt.png browsex.png browzar.png bunjalloo.png camino.png caymanbrowser.png'
			. ' chrome.png chromeplus.png chromium.png cometbird.png comodo-dragon.png conkeror.png'
			. ' crazybrowser.png cruz.png cyberdog.png deepnetexplorer.png demeter.png deskbrowse.png dillo.png'
			. ' doczilla.png dooble.png doris.png edbrowse.png elementbrowser.png elinks.png enigmabrowser.png'
			. ' epicbrowser.png epiphany.png espialtvbrowser.png fennec.png firebird.png firefox.png'
			. ' firefoxdevpre.png flock.png fluid.png galaxy.png galeon.png globalmojo.png gobrowser.png'
			. ' google.png gosurf.png greenbrowser.png hana.png hotjava.png hv3.png hydrabrowser.png'
			. ' ibmwebexplorer.png ibrowse.png icab.png iceape.png icebrowser.png icecat.png iceweasel.png'
			. ' internetsurfboard.png irider.png iris.png iron.png kapiko.png kazehakase.png kirix-strata.png'
			. ' kkman.png kmail.png kmeleon.png kninja.png konqueror.png lbrowser.png links.png lobo.png'
			. ' lolifox.png lunascape.png lynx.png madfox.png maemo.png maxthon-2.png maxthon-3.png'
			. ' maxthon-4.png maxthon.png mib.png microb.png midori.png minefield.png minimo.png mosaic.png'
			. ' mozilla.png msie-mobile.png msie.png msie1.png msie10.png msie2.png msie3.png msie4.png'
			. ' msie6.png msie7.png msie9.png multi-browserxp.png my-internet-browser.png myie2.png netbox.png'
			. ' netcaptor.png netfront.png netnewswire.png netpositive.png netscape.png netsurf.png novarra.png'
			. ' null.png obigo.png offbyone.png omniweb.png openwave.png opera-1.png opera-2.png orca.png'
			. ' oregano.png owb.png palemoon.png palmpre.png phaseout.png phoenix.png pogo.png polaris.png'
			. ' prism.png qtwebinternetbrowser.png rekonq.png rockmelt.png s60.png saayaa.png safari.png'
			. ' samsung.png seamonkey.png semcbrowser.png shiira.png sitekiosk.png skipstone.png skyfire.png'
			. ' sleipnir.png slimbrowser.png sogou.png songbird.png srwareiron.png stainless.png sunrise.png'
			. ' surf.png swiftfox.png swiftweasel.png tear.png teashark.png terminal.png theworld.png'
			. ' thunderbird.png tjusig.png tt-explorer.png ubrowser.png ucbrowser.png ucweb.png ultrabrowser.png'
			. ' uzardweb.png uzbl.png w3m.png weltweitimnetzbrowser.png wkiosk.png worldwideweb.png wyzo.png'
			. ' x-smiles.png',
		'images/os' => 'Thumbs.db amigaos.png android.png archlinux.png beos.png blackberry.png centos.png chromeos.png'
			. ' debian.png dragonflybsd.png edubuntu-1.png edubuntu-2.png fedora.png foresight.png freebsd.png'
			. ' gentoo.png gnu.png htc.png ipad.png iphone.png irix.png java.png kanotix.png knoppix.png'
			. ' kubuntu-1.png kubuntu-2.png lg.png lindowsos.png linux.png linuxmint.png lubuntu-1.png'
			. ' lubuntu-2.png mac-1.png mac-2.png mac-3.png mac-4.png macintosh.png mandriva.png morphos.png'
			. ' motorola.png netbsd.png nintendodsi.png nintendowii.png nokia.png null.png olpc.png openbsd.png'
			. ' oracle.png palm.png pclinuxos.png playstation.png sabayon.png samsung.png slackware.png'
			. ' solaris.png sonyericsson.png suse.png symbian.png ubuntu-1.png ubuntu-2.png ubuntu.png unix.png'
			. ' vectorlinux.png venenux.png win-1.png win-10.png win-2.png win-3.png win-4.png win-5.png'
			. ' win-mobile.png win-p1.png win-phone.png windows.png windows_phone.png xandros.png xubuntu-1.png'
			. ' xubuntu-2.png zenwalk.png',
		'images/os/[Originals]' => 'win-p1.png',
		'js' => 'emoji-button-2.12.1.min.js emoji-mart-5.5.2.js emoji-mart-5.6.0.js jba.js jquery-1.6.4.min.js'
			. ' jquery-3.3.1.min.js jquery-3.4.1.min.js jquery-3.5.1.min.js jquery-3.6.0.min.js'
			. ' jquery-3.6.3.min.js jquery-3.7.0.min.js jquery-3.7.1.min.js jquery-4.0.0.min.js'
			. ' jquery.fileupload-image.js jquery.fileupload.js jquery.iframe-transport.js jquery.timeago.js'
			. ' picmo-popup.js picmo.js th_chat.js th_chat.min.js',
		'js/vendor' => 'jquery.ui.widget.js',
		// profile.htm, settings.htm: the member menu and the settings are in the chat now, not windows.
		'template' => 'big.htm common.css discuz.htm popup.htm profile.htm settings.htm th_chat.css th_chat.min.css window.htm',
		'template/touch' => 'profile.htm settings.htm',
		// 5.0.0 development builds kept the sound with the pictures; it is in static/sounds/ now.
		'static/images' => 'msn.mp3 quote.svg',
	);

	// Folders of older versions, removed once they are empty (deepest first).
	private static $obsolete_dirs = array('images/os/[Originals]', 'images/os', 'images/net', 'images/flag', 'images/device', 'images', 'js/vendor', 'js', 'addons', 'cron');

	// Deletes the files of older versions that are still in the plugin folder, then their folders
	// if empty. Failures are ignored. Returns the deleted paths.
	public static function remove_obsolete_files()
	{
		$root = dirname(__DIR__) . '/';
		$removed = array();
		foreach (self::$obsolete as $dir => $files) {
			foreach (explode(' ', $files) as $file) {
				$path = ($dir === '' ? '' : $dir . '/') . $file;
				if (!is_file($root . $path)) {
					continue;
				}
				if (substr($file, -4) == '.php' && function_exists('opcache_invalidate')) {
					@opcache_invalidate($root . $path, true);
				}
				if (@unlink($root . $path)) {
					$removed[] = $path;
				}
			}
		}
		foreach (self::$obsolete_dirs as $dir) {
			if (is_dir($root . $dir)) {
				@rmdir($root . $dir);
			}
		}
		return $removed;
	}
}
