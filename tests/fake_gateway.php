<?php
// A fake Discord Gateway for tests/discord.php: php tests/fake_gateway.php 8098
// Plain ws:// on 127.0.0.1, one connection at a time. It plays what the presence snapshot needs:
// Hello, then (after Identify) Ready with server 900000000000000500 and its GUILD_CREATE, then
// GUILD_MEMBERS_CHUNK answers to member requests, two chunks each.
//   token "test-token"   accepted
//   token "no-intents"   closed with 4014 (intents not allowed)
//   anything else        closed with 4004 (authentication failed)
// Users 900000000000000002 online, ...003 idle, ...004 dnd, ...005 offline; others not in the
// server. Ready is sent in two fragments and GUILD_CREATE is over 64 KB, to test both.

const GUILD = '900000000000000500';
$statuses = array(
	'900000000000000002' => 'online',
	'900000000000000003' => 'idle',
	'900000000000000004' => 'dnd',
	'900000000000000005' => 'offline',
);

$server = stream_socket_server('tcp://127.0.0.1:' . intval($argv[1]), $errno, $errstr);
if (!$server) {
	exit(1);
}

function frame($opcode, $payload, $fin = true)
{
	$length = strlen($payload);
	$head = chr(($fin ? 0x80 : 0) | $opcode);
	if ($length < 126) {
		$head .= chr($length);
	} elseif ($length < 65536) {
		$head .= chr(126) . pack('n', $length);
	} else {
		$head .= chr(127) . pack('NN', 0, $length);
	}
	return $head . $payload;
}

function event($op, $data, $type = null)
{
	static $sequence = 0;
	return json_encode(array('op' => $op, 'd' => $data, 's' => $op == 0 ? ++$sequence : null, 't' => $type));
}

function read_exact($client, $length)
{
	$buffer = '';
	while (strlen($buffer) < $length) {
		$chunk = fread($client, $length - strlen($buffer));
		if ($chunk === false || $chunk === '') {
			throw new RuntimeException('closed');
		}
		$buffer .= $chunk;
	}
	return $buffer;
}

// A client frame (masked): array(opcode, payload).
function read_frame($client)
{
	$head = read_exact($client, 2);
	$length = ord($head[1]) & 0x7f;
	if ($length == 126) {
		$length = unpack('n', read_exact($client, 2))[1];
	} elseif ($length == 127) {
		$parts = unpack('N2', read_exact($client, 8));
		$length = $parts[2];
	}
	$mask = read_exact($client, 4);
	$payload = $length ? read_exact($client, $length) : '';
	for ($i = 0; $i < $length; $i++) {
		$payload[$i] = $payload[$i] ^ $mask[$i % 4];
	}
	return array(ord($head[0]) & 0x0f, $payload);
}

function close_with($client, $code, $reason)
{
	fwrite($client, frame(8, pack('n', $code) . $reason));
}

while ($client = stream_socket_accept($server, -1)) {
	try {
		$request = '';
		while (strpos($request, "\r\n\r\n") === false) {
			$request .= read_exact($client, 1);
		}
		preg_match('/^Sec-WebSocket-Key:\s*(\S+)/mi', $request, $match);
		$accept = base64_encode(sha1($match[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
		fwrite($client, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: " . $accept . "\r\n\r\n");
		fwrite($client, frame(1, event(10, array('heartbeat_interval' => 41250))));
		// A ping, which the client must answer with a pong.
		fwrite($client, frame(9, 'hi'));
		while (true) {
			list($opcode, $payload) = read_frame($client);
			if ($opcode == 8) {
				break;
			}
			if ($opcode != 1) {
				continue;
			}
			$event = json_decode($payload, true);
			if ($event['op'] == 2) {
				if ($event['d']['token'] === 'no-intents' || $event['d']['intents'] != 259) {
					close_with($client, 4014, 'Disallowed intent(s).');
					break;
				}
				if ($event['d']['token'] !== 'test-token') {
					close_with($client, 4004, 'Authentication failed.');
					break;
				}
				$ready = event(0, array('v' => 10, 'session_id' => 's', 'guilds' => array(array('id' => GUILD, 'unavailable' => true))), 'READY');
				$half = intdiv(strlen($ready), 2);
				fwrite($client, frame(1, substr($ready, 0, $half), false) . frame(0, substr($ready, $half)));
				fwrite($client, frame(1, event(0, array('id' => GUILD, 'name' => 'Test', 'padding' => str_repeat('x', 70000)), 'GUILD_CREATE')));
			} elseif ($event['op'] == 8) {
				$found = array();
				foreach ($event['d']['user_ids'] as $id) {
					if (isset($statuses[$id])) {
						$found[] = $id;
					}
				}
				$halves = array(array_slice($found, 0, 1), array_slice($found, 1));
				foreach ($halves as $index => $ids) {
					$presences = array();
					foreach ($ids as $id) {
						if (empty($event['d']['presences'])) {
							continue;
						}
						$presences[] = array('user' => array('id' => $id), 'status' => $statuses[$id]);
					}
					fwrite($client, frame(1, event(0, array(
						'guild_id' => GUILD,
						'members' => array(),
						'presences' => $presences,
						'chunk_index' => $index,
						'chunk_count' => 2,
						'nonce' => $event['d']['nonce'],
					), 'GUILD_MEMBERS_CHUNK')));
				}
			}
		}
	} catch (RuntimeException $e) {
	}
	fclose($client);
}
