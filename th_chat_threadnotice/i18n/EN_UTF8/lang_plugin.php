<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

// 2th Chat Thread Notices language file: English.
// $scriptlang: PHP (lang('plugin/th_chat_threadnotice', key)).
// $installlang: plugin settings in the admin panel and texts of installing.

$scriptlang['th_chat_threadnotice'] = array(
	// The label of the notices in the chat (THChat sources()), and the message shown when
	// 2th Chat isn't there.
	'label' => 'Thread',
	'requires_th_chat' => 'Please install 2th Chat 5.0.0 or later first.',

	// The notices, in the forum's language when the thread is posted.
	'thread_new' => 'New thread: {thread}',
	'thread_new_in' => 'New thread: {thread} in {forum}',
	'thread_edited' => 'Thread updated: {thread}',
	'thread_edited_in' => 'Thread updated: {thread} in {forum}',

	// The post form's checkbox.
	'post_new_thread' => 'Post this thread to the chat',
	'post_edit_thread' => 'Post this edit to the chat',
);

$installlang['th_chat_threadnotice'] = array(
	'plugin_description' => 'Posts new and edited threads in 2th Chat',

	// Settings.
	'title_new_thread' => 'Post new threads to the chat',
	'extra_new_thread' => "0 = Off\n1 = Always\n2 = Poster chooses, on by default\n3 = Poster chooses, off by default",
	'title_edited_thread' => 'Post thread edits to the chat',
	'extra_edited_thread' => "0 = Off\n1 = Always\n2 = Poster chooses, on by default\n3 = Poster chooses, off by default",
	'title_forums' => 'Forums that post to the chat',
	'desc_forums' => 'Select none for all forums.',
	'title_forum_name' => 'Show the forum name in chat posts',
);
