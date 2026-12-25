<?php
if (!defined('IN_DISCUZ')) {
    exit('Access Denied');
}

$fromversion = (string)$_GET['fromversion'];

if (version_compare($fromversion, '1.11', '<=')) {
    $sql = <<<EOF
ALTER TABLE  `pre_newz_data` CHANGE  `icon`  `icon` MEDIUMTEXT NOT NULL;
ALTER TABLE  `pre_newz_nick` ADD  `sound_1` INT(1) NOT NULL DEFAULT 0, ADD  `sound_2` INT(1) NOT NULL DEFAULT 1;
EOF;
    runquery($sql);
}
if (version_compare($fromversion, '2.10', '<=')) {
    $sql = <<<EOF
ALTER TABLE  `pre_newz_nick` CHANGE  `point_total`  `point_total` SMALLINT(3) NOT NULL DEFAULT 0;
EOF;
    runquery($sql);
}

if (version_compare($fromversion, '2.15', '<=')) {
    $sql = <<<EOF
ALTER TABLE `pre_newz_nick` DROP `name`;
ALTER TABLE `pre_newz_data` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE `pre_newz_nick` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
EOF;
    runquery($sql);
}

if (version_compare($fromversion, '2.19', '<')) {
    $sql = <<<EOF
ALTER TABLE `pre_newz_nick` ADD `ban` INT(10) UNSIGNED NOT NULL DEFAULT '0' AFTER `sound_2`;
ALTER TABLE `pre_newz_nick` DROP `point_time`, DROP `point_total`;
EOF;
    runquery($sql);
}

if (version_compare($fromversion, '2.21', '<=')) {
    DB::query("ALTER TABLE `pre_newz_data` RENAME `" . DB::table('newz_data') . "`;");
    DB::query("ALTER TABLE `pre_newz_nick` RENAME `" . DB::table('newz_nick') . "`;");
    DB::query("ALTER TABLE `" . DB::table('newz_data') . "` ENGINE=InnoDB;");
    DB::query("ALTER TABLE `" . DB::table('newz_nick') . "` ENGINE=InnoDB;");
}

if (version_compare($fromversion, '2.22', '<=')) {
    DB::query("ALTER TABLE `" . DB::table('newz_nick') . "` DROP `time`;");
}

if (version_compare($fromversion, '3.0.0', '<=')) {
    DB::query("ALTER TABLE `" . DB::table('newz_data') . "` ADD `unread` INT(1) NOT NULL DEFAULT 0 AFTER `ip`;");
}

if (version_compare($fromversion, '3.0.1', '<=')) {
    DB::query("ALTER TABLE `" . DB::table('newz_nick') . "` ADD `setting` TEXT NOT NULL AFTER `sound_2`;");
    $query = DB::query("SELECT * FROM " . DB::table('newz_nick'));
    while ($row = DB::fetch($query)) {
        DB::update('newz_nick', array(
            'setting' =>
            json_encode(
                array(
                    'sound_general' => $row['sound_1'],
                    'sound_private' => $row['sound_2']
                )
            )
        ), DB::field('uid', $row['uid']));
    }
    DB::query("ALTER TABLE `" . DB::table('newz_nick') . "` DROP `total`, DROP `sound_1`, DROP `sound_2`;");
}

if (version_compare($fromversion, '5.0.0', '<')) {
    // 5.0.0 moves newz_data/newz_nick to th_chat_message/th_chat_user (see class_THChatSchema.php).
    require_once libfile('class/THChatSchema', 'plugin/th_chat');
    THChatSchema::migrate_from_3();
    // Upload folders written by older versions get an index file so they can't be listed.
    $upload_dir = DISCUZ_ROOT . './source/plugin/th_chat/img_up';
    if (is_dir($upload_dir) && !is_file($upload_dir . '/index.htm')) {
        @touch($upload_dir . '/index.htm');
    }
}

// New tables and columns of this version; safe to run on every upgrade.
require_once libfile('class/THChatSchema', 'plugin/th_chat');
THChatSchema::create_tables();
// Messages saved by older versions get the current markup (classes, mention links).
THChatSchema::migrate_message_html();

$plugin = C::t('common_plugin')->fetch_by_identifier('th_chat');
if ($plugin) {
    // 5.0.0 renamed most settings. upgrade_check.php saved their values before Discuz deleted
    // the old names; put them in the new ones.
    $settings_changed = THChatSchema::restore_renamed_settings($plugin['pluginid']);
    if ($settings_changed) {
        include_once libfile('function/cache');
        updatecache('plugin');
    }
}

// Files of older versions are still there after uploading this version over them.
THChatSchema::remove_obsolete_files();
// The DIY block of 3.x was uploaded outside the plugin folder; it showed everyone the admin's copy of the chat.
$th_chat_block = DISCUZ_ROOT . './source/class/block/html/block_thchat.php';
if (is_file($th_chat_block) && strpos((string)@file_get_contents($th_chat_block), 'class block_thchat') !== false) {
    @unlink($th_chat_block);
}
unset($th_chat_block);
// 5.0.0 development builds had the Discord bridge's cron here; it is the th_chat_discord plugin now.
DB::delete('common_cron', DB::field('filename', 'th_chat:cron_th_chat_discord.php'));

$finish = true;
