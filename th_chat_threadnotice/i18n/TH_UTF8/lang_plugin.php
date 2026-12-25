<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

// 2th Chat Thread Notices language file: Thai.
// $scriptlang: PHP (lang('plugin/th_chat_threadnotice', key)).
// $installlang: plugin settings in the admin panel and texts of installing.

$scriptlang['th_chat_threadnotice'] = array(
	// The label of the notices in the chat (THChat sources()), and the message shown when
	// 2th Chat isn't there.
	'label' => 'กระทู้',
	'requires_th_chat' => 'กรุณาติดตั้ง 2th Chat 5.0.0 ขึ้นไปก่อน',

	// The notices, in the forum's language when the thread is posted.
	'thread_new' => 'ตั้งกระทู้ {thread}',
	'thread_new_in' => 'ตั้งกระทู้ {thread} ใน {forum}',
	'thread_edited' => 'แก้ไขกระทู้ {thread}',
	'thread_edited_in' => 'แก้ไขกระทู้ {thread} ใน {forum}',

	// The post form's checkbox.
	'post_new_thread' => 'โพสต์กระทู้นี้ไปยังห้องแชท',
	'post_edit_thread' => 'โพสต์การแก้ไขกระทู้นี้ไปยังห้องแชท',
);

$installlang['th_chat_threadnotice'] = array(
	'plugin_description' => 'แจ้งในห้องแชท 2th Chat เมื่อมีกระทู้ใหม่หรือมีการแก้ไขกระทู้',

	// Settings.
	'title_new_thread' => 'ส่งข้อความแจ้งเตือนเมื่อมีกระทู้ใหม่',
	'extra_new_thread' => "0 = ไม่แจ้งเตือน\n1 = แจ้งเตือนทุกครั้งที่มีกระทู้ใหม่\n2 = ให้ผู้โพสต์เลือกเอง (ค่าเริ่มต้น: ส่ง)\n3 = ให้ผู้โพสต์เลือกเอง (ค่าเริ่มต้น: ไม่ส่ง)",
	'title_edited_thread' => 'ส่งข้อความแจ้งเตือนเมื่อมีการแก้ไขกระทู้',
	'extra_edited_thread' => "0 = ไม่แจ้งเตือน\n1 = แจ้งเตือนทุกครั้งที่มีการแก้ไขกระทู้\n2 = ให้ผู้โพสต์เลือกเอง (ค่าเริ่มต้น: ส่ง)\n3 = ให้ผู้โพสต์เลือกเอง (ค่าเริ่มต้น: ไม่ส่ง)",
	'title_forums' => 'หมวดหมู่เว็บบอร์ดที่ให้มีการแจ้งเตือนได้',
	'desc_forums' => 'ไม่เลือกเลย = แจ้งเตือนทุกหมวดหมู่',
	'title_forum_name' => 'แสดงหมวดหมู่เว็บบอร์ดในข้อความแจ้งเตือน',
);
