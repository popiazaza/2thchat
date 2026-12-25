<?php
// The plugin's Discord tab: status, "check now", a test message and what is sent to Discord.
if (!defined('IN_DISCUZ') || !defined('IN_ADMINCP')) {
	exit('Access Denied');
}
if (!in_array('th_chat', (array)$_G['setting']['plugins']['available'], true)) {
	cpmsg(lang('plugin/th_chat_discord', 'requires_th_chat'), '', 'error');
}
require_once libfile('class/THChatDiscord', 'plugin/th_chat_discord');
require_once libfile('class/THChatDiscordDM', 'plugin/th_chat_discord');
require_once libfile('class/THChat', 'plugin/th_chat');

$plugin_text = function ($key, $vars = array()) {
	return lang('plugin/th_chat_discord', $key, $vars);
};
$escape = function ($value) {
	return dhtmlspecialchars((string)$value);
};
$base = 'plugins&operation=config&do=' . intval($plugin['pluginid']) . '&identifier=th_chat_discord&pmod=admin';
$config = THChatDiscord::config();

if (submitcheck('pullsubmit')) {
	// Ignores the schedule and any backoff, but not the lock.
	$result = THChatDiscord::pull('admin', true);
	$status_texts = array(
		'ok' => $plugin_text('pull_ok', array('count' => $result['imported'])),
		'started' => $plugin_text('pull_started'),
		'busy' => $plugin_text('pull_busy'),
		'off' => $plugin_text('pull_off'),
	);
	$ok = in_array($result['status'], array('ok', 'started'), true);
	$message = isset($status_texts[$result['status']]) ? $status_texts[$result['status']] : $plugin_text('pull_error', array('error' => $escape(isset($result['error']) ? $result['error'] : $result['status'])));
	cpmsg($message, 'action=' . $base, $ok ? 'succeed' : 'error');
}

if (submitcheck('presencesubmit')) {
	if (!THChatDiscord::presence_ready($config)) {
		cpmsg($plugin_text('presence_not_ready'), 'action=' . $base, 'error');
	}
	$result = THChatDiscord::presence_snapshot(true);
	if ($result['status'] == 'ok') {
		cpmsg($plugin_text('presence_ok', array('count' => $result['count'])), 'action=' . $base, 'succeed');
	}
	cpmsg($result['status'] == 'busy' ? $plugin_text('presence_busy') : $plugin_text('presence_failed', array('error' => $escape($result['error']))), 'action=' . $base, 'error');
}

if (submitcheck('sourcesubmit')) {
	// The checklist ticks what is sent, so what is saved is everything else.
	$send = isset($_GET['send']) ? (array)$_GET['send'] : array();
	$skip = array();
	foreach (array_keys(THChatDiscord::checklist_sources($config)) as $source) {
		if (!in_array($source, $send, true)) {
			$skip[] = $source;
		}
	}
	THChatDiscord::save_skipped_sources($skip);
	cpmsg($plugin_text('sources_saved'), 'action=' . $base, 'succeed');
}

if (submitcheck('testsubmit')) {
	if (!THChatDiscord::outbound_ready($config)) {
		cpmsg($plugin_text('outbound_off'), 'action=' . $base, 'error');
	}
	$error = THChatDiscord::test_webhook($plugin_text('test_text'));
	cpmsg($error === '' ? $plugin_text('test_ok') : $plugin_text('test_error', array('error' => $escape($error))), 'action=' . $base, $error === '' ? 'succeed' : 'error');
}

$state = THChatDiscord::state();
$now = time();
$format_time = function ($value) use ($plugin_text) {
	return $value > 0 ? dgmdate($value, 'Y-m-d H:i:s') : $plugin_text('never');
};
$rows = array();
if (!THChatDiscord::enabled($config)) {
	$rows[] = array($plugin_text('status'), $plugin_text('bridge_off'));
}
$webhook_set = trim((string)$config['webhook_url']) !== '';
$rows[] = array($plugin_text('outbound'), THChatDiscord::parse_webhook($config) ? $plugin_text('ready') : ($webhook_set ? $plugin_text('webhook_invalid') : $plugin_text('not_set')));
$rows[] = array($plugin_text('inbound'), THChatDiscord::bot_token($config) !== '' && THChatDiscord::channel_id($config) !== '' ? $plugin_text('ready') : $plugin_text('not_set'));
$account_type = THChatDiscord::auth_account_type();
$rows[] = array($plugin_text('auth'), $account_type
	? $plugin_text('linked_count', array('count' => intval(DB::result_first("SELECT COUNT(*) FROM %t WHERE atype=%d", array('common_member_account', $account_type)))))
	: $plugin_text('auth_missing'));
