<?php
if (!defined('IN_DISCUZ')) {
	exit('Access Denied');
}

// A short visit to Discord's Gateway (its websocket API) for the status of some members of a
// server. Discord tells bots who is online only over the Gateway, and a forum can't stay
// connected, so the cron connects for a few seconds, asks about the members it cares about,
// and disconnects (THChatDiscord::presence_snapshot()).
//
// The bot needs the "Presence Intent" and "Server Members Intent" switched on in the Discord
// Developer Portal; without them Discord closes the connection with code 4014.
//
// Just enough websocket for that: TLS, JSON text frames, no compression.
class THChatDiscordGateway
{
	const URL = 'wss://gateway.discord.gg/?v=10&encoding=json';
	// GUILDS (1 << 0), GUILD_MEMBERS (1 << 1), GUILD_PRESENCES (1 << 8).
	const INTENTS = 259;
	// User ids per member request (Discord's limit).
	const BATCH = 100;
	// The biggest message read (a big server's GUILD_CREATE is large).
	const MAX_MESSAGE = 33554432;

	private $socket;
	private $deadline;
	private $sequence = null;

	// The status of $user_ids (Discord user ids) in server $guild_id: array('ok' => bool,
	// 'statuses' => array(user id => 'online'|'idle'|'dnd'), 'error' => text,
	// 'close_code' => int). Members who are offline, invisible or not in the server are left out.
	public static function statuses($token, $guild_id, $user_ids, $timeout = 20)
	{
		$user_ids = array_values(array_unique(array_filter(array_map('strval', (array)$user_ids), function ($id) {
			return preg_match('/^\d{1,20}$/', $id);
		})));
		if (!$user_ids) {
			return array('ok' => true, 'statuses' => array(), 'error' => '', 'close_code' => 0);
		}
		$gateway = new self();
		try {
			$statuses = $gateway->run((string)$token, (string)$guild_id, $user_ids, $timeout);
			return array('ok' => true, 'statuses' => $statuses, 'error' => '', 'close_code' => 0);
		} catch (THChatDiscordGatewayClosed $e) {
			return array('ok' => false, 'statuses' => array(), 'error' => $e->getMessage(), 'close_code' => $e->getCode());
		} catch (Exception $e) {
			return array('ok' => false, 'statuses' => array(), 'error' => $e->getMessage(), 'close_code' => 0);
		} finally {
			$gateway->disconnect();
		}
	}

	private function run($token, $guild_id, $user_ids, $timeout)
	{
		$this->deadline = microtime(true) + $timeout;
		$this->connect(defined('TH_CHAT_DISCORD_GATEWAY') ? TH_CHAT_DISCORD_GATEWAY : self::URL);
		$statuses = array();
		$pending = array();
		while (true) {
			$event = $this->read_event();
			switch ($event['op']) {
				case 10: // Hello: log in
					$this->send_event(2, array(
						'token' => $token,
						'intents' => self::INTENTS,
						'properties' => array('os' => PHP_OS, 'browser' => '2thchat', 'device' => '2thchat'),
					));
					break;
				case 1: // Discord asks for a heartbeat now
					$this->send_event(1, $this->sequence);
					break;
				case 7: // Reconnect
				case 9: // Invalid session
					throw new RuntimeException('gateway: session ended by Discord (op ' . $event['op'] . ')');
				case 0:
					if ($event['t'] === 'READY') {
						$guilds = isset($event['d']['guilds']) ? (array)$event['d']['guilds'] : array();
						$in_guild = false;
						foreach ($guilds as $guild) {
							if (isset($guild['id']) && (string)$guild['id'] === $guild_id) {
								$in_guild = true;
							}
						}
						if (!$in_guild) {
							throw new RuntimeException('gateway: the bot is not in the Discord server of the channel');
						}
					} elseif ($event['t'] === 'GUILD_CREATE' && isset($event['d']['id']) && (string)$event['d']['id'] === $guild_id && !$pending) {
						// The server is available: ask about the members, 100 at a time.
						foreach (array_chunk($user_ids, self::BATCH) as $number => $batch) {
							$nonce = 'p' . $number;
							$pending[$nonce] = true;
							$this->send_event(8, array('guild_id' => $guild_id, 'user_ids' => $batch, 'presences' => true, 'nonce' => $nonce));
						}
					} elseif ($event['t'] === 'GUILD_MEMBERS_CHUNK' && isset($event['d']['nonce']) && isset($pending[$event['d']['nonce']])) {
						foreach (isset($event['d']['presences']) ? (array)$event['d']['presences'] : array() as $presence) {
							$id = isset($presence['user']['id']) ? (string)$presence['user']['id'] : '';
							$status = isset($presence['status']) ? (string)$presence['status'] : '';
							if ($id !== '' && in_array($status, array('online', 'idle', 'dnd'), true)) {
								$statuses[$id] = $status;
							}
						}
						$index = isset($event['d']['chunk_index']) ? intval($event['d']['chunk_index']) : 0;
						$count = isset($event['d']['chunk_count']) ? intval($event['d']['chunk_count']) : 1;
						if ($index >= $count - 1) {
							unset($pending[$event['d']['nonce']]);
							if (!$pending) {
								return $statuses;
							}
						}
					}
					break;
			}
		}
	}

