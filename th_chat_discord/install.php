<?php
if (!defined('IN_DISCUZ') || !defined('IN_ADMINCP')) {
	exit('Access Denied');
}
// An add-on of 2th Chat: it needs th_chat 5.0.0 or later (the add-on API, class_THChat.php).
$th_chat = C::t('common_plugin')->fetch_by_identifier('th_chat');
if (!$th_chat || version_compare($th_chat['version'], '5.0.0', '<') || !is_file(DISCUZ_PLUGIN('th_chat') . '/class/class_THChat.php')) {
	// Undo the import Discuz did before running this file.
	$plugin = C::t('common_plugin')->fetch_by_identifier('th_chat_discord');
	if ($plugin) {
		C::t('common_pluginvar')->delete_by_pluginid($plugin['pluginid']);
		C::t('common_plugin')->delete($plugin['pluginid']);
	}
	cpmsg(lang('plugin/th_chat_discord', 'requires_th_chat'), 'action=plugins', 'error');
}
require_once libfile('class/THChatDiscord', 'plugin/th_chat_discord');
// Tables made by a 5.0.0 development build of th_chat are kept, with their bridge history.
THChatDiscord::create_tables();
$finish = TRUE;
