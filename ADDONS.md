# Writing a 2th Chat add-on

2th Chat (`th_chat`, 5.0.0 or later) can be extended by other Discuz! plugins without changing the chat itself. An add-on can:

- **post** messages to the general chat or as private messages (bots, notices, bridges);
- **react** to what happens in the chat: messages sent, edited or deleted, and the chat checking for new messages;
- add **slash commands** to the `/` list and to `/help`;
- give its messages a **label**, shown above the time like "Bot" (for example "Discord" or "New member").

Three add-ons in this repository are working examples:

| Add-on | What it shows |
|---|---|
| [`th_chat_newmember/`](th_chat_newmember/) | The smallest useful add-on: a Discuz hook posts a notice and `sources()` labels it. |
| [`th_chat_threadnotice/`](th_chat_threadnotice/) | Notices of new and edited threads: a field in the post form (desktop and phone themes), settings, and settings carried over from an older version. |
| [`th_chat_discord/`](th_chat_discord/) | A full bridge: every event, slow work after the response, its own settings, cron, tables and admin page. It also sends every other add-on's messages on (with a checklist of add-ons to leave out). |

The API itself is [`th_chat/class/class_THChat.php`](th_chat/class/class_THChat.php); its header comment is the short reference.

## How the chat finds an add-on

An add-on is an ordinary Discuz plugin. It needs one extra file in its folder, **`th_chat_addon.php`**, that defines the class **`th_chat_addon_<plugin identifier>`**:

```
source/plugin/my_addon/
├── discuz_plugin_my_addon.json   the plugin's manifest, as for any plugin
├── th_chat_addon.php             class th_chat_addon_my_addon
├── install.php                   checks that th_chat 5.0.0+ is installed
└── i18n/<LANG>/lang_plugin.php   its texts (TH_UTF8, EN_UTF8, SC_UTF8, TC_UTF8)
```

While the plugin is **enabled**, the chat loads that file when it needs add-ons (it reads `$_G['setting']['plugins']['available']`). When an admin disables or uninstalls the plugin, it stops being loaded; there is nothing to register or unregister.

Every method of the class is optional, and all of them are `public static`.

## A minimal add-on

`th_chat_addon.php` of a plugin `th_chat_dice` that adds `/roll`:

```php
<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

class th_chat_addon_th_chat_dice
{
	public static function commands()
	{
		return array(
			'roll' => array(
				'usage' => ' [sides]',
				'description' => lang('plugin/th_chat_dice', 'roll_description'),
				'run' => array(__CLASS__, 'roll'),
			),
		);
	}

	public static function roll($arguments, $context)
	{
		$sides = max(2, min(1000, intval($arguments) ?: 6));
		$result = THChat::post(array(
			'uid' => $context['uid'],
			'to_uid' => $context['to_uid'],
			'type' => 'bot',
			'text' => lang('plugin/th_chat_dice', 'rolled', array('n' => mt_rand(1, $sides), 'sides' => $sides)),
			'source' => 'dice',
		));
		return is_array($result) ? $result : array();
	}

	public static function sources()
	{
		return array('dice' => array('label' => lang('plugin/th_chat_dice', 'label'), 'color' => '#8e24aa'));
	}
}
```

That is the whole integration: `/roll` now shows in the command list for members, the server runs it, and the result is posted with a purple "Dice" label.

## Posting: `THChat::post($message)`

Posts one message and returns its **id**, or **`array('error' => text)`** when it was refused.

