<?php
if (!defined('IN_DISCUZ') || !defined('IN_ADMINCP')) {
	exit('Access Denied');
}
// The manifest's "checkfile": Discuz runs it before installing, upgrading or deleting the plugin.
// On a confirmed upgrade it runs before the new settings list is imported, which deletes the
// settings whose variable names changed; their values are kept for upgrade.php.
if (isset($operation) && $operation == 'upgrade' && !empty($_GET['confirmed']) && !empty($plugin['pluginid'])) {
	require_once libfile('class/THChatSchema', 'plugin/th_chat');
	THChatSchema::save_renamed_settings($plugin['pluginid']);
}
