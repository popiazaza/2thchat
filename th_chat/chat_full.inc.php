<?php
if (!defined('IN_DISCUZ')) {
    exit('Access Denied');
}
// The full-page chat: the same chat as on the forum index, inside the site header and footer.
// On the phone theme, template/touch/chat.htm is a full-screen chat instead.
require_once libfile('class/THChatPage', 'plugin/th_chat');
$chat = THChatPage::chat();
if ($chat['hidden'] && $chat['guest_message'] === '') {
	// Hidden from guests, with nothing to show them instead: ask them to log in.
	showmessage('not_loggedin', NULL, array(), array('login' => 1));
}
$navtitle = lang('plugin/th_chat', 'chat_title');
include template('th_chat:chat');
include template('th_chat:full');
