<?php
// Общие функции интерфейса: значки, выборки для списков и разметка строк.
require_once __DIR__ . '/icons.php';

const LOG_PAGE_SIZE = 100;
const RUN_PAGE_SIZE = 100;
// Файлы одного запуска (.backup и .rsc) создаются друг за другом; так они находят пару
const RUN_WINDOW_SECONDS = 300;

function e($value) {
	return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function icon($name, $size = 14) {
	global $ICONS;
	$path = $ICONS[$name] ?? '';
	return '<svg class="ic" width="' . (int)$size . '" height="' . (int)$size . '" viewBox="0 0 24 24" aria-hidden="true"><path d="' . $path . '"/></svg>';
}

function plural($count, $one, $few, $many) {
	$mod10 = $count % 10;
	$mod100 = $count % 100;
	if ($mod10 === 1 && $mod100 !== 11) return $one;
	if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 10 || $mod100 >= 20)) return $few;
	return $many;
}

// Время из базы (UTC) в часовом поясе приложения
function toLocalTime($dbTimestamp) {
	$time = new DateTime($dbTimestamp, new DateTimeZone('UTC'));
	return $time->setTimezone(new DateTimeZone(date_default_timezone_get()));
}

// Границы местных суток в UTC, чтобы фильтр по дате совпадал с тем, что видно в списке
function utcDayRange($date) {
	if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return null;
	$utc = new DateTimeZone('UTC');
	$from = new DateTime($date . ' 00:00:00', new DateTimeZone(date_default_timezone_get()));
	$to = (clone $from)->modify('+1 day');
	return [$from->setTimezone($utc)->format('Y-m-d H:i:s'), $to->setTimezone($utc)->format('Y-m-d H:i:s')];
}

function backupPath($backup) {
	return __DIR__ . '/backup/' . ($backup['type'] === 'full' ? 'bkp/' : 'rsc/') . $backup['filename'];
}

// ─── Журнал событий ──────────────────────────────────────────────────────────

function activityLabel($type) {
	return match ($type) {
		'device_add'             => 'Устройство добавлено',
		'device_edit'            => 'Устройство изменено',
		'device_delete'          => 'Устройство удалено',
		'backup_create'          => 'Бэкап создан',
		'backup_delete'          => 'Бэкап удалён',
		'backup_download'        => 'Бэкап скачан',
		'connection_test'        => 'Тест подключения',
		'connection_error'       => 'Ошибка подключения',
		'password_change'        => 'Смена пароля',
		'user_add'               => 'Пользователь добавлен',
		'user_delete'            => 'Пользователь удалён',
		'backup_error'           => 'Ошибка бэкапа',
		'scheduled_backup'       => 'Авто-бэкап',
		'scheduled_backup_error' => 'Ошибка авто-бэкапа',
		'schedule_update'        => 'Расписание изменено',
		'mass_backup'            => 'Массовый бэкап',
		'telegram_save'          => 'Telegram настроен',
		'telegram_test'          => 'Telegram проверен',
		'email_save'             => 'Email настроен',
		'email_test'             => 'Email проверен',
		'custom_template_save'   => 'Шаблон сохранён',
		'device_update_check'    => 'Проверка обновлений',
		'device_update_download' => 'Загрузка обновления',
		'device_update_fw'       => 'Апгрейд firmware',
		'device_update_reboot'   => 'Перезагрузка устройства',
		default                  => $type,
	};
}

function isErrorEntry($row) {
	return str_contains($row['action_type'], 'error') || preg_match('/Ошибок: [1-9]/u', $row['description']) === 1;
}

