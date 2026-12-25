# Changelog

## 5.0.0 (unreleased)

The version number jumps from 3.6.0 to 5.0.0 to match Discuz! X5. Most of the plugin was rewritten: the chat page no longer needs jQuery, the database tables are new, and the code is split into classes with one JSON API.

### Upgrading from 3.x

- **Discuz! X5.0 or later is required.** Discuz! X3.4 and X3.5 are no longer supported.
- **Back up the database first.** The upgrade renames the tables `newz_data` and `newz_nick` to `th_chat_message` and `th_chat_user`, and converts the saved messages to the new format.
- Messages, chat bans and all settings are kept. Most settings have new, clearer names; the upgrade moves their values.
- **Thread notices are now an add-on.** Install **2th Chat Thread Notices** (`th_chat_threadnotice`) after upgrading to keep them. It takes over the old settings. Without it, the chat stops posting new threads.
- The upgrade deletes the files of older versions from `source/plugin/th_chat/` (uploaded images in `img_up/` are kept).
- The `!` commands (`!ban`, `!unban`, `!del`, `!clear`) and the clear button are gone. Use the `/` commands below, or the message and profile menus.

### New

- **Slash commands** with a list to pick from as you type: `/msg @member` (private chat), `/ban @member [30m|1h|1d|7d|perm]`, `/unban @member`, `/notice`, `/clear`, `/help`. Commands only show to members who may use them.
- **@mention list:** typing `@` lists the online members, recent authors and matching members.
- **Mentions:** messages that @mention you or reply to you are highlighted and play the private-message sound. Clicking an @name in a message opens that member's menu (before, it typed @name in the message box).
- **Replies** ("Quote" is "Reply" now): a reply shows one line above its text with who it answers and the start of what they wrote; click it to go to the original, which lights up. The line shows the original as it is now: its edits show, and once a moderator deletes it the line says so and its text is gone (before, a quote kept a copy of the whole message, deleted or not). While writing, a bar above the message box shows what you're replying to. Select part of a message to reply to just that part. On the phone, swipe a message to the right to reply; on a desktop, Alt + click it. A private message can only be replied to in its own private chat.
- **Warnings** are a small pill above the message box instead of a yellow bar: red for errors, green when something worked, grey otherwise. It stays longer for longer text and while the mouse is on it, and a click closes it. "Please log in" has a button that opens the login; a message, GIF or upload that failed has a "Try again" button. A lost connection shows at the top of the messages until the chat is back.
- **Older messages:** scrolling up to the top of the chat loads the messages before, a page at a time (as many as the chat opens with), back to the last `/clear`; what you're reading stays where it is. While you read further up, new messages don't push anything off the list; once you're back at the bottom it is trimmed again. Clicking the line above a reply loads older messages until its original is there.
- **New messages in the tab's title:** while you're in another tab or window, the page's title starts with how many new messages came meanwhile, such as "(3) …": in the open chat, plus new private messages from the other chats. It goes when you come back. The count stays in front even while Discuz flashes its own "new notification" in the title.
- **Accessibility:**
  - screen readers read out new messages from others;
  - the message list works from the keyboard: Tab reaches it, the arrow keys go from message to message, and Enter (or the menu key) opens the message's menu, whose items the arrow keys move between;
  - avatars are named;
  - less motion (no sliding, fading or pulsing) when the system asks for it.
- **Drafts:** what you've typed but not sent is kept in your browser for each chat (the general chat and each private chat), so a reload or a click to another page doesn't lose it. Sending it clears it; drafts older than 7 days go.
- **Phone layout** on Discuz's phone theme:
  - a full-screen chat with the online list in a drawer;
  - a menu for settings, the notice and commands;
  - a message box that stays above the keyboard;
  - the profile and settings windows open from the bottom of the screen.
