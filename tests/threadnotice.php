<?php
// Tests for the th_chat_threadnotice add-on, through Discuz's own hook dispatch (hookscript()),
// the way forum.php?mod=post's showmessage() calls it, and for its settings carried over from
// th_chat before 5.0.0. Needs a test forum with th_chat 5.0.0 and th_chat_threadnotice installed
// and enabled, a thread, and a member uid 2:
//
//   php tests/threadnotice.php /path/to/discuz
//
// It posts test notices into the chat; the add-on's settings are put back at the end. Exit code
// 0 when every check passes.

$root = isset($argv[1]) ? $argv[1] : '/var/www/html';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost';
chdir($root);
require './source/class/class_core.php';
C::app()->init();
require_once libfile('class/THChat', 'plugin/th_chat');
require_once libfile('class/THChatSchema', 'plugin/th_chat');
require_once libfile('function/cache');

$failures = 0;
$passes = 0;
function check($name, $ok, $detail = '')
{
	global $failures, $passes;
	if ($ok) {
		$passes++;
		echo "ok   - $name\n";
	} else {
		$failures++;
		echo "FAIL - $name" . ($detail !== '' ? "\n       " . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) : '') . "\n";
	}
}

function last_row()
{
	return DB::fetch_first("SELECT * FROM %t ORDER BY id DESC LIMIT 1", array('th_chat_message'));
}

function settings($values)
{
	global $_G;
	$_G['cache']['plugin']['th_chat_threadnotice'] = $values + array('new_thread' => 0, 'edited_thread' => 0, 'forums' => '', 'forum_name' => 0);
}

// The end of posting: showmessage() runs the "post" message hooks.
function posted($message, $post)
{
	hookscript('post', 'forum', 'messagefuncs', array('param' => array($message, 'forum.php', array('fid' => $post['fid'], 'tid' => $post['tid'], 'pid' => $post['pid']))));
}

$plugin = C::t('common_plugin')->fetch_by_identifier('th_chat_threadnotice');
check('the add-on is enabled', in_array('th_chat_threadnotice', (array)$_G['setting']['plugins']['available'], true));
check('Discuz registered the post message hook', !empty($_G['setting']['hookscript']['forum']['post']['messagefuncs']));
$first = DB::fetch_first("SELECT pid,tid,fid,subject FROM %t WHERE position=1 ORDER BY pid LIMIT 1", array('forum_post'));
$reply = DB::fetch_first("SELECT pid,tid,fid FROM %t WHERE position>1 ORDER BY pid LIMIT 1", array('forum_post'));
check('the test forum has a thread', (bool)$first);
loadcache('plugin');
$_G['uid'] = 2;
$_G['clientip'] = '127.0.0.7';

// ---- notices ----
settings(array('new_thread' => 1));
$before = last_row()['id'];
posted('post_newthread_succeed', $first);
$row = last_row();
check('a new thread is posted', $row['id'] > $before && $row['uid'] == 2 && $row['type'] == 'bot' && $row['source'] === 'thread' && $row['ip'] === '127.0.0.7', $row);
check('with a link to the thread', strpos($row['html'], 'forum.php?mod=viewthread&tid=' . $first['tid']) !== false && strpos($row['html'], $first['subject']) !== false, $row['html']);

settings(array('new_thread' => 1, 'forum_name' => 1));
posted('post_newthread_succeed', $first);
check('the forum name when that setting is on', strpos(last_row()['html'], 'mod=forumdisplay&fid=' . $first['fid']) !== false, last_row()['html']);

settings(array('new_thread' => 0));
$before = last_row()['id'];
posted('post_newthread_succeed', $first);
check('off: nothing posted', last_row()['id'] == $before);

settings(array('new_thread' => 2));
unset($_POST['th_chat_threadnotice']);
posted('post_newthread_succeed', $first);
check('poster chooses, box unticked: nothing posted', last_row()['id'] == $before);
$_POST['th_chat_threadnotice'] = 1;
posted('post_newthread_succeed', $first);
check('poster chooses, box ticked: posted', last_row()['id'] > $before);
unset($_POST['th_chat_threadnotice']);

settings(array('edited_thread' => 1));
discuz_process::unlock('th_chat_threadnotice_' . $first['tid']);
$before = last_row()['id'];
posted('post_edit_succeed', $first);
$row = last_row();
check('an edited thread is posted', $row['id'] > $before && $row['source'] === 'thread', $row);
$before = $row['id'];
posted('post_edit_succeed', $first);
check('another edit within 10 minutes is not', last_row()['id'] == $before);
if ($reply) {
	$before = $row['id'];
	posted('post_edit_succeed', $reply);
	check('an edited reply is not', last_row()['id'] == $before);
}
$before = last_row()['id'];
posted('post_reply_succeed', $first);
check('replies are not posted', last_row()['id'] == $before);

settings(array('new_thread' => 1, 'forums' => serialize(array(999999))));
posted('post_newthread_succeed', $first);
check('only the chosen forums', last_row()['id'] == $before);
settings(array('new_thread' => 1, 'forums' => serialize(array($first['fid']))));
posted('post_newthread_succeed', $first);
check('a chosen forum posts', last_row()['id'] > $before);

