<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

// 2th Chat New Member language file: Traditional Chinese.
// $scriptlang: PHP (lang('plugin/th_chat_newmember', key)).
// $installlang: plugin settings in the admin panel and texts of installing.

$scriptlang['th_chat_newmember'] = array(
	// The label of the notices in the chat (THChat sources()).
	'label' => '新成員',
	// The notice, in the forum's language when the member registers.
	'default_message' => '剛剛加入論壇，來打個招呼吧！👋',
	'requires_th_chat' => '請先安裝 2th Chat 5.0.0 或更新版本。',
);

$installlang['th_chat_newmember'] = array(
	'plugin_description' => '有新成員註冊時在 2th Chat 聊天室中發佈訊息',
	'title_message' => '訊息',
	'desc_message' => '以新成員的名義在聊天室中發佈的訊息（可使用 BBCode）。留空則使用預設訊息：「剛剛加入論壇，來打個招呼吧！👋」 可使用 {username}、{uid}、{profile_url}（個人資料連結）和 {forum}（論壇名稱）。',
);