$rows[] = array($plugin_text('relay'), !empty($config['unlinked_messages']) ? $plugin_text('unlinked_shown') : $plugin_text('relay_skip'));
$reminder_sender = THChatDiscord::reminder_sender($config);
if (THChatDiscord::reminder_days($config) < 1) {
	$reminders = $plugin_text('reminders_off');
} elseif (!$account_type) {
	$reminders = $plugin_text('reminders_no_auth');
} elseif (!THChatDiscord::reminders_on($config)) {
	$reminders = $plugin_text('reminders_no_bot');
} else {
	$sender_bot = THChatBot::get($reminder_sender);
	$reminders = $plugin_text('reminders_on', array(
		'days' => THChatDiscord::reminder_days($config),
		'max' => THChatDiscord::MAX_REMINDERS,
		'name' => $escape($sender_bot ? $sender_bot['name'] : 'Discord'),
	));
}
$rows[] = array($plugin_text('reminders'), $reminders);
$rows[] = array($plugin_text('last_pull'), $format_time($state['last_pull_at']));
$rows[] = array($plugin_text('next_pull'), $format_time($state['next_pull_at']));
if ($state['pull_fail_count'] > 0) {
	$rows[] = array($plugin_text('fail_count'), intval($state['pull_fail_count']));
}
if ($state['pull_error'] !== '') {
	$rows[] = array($plugin_text('last_error'), $escape($state['pull_error']));
}
if ($state['push_paused_until'] > $now) {
	$rows[] = array($plugin_text('out_paused'), $format_time($state['push_paused_until']));
}
if ($state['push_error'] !== '') {
	$rows[] = array($plugin_text('out_error'), $escape($state['push_error']));
}
// Linked members online on Discord (the presence snapshot).
if (THChatDiscord::presence_interval($config) < 1) {
	$rows[] = array($plugin_text('presence'), $plugin_text('presence_off'));
} else {
	$presence = THChatDiscord::presence_meta();
	$rows[] = array($plugin_text('presence'), $presence['at'] > 0 && $presence['error'] === ''
		? $plugin_text('presence_last', array('time' => $format_time($presence['at']), 'count' => intval($presence['count'])))
		: ($presence['at'] > 0 ? $format_time($presence['at']) : $plugin_text('presence_never')));
	if ($presence['error'] !== '') {
		$rows[] = array($plugin_text('presence_error'), $escape($presence['error']));
	}
}
if (!THChatDiscordDM::ready($config)) {
	$rows[] = array($plugin_text('dm_status'), $plugin_text('dm_status_off'));
} else {
	$dm_meta = THChatDiscordDM::meta();
	$dm_counts = THChatDiscordDM::counts();
	$rows[] = array($plugin_text('dm_status'), $plugin_text('dm_status_on', array('queued' => $dm_counts['queued'], 'closed' => $dm_counts['closed'], 'sent' => $dm_meta['day'] === date('Ymd') ? intval($dm_meta['sent_today']) : 0)));
	$rows[] = array($plugin_text('dm_last_sent'), $format_time($dm_meta['last_sent']));
	if ($dm_meta['paused_until'] > $now) {
		$rows[] = array($plugin_text('dm_paused'), $format_time($dm_meta['paused_until']));
	}
	if ($dm_meta['error'] !== '') {
		$rows[] = array($plugin_text('dm_error'), $escape($dm_meta['error']));
	}
}
$counts = array('in' => 0, 'skipped' => 0, 'out' => 0);
foreach (DB::fetch_all("SELECT direction, message_id>0 AS saved, COUNT(*) AS count FROM %t WHERE `time`>%d GROUP BY direction, saved", array('th_chat_discord', $now - 86400)) as $row) {
	$key = $row['direction'] == 'out' ? 'out' : ($row['saved'] ? 'in' : 'skipped');
	$counts[$key] += $row['count'];
}
$rows[] = array($plugin_text('last_day'), $plugin_text('last_day_counts', $counts));

showformheader($base);
showtableheader($plugin_text('status'));
foreach ($rows as $row) {
	showtablerow('', array('class="td24"', ''), $row);
}
showtablefooter();
echo '<div class="fixsel">';
echo '<input type="submit" class="btn" name="pullsubmit" value="' . $escape($plugin_text('pull_now')) . '" /> ';
echo '<input type="submit" class="btn" name="testsubmit" value="' . $escape($plugin_text('test_webhook')) . '" />';
if (THChatDiscord::presence_interval($config) > 0) {
	echo ' <input type="submit" class="btn" name="presencesubmit" value="' . $escape($plugin_text('presence_now')) . '" />';
}
echo '</div>';
showformfooter();

// What is sent to Discord. The list is made from the add-ons that are installed, so a new add-on
// appears here on its own, sent until it is unticked.
$skipped = THChatDiscord::skipped_sources($config);
showformheader($base);
showtableheader($plugin_text('sources'));
showtablerow('', array('colspan="2"'), array($plugin_text('sources_help')));
showtablerow('', array('class="td24"', ''), array($plugin_text('source_members'), $plugin_text('always_sent')));
foreach (THChatDiscord::checklist_sources($config) as $source => $info) {
	$label = $escape($info['label'] !== '' ? $info['label'] : $source);
	if ($info['color'] !== '') {
		$label = '<span style="color:' . $escape($info['color']) . '">' . $label . '</span>';
	}
	$checkbox = '<input type="checkbox" class="checkbox" name="send[]" value="' . $escape($source) . '"'
		. (in_array($source, $skipped, true) ? '' : ' checked="checked"') . ' />';
	showtablerow('', array('class="td24"', ''), array($label . ' <span class="smalltxt">(' . $escape($source) . ')</span>', $checkbox));
}
showtablefooter();
echo '<div class="fixsel"><input type="submit" class="btn" name="sourcesubmit" value="' . $escape($plugin_text('save_sources')) . '" /></div>';
showformfooter();
