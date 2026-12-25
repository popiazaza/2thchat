<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

// 2th Chat New Member language file: English.
// $scriptlang: PHP (lang('plugin/th_chat_newmember', key)).
// $installlang: plugin settings in the admin panel and texts of installing.

$scriptlang['th_chat_newmember'] = array(
	// The label of the notices in the chat (THChat sources()).
	'label' => 'New member',
	// The notice, in the forum's language when the member registers.
	'default_message' => 'just joined the forum. Say hi! 👋',
	'requires_th_chat' => 'Please install 2th Chat 5.0.0 or later first.',
);

$installlang['th_chat_newmember'] = array(
	'plugin_description' => 'Posts in 2th Chat when someone joins the forum',
	'title_message' => 'Message',
	'desc_message' => 'The chat message posted for a new member, from that member (BBCode allowed). Leave empty for the default: "just joined the forum. Say hi! 👋" You can use {username}, {uid}, {profile_url} (a link to their profile) and {forum} (the name of the forum).',
);
