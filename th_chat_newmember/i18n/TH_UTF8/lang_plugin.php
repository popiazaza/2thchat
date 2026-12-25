<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

// 2th Chat New Member language file: Thai.
// $scriptlang: PHP (lang('plugin/th_chat_newmember', key)).
// $installlang: plugin settings in the admin panel and texts of installing.

$scriptlang['th_chat_newmember'] = array(
	// The label of the notices in the chat (THChat sources()).
	'label' => 'สมาชิกใหม่',
	// The notice, in the forum's language when the member registers.
	'default_message' => 'เพิ่งสมัครสมาชิก มาทักทายกันเลย! 👋',
	'requires_th_chat' => 'กรุณาติดตั้ง 2th Chat 5.0.0 ขึ้นไปก่อน',
);

$installlang['th_chat_newmember'] = array(
	'plugin_description' => 'โพสต์ในห้องแชท 2th Chat เมื่อมีสมาชิกใหม่สมัคร',
	'title_message' => 'ข้อความ',
	'desc_message' => 'ข้อความที่โพสต์ในห้องแชทในนามของสมาชิกใหม่ (ใช้ BBCode ได้) เว้นว่างไว้เพื่อใช้ข้อความเริ่มต้น: "เพิ่งสมัครสมาชิก มาทักทายกันเลย! 👋" ใช้ {username}, {uid}, {profile_url} (ลิงก์ไปยังโปรไฟล์) และ {forum} (ชื่อเว็บบอร์ด) ในข้อความได้',
);
