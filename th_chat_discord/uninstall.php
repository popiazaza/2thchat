<?php
if (!defined('IN_DISCUZ') || !defined('IN_ADMINCP')) {
	exit('Access Denied');
}
// Drops the bridge's own tables. Messages imported from Discord stay in the chat.
foreach (array('th_chat_discord', 'th_chat_discord_state', 'th_chat_discord_reminder', 'th_chat_discord_presence', 'th_chat_discord_dm', 'th_chat_discord_dm_user') as $table) {
	DB::query("DROP TABLE IF EXISTS " . DB::table($table));
}
C::t('common_syscache')->delete_syscache(array('th_chat_discord_presence', 'th_chat_discord_dm', 'th_chat_discord_skip'));
$finish = TRUE;