function fetchLogs($db, $type, $date, $offset, $limit = LOG_PAGE_SIZE) {
	$where = [];
	$params = [];
	if ($type !== '' && $type !== 'all') {
		$where[] = 'action_type = ?';
		$params[] = $type;
	}
	$range = $date !== '' ? utcDayRange($date) : null;
	if ($range) {
		$where[] = 'created_at >= ? AND created_at < ?';
		array_push($params, $range[0], $range[1]);
	}
	$sql = 'SELECT * FROM activity_logs' . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
		. ' ORDER BY created_at DESC, id DESC LIMIT ' . (int)($limit + 1) . ' OFFSET ' . (int)$offset;
	$stmt = $db->prepare($sql);
	foreach ($params as $i => $value) {
		$stmt->bindValue($i + 1, $value, SQLITE3_TEXT);
	}
	$result = $stmt->execute();
	$rows = [];
	while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
		$rows[] = $row;
	}
	$more = count($rows) > $limit;
	return ['rows' => array_slice($rows, 0, $limit), 'more' => $more];
}

function dayTitle($date) {
	static $months = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
	$time = new DateTime($date);
	$text = $time->format('j') . ' ' . $months[(int)$time->format('n')];
	if ($date === date('Y-m-d')) return 'Сегодня, ' . $text;
	if ($date === date('Y-m-d', strtotime('-1 day'))) return 'Вчера, ' . $text;
	return $time->format('Y') === date('Y') ? $text : $text . ' ' . $time->format('Y');
}

// Строки таблицы журнала; $lastDay — день, заголовок которого уже выведен
function renderLogRows($rows, $lastDay = '') {
	$html = '';
	foreach ($rows as $row) {
		$time = toLocalTime($row['created_at']);
		$day = $time->format('Y-m-d');
		if ($day !== $lastDay) {
			$html .= '<tr class="mk-day" data-day="' . $day . '"><td colspan="4">' . e(dayTitle($day)) . '</td></tr>';
			$lastDay = $day;
		}
		$html .= '<tr class="' . (isErrorEntry($row) ? 'mk-err' : '') . '" title="' . e(activityLabel($row['action_type'])) . '">'
			. '<td class="mono dim">' . $time->format('H:i') . '</td>'
			. '<td><div class="mk-ev">' . e($row['description']) . '</div>'
			. ($row['backup_filename'] ? '<div class="mono dim mk-file">' . e($row['backup_filename']) . '</div>' : '')
			. '</td><td>' . e($row['device_name']) . '</td>'
			. '<td class="dim">' . e($row['user_id']) . '</td></tr>';
	}
	return $html;
}

// ─── Бэкапы ──────────────────────────────────────────────────────────────────

// Объединяет бинарный бэкап и экспорт одного запуска в одну запись
function fetchRuns($db, $deviceId, $type, $date) {
	$where = [];
	$params = [];
	if ($deviceId !== 'all' && $deviceId !== '') {
		$where[] = 'b.device_id = ?';
		$params[] = [(int)$deviceId, SQLITE3_INTEGER];
	}
	$range = $date !== '' ? utcDayRange($date) : null;
	if ($range) {
		$where[] = 'b.created_at >= ? AND b.created_at < ?';
		array_push($params, [$range[0], SQLITE3_TEXT], [$range[1], SQLITE3_TEXT]);
	}
	$sql = 'SELECT b.*, d.name AS device_name FROM backups b LEFT JOIN devices d ON b.device_id = d.id'
		. ($where ? ' WHERE ' . implode(' AND ', $where) : '')
		. ' ORDER BY b.device_id, b.created_at, b.id';
	$stmt = $db->prepare($sql);
	foreach ($params as $i => [$value, $valueType]) {
		$stmt->bindValue($i + 1, $value, $valueType);
	}
	$result = $stmt->execute();

	$runs = [];
	$current = null;
	while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
		$kind = $row['type'] === 'full' ? 'full' : 'config';
		$stamp = strtotime($row['created_at'] . ' UTC');
		if ($current === null
			|| $runs[$current]['device_id'] !== $row['device_id']
			|| isset($runs[$current]['parts'][$kind])
			|| $stamp - $runs[$current]['stamp'] > RUN_WINDOW_SECONDS) {
			$runs[] = [
				'device_id' => $row['device_id'], 'device' => $row['device_name'] ?? '—', 'stamp' => $stamp,
				'created_at' => $row['created_at'], 'ros' => cleanRosVersion($row['ros_version']), 'parts' => [],
			];
			$current = count($runs) - 1;
		}
		$runs[$current]['parts'][$kind] = $row;
	}
	if ($type === 'full' || $type === 'config') {
		$runs = array_values(array_filter($runs, fn($run) => isset($run['parts'][$type])));
		foreach ($runs as &$run) {
			$run['parts'] = [$type => $run['parts'][$type]];
		}
		unset($run);
	}
	usort($runs, fn($a, $b) => [$b['stamp'], $a['device']] <=> [$a['stamp'], $b['device']]);
	return $runs;
}

