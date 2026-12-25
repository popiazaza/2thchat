<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

// 2th Chat New Member language file: Simplified Chinese.
// $scriptlang: PHP (lang('plugin/th_chat_newmember', key)).
// $installlang: plugin settings in the admin panel and texts of installing.

$scriptlang['th_chat_newmember'] = array(
	// The label of the notices in the chat (THChat sources()).
	'label' => '新成员',
	// The notice, in the forum's language when the member registers.
	'default_message' => '刚刚加入论坛，来打个招呼吧！👋',
	'requires_th_chat' => '请先安装 2th Chat 5.0.0 或更高版本。',
);

$installlang['th_chat_newmember'] = array(
	'plugin_description' => '有新成员注册时在 2th Chat 聊天室中发布消息',
	'title_message' => '消息',
	'desc_message' => '以新成员的名义在聊天室中发布的消息（可使用 BBCode）。留空则使用默认消息：“刚刚加入论坛，来打个招呼吧！👋” 可使用 {username}、{uid}、{profile_url}（个人资料链接）和 {forum}（论坛名称）。',
);
