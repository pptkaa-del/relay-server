<?php
/**
 * JSON API страницы «Монитор». Все запросы принимают broker=ID (по умолчанию 1 — собственный брокер).
 *   GET  ?action=messages[&after=ID][&before=ID][&device=N][&topic=...]  — журнал сообщений
 *   GET  ?action=devices                     — платы брокера по последним stat
 *   POST action=command  device, command, relay
 *   GET  ?action=command_status&cmd_id=N
 *   POST action=publish  topic, payload, format(text|hex), retain
 */
require __DIR__ . '/../conectbd.php';

$action = $_REQUEST['action'] ?? '';
$brokerId = max(1, (int)($_REQUEST['broker'] ?? RELAY_LOCAL_BROKER));
if (in_array($action, ['command', 'publish'], true) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    relay_json(['error' => 'Нужен POST'], 405);
}
$broker = relay_broker($connect, $brokerId);
if (!$broker) {
    relay_json(['error' => 'Брокер не найден'], 404);
}

switch ($action) {
    case 'messages':
        $after = max(0, (int)($_GET['after'] ?? 0));
        $before = max(0, (int)($_GET['before'] ?? 0));
        $device = (int)($_GET['device'] ?? 0);
        $topic = trim((string)($_GET['topic'] ?? ''));
        $limit = min(5000, max(1, (int)($_GET['limit'] ?? 200))); // 5000 — «все» (журнал хранится ограниченное число дней)
        $where = ['broker_id = ?'];
        $params = [$brokerId];
        if ($after) { $where[] = 'id > ?'; $params[] = $after; }
        if ($before) { $where[] = 'id < ?'; $params[] = $before; }
        if ($device) { $where[] = 'device_id = ?'; $params[] = $device; }
        if ($topic !== '') { $where[] = 'topic LIKE ?'; $params[] = str_replace(['%', '_', '*'], ['\%', '\_', '%'], $topic); }
        $msgs = relay_rows(relay_q($connect,
            'SELECT id, ts, direction, topic, device_id, payload_hex, decoded, retained, user_login FROM mqtt_messages WHERE '
            . implode(' AND ', $where) . " ORDER BY id DESC LIMIT $limit", $params));
        foreach ($msgs as &$m) {
            $m['id'] = (int)$m['id'];
            $m['device_id'] = $m['device_id'] === null ? null : (int)$m['device_id'];
            $m['retained'] = (bool)$m['retained'];
            $m['decoded'] = $m['decoded'] === null ? null : json_decode($m['decoded'], true);
        }
        relay_json(['messages' => $msgs, 'broker' => [
            'id' => (int)$broker['id'], 'status' => $broker['status'], 'last_error' => $broker['last_error'],
        ]]);

    case 'devices':
        // Платы, приславшие stat в этот брокер: последнее состояние и время
        // Последний stat каждого устройства — отдельным коротким запросом по индексу idx_topic_dev:
        // один GROUP BY по всему журналу на месячном журнале выполнялся больше минуты (а опрос — каждые 5 с).
        // Список устройств: собственный брокер — таблица devices, сторонний — устройства из его журнала.
        $ids = (int)$broker['is_local'] === 1
            ? array_map(fn($r) => (int)$r['id'], relay_rows(mysqli_query($connect, 'SELECT id FROM devices ORDER BY id')))
            : array_map(fn($r) => (int)$r['device_id'], relay_rows(relay_q($connect,
                'SELECT DISTINCT device_id FROM mqtt_messages FORCE INDEX (idx_dev_dir_ts) WHERE broker_id = ? AND device_id IS NOT NULL ORDER BY device_id', [$brokerId])));
        $names = (int)$broker['is_local'] === 1
            ? array_column(relay_rows(mysqli_query($connect, 'SELECT id, name_obj FROM general_info')), 'name_obj', 'id') : [];
        $known = array_flip(array_map(fn($r) => (int)$r['id'], relay_rows(mysqli_query($connect, 'SELECT id FROM general_info'))));
        $rows = [];
        foreach ($ids as $did) {
            $m = mysqli_fetch_assoc(relay_q($connect, "SELECT decoded, UNIX_TIMESTAMP(ts) AS ts FROM mqtt_messages FORCE INDEX (idx_topic_dev)
                                                        WHERE broker_id = ? AND topic = 'stat' AND device_id = ? ORDER BY id DESC LIMIT 1", [$brokerId, $did]));
            if ($m) {
                $rows[] = ['id' => $did, 'decoded' => $m['decoded'], 'ts' => $m['ts'], 'name_obj' => $names[$did] ?? null, 'registered' => isset($known[$did])];
            }
        }
        $now = time();
        $out = [];
        foreach ($rows as $r) {
            $d = json_decode($r['decoded'], true) ?: [];
            $fresh = $now - (int)$r['ts'] <= RELAY_OFFLINE_AFTER;
            $out[] = [
                'id' => (int)$r['id'],
                'name' => $r['name_obj'] ?: 'Устройство ' . $r['id'],
                'ts' => (int)$r['ts'],
                'relays' => [$d['r1'] ?? null, $d['r2'] ?? null, $d['r3'] ?? null, $d['r4'] ?? null],
                'signal' => $d['sl'] ?? null,
                'alarm' => $d['alarm'] ?? 0,
                'state' => !$fresh || ($d['stat'] ?? 1) === 0 ? 'offline' : (($d['stat'] ?? 1) === 2 ? 'error' : 'online'),
                'registered' => (bool)$r['registered'],
            ];
        }
        relay_json(['devices' => $out]);

    case 'command':
        try {
            $cmdId = relay_send_command($connect, (int)($_POST['device'] ?? 0), (int)($_POST['command'] ?? 0),
                (int)($_POST['relay'] ?? 0), $login, $brokerId);
            relay_json(['ok' => true, 'cmd_id' => $cmdId]);
        } catch (RuntimeException $e) {
            relay_json(['error' => $e->getMessage()], 400);
        }

    case 'command_status':
        relay_json(['status' => relay_command_status($connect, (int)($_GET['cmd_id'] ?? 0), $brokerId)]);

    case 'publish':
        $topic = trim((string)($_POST['topic'] ?? ''));
        $raw = (string)($_POST['payload'] ?? '');
        $retain = !empty($_POST['retain']);
        if ($topic === '' || strlen($topic) > 255 || strpbrk($topic, "#+\0") !== false) {
            relay_json(['error' => 'Недопустимый топик (без # и +)'], 400);
        }
        if (($_POST['format'] ?? 'text') === 'hex') {
            $hex = preg_replace('/[^0-9a-fA-F]/', '', $raw);
            if (strlen($hex) % 2 !== 0) {
                relay_json(['error' => 'HEX должен содержать чётное число символов'], 400);
            }
            $payload = (string)hex2bin($hex);
        } else {
            $payload = $raw;
        }
        try {
            relay_publish($broker, $topic, $payload, 1, $retain);
        } catch (Throwable $e) {
            relay_json(['error' => 'Ошибка MQTT: ' . $e->getMessage()], 502);
        }
        relay_log_message($connect, $brokerId, 'out', $topic, $payload, $retain, null, $login);
        relay_json(['ok' => true]);

    default:
        relay_json(['error' => 'Неизвестное действие'], 400);
}
