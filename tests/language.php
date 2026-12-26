<?php
// php tests/language.php ../DiscuzX/upload   (no database required)
define('IN_DISCUZ', true);
define('CHARSET', 'UTF-8');
$root = $argv[1] ?? __DIR__ . '/../../DiscuzX/upload';
require $root . '/source/function/function_core.php';
require $root . '/source/class/class_template.php';
require __DIR__ . '/../th_chat/class/class_THChatLanguage.php';

class table_common_syscache
{
	public static function t() { return new self; }
	public function fetch_all_syscache($keys, $force) { return array_fill_keys($keys, array()); }
}

function check($ok, $label)
{
	if (!$ok) {
		throw new RuntimeException($label);
	}
	echo "ok - $label\n";
}

$_G = array('groupid' => 1, 'config' => array('lang' => 'TH_UTF8'), 'lang' => array('template' => array()),
	'cache' => array('pluginlanguage_system' => array()));
loadcache(array('pluginlanguage_template', 'pluginlanguage_script'));
$_G['cache']['pluginlanguage_template']['th_chat'] = array();
$_G['cache']['pluginlanguage_script']['th_chat'] = array();
check((new template)->languagevar('th_chat:online ') === '!online!' && !lang('plugin/th_chat'),
	'empty Discuz caches reproduce the broken labels');
THChatLanguage::prepare();
$tpl = new template;
check($tpl->languagevar('th_chat:online ') === 'ออนไลน์' && $tpl->languagevar('th_chat:private ') === 'ส่วนตัว'
	&& str_starts_with($tpl->languagevar('th_chat:input_placeholder '), 'พิมพ์ข้อความ')
	&& lang('plugin/th_chat', 'js_tag_alert') === 'แจ้งเตือน', 'Thai labels and JavaScript');
$_G['i18n'] = 'EN_UTF8';
THChatLanguage::prepare();
check(lang('plugin/th_chat', 'js_tag_alert') === 'Notice', 'visitor language');
$texts = THChatLanguage::install(array());
check($texts['default_notice'] === 'ยินดีต้อนรับสู่ห้องแชท' && str_starts_with($texts['welcome_message'], $texts['default_notice']),
	'empty installer language uses the forum default');
check(THChatLanguage::install(array('default_notice' => 'custom'))['default_notice'] === 'custom', 'custom install text');
unset($_G['i18n']);
foreach (array('TH_UTF8', 'SC_UTF8', 'TC_UTF8', 'EN_UTF8', 'th-TH', 'unknown') as $locale) {
	$_G['config']['lang'] = $locale;
	$_G['cache']['pluginlanguage_script'] = $_G['cache']['pluginlanguage_template'] = array();
	THChatLanguage::prepare(false);
	check(lang('plugin/th_chat', 'js_tag_alert') !== 'th_chat:js_tag_alert' && !$_G['cache']['pluginlanguage_template'], "$locale API");
	THChatLanguage::prepare();
	check((new template)->languagevar('th_chat:input_placeholder_mobile ') !== '!input_placeholder_mobile!', "$locale mobile");
}
