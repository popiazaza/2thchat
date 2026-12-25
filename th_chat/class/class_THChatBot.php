<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

/*
 * Chat bots: virtual members that add-ons register (bots()), with no forum account. They post in
 * the general chat and in private chats (THChat::post(array('bot' => key, ...))), can be shown
 * in the online list, and members can talk to them: a private message to a bot, or an @mention
 * of it, reaches the add-on that owns it (bot_message()).
 *
 * Each bot has a member number of its own above every real member's (Discuz's member numbers end
 * at 16,777,215; bots use BASE + their number in th_chat_bot), so private chats, the private-chat
 * list and unread counts work for them like for members. Wherever the chat shows a member, a bot
 * gets its name, picture and colour from here instead of common_member.
 *
 * th_chat_bot  id, bot_key (unique), addon (owner), name, avatar, color, about (shown as its
 *              group), online (1 = always in the online list). Kept when the add-on is removed,
 *              so its old messages keep their name.
 */
class THChatBot
{
	const BASE = 16700000;

	private static $bots = null;

	public static function is_bot($uid)
	{
		return intval($uid) > self::BASE;
	}

	// Every bot: uid => array('uid', 'key', 'addon', 'name', 'avatar', 'color', 'about', 'online').
	// The add-ons' bots() are read once per request, and new or changed bots saved.
	public static function all()
	{
		if (self::$bots !== null) {
			return self::$bots;
		}
		self::$bots = array();
		require_once libfile('class/THChat', 'plugin/th_chat');
		THChatSchema::ensure();
		$saved = array();
		foreach (DB::fetch_all("SELECT * FROM %t", array('th_chat_bot')) as $row) {
			$saved[$row['bot_key']] = $row;
		}
		foreach (THChat::addon_bots() as $key => $info) {
			$data = array(
				'addon' => $info['addon'],
				'name' => $info['name'],
				'avatar' => $info['avatar'],
				'color' => $info['color'],
				'about' => $info['about'],
				'online' => $info['online'] ? 1 : 0,
			);
			if (!isset($saved[$key])) {
				DB::insert('th_chat_bot', $data + array('bot_key' => $key), false, false, true);
				$saved[$key] = DB::fetch_first("SELECT * FROM %t WHERE bot_key=%s", array('th_chat_bot', $key));
			} else {
				$changed = false;
				foreach ($data as $field => $value) {
					$changed = $changed || (string)$saved[$key][$field] !== (string)$value;
				}
				// The first add-on to register a key keeps it.
				if ($changed && $saved[$key]['addon'] === $info['addon']) {
					DB::update('th_chat_bot', $data, DB::field('id', $saved[$key]['id']));
					$saved[$key] = $data + $saved[$key];
				}
			}
		}
		foreach ($saved as $key => $row) {
			if (!$row) {
				continue;
			}
			$uid = self::BASE + intval($row['id']);
			// A bot whose add-on is gone keeps its name for old messages, but isn't online.
			$active = isset(THChat::addons()[$row['addon']]);
			self::$bots[$uid] = array(
				'uid' => $uid,
				'key' => (string)$key,
				'addon' => (string)$row['addon'],
				'name' => (string)$row['name'],
				'avatar' => (string)$row['avatar'],
				'color' => THChatMessage::safe_color($row['color']),
				'about' => (string)$row['about'],
				'online' => $active && $row['online'] ? true : false,
				'active' => $active,
			);
		}
		return self::$bots;
	}

	public static function get($uid)
	{
		if (!self::is_bot($uid)) {
			return null;
		}
		$bots = self::all();
		return isset($bots[intval($uid)]) ? $bots[intval($uid)] : null;
	}

	public static function uid($key)
	{
		foreach (self::all() as $uid => $bot) {
			if ($bot['key'] === (string)$key && $bot['active']) {
				return $uid;
			}
		}
		return 0;
	}

	// The bot named $name (any case), or null.
	public static function by_name($name)
	{
		$lower = mb_strtolower((string)$name, 'UTF-8');
		foreach (self::all() as $bot) {
			if ($bot['active'] && mb_strtolower($bot['name'], 'UTF-8') === $lower) {
				return $bot;
			}
		}
		return null;
	}

	// Its picture, or the forum's "no picture".
	public static function avatar($uid)
	{
		$bot = self::get($uid);
		return $bot && $bot['avatar'] !== '' ? $bot['avatar'] : avatar(0, 'small', 1);
	}

	// A member's picture: a bot's own, or Discuz's.
	public static function avatar_of($uid, $size = 'small')
	{
		return self::is_bot($uid) ? self::avatar($uid) : avatar($uid, $size, 1);
	}

	public static function online()
	{
		$online = array();
		foreach (self::all() as $uid => $bot) {
			if ($bot['online']) {
				$online[$uid] = $bot;
			}
		}
		return $online;
	}

	// Fills in a bot's name and colour in a row from a query that joined common_member: $fields
	// is array(uid field => array(name field, colour field)).
	public static function fill(&$row, $fields)
	{
		foreach ($fields as $uid_field => $names) {
			if (isset($row[$uid_field]) && ($bot = self::get($row[$uid_field]))) {
				$row[$names[0]] = $bot['name'];
				if (isset($names[1])) {
					$row[$names[1]] = $bot['color'];
				}
			}
		}
	}
}
