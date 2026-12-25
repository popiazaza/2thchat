# Changelog

## 5.0.0 (2026-12-25)

The version number jumps from 3.6.0 to 5.0.0 to match Discuz! X5. Most of the plugin was rewritten.

Compared with 3.6.0, in graphs: [ภาษาไทย](docs/images/whats-new-5.0.0-th.png), [English](docs/images/whats-new-5.0.0-en.png).

### Upgrading from 3.x

- **Discuz! X5.0 or later is required.** Discuz! X3.4 and X3.5 are no longer supported.
- **Back up the database first.** The upgrade renames the tables `newz_data` and `newz_nick` to `th_chat_message` and `th_chat_user`, and converts the saved messages.
- Messages, chat bans and settings are kept.
- **Thread notices are now an add-on.** Install **2th Chat Thread Notices** (`th_chat_threadnotice`) after upgrading to keep them. It takes over the old settings.
- The upgrade deletes the files of older versions from `source/plugin/th_chat/`. Uploaded images in `img_up/` are kept.
- The `!` commands are replaced by `/` commands.

### Added

- **Add-ons:** other plugins can post to the chat, run bots, and add commands, labels and menu items. See [ADDONS.md](ADDONS.md). Three come with this version:
  - **2th Chat Thread Notices** (`th_chat_threadnotice`): new and edited threads.
  - **2th Chat New Member** (`th_chat_newmember`): a notice when someone joins the forum.
  - **2th Chat Discord** (`th_chat_discord`): connects the general chat with a Discord channel, both ways, with account linking, online status and optional DMs.
- **Phone layout** for Discuz's phone theme, and a chat card on its forum index.
- **Slash commands:** `/msg`, `/ban`, `/unban`, `/notice`, `/clear` and `/help`, with a list as you type.
- **Mentions:** typing `@` lists members, and messages that mention you are highlighted.
- **Replies** show one line of the original; click it to go there.
- **Older messages** load when you scroll up.
- **GIF search** by KLIPY (needs a free key in the plugin settings).
- **New emoji picker** with Thai, English and Chinese names.
- **Languages:** Thai, English, Simplified Chinese and Traditional Chinese, following the forum's language.
- **Guests:** a setting lets them read the chat, see a message instead, or see nothing.
- Drafts are kept in the browser, and new messages are counted in the tab's title.
- Keyboard and screen reader support, and less motion when the system asks for it.

### Changed

- Message actions, the notice, sound, theme, font size and height are now handled inside the chat, without separate windows.
- Times follow the forum's date format and timezone instead of "5 minutes ago".
- The general chat keeps the newest 10,000 messages by default. Unread private messages are never deleted.
- The chat checks for new messages less often when idle or in a background tab, and reconnects by itself.
- The chat has a new look: a light theme and a dark theme that each cover the online list too, compact member cards, and a member count for each role.
- The online list keeps its own record, so the forum's "who's online" shows where members really are.
- Only admins and super moderators can clear the chat or edit the notice. Section moderators can still delete messages, ban and unban.

### Removed

- jQuery and its plugins, Emoji Mart and bulletproof.
- The clear and reload buttons, and settings that are no longer needed, such as the refresh interval.
- The DIY block (`addon/block_thchat.php`), which could show one member's copy of the chat, security token included, to everyone. The upgrade deletes `source/class/block/html/block_thchat.php` if you uploaded it.
- The `.htaccess` file, which broke the chat on servers without mod_rewrite.

### Fixed

- **Security:**
  - Sending, uploading and saving settings need a POST with the forum's formhash.
  - Names, colours and background settings are escaped, and database queries use placeholders.
  - Staff can only ban members of a lower rank.
  - Raw HTML is only for member groups that allow it.
  - Uploads are checked as images, get random names and follow each group's daily limits.
  - Replies and thread titles only show what the viewer may see.
- Text no longer shows with `\'` or broken mention links. The upgrade repairs messages saved by 3.6.0.
- Edits and deletes reach chats that are already open.
- Only new private messages count as unread.
- Chat messages go through the Discuz word filter.

## Older versions

See the [releases on GitHub](https://github.com/popiazaza/2thchat/releases/).
