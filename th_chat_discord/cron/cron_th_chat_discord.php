<?php
//cronname:cron_discord
//week:-1
//day:-1
//hour:-1
//minute:0,5,10,15,20,25,30,35,40,45,50,55

/*
 * 2th Chat Discord - reads new messages from the Discord channel (see class_THChatDiscord.php).
 * A plugin cron can list at most 12 minutes, so this runs every 5 minutes and, while reading
 * from Discord is set up, moves its own next run to the next minute.
 */

if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

// Nothing to bridge while 2th Chat itself is disabled or gone.
if (!in_array('th_chat', (array)$_G['setting']['plugins']['available'], true)) {
	return;
}
require_once libfile('class/THChatDiscord', 'plugin/th_chat_discord');
THChatDiscord::cron();
