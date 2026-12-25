<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}
// The chat's JSON API: plugin.php?id=th_chat:api&action=... (class/class_THChatAPI.php).
require_once libfile('class/THChatAPI', 'plugin/th_chat');
THChatAPI::run(isset($_GET['action']) ? (string)$_GET['action'] : '');
