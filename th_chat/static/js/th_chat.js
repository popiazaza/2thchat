/*
 * 2th Chat client. Talks to the plugin's JSON API (api.inc.php) and builds the chat on the page.
 * No jQuery: the page only needs Discuz's own common.js (showWindow, seditor_insertunit, ...).
 * window.THChat holds the functions the templates and popup windows call from onclick
 * attributes; window.THChatConfig is the page's config (class_THChatPage.php).
 */
(function () {
  "use strict";

  var config = window.THChatConfig || {};
  // The phone theme (template/touch/chat.htm): full screen, the lists in a drawer, windows in a sheet.
  var mobile = !!config.mobile;
  // Touch screens have no hover: a tap on a message shows its actions in a bar under it.
  var touch = mobile || !!(window.matchMedia && window.matchMedia("(hover: none)").matches);
  var API = "plugin.php?id=th_chat:api&action=";
  var SCRIPT_URL = (document.currentScript && document.currentScript.src) || new URL("source/plugin/th_chat/static/js/th_chat.js", location.href).href;

  var state = {
    room: 0, // 0 = general room, otherwise the uid of the private-chat partner
    list: 0, // 0 = online list, 1 = private-chat list
    toUid: 0, // the private-chat partner messages are sent to (0 = general room)
    seq: 0, // last change number seen
    lastId: 0, // newest message id seen (only newer messages make a sound)
    replyId: 0,
    replyPart: "", // the part of the message being replied to ("" = all of it)
    command: "",
    started: false,
    loadFailed: false,
    polling: false,
    pollAgain: false, // poll again as soon as the poll under way is back
    pollTimer: 0,
    failures: 0,
    sideListLoadedAt: 0,
    sideListShown: -1, // the list (0 or 1) the side panel shows
    mouseOverSideList: false,
    loadCount: 0, // counts openRoom() calls, so answers for an older room are ignored
    stickToBottom: false,
    forceStickToBottom: false,
    olderMore: false, // the server has older messages than the first row (scroll up for them)
    olderLoading: null,
    olderFailedAt: 0,
  };
  var texts = config.lang || {}; // texts from the plugin's language file (js_ keys), see class_THChatPage.php
  var users = {}; // uid -> {name, color, avatar}, filled from messages and lists
  var messages = {}; // id -> message data of the rows on screen
  var onlineUids = [];
  var emojiPicker = null;

  // Text for key, with {name} placeholders filled in from vars (in one pass).
  function lang(key, vars) {
    var text = texts[key] !== undefined ? String(texts[key]) : key;
    return vars
      ? text.replace(/\{(\w+)\}/g, function (placeholder, name) {
          return vars[name] !== undefined ? String(vars[name]) : placeholder;
        })
      : text;
  }

  function byId(id) {
    return document.getElementById(id);
  }
  function find(selector, root) {
    return (root || document).querySelector(selector);
  }
  function findAll(selector, root) {
    return Array.prototype.slice.call((root || document).querySelectorAll(selector));
  }
  function show(node, display) {
    if (node) node.style.display = display || "block";
  }
  function hide(node) {
    if (node) node.style.display = "none";
  }
  function visible(node) {
    return !!node && node.style.display !== "none" && getComputedStyle(node).display !== "none";
  }
  function element(tag, attributes, children) {
    var node = document.createElement(tag);
    if (attributes) {
      Object.keys(attributes).forEach(function (name) {
        var value = attributes[name];
        if (value === null || value === undefined || value === false) return;
        if (name === "text") node.textContent = value;
        else if (name === "html") node.innerHTML = value;
        else if (name === "className") node.className = value;
        else if (name === "style") node.setAttribute("style", value);
        else node.setAttribute(name, value === true ? "" : value);
      });
    }
    (children || []).forEach(function (child) {
      if (child === null || child === undefined) return;
      node.appendChild(typeof child === "string" ? document.createTextNode(child) : child);
    });
    return node;
  }
  // The small grey icons, the same drawings as static/images/*.svg but inline, so they take the
  // colour of the text around them (the dark theme included).
  var ICONS = {
    more: '<g fill="currentColor"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></g>',
    at: '<circle cx="12" cy="12" r="4"/><path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-3.92 7.94"/>',
    private: '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
    edit: '<path d="M17 3a2.83 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5z"/>',
    delete: '<path d="M3 6h18"/><path d="M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>',
    close: '<path d="M18 6L6 18M6 6l12 12"/>',
    settings: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.6a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
    camera: '<path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/>',
    user: '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
    friend: '<path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><path d="M20 8v6M23 11h-6"/>',
    mail: '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 6l-10 7L2 6"/>',
    ban: '<circle cx="12" cy="12" r="10"/><path d="M4.93 4.93l14.14 14.14"/>',
    reply: '<path d="M9 17l-5-5 5-5"/><path d="M20 18v-2a4 4 0 0 0-4-4H4"/>',
    bot: '<rect x="4" y="8" width="16" height="12" rx="3"/><path d="M12 8V4"/><circle cx="12" cy="3" r="1"/><path d="M9 13v2M15 13v2"/>',
    info: '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/>',
    warning: '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><path d="M12 9v4M12 17h.01"/>',
    check: '<path d="M20 6L9 17l-5-5"/>',
    offline: '<path d="M1 1l22 22M16.72 11.06A10.94 10.94 0 0 1 19 12.55M5 12.55a10.94 10.94 0 0 1 5.17-2.39M10.71 5.05A16 16 0 0 1 22.58 9M1.42 9a15.91 15.91 0 0 1 4.7-2.88M8.53 16.11a6 6 0 0 1 6.95 0M12 20h.01"/>',
  };

  function icon(name) {
    var box = element("span", { className: "thchat-icon" });
    // innerHTML is safe here: only the constant drawings above.
    box.innerHTML = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (ICONS[name] || "") + "</svg>";
    return box;
  }

  // A link handled by handleClick() through its data-act (and data-*) attributes.
  function actionLink(text, action, data) {
    var link = element("a", { href: "javascript:void(0);", "data-act": action, text: text });
    Object.keys(data || {}).forEach(function (name) {
      link.setAttribute("data-" + name, data[name]);
    });
    return link;
  }
  function safeColor(color) {
    return /^#?[0-9a-zA-Z]{1,20}$/.test(color || "") ? color : "";
  }
  function rememberUser(uid, name, color, avatar) {
    if (!uid || !name) return;
    users[uid] = { name: name, color: color || "", avatar: avatar || (users[uid] && users[uid].avatar) || "" };
  }

  // ---- requests ----

  // uid => the add-ons' HTML after that member's name (THChat::badges()), from the answers.
  var badges = {};
  // message id => the add-ons' HTML under that message (THChat::message_tags()), from the answers.
  var tags = {};

  // The add-ons' HTML after uid's name, or null. Their HTML is shown as the add-on gave it.
  function nameBadges(uid) {
    var html = badges[uid];
    return html ? element("span", { className: "thchat-badges", html: html }) : null;
  }

  function request(action, data, options) {
    options = options || {};
    var body;
    if (data instanceof FormData) {
      body = data;
    } else {
      body = new URLSearchParams();
      Object.keys(data || {}).forEach(function (name) {
        body.append(name, data[name]);
      });
    }
    var url = API + action + (options.formhash ? "&formhash=" + encodeURIComponent(config.formhash) : "");
    var controller = window.AbortController ? new AbortController() : null;
    var timeout = options.timeout === 0 ? 0 : options.timeout || 15000;
    var timer = controller && timeout ? setTimeout(function () { controller.abort(); }, timeout) : 0;
    return fetch(url, {
      method: "POST",
      body: body,
      credentials: "same-origin",
      signal: controller ? controller.signal : undefined,
    })
      .then(function (response) {
        return response.text();
      })
      .then(function (text) {
        var data;
        try {
          data = JSON.parse(text);
        } catch (e) {
          throw new Error("bad response");
        }
        if (data && data.badges) {
          Object.keys(data.badges).forEach(function (uid) {
            badges[uid] = data.badges[uid];
          });
        }
        if (data && data.tags) {
          Object.keys(data.tags).forEach(function (id) {
            tags[id] = data.tags[id];
          });
        }
        return data;
      })
      .finally(function () {
        if (timer) clearTimeout(timer);
      });
  }

  // ---- formatting ----

  // Times use the forum's date format, time format and timezone (Discuz admin: Global > Time
  // settings, or the member's own timezone), like dgmdate() on the rest of the forum.
  var dateSettings = config.dateFormat || { date: "Y-n-j", time: "H:i", offset: 0 };
  var DAYS = ["Sunday", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];
  var MONTHS = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
  function pad(n) {
    return (n < 10 ? "0" : "") + n;
  }
  // PHP date() for the letters Discuz's date and time formats use; "\" escapes a letter.
  function phpDate(format, timestamp) {
    var d = new Date((timestamp + dateSettings.offset * 3600) * 1000); // read with getUTC*()
    var hours = d.getUTCHours();
    var parts = {
      d: pad(d.getUTCDate()), j: d.getUTCDate(), D: DAYS[d.getUTCDay()].slice(0, 3), l: DAYS[d.getUTCDay()], N: d.getUTCDay() || 7, w: d.getUTCDay(),
      m: pad(d.getUTCMonth() + 1), n: d.getUTCMonth() + 1, M: MONTHS[d.getUTCMonth()].slice(0, 3), F: MONTHS[d.getUTCMonth()],
      Y: d.getUTCFullYear(), y: pad(d.getUTCFullYear() % 100),
      H: pad(hours), G: hours, h: pad(hours % 12 || 12), g: hours % 12 || 12, a: hours < 12 ? "am" : "pm", A: hours < 12 ? "AM" : "PM",
      i: pad(d.getUTCMinutes()), s: pad(d.getUTCSeconds()),
    };
    var out = "";
    for (var i = 0; i < format.length; i++) {
      var c = format.charAt(i);
      if (c === "\\" && i + 1 < format.length) out += format.charAt(++i);
      else out += parts.hasOwnProperty(c) ? parts[c] : c;
    }
    return out;
  }
  function formatTime(timestamp) {
    return phpDate(dateSettings.date + " " + dateSettings.time, timestamp);
  }
  // The tooltip: the same with seconds.
  function formatFullTime(timestamp) {
    var time = /s/.test(dateSettings.time) ? dateSettings.time : dateSettings.time.replace(/i/, "i:s");
    return phpDate(dateSettings.date + " " + time, timestamp);
  }

  var EMOJI_PATTERN;
  try {
    EMOJI_PATTERN = new RegExp("(?:\\p{Regional_Indicator}{2}|\\p{Extended_Pictographic})(?:\\uFE0F|\\p{Emoji_Modifier}|\\u200D(?:\\p{Extended_Pictographic}|\\p{Emoji_Modifier}))*\\uFE0F?", "gu");
  } catch (e) {
    EMOJI_PATTERN = null;
  }

  // Wraps emoji in .thchat-emoji; a message that is a single emoji is shown large.
  function decorateEmoji(root) {
    if (!EMOJI_PATTERN) return;
    var text = root.textContent.trim();
    var found = text.match(EMOJI_PATTERN);
    if (found && found.length === 1 && found[0] === text && !root.querySelector("img")) {
      root.innerHTML = "";
      root.appendChild(element("span", { style: "font-size:30px", text: text }));
      return;
    }
    var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, null);
    var textNodes = [];
    while (walker.nextNode()) textNodes.push(walker.currentNode);
    textNodes.forEach(function (textNode) {
      if (textNode.parentNode.closest && textNode.parentNode.closest(".thchat-emoji")) return;
      var value = textNode.nodeValue;
      EMOJI_PATTERN.lastIndex = 0;
      if (!EMOJI_PATTERN.test(value)) return;
      EMOJI_PATTERN.lastIndex = 0;
      var fragment = document.createDocumentFragment();
      var last = 0;
      value.replace(EMOJI_PATTERN, function (emoji, offset) {
        if (offset > last) fragment.appendChild(document.createTextNode(value.slice(last, offset)));
        fragment.appendChild(element("span", { className: "thchat-emoji", text: emoji }));
        last = offset + emoji.length;
        return emoji;
      });
      if (last < value.length) fragment.appendChild(document.createTextNode(value.slice(last)));
      textNode.parentNode.replaceChild(fragment, textNode);
    });
  }

  // ---- messages ----

  // tag -> [label, colour]. Messages posted by an add-on have the tag "source" with the add-on's
  // own label and colour (tagLabel, tagColor; see class_THChat.php).
  var TAG_STYLES = {
    alert: [lang("tag_alert"), "#e53935"],
    bot: [lang("tag_bot"), "#546E7A"],
  };
  function tagStyle(message) {
    if (message.tag === "source" && message.tagLabel) return [message.tagLabel, safeColor(message.tagColor) || TAG_STYLES.bot[1]];
    return TAG_STYLES[message.tag] || null;
  }

  function messageBody(message) {
    var content = element("span", { id: "thchat-content-" + message.id });
    if (message.clear) {
      content.textContent = lang("cleared");
      return [element("span", { style: "color:red", text: lang("cleared_label") }), " ", content];
    }
    content.innerHTML = message.html;
    decorateEmoji(content);
    return [content];
  }

  // Labels shown above the time: the alert/bot/Discord tag and "edited".
  function messageLabels(message, content) {
    var labels = [];
    var tag = tagStyle(message);
    if (tag) labels.push(element("span", { className: "thchat-tag", style: "color:" + tag[1], text: tag[0] }));
    if (message.edited) {
      labels.push(element("span", { className: "thchat-edited", title: formatFullTime(message.edited.time), text: "✎ " + (message.edited.by ? lang("edited_by", { name: message.edited.by }) : lang("edited")) }));
    } else if (content) {
      // Versions before 5.0.0 saved the "edited" label inside the message text; move it up here.
      var saved = find(".thchat-edited", content);
      if (saved) {
        if (saved.textContent.indexOf("✎") !== 0) saved.textContent = "✎ " + saved.textContent.trim();
        labels.push(saved);
      }
    }
    if (!labels.length) return null;
    var box = element("div", { className: "thchat-labels" });
    labels.forEach(function (label) {
      box.appendChild(label);
    });
    return box;
  }

  // What can be done with a message: the icons next to it, the menu (right-click or ⋯) and,
  // on touch screens, the bar under a tapped message all come from this list.
  function messageItems(message, own) {
    var items = [{ act: "reply", icon: "reply", label: lang("reply"), data: { id: message.id } }];
    if (!own && message.name) {
      items.push({ act: "at", icon: "at", label: lang("mention"), data: { name: message.name } });
      if (config.uid) items.push({ act: "private", icon: "private", label: lang("private_chat"), data: { uid: message.uid } });
    }
    if (message.canEdit) items.push({ act: "edit", icon: "edit", label: lang("edit"), data: { id: message.id } });
    // The add-ons' items (THChat::message_menu()), on members' messages.
    if (config.uid && !message.tag && !message.clear && !message.via) {
      (config.messageMenu || []).forEach(function (item) {
        if (own && !item.own) return;
        var command = item.command.replace(/\{id\}/g, message.id).replace(/\{uid\}/g, message.uid);
        items.push({ act: "addon-command", icon: "more", image: item.icon, label: item.label, data: { command: command, addon: item.addon } });
      });
    }
    if (message.canDelete) items.push({ act: "delete", icon: "delete", label: lang("delete"), data: { id: message.id } });
    return items;
  }

  // One action: an icon on its own (next to the message), or an icon with its name (menu, bar).
  function actionButton(item, withLabel) {
    var link = element("a", { href: "javascript:void(0);", "data-act": item.act, title: withLabel ? null : item.label });
    Object.keys(item.data).forEach(function (name) {
      link.setAttribute("data-" + name, item.data[name]);
    });
    link.appendChild(item.image ? element("img", { className: "thchat-addon-icon", src: item.image, alt: "" }) : icon(item.icon));
    if (withLabel) link.appendChild(element("span", { className: "thchat-action-label", text: item.label }));
    return link;
  }

  // Next to a message while the mouse is over it: reply, and ⋯ for everything else (the menu).
  function messageActions(message, own) {
    var span = element("span", { id: "thchat-actions-" + message.id, className: "thchat-actions" });
    var items = messageItems(message, own);
    var reply = actionButton(items[0], false);
    if (!touch) reply.title = lang("reply_hint");
    span.appendChild(reply);
    if (items.length > 1) {
      var more = element("a", { href: "javascript:void(0);", "data-act": "message-menu", "data-id": message.id, title: lang("more") });
      more.appendChild(icon("more"));
      span.appendChild(more);
    }
    return span;
  }

  function renderMessage(message) {
    rememberUser(message.uid, message.name, message.color, message.avatar);
    var own = config.uid && message.uid === config.uid;
    var body = messageBody(message);
    var time = element("span", { className: "thchat-time", title: formatFullTime(message.time), text: formatTime(message.time) });
    // The labels (message type, edited) above the time; on hover the CSS shows the actions there.
    var meta = element("span", { className: "thchat-meta" });
    var labels = messageLabels(message, message.clear ? null : body[body.length - 1]);
    if (labels) {
      meta.appendChild(labels);
      meta.classList.add("thchat-meta-two");
    }
    meta.appendChild(time);
    var menu = element("div", { className: "thchat-message-menu" }, [meta, messageActions(message, own)]);
    // A reply: the strip with the message it replies to, above the text; the add-ons' tags under it.
    var inner = element("div", { className: "thchat-message-body" }, (message.reply ? [replyStrip(message.reply)] : []).concat(body));
    if (tags[message.id]) inner.appendChild(element("div", { className: "thchat-tags", html: tags[message.id] }));
    var row;
    if (own) {
      row = element("div", { className: "thchat-row", id: "thchat-row-" + message.id }, [element("div"), element("div", { className: "thchat-bubble thchat-own" }, [menu, inner])]);
    } else {
      var avatar = element("div", { className: "thchat-avatar-cell" }, [
        element("a", { href: "javascript:void(0);", "data-act": "profile", "data-uid": message.uid }, [
          element("img", { src: message.avatar, title: message.name, alt: message.name, className: "thchat-avatar", loading: "lazy" }),
        ]),
      ]);
      var name = element("a", { className: "thchat-username thchat-user-" + message.uid, href: "javascript:void(0);", "data-act": "profile", "data-uid": message.uid, style: message.color ? "color:" + message.color : null, text: message.name });
      // A bot's message for someone else: the bot's picture (or a bot icon) instead of its badges.
      var nameBadge = message.via
        ? element("span", { className: "thchat-badges thchat-via-bot", title: lang("via_bot", { name: message.via.name }) }, [
            message.via.icon ? element("img", { src: message.via.icon, alt: "" }) : icon("bot"),
          ])
        : nameBadges(message.uid);
      row = element("div", { className: "thchat-row", id: "thchat-row-" + message.id }, [
        avatar,
        element("div", { className: "thchat-bubble" }, (nameBadge ? [name, nameBadge] : [name]).concat([element("br"), element("div", { style: "display:flex;align-items:flex-end;" }, [inner, menu])])),
      ]);
    }
    if (message.mention) row.classList.add("thchat-row-mention"); // @mentions or quotes the viewer
    row.setAttribute("data-id", message.id);
    row.setAttribute("data-uid", message.uid);
    if (message.canEdit) row.setAttribute("data-edit", "1");
    row.setAttribute("tabindex", "-1"); // reached with the arrow keys (messageKeys())
    return row;
  }

  function messageList() {
    return find("#thchat-messages .thchat-message-list");
  }

  // Touch screens: shows the actions of row (reply, @, edit, ...) in a bar under it, or hides
  // the bar for null or a second tap on the same row.
  function selectRow(row) {
    var selected = find("#thchat-messages .thchat-row-selected");
    if (selected) {
      selected.classList.remove("thchat-row-selected");
      var oldBar = find(".thchat-row-bar", selected);
      if (oldBar) oldBar.remove();
    }
    if (!row || row === selected) return;
    var message = messages[parseInt(row.getAttribute("data-id"), 10)];
    if (!message) return;
    var bar = element("div", { className: "thchat-row-bar" + (find(".thchat-own", row) ? " thchat-row-bar-own" : "") });
    messageItems(message, config.uid && message.uid === config.uid).forEach(function (item) {
      bar.appendChild(actionButton(item, true));
    });
    row.appendChild(bar);
    row.classList.add("thchat-row-selected");
    if (bar.scrollIntoView) bar.scrollIntoView({ block: "nearest" });
  }

  // ---- replies ----
  //
  // A reply shows the message it replies to as one line above its text (the server sends it as
  // message.reply, drawn from the original as it is now). Clicking the line goes to the original.
  // When the original is edited or deleted while the chat is open, the line follows.

  // A message as one line: {text, kind: "text"|"image"|"gif"}, like THChatMessage::excerpt().
  function excerptOf(message) {
    // An inert document, so pictures in the message aren't loaded again.
    var box = document.implementation.createHTMLDocument("").createElement("div");
    box.innerHTML = message.html || "";
    findAll(".thchat-quote, .thchat-reply", box).forEach(function (old) { old.remove(); });
    var images = findAll("img", box);
    if (images.length === 1 && images[0].classList.contains("thchat-gif") && !box.textContent.trim()) return { text: "", kind: "gif" };
    images.forEach(function (image) { image.parentNode.replaceChild(document.createTextNode(" "), image); });
    var text = box.textContent.replace(/\s+/g, " ").trim();
    if (!text && images.length) return { text: "", kind: "image" };
    return { text: text.length > 150 ? text.slice(0, 150) + "…" : text, kind: "text" };
  }

  // The line's content for reply data {state, name, color, text, kind, partial}.
  function fillReply(strip, reply) {
    strip.innerHTML = "";
    strip.appendChild(icon("reply"));
    if (reply.state !== "ok") {
      strip.classList.add("thchat-reply-missing");
      strip.appendChild(element("span", { className: "thchat-reply-text", text: lang(reply.state === "deleted" ? "reply_deleted" : "reply_gone") }));
      return;
    }
    strip.classList.remove("thchat-reply-missing");
    strip.appendChild(element("span", { className: "thchat-reply-name", style: safeColor(reply.color) ? "color:" + safeColor(reply.color) : null, text: reply.name }));
    var text = reply.kind === "gif" ? "GIF" : reply.kind === "image" ? lang("reply_image") : reply.partial ? "“" + reply.text + "”" : reply.text;
    strip.appendChild(element("span", { className: "thchat-reply-text", text: text }));
  }

  function replyStrip(reply) {
    var strip = element("div", { className: "thchat-reply", "data-act": "jump", "data-id": reply.id, title: lang("reply_jump") });
    if (reply.partial) strip.setAttribute("data-part", reply.text);
    fillReply(strip, reply);
    return strip;
  }

  // Message id changed (edited) or is gone (deleted): the lines that show it follow.
  function refreshReplies(id, deleted) {
    findAll('#thchat-messages .thchat-reply[data-id="' + id + '"]').forEach(function (strip) {
      var message = messages[id];
      if (deleted || !message) {
        fillReply(strip, { state: "deleted" });
        return;
      }
      var part = strip.getAttribute("data-part");
      var excerpt = excerptOf(message);
      fillReply(strip, { state: "ok", name: message.name, color: message.color, text: part || excerpt.text, kind: part ? "text" : excerpt.kind, partial: !!part });
    });
  }

  function reducedMotion() {
    return !!(window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches);
  }

  // Scrolls to message id and lights it up for a moment. Further back than the list goes: loads
  // older pages until it's there (up to 20), or says it's too far back.
  function jumpTo(id, pages) {
    var row = byId("thchat-row-" + id);
    if (!row) {
      var first = find("#thchat-messages .thchat-row[data-id]");
      pages = pages || 0;
      if (first && id < parseInt(first.getAttribute("data-id"), 10) && state.olderMore && pages < 20) {
        loadOlder().then(function (loaded) {
          if (loaded) jumpTo(id, pages + 1);
          else showAlert(lang("reply_not_here"));
        });
        return;
      }
      showAlert(lang("reply_not_here"));
      return;
    }
    if (row.scrollIntoView) row.scrollIntoView({ block: "center", behavior: reducedMotion() ? "auto" : "smooth" });
    row.classList.remove("thchat-row-flash");
    void row.offsetWidth; // restart the animation
    row.classList.add("thchat-row-flash");
    setTimeout(function () { row.classList.remove("thchat-row-flash"); }, 1600);
  }

  // ---- quoting part of a message: select it, then the button that appears ----

  var selectionTimer = 0;
  function hideSelectionReply() {
    var button = byId("thchat-reply-selection");
    if (button) button.remove();
  }
  // Shows the "Reply" button over the selected text when it lies in one message.
  function updateSelectionReply() {
    hideSelectionReply();
    var selection = window.getSelection ? window.getSelection() : null;
    if (!selection || selection.isCollapsed || !selection.rangeCount) return;
    var text = String(selection).replace(/\s+/g, " ").trim();
    var start = selection.anchorNode && (selection.anchorNode.nodeType === 1 ? selection.anchorNode : selection.anchorNode.parentNode);
    var end = selection.focusNode && (selection.focusNode.nodeType === 1 ? selection.focusNode : selection.focusNode.parentNode);
    var content = start && start.closest ? start.closest('#thchat-messages [id^="thchat-content-"]') : null;
    if (!text || !content || !end || content !== (end.closest ? end.closest('[id^="thchat-content-"]') : null)) return;
    var id = parseInt(content.id.replace("thchat-content-", ""), 10);
    if (!messages[id] || messages[id].clear) return;
    var chat = byId("thchat");
    var rect = selection.getRangeAt(0).getBoundingClientRect();
    var button = element("button", { type: "button", id: "thchat-reply-selection", className: "thchat-reply-selection", "data-act": "reply-part", "data-id": id }, [icon("reply"), element("span", { text: lang("reply_selection") })]);
    // Kept with the button: tapping it may clear the selection first.
    button.setAttribute("data-part", text.slice(0, 300));
    // Pressing it must not clear the selection before the click.
    button.addEventListener("mousedown", function (e) { e.preventDefault(); });
    chat.appendChild(button);
    placePopover(button, rect.left + rect.width / 2 - button.offsetWidth / 2, rect.top - button.offsetHeight - 6, rect.bottom + 6);
  }

  // ---- the message menu (right-click, or the ⋯ next to a message) ----

  function closeMessageMenu() {
    var open = byId("thchat-message-menu");
    if (open) open.remove();
  }

  // Opens the menu for message id near (x, y) on the page, kept inside the chat box. Opening it
  // again for the same message closes it (the ⋯ button).
  function openMessageMenu(id, x, y) {
    var chat = byId("thchat");
    var message = messages[id];
    var open = byId("thchat-message-menu");
    var again = open && parseInt(open.getAttribute("data-id"), 10) === id;
    closeMessageMenu();
    if (again) return;
    closeProfile();
    closeSettings();
    if (!chat || !message) return;
    var menu = element("div", { className: "thchat-context-menu", id: "thchat-message-menu", role: "menu" });
    menu.setAttribute("data-id", id);
    messageItems(message, config.uid && message.uid === config.uid).forEach(function (item) {
      var button = actionButton(item, true);
      button.setAttribute("role", "menuitem");
      menu.appendChild(button);
    });
    chat.appendChild(menu);
    placePopover(menu, x, y, y);
    // Opened from the keyboard (a focused message, or its ⋯ button): the first item has the
    // focus, and Escape goes back to the message.
    var from = document.activeElement;
    var row = from && from.closest ? from.closest("#thchat-messages .thchat-row[data-id]") : null;
    menuKeys(menu, row);
    if (row) {
      var first = find('[role="menuitem"]', menu);
      if (first) first.focus();
    }
  }

  // Up and down arrows (and Home, End) move the focus between a menu's items; Escape closes it
  // and goes back to returnTo.
  function menuKeys(menu, returnTo) {
    menu.addEventListener("keydown", function (e) {
      if (e.key === "Escape" && returnTo) {
        e.preventDefault();
        closeMessageMenu();
        returnTo.focus();
        return;
      }
      var items = findAll('[role="menuitem"]', menu);
      var at = items.indexOf(document.activeElement);
      var to = -1;
      if (e.key === "ArrowDown") to = at < 0 ? 0 : (at + 1) % items.length;
      else if (e.key === "ArrowUp") to = at <= 0 ? items.length - 1 : at - 1;
      else if (e.key === "Home") to = 0;
      else if (e.key === "End") to = items.length - 1;
      if (to < 0 || !items.length) return;
      e.preventDefault();
      items[to].focus();
    });
  }

  // Adds a message, or replaces it when it changed (edited, or read by the receiver).
  function addMessage(message) {
    var list = messageList();
    if (!list) return;
    messages[message.id] = message;
    if (message.id > state.lastId) state.lastId = message.id;
    var row = renderMessage(message);
    var oldRow = byId("thchat-row-" + message.id);
    if (oldRow) {
      oldRow.parentNode.replaceChild(row, oldRow);
      return false;
    }
    list.appendChild(row);
    if (message.clear) {
      // A clear removes everything before it.
      findAll(".thchat-row", list).forEach(function (other) {
        if (other !== row) other.remove();
      });
      state.olderMore = false;
    }
    findAll("img", row).forEach(function (img) {
      if (!img.complete) img.addEventListener("load", function () { scrollChat(); }, { once: true });
    });
    return true;
  }

  // Keeps the newest maxScreenMessages rows, so a chat left open for days stays light. Not while the
  // member is scrolled back: those rows stay until they come back down.
  function trimRows() {
    if (!state.stickToBottom) return;
    var rows = findAll("#thchat-messages .thchat-row");
    for (var i = 0; i < rows.length - config.maxScreenMessages; i++) {
      var id = rows[i].getAttribute("data-id");
      delete messages[id];
      delete tags[id];
      rows[i].remove();
      state.olderMore = true; // scrolling up loads them again
    }
  }

  // Puts the page of messages before the first row above it, keeping the scroll position. Returns a
  // promise of whether a page came (the running load's, when one is under way).
  function loadOlder() {
    if (state.olderLoading) return state.olderLoading;
    var list = messageList();
    var content = byId("thchat-messages");
    var first = list && find(".thchat-row[data-id]", list);
    if (!first || !content || !state.olderMore || Date.now() - state.olderFailedAt < 5000) return Promise.resolve(false);
    var loadNumber = state.loadCount;
    var spinner = element("div", { className: "thchat-older-loading" });
    spinner.innerHTML = '<img src="source/plugin/th_chat/static/images/loading.svg" alt="">';
    list.insertBefore(spinner, list.firstChild);
    state.olderLoading = request("older", { room: state.room, before: first.getAttribute("data-id") })
      .then(function (data) {
        if (loadNumber !== state.loadCount) return false; // another room was opened meanwhile
        spinner.remove();
        if (!data.ok) throw new Error(data.error);
        var height = content.scrollHeight;
        var top = content.scrollTop;
        var anchor = find(".thchat-row", list);
        (data.messages || []).forEach(function (message) {
          if (byId("thchat-row-" + message.id)) return;
          messages[message.id] = message;
          list.insertBefore(renderMessage(message), anchor);
        });
        content.scrollTop = top + content.scrollHeight - height;
        state.olderMore = !!data.more;
        // Still at the top (a short page): the page before that too.
        if (content.scrollTop < 150) setTimeout(loadOlder, 0);
        return true;
      })
      .catch(function () {
        if (loadNumber !== state.loadCount) return false;
        spinner.remove();
        state.olderFailedAt = Date.now(); // try again on a later scroll
        return false;
      })
      .finally(function () {
        if (loadNumber === state.loadCount) state.olderLoading = null;
      });
    return state.olderLoading;
  }

  function applyEvents(events) {
    var added = false;
    (events || []).forEach(function (event) {
      if (event.type === "message") {
        if (addMessage(event.message)) added = true;
        else refreshReplies(event.message.id, false); // edited: replies to it show the new text
      } else if (event.type === "delete") {
        var row = byId("thchat-row-" + event.id);
        if (row) row.remove();
        delete messages[event.id];
        refreshReplies(event.id, true);
      } else if (event.type === "notice") {
        setNotice(event.html, event.raw);
      }
    });
    if (added) trimRows();
    return added;
  }

  // raw: what was typed for it (BBCode), where known; the notice editor starts from it.
  function setNotice(html, raw) {
    var notice = byId("thchat-notice");
    if (!notice) return;
    state.noticeRaw = typeof raw === "string" ? raw : "";
    notice.innerHTML = html || "";
    // The phone layout has no room for an empty notice bar.
    if (mobile) notice.parentNode.hidden = !html;
  }

  // ---- scrolling ----

  function isScrolledToBottom() {
    var content = byId("thchat-messages");
    return !content || content.scrollHeight - content.scrollTop - content.clientHeight < 8;
  }
  function scrollChat(force) {
    var content = byId("thchat-messages");
    if (!content) return;
    if (force || state.stickToBottom) {
      state.stickToBottom = true;
      content.scrollTop = content.scrollHeight;
      hide(byId("thchat-new-messages"));
    } else {
      show(byId("thchat-new-messages"));
    }
  }

  // ---- sounds, alerts, badges ----

  function playSound(sound) {
    if (!config.sound || !sound || (!sound.general && !sound.private)) return;
    try {
      var audio = new Audio(config.sound);
      var playing = audio.play();
      if (playing && playing.catch) playing.catch(function () {});
    } catch (e) {}
  }

  // ---- warnings ----

  // A pill above the message box: it slides up, stays for a time that fits its text (and while
  // the mouse is on it), then slides back down; a click closes it. A new one replaces the old,
  // and the same one again gives it a nudge instead.
  //   kind: "info" (the default), "error" or "success"
  //   action: { label, run }, a button in the pill (log in, try again)
  var TOAST_ICONS = { info: "info", error: "warning", success: "check" };
  var toastTimer = 0;
  var toastKey = "";

  function showAlert(text, kind, action) {
    var anchor = byId("thchat-alert");
    if (!anchor || !text) return;
    kind = TOAST_ICONS[kind] ? kind : "info";
    var pill = find(".thchat-toast", anchor);
    if (!pill) {
      pill = element("div", { className: "thchat-toast" });
      pill.addEventListener("mouseenter", function () { clearTimeout(toastTimer); });
      pill.addEventListener("mouseleave", function () { if (toastKey) hideAlertLater(1500); });
      pill.addEventListener("click", hideAlert);
      anchor.appendChild(pill);
    }
    var duration = Math.min(6000, Math.max(2500, 1500 + String(text).length * 60));
    var key = kind + "\n" + text;
    if (key === toastKey) {
      // The same warning again: a nudge, and its time starts over.
      pill.classList.remove("thchat-toast-bump");
      void pill.offsetWidth;
      pill.classList.add("thchat-toast-bump");
      hideAlertLater(duration);
      return;
    }
    toastKey = key;
    pill.textContent = "";
    pill.appendChild(icon(TOAST_ICONS[kind]));
    pill.appendChild(element("span", { className: "thchat-toast-text", text: text }));
    if (action) {
      var button = element("button", { type: "button", className: "thchat-toast-action", text: action.label });
      button.addEventListener("click", action.run);
      pill.appendChild(button);
    }
    var close = element("button", { type: "button", className: "thchat-toast-close", title: lang("close") });
    close.appendChild(icon("close"));
    pill.appendChild(close);
    // Errors are read out at once by screen readers, the rest when they are free.
    pill.setAttribute("role", kind === "error" ? "alert" : "status");
    // Above the reply bar too, where it sits between the messages and the message box.
    var lift = 0;
    var banners = find(".thchat-banners");
    if (banners && banners.offsetHeight) lift = Math.max(0, anchor.getBoundingClientRect().top - banners.getBoundingClientRect().top);
    pill.style.bottom = 8 + lift + "px";
    pill.style.left = messagesCenter(anchor);
    pill.className = "thchat-toast thchat-toast-" + kind;
    void pill.offsetWidth; // start from below, so it slides up
    pill.classList.add("thchat-toast-on");
    hideAlertLater(duration);
  }

  // Where a pill hanging from box is centred: over the messages, not the online list beside them.
  function messagesCenter(box) {
    var messagesBox = byId("thchat-messages");
    if (!messagesBox || !messagesBox.offsetWidth) return "";
    var area = messagesBox.getBoundingClientRect();
    return area.left - box.getBoundingClientRect().left + area.width / 2 + "px";
  }

  function hideAlertLater(delay) {
    clearTimeout(toastTimer);
    toastTimer = setTimeout(hideAlert, delay);
  }

  function hideAlert() {
    clearTimeout(toastTimer);
    toastKey = "";
    var pill = find("#thchat-alert .thchat-toast");
    if (pill) pill.classList.remove("thchat-toast-on");
  }

  // The button in "please log in": the forum's login window, or its login page on the phone.
  function loginAction() {
    return {
      label: lang("login_button"),
      run: function () {
        var url = "member.php?mod=logging&action=login";
        if (!mobile && window.showWindow) showWindow("login", url, "get", 0);
        else location.href = url + "&referer=" + encodeURIComponent(location.href);
      },
    };
  }

  function showLoginRequired(text) {
    showAlert(text || lang("login_required"), "info", loginAction());
  }

  // Lost connection: a pill at the top of the messages that stays until the chat is back, then
  // says so and slides away.
  var connectionTimer = 0;
  function showConnection(lost) {
    var chat = byId("thchat");
    var messagesBox = byId("thchat-messages");
    if (!chat || !messagesBox) return;
    var pill = byId("thchat-connection");
    if (!pill) {
      pill = element("div", { id: "thchat-connection", role: "status" });
      chat.appendChild(pill);
    }
    clearTimeout(connectionTimer);
    pill.textContent = "";
    pill.appendChild(icon(lost ? "offline" : "check"));
    pill.appendChild(element("span", { className: "thchat-toast-text", text: lang(lost ? "disconnected" : "reconnected") }));
    pill.style.top = messagesBox.getBoundingClientRect().top - chat.getBoundingClientRect().top + 8 + "px";
    pill.style.left = messagesCenter(chat);
    pill.className = "thchat-toast thchat-toast-top thchat-toast-" + (lost ? "error" : "success") + (pill.classList.contains("thchat-toast-on") ? " thchat-toast-on" : "");
    void pill.offsetWidth;
    pill.classList.add("thchat-toast-on");
    if (!lost) connectionTimer = setTimeout(function () { pill.classList.remove("thchat-toast-on"); }, 2500);
  }

  function setUnreadCount(count) {
    // More unread private messages than before: new ones (for the title while away).
    if (state.unread !== undefined && count > state.unread) countAway(count - state.unread);
    state.unread = count;
    var badge = byId("thchat-unread-count");
    var chat = byId("thchat");
    // A dot on the phone's online-list button, which hides the private tab.
    if (chat) chat.classList.toggle("thchat-has-unread", count > 0);
    if (!badge) return;
    if (count > 0) {
      badge.textContent = count;
      show(badge, "inline-block");
    } else {
      hide(badge);
    }
  }

  // ---- online and private lists ----

  function renderSideList(sideList) {
    if (!sideList) return;
    var mode = sideList.mode === "private" ? 1 : 0;
    // An answer asked for before the user switched tabs: not the list they want any more.
    if (mode !== (state.list ? 1 : 0)) return;
    // The other list, after a tab was clicked: it replaces the one on show, and its tab becomes
    // the active one, now that it's here (switchList()).
    var switching = mode !== state.sideListShown;
    state.sideListLoadedAt = Date.now();
    state.sideListShown = mode;
    showTab(mode);
    if (sideList.mode !== "private") {
      onlineUids = sideList.items.map(function (member) {
        rememberUser(member.uid, member.name, member.color, member.avatar);
        return member.uid;
      });
    }
    var total = byId("thchat-online-count");
    if (total) total.textContent = sideList.total;
    if (state.mouseOverSideList && !switching) return; // Don't move things under the mouse.
    var box = byId("thchat-side-list");
    if (!box) return;
    var fragment = document.createDocumentFragment();
    if (sideList.alerts && sideList.alerts.notice) fragment.appendChild(notificationItem("home.php?mod=space&do=notice", "alert.png", lang("new_notification")));
    if (sideList.alerts && sideList.alerts.pm) fragment.appendChild(notificationItem("home.php?mod=space&do=pm", "pm.png", lang("new_pm")));
    if (sideList.mode === "private") {
      if (sideList.guest) {
        fragment.appendChild(element("div", { style: "color:#fff;text-align:center;margin-top:10px;", html: lang("private_login") }));
      }
      sideList.items.forEach(function (chat) {
        rememberUser(chat.uid, chat.name, chat.color, chat.avatar);
        var status = chat.unread ? element("span", { className: "thchat-unread", text: lang("unread", { count: chat.unread }) }) : element("span", { className: "thchat-time", title: formatFullTime(chat.time), text: formatTime(chat.time) });
        fragment.appendChild(
          element("div", { className: "thchat-side-item" }, [
            element("div", { className: "thchat-side-card thchat-private-item", "data-act": "private", "data-uid": chat.uid }, [
              element("div", { style: "display:inline-block;vertical-align:top;" }, [element("img", { src: chat.avatar, title: chat.name, alt: chat.name, className: "thchat-avatar", loading: "lazy" })]),
              element("div", { className: "thchat-side-text" }, [
                element("span", { className: "thchat-side-name thchat-user-" + chat.uid, style: "cursor:pointer" + (chat.color ? ";color:" + chat.color : ""), text: chat.name }),
                element("br"),
                // The add-ons' badges on the second line, where there is room (the name line is short).
                element("span", { className: "thchat-side-line" }, [nameBadges(chat.uid) || "", element("span", { id: "thchat-side-status-" + chat.uid, className: "thchat-side-line-text" }, [status])]),
              ]),
            ]),
          ])
        );
      });
    } else {
      var heading = null;
      sideList.items.forEach(function (member) {
        if (member.group && member.group !== heading) {
          heading = member.group;
          fragment.appendChild(element("div", { className: "thchat-side-heading", text: heading }));
        }
        rememberUser(member.uid, member.name, member.color, member.avatar);
        var name = element("a", { className: "thchat-side-name thchat-user-" + member.uid, href: "javascript:void(0);", "data-act": "profile", "data-uid": member.uid, style: "cursor:pointer" + (member.color ? ";color:" + member.color : "") }, [member.banned ? element("strike", { text: member.name }) : member.name]);
        // On hover, over the member's group: mention them, and open a private chat with them.
        // Nothing for yourself (you can't mention or write to yourself): your group stays.
        var isSelf = !!config.uid && member.uid === config.uid;
        var actions = element("span", { className: "thchat-side-actions" });
        if (!isSelf) {
          actions.appendChild(actionButton({ act: "at", icon: "at", label: lang("mention"), data: { name: member.name } }, false));
          if (config.uid) {
            actions.appendChild(actionButton({ act: "private", icon: "private", label: lang("private_chat"), data: { uid: member.uid } }, false));
          }
        }
        // Online elsewhere through an add-on (Discord): its icon after the name, and a status dot
        // on the picture (online, idle, do not disturb).
        var avatarBox = element("div", { className: "thchat-side-avatar" }, [element("img", { src: member.avatar, title: member.name, alt: member.name, className: "thchat-avatar", "data-act": "profile", "data-uid": member.uid, style: "cursor:pointer;", loading: "lazy" })]);
        var nameLine = [name];
        var memberBadge = nameBadges(member.uid);
        if (member.via) {
          var status = ["online", "idle", "dnd"].indexOf(member.via.status) >= 0 ? member.via.status : "online";
          var viaTitle = lang("via_" + status, { source: member.via.label });
          avatarBox.appendChild(element("span", { className: "thchat-status-dot thchat-status-" + status, title: viaTitle }));
          // The add-on's badge usually marks them already; otherwise its icon or name.
          if (!memberBadge) {
            nameLine.push(member.via.icon
              ? element("img", { className: "thchat-via-icon", src: member.via.icon, alt: member.via.label, title: viaTitle })
              : element("span", { className: "thchat-via-label", style: member.via.color ? "color:" + member.via.color : null, title: viaTitle, text: member.via.label }));
          }
        }
        // The second line: the add-ons' badges (a bot: what it does). Without one, the name alone,
        // in the middle.
        var second = memberBadge || member.about ? [element("br"), element("span", { className: "thchat-side-line" }, [memberBadge || "", member.about ? element("span", { className: "thchat-side-line-text", text: member.about }) : ""])] : [];
        fragment.appendChild(
          element("div", { className: "thchat-side-item" }, [
            element("div", { className: "thchat-side-card" + (isSelf ? " thchat-side-self" : "") + (member.via ? " thchat-side-via" : "") }, [
              avatarBox,
              element("div", { className: "thchat-side-text" + (second.length ? "" : " thchat-side-oneline") }, nameLine.concat(second)),
              actions,
            ]),
          ])
        );
      });
    }
    box.innerHTML = "";
    box.appendChild(fragment);
  }

  function notificationItem(href, icon, text) {
    return element("div", { className: "thchat-side-item" }, [
      element("a", { href: href, target: "_blank" }, [
        element("div", { className: "thchat-side-card", style: "text-align:center;font-weight:bold;" }, [
          element("img", { src: "source/plugin/th_chat/static/images/" + icon, style: "padding-right:5px", align: "absmiddle" }),
          text,
        ]),
      ]),
    ]);
  }

  // ---- loading and polling ----

  function showLoading(box) {
    if (box) box.innerHTML = '<div style="text-align:center;margin-top:140px;"><img src="source/plugin/th_chat/static/images/loading.svg" alt=""></div>';
  }

  // Loads the history of state.room and the side list, then starts polling.
  function openRoom() {
    var loadNumber = ++state.loadCount;
    var room = state.room;
    var list = state.list;
    state.started = true;
    state.loadFailed = false;
    clearTimeout(state.pollTimer);
    showLoading(byId("thchat-messages"));
    request("open", { room: room, list: list })
      .then(function (data) {
        if (loadNumber !== state.loadCount) return; // A newer room or list was requested meanwhile.
        if (!data.ok) {
          showLoadError(data.error === "login" ? lang("login") : data.error);
          return;
        }
        state.seq = data.seq || 0;
        state.lastId = data.lastId || 0;
        state.failures = 0;
        messages = {};
        if (data.partner) {
          rememberUser(data.partner.uid, data.partner.name, data.partner.color, data.partner.avatar);
          if (state.toUid === data.partner.uid) showPrivateBanner(data.partner.uid);
        }
        var content = byId("thchat-messages");
        content.innerHTML = "";
        content.appendChild(element("div", { className: "thchat-message-list" }));
        data.messages.forEach(addMessage);
        Object.keys(tags).forEach(function (id) {
          if (!messages[id]) delete tags[id];
        });
        state.olderMore = !!data.more;
        state.olderLoading = null;
        state.olderFailedAt = 0;
        setNotice(data.notice, data.noticeRaw);
        restoreDraft();
        renderSideList(data.sideList);
        setUnreadCount(data.unread);
        scrollChat(true);
        // Too few messages to scroll: older ones fill the space.
        if (content.scrollTop < 150) loadOlder();
        schedulePoll();
      })
      .catch(function () {
        if (loadNumber !== state.loadCount) return;
        showLoadError(lang("load_failed"));
        state.loadFailed = true; // the next poll that gets through loads it again
        schedulePoll(true);
      });
  }

  function showLoadError(text) {
    var content = byId("thchat-messages");
    if (!content) return;
    content.innerHTML = "";
    content.appendChild(
      element("div", { style: "text-align:center;margin-top:140px;" }, [text + " ", actionLink(lang("retry"), "reload")])
    );
  }

  // How long until the next check: often while the member is using the page, less and less when
  // they aren't (each check is cheap, but many open tabs add up), and rarely in a background tab.
  // Sending a message or coming back to the tab checks at once.
  var POLL_ACTIVE = 3000;
  var POLL_IDLE = 8000;
  var POLL_AWAY = 20000;
  var POLL_HIDDEN = 30000;
  var lastActive = Date.now();
  ["keydown", "mousedown", "touchstart", "wheel", "focus"].forEach(function (type) {
    window.addEventListener(type, function () {
      var wasAway = Date.now() - lastActive > 60000;
      lastActive = Date.now();
      // Back from a long idle: don't wait out the slow delay.
      if (wasAway && state.started && !state.polling && !document.hidden) schedulePollSoon();
    }, { capture: true, passive: true });
  });

  function pollDelay() {
    var idle = Date.now() - lastActive;
    var delay = document.hidden ? POLL_HIDDEN : idle < 60000 ? POLL_ACTIVE : idle < 300000 ? POLL_IDLE : POLL_AWAY;
    if (state.failures) delay = Math.min(60000, delay * Math.pow(2, state.failures));
    return delay;
  }

  function schedulePollSoon() {
    clearTimeout(state.pollTimer);
    state.pollTimer = setTimeout(poll, 0);
  }

  function schedulePoll(failed) {
    clearTimeout(state.pollTimer);
    if (failed) state.failures = Math.min(state.failures + 1, 5);
    // A tab switch during the last poll asked for the other list: poll again at once.
    var soon = state.pollAgain && !failed;
    state.pollAgain = false;
    state.pollTimer = setTimeout(poll, soon ? 0 : pollDelay());
  }

  // Polls now, or right after the poll under way; withSideList: with the online / private list too.
  function pollNow(withSideList) {
    if (withSideList) state.sideListLoadedAt = 0;
    if (state.polling) {
      state.pollAgain = true;
    } else {
      clearTimeout(state.pollTimer);
      poll();
    }
  }

  // After a private message: the private list on show gets it at once (a new chat in it, or the
  // chat's place and time), not at the next refresh of the list.
  function afterPrivateSend(room) {
    if (room > 0 && state.sideListShown === 1) pollNow(true);
  }

  function poll() {
    if (state.polling) {
      state.pollAgain = true;
      return;
    }
    var room = state.room;
    var list = state.list;
    var loadNumber = state.loadCount;
    var wantSideList = list !== state.sideListShown || Date.now() - state.sideListLoadedAt > 15000;
    state.polling = true;
    request("poll", { room: room, list: list, seq: state.seq, lastId: state.lastId, includeSideList: wantSideList ? 1 : 0 })
      .then(function (data) {
        state.polling = false;
        // An answer for a room left meanwhile: only a poll that waited for it goes on from here.
        if (loadNumber !== state.loadCount) {
          if (state.pollAgain) schedulePoll();
          return;
        }
        if (!data.ok) {
          schedulePoll(true);
          return;
        }
        if (state.failures) showConnection(false);
        state.failures = 0;
        // Too much changed since the last poll (back from sleep): the room is loaded again.
        if (state.loadFailed || data.reset) {
          openRoom();
          return;
        }
        applyUpdate(data);
        if (data.sideList) renderSideList(data.sideList);
        // (A poll with nothing new leaves it out: it hasn't changed.)
        if (data.unread !== undefined) setUnreadCount(data.unread);
        schedulePoll();
      })
      .catch(function () {
        state.polling = false;
        if (loadNumber !== state.loadCount) {
          if (state.pollAgain) schedulePoll(true);
          return;
        }
        if (!state.failures) showConnection(true);
        schedulePoll(true);
      });
  }

  function applyUpdate(data) {
    var seenId = state.lastId;
    var fresh = (data.events || []).filter(function (event) {
      return event.type === "message" && event.message.id > seenId && event.message.uid !== config.uid;
    });
    countAway(fresh.length);
    announce(fresh.map(function (event) { return event.message; }));
    if (data.seq > state.seq) state.seq = data.seq;
    state.stickToBottom = isScrolledToBottom() || state.forceStickToBottom;
    state.forceStickToBottom = false;
    if (applyEvents(data.events)) scrollChat();
    playSound(data.sound);
  }

  document.addEventListener("visibilitychange", function () {
    if (!document.hidden && state.started && !state.polling) {
      clearTimeout(state.pollTimer);
      poll();
    }
    if (!document.hidden && document.hasFocus()) countAway(0, true);
  });

  // ---- the message list from the keyboard ----

  // Tab reaches the message list; the up and down arrows (Home, End) go from message to message
  // (up past the first one loads older ones), and Enter opens the message's menu. The menu key
  // and Shift+F10 open it too (the contextmenu listener in init()).
  function messageKeys(content) {
    content.setAttribute("tabindex", "0");
    content.setAttribute("aria-label", lang("messages_label"));
    content.addEventListener("keydown", function (e) {
      var row = e.target.closest ? e.target.closest(".thchat-row[data-id]") : null;
      // Keys in a message's links and buttons are theirs.
      if (e.target !== content && e.target !== row) return;
      var rows = findAll(".thchat-row[data-id]", content);
      if (!rows.length) return;
      var at = row ? rows.indexOf(row) : -1;
      var to = -1;
      if (e.key === "ArrowUp") to = at < 0 ? rows.length - 1 : Math.max(0, at - 1);
      else if (e.key === "ArrowDown") to = at < 0 ? rows.length - 1 : Math.min(rows.length - 1, at + 1);
      else if (e.key === "Home") to = 0;
      else if (e.key === "End") to = rows.length - 1;
      else if (e.key === "Enter" && row) {
        e.preventDefault();
        var box = row.getBoundingClientRect();
        openMessageMenu(parseInt(row.getAttribute("data-id"), 10), box.left + 24, box.top + 24);
        return;
      }
      if (to < 0) return;
      e.preventDefault();
      rows[to].focus();
    });
  }

  // ---- new messages for screen readers ----

  // New messages from others are read out by screen readers ("name: text"), from a live region
  // only they see: the message list itself would read the whole history out when it loads.
  function announce(list) {
    var region = byId("thchat-announce");
    if (!region || !list.length) return;
    var lines = list.slice(-3).map(function (message) {
      // DOMParser: the text without loading the message's pictures.
      var text = message.html ? new DOMParser().parseFromString(message.html, "text/html").body.textContent : "";
      text = text.replace(/\s+/g, " ").trim();
      if (!text && /<img/i.test(message.html || "")) text = lang("picture");
      return message.name + ": " + (text.length > 200 ? text.slice(0, 200) + "…" : text);
    });
    region.textContent = lines.join("\n");
  }

  // ---- new messages in the tab's title ----

  // While the member is away, the title starts with the number of new messages, "(3) ...".
  // Discuz's noticeTitleFlash() (common.js) rewrites the title twice a second, so the count is
  // put back in front after each rewrite.
  var awayCount = 0;
  var titlePrefix = ""; // what this put in front of the title ("" = nothing)
  function showAwayCount() {
    var title = document.title;
    if (titlePrefix && title.indexOf(titlePrefix) === 0) title = title.slice(titlePrefix.length);
    titlePrefix = awayCount ? "(" + awayCount + ") " : "";
    document.title = titlePrefix + title;
  }
  if (typeof window.noticeTitleFlash === "function") {
    var discuzTitleFlash = window.noticeTitleFlash;
    window.noticeTitleFlash = function () {
      discuzTitleFlash.apply(this, arguments);
      if (titlePrefix) showAwayCount();
    };
  }
  function countAway(count, reset) {
    if (reset) {
      if (!awayCount) return;
      awayCount = 0;
    } else {
      if (!count || (!document.hidden && document.hasFocus())) return;
      awayCount += count;
    }
    showAwayCount();
  }
  window.addEventListener("focus", function () {
    countAway(0, true);
  });

  // ---- sending ----

  function messageInput() {
    return byId("thchat-editor-message");
  }

  // Sends what is in the message box. A new message starting with "/" is a slash command
  // ("//" posts a message starting with "/"); messages being edited are sent as they are.
  function send() {
    var input = messageInput();
    var text = input.value.trim();
    if (text === "") return false;
    if (!state.command && text.charAt(0) === "/" && text.charAt(1) !== "/") {
      var ran = runSlashCommand(text);
      if (ran) saveDraft(); // the box was emptied (the command is done)
      return ran;
    }
    if (!config.uid) {
      showLoginRequired();
      return false;
    }
    input.value = "";
    saveDraft();
    postText(text);
    return true;
  }

  // ---- drafts ----

  // What a member has typed but not sent is kept in this browser for each chat (general, or each
  // private chat), so a reload or a click to another page doesn't lose it; sending it clears it.
  // Not while editing a message or the notice (that text isn't a new message). Kept for 7 days.
  var DRAFTS_KEY = "thchat_drafts";
  var DRAFT_DAYS = 7;
  var draftTimer = 0;
  function readDrafts() {
    try {
      var drafts = JSON.parse(window.localStorage.getItem(DRAFTS_KEY) || "{}");
      return drafts && typeof drafts === "object" ? drafts : {};
    } catch (e) {
      return {};
    }
  }
  function draftKey(room) {
    return config.uid + "_" + room;
  }
  function saveDraft() {
    clearTimeout(draftTimer);
    draftTimer = 0;
    var input = messageInput();
    if (!config.uid || state.command || !input) return;
    var text = input.value;
    var drafts = readDrafts();
    var key = draftKey(state.room);
    if (text.trim() === "") {
      if (!(key in drafts)) return;
      delete drafts[key];
    } else {
      drafts[key] = { text: text, time: Date.now() };
    }
    // Old drafts go, and at most 20 are kept.
    var oldest = Date.now() - DRAFT_DAYS * 86400000;
    Object.keys(drafts)
      .filter(function (name) { return !drafts[name] || !(drafts[name].time >= oldest); })
      .forEach(function (name) { delete drafts[name]; });
    Object.keys(drafts)
      .sort(function (a, b) { return drafts[b].time - drafts[a].time; })
      .slice(20)
      .forEach(function (name) { delete drafts[name]; });
    try {
      if (Object.keys(drafts).length) window.localStorage.setItem(DRAFTS_KEY, JSON.stringify(drafts));
      else window.localStorage.removeItem(DRAFTS_KEY);
    } catch (e) {}
  }
  function restoreDraft() {
    var input = messageInput();
    if (!config.uid || state.command || !input || input.value !== "") return;
    var draft = readDrafts()[draftKey(state.room)];
    if (draft && typeof draft.text === "string" && draft.time >= Date.now() - DRAFT_DAYS * 86400000) input.value = draft.text;
  }

  // Posts text from the message box: a message, or a slash command the server runs (/ban, /unban,
  // /clear). When it is refused, the text goes back into the box so the user can fix it.
  // fromButton: a command from a button (profile window), which leaves the box and banners alone.
  // sent: what it was sent as (room, reply, edit), kept for Retry; the answer may come after the
  // member has moved on, so it only touches the box and the bars when they still show the same.
  function postText(text, fromButton, sent) {
    var input = messageInput();
    if (!sent) {
      var isCommand = fromButton || (!state.command && text.charAt(0) === "/" && text.charAt(1) !== "/");
      sent = {
        room: state.room,
        toUid: state.toUid,
        isCommand: isCommand,
        replyId: isCommand ? 0 : state.replyId,
        replyPart: isCommand || !state.replyId ? "" : state.replyPart,
        command: isCommand ? "" : state.command,
      };
    }
    var room = sent.room;
    var stillWriting = function () {
      return state.room === room && state.replyId === sent.replyId && state.command === sent.command;
    };
    var putBack = function () {
      if (!fromButton && input.value === "" && stillWriting()) {
        input.value = text;
        saveDraft();
      }
    };
    request(
      "send",
      {
        text: text,
        seq: state.seq,
        lastId: state.lastId,
        toUid: sent.toUid,
        replyId: sent.replyId,
        replyPart: sent.replyPart,
        command: sent.command,
        room: room,
      },
      { formhash: true }
    )
      .then(function (data) {
        if (!data.ok) {
          showAlert(data.error, "error");
          putBack();
          return;
        }
        if (data.info) showAlert(data.info, "success");
        else if (sent.command === "notice") showAlert(lang("notice_saved"), "success");
        if (!sent.isCommand && (sent.replyId || sent.command) && stillWriting()) cancelCommand(true);
        if (room !== state.room) return; // The user switched rooms while this was sending.
        if (data.reset) {
          openRoom();
          return;
        }
        state.forceStickToBottom = true;
        applyUpdate(data);
        afterPrivateSend(room);
      })
      .catch(function () {
        putBack();
        showAlert(lang("send_failed"), "error", {
          label: lang("retry"),
          run: function () {
            // The text went back into the message box: it is sent from here, not twice.
            if (!fromButton && input.value === text) input.value = "";
            postText(text, fromButton, sent);
          },
        });
      });
  }

  // ---- reply / edit / notice / private banners ----

  function resizeChat() {
    var content = byId("thchat-messages");
    var banners = find(".thchat-banners");
    var privateBanner = find(".thchat-private-banner");
    if (!content || mobile) return; // The phone layout fills the screen (CSS).
    var height = config.chatHeight;
    if (visible(banners)) height -= banners.offsetHeight;
    if (privateBanner && visible(privateBanner)) height -= privateBanner.offsetHeight;
    content.style.height = height + "px";
    var sideList = byId("thchat-side-list");
    if (sideList) sideList.style.height = config.chatHeight + "px";
  }

  function updateBanners() {
    var banners = find(".thchat-banners");
    var privateBanner = find(".thchat-private-banner");
    var commandBanner = find(".thchat-command-banner");
    var showPrivate = privateBanner && privateBanner.childNodes.length && state.toUid > 0;
    var showCommand = commandBanner && commandBanner.childNodes.length && (state.replyId || state.command);
    // The private-chat bar is above the messages; the reply/edit banner below them.
    if (privateBanner) showPrivate ? show(privateBanner, "block") : hide(privateBanner);
    if (commandBanner) showCommand ? show(commandBanner, "flex") : hide(commandBanner);
    showCommand ? show(banners) : hide(banners);
    resizeChat();
    scrollChat(true);
  }

  function cancelButton(action) {
    return element("div", { className: "thchat-cancel", "data-act": action, title: lang("cancel") });
  }

  function excerptLine(message) {
    var excerpt = excerptOf(message);
    return excerpt.kind === "gif" ? "GIF" : excerpt.kind === "image" ? lang("reply_image") : excerpt.text;
  }

  // Starts a reply to message id (part: only that part of it is replied to). The bar above the
  // message box says who you are replying to, with up to two lines of what they wrote.
  function startReply(id, part) {
    var message = messages[id];
    if (!message || message.clear) return;
    hideSelectionReply();
    state.command = "";
    state.replyId = id;
    state.replyPart = part || "";
    var text = part ? "“" + part + "”" : excerptLine(message);
    var color = safeColor(message.color);
    showCommandBar("reply", [lang("reply_to") + " ", element("span", { className: "thchat-reply-name", style: color ? "color:" + color : null, text: message.name })], text);
    messageInput().focus();
  }

  // The bar above the message box while replying or editing (a message, the notice): an icon, a
  // title, and one line of what it is about, with ✕ to cancel.
  function showCommandBar(iconName, title, excerpt) {
    var bar = element("div", { className: "thchat-reply-bar" }, [
      icon(iconName),
      element("div", { className: "thchat-reply-bar-text" }, [
        element("div", { className: "thchat-reply-bar-title" }, title),
        element("div", { className: "thchat-reply-bar-excerpt", text: excerpt }),
      ]),
    ]);
    var banner = find(".thchat-command-banner");
    banner.innerHTML = "";
    banner.appendChild(bar);
    banner.appendChild(cancelButton("cancel"));
    updateBanners();
  }

  // The box starts from what was typed (BBCode) when the server has it, otherwise from the shown text.
  function startEdit(id) {
    var message = messages[id];
    var content = byId("thchat-content-" + id);
    if (!message || !content) return;
    hideSelectionReply();
    state.replyId = 0;
    state.command = "edit " + id;
    showCommandBar("edit", [lang("edit_message")], excerptLine(message));
    var shown = content.cloneNode(true);
    findAll(".thchat-quote, .thchat-reply, .thchat-edited", shown).forEach(function (part) { part.remove(); });
    messageInput().value = typeof message.raw === "string" ? message.raw : shown.textContent.trim();
    messageInput().focus();
  }

  // Edits the notice in the message box, starting from its BBCode when known. Called again, it cancels.
  function startNoticeEdit() {
    if (state.command === "notice") {
      cancelCommand(false);
      return;
    }
    var notice = byId("thchat-notice");
    var current = notice && state.started ? notice.textContent.trim() : "";
    hideSelectionReply();
    state.replyId = 0;
    state.command = "notice";
    showCommandBar("edit", [lang("edit_notice")], current);
    messageInput().value = state.noticeRaw || current;
    messageInput().focus();
  }

  function cancelCommand(sent) {
    var input = messageInput();
    if (!sent && (state.command.indexOf("edit") === 0 || state.command === "notice")) {
      input.value = "";
    }
    state.replyId = 0;
    state.command = "";
    var banner = find(".thchat-command-banner");
    if (banner) banner.innerHTML = "";
    updateBanners();
  }

  // The bar above the messages while a private chat is open: who you are chatting with, and ✕
  // to go back to the general room.
  function showPrivateBanner(uid) {
    var banner = find(".thchat-private-banner");
    if (!banner) return;
    var user = users[uid] || {};
    var close = element("a", { className: "thchat-private-close", href: "javascript:void(0);", "data-act": "leave", title: lang("cancel") });
    close.appendChild(icon("close"));
    banner.innerHTML = "";
    banner.appendChild(
      element("div", { className: "thchat-private-bar" }, [
        element("img", { src: user.avatar || config.noAvatar, className: "thchat-avatar", width: 24, height: 24 }),
        element("span", { className: "thchat-banner-title", text: lang("private_with") }),
        element("a", { className: "thchat-username thchat-user-" + uid, href: "javascript:void(0);", "data-act": "profile", "data-uid": uid, style: user.color ? "color:" + user.color : null, text: user.name || "UID " + uid }),
        nameBadges(uid) || "",
        close,
      ])
    );
  }

  // Opens the private chat with member uid, or goes back to the general room for 0.
  function openPrivateChat(uid) {
    uid = parseInt(uid, 10) || 0;
    state.replyId = 0;
    state.command = "";
    var commandBanner = find(".thchat-command-banner");
    if (commandBanner) commandBanner.innerHTML = "";
    var privateBanner = find(".thchat-private-banner");
    if (uid > 0) {
      if (!config.uid) {
        showLoginRequired();
        return;
      }
      showPrivateBanner(uid);
    } else if (privateBanner) {
      privateBanner.innerHTML = "";
    }
    state.toUid = uid;
    updateBanners();
    if (state.room !== uid) {
      state.room = uid;
      openRoom();
    }
  }

  // ---- slash commands ----

  // user: takes a member ("@name"); mod: moderators only; siteMod: admins and super moderators only;
  // member: logged-in members only.
  // The server runs /ban, /unban and /clear (and checks who may); the others run here.
  var COMMANDS = [
    { name: "msg", user: true, member: true },
    { name: "ban", user: true, mod: true, extra: " [30m|1h|1d|7d|perm]" },
    { name: "unban", user: true, mod: true },
    { name: "notice", siteMod: true },
    { name: "clear", siteMod: true },
    { name: "gif", gif: true, extra: " [" + lang("gif_words") + "]" },
    { name: "help" },
  ];
  // Add-ons' commands (class_THChat.php), only those this visitor may use; the server runs them.
  (config.addonCommands || []).forEach(function (command) {
    COMMANDS.push({ name: String(command.name), extra: command.usage ? String(command.usage) : "", description: String(command.description || "") });
  });
  var BAN_DURATIONS = ["30m", "1h", "1d", "7d", "perm"];

  function availableCommands() {
    return COMMANDS.filter(function (command) {
      return (!command.mod || config.isMod) && (!command.siteMod || config.isSiteMod) && (!command.member || config.uid) && (!command.gif || config.gif);
    });
  }
  function findCommand(name, available) {
    return (available ? availableCommands() : COMMANDS).filter(function (command) { return command.name === name; })[0];
  }
  function commandDescription(command) {
    return command.description !== undefined ? command.description : lang("cmd_" + command.name);
  }
  function commandUsage(command) {
    return "/" + command.name + (command.user ? " @" + lang("command_user") : "") + (command.extra || "");
  }
  // "30m" -> "30 minutes" and so on; "perm" -> "permanently".
  function durationLabel(duration) {
    var match = /^(\d+)([mhd])$/.exec(duration);
    if (!match) return lang("ban_forever");
    var n = parseInt(match[1], 10);
    if (match[2] === "m") return lang("ban_minutes", { n: n });
    if (match[2] === "h") return n === 1 ? lang("ban_hour") : lang("ban_hours", { n: n });
    return n === 1 ? lang("ban_day") : lang("ban_days", { n: n });
  }

  // Runs "/name arguments" typed in the message box. Unknown commands are never posted.
  function runSlashCommand(text) {
    var input = messageInput();
    var parts = text.slice(1).split(/\s+/);
    var name = parts.shift().toLowerCase();
    var command = findCommand(name, true);
    if (!command) {
      showAlert(lang(findCommand(name) ? "command_not_allowed" : "unknown_command", { name: name }));
      return false;
    }
    var target = (parts[0] || "").replace(/^@/, "");
    if (command.user && !target) {
      showAlert(lang("command_usage", { usage: commandUsage(command) }));
      return false;
    }
    switch (name) {
      case "msg":
        findMember(target).then(function (member) {
          if (!member) return showAlert(lang("member_not_found", { name: target }));
          if (member.uid === config.uid) return showAlert(lang("private_to_self"));
          if (input.value.trim() === text) {
            input.value = "";
            saveDraft();
          }
          openPrivateChat(member.uid);
        });
        return true;
      case "notice":
        input.value = "";
        startNoticeEdit();
        return true;
      case "help":
        input.value = "";
        showHelp();
        return true;
      case "gif":
        input.value = "";
        openGifPicker(parts.join(" ").trim());
        return true;
      case "clear":
        if (!confirm(lang("confirm_clear"))) return false;
    }
    input.value = "";
    saveDraft();
    postText(text);
    return true;
  }

  // The commands the user may use, as a line in the chat that only they see (gone on reload).
  function showHelp() {
    var list = messageList();
    if (!list) return;
    var box = element("div", { className: "thchat-message-body thchat-help" }, [element("div", { className: "thchat-banner-title", text: lang("help_title") })]);
    availableCommands().forEach(function (command) {
      box.appendChild(element("div", null, [element("code", { text: commandUsage(command) }), " " + commandDescription(command)]));
    });
    box.appendChild(element("div", { className: "thchat-help-note", text: lang("help_note") }));
    list.appendChild(element("div", { className: "thchat-row thchat-row-local" }, [element("div"), element("div", { className: "thchat-bubble" }, [box])]));
    scrollChat(true);
  }

  function deleteMessage(id) {
    var content = byId("thchat-content-" + id);
    if (!confirm(lang("confirm_delete", { text: content ? content.textContent.trim().slice(0, 80) : "" }))) return;
    request("delete", { messageId: id }, { formhash: true })
      .then(function (data) {
        if (!data.ok) return showAlert(data.error, "error");
        showAlert(data.info, "success");
        applyEvents(data.events);
      })
      .catch(function () {
        showAlert(lang("request_failed"), "error");
      });
  }

  // The ban and unban links of the profile window.
  function banMember(name, duration) {
    if (confirm(lang("confirm_ban_for", { name: name, time: durationLabel(duration) }))) {
      postText("/ban @" + name + " " + duration, true);
      closeProfile();
      closeSheet();
    }
  }
  function unbanMember(name) {
    if (confirm(lang("confirm_unban", { name: name }))) {
      postText("/unban @" + name, true);
      closeProfile();
      closeSheet();
    }
  }

  // ---- members for @mentions ----

  var memberCache = {}; // lower-case prefix -> members the server found
  var memberRequests = {}; // prefixes being fetched
  var memberTimer = 0;

  // Up to 8 members whose username starts with prefix (the server's search).
  function searchMembers(prefix) {
    return request("members", { q: prefix }).then(function (data) {
      var found = (data.ok && data.members) || [];
      found.forEach(function (member) { rememberUser(member.uid, member.name, member.color, member.avatar); });
      memberCache[prefix.toLowerCase()] = found;
      return found;
    });
  }

  // What the server found for prefix, or null when it hasn't been asked yet.
  function cachedMembers(prefix) {
    if (memberCache[prefix]) return memberCache[prefix];
    // A shorter prefix that found fewer than 8 members already holds every match.
    for (var length = prefix.length - 1; length > 0; length--) {
      var shorter = memberCache[prefix.slice(0, length)];
      if (shorter && shorter.length < 8) return shorter;
    }
    return null;
  }

  // Asks the server once the user stops typing for a moment, then refreshes the list.
  function fetchMembers(prefix) {
    clearTimeout(memberTimer);
    memberTimer = setTimeout(function () {
      var key = prefix.toLowerCase();
      if (memberRequests[key]) return;
      memberRequests[key] = true;
      searchMembers(prefix).then(
        function () {
          delete memberRequests[key];
          if (document.activeElement === messageInput()) updatePicker();
        },
        function () {
          delete memberRequests[key];
        }
      );
    }, 250);
  }

  // The member with this exact username (any case), from the chat or the server.
  function findMember(name) {
    var lower = name.toLowerCase();
    var uid = Object.keys(users).filter(function (id) { return users[id].name.toLowerCase() === lower; })[0];
    if (uid) return Promise.resolve({ uid: parseInt(uid, 10), name: users[uid].name });
    return searchMembers(name).then(
      function (found) {
        return found.filter(function (member) { return member.name.toLowerCase() === lower; })[0] || null;
      },
      function () {
        return null;
      }
    );
  }

  // An @name link in a message: the member menu of that member. The link names its member
  // (class thchat-user-<uid>); links from before 5.0.0 may only have the name.
  function showMentionProfile(link, anchor) {
    var match = /(?:^|\s)thchat-user-(\d+)(?:\s|$)/.exec(link.className);
    if (match && parseInt(match[1], 10) > 0) {
      showProfile(match[1], anchor);
      return;
    }
    findMember(link.getAttribute("data-name") || "").then(function (member) {
      if (member) showProfile(member.uid, anchor);
      else showAlert(lang("member_not_found", { name: link.getAttribute("data-name") }));
    });
  }

  // ---- picker: a list of choices above the message box ----

  // One list for the slash commands, members and ban durations. The message box keeps the focus
  // (ARIA combobox): it gets aria-expanded and aria-activedescendant, the list is a listbox.
  // open(label, entries, render, pick): render(entry) gives an option's content; pick(entry) runs
  // when an entry is chosen with Enter, Tab or a click.
  function createPicker(input) {
    var list = element("ul", { id: "thchat-picker", className: "thchat-picker", role: "listbox" });
    var entries = [];
    var active = -1;
    var onPick = null;
    list.hidden = true;
    input.parentNode.appendChild(list);
    input.setAttribute("role", "combobox");
    input.setAttribute("aria-autocomplete", "list");
    input.setAttribute("aria-controls", list.id);
    input.setAttribute("aria-expanded", "false");

    function setActive(index, scroll) {
      var options = list.children;
      if (!options.length) return;
      if (options[active]) {
        options[active].classList.remove("thchat-picker-active");
        options[active].setAttribute("aria-selected", "false");
      }
      active = (index + options.length) % options.length;
      var option = options[active];
      option.classList.add("thchat-picker-active");
      option.setAttribute("aria-selected", "true");
      input.setAttribute("aria-activedescendant", option.id);
      if (scroll === false) return;
      if (option.offsetTop < list.scrollTop) list.scrollTop = option.offsetTop;
      else if (option.offsetTop + option.offsetHeight > list.scrollTop + list.clientHeight) list.scrollTop = option.offsetTop + option.offsetHeight - list.clientHeight;
    }

    function close() {
      if (list.hidden) return;
      list.hidden = true;
      list.innerHTML = "";
      entries = [];
      active = -1;
      onPick = null;
      input.setAttribute("aria-expanded", "false");
      input.removeAttribute("aria-activedescendant");
    }

    function open(label, newEntries, render, pick) {
      if (!newEntries.length) return close();
      entries = newEntries;
      onPick = pick;
      active = -1;
      list.innerHTML = "";
      list.setAttribute("aria-label", label);
      entries.forEach(function (entry, index) {
        list.appendChild(element("li", { id: "thchat-picker-option-" + index, className: "thchat-picker-option", role: "option", "aria-selected": "false", "data-index": index }, render(entry)));
      });
      list.hidden = false;
      input.setAttribute("aria-expanded", "true");
      setActive(0);
    }

    function choose(index) {
      var entry = entries[index];
      var pick = onPick;
      close();
      if (entry !== undefined && pick) pick(entry);
    }

    // Arrow keys, Enter, Tab and Esc while the list is open. Returns true when the key was used.
    function handleKey(e) {
      if (list.hidden || e.isComposing) return false;
      if (e.key === "ArrowDown") setActive(active + 1);
      else if (e.key === "ArrowUp") setActive(active - 1);
      else if (e.key === "Enter" || e.key === "Tab") choose(active);
      else if (e.key === "Escape") close();
      else return false;
      e.preventDefault();
      return true;
    }

    // A mousedown would take the focus from the message box, which closes the list.
    list.addEventListener("mousedown", function (e) { e.preventDefault(); });
    list.addEventListener("click", function (e) {
      var option = e.target.closest(".thchat-picker-option");
      if (option) choose(parseInt(option.getAttribute("data-index"), 10));
    });
    list.addEventListener("mousemove", function (e) {
      var option = e.target.closest(".thchat-picker-option");
      var index = option ? parseInt(option.getAttribute("data-index"), 10) : -1;
      if (index >= 0 && index !== active) setActive(index, false);
    });
    input.addEventListener("blur", close);
    document.addEventListener("click", function (e) {
      if (e.target !== input && !list.contains(e.target)) close();
    });
    return { open: open, close: close, handleKey: handleKey };
  }

  var picker = null;

  // Shows the list that fits the text before the cursor: commands after a leading "/", members
  // after "@" (and as the argument of /msg, /ban and /unban), durations after "/ban @name ".
  function updatePicker() {
    var input = messageInput();
    if (!picker) return;
    var caret = input.selectionStart;
    if (caret === null || caret !== input.selectionEnd) return picker.close();
    var before = input.value.slice(0, caret);
    var newMessage = !state.command; // No slash commands while editing a message or the notice.
    var match;
    if (newMessage && (match = /^\/(\w*)$/.exec(before))) {
      showCommands(match[1].toLowerCase(), caret);
    } else if (newMessage && (match = /^\/(msg|ban|unban)\s+(@?)([^\s@]*)$/i.exec(before)) && findCommand(match[1].toLowerCase(), true)) {
      showMembers(match[3], caret - match[3].length - match[2].length, caret);
    } else if (newMessage && config.isMod && (match = /^\/ban\s+@?\S+\s+(\w*)$/i.exec(before))) {
      showDurations(match[1].toLowerCase(), caret);
    } else if ((match = /(^|\s)@([^\s@]*)$/.exec(before))) {
      showMembers(match[2], caret - match[2].length - 1, caret);
    } else {
      picker.close();
    }
  }

  // Replaces the text from start to the cursor, keeps the focus and updates the list.
  function replaceBeforeCaret(start, caret, text) {
    var input = messageInput();
    var after = input.value.slice(caret);
    var position = start + text.length;
    if (/ $/.test(text) && /^\s/.test(after)) {
      text = text.slice(0, -1); // Use the space that is already there.
    }
    input.value = input.value.slice(0, start) + text + after;
    input.focus();
    input.setSelectionRange(position, position);
    updatePicker();
  }

  function pickerText(className, text, color) {
    return element("span", { className: className, style: color ? "color:" + color : null, text: text });
  }

  function showCommands(prefix, caret) {
    var commands = availableCommands().filter(function (command) { return command.name.indexOf(prefix) === 0; });
    picker.open(
      lang("commands"),
      commands,
      function (command) {
        return [
          pickerText("thchat-picker-name", "/" + command.name),
          pickerText("thchat-picker-usage", commandUsage(command).slice(command.name.length + 1)),
          pickerText("thchat-picker-description", commandDescription(command)),
        ];
      },
      function (command) {
        replaceBeforeCaret(0, caret, "/" + command.name + " " + (command.user ? "@" : ""));
      }
    );
  }

  function showDurations(prefix, caret) {
    var durations = BAN_DURATIONS.filter(function (duration) { return duration.indexOf(prefix) === 0; });
    // Nothing left to complete once a whole duration is typed.
    if (durations.length === 1 && durations[0] === prefix) return picker.close();
    picker.open(
      lang("durations"),
      durations,
      function (duration) {
        return [pickerText("thchat-picker-name", duration), pickerText("thchat-picker-description", durationLabel(duration))];
      },
      function (duration) {
        replaceBeforeCaret(caret - prefix.length, caret, duration);
      }
    );
  }

  // Members whose name starts with query: the online list and the authors on screen first
  // (instant), then what the server finds.
  function showMembers(query, start, caret) {
    var lower = query.toLowerCase();
    var found = [];
    var seen = {};
    function add(member) {
      if (!member || seen[member.uid] || member.uid === config.uid || found.length >= 8) return;
      if (member.name.toLowerCase().indexOf(lower) !== 0) return;
      seen[member.uid] = true;
      found.push(member);
    }
    function known(uid) {
      var user = users[uid];
      return user ? { uid: uid, name: user.name, color: user.color, avatar: user.avatar } : null;
    }
    onlineUids.forEach(function (uid) { add(known(uid)); });
    Object.keys(messages)
      .map(Number)
      .sort(function (a, b) { return b - a; })
      .forEach(function (id) { add(known(messages[id].uid)); });
    if (query && config.uid) {
      var fromServer = cachedMembers(lower);
      if (fromServer) fromServer.forEach(add);
      else fetchMembers(query);
    }
    picker.open(
      lang("members"),
      found,
      function (member) {
        return [element("img", { className: "thchat-picker-avatar", src: member.avatar || null, alt: "" }), pickerText("thchat-picker-name", member.name, safeColor(member.color))];
      },
      function (member) {
        replaceBeforeCaret(start, caret, "@" + member.name + " ");
      }
    );
  }

  function mention(name) {
    if (window.seditor_insertunit) {
      seditor_insertunit("thchat-editor-", "@" + name + " ", "");
    } else {
      messageInput().value += "@" + name + " ";
    }
    messageInput().focus();
  }

  // An add-on's member-menu item that starts a command for the member to finish ("/tip @alice "):
  // the text replaces what is in the message box.
  function fillInput(text) {
    var input = messageInput();
    input.value = text;
    input.focus();
    if (input.setSelectionRange) input.setSelectionRange(text.length, text.length);
  }

  // ---- popovers (the message menu, the member menu, the settings) and the phone's sheet ----

  // Places popover el (already in #thchat) with its top-left corner at page point (x, y), kept
  // inside the chat box and the window (Discuz's desktop theme is 1200px wide, which can be
  // wider than the window). When it doesn't fit below, it goes above yAbove instead.
  function placePopover(el, x, y, yAbove) {
    var box = byId("thchat").getBoundingClientRect();
    var right = Math.min(box.right, document.documentElement.clientWidth) - box.left - 4;
    var left = Math.min(x - box.left, right - el.offsetWidth);
    var top = y - box.top;
    if (top + el.offsetHeight > box.height && yAbove !== undefined) top = yAbove - box.top - el.offsetHeight;
    el.style.left = Math.max(4, left) + "px";
    el.style.top = Math.max(4, top) + "px";
  }

  function openSheetNode(node) {
    var sheet = find(".thchat-sheet");
    var body = find(".thchat-sheet-body");
    if (!sheet || !body) return;
    closeMenu();
    body.innerHTML = "";
    body.appendChild(node);
    sheet.hidden = false;
  }
  function closeSheet() {
    var sheet = find(".thchat-sheet");
    if (sheet && !sheet.hidden) {
      sheet.hidden = true;
      find(".thchat-sheet-body").innerHTML = "";
    }
  }

  // ---- the member menu (a name or an avatar in the chat) ----
  //
  // Who they are, and what you can do: private chat, @, their profile, friend request and
  // message (Discuz's own windows), ban/unban for moderators; your chat settings and avatar on
  // your own. A popover next to the name on a desktop, the sheet on the phone.

  function closeProfile() {
    var open = byId("thchat-profile-popup");
    if (open) open.remove();
  }

  function profileItem(item) {
    var link = item.act
      ? actionButton(item, true)
      : element("a", { href: item.href }, [icon(item.icon), element("span", { className: "thchat-action-label", text: item.label })]);
    if (item.window && !mobile) {
      // Discuz's own window (friend request, message) instead of leaving the chat.
      link.setAttribute("data-act", "discuz-window");
      link.setAttribute("data-window", item.window);
    }
    return link;
  }

  function addonMenuItem(item) {
    if (item.html) return element("div", { className: "thchat-profile-addon", "data-addon": item.addon, html: item.html });
    var image = item.icon ? element("img", { className: "thchat-addon-icon", src: item.icon, alt: "" }) : icon("more");
    var label = element("span", { className: "thchat-action-label", text: item.label });
    if (item.url) {
      return element("a", { href: item.url, target: item.new_tab ? "_blank" : null, rel: item.new_tab ? "noopener" : null, "data-addon": item.addon }, [image, label]);
    }
    if (item.fill) {
      return element("a", { href: "javascript:void(0);", "data-act": "addon-fill", "data-fill": item.fill, "data-addon": item.addon }, [image, label]);
    }
    return element("a", { href: "javascript:void(0);", "data-act": "addon-command", "data-command": item.command, "data-addon": item.addon }, [image, label]);
  }

  function profileCard(member, loading) {
    var uid = member.uid;
    var color = safeColor(member.color);
    var card = element("div", { className: "thchat-profile-card" }, [
      element("div", { className: "thchat-profile-head" }, [
        element("img", { src: member.avatar || config.noAvatar, className: "thchat-profile-photo", alt: "" }),
        element("div", { className: "thchat-profile-who" }, [
          element(member.bot ? "span" : "a", { href: member.bot ? null : "home.php?mod=space&uid=" + uid, target: member.bot ? null : "_blank", className: "thchat-profile-username", style: color ? "color:" + color : null, text: member.name || "UID " + uid }),
          nameBadges(uid) || "",
          element("div", { className: "thchat-profile-group", text: member.group || "" }),
        ]),
      ]),
    ]);
    if (loading) {
      card.appendChild(element("div", { className: "thchat-profile-loading" }, [element("img", { src: "source/plugin/th_chat/static/images/loading.svg", alt: "", width: 24, height: 24 })]));
      return card;
    }
    if (member.bannedUntil) {
      card.appendChild(element("div", { className: "thchat-profile-banned", text: lang("profile_banned_until") + " " + (member.bannedUntil < 0 ? lang("profile_ban_forever") : formatFullTime(member.bannedUntil)) }));
    }
    var items = member.bot
      ? [
          { act: "private", icon: "private", label: lang("profile_private_chat"), data: { uid: uid } },
          { act: "at", icon: "at", label: lang("mention"), data: { name: member.name } },
        ]
      : member.self
      ? [
          { act: "settings", icon: "settings", label: lang("profile_chat_settings"), data: {} },
          { href: "home.php?mod=spacecp&ac=avatar", icon: "camera", label: lang("profile_change_avatar") },
        ]
      : [
          { act: "private", icon: "private", label: lang("profile_private_chat"), data: { uid: uid } },
          { act: "at", icon: "at", label: lang("mention"), data: { name: member.name } },
          { href: "home.php?mod=space&uid=" + uid, icon: "user", label: lang("profile_view") },
          { href: "home.php?mod=spacecp&ac=friend&op=add&uid=" + uid + "&handlekey=addfriendhk_" + uid, window: "addfriendhk_" + uid, icon: "friend", label: lang("profile_add_friend") },
          {
            href: mobile ? "home.php?mod=space&do=pm&subop=view&touid=" + uid : "home.php?mod=spacecp&ac=pm&op=showmsg&handlekey=showmsg_" + uid + "&touid=" + uid + "&pmid=0&daterange=2",
            window: "showMsgBox",
            icon: "mail",
            label: lang("profile_send_pm"),
          },
        ];
    var list = element("div", { className: "thchat-profile-actions" });
    items.forEach(function (item) {
      list.appendChild(profileItem(item));
    });
    // The add-ons' items (THChat::member_menu()): a link, a button for one of their slash
    // commands, or their own HTML.
    (member.extra || []).forEach(function (item) {
      list.appendChild(addonMenuItem(item));
    });
    card.appendChild(list);
    if (member.canBan) {
      var ban = element("div", { className: "thchat-profile-ban" });
      if (member.bannedUntil) {
        ban.appendChild(actionButton({ act: "unban", icon: "ban", label: lang("profile_unban"), data: { name: member.name } }, true));
      } else {
        ban.appendChild(element("span", { className: "thchat-profile-ban-label" }, [icon("ban"), element("span", { text: lang("profile_ban") })]));
        [["1h", "profile_ban_1h"], ["1d", "profile_ban_1d"], ["perm", "profile_ban_forever_link"]].forEach(function (choice) {
          ban.appendChild(element("button", { type: "button", className: "thchat-choice", "data-act": "ban", "data-name": member.name, "data-duration": choice[0], text: lang(choice[1]) }));
        });
      }
      card.appendChild(ban);
    }
    return card;
  }

  // Opens the member menu for uid next to anchor: the clicked name or avatar, or a point
  // {left, top, bottom} (a right-click). The same member again closes it. The card shows at
  // once from what the chat knows, then fills in.
  function showProfile(uid, anchor) {
    uid = parseInt(uid, 10);
    if (!uid) return;
    if (!config.uid) {
      showLoginRequired();
      return;
    }
    var open = byId("thchat-profile-popup");
    var again = open && parseInt(open.getAttribute("data-uid"), 10) === uid;
    closeProfile();
    closeSettings();
    closeMessageMenu();
    if (again) return;
    var known = users[uid] || {};
    var box;
    var at = anchor ? (anchor.getBoundingClientRect ? anchor.getBoundingClientRect() : anchor) : null;
    var draw = function (member, loading) {
      box.innerHTML = "";
      box.appendChild(profileCard(member, loading));
      if (!mobile && at) placePopover(box, at.left, at.bottom + 4, at.top - 4);
    };
    if (mobile) {
      box = element("div", { className: "thchat-sheet-profile" });
      openSheetNode(box);
    } else {
      box = element("div", { className: "thchat-popover thchat-profile-popup", id: "thchat-profile-popup" });
      box.setAttribute("data-uid", uid);
      byId("thchat").appendChild(box);
    }
    draw({ uid: uid, name: known.name, color: known.color, avatar: known.avatar }, true);
    request("profile", { uid: uid })
      .then(function (data) {
        if (!box.parentNode) return; // closed meanwhile
        if (!data.ok) {
          closeProfile();
          closeSheet();
          if (data.error === "login") showLoginRequired(lang("login"));
          else showAlert(data.error, "error");
          return;
        }
        rememberUser(data.member.uid, data.member.name, data.member.color, known.avatar);
        draw(data.member, false);
      })
      .catch(function () {
        if (box.parentNode) draw({ uid: uid, name: known.name, color: known.color, avatar: known.avatar, group: lang("load_failed") }, false);
      });
  }

  // ---- chat settings (the ⚙ in the notice bar) ----
  //
  // A panel in the chat itself, not a Discuz window: every choice is saved and applied as it is
  // picked, so there is no save button. The phone shows the same panel in its sheet.

  var CHAT_HEIGHTS = ["300", "450", "600", "750"];

  function settingRow(label, choices, name) {
    var group = element("div", { className: "thchat-setting-choices" });
    choices.forEach(function (choice) {
      var button = element("button", {
        type: "button",
        className: "thchat-choice" + (String(settings()[name]) === String(choice.value) ? " thchat-choice-on" : ""),
        text: choice.label,
        "data-act": "choose-setting",
        "data-setting": name,
        "data-value": choice.value,
      });
      group.appendChild(button);
    });
    return element("div", { className: "thchat-setting-row" }, [element("span", { className: "thchat-setting-label", text: label }), group]);
  }

  function settings() {
    if (!config.settings) config.settings = {};
    return config.settings;
  }

  // "(default)" after the choice the forum's settings make the default.
  function defaultMark(name, value) {
    var defaults = config.settingDefaults || {};
    return String(defaults[name]) === String(value) ? " " + lang("default") : "";
  }

  function buildSettingsPanel() {
    var heights = CHAT_HEIGHTS.slice();
    [settings().chat_height, (config.settingDefaults || {}).chat_height].forEach(function (height) {
      if (height && heights.indexOf(String(height)) < 0) heights.push(String(height));
    });
    heights.sort(function (a, b) { return a - b; });
    var onOff = [
      { value: 1, label: lang("on") },
      { value: 0, label: lang("off") },
    ];
    var panel = element("div", { className: "thchat-settings" }, [
      settingRow(lang("sound_general"), onOff, "sound_general"),
      settingRow(lang("sound_private"), onOff, "sound_private"),
      settingRow(lang("theme"), [
        { value: "light", label: lang("theme_light") + defaultMark("theme", "light") },
        { value: "dark", label: lang("theme_dark") + defaultMark("theme", "dark") },
      ], "theme"),
      settingRow(lang("font_size"), [
        { value: "12px", label: lang("font_small") + defaultMark("font_size", "12px") },
        { value: "14px", label: lang("font_medium") + defaultMark("font_size", "14px") },
        { value: "16px", label: lang("font_large") + defaultMark("font_size", "16px") },
      ], "font_size"),
    ]);
    if (!mobile) {
      panel.appendChild(settingRow(lang("chat_height"), heights.map(function (height) {
        return { value: height, label: height + defaultMark("chat_height", height) };
      }), "chat_height"));
    }
    // The add-ons' parts (THChat::addon_settings()), each under its own title.
    (config.addonSettings || []).forEach(function (group) {
      panel.appendChild(element("div", { className: "thchat-setting-group", text: group.title }));
      if (group.note) panel.appendChild(element("div", { className: "thchat-setting-note", text: group.note }));
      if (group.link) {
        panel.appendChild(element("div", { className: "thchat-setting-note" }, [element("a", { href: group.link[0], target: "_blank", rel: "noopener", text: group.link[1] })]));
      }
      group.rows.forEach(function (row) {
        panel.appendChild(settingRow(row.label, row.choices, row.name));
      });
    });
    panel.appendChild(element("div", { className: "thchat-settings-reply", id: "thchat-settings-reply" }));
    panel.appendChild(aboutBox());
    return panel;
  }

  function aboutBox() {
    var repo = function (url, text) {
      return element("a", { href: url, target: "_blank", rel: "noopener", text: text });
    };
    return element("div", { className: "thchat-about" }, [
      element("div", { className: "thchat-about-name", text: "2th Chat " + (config.version || "") }),
      element("div", { className: "thchat-about-people" }, [
        repo("https://github.com/popiazaza/2thchat", lang("about_developer", { name: "popiazaza" })),
        element("span", { className: "thchat-about-dot", text: "·" }),
        repo("https://github.com/newz/2thchat", lang("about_original", { name: "newz" })),
      ]),
    ]);
  }

  // Picks a choice: shown at once, then saved. The answer is the whole saved settings.
  function chooseSetting(button) {
    var name = button.getAttribute("data-setting");
    var value = button.getAttribute("data-value");
    var group = button.parentNode;
    findAll("button", group).forEach(function (other) { other.classList.toggle("thchat-choice-on", other === button); });
    settings()[name] = value;
    applySettings(settings());
    var reply = byId("thchat-settings-reply");
    if (reply) reply.textContent = "";
    saveSettings();
  }

  // Saves the panel's settings. One request at a time: a change made while one is under way is
  // sent when it is done, so the server always ends with what was picked last.
  var settingsSave = { busy: false, again: false };
  function saveSettings() {
    if (settingsSave.busy) {
      settingsSave.again = true;
      return;
    }
    settingsSave.busy = true;
    settingsSave.again = false;
    var showError = function (text) {
      var reply = byId("thchat-settings-reply");
      if (reply) reply.textContent = text;
    };
    request("settings", settings(), { formhash: true })
      .then(function (data) {
        if (!data.ok) showError(data.error);
      })
      .catch(function () {
        showError(lang("save_failed"));
      })
      .then(function () {
        settingsSave.busy = false;
        if (settingsSave.again) saveSettings();
      });
  }

  function closeSettings() {
    var open = byId("thchat-settings-popup");
    if (open) open.remove();
  }

  function showSettings(anchor) {
    if (!config.uid) {
      showLoginRequired(lang("settings_login"));
      return;
    }
    if (mobile) {
      openSheetNode(element("div", { className: "thchat-sheet-settings" }, [
        element("h4", { text: lang("settings_title") }),
        buildSettingsPanel(),
      ]));
      return;
    }
    var chat = byId("thchat");
    if (byId("thchat-settings-popup")) {
      closeSettings();
      return;
    }
    closeProfile();
    closeMessageMenu();
    var popup = element("div", { className: "thchat-popover", id: "thchat-settings-popup" }, [
      element("div", { className: "thchat-popover-title", text: lang("settings_title") }),
      buildSettingsPanel(),
    ]);
    chat.appendChild(popup);
    // Aligned with the button's right edge: under it, or above it when that doesn't fit (the
    // button is at the bottom of the chat).
    var at = anchor && anchor.getBoundingClientRect ? anchor.getBoundingClientRect() : chat.getBoundingClientRect();
    placePopover(popup, at.right - popup.offsetWidth, at.bottom + 4, at.top - 4);
  }

  // ---- the phone layout: drawer (online and private lists), menu, formatting bar ----

  function toggleDrawer(open) {
    var chat = byId("thchat");
    if (!chat) return;
    open = open === undefined ? !chat.classList.contains("thchat-drawer-open") : open;
    chat.classList.toggle("thchat-drawer-open", open);
    var button = find(".thchat-people-button");
    if (button) button.setAttribute("aria-expanded", open ? "true" : "false");
    if (open) closeMenu();
    state.mouseOverSideList = false;
  }

  function toggleMenu(open) {
    var menu = find(".thchat-menu");
    if (!menu) return;
    open = open === undefined ? menu.hidden : open;
    menu.hidden = !open;
    var button = find('.thchat-topbar [data-act="menu"]');
    if (button) button.setAttribute("aria-expanded", open ? "true" : "false");
  }
  function closeMenu() {
    toggleMenu(false);
  }

  function toggleTools() {
    var tools = find(".thchat-mobile-tools");
    var button = find(".thchat-format-button");
    if (!tools) return;
    tools.hidden = !tools.hidden;
    if (button) button.setAttribute("aria-expanded", tools.hidden ? "false" : "true");
  }

  // Wraps the selected text (or nothing, at the cursor) in a BBCode tag, cursor inside.
  function wrapSelection(open, close) {
    var input = messageInput();
    var start = input.selectionStart != null ? input.selectionStart : input.value.length;
    var end = input.selectionEnd != null ? input.selectionEnd : start;
    var selected = input.value.slice(start, end);
    input.value = input.value.slice(0, start) + open + selected + close + input.value.slice(end);
    input.focus();
    // After the closing tag when text was wrapped, otherwise between the tags.
    var caret = start + open.length + selected.length + (selected ? close.length : 0);
    input.setSelectionRange(caret, caret);
  }

  // Keeps the chat inside the part of the screen the on-screen keyboard leaves free.
  function fitToViewport() {
    var chat = byId("thchat");
    var viewport = window.visualViewport;
    if (!chat || !viewport) return;
    var atBottom = isScrolledToBottom();
    chat.style.height = viewport.height + "px";
    chat.style.top = viewport.offsetTop + "px";
    if (atBottom) {
      var content = byId("thchat-messages");
      if (content) content.scrollTop = content.scrollHeight;
    }
  }

  function goBack(link) {
    // Back to the page the chat was opened from, when it was this forum.
    var cameFromForum = document.referrer && document.referrer.indexOf(location.origin + "/") === 0;
    if (cameFromForum && history.length > 1) history.back();
    else location.href = link.href;
  }

  // ---- settings ----

  function applySettings(settings) {
    var chat = byId("thchat");
    if (settings.theme === "light" || settings.theme === "dark") {
      config.theme = settings.theme;
      chat.classList.remove("thchat-light", "thchat-dark");
      chat.classList.add("thchat-" + settings.theme);
      if (emojiPicker) {
        emojiPicker.classList.remove("light", "dark");
        emojiPicker.classList.add(settings.theme);
      }
    }
    if (settings.font_size) byId("thchat-messages").style.fontSize = settings.font_size;
    if (settings.chat_height) {
      config.chatHeight = parseInt(settings.chat_height, 10);
      resizeChat();
    }
    scrollChat(true);
  }


  // ---- uploads ----

  function uploadImage(file) {
    var label = byId("thchat-upload-label");
    var fileInput = byId("thchat-upload-input");
    if (label) label.textContent = lang("uploading");
    if (fileInput) fileInput.disabled = true;
    var formData = new FormData();
    formData.append("pictures", file);
    request("upload", formData, { formhash: true, timeout: 0 })
      .then(function (data) {
        if (data && data.url) {
          if (window.seditor_insertunit) seditor_insertunit("thchat-editor-", "[img]" + data.url + "[/img]", "");
          else messageInput().value += "[img]" + data.url + "[/img]";
          messageInput().focus();
        } else {
          showAlert((data && data.error) || lang("upload_failed"), "error");
        }
      })
      .catch(function () {
        showAlert(lang("upload_failed"), "error", { label: lang("retry"), run: function () { uploadImage(file); } });
      })
      .finally(function () {
        if (label) label.textContent = lang("upload_image");
        if (fileInput) {
          fileInput.disabled = false;
          fileInput.value = "";
        }
      });
  }

  // ---- emoji picker (loaded on first use) ----

  function toggleEmojiPicker() {
    var popup = byId("thchat-emoji-popup");
    if (!popup) return;
    if (visible(popup)) {
      hide(popup);
      return;
    }
    closeGifPicker();
    show(popup);
    if (emojiPicker) return;
    popup.innerHTML = "";
    popup.appendChild(element("div", { style: "padding:20px;text-align:center;", text: lang("emoji_loading") }));
    import(new URL("vendor/emoji-picker-element/picker.js", SCRIPT_URL).href)
      .then(function () {
        // Data file static/js/vendor/emoji-picker-element-data/<emojiLocale>.json (th, en, zh, zh-hant).
        var emojiLocale = String(config.emojiLocale || "en").toLowerCase().replace(/[^a-z-]/g, "");
        emojiPicker = document.createElement("emoji-picker");
        emojiPicker.setAttribute("locale", emojiLocale);
        emojiPicker.setAttribute("data-source", new URL("vendor/emoji-picker-element-data/" + emojiLocale + ".json", SCRIPT_URL).href);
        emojiPicker.classList.add(config.theme === "dark" ? "dark" : "light");
        // Without labels from the language file the picker keeps its own English ones.
        if (config.emojiPicker) emojiPicker.i18n = config.emojiPicker;
        emojiPicker.addEventListener("emoji-click", function (e) {
          var input = messageInput();
          var position = input.selectionStart != null ? input.selectionStart : input.value.length;
          input.value = input.value.slice(0, position) + e.detail.unicode + input.value.slice(input.selectionEnd != null ? input.selectionEnd : position);
          input.focus();
          hide(popup);
        });
        popup.innerHTML = "";
        popup.appendChild(emojiPicker);
      })
      .catch(function () {
        popup.innerHTML = "";
        popup.appendChild(element("div", { style: "padding:20px;text-align:center;", text: lang("emoji_failed") }));
      });
  }

  // ---- GIF picker (GIF search by KLIPY; config.gif from class_THChatPage.php) ----
  // KLIPY's rules: search and GIFs load straight from KLIPY in the browser, results keep
  // KLIPY's order, and the search box says "Search KLIPY" (not translated, their wording).

  var KLIPY_API = "https://api.klipy.com/api/v1/";
  var GIF_ROW_HEIGHT = 96; // px, the height of a row of results
  var gifState = { query: null, page: 0, hasNext: false, loading: false, sending: false, timer: 0, request: 0 };

  function klipyUrl(path) {
    return KLIPY_API + encodeURIComponent(config.gif.key) + "/gifs/" + path;
  }

  // The first of the sizes (hd, md, sm, xs) that has a WebP or GIF file: {url, width, height}.
  function gifFile(item, sizes) {
    for (var i = 0; i < sizes.length; i++) {
      var size = item.file && item.file[sizes[i]];
      var file = size && (size.webp || size.gif);
      if (file && file.url && file.width > 0 && file.height > 0) return file;
    }
    return null;
  }

  function gifNote(text) {
    return element("div", { className: "thchat-gif-note", text: text });
  }

  // One result: a GIF button, or an ad when ads are turned on for the key (KLIPY Partner Panel).
  function gifItem(item) {
    if (item.type === "ad") {
      if (!item.content) return null;
      // A sandbox without allow-same-origin: the ad can't reach the page.
      var frame = element("iframe", { className: "thchat-gif-ad", sandbox: "allow-scripts allow-popups allow-popups-to-escape-sandbox", width: item.width || null, height: item.height || null, title: "Ad" });
      frame.srcdoc = item.content;
      return frame;
    }
    var preview = gifFile(item, ["sm", "xs", "md"]);
    if (!preview) return null;
    var ratio = preview.width / preview.height;
    var button = element("button", { type: "button", className: "thchat-gif-item", title: item.title || null, style: "flex-grow:" + ratio.toFixed(3) + ";flex-basis:" + Math.round(ratio * GIF_ROW_HEIGHT) + "px" }, [
      element("img", { src: preview.url, alt: item.title || "GIF", loading: "lazy" }),
    ]);
    button.thchatGif = item;
    return button;
  }

  // Loads page `page` of the trending GIFs (no query) or of a search into the picker.
  function loadGifs(query, page) {
    var grid = find("#thchat-gif-popup .thchat-gif-grid");
    if (!grid) return;
    var id = ++gifState.request;
    gifState.loading = true;
    if (page === 1) {
      grid.innerHTML = "";
      grid.scrollTop = 0;
      grid.appendChild(gifNote(lang("gif_loading")));
    }
    var params = new URLSearchParams({
      page: page,
      per_page: 24,
      customer_id: config.gif.customer,
      locale: config.gif.locale,
      content_filter: config.gif.filter,
      format_filter: "webp,gif",
    });
    if (query) params.set("q", query);
    fetch(klipyUrl((query ? "search" : "trending") + "?" + params.toString()), { credentials: "omit" })
      .then(function (response) {
        return response.json();
      })
      .then(function (data) {
        if (id !== gifState.request) return;
        if (page === 1) grid.innerHTML = "";
        if (!data || !data.result || !data.data) {
          // KLIPY's own message helps the admin (a wrong key, the hourly limit of a test key).
          var reason = data && data.errors && data.errors.message ? String(data.errors.message) : "";
          grid.appendChild(gifNote(lang("gif_failed") + (reason ? " (" + reason + ")" : "")));
          gifState.hasNext = false;
          return;
        }
        (data.data.data || []).forEach(function (item) {
          var node = gifItem(item);
          if (node) grid.appendChild(node);
        });
        gifState.query = query;
        gifState.page = page;
        gifState.hasNext = !!data.data.has_next;
        if (page === 1 && !grid.firstChild) grid.appendChild(gifNote(lang("gif_empty")));
      })
      .catch(function () {
        if (id !== gifState.request) return;
        if (page === 1) grid.innerHTML = "";
        grid.appendChild(gifNote(lang("gif_failed")));
        gifState.hasNext = false;
      })
      .finally(function () {
        if (id === gifState.request) gifState.loading = false;
      });
  }

  function buildGifPicker(popup) {
    var search = element("input", { type: "search", className: "thchat-gif-search", placeholder: "Search KLIPY", autocomplete: "off", enterkeyhint: "search", maxlength: 100 });
    var grid = element("div", { className: "thchat-gif-grid" });
    popup.appendChild(search);
    popup.appendChild(grid);
    popup.appendChild(element("div", { className: "thchat-gif-footer", text: "Powered by KLIPY" }));
    search.addEventListener("input", function () {
      clearTimeout(gifState.timer);
      gifState.timer = setTimeout(function () {
        loadGifs(search.value.trim(), 1);
      }, 400);
    });
    search.addEventListener("keydown", function (e) {
      if (e.key === "Escape") {
        e.preventDefault();
        closeGifPicker();
        messageInput().focus();
      } else if (e.key === "Enter") {
        e.preventDefault();
        clearTimeout(gifState.timer);
        if (search.value.trim() !== gifState.query) loadGifs(search.value.trim(), 1);
      }
    });
    grid.addEventListener("scroll", function () {
      if (gifState.hasNext && !gifState.loading && grid.scrollTop + grid.clientHeight > grid.scrollHeight - 200) {
        loadGifs(gifState.query, gifState.page + 1);
      }
    });
    grid.addEventListener("click", function (e) {
      var button = e.target.closest(".thchat-gif-item");
      if (button && button.thchatGif) sendGif(button.thchatGif);
    });
  }

  // Opens the picker, searching for query when given (/gif query); otherwise as it was left.
  function openGifPicker(query) {
    var popup = byId("thchat-gif-popup");
    if (!popup || !config.gif) return;
    hide(byId("thchat-emoji-popup"));
    if (!popup.firstChild) buildGifPicker(popup);
    show(popup, "flex");
    var search = find(".thchat-gif-search", popup);
    if (typeof query === "string") search.value = query;
    var wanted = search.value.trim();
    if (wanted !== gifState.query || !find(".thchat-gif-item", popup)) loadGifs(wanted, 1);
    // Not on phones, where it would open the keyboard over the results.
    if (!touch) search.focus();
  }

  function closeGifPicker() {
    hide(byId("thchat-gif-popup"));
  }

  function toggleGifPicker() {
    if (visible(byId("thchat-gif-popup"))) closeGifPicker();
    else openGifPicker();
  }

  // Sends a GIF as a message, to the open room, as the reply being written (if any).
  function sendGif(item, sent) {
    var file = gifFile(item, ["md", "sm", "hd"]);
    if (!file || gifState.sending) return;
    gifState.sending = true;
    if (!sent) {
      var replyId = state.command ? 0 : state.replyId;
      sent = { room: state.room, toUid: state.toUid, replyId: replyId, replyPart: replyId ? state.replyPart : "" };
    }
    var room = sent.room;
    var query = gifState.query || "";
    request(
      "send",
      {
        gifUrl: file.url,
        gifWidth: file.width,
        gifHeight: file.height,
        gifTitle: item.title || "",
        seq: state.seq,
        lastId: state.lastId,
        toUid: sent.toUid,
        replyId: sent.replyId,
        replyPart: sent.replyPart,
        room: room,
      },
      { formhash: true }
    )
      .then(function (data) {
        if (!data.ok) {
          showAlert(data.error, "error");
          return;
        }
        closeGifPicker();
        shareGif(item, query);
        if (sent.replyId && state.room === room && state.replyId === sent.replyId && !state.command) cancelCommand(true);
        if (room !== state.room) return; // The user switched rooms while this was sending.
        if (data.reset) {
          openRoom();
          return;
        }
        state.forceStickToBottom = true;
        applyUpdate(data);
        afterPrivateSend(room);
      })
      .catch(function () {
        showAlert(lang("send_failed"), "error", { label: lang("retry"), run: function () { sendGif(item, sent); } });
      })
      .finally(function () {
        gifState.sending = false;
      });
  }

  // Tells KLIPY a GIF was sent (their Share Trigger API, for their statistics); errors don't matter.
  function shareGif(item, query) {
    if (!item.slug) return;
    fetch(klipyUrl("share/" + encodeURIComponent(item.slug)), {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ customer_id: config.gif.customer, q: query }),
      credentials: "omit",
    }).catch(function () {});
  }

  // Marks tab list (0 = online, 1 = private) as the active one, and stops any pulse.
  function showTab(list) {
    findAll(".thchat-tab").forEach(function (tab) { tab.classList.remove("thchat-active", "thchat-tab-pending"); });
    var tab = find(list ? ".thchat-tab-private" : ".thchat-tab-general");
    if (tab) tab.classList.add("thchat-active");
  }

  // Asks for the other list (0 = online, 1 = private chats). The list on show stays until the
  // other one arrives, meanwhile the clicked tab pulses; then renderSideList() swaps the lists
  // and the active tab together.
  function switchList(list) {
    // Guests have no private chats: the same warning as when they send a message.
    if (list && !config.uid) {
      showLoginRequired();
      return;
    }
    var room = state.room;
    state.list = list;
    var shown = state.sideListShown;
    findAll(".thchat-tab").forEach(function (tab) { tab.classList.remove("thchat-tab-pending"); });
    if (list === shown && state.started) {
      showTab(list); // back to the list on show before the other one came: nothing to wait for
    } else {
      var tab = find(list ? ".thchat-tab-private" : ".thchat-tab-general");
      if (tab) tab.classList.add("thchat-tab-pending");
    }
    // The online tab leaves an open private chat (and loads the general room).
    if (!list && (state.toUid || state.room)) openPrivateChat(0);
    if (!state.started) {
      openRoom();
      return;
    }
    if (state.room !== room) return; // openPrivateChat() is already loading the general room
    if (list === shown) return;
    // A poll asks for the other list, because it isn't the one on show (state.sideListShown).
    pollNow(false);
  }

  function reloadChat() {
    showAlert(lang("reloading"));
    state.list = 0;
    state.room = 0;
    showTab(0);
    openPrivateChat(0);
    openRoom();
  }

  // ---- events ----

  function handleClick(e) {
    var target = e.target.closest ? e.target.closest("[data-act], a.thchat-mention[data-name]") : null;
    if (!target || !byId("thchat").contains(target) && !target.closest("#thchat-emoji-popup")) return;
    var action = target.getAttribute("data-act");
    if (!action && target.classList.contains("thchat-mention")) action = "mention";
    // Links in the notice still open; only a tap elsewhere on it expands it.
    if (action === "notice" && e.target.closest("a[href]")) return;
    var id = parseInt(target.getAttribute("data-id"), 10);
    var uid = parseInt(target.getAttribute("data-uid"), 10);
    var name = target.getAttribute("data-name");
    if (target.closest(".thchat-row-bar")) selectRow(null);
    // On the phone, choosing someone in the drawer or the sheet goes back to the chat.
    if (mobile && /^(at|private|profile|settings|edit-notice|help|addon-fill)$/.test(action)) {
      toggleDrawer(false);
      closeMenu();
      if (action !== "profile" && action !== "settings") closeSheet();
    }
    if (action !== "message-menu") closeMessageMenu();
    // A choice in the member menu closes it (ban and unban close it once confirmed).
    var fromProfile = !!target.closest("#thchat-profile-popup");
    if (fromProfile && action !== "ban" && action !== "unban") closeProfile();
    switch (action) {
      case "message-menu": {
        var at = target.getBoundingClientRect();
        openMessageMenu(id, at.left, at.bottom);
        break;
      }
      case "reply": startReply(id); break;
      case "reply-part": startReply(id, target.getAttribute("data-part")); break;
      // A deleted or gone original: the line already says so, there's nothing to go to.
      case "jump": if (!target.classList.contains("thchat-reply-missing")) jumpTo(id); break;
      case "at": mention(name); break;
      case "mention": showMentionProfile(target, target); break;
      case "private": openPrivateChat(uid); break;
      case "edit": startEdit(id); break;
      case "delete": deleteMessage(id); break;
      // Next to the avatar picture itself when that was clicked (its link has no size of its own).
      case "profile": showProfile(uid, e.target.tagName === "IMG" ? e.target : target); break;
      case "discuz-window":
        if (!window.showWindow) return; // follow the link
        closeProfile();
        showWindow(target.getAttribute("data-window"), target.getAttribute("href"), "get", 0);
        break;
      case "settings": showSettings(fromProfile ? byId("thchat-settings-button") : target); break;
      case "choose-setting": chooseSetting(target); break;
      case "ban": banMember(name, target.getAttribute("data-duration")); break;
      case "unban": unbanMember(name); break;
      case "cancel": cancelCommand(false); break;
      case "leave": openPrivateChat(0); break;
      case "reload": openRoom(); break;
      case "back": goBack(target); break;
      case "drawer": toggleDrawer(); break;
      case "menu": toggleMenu(); break;
      case "close-sheet": closeSheet(); break;
      case "notice": target.classList.toggle("thchat-notice-open"); break;
      case "edit-notice": startNoticeEdit(); break;
      case "addon-command": postText("/" + target.getAttribute("data-command"), true); break;
      case "addon-fill": fillInput(target.getAttribute("data-fill")); break;
      case "help": showHelp(); break;
      case "tools": toggleTools(); break;
      case "wrap": wrapSelection(target.getAttribute("data-open"), target.getAttribute("data-close")); break;
      case "send": send(); messageInput().focus(); break;
      default: return;
    }
    e.preventDefault();
  }

  // Touch screens: swiping a message to the right replies to it (like LINE and Telegram). The
  // message follows the finger; past SWIPE_REPLY pixels it replies when let go. A mostly
  // vertical move is left to scrolling.
  var SWIPE_REPLY = 56;
  function initSwipeToReply(content) {
    var swipe = null;
    var reset = function (row) {
      row.classList.remove("thchat-swiping", "thchat-swipe-ready");
      row.style.transform = "";
    };
    content.addEventListener("touchstart", function (e) {
      swipe = null;
      if (e.touches.length !== 1) return;
      var row = e.target.closest(".thchat-row[data-id]");
      if (!row || e.target.closest("a[href]:not([href^='javascript']), button, input")) return;
      swipe = { row: row, x: e.touches[0].clientX, y: e.touches[0].clientY, dx: 0, active: false };
    }, { passive: true });
    content.addEventListener("touchmove", function (e) {
      if (!swipe) return;
      var dx = e.touches[0].clientX - swipe.x;
      var dy = e.touches[0].clientY - swipe.y;
      if (!swipe.active) {
        if (Math.abs(dy) > 10 && Math.abs(dy) >= Math.abs(dx)) {
          swipe = null; // scrolling
          return;
        }
        if (dx < 12 || dx < Math.abs(dy) * 1.5) return;
        swipe.active = true;
        swipe.row.classList.add("thchat-swiping");
      }
      swipe.dx = dx;
      swipe.row.style.transform = "translateX(" + Math.max(0, Math.min(dx, SWIPE_REPLY + 16)) + "px)";
      swipe.row.classList.toggle("thchat-swipe-ready", dx >= SWIPE_REPLY);
    }, { passive: true });
    var finish = function () {
      if (!swipe || !swipe.active) {
        swipe = null;
        return;
      }
      var row = swipe.row;
      var replied = swipe.dx >= SWIPE_REPLY;
      reset(row);
      swipe = null;
      // The tap that ends a swipe doesn't also open the message's action bar.
      content.setAttribute("data-swiped", String(Date.now()));
      if (replied) startReply(parseInt(row.getAttribute("data-id"), 10));
    };
    content.addEventListener("touchend", finish);
    content.addEventListener("touchcancel", finish);
  }

  function init() {
    var chat = byId("thchat");
    if (!chat) return;
    chat.appendChild(element("div", { id: "thchat-announce", className: "thchat-sr-only", "aria-live": "polite" }));
    resizeChat();
    hide(find(".thchat-banners"));
    chat.addEventListener("click", handleClick);

    var input = messageInput();
    picker = createPicker(input);
    // Not while an input method is composing (its Enter and arrow keys are its own).
    input.addEventListener("input", function (e) {
      if (!e.isComposing) updatePicker();
      clearTimeout(draftTimer);
      draftTimer = setTimeout(saveDraft, 400);
    });
    // Leaving the page: the last keys typed are kept too.
    window.addEventListener("pagehide", function () {
      if (draftTimer) saveDraft();
    });
    input.addEventListener("compositionend", updatePicker);
    input.addEventListener("keydown", function (e) {
      if (e.isComposing || e.keyCode === 229) return;
      if (picker.handleKey(e)) return;
      if (e.key === "Enter") {
        e.preventDefault();
        send();
      } else if (e.key === "Escape") {
        if (visible(byId("thchat-gif-popup"))) closeGifPicker();
        else if (state.replyId || state.command) cancelCommand(false);
        else openPrivateChat(0);
      } else if (e.key === "ArrowUp" && input.value === "") {
        var lastOwnRow = findAll('#thchat-messages .thchat-row[data-edit="1"]').filter(function (row) {
          return parseInt(row.getAttribute("data-uid"), 10) === config.uid;
        }).pop();
        if (lastOwnRow) {
          e.preventDefault();
          startEdit(parseInt(lastOwnRow.getAttribute("data-id"), 10));
        }
      }
    });
    input.addEventListener("paste", function (e) {
      var clipboard = e.clipboardData;
      // Pasting a picture uploads it, where the upload button is shown (THChatPage::can_upload()).
      if (byId("thchat-upload-button") && clipboard && clipboard.files && clipboard.files.length === 1 && /^image\//.test(clipboard.files[0].type)) {
        e.preventDefault();
        uploadImage(clipboard.files[0]);
      }
    });

    var uploadButton = byId("thchat-upload-button");
    var fileInput = byId("thchat-upload-input");
    if (uploadButton && fileInput) uploadButton.addEventListener("click", function () { fileInput.click(); });
    if (fileInput) fileInput.addEventListener("change", function () {
      if (fileInput.files && fileInput.files.length) uploadImage(fileInput.files[0]);
    });

    var emojiButton = byId("thchat-emoji-button");
    if (emojiButton) emojiButton.addEventListener("click", function (e) {
      e.stopPropagation();
      toggleEmojiPicker();
    });
    document.addEventListener("click", function (e) {
      var popup = byId("thchat-emoji-popup");
      if (popup && visible(popup) && !popup.contains(e.target) && e.target.id !== "thchat-emoji-button") hide(popup);
    });

    var gifButton = byId("thchat-gif-button");
    if (gifButton) gifButton.addEventListener("click", function (e) {
      e.stopPropagation();
      toggleGifPicker();
    });
    document.addEventListener("click", function (e) {
      var popup = byId("thchat-gif-popup");
      if (popup && visible(popup) && !popup.contains(e.target) && !e.target.closest("#thchat-gif-button")) closeGifPicker();
    });

    var generalTab = find(".thchat-tab-general");
    var privateTab = find(".thchat-tab-private");
    if (generalTab) generalTab.addEventListener("click", function () { switchList(0); });
    if (privateTab) privateTab.addEventListener("click", function () { switchList(1); });

    var newMessagesBar = byId("thchat-new-messages");
    if (newMessagesBar) newMessagesBar.addEventListener("click", function () { scrollChat(true); });
    var content = byId("thchat-messages");
    messageKeys(content);
    content.addEventListener("scroll", function () {
      if (isScrolledToBottom()) hide(newMessagesBar);
      closeMessageMenu();
      if (content.scrollTop < 150) loadOlder();
    });
    // Right-clicking a message opens its menu instead of the browser's (the ⋯ button opens the
    // same one). Touch screens keep their own bar, from a tap.
    if (!touch) {
      chat.addEventListener("contextmenu", function (e) {
        if (!e.target.closest) return;
        var point = { left: e.clientX, top: e.clientY, bottom: e.clientY };
        // A member: their name or avatar anywhere, an @name, or their card in the online list.
        var member = e.target.closest('[data-act="profile"][data-uid]');
        var mentionLink = !member && e.target.closest("a.thchat-mention[data-name]");
        if (mentionLink) {
          e.preventDefault();
          showMentionProfile(mentionLink, point);
          return;
        }
        var card = !member && e.target.closest("#thchat-side-list .thchat-side-card");
        if (card) member = find("[data-uid]", card);
        if (member) {
          e.preventDefault();
          showProfile(member.getAttribute("data-uid"), point);
          return;
        }
        var row = e.target.closest("#thchat-messages .thchat-row[data-id]");
        if (!row || e.target.closest("a[href]:not([href^='javascript']), img")) return;
        // Selected text keeps the browser's menu (Copy, Search...).
        if (window.getSelection && String(window.getSelection()) !== "") return;
        e.preventDefault();
        var fromKeys = e.target === row && !e.clientX && !e.clientY;
        var box = row.getBoundingClientRect();
        openMessageMenu(parseInt(row.getAttribute("data-id"), 10), fromKeys ? box.left + 24 : e.clientX, fromKeys ? box.top + 24 : e.clientY);
      });
    }
    // Selecting text in a message offers to reply with just that part.
    document.addEventListener("selectionchange", function () {
      clearTimeout(selectionTimer);
      selectionTimer = setTimeout(updateSelectionReply, 200);
    });
    content.addEventListener("scroll", hideSelectionReply);
    if (!touch) {
      content.addEventListener("click", function (e) {
        if (!e.altKey || e.target.closest("a[href]:not([href^='javascript']), [data-act]")) return;
        var row = e.target.closest(".thchat-row[data-id]");
        if (!row) return;
        e.preventDefault();
        startReply(parseInt(row.getAttribute("data-id"), 10));
      });
    } else {
      initSwipeToReply(content);
    }
    document.addEventListener("click", function (e) {
      if (!e.target.closest || !e.target.closest("#thchat-message-menu, [data-act='message-menu']")) closeMessageMenu();
      if (!e.target.closest || !e.target.closest("#thchat-settings-popup, [data-act='settings']")) closeSettings();
      if (!e.target.closest || !e.target.closest("#thchat-profile-popup, [data-act='profile'], a.thchat-mention[data-name]")) closeProfile();
    });
    document.addEventListener("keydown", function (e) {
      if (e.key === "Escape") {
        closeMessageMenu();
        closeSettings();
        closeProfile();
      }
    });
    if (touch) {
      chat.classList.add("thchat-touch");
      content.addEventListener("click", function (e) {
        if (e.target.closest("a, button, input, img, [data-act]")) return;
        if (Date.now() - parseInt(content.getAttribute("data-swiped") || "0", 10) < 500) return;
        selectRow(e.target.closest(".thchat-row[data-id]"));
      });
    }
    // Uploaded images can be removed by the auto clean-up; show a placeholder instead of a broken image.
    content.addEventListener("error", function (e) {
      var img = e.target;
      if (img && img.tagName === "IMG" && !img.getAttribute("data-thchat-missing")) {
        img.setAttribute("data-thchat-missing", "1");
        img.src = "source/plugin/th_chat/static/images/not_found.jpg";
      }
    }, true);

    var sideList = byId("thchat-side-list");
    if (sideList) {
      // Only a mouse: a tap also "enters" the list and may never leave it.
      sideList.addEventListener("pointerenter", function (e) { if (e.pointerType === "mouse") state.mouseOverSideList = true; });
      sideList.addEventListener("pointerleave", function () { state.mouseOverSideList = false; });
    }

    if (mobile) initMobile(chat);
    // #private-<uid> in the address (links in notifications) opens that private chat.
    var linkedChat = /^#private-(\d+)$/.exec(location.hash || "");
    if (linkedChat && config.uid) openPrivateChat(linkedChat[1]);
    else openRoom();
  }

  function initMobile(chat) {
    document.documentElement.classList.add("thchat-fullscreen");
    if (window.visualViewport) {
      window.visualViewport.addEventListener("resize", fitToViewport);
      window.visualViewport.addEventListener("scroll", fitToViewport);
      fitToViewport();
    }
    // Buttons next to the message box don't take the focus from it, so the keyboard stays open.
    var composer = find(".thchat-composer", chat);
    if (composer) composer.addEventListener("mousedown", function (e) {
      if (e.target.closest("button")) e.preventDefault();
    });
    document.addEventListener("click", function (e) {
      var menu = find(".thchat-menu");
      if (menu && !menu.hidden && !e.target.closest('.thchat-menu, .thchat-topbar [data-act="menu"]')) closeMenu();
    });
    document.addEventListener("keydown", function (e) {
      if (e.key !== "Escape") return;
      closeSheet();
      closeMenu();
      toggleDrawer(false);
    });
  }

  // ---- functions for templates and popup windows (onclick attributes) ----

  window.THChat = {
    alert: showAlert,
    open: openRoom,
    reload: reloadChat,
    send: send,
    mention: mention,
    reply: startReply,
    openPrivateChat: openPrivateChat,
    editNotice: startNoticeEdit,
    cancelCommand: function () { cancelCommand(false); },
    banMember: banMember,
    unbanMember: unbanMember,
    // From outside the chat (the profile window's link): opened after the click that asked for
    // it has finished, or the click would close it again (see the document click listener).
    showSettings: function () {
      setTimeout(function () {
        showSettings(byId("thchat-settings-button"));
      }, 0);
    },
  };

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
