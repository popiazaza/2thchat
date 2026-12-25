<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

// Registration (member.php?mod=register) ends with showmessage('register_succeed'), with the
// new member logged in; Discuz then calls the "register" message hooks of the member script.
class plugin_th_chat_newmember_member
{
	private static $posted = false;

	function register_message($args)
	{
		global $_G;
		$message = isset($args['param'][0]) ? $args['param'][0] : '';
		// Not for registrations that still wait for an e-mail check or a moderator.
		if (!in_array($message, array('register_succeed', 'register_succeed_location'), true) || !$_G['uid'] || self::$posted) {
			return;
		}
		if (!in_array('th_chat', (array)$_G['setting']['plugins']['available'], true) || !is_file(DISCUZ_PLUGIN('th_chat') . '/class/class_THChat.php')) {
			return;
		}
		self::$posted = true;
		loadcache('plugin');
		$config = isset($_G['cache']['plugin']['th_chat_newmember']) ? $_G['cache']['plugin']['th_chat_newmember'] : array();
		$text = isset($config['message']) ? trim((string)$config['message']) : '';
		if ($text === '') {
			// In the forum's language at the time, like thread notices.
			$text = lang('plugin/th_chat_newmember', 'default_message');
		}
		// The forum's address as saved with its settings, not this request's Host header.
		$site = rtrim(!empty($_G['setting']['discuzurl']) ? $_G['setting']['discuzurl'] : $_G['siteurl'], '/') . '/';
		$member = getuserbyuid($_G['uid']);
		$text = strtr($text, array(
			'{username}' => $member ? $member['username'] : $_G['username'],
			'{uid}' => $_G['uid'],
			'{profile_url}' => $site . 'home.php?mod=space&uid=' . $_G['uid'],
			'{forum}' => $_G['setting']['bbname'],
		));
		require_once libfile('class/THChat', 'plugin/th_chat');
		// From the new member, so the chat shows who joined and others can @mention them.
		THChat::post(array(
			'uid' => $_G['uid'],
			'type' => 'bot',
			'text' => $text,
			'source' => 'newmember',
			'ip' => $_G['clientip'],
		));
	}
}

// The phone theme registers through the same page.
class mobileplugin_th_chat_newmember_member extends plugin_th_chat_newmember_member
{
}
