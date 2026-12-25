emoji-picker-element 1.29.1 and emoji-picker-element-data 1.8.0, both Apache-2.0 (the data comes from Unicode CLDR and Emojibase).
To update: npm pack emoji-picker-element@<ver> emoji-picker-element-data@<ver>, then copy picker.js and database.js, and th/cldr/data.json -> th.json, en/emojibase/data.json -> en.json, zh/cldr/data.json -> zh.json, zh-hant/cldr/data.json -> zh-hant.json.
The picker's labels are not imported from the package: they are in i18n/<LANG>/lang_plugin.php ('emoji_picker'); the Simplified Chinese ones are copied from its i18n/zh_CN.js.
