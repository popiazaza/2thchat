<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}
require_once libfile('class/THChatSchema', 'plugin/th_chat');

foreach (THChatSchema::tables() as $table) {
	DB::query("DROP TABLE IF EXISTS " . DB::table($table));
}
THChatSchema::create_tables();
// In case this version was uploaded over an older one that was uninstalled first.
THChatSchema::remove_obsolete_files();

// $installlang (set by Discuz) comes from i18n/<forum language>/lang_plugin.php, so the default
// notice and the first message are written in the forum's language at install time.
require_once __DIR__ . '/class/class_THChatLanguage.php';
$install_texts = THChatLanguage::install($installlang ?? array());

$plugin = C::t('common_plugin')->fetch_by_identifier('th_chat');
if ($plugin) {
	// The notice (THChatAPI::NOTICE_CACHE): as shown, and as typed for its editor.
	$notice = isset($install_texts['default_notice']) ? $install_texts['default_notice'] : 'Welcome to the chat room';
	savecache('th_chat_notice_raw', array('html' => dhtmlspecialchars($notice), 'raw' => $notice));
	include_once libfile('function/cache');
	updatecache('plugin');
}

require_once libfile('class/THChatMessage', 'plugin/th_chat');
THChatMessage::insert(array(
	'uid' => 1,
	'type' => 'alert',
	'html' => isset($install_texts['welcome_message']) ? $install_texts['welcome_message'] : 'Welcome to the chat room! Type your message below to start chatting~!',
	'ip' => $_G['clientip'],
));
$finish = TRUE;
