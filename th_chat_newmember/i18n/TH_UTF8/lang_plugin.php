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
	'default_message' => 'เพิ่งเข้ามาเป็นสมาชิกใหม่ ยินดีต้อนรับ 👋',
	'requires_th_chat' => 'กรุณาติดตั้ง 2th Chat 5.0.0 ขึ้นไปก่อน',
);

$installlang['th_chat_newmember'] = array(
	'plugin_description' => 'แจ้งในห้องแชท 2th Chat เมื่อมีสมาชิกใหม่',
	'title_message' => 'ข้อความ',
	'desc_message' => "ข้อความนี้จะโพสต์ในห้องแชทด้วยชื่อของสมาชิกใหม่ ใช้ BBCode ได้ เว้นว่างไว้เพื่อใช้ข้อความเริ่มต้น \"เพิ่งเข้ามาเป็นสมาชิกใหม่ ยินดีต้อนรับ 👋\"\nใส่ {username} (ชื่อสมาชิก), {uid}, {profile_url} (ลิงก์โปรไฟล์) และ {forum} (ชื่อเว็บบอร์ด) ในข้อความได้",
);