function renderRuns($runs) {
	$html = '';
	foreach ($runs as $run) {
		$full = $run['parts']['full'] ?? null;
		$config = $run['parts']['config'] ?? null;
		$ids = [];
		$missing = 0;
		foreach ($run['parts'] as $part) {
			$ids[] = $part['id'];
			if (!file_exists(backupPath($part))) $missing++;
		}
		$first = $full ?? $config;
		$base = preg_replace('/\.(backup|rsc)$/', '', $first['filename']);
		$time = toLocalTime($run['created_at'])->format('d.m.Y H:i');

		$download = function ($part, $ext, $title) {
			if ($part && file_exists(backupPath($part))) {
				return '<a class="btn sm mk-ext" href="download_backup.php?id=' . (int)$part['id'] . '" title="' . $title . '">' . icon('download', 13) . $ext . '</a>';
			}
			return '<button type="button" class="btn sm mk-ext" disabled title="' . $title . '">' . icon('download', 13) . $ext . '</button>';
		};
		$canView = $config && file_exists(backupPath($config));

		$html .= '<div class="mk-row">'
			. '<span class="mk-tile">' . icon('backups', 15) . '</span>'
			. '<span class="mk-main-col"><b class="mk-title">' . e($run['device']) . '</b><span class="mk-sub mono">' . e($base) . '</span></span>'
			. ($missing ? '<span class="badge b-crit">Файл удалён</span>' : '')
			. ($run['ros'] !== '' ? '<span class="mono dim">ROS ' . e($run['ros']) . '</span>' : '')
			. '<span class="dim mono mk-time">' . $time . '</span>'
			. '<span class="mk-btns">'
			. $download($full, '.backup', 'Скачать бинарный бэкап')
			. $download($config, '.rsc', 'Скачать экспорт конфигурации')
			. '<button type="button" class="btn sm icon" aria-label="Просмотр конфигурации" title="Просмотр конфигурации"'
			. ($canView ? ' data-act="view" data-id="' . (int)$config['id'] . '" data-name="' . e($config['filename']) . '"' : ' disabled') . '>' . icon('eye') . '</button>'
			. '<button type="button" class="btn sm icon danger" aria-label="Удалить" title="Удалить" data-act="delete-run" data-ids="' . implode(',', array_map('intval', $ids)) . '" data-label="' . e($run['device'] . ' от ' . $time) . '">' . icon('trash') . '</button>'
			. '</span></div>';
	}
	return $html;
}

// ─── Устройства ──────────────────────────────────────────────────────────────

function fetchDevices($db) {
	$result = $db->query('SELECT * FROM devices ORDER BY name COLLATE NOCASE');
	$devices = [];
	while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
		unset($row['password']);
		$devices[] = $row;
	}
	foreach ($devices as &$device) {
		$device['last_backup'] = getDeviceLastBackupTime($db, $device['id']);
		$device['recent'] = hasRecentBackup($db, $device['id']);
		$device['current_version'] = cleanRosVersion($device['ros_version'] ?: getDeviceLastRosVersion($db, $device['id']));
		$latest = (string)($device['latest_version'] ?? '');
		$device['new_version'] = $latest !== '' && $device['current_version'] !== ''
			&& version_compare($latest, $device['current_version'], '>') ? $latest : '';
	}
	unset($device);
	return $devices;
}
