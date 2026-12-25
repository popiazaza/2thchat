<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

// Posts new and edited threads in 2th Chat. The post form gets a checkbox when the poster
// chooses (settings 2 and 3); posting ends with showmessage('post_newthread_succeed') or
// ('post_edit_succeed'), when Discuz calls the "post" message hooks.
class plugin_th_chat_threadnotice_forum
{
	function post_middle()
	{
		$choice = self::choice();
		if (!$choice) {
			return '';
		}
		return '<input type="checkbox" id="th_chat_threadnotice" name="th_chat_threadnotice" value="1"' . ($choice[1] ? ' checked' : '') . '><label for="th_chat_threadnotice"> ' . $choice[0] . '</label><br>';
	}

	function post_middle_message($args)
	{
		global $_G;
		$config = self::config();
		if ($args['param'][0] == 'post_newthread_succeed') {
			$notify_mode = intval($config['new_thread']);
			$lang_key = 'thread_new';
		} elseif ($args['param'][0] == 'post_edit_succeed') {
			$notify_mode = intval($config['edited_thread']);
			$lang_key = 'thread_edited';
		} else {
			return;
		}
		$post_params = $args['param'][2];
		// 0 = off, 1 = always, 2/3 = the poster chooses with the checkbox.
		if ($notify_mode < 1 || $notify_mode > 3 || !self::forum_enabled($config, $post_params['fid'])) {
			return;
		}
		if ($notify_mode > 1 && empty($_POST['th_chat_threadnotice'])) {
			return;
		}
		if (!self::chat_running() || !self::public_forum($post_params['fid'])) {
			return;
		}
		$post = DB::fetch_first("SELECT tid,fid,subject,position FROM %t WHERE fid=%d AND tid=%d AND pid=%d", array('forum_post', $post_params['fid'], $post_params['tid'], $post_params['pid']));
		if (!$post || ($args['param'][0] == 'post_edit_succeed' && $post['position'] != 1)) {
			return;
		}
		// Not for threads waiting for a moderator (or hidden), or from members banned from the chat.
		$thread = C::t('forum_thread')->fetch($post['tid']);
		require_once libfile('class/THChat', 'plugin/th_chat');
		if (!$thread || $thread['displayorder'] < 0 || THChatMessage::is_banned($_G['uid'], $_G['groupid'])) {
			return;
		}
		// Edits: one notice per thread every 10 minutes.
		if ($args['param'][0] == 'post_edit_succeed' && discuz_process::islocked('th_chat_threadnotice_' . intval($post['tid']), 600)) {
			return;
		}
		// Subjects and forum names are stored HTML-escaped already.
		$vars = array('thread' => '<a target="_blank" href="' . self::thread_url($post['tid']) . '">' . $post['subject'] . '</a>');
		if ($config['forum_name']) {
			$forum = DB::fetch_first("SELECT fid,name FROM %t WHERE fid=%d", array('forum_forum', $post['fid']));
			if ($forum) {
				$lang_key .= '_in';
				$vars['forum'] = '<a target="_blank" href="' . self::forum_url($forum['fid']) . '">' . $forum['name'] . '</a>';
			}
		}
		// Saved as a chat message, so it stays in the language of the poster's request.
		// strtr() replaces in one pass, so braces in a subject are left alone.
		$text = strtr(lang('plugin/th_chat_threadnotice', $lang_key), array('{thread}' => $vars['thread'], '{forum}' => isset($vars['forum']) ? $vars['forum'] : ''));
		// From the poster; th_chat_discord sends it on unless 'thread' is unticked on its Discord tab.
		THChat::post(array(
			'uid' => $_G['uid'],
			'type' => 'bot',
			'html' => $text,
			'source' => 'thread',
			'ip' => $_G['clientip'],
		));
	}

	// array(checkbox label, checked) when the poster chooses for this form, otherwise null.
	protected static function choice()
	{
		global $_G;
		if (!$_G['uid'] || !self::chat_running()) {
			return null;
		}
		$config = self::config();
		if (!self::forum_enabled($config, $_GET['fid']) || !self::public_forum($_GET['fid'])) {
			return null;
		}
		if ($config['new_thread'] > 1 && $_GET['action'] == 'newthread') {
			return array(lang('plugin/th_chat_threadnotice', 'post_new_thread'), $config['new_thread'] == 2);
		}
		if ($config['edited_thread'] > 1 && $_GET['action'] == 'edit' && DB::result_first("SELECT pid FROM %t WHERE tid=%d AND pid=%d AND position=1", array('forum_post', $_GET['tid'], $_GET['pid']))) {
			return array(lang('plugin/th_chat_threadnotice', 'post_edit_thread'), $config['edited_thread'] == 2);
		}
		return null;
	}

	private static function config()
	{
		global $_G;
		loadcache('plugin');
		return isset($_G['cache']['plugin']['th_chat_threadnotice']) ? $_G['cache']['plugin']['th_chat_threadnotice'] : array();
	}

	private static function chat_running()
	{
		global $_G;
		return in_array('th_chat', (array)$_G['setting']['plugins']['available'], true) && is_file(DISCUZ_PLUGIN('th_chat') . '/class/class_THChat.php');
	}

	// An empty forum list means every forum.
	private static function forum_enabled($config, $fid)
	{
		$forums = isset($config['forums']) ? dunserialize($config['forums']) : array();
		return empty($forums) || (is_array($forums) && in_array($fid, $forums));
	}

	// The chat (and Discord) may be read by anyone: only forums everyone may read, as in th_chat's
	// thread titles (THChatMessage::thread_titles()).
	private static function public_forum($fid)
	{
		$forum = C::t('forum_forum')->fetch_info_by_fid(intval($fid));
		return $forum && $forum['status'] == 1 && empty($forum['password']) && (empty($forum['viewperm']) || strpos("\t" . trim($forum['viewperm']) . "\t", "\t7\t") !== false);
	}

	private static function thread_url($tid)
	{
		global $_G;
		if (is_array($_G['setting']['rewritestatus']) && in_array('forum_viewthread', $_G['setting']['rewritestatus'])) {
			return rewriteoutput('forum_viewthread', 1, '', intval($tid), 1, '', '');
		}
		return 'forum.php?mod=viewthread&tid=' . intval($tid);
	}

	private static function forum_url($fid)
	{
		global $_G;
		if (is_array($_G['setting']['rewritestatus']) && in_array('forum_forumdisplay', $_G['setting']['rewritestatus'])) {
			return rewriteoutput('forum_forumdisplay', 1, '', intval($fid), 1, '');
		}
		return 'forum.php?mod=forumdisplay&fid=' . intval($fid);
	}
}

// The phone theme: the checkbox as a row of its post form, and the same message hook.
class mobileplugin_th_chat_threadnotice_forum extends plugin_th_chat_threadnotice_forum
{
	function post_middle_mobile()
	{
		$choice = self::choice();
		if (!$choice) {
			return '';
		}
		return '<li class="flex-box mli"><div class="flex-3 xg1"><label for="th_chat_threadnotice"><span class="z">' . $choice[0] . '</span></label></div><div class="flex"><span class="y"><input type="checkbox" name="th_chat_threadnotice" id="th_chat_threadnotice" class="pc" value="1"' . ($choice[1] ? ' checked' : '') . '></span></div></li>';
	}
}
