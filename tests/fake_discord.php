<?php
// A fake Discord API for tests/discord.php: php -S 127.0.0.1:8099 tests/fake_discord.php
// Implements what the bridge uses, under /api/v10:
//   GET    /channels/{id}                          (needs "Authorization: Bot test-token")
//   POST   /users/@me/channels, /channels/7.../messages  DMs (needs the bot token)
//   GET    /channels/{id}/messages?limit=&after=   (needs "Authorization: Bot test-token")
//   POST   /webhooks/{id}/{token}?wait=true        (the message is added to the channel, with webhook_id)
//   PATCH  /webhooks/{id}/{token}/messages/{id}
//   DELETE /webhooks/{id}/{token}/messages/{id}
// Test controls (JSON bodies):
//   POST /_reset                  empty channel, no failures, no recorded requests
//   POST /_messages               {"messages": [...]} adds channel messages
//   POST /_fail                   {"status": 429, "retry_after": 30, "count": 1, "match": "GET"} next matching requests fail
//   POST /_delay                  {"seconds": 3} every API request waits this long
//   GET  /_requests               recorded API requests (method, path, query, headers, body)

$file = sys_get_temp_dir() . '/th_chat_fake_discord.json';

function load_state($file)
{
	$state = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
	return is_array($state) ? $state : array('messages' => array(), 'fail' => array(), 'delay' => 0, 'requests' => array(), 'next' => 1300000000000000000);
}

function save_state($file, $state)
{
	file_put_contents($file, json_encode($state), LOCK_EX);
}

