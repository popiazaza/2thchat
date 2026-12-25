<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

// 2th Chat Thread Notices language file: Traditional Chinese.
// $scriptlang: PHP (lang('plugin/th_chat_threadnotice', key)).
// $installlang: plugin settings in the admin panel and texts of installing.

$scriptlang['th_chat_threadnotice'] = array(
	// The label of the notices in the chat (THChat sources()), and the message shown when
	// 2th Chat isn't there.
	'label' => '主題',
	'requires_th_chat' => '請先安裝 2th Chat 5.0.0 或更新版本。',

	// The notices, in the forum's language when the thread is posted.
	'thread_new' => '發表了新主題 {thread}',
	'thread_new_in' => '在 {forum} 發表了新主題 {thread}',
	'thread_edited' => '更新了主題 {thread}',
	'thread_edited_in' => '更新了 {forum} 的主題 {thread}',

	// The post form's checkbox.
	'post_new_thread' => '將此主題發佈到聊天室',
	'post_edit_thread' => '將此次編輯發佈到聊天室',
);

$installlang['th_chat_threadnotice'] = array(
	'plugin_description' => '在 2th Chat 聊天室中發佈新主題和編輯過的主題',

	// Settings.
	'title_new_thread' => '發表新主題時傳送通知',
	'extra_new_thread' => "0 = 不傳送通知\n1 = 每次發表新主題都傳送\n2 = 由發文者選擇，預設傳送\n3 = 由發文者選擇，預設不傳送",
	'title_edited_thread' => '編輯主題時傳送通知',
	'extra_edited_thread' => "0 = 不傳送通知\n1 = 每次編輯主題都傳送\n2 = 由發文者選擇，預設傳送\n3 = 由發文者選擇，預設不傳送",
	'title_forums' => '傳送通知的版塊',
	'desc_forums' => '不選擇則所有版塊都傳送通知',
	'title_forum_name' => '在通知中顯示版塊名稱',
);
