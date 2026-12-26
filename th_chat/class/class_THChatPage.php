<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}
require_once libfile('class/THChatMessage', 'plugin/th_chat');
require_once __DIR__ . '/class_THChatLanguage.php';

// Data for the chat templates (template/chat.htm, template/touch/).
class THChatPage
{
	public static $themes = array('light', 'dark');
	public static $font_sizes = array('12px', '14px', '16px');
	public static $chat_heights = array('300', '350', '400', '450', '500', '550', '600', '650', '700', '750', '800');

	// Whether the current visitor is a guest the chat is hidden from (setting show_to_guests).
	// Guests then see the message for guests instead, or nothing.
	public static function hidden_from_guest($config)
	{
		global $_G;
		return !$_G['uid'] && isset($config['show_to_guests']) && !$config['show_to_guests'];
	}

	// Picture uploads: on in the settings, for members whose group may post pictures on the forum.
	public static function can_upload($config)
	{
		global $_G;
		return $config['allow_images'] && $_G['uid'] && !empty($_G['group']['allowpostimage']);
	}

	// The GIF button (GIF search by KLIPY) for the current visitor: its settings for th_chat.js,
	// or null without a KLIPY key, for guests and for member groups not chosen in gif_groups
	// (none chosen = every group).
	public static function gif_config($config)
	{
		global $_G;
		$key = isset($config['gif_key']) ? trim((string)$config['gif_key']) : '';
		if ($key === '' || !$_G['uid']) {
			return null;
		}
		$groups = isset($config['gif_groups']) ? dunserialize($config['gif_groups']) : array();
		$groups = is_array($groups) ? array_filter(array_map('intval', $groups)) : array();
		if ($groups && !in_array(intval($_G['groupid']), $groups, true)) {
			return null;
		}
		$language = lang('plugin/th_chat');
		return array(
			'key' => $key,
			'filter' => isset($config['gif_filter']) && in_array($config['gif_filter'], array('off', 'low', 'medium', 'high'), true) ? $config['gif_filter'] : 'medium',
			// KLIPY's locale is a country code (th, us, cn, tw).
			'locale' => isset($language['gif_locale']) ? $language['gif_locale'] : 'us',
			// The same ID for the same member every time, without telling KLIPY the member's uid.
			'customer' => substr(md5($_G['config']['security']['authkey'] . '|th_chat_gif|' . $_G['uid']), 0, 20),
		);
	}

	// The member's chat settings, with the forum's defaults for anything unset or invalid.
	public static function settings_with_defaults($uid)
	{
		global $_G;
		loadcache('plugin');
		$config = $_G['cache']['plugin']['th_chat'];
		$settings = THChatMessage::user_settings($uid);
		if (!isset($settings['theme']) || !in_array($settings['theme'], self::$themes, true)) {
			$settings['theme'] = $config['default_theme'];
		}
		if (!isset($settings['font_size']) || !in_array($settings['font_size'], self::$font_sizes, true)) {
			$settings['font_size'] = $config['default_font_size'];
		}
		if (!isset($settings['chat_height']) || !in_array((string)$settings['chat_height'], self::$chat_heights, true)) {
			$settings['chat_height'] = $config['default_chat_height'];
		}
		return $settings;
	}

	// For the links to th_chat.min.js and th_chat.min.css: changes whenever those files do, so a
	// browser never keeps an old copy after an update, even one that keeps the version number.
	public static function asset_version()
	{
		global $_G;
		static $version = null;
		if ($version === null) {
			$static = DISCUZ_PLUGIN('th_chat') . '/static/';
			$files = @filemtime($static . 'js/th_chat.min.js') . '|' . @filemtime($static . 'css/th_chat.min.css');
			$version = (string)$_G['setting']['plugins']['version']['th_chat'] . '.' . substr(md5($files), 0, 8);
		}
		return $version;
	}

