<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

// 2th Chat loads this file while this plugin is enabled (th_chat/class/class_THChat.php): it
// labels the thread notices this plugin posts (hook.class.php).
class th_chat_addon_th_chat_threadnotice
{
	public static function sources()
	{
		return array('thread' => array('label' => lang('plugin/th_chat_threadnotice', 'label'), 'color' => '#ef6c00'));
	}
}