	// ---- websocket ----

	private function connect($url)
	{
		$parts = parse_url($url);
		if (!$parts || !isset($parts['host']) || !in_array($parts['scheme'], array('wss', 'ws'), true)) {
			throw new RuntimeException('gateway: bad URL');
		}
		// wss only; plain ws is allowed for the fake Gateway of the tests.
		if ($parts['scheme'] === 'ws' && !defined('TH_CHAT_DISCORD_GATEWAY')) {
			throw new RuntimeException('gateway: insecure URL');
		}
		$secure = $parts['scheme'] === 'wss';
		$host = $parts['host'];
		$port = isset($parts['port']) ? intval($parts['port']) : ($secure ? 443 : 80);
		$context = stream_context_create(array('ssl' => array(
			'verify_peer' => true,
			'verify_peer_name' => true,
			'peer_name' => $host,
			'SNI_enabled' => true,
		)));
		$this->socket = @stream_socket_client(($secure ? 'tls://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, max(1, min(10, $this->deadline - microtime(true))), STREAM_CLIENT_CONNECT, $context);
		if (!$this->socket) {
			throw new RuntimeException('gateway: cannot connect: ' . $errstr);
		}
		stream_set_timeout($this->socket, 2);
		$key = base64_encode(random_bytes(16));
		$path = (isset($parts['path']) ? $parts['path'] : '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
		$this->write("GET " . $path . " HTTP/1.1\r\nHost: " . $host . "\r\nUser-Agent: " . THChatDiscord::USER_AGENT
			. "\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: " . $key . "\r\nSec-WebSocket-Version: 13\r\n\r\n");
		$response = '';
		while (strpos($response, "\r\n\r\n") === false) {
			$response .= $this->read(1);
			if (strlen($response) > 16384) {
				throw new RuntimeException('gateway: bad handshake');
			}
		}
		if (!preg_match('~^HTTP/1\.1 101~', $response)) {
			throw new RuntimeException('gateway: ' . strtok($response, "\r\n"));
		}
		$accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
		if (!preg_match('/^Sec-WebSocket-Accept:\s*(\S+)/mi', $response, $match) || $match[1] !== $accept) {
			throw new RuntimeException('gateway: bad handshake');
		}
	}

	public function disconnect()
	{
		if ($this->socket) {
			// A normal close (1000), so Discord ends the session.
			@fwrite($this->socket, self::frame(8, pack('n', 1000)));
			@fclose($this->socket);
			$this->socket = null;
		}
	}

	// The next Gateway event: array('op' => int, 'd' => mixed, 't' => string|null).
	private function read_event()
	{
		list($opcode, $data) = $this->read_message();
		if ($opcode == 8) {
			$code = strlen($data) >= 2 ? unpack('n', substr($data, 0, 2))[1] : 0;
			throw new THChatDiscordGatewayClosed('gateway: closed by Discord (' . $code . ($data !== '' ? ' ' . substr($data, 2) : '') . ')', $code);
		}
		$event = json_decode($data, true);
		if (!is_array($event) || !isset($event['op'])) {
			throw new RuntimeException('gateway: unreadable message');
		}
		if (isset($event['s']) && $event['s'] !== null) {
			$this->sequence = intval($event['s']);
		}
		return array('op' => intval($event['op']), 'd' => isset($event['d']) ? $event['d'] : null, 't' => isset($event['t']) ? $event['t'] : null);
	}

	private function send_event($op, $data)
	{
		$this->write(self::frame(1, json_encode(array('op' => $op, 'd' => $data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
	}

	// One whole message (fragments joined): array(opcode, payload). Pings are answered here.
	private function read_message()
	{
		$opcode = 0;
		$data = '';
		while (true) {
			$head = $this->read(2);
			$fin = (ord($head[0]) & 0x80) != 0;
			$frame_opcode = ord($head[0]) & 0x0f;
			$masked = (ord($head[1]) & 0x80) != 0;
			$length = ord($head[1]) & 0x7f;
			if ($length == 126) {
				$length = unpack('n', $this->read(2))[1];
			} elseif ($length == 127) {
				$parts = unpack('N2', $this->read(8));
				$length = $parts[1] * 4294967296 + $parts[2];
			}
			if ($length + strlen($data) > self::MAX_MESSAGE) {
				throw new RuntimeException('gateway: message too big');
			}
			$mask = $masked ? $this->read(4) : '';
			$payload = $length > 0 ? $this->read($length) : '';
			if ($masked) {
				for ($i = 0; $i < $length; $i++) {
					$payload[$i] = $payload[$i] ^ $mask[$i % 4];
				}
			}
			if ($frame_opcode == 9) {
				$this->write(self::frame(10, $payload));
				continue;
			}
			if ($frame_opcode == 10) {
				continue;
			}
			if ($frame_opcode == 8) {
				return array(8, $payload);
			}
			if ($frame_opcode != 0) {
				$opcode = $frame_opcode;
			}
			$data .= $payload;
			if ($fin) {
				return array($opcode, $data);
			}
		}
	}

	// A frame from the client (always masked).
	public static function frame($opcode, $payload)
	{
		$length = strlen($payload);
		$head = chr(0x80 | $opcode);
		if ($length < 126) {
			$head .= chr(0x80 | $length);
		} elseif ($length < 65536) {
			$head .= chr(0x80 | 126) . pack('n', $length);
		} else {
			$head .= chr(0x80 | 127) . pack('NN', 0, $length);
		}
		$mask = random_bytes(4);
		for ($i = 0; $i < $length; $i++) {
			$payload[$i] = $payload[$i] ^ $mask[$i % 4];
		}
		return $head . $mask . $payload;
	}

	private function read($length)
	{
		$buffer = '';
		while (strlen($buffer) < $length) {
			if (microtime(true) > $this->deadline) {
				throw new RuntimeException('gateway: timed out');
			}
			$chunk = fread($this->socket, $length - strlen($buffer));
			if ($chunk === false || ($chunk === '' && feof($this->socket))) {
				throw new RuntimeException('gateway: connection closed');
			}
			$buffer .= $chunk;
		}
		return $buffer;
	}

	private function write($data)
	{
		while ($data !== '') {
			if (microtime(true) > $this->deadline) {
				throw new RuntimeException('gateway: timed out');
			}
			$written = fwrite($this->socket, $data);
			if ($written === false || $written === 0) {
				throw new RuntimeException('gateway: connection closed');
			}
			$data = (string)substr($data, $written);
		}
	}
}

// Discord closed the connection; the code says why (4004: bad token, 4014: intents not allowed).
class THChatDiscordGatewayClosed extends RuntimeException
{
}
