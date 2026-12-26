<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

class THChatLanguage
{
	// Use the forum default for stored messages, the visitor's language for the UI.
	private static function bundled($visitor)
	{
		global $_G;
		$locales = array($visitor ? ($_G['i18n'] ?? '') : '', currentlang(),
			defined('DISCUZ_LANG') ? DISCUZ_LANG : '', $_G['config']['output']['language'] ?? '', 'EN_UTF8');
		foreach ($locales as $locale) {
			$code = strtoupper(str_replace('-', '_', (string)$locale));
			$code = match ($code) {
				'TH', 'TH_TH' => 'TH_UTF8',
				'EN', 'EN_US', 'EN_GB' => 'EN_UTF8',
				'ZH_CN' => 'SC_UTF8',
				'ZH_TW' => 'TC_UTF8',
				default => $code,
			};
			if (!in_array($code, array('TH_UTF8', 'EN_UTF8', 'SC_UTF8', 'TC_UTF8'), true)) {
				continue;
			}
			$file = __DIR__ . '/../i18n/' . $code . '/lang_plugin.php';
			if (is_readable($file)) {
				require $file;
				return array('script' => $scriptlang['th_chat'], 'template' => $templatelang['th_chat'],
					'install' => $installlang['th_chat']);
			}
		}
		return array();
	}

	public static function install($texts)
	{
		return (is_array($texts) ? $texts : array()) + (self::bundled(false)['install'] ?? array());
	}

	// Discuz normally reads only the shared caches. Fill gaps for this request only.
	public static function prepare($templates = true)
	{
		global $_G;
		$types = $templates ? array('script', 'template') : array('script');
		$direct = !empty($_G['i18n']) || !empty($_G['config']['plugindeveloper']);
		$pack = null;
		foreach ($types as $type) {
			$key = 'pluginlanguage_' . $type;
			if (!$direct) {
				loadcache($key);
			}
			$current = (array)($_G['cache'][$key]['th_chat'] ?? array());
			$ready = $type === 'script' ? isset($current['js_tag_alert'])
				: isset($current['online'], $current['private'], $current['input_placeholder'], $current['input_placeholder_mobile']);
			if (!$direct && $ready) {
				continue;
			}
			$pack ??= self::bundled(true);
			if (isset($pack[$type])) {
				$_G['cache'][$key]['th_chat'] = $direct ? $pack[$type] : $current + $pack[$type];
			}
		}
	}
}
