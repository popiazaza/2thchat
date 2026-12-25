<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}
require_once libfile('class/THChatDiscord', 'plugin/th_chat_discord');
require_once libfile('class/THChatDiscordDM', 'plugin/th_chat_discord');

// Connects the Discord bridge to 2th Chat: th_chat loads this file while this plugin is enabled
// (th_chat/class/class_THChat.php describes the methods).
class th_chat_addon_th_chat_discord
{
	// THChat::bridgeable() decides what may leave the forum, minus the sources unticked on the
	// Discord tab.
	public static function on_message($message)
	{
		if (THChat::bridgeable($message, THChatDiscord::skipped_sources(THChatDiscord::config()))) {
			THChatDiscord::queue('send', $message['id']);
		}
		// A member typing in the general chat without a linked Discord account gets a private
		// chat message saying how to link it (now and then, see remind_to_link()).
		if ($message['to_uid'] == 0 && $message['source'] === '' && $message['type'] === 'message') {
			THChatDiscord::remind_to_link($message);
		}
		if ($message['to_uid'] > 0) {
			THChatDiscordDM::on_private_message($message);
		}
	}

	// "Notify me on Discord" in the chat's settings panel: the DM switches for linked members,
	// the link-reminder switch for the others.
	public static function settings($uid)
	{
		return THChatDiscordDM::settings_group($uid);
	}

	public static function badges($uids)
	{
		return THChatDiscord::badges($uids);
	}

	// In your own member menu, while you haven't linked Discord: a link to do it.
	public static function member_menu($uid, $viewer)
	{
		if ($uid != $viewer || !THChatDiscord::auth_account_type() || !THChatDiscord::enabled(THChatDiscord::config()) || THChatDiscordDM::discord_id($uid) !== '') {
			return array();
		}
		return array(array(
			'label' => lang('plugin/th_chat_discord', 'dm_link'),
			'url' => THChatDiscord::LINK_PAGE,
			'icon' => 'source/plugin/th_chat_discord/static/discord.svg',
		));
	}

	// The webhook message follows edits and deletes (only messages sent from the forum have one).
	public static function on_edit($message)
	{
		if ($message['to_uid'] == 0) {
			THChatDiscord::queue('edit', $message['id']);
		}
	}

	public static function on_delete($message)
	{
		THChatDiscord::queue('delete', $message['id']);
	}

	// While the chat is open, new Discord messages are read after its polls, at most once per
	// check interval (the cron reads them too).
	public static function on_poll($uid)
	{
		THChatDiscord::after_poll();
	}

	public static function sources()
	{
		return array('discord' => array(
			'label' => lang('plugin/th_chat_discord', 'label'),
			'color' => '#5865F2',
			'icon' => 'source/plugin/th_chat_discord/static/discord.svg',
		));
	}

	// The add-on's bot: it posts for Discord users who haven't linked a forum account, and sends
	// the link reminders.
	public static function bots()
	{
		return array(THChatDiscord::SOURCE => array(
			'name' => 'Discord',
			'avatar' => 'source/plugin/th_chat_discord/static/discord.svg',
			'color' => '#5865F2',
			'about' => lang('plugin/th_chat_discord', 'bot_about'),
			'online' => false,
		));
	}

	// Linked members online on Discord, for the chat's online list (the last presence snapshot,
	// see THChatDiscord::presence_snapshot()).
	public static function online()
	{
		$members = array();
		foreach (THChatDiscord::online_statuses() as $uid => $status) {
			$members[$uid] = array('source' => THChatDiscord::SOURCE, 'status' => $status);
		}
		return $members;
	}
}
