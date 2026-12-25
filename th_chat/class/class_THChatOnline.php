<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}
require_once libfile('class/THChatMessage', 'plugin/th_chat');
require_once libfile('class/THChat', 'plugin/th_chat');
require_once libfile('class/THChatSchema', 'plugin/th_chat');

// The online list, or a member's private-chat list, as data for th_chat.js.
//
// Who has the chat open is the chat's own record (th_chat_online), written when a member's chat
// asks for the list (every 15 seconds while it is open). Discuz's sessions aren't used: they may
// be in Redis or switched off, and writing "on the chat page" into them hid where members really
// were from the forum's own online list.
class THChatOnline
{
	// A member's row is rewritten at most this often (seconds).
	const TOUCH_EVERY = 30;

	// $list: 0 = members on the chat page, 1 = $uid's private chats.
	public static function get_list($config, $uid, $list)
	{
		global $_G;
		THChatSchema::ensure();
		self::touch($uid);
		$timeout = self::TIMEOUT;

		$online = array(
			'mode' => $list ? 'private' : 'members',
			'items' => array(),
			'total' => 0,
			'alerts' => array(
				'notice' => !empty($_G['member']['newprompt']),
				'pm' => !empty($_G['member']['newpm']),
			),
		);

		if ($list) {
			if ($uid) {
				$query = DB::query("SELECT n.uid,n.to_uid,MAX(n.id) AS last_id,MAX(n.time) AS last_time,SUM(n.unread) AS unread_count,m.username AS name,mt.username AS to_name,g.color,gt.color AS to_color
			FROM %t n
			LEFT JOIN %t m ON n.uid=m.uid
			LEFT JOIN %t mt ON n.to_uid=mt.uid
			LEFT JOIN %t g ON m.groupid=g.groupid
			LEFT JOIN %t gt ON mt.groupid=gt.groupid
			WHERE (n.to_uid=%d OR (n.uid=%d AND n.to_uid>0)) AND n.deleted=0 AND n.type<>'clear'
			GROUP BY n.uid,n.to_uid
			ORDER BY last_id DESC LIMIT %d", array('th_chat_message', 'common_member', 'common_member', 'common_usergroup', 'common_usergroup', $uid, $uid, max(1, intval($config['initial_messages']))));
				// One row per direction; merged into one entry per chat partner.
				$chats = array();
				while ($row = DB::fetch($query)) {
					THChatBot::fill($row, array('uid' => array('name', 'color'), 'to_uid' => array('to_name', 'to_color')));
					$sent_by_me = $row['uid'] == $uid;
					$partner_uid = intval($sent_by_me ? $row['to_uid'] : $row['uid']);
					if (!isset($chats[$partner_uid])) {
						$chats[$partner_uid] = array(
							'uid' => $partner_uid,
							'name' => (string)($sent_by_me ? $row['to_name'] : $row['name']),
							'color' => THChatMessage::safe_color($sent_by_me ? $row['to_color'] : $row['color']),
							'avatar' => THChatBot::avatar_of($partner_uid),
							'time' => intval($row['last_time']),
							'unread' => 0,
						);
					}
					if (!$sent_by_me) {
						$chats[$partner_uid]['unread'] += intval($row['unread_count']);
					}
				}
				$online['items'] = array_values($chats);
			} else {
				$online['guest'] = true;
			}
			$online['total'] = self::count_online($config);
		} else {
			$members = array();
			$query = DB::query("SELECT s.uid,s.username,s.groupid,g.grouptitle,g.color,n.ban_until FROM %t o INNER JOIN %t s ON s.uid=o.uid LEFT JOIN %t g ON s.groupid=g.groupid LEFT JOIN %t n ON s.uid=n.uid WHERE o.invisible=0 AND o.lastactivity>%d", array('th_chat_online', 'common_member', 'common_usergroup', 'th_chat_user', TIMESTAMP - $timeout));
			while ($row = DB::fetch($query)) {
				$members[$row['uid']] = $row;
			}
			foreach (THChatBot::online() as $bot_uid => $bot) {
				$members[$bot_uid] = array('uid' => $bot_uid, 'username' => $bot['name'], 'groupid' => 0, 'grouptitle' => $bot['about'], 'color' => $bot['color'], 'ban_until' => 0, 'bot' => true);
			}
			// Members online elsewhere, through an add-on (Discord): listed with its icon, unless
			// they are on the chat page too.
			$elsewhere = array_diff_key(THChat::online_members(), $members);
			if ($elsewhere) {
				$query = DB::query("SELECT s.uid,s.username,s.groupid,g.grouptitle,g.color,n.ban_until FROM %t s LEFT JOIN %t g ON s.groupid=g.groupid LEFT JOIN %t n ON s.uid=n.uid WHERE s.uid IN (%n)", array('common_member', 'common_usergroup', 'th_chat_user', array_keys($elsewhere)));
				$sources = THChat::sources();
				while ($row = DB::fetch($query)) {
					$info = $elsewhere[$row['uid']];
					$source = isset($sources[$info['source']]) ? $sources[$info['source']] : array('label' => $info['source'], 'color' => '', 'icon' => '');
					$row['via'] = array('label' => $source['label'], 'color' => $source['color'], 'icon' => $source['icon'], 'status' => $info['status']);
					$members[$row['uid']] = $row;
				}
			}
			// array(rank, lower-case name, item) for sorting.
			$entries = array();
			foreach ($members as $row) {
				// Staff first, then member groups, then restricted groups.
				$rank = intval($row['groupid']);
				if (!empty($row['bot'])) {
					$rank = 50;
				} elseif ($rank > 9) {
					$rank = 100 - $rank;
				} elseif (in_array($rank, array(4, 5, 6, 9))) {
					$rank = 100;
				} elseif ($rank == 7) {
					$rank = 99;
				} elseif ($rank == 8) {
					$rank = 98;
				}
				$item = array(
					'uid' => intval($row['uid']),
					'name' => (string)$row['username'],
					'color' => THChatMessage::safe_color($row['color']),
					'avatar' => THChatBot::avatar_of($row['uid']),
					// The list's heading above this member: their group (bots: "Bots").
					'group' => !empty($row['bot']) ? lang('plugin/th_chat', 'online_bots') : trim(strip_tags((string)$row['grouptitle'])),
					'banned' => $row['ban_until'] > TIMESTAMP,
				);
				if (!empty($row['bot'])) {
					// What the bot does, under its name.
					$item['about'] = trim(strip_tags((string)$row['grouptitle']));
				}
				if (isset($row['via'])) {
					$item['via'] = $row['via'];
				}
				// Each group together, under one heading (restricted groups share a rank).
				$entries[] = array($rank, empty($row['bot']) ? intval($row['groupid']) : 0, strtolower($row['username']), $item);
			}
			usort($entries, function ($a, $b) {
				return $a[0] != $b[0] ? $a[0] - $b[0] : ($a[1] != $b[1] ? $a[1] - $b[1] : strcmp($a[2], $b[2]));
			});
			foreach ($entries as $entry) {
				$online['items'][] = $entry[3];
			}
			$online['total'] = count($online['items']);
		}
		return $online;
	}

	// How many members the online list shows (members on the chat page, the bots, and members
	// online elsewhere through an add-on), without marking the viewer as on the chat page.
	public static function count_online($config)
	{
		THChatSchema::ensure();
		$timeout = TIMESTAMP - self::TIMEOUT;
		$count = intval(DB::result_first("SELECT count(*) FROM %t o INNER JOIN %t m ON m.uid=o.uid WHERE o.invisible=0 AND o.lastactivity>%d", array('th_chat_online', 'common_member', $timeout)));
		$count += count(THChatBot::online());
		$elsewhere = array_keys(THChat::online_members());
		if ($elsewhere) {
			// Not those already counted on the chat page; only existing members.
			$here = intval(DB::result_first("SELECT count(*) FROM %t o INNER JOIN %t m ON m.uid=o.uid WHERE o.uid IN (%n) AND o.invisible=0 AND o.lastactivity>%d", array('th_chat_online', 'common_member', $elsewhere, $timeout)));
			$count += intval(DB::result_first("SELECT count(*) FROM %t WHERE uid IN (%n)", array('common_member', $elsewhere))) - $here;
		}
		return $count;
	}

	// Seconds since a member's last activity on the chat page that still count as online. Idle and
	// background chats check every 20-30 seconds (th_chat.js pollDelay()), so allow a few misses.
	const TIMEOUT = 120;

	// Marks $uid as having the chat open (now), with their invisible setting. An existing row only
	// changes when it is older than TOUCH_EVERY seconds or invisible changed. Now and then rows of
	// members gone for a day are removed.
	public static function touch($uid)
	{
		global $_G;
		if (!$uid) {
			return;
		}
		$invisible = !empty($_G['member']['invisible']) ? 1 : 0;
		DB::query("INSERT IGNORE INTO %t (uid, invisible, lastactivity) VALUES (%d, %d, %d)", array('th_chat_online', $uid, $invisible, TIMESTAMP));
		if (!DB::affected_rows()) {
			DB::query("UPDATE %t SET lastactivity=%d, invisible=%d WHERE uid=%d AND (lastactivity<%d OR invisible!=%d)", array('th_chat_online', TIMESTAMP, $invisible, $uid, TIMESTAMP - self::TOUCH_EVERY, $invisible));
		}
		if (mt_rand(1, 200) == 1) {
			DB::query("DELETE FROM %t WHERE lastactivity<%d", array('th_chat_online', TIMESTAMP - 86400));
		}
	}
}