	// $card for template/touch/card.htm, the chat's card on the phone theme's forum index: the
	// latest messages of the general room as plain text, how many are online, and the viewer's
	// unread private messages. Read once with the page; the card doesn't poll.
	public static function card($limit = 3)
	{
		global $_G;
		THChatLanguage::prepare();
		loadcache('plugin');
		$config = $_G['cache']['plugin']['th_chat'];
		require_once libfile('class/THChatOnline', 'plugin/th_chat');
		$hidden = self::hidden_from_guest($config);
		$card = array(
			'hidden' => $hidden,
			'guest_message' => $hidden ? trim((string)$config['guest_message']) : '',
			'online' => THChatOnline::count_online($config),
			'unread' => '',
			'messages' => array(),
			// The stylesheet link's ?v= (the template is a {block}: only variables work there).
			'asset' => self::asset_version(),
		);
		if ($hidden) {
			return $card;
		}
		if ($_G['uid']) {
			$unread = intval(DB::result_first("SELECT count(*) FROM %t WHERE `to_uid`=%d AND `unread`=1 AND `deleted`=0", array('th_chat_message', $_G['uid'])));
			if ($unread) {
				$card['unread'] = lang('plugin/th_chat', 'card_unread', array('count' => $unread));
			}
		}
		$messages = new THChatMessage();
		foreach ($messages->fetch_messages($_G['uid'], 0, 0, $limit, true) as $row) {
			if ($row['type'] == 'clear') {
				break; // Nothing before a clear is shown.
			}
			$html = THChatMessage::strip_old_quote((string)$row['html']);
			$html = preg_replace('/<img class="thchat-gif"[^>]*>/i', ' GIF ', $html);
			$html = preg_replace('/<img\b[^>]*>/i', ' ' . lang('plugin/th_chat', 'card_image') . ' ', $html);
			$text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));
			if (mb_strlen($text, 'UTF-8') > 90) {
				$text = rtrim(mb_substr($text, 0, 88, 'UTF-8')) . '…';
			}
			$card['messages'][] = array(
				'uid' => intval($row['uid']),
				'name' => dhtmlspecialchars((string)$row['name']),
				'color' => THChatMessage::safe_color($row['color']),
				'avatar' => !empty($row['as_avatar']) ? (string)$row['as_avatar'] : THChatBot::avatar_of($row['uid']),
				'text' => dhtmlspecialchars($text),
				// Discuz's relative time ("5 minutes ago"), with the full time as its tooltip.
				'time' => dgmdate($row['time'], 'u'),
			);
		}
		$card['messages'] = array_reverse($card['messages']);
		return $card;
	}

	// $chat for template/chat.htm: styles, the editor buttons and the settings for th_chat.js.
	public static function chat()
	{
		global $_G;
		THChatLanguage::prepare();
		loadcache('plugin');
		$config = $_G['cache']['plugin']['th_chat'];
		$chat = array();
		$chat['background_css'] = 'background: #f1f3f6;';
		$chat['dark_background_css'] = '';
		if ($config['background_image']) {
			$url = preg_replace('/["\\\\<>;{}\s]/', '', $config['background_image']);
			$fit = isset($config['background_fit']) && $config['background_fit'] === 'tile'
				? ' background-repeat: repeat; background-position: left top;'
				: ' background-repeat: no-repeat; background-position: center center; background-size: cover;';
			$chat['background_css'] = 'background-color: #f1f3f6; background-image: url("' . $url . '");' . $fit;
			// The dark theme sets its own background colour; keep the picture there too.
			$chat['dark_background_css'] = 'background-image: url("' . $url . '");' . $fit;
		}
		$chat['max_screen_messages'] = max(1, intval($config['initial_messages']));
		// Hidden from this guest: template/chat.htm shows the message for guests instead (if any).
		$chat['hidden'] = self::hidden_from_guest($config);
		$chat['guest_message'] = $chat['hidden'] ? trim((string)$config['guest_message']) : '';
		$chat['max_length'] = $config['max_length'];
		$settings = self::settings_with_defaults($_G['uid']);
		$chat['theme'] = $settings['theme'];
		$chat['font_size'] = $settings['font_size'];
		$chat['chat_height'] = $settings['chat_height'];
		// The ?v= of the stylesheet and script links (template/chat.htm is a {block}).
		$chat['asset'] = self::asset_version();
		$chat['editor'] = '';
		if ($config['allow_bbcode']) {
			$chat['editor'] .= '<a href="javascript:void(0);" title="' . lang('plugin/th_chat', 'editor_bold') . '" class="fbld" onclick="seditor_insertunit(\'thchat-editor-\', \'[b]\', \'[/b]\')">B</a>
		<a href="javascript:void(0);" title="' . lang('plugin/th_chat', 'editor_underline') . '" style="background-position: -40px 0px;" onclick="seditor_insertunit(\'thchat-editor-\', \'[u]\', \'[/u]\')">U</a>
		';
			$chat['editor'] .= '<a href="javascript:void(0);" title="' . lang('plugin/th_chat', 'editor_color') . '" class="fclr" id="thchat-editor-forecolor" onclick="showColorBox(this.id, 2, \'thchat-editor-\');doane(event)">Color</a>
		';
		}
		if ($config['allow_images']) {
			$chat['editor'] .= '<a id="thchat-editor-img" href="javascript:void(0);" title="' . lang('plugin/th_chat', 'editor_image') . '" class="fmg" onclick="seditor_insertunit(\'thchat-editor-\', \'[img]\', \'[/img]\')">Image</a>
		';
		}
		if ($config['allow_bbcode']) {
			$chat['editor'] .= '<a id="thchat-editor-url" href="javascript:void(0);" title="' . lang('plugin/th_chat', 'editor_link') . '" class="flnk" onclick="seditor_menu(\'thchat-editor-\', \'url\')">Link</a>
		';
		}
		if ($config['allow_smilies']) {
			$chat['editor'] .= '<a href="javascript:void(0);" class="fsml" id="thchat-editor-sml" title="' . lang('plugin/th_chat', 'editor_smilies') . '" onclick="showMenu({\'ctrlid\':this.id,\'evt\':\'click\',\'layer\':2});return false;">Smilies</a>
		';
		}
		if ($config['allow_custom_bbcode']) {
			$chat['editor'] .= '<a id="thchat-editor-quote" href="javascript:void(0);" title="' . lang('plugin/th_chat', 'editor_quote') . '" class="fqt" onclick="seditor_menu(\'thchat-editor-\', \'quote\')">Quote</a>
		';
			$chat['editor'] .= '<a id="thchat-editor-code" href="javascript:void(0);" title="' . lang('plugin/th_chat', 'editor_code') . '" class="fcd" onclick="seditor_menu(\'thchat-editor-\', \'code\')">Code</a>
		';
			$chat['editor'] .= '<a id="thchat-editor-at" href="javascript:void(0);" title="@" class="fat" onclick="seditor_menu(\'thchat-editor-\', \'at\')">At</a>
		';
		}
		if ($config['allow_media']) {
			$chat['editor'] .= '<a id="thchat-editor-audio" class="thchat-editor-icon" href="javascript:void(0);" style="background: url(static/image/editor/editor.gif) no-repeat;
		background-position: -220px -20px;" title="' . lang('plugin/th_chat', 'editor_audio') . '" onclick="seditor_insertunit(\'thchat-editor-\', \'[audio]\', \'[/audio]\')">Audio</a>
		<a id="thchat-editor-video" class="thchat-editor-icon" href="javascript:void(0);" style="background: url(static/image/editor/editor.gif) no-repeat;
		background-position: -240px -20px;" title="' . lang('plugin/th_chat', 'editor_video') . '" onclick="seditor_insertunit(\'thchat-editor-\', \'[media]\', \'[/media]\')">Video</a>
		<a id="thchat-editor-flash" class="thchat-editor-icon" href="javascript:void(0);" style="
		background: url(static/image/editor/editor.gif) no-repeat;
		background-position: -260px -20px;" title="' . lang('plugin/th_chat', 'editor_flash') . '" onclick="seditor_insertunit(\'thchat-editor-\', \'[flash]\', \'[/flash]\')">Flash</a>
		';
		}
		if ($config['allow_custom_bbcode']) {
			loadcache('bbcodes_display');
			$bbcodes = isset($_G['cache']['bbcodes_display'][$_G['groupid']]) ? $_G['cache']['bbcodes_display'][$_G['groupid']] : array();
			foreach ($bbcodes as $tag => $bbcode) {
				$chat['editor'] .= '<a id="thchat-editor-' . $tag . '" class="thchat-editor-icon" href="javascript:void(0);" style="
			background: url(' . $bbcode['icon'] . ') no-repeat;" title="' . $tag . '" onclick="seditor_insertunit(\'thchat-editor-\', \'[' . $tag . ']\', \'[/' . $tag . ']\')">' . $tag . '</a>';
			}
		}
		// The phone theme (Discuz's touch templates) has no seditor.js or colour box, so its
		// formatting bar only wraps the text in BBCode tags: array(label, title, open tag, close tag).
		$chat['mobile_tools'] = array();
		if ($config['allow_bbcode']) {
			$chat['mobile_tools'][] = array('B', lang('plugin/th_chat', 'editor_bold'), '[b]', '[/b]');
			$chat['mobile_tools'][] = array('U', lang('plugin/th_chat', 'editor_underline'), '[u]', '[/u]');
			$chat['mobile_tools'][] = array('🔗', lang('plugin/th_chat', 'editor_link'), '[url]', '[/url]');
		}
		if ($config['allow_images']) {
			$chat['mobile_tools'][] = array('🖼', lang('plugin/th_chat', 'editor_image'), '[img]', '[/img]');
		}
		if ($config['allow_custom_bbcode']) {
			$chat['mobile_tools'][] = array('❝', lang('plugin/th_chat', 'editor_quote'), '[quote]', '[/quote]');
			$chat['mobile_tools'][] = array('</>', lang('plugin/th_chat', 'editor_code'), '[code]', '[/code]');
		}
		if ($config['allow_media']) {
			$chat['mobile_tools'][] = array('♪', lang('plugin/th_chat', 'editor_audio'), '[audio]', '[/audio]');
			$chat['mobile_tools'][] = array('▶', lang('plugin/th_chat', 'editor_video'), '[media]', '[/media]');
		}
		foreach ($chat['mobile_tools'] as $i => $tool) {
			$chat['mobile_tools'][$i] = array_map('dhtmlspecialchars', $tool);
		}
		$chat['gif'] = self::gif_config($config);
		$chat['formhash'] = formhash();
		$chat['uid'] = intval($_G['uid']);
		$chat['can_upload'] = self::can_upload($config);
		$chat['is_site_mod'] = in_array($_G['adminid'], array(1, 2));
		// Texts for th_chat.js: the js_ keys of the language file, without the prefix. The language
		// follows the visitor's forum language (Discuz! language switch), like the rest of the page.
		$language = lang('plugin/th_chat');
		$js_texts = array();
		foreach ($language as $key => $value) {
			if (strpos($key, 'js_') === 0) {
				$js_texts[substr($key, 3)] = $value;
			}
		}
		$language += array('emoji_locale' => 'th');
		// The forum's date and time formats and the viewer's timezone, as dgmdate() uses them.
		$offset = getglobal('member/timeoffset');
		if ($offset == 9999 || $offset === null || $offset === '') {
			$offset = getglobal('setting/timeoffset');
		}
		// Add-ons' slash commands this visitor may use (class_THChat.php).
		require_once libfile('class/THChat', 'plugin/th_chat');
		$addon_commands = array();
		foreach (THChat::commands() as $name => $command) {
			$addon_commands[] = array('name' => $name, 'usage' => (string)$command['usage'], 'description' => (string)$command['description']);
		}
		$addon_settings = $_G['uid'] ? THChat::addon_settings($_G['uid']) : array();
		$chat['js'] = json_encode(array(
			'maxScreenMessages' => $chat['max_screen_messages'],
			'chatHeight' => intval($chat['chat_height']),
			'theme' => $chat['theme'],
			'settings' => array(
				'sound_general' => empty($settings['sound_general']) ? 0 : 1,
				'sound_private' => empty($settings['sound_private']) ? 0 : 1,
				'theme' => $chat['theme'],
				'font_size' => (string)$chat['font_size'],
				'chat_height' => (string)$chat['chat_height'],
			) + self::addon_setting_values($addon_settings, $settings),
			// The add-ons' parts of the settings popover; their values are in 'settings' too, as
			// addon:<identifier>:<key>.
			'addonSettings' => self::addon_settings_js($addon_settings),
			'messageMenu' => $_G['uid'] ? THChat::message_menu($_G['uid']) : array(),
			// What the forum's settings make the default, shown as such in the popover.
			'settingDefaults' => array(
				'theme' => (string)$config['default_theme'],
				'font_size' => (string)$config['default_font_size'],
				'chat_height' => (string)$config['default_chat_height'],
			),
			'formhash' => $chat['formhash'],
			'uid' => $chat['uid'],
			// Moderators also get the moderator slash commands (the server checks again).
			'isMod' => in_array($_G['adminid'], array(1, 2, 3)),
			// Admins and super moderators also edit the notice and clear the chat.
			'isSiteMod' => $chat['is_site_mod'],
			'mobile' => defined('IN_MOBILE'),
			'addonCommands' => $addon_commands,
			'gif' => $chat['gif'],
			// The notification sound. Members turn it on or off in the chat settings.
			'sound' => 'source/plugin/th_chat/static/sounds/msn.mp3',
			// Shown until the chat knows a member's avatar (X5 has no uc_server/ fallback).
			'noAvatar' => avatar(0, 'small', 1),
			'dateFormat' => array(
				'date' => (string)(getglobal('setting/dateformat') ?: 'Y-n-j'),
				'time' => (string)(getglobal('setting/timeformat') ?: 'H:i'),
				'offset' => floatval($offset),
			),
			'version' => (string)getglobal('setting/plugins/version/th_chat'),
			'emojiLocale' => $language['emoji_locale'],
			'emojiPicker' => isset($language['emoji_picker']) ? $language['emoji_picker'] : null,
			'lang' => $js_texts,
		), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		return $chat;
	}

	// The add-ons' settings groups for th_chat.js: array of array('id', 'title', 'note', 'link',
	// 'rows' => array of array('name', 'label', 'choices' => array of array('value', 'label'))).
	private static function addon_settings_js($addon_settings)
	{
		$groups = array();
		foreach ($addon_settings as $identifier => $group) {
			$rows = array();
			foreach ($group['rows'] as $key => $row) {
				$choices = array();
				foreach ($row['choices'] as $value => $label) {
					$choices[] = array('value' => (string)$value, 'label' => $label);
				}
				$rows[] = array('name' => THChat::setting_name($identifier, $key), 'label' => $row['label'], 'choices' => $choices);
			}
			$groups[] = array('id' => $identifier, 'title' => $group['title'], 'note' => $group['note'], 'link' => $group['link'], 'rows' => $rows);
		}
		return $groups;
	}

	// The member's values of the add-ons' settings, addon:<identifier>:<key> => value.
	private static function addon_setting_values($addon_settings, $settings)
	{
		$values = array();
		foreach ($addon_settings as $identifier => $group) {
			foreach ($group['rows'] as $key => $row) {
				$value = isset($settings['addons'][$identifier][$key]) ? (string)$settings['addons'][$identifier][$key] : $row['default'];
				$values[THChat::setting_name($identifier, $key)] = isset($row['choices'][$value]) ? $value : $row['default'];
			}
		}
		return $values;
	}
}