function reply($status, $data = null)
{
	http_response_code($status);
	if ($data !== null) {
		header('Content-Type: application/json');
		echo json_encode($data);
	}
	return true;
}

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
parse_str((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $query);
$raw = file_get_contents('php://input');
$body = json_decode((string)$raw, true);
$state = load_state($file);

// ---- controls ----
if ($path == '/_reset') {
	save_state($file, array('messages' => array(), 'fail' => array(), 'delay' => 0, 'requests' => array(), 'next' => 1300000000000000000));
	return reply(200, array('ok' => true));
}
if ($path == '/_messages') {
	foreach ((array)$body['messages'] as $message) {
		$state['messages'][(string)$message['id']] = $message;
	}
	save_state($file, $state);
	return reply(200, array('ok' => true));
}
if ($path == '/_fail') {
	$state['fail'] = $body;
	save_state($file, $state);
	return reply(200, array('ok' => true));
}
if ($path == '/_delay') {
	$state['delay'] = (float)$body['seconds'];
	save_state($file, $state);
	return reply(200, array('ok' => true));
}
if ($path == '/_requests') {
	return reply(200, $state['requests']);
}

// ---- API ----
$headers = array();
foreach ($_SERVER as $k => $v) {
	if (strpos($k, 'HTTP_') === 0) {
		$headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
	}
}
$state['requests'][] = array('method' => $method, 'path' => $path, 'query' => $query, 'headers' => $headers, 'body' => $body, 'time' => microtime(true));
if ($state['delay'] > 0) {
	usleep((int)($state['delay'] * 1000000));
}
if (!empty($state['fail']['count']) && (empty($state['fail']['match']) || $state['fail']['match'] == $method)) {
	$fail = $state['fail'];
	$state['fail']['count']--;
	save_state($file, $state);
	if ($fail['status'] == 429) {
		header('Retry-After: ' . ceil($fail['retry_after']));
		return reply(429, array('message' => 'You are being rate limited.', 'retry_after' => $fail['retry_after'], 'global' => false));
	}
	return reply($fail['status'], array('message' => isset($fail['message']) ? $fail['message'] : 'error', 'code' => 0));
}

// DMs: open a DM channel with a user, then post to it. User 900000000000000088 has DMs closed.
if ($method == 'POST' && $path == '/api/v10/users/@me/channels') {
	save_state($file, $state);
	if (($headers['authorization'] ?? '') !== 'Bot test-token') {
		return reply(401, array('message' => '401: Unauthorized', 'code' => 0));
	}
	$recipient = isset($body['recipient_id']) ? (string)$body['recipient_id'] : '';
	return reply(200, array('id' => '7' . substr($recipient, -17), 'type' => 1, 'recipients' => array(array('id' => $recipient))));
}
if ($method == 'POST' && preg_match('#^/api/v10/channels/(7\d+)/messages$#', $path, $match)) {
	save_state($file, $state);
	if (($headers['authorization'] ?? '') !== 'Bot test-token') {
		return reply(401, array('message' => '401: Unauthorized', 'code' => 0));
	}
	if ($match[1] === '7' . substr('900000000000000088', -17)) {
		return reply(403, array('message' => 'Cannot send messages to this user', 'code' => 50007));
	}
	return reply(200, array('id' => (string)$state['next']++, 'channel_id' => $match[1], 'content' => $body['content']));
}

// The channel itself: its server is the fake Gateway's (tests/fake_gateway.php).
if ($method == 'GET' && preg_match('#^/api/v10/channels/(\d+)$#', $path, $match)) {
	save_state($file, $state);
	if (($headers['authorization'] ?? '') !== 'Bot test-token') {
		return reply(401, array('message' => '401: Unauthorized', 'code' => 0));
	}
	return reply(200, array('id' => $match[1], 'type' => 0, 'guild_id' => '900000000000000500'));
}

if ($method == 'GET' && preg_match('#^/api/v10/channels/(\d+)/messages$#', $path, $match)) {
	save_state($file, $state);
	if (($headers['authorization'] ?? '') !== 'Bot test-token') {
		return reply(401, array('message' => '401: Unauthorized', 'code' => 0));
	}
	$messages = array_values($state['messages']);
	usort($messages, function ($a, $b) {
		return strlen($a['id']) == strlen($b['id']) ? strcmp($a['id'], $b['id']) : strlen($a['id']) - strlen($b['id']);
	});
	$limit = isset($query['limit']) ? max(1, min(100, intval($query['limit']))) : 50;
	if (isset($query['after'])) {
		$after = (string)$query['after'];
		$messages = array_values(array_filter($messages, function ($x) use ($after) {
			return strlen($x['id']) == strlen($after) ? strcmp($x['id'], $after) > 0 : strlen($x['id']) > strlen($after);
		}));
		$messages = array_slice($messages, 0, $limit);
	} else {
		$messages = array_slice($messages, -$limit);
	}
	// Discord lists newest first.
	return reply(200, array_reverse($messages));
}

if (preg_match('#^/api/v10/webhooks/(\d+)/([\w-]+)(?:/messages/(\d+))?$#', $path, $match)) {
	$id = isset($match[3]) ? $match[3] : '';
	if ($method == 'POST' && $id === '') {
		// Snowflake-like ids from the clock, so ids stay unique across resets.
		$new = (string)max($state['next'], (int)((microtime(true) * 1000 - 1420070400000)) << 22);
		$state['next'] = $new + 1;
		$message = array(
			'id' => $new,
			'type' => 0,
			'content' => isset($body['content']) ? $body['content'] : '',
			'embeds' => isset($body['embeds']) ? $body['embeds'] : array(),
			'webhook_id' => $match[1],
			'author' => array('id' => $match[1], 'username' => isset($body['username']) ? $body['username'] : 'hook', 'bot' => true),
			'timestamp' => gmdate('c'),
		);
		$state['messages'][$new] = $message;
		save_state($file, $state);
		return isset($query['wait']) && $query['wait'] === 'true' ? reply(200, $message) : reply(204);
	}
	if ($id !== '' && !isset($state['messages'][$id])) {
		save_state($file, $state);
		return reply(404, array('message' => 'Unknown Message', 'code' => 10008));
	}
	if ($method == 'PATCH') {
		$state['messages'][$id]['content'] = isset($body['content']) ? $body['content'] : '';
		$state['messages'][$id]['edited_timestamp'] = gmdate('c');
		save_state($file, $state);
		return reply(200, $state['messages'][$id]);
	}
	if ($method == 'DELETE') {
		unset($state['messages'][$id]);
		save_state($file, $state);
		return reply(204);
	}
}
save_state($file, $state);
return reply(404, array('message' => '404: Not Found', 'code' => 0));
