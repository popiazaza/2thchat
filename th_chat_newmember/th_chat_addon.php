<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

// 2th Chat loads this file while this plugin is enabled (th_chat/class/class_THChat.php): it
// labels the notices this plugin posts (hook.class.php).
class th_chat_addon_th_chat_newmember
{
	public static function sources()
	{
		return array('newmember' => array('label' => lang('plugin/th_chat_newmember', 'label'), 'color' => '#2e7d32'));
	}
}
