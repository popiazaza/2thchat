<?php
if (!defined('IN_DISCUZ') || !defined('IN_ADMINCP')) {
	exit('Access Denied');
}
// An add-on of 2th Chat: it needs th_chat 5.0.0 or later (the add-on API, class_THChat.php).
$plugin = C::t('common_plugin')->fetch_by_identifier('th_chat_threadnotice');
$th_chat = C::t('common_plugin')->fetch_by_identifier('th_chat');
if (!$th_chat || version_compare($th_chat['version'], '5.0.0', '<') || !is_file(DISCUZ_PLUGIN('th_chat') . '/class/class_THChat.php')) {
	// Undo the import Discuz did before running this file.
	if ($plugin) {
		C::t('common_pluginvar')->delete_by_pluginid($plugin['pluginid']);
		C::t('common_plugin')->delete($plugin['pluginid']);
	}
	cpmsg(lang('plugin/th_chat_threadnotice', 'requires_th_chat'), 'action=plugins', 'error');
}
// Before 5.0.0, thread notices were settings of th_chat itself. Its upgrade kept their values
// (THChatSchema::save_renamed_settings()); they become this plugin's settings.
$saved = C::t('common_syscache')->fetch_syscache('th_chat_threadnotice_settings');
if ($plugin && is_array($saved) && $saved) {
	foreach ($saved as $variable => $value) {
		C::t('common_pluginvar')->update_by_variable($plugin['pluginid'], $variable, array('value' => $value));
	}
	C::t('common_syscache')->delete_syscache('th_chat_threadnotice_settings');
	include_once libfile('function/cache');
	updatecache('plugin');
}
$finish = TRUE;
