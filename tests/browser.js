// Browser tests of the chat page on a test forum, with two members signed in (A and B), each in
// a browser of their own. Run with tools/browser-test.sh, which gets playwright-core:
//
//   THCHAT_URL=http://localhost:8088/ \
//   THCHAT_COOKIE_A="$(php tests/browser_cookie.php /path/to/discuz 2)" \
//   THCHAT_COOKIE_B="$(php tests/browser_cookie.php /path/to/discuz 3)" \
//   tools/browser-test.sh
//
// It uses Google Chrome (THCHAT_CHANNEL=msedge for Edge, THCHAT_HEADED=1 to watch). The messages
// it sends stay in the chat. Exit code 0 when every check passes.
"use strict";
const { chromium } = require("playwright-core");

const base = (process.env.THCHAT_URL || "http://localhost:8088/").replace(/\/?$/, "/");
const page = base + "forum.php";
let passes = 0;
let failures = 0;

function check(name, ok, detail) {
  if (ok) passes++;
  else failures++;
  console.log((ok ? "ok   - " : "FAIL - ") + name + (ok || detail === undefined ? "" : "\n       " + JSON.stringify(detail)));
}

function cookies(line) {
  return String(line || "")
    .split(";")
    .map((part) => part.trim())
    .filter(Boolean)
    .map((part) => {
      const at = part.indexOf("=");
      return { name: part.slice(0, at), value: part.slice(at + 1), url: base };
    });
}

// Waits until fn(arg) is true in the page; false after timeout.
async function until(tab, fn, arg, timeout) {
  try {
    await tab.waitForFunction(fn, arg, { timeout: timeout || 15000, polling: 250 });
    return true;
  } catch (e) {
    return false;
  }
}

async function member(browser, cookieLine, options) {
  const context = await browser.newContext(options || {});
  await context.addCookies(cookies(cookieLine));
  const tab = await context.newPage();
  tab.errors = [];
  tab.on("pageerror", (error) => tab.errors.push(error.message));
  await tab.goto(page);
  const opened = await until(tab, () => !!document.querySelector("#thchat-messages .thchat-message-list"));
  const uid = await tab.evaluate(() => (window.THChatConfig || {}).uid || 0);
  return { context, tab, opened, uid };
}

const hasText = (text) => document.getElementById("thchat-messages").textContent.includes(text);
const rowCount = () => document.querySelectorAll("#thchat-messages .thchat-row[data-id]").length;

async function send(tab, text) {
  await tab.fill("#thchat-editor-message", text);
  await tab.press("#thchat-editor-message", "Enter");
}

