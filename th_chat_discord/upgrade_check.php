<?php
if (!defined('IN_DISCUZ') || !defined('IN_ADMINCP')) {
	exit('Access Denied');
}
// The manifest's "checkfile": Discuz runs it before installing, upgrading or deleting the plugin.
// On a confirmed upgrade it runs before the new settings list is imported, which deletes the
// settings that are gone; what they held is kept here first.
if (isset($operation) && $operation == 'upgrade' && !empty($_GET['confirmed']) && !empty($plugin['pluginid'])) {
	require_once libfile('class/THChatDiscord', 'plugin/th_chat_discord');
	$th_chat_discord_vars = array();
	foreach (DB::fetch_all("SELECT variable, value FROM %t WHERE pluginid=%d AND variable IN (%n)", array('common_pluginvar', $plugin['pluginid'], array('skip_sources', 'thread_notices'))) as $th_chat_discord_row) {
		$th_chat_discord_vars[$th_chat_discord_row['variable']] = (string)$th_chat_discord_row['value'];
	}
	// The add-ons not sent to Discord: kept by the Discord tab's checklist now.
	if (!is_string(C::t('common_syscache')->fetch_syscache(THChatDiscord::SKIP_CACHE))) {
		$th_chat_discord_skip = isset($th_chat_discord_vars['skip_sources']) ? preg_split('/[^a-z0-9_]+/', strtolower($th_chat_discord_vars['skip_sources']), -1, PREG_SPLIT_NO_EMPTY) : array();
		// Older versions had "Send thread notices to Discord" instead.
		if (isset($th_chat_discord_vars['thread_notices']) && !$th_chat_discord_vars['thread_notices']) {
			$th_chat_discord_skip[] = 'thread';
		}
		THChatDiscord::save_skipped_sources($th_chat_discord_skip);
	}
	unset($th_chat_discord_vars, $th_chat_discord_row, $th_chat_discord_skip);
}