| Key | Meaning |
|---|---|
| `uid` | **Required.** The author: a member, or a member account made for a bot. The message shows that member's name and avatar. |
| `to_uid` | `0` (default) for the general chat, or a member's uid for a private message (it starts unread). |
| `type` | `message` (default), `bot` or `alert`. Decides the default label ("Bot", "Notice"). |
| `source` | Your add-on's name: letters, digits and `_`, up to 10 characters (cleaned to that), but not `chat`. Shown with your `sources()` label. |
| `text` | BBCode. Treated like a typed message: the **word filter of the author's member group**, the chat's BBCode settings, and `@username` mention links. |
| `html` | Instead of `text`: finished HTML, saved as it is. **Escape everything you didn't write yourself** (`dhtmlspecialchars()`). |
| `raw` | With `html`: the original text, kept with the message. |
| `forum_only` | `true`: bridges never send this message outside the forum (see [Bridges](#bridges)). |
| `reply_id` | A chat message this one replies to: shown as a reply to it, drawn from the original as it is now. Give `reply_uid` too (its author), so they are notified. |
| `time`, `reply_uid`, `ip` | Optional. |

Notes:

- A post runs the chat's retention clean-up and tells every add-on (`on_message`), like a typed message.
- Messages with a `source` **can't be edited** in the chat, since the edit wouldn't reach where they came from. Moderators can still delete them.
- `post()` doesn't check chat bans. If your add-on posts on behalf of members, check `THChatMessage::is_banned($uid, $groupid)` yourself (the Discord bridge does).
- Errors come back as text in the forum's language, ready to show.

## Events

The chat calls these after it has saved a change. `$message` is the `th_chat_message` row (see the table below).

| Method | When |
|---|---|
| `on_message($message)` | A message was saved: typed in the chat, a command's announcement (`alert`), a notice change (`notice`), a clear (`clear`), or **any add-on's post, yours included** (a thread notice is `bot` with the source `thread`). |
| `on_edit($message)` | A message was edited (the row has the new text). |
| `on_delete($message)` | A moderator deleted a message (`deleted` is 1). |
| `on_poll($uid)` | An open chat checked for new messages (every few seconds per open chat; `$uid` 0 = guest). Use it for "check now and then" work, rate-limited by yourself. |

One hook runs **before** a message is saved: `before_message($message)`, with `$message` = `array('uid', 'to_uid', 'text', 'reply_id')` (`text` as typed). Return nothing to let the message through. To take it, return `array('info' => text)`: the message isn't saved and the member sees the text, so a quiz answer can count without others seeing it. `array('error' => text)` refuses it. The first add-on that takes a message wins. It runs only for members' new messages typed in the chat: not for edits, the notice, GIFs, slash commands or `THChat::post()`.

**Two rules:**

1. **Be quick.** Events run inside the chat's request. Anything slow, such as HTTP calls, goes to `THChat::defer()`.
2. **Don't answer yourself.** `on_message` also fires for your own posts. Check `$message['source']` before reacting, or a bot can end up answering itself forever.

The row (`th_chat_message`):

| Column | Meaning |
|---|---|
| `id`, `seq` | Message id; change number (internal). |
| `uid`, `to_uid` | Author; `0` = general chat, otherwise the receiver of a private message. |
| `type` | `message`, `alert`, `bot`, `notice` or `clear`. |
| `html`, `raw` | The message as HTML; what was typed (BBCode), or `NULL`. Replies from before 5.0.0 kept a copy of the original in `html` inside `[quota]...[/quota]`; `THChatMessage::strip_old_quote()` removes it. |
| `reply_id`, `reply_part`, `reply_uid` | The message this one replies to (0 = none), the part of it replied to (`''` = all of it), and its author. `THChatMessage::excerpt($html)` gives a message as one line of text. |
| `source` | `''` = posted in the chat, otherwise the add-on that posted it. |
| `forum_only` | The add-on asked for this message to stay in the forum. |
| `time`, `edit_time`, `edit_uid` | When it was posted or edited, and by whom. |
| `deleted`, `unread` | Deleted by a moderator; private message not opened yet. |

## Slash commands: `commands()`

Return `name => command`. Names are lowercase letters, digits and `_` (up to 20, starting with a letter). The chat's own commands (`msg ban unban notice clear help`) can't be taken, and the first add-on to use a name keeps it.

| Key | Meaning |
|---|---|
| `run` | **Required.** `callable($arguments, $context)`. `$arguments` is the text after the name; `$context` has `uid` (who typed it) and `to_uid` (the private chat it was typed in, 0 = general chat). |
| `access` | `all`, `member` (default), `mod` (admins, super moderators, section moderators) or `site_mod` (admins and super moderators). |
| `usage` | The arguments as shown after the name, e.g. `' @user [text]'`. |
| `description` | One line for the `/` list and `/help`, in the visitor's language (use `lang()`). |

`run` returns:

- `array('error' => text)` to refuse the command; the text goes back in the message box so the user can fix it;
- `array('info' => text)` to tell the user something (a short note above the message box);
- nothing (or an empty array) when it's done.

The command posts with `THChat::post()` itself. Only members who may use a command see it, and the server checks `access` again when it runs. The list is built when the chat page loads, so a newly enabled add-on's commands show after a reload.

## Labels: `sources()`

```php
public static function sources()
{
	return array('dice' => array('label' => lang('plugin/th_chat_dice', 'label'), 'color' => '#8e24aa'));
}
```

Messages posted with that `source` show the label in that colour instead of "Bot". "Notice" (`alert`) labels stay as they are.

A source can also have an `'icon'`: an image in your plugin's folder (`source/plugin/<yours>/...`, svg, png, gif or webp) or an `https://` URL. It marks your members in the online list (see `online()`).

## After members' names: `badges($uids)`

```php
public static function badges($uids)
{
	// uid => any HTML, for the members in $uids that you have something for.
	return array(2 => '<img src="source/plugin/th_chat_dice/static/d6.svg" alt="" title="Dice champion" />');
}
```

Shown after the member's name in chat messages, the online list, the private-chat list, the private chat's title and the member menu, inside `<span class="thchat-badge" data-addon="your_id">`. It is any HTML: an icon, a `title` tooltip, a link, your own CSS classes. It is shown as you give it, so escape anything members typed (`dhtmlspecialchars()`). It's called with the members of every answer the chat gets (every few seconds), so one query for all of `$uids`, no requests to other services. th_chat_discord puts the Discord icon after linked members' names.

## The member menu: `member_menu($uid, $viewer)`

```php
public static function member_menu($uid, $viewer)
{
	$member = getuserbyuid($uid);
	$name = $member ? $member['username'] : '';
	return array(
		array('label' => 'Dice stats', 'url' => 'plugin.php?id=th_chat_dice:stats&uid=' . $uid, 'new_tab' => true),
		array('label' => 'Roll for them', 'command' => 'roll @' . $name, 'icon' => 'source/plugin/th_chat_dice/static/d6.svg'),
		array('html' => '<div class="dice-score">Score: 42</div>'),
	);
}
```

Items for the menu that opens from a member's name or picture (`$viewer` is who opened it; it's their own menu when `$uid == $viewer`):

- `url`: a link (`https://`, a forum page like `home.php?...`, or `/...`); `new_tab` opens it in a new tab.
- `command`: a button that runs one of your slash commands (`commands()`), with its arguments, exactly as if the viewer typed `/roll @name`. Your command checks who may run it.
- `html`: your own HTML, shown as you give it.

`icon` is an image URL like a source's icon. th_chat_discord adds "Link Discord" to your own menu while you haven't.

## Settings for members: `settings($uid)`

```php
public static function settings($uid)
{
	return array(
		'title' => lang('plugin/th_chat_dice', 'settings_title'),
		'note' => '',                                  // optional line under the title
		'link' => array('home.php?mod=spacecp', 'Go'), // optional link under it
		'rows' => array(
			array('key' => 'loud', 'label' => 'Loud dice', 'choices' => array('1' => 'On', '0' => 'Off'), 'default' => '0'),
		),
	);
}

// Elsewhere: the member's choice, or the default.
$loud = THChat::user_setting($uid, 'th_chat_dice', 'loud', '0') === '1';
```

Your rows show under your title in the chat's settings panel (desktop and phone), and are saved with the member's chat settings as they are picked. Only the choices you list are kept. Return nothing to show nothing for that member (for example while your feature is switched off). th_chat_discord uses it for "notify me on Discord".

A link to `plugin.php?id=th_chat:chat_full#private-<uid>` opens the chat at the private chat with that member, which is handy in notifications.

## Bots: `bots()` and `bot_message()`

```php
public static function bots()
{
	return array('dice' => array(
		'name' => 'DiceBot',                                 // no spaces, so it can be @mentioned
		'avatar' => 'source/plugin/th_chat_dice/static/bot.png',
		'color' => '#8e24aa',
		'about' => 'Rolls dice for you',                     // shown as its group
		'online' => true,                                    // always in the online list
	));
}

public static function bot_message($key, $message)
{
	// A member wrote to the bot: a private message to it, or @DiceBot in the general chat.
	THChat::post(array(
		'bot' => $key,
		'to_uid' => $message['to_uid'] ? $message['uid'] : 0, // answer where it was asked
		'text' => 'You rolled ' . mt_rand(1, 6),
	));
}
```

A bot needs no forum account. It posts with `'bot' => key` instead of `'uid'`, in the general chat or privately to a member (`to_uid`). It gets its own member number (`THChat::bot_uid($key)`, above every real member's), so members can open a private chat with it, @mention it, and see it in the private-chat list, with a BOT tag after its name. Its member menu offers only a private chat and @. Set `'online' => false` to keep it out of the online list.

A bot can also post **for someone** without a forum account, like a Discord user who hasn't linked one:

```php
THChat::post(array(
	'bot' => 'mybridge',
	'as' => array('name' => 'Stranger', 'avatar' => 'https://example.com/stranger.png'),
	'text' => 'hello from the other side',
));
```

The message shows their name and picture, with your bot's picture after the name ("sent via ..."), or a bot icon when your bot has none. Use a bot only for what your add-on says itself or brings in from elsewhere: when a member did something (posted a thread, joined), post as that member.

`bot_message()` gets what members write to your bot, never what bots write (so two bots can't talk forever). Answer quickly; slow work, like asking another service, goes to `THChat::defer()`. Keys are shared by all add-ons: the first to register one keeps it. A bot's name, picture and colour follow your `bots()` as they change; its old messages keep it after your add-on is removed.

## Members online elsewhere: `online()`

```php
public static function online()
{
	// uid => array('source' => one of your sources, 'status' => 'online', 'idle' or 'dnd')
	return array(2 => array('source' => 'mybridge', 'status' => 'idle'));
}
```

Members you list are shown in the chat's online list, and counted in its total, although they aren't on the chat page: a bridge's members who are online on the other side. They get your source's icon after their name and a status dot on their picture. A member who is on the chat page anyway is shown as usual. It's called for every online list (every 15 seconds per open chat), so read what you saved earlier; don't ask another service from here.

## The message menu and tags under messages: `message_menu($viewer)`, `message_tags($ids)`

`message_menu($viewer)` adds items to the menu of members' messages (⋯, right-click, the bar under a tapped message): `array('label' => '💖 Thanks', 'command' => 'thanks #{id}', 'icon' => 'source/plugin/x/static/heart.svg', 'own' => false)`. The chat asks once when the page loads; `{id}` and `{uid}` in the command become the message's id and author, and choosing the item runs your slash command. They show on members' messages only, and on the viewer's own messages only with `'own' => true`. Your command checks everything again: the menu is only a shortcut.

`message_tags($ids)` returns HTML to show under messages, `array(id => html)`, such as `'💖 3'`. It is called with the messages of every answer of the chat, so it must be one quick query. When a message's tag changes, call `THChat::refresh_message($id)`: open chats fetch the message again and draw the new tag.

A member-menu item can also put text in the message box for the member to finish, instead of running a command: `array('label' => 'Tip…', 'fill' => '/tip @alice ')`.

## Telling the sender: `THChat::tell($text)`

While the chat handles a member's own message (your `on_message`, `before_message`) or one of your commands, `THChat::tell('+5 credits for checking in')` shows that member a short note in the toast of the chat's answer to their send. Nobody else sees it. Outside such a request (a cron, a page, a message from a bridge) it does nothing, so call it only when `$message['uid']` is the member of the request (`$_G['uid']`).

## After the response: `THChat::defer($callable, $args)`

Runs `call_user_func_array($callable, $args)` when the request ends, **after the browser has its answer**, so the chat never waits for your add-on. Jobs run in order; a failing job is logged and the next one still runs.

`THChat::response_released()` says whether that worked: `true`, or `false` on servers where the browser may still be waiting. In that case keep your timeouts short (the Discord bridge uses 3 seconds instead of 10).

## Errors

An exception from any add-on method is caught and written to PHP's error log as `th_chat add-on <identifier>::<method>: ...`. The chat carries on. A failing command answers "The /name command didn't work".

## Installing: require 2th Chat

Add-ons use classes of `th_chat`, so check for it in `install.php` (copy [`th_chat_newmember/install.php`](th_chat_newmember/install.php)). Also guard code that runs on its own, such as Discuz hooks, crons and admin pages:

```php
if (!in_array('th_chat', (array)$_G['setting']['plugins']['available'], true)) {
	return; // 2th Chat is disabled or gone
}
require_once libfile('class/THChat', 'plugin/th_chat');
```

`th_chat_addon.php` itself only loads while `th_chat` is running, so it can use `THChat` and `THChatMessage` directly.

## Recipes

**A notice on a forum event** (new member, new thread, birthdays...). Use a normal Discuz hook in your plugin's `hook.class.php`, then `THChat::post()`:

- [`th_chat_newmember`](th_chat_newmember/hook.class.php) hooks the end of registration (`register_message` on the `member` script);
- [`th_chat_threadnotice`](th_chat_threadnotice/hook.class.php) hooks the end of posting (`post_middle_message`) and adds a checkbox to the post form (`post_middle`, and `post_middle_mobile` on the phone theme).

Add a `mobileplugin_` class so it also works from the phone theme.

**A message every few hours.** Put a cron file in your plugin's `cron/` folder; Discuz registers it when the plugin is installed. Its header takes one hour (or `-1` for every hour) and up to 12 minutes, so for "every 6 hours" run it hourly and skip the other hours:

```php
<?php
//cronname:cron_reminder
//week:-1
//day:-1
//hour:-1
//minute:0
if (!defined('IN_DISCUZ') || !in_array('th_chat', (array)$_G['setting']['plugins']['available'], true)) {
	return;
}
if (dgmdate(TIMESTAMP, 'G') % 6 != 0) {
	return; // only at 0:00, 6:00, 12:00 and 18:00 (forum time)
}
require_once libfile('class/THChat', 'plugin/th_chat');
THChat::post(array('uid' => 1, 'type' => 'bot', 'text' => 'Remember to drink water!', 'source' => 'reminder'));
```

The `cronname` is a key of your plugin's `$scriptlang` (the name shown under Tools > Scheduled tasks).

**A chatbot (AI or anything slow).** Make a member account for the bot. In `on_message`, react when the bot is @mentioned (mention links have the class `thchat-user-<uid>`) and the message isn't the bot's own. Then do the slow part after the response:

```php
const BOT_UID = 1234;

public static function on_message($message)
{
	if ($message['source'] === 'ai' || $message['to_uid'] != 0 || $message['uid'] == self::BOT_UID) {
		return; // our own answers, private messages, the bot itself
	}
	if (strpos($message['html'], 'thchat-user-' . self::BOT_UID . '"') === false) {
		return; // not talking to the bot
	}
	THChat::defer(array(__CLASS__, 'answer'), array($message));
}

public static function answer($message)
{
	$question = html_entity_decode(strip_tags(THChatMessage::strip_old_quote($message['html'])), ENT_QUOTES, 'UTF-8');
	$reply = my_ai_request($question, THChat::response_released() === false ? 5 : 30); // your HTTP call, with a timeout
	if ($reply !== '') {
		THChat::post(array('uid' => self::BOT_UID, 'type' => 'bot', 'text' => $reply, 'source' => 'ai'));
	}
}
```

Add your own rate limit (per member and overall), and keep API keys in your plugin's settings, never in the page. Or use a command (`/ask question`) instead of mentions.

<a id="bridges"></a>
**A bridge to another chat** (Discord, LINE, Telegram...). Follow [`th_chat_discord`](th_chat_discord/th_chat_addon.php):

- send out from `on_message`, `on_edit` and `on_delete`, asking `THChat::bridgeable($message, $skip)` what may leave the forum;
- read in from a cron and from `on_poll`, rate-limited;
- post what comes in with your `source`, so it isn't sent back out;
- optionally, list your linked members who are online there with `online()` (th_chat_discord asks Discord from its cron and saves the answer).

`bridgeable()` passes members' messages in the general chat and **every add-on's messages**, but never private messages, the notice, `/clear`, or a message posted with `'forum_only' => true`. `$skip` is what the forum's admin switched off, which your settings page offers with `THChat::bridge_sources()`:

```php
// source => array('label' => text, 'color' => colour): the chat itself ('chat', its ban and
// unban announcements), then every add-on that posts messages. Build your checklist from this
// and a new add-on appears on its own.
foreach (THChat::bridge_sources() as $source => $info) { ... }
// Your own source goes in $skip too, so what you brought in isn't sent back out.
$skip = array_merge($switched_off, array('mybridge'));
```

An add-on doesn't have to do anything to be bridged. Mark a single message `'forum_only' => true` when it only makes sense in the forum, like a gift code that members race to redeem.

## Testing

[`tests/addons.php`](tests/addons.php) tests the API with throwaway add-ons written into `source/plugin/` for the run; it's a good template for testing yours. Run tests inside a test forum:

```bash
php tests/addons.php /path/to/discuz
```

## Limits of this version (API version 1)

- Add-ons can't change the chat page itself (no JavaScript or CSS hooks). What they show goes through the parts above: labels, commands, badges, menus, settings, bots, the online list and tags.
- No editing or deleting through the API. Use `THChatMessage::update($id, array(...))` and then `THChat::message_event('edit', $id)` if you must.
- `THChat::API_VERSION` is `1`. It will go up if any of the above changes in a way that could break add-ons.