(async () => {
  if (!process.env.THCHAT_COOKIE_A || !process.env.THCHAT_COOKIE_B) {
    console.error("Set THCHAT_COOKIE_A and THCHAT_COOKIE_B (tests/browser_cookie.php).");
    process.exit(2);
  }
  const browser = await chromium.launch({ channel: process.env.THCHAT_CHANNEL || "chrome", headless: !process.env.THCHAT_HEADED });
  const tag = "bt" + Date.now();
  try {
    const a = await member(browser, process.env.THCHAT_COOKIE_A);
    const b = await member(browser, process.env.THCHAT_COOKIE_B);
    check("A: the chat opens, signed in", a.opened && a.uid > 0, a.uid);
    check("B: the chat opens, signed in as someone else", b.opened && b.uid > 0 && b.uid !== a.uid, b.uid);

    // ---- sending, receiving, the title count and screen readers ----
    await b.tab.evaluate(() => {
      document.hasFocus = () => false; // B is in another window
    });
    await send(a.tab, "hello " + tag);
    check("A: the message shows", await until(a.tab, hasText, "hello " + tag));
    check("B: it arrives", await until(b.tab, hasText, "hello " + tag));
    check("B (away): the title counts it", await until(b.tab, () => /^\(\d+\) /.test(document.title)), await b.tab.title());
    const announced = await b.tab.evaluate(() => (document.getElementById("thchat-announce") || {}).textContent || "");
    check("B: screen readers hear it", /\S: hello bt\d+/.test(announced) && announced.includes("hello " + tag), announced);
    await b.tab.evaluate(() => {
      document.hasFocus = () => true;
      window.dispatchEvent(new Event("focus"));
    });
    check("B (back): the count goes", !/^\(\d+\) /.test(await b.tab.title()), await b.tab.title());

    // ---- a reply ----
    const id = await b.tab.evaluate((text) => {
      const row = [...document.querySelectorAll("#thchat-messages .thchat-row[data-id]")].filter((r) => r.textContent.includes(text)).pop();
      return row ? parseInt(row.getAttribute("data-id"), 10) : 0;
    }, "hello " + tag);
    await b.tab.evaluate((id) => window.THChat.reply(id), id);
    await send(b.tab, "reply " + tag);
    check(
      "A: B's reply shows what it answers",
      await until(a.tab, (texts) => {
        const row = [...document.querySelectorAll("#thchat-messages .thchat-row")].find((r) => r.textContent.includes(texts[0]));
        const strip = row && row.querySelector(".thchat-reply");
        return !!strip && strip.textContent.includes(texts[1]);
      }, ["reply " + tag, "hello " + tag])
    );

    // ---- the message menu from the keyboard ----
    await a.tab.focus("#thchat-messages");
    await a.tab.keyboard.press("End");
    const focusedRow = await a.tab.evaluate(() => document.activeElement && document.activeElement.classList.contains("thchat-row"));
    await a.tab.keyboard.press("ArrowUp");
    const movedUp = await a.tab.evaluate(() => {
      const rows = [...document.querySelectorAll("#thchat-messages .thchat-row[data-id]")];
      return rows.indexOf(document.activeElement) === rows.length - 2;
    });
    check("A: the arrows go from message to message", focusedRow && movedUp);
    await a.tab.keyboard.press("Enter");
    const menu = await a.tab.evaluate(() => {
      const open = document.getElementById("thchat-message-menu");
      return { open: !!open, role: open && open.getAttribute("role"), focused: document.activeElement && document.activeElement.getAttribute("role") };
    });
    check("A: Enter opens the message's menu, its first item focused", menu.open && menu.role === "menu" && menu.focused === "menuitem", menu);
    await a.tab.keyboard.press("ArrowDown");
    const second = await a.tab.evaluate(() => [...document.querySelectorAll("#thchat-message-menu [role=menuitem]")].indexOf(document.activeElement));
    check("A: the arrows move in the menu", second === 1, second);
    await a.tab.keyboard.press("Escape");
    const back = await a.tab.evaluate(() => !document.getElementById("thchat-message-menu") && document.activeElement.classList.contains("thchat-row"));
    check("A: Escape closes it and goes back to the message", back);

    // ---- a private chat ----
    const unreadBefore = await b.tab.evaluate(() => parseInt((document.getElementById("thchat-unread-count") || {}).textContent, 10) || 0);
    await a.tab.evaluate((uid) => window.THChat.openPrivateChat(uid), b.uid);
    await until(a.tab, () => !document.querySelector("#thchat-messages .thchat-message-list") || true);
    await a.tab.waitForTimeout(1500);
    await send(a.tab, "private " + tag);
    check("A: the private message shows", await until(a.tab, hasText, "private " + tag));
    check("B: the unread number goes up", await until(b.tab, (n) => (parseInt((document.getElementById("thchat-unread-count") || {}).textContent, 10) || 0) > n, unreadBefore));
    check("B: not in the general chat", !(await b.tab.evaluate(hasText, "private " + tag)));
    await a.tab.evaluate(() => window.THChat.openPrivateChat(0));
    await a.tab.waitForTimeout(1500);

    // ---- a draft survives a reload ----
    await a.tab.fill("#thchat-editor-message", "draft " + tag);
    await a.tab.waitForTimeout(700);
    await a.tab.reload();
    await until(a.tab, () => !!document.querySelector("#thchat-messages .thchat-message-list"));
    check("A: the half-typed message is back after a reload", await until(a.tab, (t) => document.getElementById("thchat-editor-message").value === t, "draft " + tag, 5000));
    await a.tab.press("#thchat-editor-message", "Enter");
    await until(a.tab, hasText, "draft " + tag);
    await a.tab.waitForTimeout(500);
    await a.tab.reload();
    await until(a.tab, () => !!document.querySelector("#thchat-messages .thchat-message-list"));
    await a.tab.waitForTimeout(1000);
    check("A: once sent, it's gone", (await a.tab.inputValue("#thchat-editor-message")) === "");

    // ---- older messages ----
    const before = await a.tab.evaluate(rowCount);
    const full = await a.tab.evaluate((n) => n >= ((window.THChatConfig || {}).maxScreenMessages || 1e9), before);
    if (full) {
      await a.tab.evaluate(() => {
        document.getElementById("thchat-messages").scrollTop = 0;
      });
      await a.tab.mouse.move(10, 10);
      await a.tab.hover("#thchat-messages");
      await a.tab.mouse.wheel(0, -2000);
      check("A: scrolling up loads older messages", await until(a.tab, (n) => document.querySelectorAll("#thchat-messages .thchat-row[data-id]").length > n, before), before);
    } else {
      console.log("skip - older messages: the chat has too few messages (" + before + ")");
    }

    // ---- less motion ----
    const calm = await member(browser, process.env.THCHAT_COOKIE_A, { reducedMotion: "reduce" });
    const duration = await calm.tab.evaluate(() => {
      const probe = document.createElement("div");
      probe.style.transition = "opacity 1s";
      probe.style.animation = "none 2s";
      document.getElementById("thchat").appendChild(probe);
      const style = getComputedStyle(probe);
      return [parseFloat(style.transitionDuration), parseFloat(style.animationDuration)];
    });
    check("less motion when the system asks for it", duration[0] < 0.01 && duration[1] < 0.01, duration);
    await calm.context.close();

    check("no script errors", !a.tab.errors.length && !b.tab.errors.length, a.tab.errors.concat(b.tab.errors));
  } catch (error) {
    check("ran to the end", false, String(error && error.stack ? error.stack : error));
  } finally {
    await browser.close();
  }
  console.log("\n" + passes + " passed, " + failures + " failed");
  process.exit(failures ? 1 : 0);
})();
