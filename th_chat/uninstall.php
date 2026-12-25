<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}
require_once libfile('class/THChatSchema', 'plugin/th_chat');
foreach (THChatSchema::tables() as $table) {
	DB::query("DROP TABLE IF EXISTS " . DB::table($table));
}

$upload_dir = DISCUZ_ROOT . './source/plugin/th_chat/img_up';
if (is_dir($upload_dir)) {
	foreach (glob($upload_dir . '/*') as $file) {
		if (is_file($file)) {
			unlink($file);
		}
	}
	rmdir($upload_dir);
}
@unlink(DISCUZ_ROOT . './data/th_chat_cleanup.lock');
C::t('common_syscache')->delete_syscache('th_chat_schema');
// The notice (THChatAPI::NOTICE_CACHE).
C::t('common_syscache')->delete_syscache('th_chat_notice_raw');

$finish = TRUE;