- **Chat card** on the phone theme's forum index: the latest messages, how many are online, unread private messages, and a button into the chat.
- **Touch screens:** tap a message to show its actions (reply, @, private chat, edit, delete).
- **A message's actions** are icons now: the mouse over a message shows reply and ⋯ where its time is, and ⋯ (or a right-click on the message) opens the menu with every action. The name and the message sit together, without the gap the old list of links left.
- **Chat settings in the chat**, from the ⚙ above it: sound, theme, font size and height, each applied and saved as it is picked. There is no window and no save button any more.
- The chat's own buttons (edit the notice, full-page chat, settings) are icons at the top right, next to the notice, instead of links under the message box. The reload button is gone: the chat reconnects by itself.
- **Editing a message or the notice** shows a bar above the message box like the reply bar (instead of a copy of the message or notice), and the box starts from what was typed for the notice, so its formatting and links are kept. Saving it says so.
- The online list offers **@ and a private chat** on the member under the mouse.
- **Add-ons can extend the chat page**: HTML after members' names (icons, tooltips, links), items in the member menu (links, buttons that run their commands, or their own HTML), and their own part of the settings panel. See ADDONS.md.
- **Bots for add-ons**: an add-on can register chat bots with their own name, picture and colour, no forum account needed. They post in the general chat and in private chats, can show in the online list (with a BOT tag), and members can talk to them: private messages and @mentions reach the add-on, which can answer. A bot can also post for someone without an account (their name and picture, with the bot's icon after the name).
- **Add-ons can take a message before it is saved** (`before_message`): a game can count a quiz answer without the rest of the chat seeing it.
- **Add-ons can tell the sender something** (`THChat::tell()`): a short note in the toast after their message, such as the credit a daily check-in gave.
- **Add-ons in the message menu and under messages**: items in the menu of members' messages (a "thanks" for one message), small tags under messages ("💖 3"), and member-menu items that start a command in the message box for the member to finish.
- **The online list keeps its own record** of who has the chat open (`th_chat_online`) instead of rewriting members' Discuz sessions. It works the same on forums that keep sessions in Redis or switch them off, and the forum's own "who's online" shows where members really are again (it used to show everyone with the chat open as being on the chat page). Discuz's invisible setting still hides members.
- **GIF search** by KLIPY: a GIF button next to the message box (and `/gif words`) opens trending GIFs and a search, and a tap sends the GIF. It's free: make a key at partner.klipy.com and enter it in the plugin settings (empty = no GIF button). Settings for KLIPY's content filter and which member groups can send GIFs. GIFs show even when "Allow images" is off, since they can only come from KLIPY; they can be replied to but not edited, and th_chat_discord posts them as images.
- **New emoji picker** (emoji-picker-element) with Thai, English and Chinese emoji names. A message that is a single emoji is shown large.
- **Languages:** Thai, English, Simplified Chinese and Traditional Chinese, following the forum's language. This includes the plugin settings in the admin panel.
- **Show the chat to guests** setting: guests can read the chat, or see the message for guests instead (or nothing). Before, the chat was hidden from guests only when a message for guests was set; the upgrade keeps that behaviour.
- **Labels** above the time: "Notice", "Bot" and the add-ons' labels, and a grey "✎ edited" note.
- **Add-ons:** other plugins can post to the chat, react to messages, and add slash commands and labels (see [ADDONS.md](ADDONS.md)). Three come with this version:
  - **2th Chat Thread Notices** (`th_chat_threadnotice`): new and edited threads in the chat, now also from the phone theme;
  - **2th Chat New Member** (`th_chat_newmember`): a notice when someone joins the forum, with its own text if you like (`{username}`, `{uid}`, `{profile_url}` and `{forum}` are filled in);
  - **2th Chat Discord** (`th_chat_discord`): connects the chat with a Discord channel, both ways. Everything said in the general chat goes to Discord, the add-ons' notices included; its Discord tab lists the installed add-ons with a tick each, so a new add-on is sent without any setting to change. An add-on can keep a single message in the forum with `'forum_only' => true`. A member who writes in the chat without a linked Discord account gets a private chat message with the link page: the first time, then at most once a week (setting), 3 times in all, and never after linking. Linked members who are online on Discord can show in the chat's online list, with a Discord icon and a status dot (online, idle, do not disturb), updated every 5, 10 or 15 minutes (setting, off by default; the bot needs Discord's Presence and Server Members intents). Pictures posted on Discord are kept on the forum (Discord's own links stop working after about a day). An @mention of a linked member pings them on Discord; @everyone, @here and roles never do. With "Discord DMs to linked members" on (off by default), the bot DMs linked members about private chat messages, and, if they ask, forum private messages and notifications: at most one summary DM every 5 minutes, never while they have the chat open, with the message text only if they choose. Members choose under "Notify me on Discord" in the chat's settings. A member whose Discord doesn't accept DMs is told in those settings, and the bot tries again after 3 days. Messages from Discord users who haven't linked a forum account are posted by the chat's own "Discord" bot under their Discord name and picture (setting), and the link reminders come from that bot too. Members who linked Discord have a Discord icon after their name (its tooltip shows their Discord status when known); members who haven't linked can switch the link reminders off in the chat's settings, and have "Link Discord" in their own member menu.

### Changed

- Times are shown as dates and times in the forum's date format, time format and timezone, instead of "5 minutes ago" (jquery.timeago is removed).
- **Retention:** the general chat keeps the newest 10,000 messages by default. Private chats are kept unless you set a limit per chat, and unread private messages are never deleted. `/clear` empties only the general chat.
- **Polling:**
  - the chat asks only for what changed since its last check, and a check that finds nothing new costs the server a single read (no message query, nothing marked read);
  - it checks every 3 seconds while the member is using the page, less often after a minute or five of nothing (8, then 20 seconds) and every 30 seconds in background tabs, and at once after sending or when they come back (no "refresh interval" setting any more);
  - after errors it backs off and shows "lost connection" and "connected again".
- Clearing the chat and editing the notice are for admins and super moderators only. Section moderators can still delete messages, ban and unban.
- The plugin manifest is JSON (`discuz_plugin_th_chat.json`) instead of XML.

### Removed

- **Settings nobody needed to change** (the upgrade keeps what they held):
  - "Notice": it is edited with the ✎ in the chat (and kept with what was typed for its editor);
  - "Limit messages on screen" (always on), "Open the chat automatically" (the chat always opens) and "Refresh interval" (see Polling);
  - "Bots always shown online" (add-on bots say so themselves);
  - "Background position" and "Background repeat": one "Background picture" choice, fill or tile;
  - "Allow extra Discuz! Code" and "Allow custom BBCode" are one setting;
  - the message delay is in seconds (it was milliseconds).

- jQuery, jQuery UI widget, jquery.fileupload, jquery.timeago, emoji-mart and bulletproof.
- The clear button (use `/clear`) and the `!` commands (use the `/` commands).
- The reload button, and the chat settings window (the settings are a panel in the chat now).
- The `.htaccess` file, which broke every chat file on servers without mod_rewrite.
- The DIY block (`addon/block_thchat.php`): Discuz saved the chat as drawn for whoever last saved the DIY page, their security token included, and showed that copy to everyone. The upgrade deletes `source/class/block/html/block_thchat.php` if you uploaded it.

### Fixed

**Security:**
- sending, uploading and saving settings need a POST with the forum's formhash;
- names, group colours and background settings are escaped everywhere they are shown;
- every database query uses Discuz placeholders;
- staff can only ban members of a lower rank, and never themselves;
- raw HTML only for member groups that allow it;
- uploads are checked as images, get random file names, and follow each group's daily limits;
- replies and thread titles only show what the viewer may see.

**Bugs:**
- text no longer shows with `\'` or broken mention links (the upgrade repairs messages saved by 3.6.0);
- message ids sorted as numbers;
- deletes and edits reach open chats;
- only new whispers count as unread;
- edit notices only for a thread's first post;
- the Discuz word filter is used for chat messages;
- and many smaller fixes.

### For developers

- One JSON API (`plugin.php?id=th_chat:api&action=open|older|poll|send|delete|members|upload|settings|profile`). The chat opens no Discuz windows of its own: the member menu and the settings are built in the chat.
- Classes in `th_chat/class/`, assets in `th_chat/static/`, language files in `th_chat/i18n/`.
- The add-on API is in `th_chat/class/class_THChat.php`, with the guide in [ADDONS.md](ADDONS.md).
- `tools/build.sh` rebuilds the minified files; `tests/` has the test suites, and `tools/browser-test.sh` runs `tests/browser.js`, the chat page in a browser with two members (sending, replies, private chats, the message menu from the keyboard, drafts, older messages, the title count, screen readers, less motion).

## Older versions

See the [releases on GitHub](https://github.com/popiazaza/2thchat/releases/).
