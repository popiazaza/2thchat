<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

// 2th Chat Thread Notices language file: Simplified Chinese.
// $scriptlang: PHP (lang('plugin/th_chat_threadnotice', key)).
// $installlang: plugin settings in the admin panel and texts of installing.

$scriptlang['th_chat_threadnotice'] = array(
	// The label of the notices in the chat (THChat sources()), and the message shown when
	// 2th Chat isn't there.
	'label' => '主题',
	'requires_th_chat' => '请先安装 2th Chat 5.0.0 或更高版本。',

	// The notices, in the forum's language when the thread is posted.
	'thread_new' => '发表了新主题 {thread}',
	'thread_new_in' => '在 {forum} 发表了新主题 {thread}',
	'thread_edited' => '更新了主题 {thread}',
	'thread_edited_in' => '更新了 {forum} 的主题 {thread}',

	// The post form's checkbox.
	'post_new_thread' => '将此主题发布到聊天室',
	'post_edit_thread' => '将此次编辑发布到聊天室',
);

$installlang['th_chat_threadnotice'] = array(
	'plugin_description' => '在 2th Chat 聊天室中发布新主题和编辑过的主题',

	// Settings.
	'title_new_thread' => '发表新主题时发送通知',
	'extra_new_thread' => "0 = 不发送通知\n1 = 每次发表新主题都发送\n2 = 由发帖人选择，默认发送\n3 = 由发帖人选择，默认不发送",
	'title_edited_thread' => '编辑主题时发送通知',
	'extra_edited_thread' => "0 = 不发送通知\n1 = 每次编辑主题都发送\n2 = 由发帖人选择，默认发送\n3 = 由发帖人选择，默认不发送",
	'title_forums' => '发送通知的版块',
	'desc_forums' => '不选择则所有版块都发送通知',
	'title_forum_name' => '在通知中显示版块名称',
);
