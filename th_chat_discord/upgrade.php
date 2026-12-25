<?php
if (!defined('IN_DISCUZ') || !defined('IN_ADMINCP')) {
	exit('Access Denied');
}
// New tables of later versions; safe to run on every upgrade.
require_once libfile('class/THChatDiscord', 'plugin/th_chat_discord');
THChatDiscord::create_tables();

// The add-ons not sent to Discord (and the old "Send thread notices to Discord" switch) were kept
// by upgrade_check.php, before Discuz deleted the settings that are gone.
$finish = TRUE;
