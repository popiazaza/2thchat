<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

// The chat above the forum list. Thread notices are the th_chat_threadnotice plugin.
class plugin_th_chat_forum
{
	function index_top()
	{
		global $_G;
		require_once libfile('class/THChatPage', 'plugin/th_chat');
		$chat = THChatPage::chat();
		include template('th_chat:chat');
		return $return;
	}
}

// The phone theme (Discuz's touch templates, "hook" module of type 28).
class mobileplugin_th_chat_forum
{
	// A card with the latest messages above the forum list; the chat itself is a page of its own
	// (plugin.php?id=th_chat:chat_full, template/touch/chat.htm).
	function index_top_mobile()
	{
		global $_G;
		require_once libfile('class/THChatPage', 'plugin/th_chat');
		$card = THChatPage::card();
		if ($card['hidden'] && $card['guest_message'] === '') {
			return '';
		}
		include template('th_chat:card');
		return $return;
	}
}