// Only what everyone may read, from members the chat hasn't banned.
$viewperm = DB::result_first("SELECT viewperm FROM %t WHERE fid=%d", array('forum_forumfield', $first['fid']));
DB::update('forum_forumfield', array('viewperm' => "\t1\t"), DB::field('fid', $first['fid']));
$before = last_row()['id'];
posted('post_newthread_succeed', $first);
check('not from a forum guests may not read', last_row()['id'] == $before);
DB::update('forum_forumfield', array('viewperm' => (string)$viewperm), DB::field('fid', $first['fid']));
$ban = DB::fetch_first("SELECT uid,ban_until FROM %t WHERE uid=%d", array('th_chat_user', $_G['uid']));
DB::query("INSERT INTO %t (uid, ban_until) VALUES (%d, %d) ON DUPLICATE KEY UPDATE ban_until=VALUES(ban_until)", array('th_chat_user', $_G['uid'], TIMESTAMP + 600));
posted('post_newthread_succeed', $first);
check('not from a member banned from the chat', last_row()['id'] == $before);
DB::query("UPDATE %t SET ban_until=%d WHERE uid=%d", array('th_chat_user', $ban ? intval($ban['ban_until']) : 0, $_G['uid']));
posted('post_newthread_succeed', $first);
check('posted again once both are undone', last_row()['id'] > $before);

// ---- the post form's checkbox ----
$_GET['fid'] = $first['fid'];
$_GET['action'] = 'newthread';
settings(array('new_thread' => 2));
$desktop = new plugin_th_chat_threadnotice_forum();
$phone = new mobileplugin_th_chat_threadnotice_forum();
$box = $desktop->post_middle();
check('the checkbox, ticked for "on by default"', strpos($box, 'name="th_chat_threadnotice"') !== false && strpos($box, ' checked') !== false, $box);
settings(array('new_thread' => 3));
check('unticked for "off by default"', strpos($desktop->post_middle(), ' checked') === false);
check('a row of the phone theme\'s post form', strpos($phone->post_middle_mobile(), '<li class="flex-box mli">') === 0, $phone->post_middle_mobile());
settings(array('new_thread' => 1));
check('no checkbox when it always posts', $desktop->post_middle() === '' && $phone->post_middle_mobile() === '');

// ---- the label ----
$messages = new THChatMessage();
$shown = $messages->message(DB::fetch_first("SELECT n.*,m.username AS name,g.color,'' AS edit_name FROM %t n LEFT JOIN %t m ON n.uid=m.uid LEFT JOIN %t g ON m.groupid=g.groupid WHERE n.id=%d", array('th_chat_message', 'common_member', 'common_usergroup', last_row()['id'])), 1, true);
check('shown with the add-on\'s label', $shown['tag'] === 'source' && $shown['tagLabel'] === lang('plugin/th_chat_threadnotice', 'label') && $shown['tagColor'] === '#ef6c00', $shown);

// ---- settings carried over from th_chat before 5.0.0 ----
$fake_pluginid = 65000; // pluginid is a smallint
DB::query("DELETE FROM %t WHERE pluginid=%d", array('common_pluginvar', $fake_pluginid));
foreach (array('new_post' => '1', 'edit_post' => '3', 'category_post' => serialize(array(2)), 'show_category' => '1', 'chat_strlen' => '300') as $variable => $value) {
	DB::insert('common_pluginvar', array('pluginid' => $fake_pluginid, 'variable' => $variable, 'value' => $value, 'type' => 'text', 'title' => $variable));
}
THChatSchema::save_renamed_settings($fake_pluginid);
DB::query("DELETE FROM %t WHERE pluginid=%d", array('common_pluginvar', $fake_pluginid));
$moved = C::t('common_syscache')->fetch_syscache('th_chat_threadnotice_settings');
$renamed = C::t('common_syscache')->fetch_syscache('th_chat_renamed_settings');
check('a 3.x upgrade keeps the thread notice settings for the add-on', $moved == array('new_thread' => '1', 'edited_thread' => '3', 'forums' => serialize(array(2)), 'forum_name' => '1'), $moved);
check('and the other settings for th_chat', is_array($renamed) && $renamed == array('max_length' => '300'), $renamed);
C::t('common_syscache')->delete_syscache('th_chat_renamed_settings');

$kept = array();
foreach (DB::fetch_all("SELECT variable, value FROM %t WHERE pluginid=%d", array('common_pluginvar', $plugin['pluginid'])) as $row) {
	$kept[$row['variable']] = $row['value'];
}
define('IN_ADMINCP', true);
$finish = false;
include DISCUZ_PLUGIN('th_chat_threadnotice') . '/install.php';
$now = array();
foreach (DB::fetch_all("SELECT variable, value FROM %t WHERE pluginid=%d", array('common_pluginvar', $plugin['pluginid'])) as $row) {
	$now[$row['variable']] = $row['value'];
}
check('installing the add-on takes them over', $finish && $now['new_thread'] === '1' && $now['edited_thread'] === '3' && $now['forum_name'] === '1' && $now['forums'] === serialize(array(2)), $now);
check('only once', C::t('common_syscache')->fetch_syscache('th_chat_threadnotice_settings') === false || !C::t('common_syscache')->fetch_syscache('th_chat_threadnotice_settings'));
foreach ($kept as $variable => $value) {
	C::t('common_pluginvar')->update_by_variable($plugin['pluginid'], $variable, array('value' => $value));
}
updatecache('plugin');

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
