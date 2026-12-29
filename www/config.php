<?php
// Часовой пояс: переменная окружения TZ, по умолчанию Europe/Moscow.
// Cron не наследует окружение контейнера, поэтому значение дублируется в файле.
$appTimezone = getenv('TZ') ?: trim((string)@file_get_contents('/etc/app_timezone'));
if (!in_array($appTimezone, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true)) {
	$appTimezone = 'Europe/Moscow';
}
date_default_timezone_set($appTimezone);

// Запускаем сессию только если она еще не запущена1
if (session_status() == PHP_SESSION_NONE) {
	session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
	session_start();
}

// Конфигурация базы данных
define('DB_FILE', '/var/www/html/db/database.db');

// Функция для корректного отображения времени из базы данных
function formatDbDateTime($dbTimestamp) {
	if (!$dbTimestamp) return 'N/A';
	
	// Создаем объект DateTime с указанием что время из базы в UTC
	$utcTime = new DateTime($dbTimestamp, new DateTimeZone('UTC'));
	// Конвертируем в локальную временную зону
	$localTime = $utcTime->setTimezone(new DateTimeZone(date_default_timezone_get()));
	return $localTime->format('d.m.Y H:i');
}

// Функция для получения текущего времени в формате базы данных
function getCurrentDbTime() {
	return (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
}

// Функция для инициализации базы данных с таймаутами
function initDatabase() {
	$db = new SQLite3(DB_FILE);
	
	// Устанавливаем таймауты для избежания блокировок
	$db->busyTimeout(30000); // 30 секунд - увеличиваем таймаут
	$db->exec('PRAGMA journal_mode=WAL;'); // Write-Ahead Logging для лучшей производительности
	$db->exec('PRAGMA synchronous=NORMAL;');
	$db->exec('PRAGMA cache_size=-64000;');
	$db->exec('PRAGMA foreign_keys=ON;');
	
	$db->exec('CREATE TABLE IF NOT EXISTS devices (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		name TEXT NOT NULL,
		ip TEXT NOT NULL,
		port INTEGER DEFAULT 22,
		username TEXT NOT NULL,
		password TEXT NOT NULL,
		model TEXT,
		created_at DATETIME DEFAULT CURRENT_TIMESTAMP
	)');
	
	// Версии RouterOS, найденные при последней проверке обновлений (добавлены в 3.1.0)
	$columns = [];
	$info = $db->query('PRAGMA table_info(devices)');
	while ($column = $info->fetchArray(SQLITE3_ASSOC)) {
		$columns[] = $column['name'];
	}
	foreach (['ros_version' => 'TEXT', 'latest_version' => 'TEXT', 'update_checked_at' => 'DATETIME'] as $name => $type) {
		if (!in_array($name, $columns, true)) {
			// ошибка возможна, только если колонку уже добавил параллельный запрос (cron)
			@$db->exec("ALTER TABLE devices ADD COLUMN {$name} {$type}");
		}
	}
	
	$db->exec('CREATE TABLE IF NOT EXISTS backups (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		device_id INTEGER,
		type TEXT NOT NULL,
		filename TEXT NOT NULL,
		ros_version TEXT,
		created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
		FOREIGN KEY(device_id) REFERENCES devices(id) ON DELETE CASCADE
	)');
	
	$db->exec('CREATE TABLE IF NOT EXISTS users (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		username TEXT UNIQUE NOT NULL,
		password TEXT NOT NULL,
		created_at DATETIME DEFAULT CURRENT_TIMESTAMP
	)');
	
	$db->exec('CREATE TABLE IF NOT EXISTS activity_logs (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		user_id INTEGER,
		action_type TEXT NOT NULL,
		description TEXT NOT NULL,
		device_name TEXT,
		backup_filename TEXT,
		created_at DATETIME DEFAULT CURRENT_TIMESTAMP
	)');
	
	$db->exec('CREATE TABLE IF NOT EXISTS settings (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		setting_key TEXT UNIQUE NOT NULL,
		setting_value TEXT NOT NULL,
		updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
	)');
	
	// Добавляем таблицу для настроек Telegram
	$db->exec('CREATE TABLE IF NOT EXISTS telegram_settings (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		bot_token TEXT,
		chat_id TEXT,
		enabled BOOLEAN DEFAULT 1,
		updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
	)');
	
	// Добавляем пользователя по умолчанию только если таблица пользователей пустая
	$userCount = $db->querySingle('SELECT COUNT(*) FROM users');
	if ($userCount == 0) {
		$stmt = $db->prepare('INSERT INTO users (username, password) VALUES (?, ?)');
		$stmt->bindValue(1, 'admin', SQLITE3_TEXT);
		$stmt->bindValue(2, password_hash('admin', PASSWORD_DEFAULT), SQLITE3_TEXT);
		$stmt->execute();
	}
	
	// Добавляем настройки по умолчанию
	$defaultSettings = [
		'backup_schedule_time'   => '02:00',
		'custom_template_enabled'     => '0',
		'custom_template_body'        => '',
		'custom_template_error_block' => '',
	];
	
	foreach ($defaultSettings as $key => $value) {
		$stmt = $db->prepare('INSERT OR IGNORE INTO settings (setting_key, setting_value) VALUES (?, ?)');
		$stmt->bindValue(1, $key, SQLITE3_TEXT);
		$stmt->bindValue(2, $value, SQLITE3_TEXT);
		$stmt->execute();
	}
	
	// Добавляем настройки по умолчанию для Telegram
	$stmt = $db->prepare('INSERT OR IGNORE INTO telegram_settings (id, bot_token, chat_id, enabled) VALUES (1, "", "", 0)');
	$stmt->execute();

	// Таблица настроек Email
	$db->exec('CREATE TABLE IF NOT EXISTS email_settings (
		id INTEGER PRIMARY KEY,
		host TEXT DEFAULT "",
		port INTEGER DEFAULT 587,
		encryption TEXT DEFAULT "tls",
		username TEXT DEFAULT "",
		password TEXT DEFAULT "",
		from_email TEXT DEFAULT "",
		from_name TEXT DEFAULT "MikroTik Backup",
		to_email TEXT DEFAULT "",
		subject TEXT DEFAULT "MikroTik Backup Report",
		enabled INTEGER DEFAULT 0,
		updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
	)');
	$stmt = $db->prepare('INSERT OR IGNORE INTO email_settings (id) VALUES (1)');
	$stmt->execute();

	return $db;
}

// Функция для получения настройки
function getSetting($db, $key, $default = '') {
	$stmt = $db->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
	$stmt->bindValue(1, $key, SQLITE3_TEXT);
	$result = $stmt->execute();
	$row = $result->fetchArray(SQLITE3_ASSOC);
	
	return $row ? $row['setting_value'] : $default;
}

// Функция для сохранения настройки
function setSetting($db, $key, $value) {
	$stmt = $db->prepare('INSERT OR REPLACE INTO settings (setting_key, setting_value, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP)');
	$stmt->bindValue(1, $key, SQLITE3_TEXT);
	$stmt->bindValue(2, $value, SQLITE3_TEXT);
	return $stmt->execute();
}

// Функция для отправки уведомления в Telegram
function sendTelegramNotification($message) {
	try {
		$db = initDatabase();
		
		// Получаем настройки Telegram
		$stmt = $db->prepare('SELECT bot_token, chat_id, enabled FROM telegram_settings WHERE id = 1');
		$result = $stmt->execute();
		$settings = $result->fetchArray(SQLITE3_ASSOC);
		
		$db->close();
		
		// Проверяем включены ли уведомления и есть ли токен и chat_id
		if (!$settings || !$settings['enabled'] || empty($settings['bot_token']) || empty($settings['chat_id'])) {
			return false;
		}
		
		$bot_token = $settings['bot_token'];
		$chat_id = $settings['chat_id'];
		
		// Формируем URL для отправки сообщения
		$url = "https://api.telegram.org/bot{$bot_token}/sendMessage";
		
		// Данные для отправки
		$data = [
			'chat_id' => $chat_id,
			'text' => $message,
			'parse_mode' => 'HTML',
			'disable_web_page_preview' => true
		];
		
		// Отправка через cURL
		$ch = curl_init();
		curl_setopt($ch, CURLOPT_URL, $url);
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_TIMEOUT, 10);
		
		$response = curl_exec($ch);
		$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);
		
		return $http_code == 200;
		
	} catch (Exception $e) {
		error_log("Telegram notification error: " . $e->getMessage());
		return false;
	}
}

// Функция для получения настроек Telegram
function getTelegramSettings($db) {
	$stmt = $db->prepare('SELECT bot_token, chat_id, enabled FROM telegram_settings WHERE id = 1');
	$result = $stmt->execute();
	return $result->fetchArray(SQLITE3_ASSOC) ?: ['bot_token' => '', 'chat_id' => '', 'enabled' => 0];
}

// Функция для сохранения настроек Telegram
function saveTelegramSettings($db, $bot_token, $chat_id, $enabled) {
	$stmt = $db->prepare('UPDATE telegram_settings SET bot_token = ?, chat_id = ?, enabled = ?, updated_at = CURRENT_TIMESTAMP WHERE id = 1');
	$stmt->bindValue(1, $bot_token, SQLITE3_TEXT);
	$stmt->bindValue(2, $chat_id, SQLITE3_TEXT);
	$stmt->bindValue(3, $enabled ? 1 : 0, SQLITE3_INTEGER);
	return $stmt->execute();
}

// Функция для проверки настроек Telegram
function testTelegramConnection($bot_token, $chat_id) {
	try {
		$url = "https://api.telegram.org/bot{$bot_token}/getMe";
		
		$ch = curl_init();
		curl_setopt($ch, CURLOPT_URL, $url);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_TIMEOUT, 10);
		
		$response = curl_exec($ch);
		$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);
		
		if ($http_code == 200) {
			$data = json_decode($response, true);
			if ($data['ok']) {
				// Пробуем отправить тестовое сообщение
				$test_url = "https://api.telegram.org/bot{$bot_token}/sendMessage";
				$test_data = [
					'chat_id' => $chat_id,
					'text' => 'Тестовое сообщение от системы бэкапов MikroTik',
					'parse_mode' => 'HTML'
				];
				
				$ch = curl_init();
				curl_setopt($ch, CURLOPT_URL, $test_url);
				curl_setopt($ch, CURLOPT_POST, true);
				curl_setopt($ch, CURLOPT_POSTFIELDS, $test_data);
				curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
				curl_setopt($ch, CURLOPT_TIMEOUT, 10);
				
				$test_response = curl_exec($ch);
				$test_http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
				curl_close($ch);
				
				if ($test_http_code == 200) {
					return ['success' => true, 'message' => 'Настройки корректны'];
				} else {
					return ['success' => false, 'message' => 'Не удалось отправить сообщение'];
				}
			}
		}
		
		return ['success' => false, 'message' => 'Неверный токен бота'];
		
	} catch (Exception $e) {
		return ['success' => false, 'message' => 'Ошибка: ' . $e->getMessage()];
	}
}

// Функция для проверки, был ли уже выполнен бэкап сегодня
function wasBackupDoneToday($db) {
	$today = date('Y-m-d');
	$stmt = $db->prepare('SELECT COUNT(*) FROM activity_logs WHERE action_type = ? AND DATE(created_at) = ?');
	$stmt->bindValue(1, 'scheduled_backup', SQLITE3_TEXT);
	$stmt->bindValue(2, $today, SQLITE3_TEXT);
	$result = $stmt->execute();
	$count = $result->fetchArray(SQLITE3_NUM)[0];
	
	return $count > 0;
}

// Функция для получения времени последнего бэкапа
function getLastBackupTime($db) {
	$stmt = $db->prepare('SELECT created_at FROM activity_logs WHERE action_type = ? ORDER BY created_at DESC LIMIT 1');
	$stmt->bindValue(1, 'scheduled_backup', SQLITE3_TEXT);
	$result = $stmt->execute();
	$row = $result->fetchArray(SQLITE3_ASSOC);
	
	return $row ? $row['created_at'] : null;
}

function isAuthenticated() {
	return isset($_SESSION['authenticated']) && $_SESSION['authenticated'] === true;
}

function redirectToLogin() {
	header('Location: auth.php');
	exit;
}

// Доступ только после входа и смены стандартного пароля
function requireAuth() {
	if (!isAuthenticated()) {
		redirectToLogin();
	}
	if (!empty($_SESSION['must_change_password'])) {
		header('Location: index.php?page=settings');
		exit;
	}
}

function csrfToken() {
	if (empty($_SESSION['csrf_token'])) {
		$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
	}
	return $_SESSION['csrf_token'];
}

// Функция для логирования действий
function logActivity($db, $actionType, $description, $deviceName = null, $backupFilename = null) {
	$userId = $_SESSION['username'] ?? 'system';
	
	$stmt = $db->prepare('INSERT INTO activity_logs (user_id, action_type, description, device_name, backup_filename) VALUES (?, ?, ?, ?, ?)');
	$stmt->bindValue(1, $userId, SQLITE3_TEXT);
	$stmt->bindValue(2, $actionType, SQLITE3_TEXT);
	$stmt->bindValue(3, $description, SQLITE3_TEXT);
	$stmt->bindValue(4, $deviceName, SQLITE3_TEXT);
	$stmt->bindValue(5, $backupFilename, SQLITE3_TEXT);
	$stmt->execute();
	
	return true;
}

// Функция для получения последних действий
function getRecentActivities($db, $limit = 10) {
	$stmt = $db->prepare('SELECT * FROM activity_logs ORDER BY created_at DESC LIMIT ?');
	$stmt->bindValue(1, $limit, SQLITE3_INTEGER);
	return $stmt->execute();
}

// Функция для SSH подключения
function sshConnect($device) {
	if (!function_exists('ssh2_connect')) {
		return ['success' => false, 'error' => 'SSH2 расширение не установлено'];
	}
	
	$connection = @ssh2_connect($device['ip'], $device['port']);
	if (!$connection) {
		return ['success' => false, 'error' => 'Не удалось подключиться к устройству'];
	}
	
	if (!@ssh2_auth_password($connection, $device['username'], $device['password'])) {
		return ['success' => false, 'error' => 'Неверные учетные данные SSH'];
	}
	
	return ['success' => true, 'connection' => $connection];
}

// Функция для выполнения команды через SSH
function sshExec($connection, $command) {
	$stream = ssh2_exec($connection, $command);
	if (!$stream) {
		return ['success' => false, 'error' => 'Не удалось выполнить команду'];
	}
	
	stream_set_blocking($stream, true);
	$output = stream_get_contents($stream);
	fclose($stream);
	
	return ['success' => true, 'output' => $output];
}

// Функция для получения информации об устройстве Mikrotik
function getMikrotikDeviceInfo($device) {
	if (!function_exists('ssh2_connect')) {
		return ['success' => false, 'error' => 'SSH2 расширение не установлено'];
	}
	
	$connection = @ssh2_connect($device['ip'], $device['port']);
	if (!$connection) {
		return ['success' => false, 'error' => 'Не удалось подключиться к устройству'];
	}
	
	if (!@ssh2_auth_password($connection, $device['username'], $device['password'])) {
		return ['success' => false, 'error' => 'Неверные учетные данные SSH'];
	}
	
	// Получаем модель устройства
	$modelResult = sshExec($connection, '/system resource print');
	$model = 'Unknown';
	if ($modelResult['success']) {
		if (preg_match('/board-name:\s*(.+)/i', $modelResult['output'], $matches)) {
			$model = trim($matches[1]);
		}
	}
	
	// Получаем версию ROS
	$versionResult = sshExec($connection, '/system resource print');
	$version = 'Unknown';
	if ($versionResult['success']) {
		if (preg_match('/version:\s*(.+)/i', $versionResult['output'], $matches)) {
			$version = trim($matches[1]);
		}
	}
	
	ssh2_disconnect($connection);
	
	return [
		'success' => true,
		'model' => $model,
		'version' => $version
	];
}

// Функция для получения только версии ROS
function getMikrotikVersion($device) {
	if (!function_exists('ssh2_connect')) {
		return ['success' => false, 'error' => 'SSH2 расширение не установлено'];
	}
	
	$connection = @ssh2_connect($device['ip'], $device['port']);
	if (!$connection) {
		return ['success' => false, 'error' => 'Не удалось подключиться к устройству'];
	}
	
	if (!@ssh2_auth_password($connection, $device['username'], $device['password'])) {
		return ['success' => false, 'error' => 'Неверные учетные данные SSH'];
	}
	
	// Получаем версию ROS
	$versionResult = sshExec($connection, '/system resource print');
	$version = 'Unknown';
	if ($versionResult['success']) {
		if (preg_match('/version:\s*(.+)/i', $versionResult['output'], $matches)) {
			$version = trim($matches[1]);
		}
	}
	
	ssh2_disconnect($connection);

	return [
		'success' => true,
		'version' => $version
	];
}

// ============================================================================
// Функции для обновления RouterOS и RouterBoard
// ============================================================================

// Вспомогательная функция для парсинга вывода `print` от MikroTik
function mikrotikParseField($output, $field) {
	if (preg_match('/' . preg_quote($field, '/') . ':\s*(.+)/i', $output, $m)) {
		return trim($m[1]);
	}
	return '';
}

// Получить полный статус системы: версия ROS, firmware RouterBoard, состояние обновлений
function getMikrotikSystemStatus($device) {
	if (!function_exists('ssh2_connect')) {
		return ['success' => false, 'error' => 'SSH2 расширение не установлено'];
	}

	$connection = @ssh2_connect($device['ip'], $device['port']);
	if (!$connection) {
		return ['success' => false, 'error' => 'Не удалось подключиться к устройству'];
	}

	if (!@ssh2_auth_password($connection, $device['username'], $device['password'])) {
		return ['success' => false, 'error' => 'Неверные учетные данные SSH'];
	}

	// RouterOS + модель
	$res = sshExec($connection, '/system resource print');
	$rosVersion = 'Unknown';
	$board = 'Unknown';
	if ($res['success']) {
		$v = mikrotikParseField($res['output'], 'version');
		if ($v !== '') $rosVersion = $v;
		$b = mikrotikParseField($res['output'], 'board-name');
		if ($b !== '') $board = $b;
	}

	// RouterBoard firmware
	$rb = sshExec($connection, '/system routerboard print');
	$currentFw = '';
	$upgradeFw = '';
	$factoryFw = '';
	if ($rb['success']) {
		$currentFw = mikrotikParseField($rb['output'], 'current-firmware');
		$upgradeFw = mikrotikParseField($rb['output'], 'upgrade-firmware');
		$factoryFw = mikrotikParseField($rb['output'], 'factory-firmware');
	}

	// Статус пакетов обновления
	$upd = sshExec($connection, '/system package update print');
	$channel = '';
	$installedVersion = '';
	$latestVersion = '';
	$updateStatus = '';
	if ($upd['success']) {
		$channel          = mikrotikParseField($upd['output'], 'channel');
		$installedVersion = mikrotikParseField($upd['output'], 'installed-version');
		$latestVersion    = mikrotikParseField($upd['output'], 'latest-version');
		$updateStatus     = mikrotikParseField($upd['output'], 'status');
	}

	ssh2_disconnect($connection);

	return [
		'success'           => true,
		'ros_version'       => $rosVersion,
		'board'             => $board,
		'current_fw'        => $currentFw,
		'upgrade_fw'        => $upgradeFw,
		'factory_fw'        => $factoryFw,
		'channel'           => $channel,
		'installed_version' => $installedVersion,
		'latest_version'    => $latestVersion,
		'update_status'     => $updateStatus,
		'fw_upgrade_available' => ($currentFw !== '' && $upgradeFw !== '' && $currentFw !== $upgradeFw),
		'ros_update_available' => ($installedVersion !== '' && $latestVersion !== '' && $installedVersion !== $latestVersion),
	];
}

// Запуск проверки обновлений (асинхронный) и получение результата
function mikrotikCheckForUpdates($device) {
	if (!function_exists('ssh2_connect')) {
		return ['success' => false, 'error' => 'SSH2 расширение не установлено'];
	}

	$connection = @ssh2_connect($device['ip'], $device['port']);
	if (!$connection) {
		return ['success' => false, 'error' => 'Не удалось подключиться к устройству'];
	}

	if (!@ssh2_auth_password($connection, $device['username'], $device['password'])) {
		return ['success' => false, 'error' => 'Неверные учетные данные SSH'];
	}

	// Запускаем проверку
	sshExec($connection, '/system package update check-for-updates');

	// Ждём результат: опрашиваем статус до 10 секунд
	$installedVersion = '';
	$latestVersion = '';
	$updateStatus = '';
	for ($i = 0; $i < 10; $i++) {
		sleep(1);
		$upd = sshExec($connection, '/system package update print');
		if ($upd['success']) {
			$installedVersion = mikrotikParseField($upd['output'], 'installed-version');
			$latestVersion    = mikrotikParseField($upd['output'], 'latest-version');
			$updateStatus     = mikrotikParseField($upd['output'], 'status');
			// Если статус изменился с "checking" или пришла новая версия — выходим
			if ($updateStatus !== '' && stripos($updateStatus, 'checking') === false) {
				break;
			}
			if ($latestVersion !== '' && $latestVersion !== $installedVersion) {
				break;
			}
		}
	}

	ssh2_disconnect($connection);

	return [
		'success'           => true,
		'installed_version' => $installedVersion,
		'latest_version'    => $latestVersion,
		'update_status'     => $updateStatus,
		'ros_update_available' => ($installedVersion !== '' && $latestVersion !== '' && $installedVersion !== $latestVersion),
	];
}

// Скачать обновление RouterOS (без автоматической перезагрузки)
function mikrotikDownloadUpdate($device) {
	if (!function_exists('ssh2_connect')) {
		return ['success' => false, 'error' => 'SSH2 расширение не установлено'];
	}

	$connection = @ssh2_connect($device['ip'], $device['port']);
	if (!$connection) {
		return ['success' => false, 'error' => 'Не удалось подключиться к устройству'];
	}

	if (!@ssh2_auth_password($connection, $device['username'], $device['password'])) {
		return ['success' => false, 'error' => 'Неверные учетные данные SSH'];
	}

	$res = sshExec($connection, '/system package update download');
	if (!$res['success']) {
		ssh2_disconnect($connection);
		return ['success' => false, 'error' => 'Не удалось запустить загрузку обновления'];
	}

	// Ждём завершения загрузки (до 60 сек)
	$finalStatus = '';
	for ($i = 0; $i < 60; $i++) {
		sleep(1);
		$upd = sshExec($connection, '/system package update print');
		if ($upd['success']) {
			$finalStatus = mikrotikParseField($upd['output'], 'status');
			// Успешная загрузка обычно даёт статус вроде "Downloaded, please reboot..."
			if ($finalStatus !== '' && stripos($finalStatus, 'download') === false) {
				break;
			}
		}
	}

	ssh2_disconnect($connection);

	return [
		'success' => true,
		'status'  => $finalStatus,
		'message' => 'Обновление скачано. Для применения нажмите «Перезагрузить».',
	];
}

// Пометить firmware RouterBoard для апгрейда (применится при следующей перезагрузке)
function mikrotikUpgradeFirmware($device) {
	if (!function_exists('ssh2_connect')) {
		return ['success' => false, 'error' => 'SSH2 расширение не установлено'];
	}

	$connection = @ssh2_connect($device['ip'], $device['port']);
	if (!$connection) {
		return ['success' => false, 'error' => 'Не удалось подключиться к устройству'];
	}

	if (!@ssh2_auth_password($connection, $device['username'], $device['password'])) {
		return ['success' => false, 'error' => 'Неверные учетные данные SSH'];
	}

	// Команда требует подтверждения — используем без-интерактивный флаг через ";" и "y"
	// MikroTik SSH принимает подтверждение через отдельный ввод — используем "/system routerboard upgrade" с подавлением
	$res = sshExec($connection, ':put [/system routerboard upgrade];');

	ssh2_disconnect($connection);

	if (!$res['success']) {
		return ['success' => false, 'error' => 'Не удалось запустить апгрейд firmware'];
	}

	return [
		'success' => true,
		'message' => 'Апгрейд firmware запланирован. Для применения нажмите «Перезагрузить».',
	];
}

// Перезагрузка устройства
function mikrotikReboot($device) {
	if (!function_exists('ssh2_connect')) {
		return ['success' => false, 'error' => 'SSH2 расширение не установлено'];
	}

	$connection = @ssh2_connect($device['ip'], $device['port']);
	if (!$connection) {
		return ['success' => false, 'error' => 'Не удалось подключиться к устройству'];
	}

	if (!@ssh2_auth_password($connection, $device['username'], $device['password'])) {
		return ['success' => false, 'error' => 'Неверные учетные данные SSH'];
	}

	// Команда reboot в MikroTik требует подтверждения "y" — оборачиваем в script
	@sshExec($connection, ':execute { /system reboot }');

	// SSH-соединение может закрыться раньше, чем придёт ответ — это норма
	@ssh2_disconnect($connection);

	return [
		'success' => true,
		'message' => 'Команда перезагрузки отправлена. Устройство будет недоступно 1–3 минуты.',
	];
}

// «7.16.2 (stable)» → «7.16.2»
function cleanRosVersion($version) {
	$version = trim(preg_replace('/\s*\(.*\)\s*$/', '', (string)$version));
	return $version === 'Unknown' ? '' : $version;
}

// Сохраняет установленную и доступную версии RouterOS; пустые значения не затирают известные
function saveDeviceVersions($db, $deviceId, $installed, $latest) {
	$stmt = $db->prepare('UPDATE devices SET
		ros_version = COALESCE(NULLIF(?, \'\'), ros_version),
		latest_version = COALESCE(NULLIF(?, \'\'), latest_version),
		update_checked_at = CASE WHEN ? != \'\' THEN CURRENT_TIMESTAMP ELSE update_checked_at END
		WHERE id = ?');
	$latest = cleanRosVersion($latest);
	$stmt->bindValue(1, cleanRosVersion($installed), SQLITE3_TEXT);
	$stmt->bindValue(2, $latest, SQLITE3_TEXT);
	$stmt->bindValue(3, $latest, SQLITE3_TEXT);
	$stmt->bindValue(4, $deviceId, SQLITE3_INTEGER);
	$stmt->execute();
}

// Проверка обновлений вместе с бэкапом: ошибка проверки бэкап не портит
function checkDeviceUpdates($db, $device) {
	$result = mikrotikCheckForUpdates($device);
	if ($result['success']) {
		saveDeviceVersions($db, $device['id'], $result['installed_version'], $result['latest_version']);
	}
	return $result;
}

// Включение и выключение каналов уведомлений отдельно от их настроек
function setChannelEnabled($db, $channel, $enabled) {
	$enabled = $enabled ? 1 : 0;
	if ($channel === 'telegram') {
		$db->exec("UPDATE telegram_settings SET enabled = {$enabled}, updated_at = CURRENT_TIMESTAMP WHERE id = 1");
	} elseif ($channel === 'email') {
		$db->exec("UPDATE email_settings SET enabled = {$enabled}, updated_at = CURRENT_TIMESTAMP WHERE id = 1");
	} elseif ($channel === 'template') {
		setSetting($db, 'custom_template_enabled', (string)$enabled);
	} else {
		return false;
	}
	return true;
}

// Функция для создания бэкапа через SSH
function createMikrotikBackup($device, $type) {
	if (!function_exists('ssh2_connect')) {
		return ['success' => false, 'error' => 'Ошибка: расширение php-ssh2 не установлено'];
	}
	
	$ip = $device['ip'];
	$port = $device['port'];
	$login = $device['username'];
	$password = $device['password'];
	
	// Получаем версию ROS перед созданием бэкапа
	$versionInfo = getMikrotikVersion($device);
	$rosVersion = $versionInfo['success'] ? $versionInfo['version'] : 'Unknown';
	
	// Определяем файлы для бэкапа
	$remote_file = $type === 'full' ? 'webfig-backup.backup' : 'webfig-export.rsc';
	$backup_dir = $type === 'full' ? '/var/www/html/backup/bkp/' : '/var/www/html/backup/rsc/';
	$timestamp = date('Y-m-d_His');
	// Убираем из имени всё, что не годится для имени файла (в том числе «/»)
	$safeName = ltrim(preg_replace('/[^\p{L}\p{N}._ -]+/u', '_', $device['name']), '.') ?: 'device';
	$local_file = $backup_dir . $safeName . '_' . $timestamp . 
				 ($type === 'full' ? '.backup' : '.rsc');
	
	// Создаем директорию если не существует
	if (!is_dir($backup_dir)) {
		mkdir($backup_dir, 0777, true);
	}
	
	// Подключаемся
	$connection = @ssh2_connect($ip, $port);
	if (!$connection) {
		return ['success' => false, 'error' => "Не удалось подключиться к $ip:$port"];
	}
	
	if (!@ssh2_auth_password($connection, $login, $password)) {
		return ['success' => false, 'error' => "Неверный логин или пароль"];
	}
	
	// Создаём файл на роутере
	if ($type === 'full') {
		$result = sshExec($connection, '/system backup save name='.$remote_file);
		if (!$result['success']) {
			ssh2_disconnect($connection);
			return ['success' => false, 'error' => 'Ошибка создания бэкапа на устройстве'];
		}
	} else {
		$result = sshExec($connection, '/export compact file='.$remote_file);
		if (!$result['success']) {
			ssh2_disconnect($connection);
			return ['success' => false, 'error' => 'Ошибка экспорта конфигурации на устройстве'];
		}
	}
	
	// Ждём появления файла (максимум 20 сек)
	$wait = 0;
	$fileExists = false;
	while ($wait < 20) {
		$result = sshExec($connection, '/file print count-only where name="'.$remote_file.'"');
		if ($result['success'] && trim($result['output']) === '1') {
			$fileExists = true;
			break;
		}
		sleep(1);
		$wait++;
	}
	
	if (!$fileExists) {
		ssh2_disconnect($connection);
		return ['success' => false, 'error' => "Таймаут: файл $remote_file не появился на роутере"];
	}
	
	// Скачиваем файл
	if (!@ssh2_scp_recv($connection, $remote_file, $local_file)) {
		ssh2_disconnect($connection);
		return ['success' => false, 'error' => "Ошибка скачивания файла с устройства"];
	}
	
	// Удаляем с роутера
	sshExec($connection, '/file remove '.$remote_file);
	ssh2_disconnect($connection);
	
	return [
		'success' => true, 
		'filename' => basename($local_file),
		'filepath' => $local_file,
		'ros_version' => $rosVersion,
		'message' => "Бэкап успешно создан: " . basename($local_file)
	];
}

// Функция для массового создания бэкапов (улучшенная версия)
function createMassBackup($db, ?callable $log = null) {
	$log = $log ?? function ($message) {};
	// Сначала считываем все устройства в массив, чтобы закрыть read-курсор
	// до начала write-операций (иначе SQLite блокируется)
	$devicesResult = $db->query('SELECT * FROM devices');
	$devicesList = [];
	while ($row = $devicesResult->fetchArray(SQLITE3_ASSOC)) {
		$devicesList[] = $row;
	}

	$results = [];
	$successCount = 0;
	$errorCount = 0;
	$processedDevices = [];
	$failedDevices = [];

	foreach ($devicesList as $device) {
		$processedDevices[] = $device['name'];
		$deviceHasError = false;
		$log("Обработка устройства: {$device['name']} ({$device['ip']}:{$device['port']})");
		
		// Создаем полный бэкап
		$fullResult = createMikrotikBackup($device, 'full');
		if ($fullResult['success']) {
			$stmt = $db->prepare('INSERT INTO backups (device_id, type, filename, ros_version) VALUES (?, ?, ?, ?)');
			$stmt->bindValue(1, $device['id'], SQLITE3_INTEGER);
			$stmt->bindValue(2, 'full', SQLITE3_TEXT);
			$stmt->bindValue(3, $fullResult['filename'], SQLITE3_TEXT);
			$stmt->bindValue(4, $fullResult['ros_version'], SQLITE3_TEXT);
			if ($stmt->execute()) {
				$successCount++;
				$log("  ✓ Полный бэкап: {$fullResult['filename']}");
			} else {
				$errorCount++;
				$deviceHasError = true;
				$log("  ✗ Полный бэкап: ошибка записи в БД");
			}
		} else {
			$log("  ✗ Полный бэкап: {$fullResult['error']}");
			$errorCount++;
			$deviceHasError = true;
		}

		// Небольшая пауза между бэкапами
		sleep(1);

		// Создаем экспорт конфигурации
		$configResult = createMikrotikBackup($device, 'config');
		if ($configResult['success']) {
			$stmt = $db->prepare('INSERT INTO backups (device_id, type, filename, ros_version) VALUES (?, ?, ?, ?)');
			$stmt->bindValue(1, $device['id'], SQLITE3_INTEGER);
			$stmt->bindValue(2, 'config', SQLITE3_TEXT);
			$stmt->bindValue(3, $configResult['filename'], SQLITE3_TEXT);
			$stmt->bindValue(4, $configResult['ros_version'], SQLITE3_TEXT);
			if ($stmt->execute()) {
				$successCount++;
				$log("  ✓ Экспорт конфигурации: {$configResult['filename']}");
			} else {
				$errorCount++;
				$deviceHasError = true;
				$log("  ✗ Экспорт конфигурации: ошибка записи в БД");
			}
		} else {
			$log("  ✗ Экспорт конфигурации: {$configResult['error']}");
			$errorCount++;
			$deviceHasError = true;
		}

		// Заодно проверяем обновления RouterOS, если устройство отвечает
		if ($fullResult['success'] || $configResult['success']) {
			saveDeviceVersions($db, $device['id'], ($configResult['ros_version'] ?? $fullResult['ros_version'] ?? ''), '');
			$check = checkDeviceUpdates($db, $device);
			if ($check['success'] && $check['ros_update_available']) {
				$log("  ↑ Доступна RouterOS {$check['latest_version']}");
			}
		}

		if ($deviceHasError) {
			$failedDevices[] = $device['name'];
		}

		// Пауза между устройствами
		sleep(2);
	}

	return [
		'success' => ($successCount > 0),
		'message' => "Массовое резервное копирование завершено. Успешно: $successCount, Ошибок: $errorCount",
		'success_count' => $successCount,
		'error_count' => $errorCount,
		'failed_devices' => $failedDevices,
		'processed_devices' => $processedDevices
	];
}

// Функция для логирования скачивания бэкапа
function logBackupDownload($db, $backupId, $username) {
	// Получаем информацию о бэкапе
	$stmt = $db->prepare('SELECT b.*, d.name as device_name FROM backups b LEFT JOIN devices d ON b.device_id = d.id WHERE b.id = ?');
	$stmt->bindValue(1, $backupId, SQLITE3_INTEGER);
	$backup = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
	
	if ($backup) {
		$description = "Скачан бэкап: {$backup['filename']}";
		logActivity($db, 'backup_download', $description, $backup['device_name'], $backup['filename']);
	}
}

// Функция для получения данных устройства по ID
function getDeviceById($db, $deviceId) {
	$stmt = $db->prepare('SELECT * FROM devices WHERE id = ?');
	$stmt->bindValue(1, $deviceId, SQLITE3_INTEGER);
	$result = $stmt->execute();
	$device = $result->fetchArray(SQLITE3_ASSOC);
	
	if ($device) {
		// Не возвращаем пароль в целях безопасности
		unset($device['password']);
		return $device;
	}
	
	return null;
}

// Функция для проверки, был ли бэкап за последние 24 часа (для конкретного устройства)
function hasRecentBackup($db, $deviceId) {
	// Ищем любой успешный бэкап за последние 24 часа
	$stmt = $db->prepare('
		SELECT COUNT(*) as has_backup 
		FROM backups 
		WHERE device_id = ? 
		AND filename IS NOT NULL
		AND created_at > datetime("now", "-24 hours")
	');
	$stmt->bindValue(1, $deviceId, SQLITE3_INTEGER);
	$result = $stmt->execute();
	$row = $result->fetchArray(SQLITE3_ASSOC);
	
	return ($row && $row['has_backup'] > 0);
}

// Функция для получения времени последнего бэкапа устройства
function getDeviceLastBackupTime($db, $deviceId) {
	$stmt = $db->prepare('
		SELECT created_at
		FROM backups
		WHERE device_id = ?
		AND filename IS NOT NULL
		ORDER BY created_at DESC
		LIMIT 1
	');
	$stmt->bindValue(1, $deviceId, SQLITE3_INTEGER);
	$result = $stmt->execute();
	$row = $result->fetchArray(SQLITE3_ASSOC);

	return $row ? $row['created_at'] : null;
}

// Последняя известная версия RouterOS для устройства (из последнего бэкапа)
function getDeviceLastRosVersion($db, $deviceId) {
	$stmt = $db->prepare('
		SELECT ros_version
		FROM backups
		WHERE device_id = ?
		  AND ros_version IS NOT NULL
		  AND ros_version != ""
		  AND ros_version != "Unknown"
		ORDER BY created_at DESC
		LIMIT 1
	');
	$stmt->bindValue(1, $deviceId, SQLITE3_INTEGER);
	$result = $stmt->execute();
	$row = $result->fetchArray(SQLITE3_ASSOC);

	return $row ? $row['ros_version'] : null;
}

// ─── Email ───────────────────────────────────────────────────────────────────

function getEmailSettings($db) {
	$result = $db->query('SELECT * FROM email_settings WHERE id = 1');
	$row = $result->fetchArray(SQLITE3_ASSOC);
	return $row ?: [
		'host' => '', 'port' => 587, 'encryption' => 'tls',
		'username' => '', 'password' => '', 'from_email' => '',
		'from_name' => 'MikroTik Backup', 'to_email' => '',
		'subject' => 'MikroTik Backup Report', 'enabled' => 0,
	];
}

function saveEmailSettings($db, $data) {
	$stmt = $db->prepare('UPDATE email_settings SET
		host=?, port=?, encryption=?, username=?, password=?,
		from_email=?, from_name=?, to_email=?, subject=?, enabled=?,
		updated_at=CURRENT_TIMESTAMP WHERE id=1');
	$stmt->bindValue(1,  $data['host'],       SQLITE3_TEXT);
	$stmt->bindValue(2,  (int)$data['port'],  SQLITE3_INTEGER);
	$stmt->bindValue(3,  $data['encryption'], SQLITE3_TEXT);
	$stmt->bindValue(4,  $data['username'],   SQLITE3_TEXT);
	$stmt->bindValue(5,  $data['password'],   SQLITE3_TEXT);
	$stmt->bindValue(6,  $data['from_email'], SQLITE3_TEXT);
	$stmt->bindValue(7,  $data['from_name'],  SQLITE3_TEXT);
	$stmt->bindValue(8,  $data['to_email'],   SQLITE3_TEXT);
	$stmt->bindValue(9,  $data['subject'],    SQLITE3_TEXT);
	$stmt->bindValue(10, $data['enabled'] ? 1 : 0, SQLITE3_INTEGER);
	return $stmt->execute();
}

// ─── Кастомный шаблон ────────────────────────────────────────────────────────

function getCustomTemplate($db) {
	return [
		'enabled'            => (bool)getSetting($db, 'custom_template_enabled', '0'),
		'body'               => getSetting($db, 'custom_template_body', ''),
		'error_block'        => getSetting($db, 'custom_template_error_block', ''),
	];
}

function saveCustomTemplate($db, $enabled, $body, $errorBlock = '') {
	setSetting($db, 'custom_template_enabled', $enabled ? '1' : '0');
	setSetting($db, 'custom_template_body', $body);
	setSetting($db, 'custom_template_error_block', $errorBlock);
}

// Уведомления о результате массового бэкапа (Telegram и Email)
function sendBackupReport($db, $title, $result, ?callable $log = null) {
	$log = $log ?? function ($message) {};
	$successCount  = $result['success_count'];
	$errorCount    = $result['error_count'];
	$failedDevices = $result['failed_devices'];
	$deviceCount   = count($result['processed_devices']);

	$message  = "<b>{$title}</b>\n";
	$message .= "<b>Время:</b> <i>" . date('Y-m-d H:i:s') . "</i>\n\n";
	$message .= "<blockquote><b>Успешно:</b> <i>{$successCount}</i>\n";
	$message .= "<b>Ошибок:</b> <i>{$errorCount}</i></blockquote>\n";
	if ($errorCount > 0 && !empty($failedDevices)) {
		$names = array_map(fn($d) => '<i>' . htmlspecialchars($d, ENT_NOQUOTES) . '</i>', $failedDevices);
		$message .= "\n<b>ВНИМАНИЕ!</b>\n<i>Есть ошибки при выполнении бэкапа!</i>\n\n";
		$message .= "<b>Устройства с ошибками:</b>\n";
		$message .= "<blockquote>" . implode(', ', $names) . "</blockquote>";
	}

	$log(sendTelegramNotification($message)
		? "✅ Уведомление отправлено в Telegram"
		: "ℹ️ Уведомление в Telegram не отправлено (возможно, не настроено)");

	$emailCfg = getEmailSettings($db);
	if (!$emailCfg['enabled'] || empty($emailCfg['host']) || empty($emailCfg['to_email'])) {
		$log("ℹ️ Email не отправлен: уведомления отключены или не настроены");
		return;
	}

	$subject   = $emailCfg['subject'] ?: 'MikroTik Backup Report';
	$customTpl = getCustomTemplate($db);
	if ($customTpl['enabled'] && !empty($customTpl['body'])) {
		$html = applyCustomTemplate($customTpl['body'], $successCount, $errorCount, $deviceCount, $failedDevices, $customTpl['error_block']);
		$sent = smtpSend($emailCfg, $emailCfg['to_email'], $subject, $html);
	} else {
		$html = buildBackupEmailBody($successCount, $errorCount, $failedDevices, $deviceCount);
		$sent = smtpSend($emailCfg, $emailCfg['to_email'], $subject, $html, $message);
	}
	$log($sent['success']
		? "✅ Уведомление отправлено на Email"
		: "❌ Email не отправлен: " . ($sent['error'] ?? 'неизвестная причина'));
}

function applyCustomTemplate($template, $successCount, $errorCount, $deviceCount = 0, $failedDevices = [], $errorBlockTemplate = '') {
	$errorBlock = '';
	if ($errorCount > 0 && !empty($failedDevices) && !empty($errorBlockTemplate)) {
		$failedList = implode("\n", array_map(fn($d) => htmlspecialchars($d, ENT_NOQUOTES), $failedDevices));
		// Убираем переносы сразу внутри тегов, чтобы в цитате не было пустых строк сверху и снизу
		$errorBlockTemplate = preg_replace('~(<(?:blockquote|i|b)>)\R+|\R+(?=</(?:blockquote|i|b)>)~i', '$1', $errorBlockTemplate);
		$errorBlock = str_replace('{{failed_devices}}', $failedList, $errorBlockTemplate);
	}

	return str_replace(
		['{{success_count}}', '{{error_count}}', '{{device_count}}', '{{date}}', '{{time}}', '{{error_block}}'],
		[$successCount, $errorCount, $deviceCount, date('d.m.Y'), date('H:i:s'), $errorBlock],
		$template
	);
}

// Простой SMTP-клиент на сокетах (без внешних зависимостей)
function smtpSend($cfg, $to, $subject, $htmlBody, $textBody = '') {
	$host      = $cfg['host'];
	$port      = (int)$cfg['port'];
	$enc       = strtolower($cfg['encryption']); // tls | ssl | none
	$user      = $cfg['username'];
	$pass      = $cfg['password'];
	$fromEmail = $cfg['from_email'];
	$fromName  = $cfg['from_name'];

	$errno = 0; $errstr = '';
	$timeout = 15;

	if ($enc === 'ssl') {
		$socket = @fsockopen("ssl://{$host}", $port, $errno, $errstr, $timeout);
	} else {
		$socket = @fsockopen($host, $port, $errno, $errstr, $timeout);
	}

	if (!$socket) {
		return ['success' => false, 'error' => "Не удалось подключиться к {$host}:{$port} — {$errstr}"];
	}

	$read = function() use ($socket) {
		$data = '';
		while ($line = fgets($socket, 512)) {
			$data .= $line;
			if (substr($line, 3, 1) === ' ') break;
		}
		return $data;
	};

	$send = function($cmd) use ($socket, $read) {
		fwrite($socket, $cmd . "\r\n");
		return $read();
	};

	$read(); // приветствие

	if ($enc === 'tls') {
		$send('EHLO localhost');
		$resp = $send('STARTTLS');
		if (strpos($resp, '220') === false) {
			fclose($socket);
			return ['success' => false, 'error' => 'STARTTLS не поддерживается сервером'];
		}
		if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
			fclose($socket);
			return ['success' => false, 'error' => 'Ошибка TLS рукопожатия'];
		}
	}

	$send('EHLO localhost');

	if (!empty($user)) {
		$send('AUTH LOGIN');
		$send(base64_encode($user));
		$resp = $send(base64_encode($pass));
		if (strpos($resp, '235') === false) {
			fclose($socket);
			return ['success' => false, 'error' => 'Ошибка авторизации SMTP (неверный логин или пароль)'];
		}
	}

	$send("MAIL FROM:<{$fromEmail}>");
	$send("RCPT TO:<{$to}>");
	$send('DATA');

	$boundary = 'MP_' . md5(uniqid());
	$fromEncoded = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
	$subjectEncoded = '=?UTF-8?B?' . base64_encode($subject) . '?=';
	$date = date('r');

	$headers  = "Date: {$date}\r\n";
	$headers .= "From: {$fromEncoded} <{$fromEmail}>\r\n";
	$headers .= "To: {$to}\r\n";
	$headers .= "Subject: {$subjectEncoded}\r\n";
	$headers .= "MIME-Version: 1.0\r\n";
	$headers .= "X-Mailer: MikroTik-Backup/1.0\r\n";

	if (!empty($textBody)) {
		$headers .= "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n";
		$body  = "--{$boundary}\r\n";
		$body .= "Content-Type: text/plain; charset=UTF-8\r\n";
		$body .= "Content-Transfer-Encoding: base64\r\n\r\n";
		$body .= chunk_split(base64_encode($textBody)) . "\r\n";
		$body .= "--{$boundary}\r\n";
		$body .= "Content-Type: text/html; charset=UTF-8\r\n";
		$body .= "Content-Transfer-Encoding: base64\r\n\r\n";
		$body .= chunk_split(base64_encode($htmlBody)) . "\r\n";
		$body .= "--{$boundary}--";
	} else {
		$headers .= "Content-Type: text/html; charset=UTF-8\r\n";
		$headers .= "Content-Transfer-Encoding: base64\r\n";
		$body = chunk_split(base64_encode($htmlBody));
	}

	$resp = $send($headers . "\r\n" . $body . "\r\n.");

	$send('QUIT');
	fclose($socket);

	if (strpos($resp, '250') === false) {
		return ['success' => false, 'error' => "Сервер отклонил письмо: {$resp}"];
	}

	return ['success' => true];
}

// Строим HTML-тело письма
function buildEmailHtml($title, $body, $isError = false, $date = '') {
	$accentColor = $isError ? '#e74c3c' : '#c0392b';
	$year        = date('Y');
	if (!$date) $date = date('d.m.Y H:i:s');

	$html  = '<!DOCTYPE html><html lang="ru"><head>';
	$html .= '<meta charset="UTF-8">';
	$html .= '<meta name="viewport" content="width=device-width,initial-scale=1.0">';
	$html .= '<title>' . htmlspecialchars($title) . '</title></head>';
	$html .= '<body style="margin:0;padding:0;background:#f0f0f0;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,sans-serif;">';
	$html .= '<table width="100%" cellpadding="0" cellspacing="0" style="background:#f0f0f0;padding:32px 16px;">';
	$html .= '<tr><td align="center">';
	$html .= '<table width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;">';

	// Header
	$html .= '<tr><td style="background:' . $accentColor . ';border-radius:12px 12px 0 0;padding:24px 32px;">';
	$html .= '<div style="display:inline-block;background:rgba(255,255,255,0.15);border-radius:8px;padding:6px 10px;margin-bottom:12px;">';
	$html .= '<span style="color:white;font-size:13px;font-weight:600;letter-spacing:0.5px;">MikroTik Backup System</span></div>';
	$html .= '<div style="color:white;font-size:22px;font-weight:700;line-height:1.2;">' . htmlspecialchars($title) . '</div>';
	$html .= '<div style="color:rgba(255,255,255,0.75);font-size:13px;margin-top:6px;">' . htmlspecialchars($date) . '</div>';
	$html .= '</td></tr>';

	// Body
	$html .= '<tr><td style="background:#ffffff;padding:28px 32px;">' . $body . '</td></tr>';

	// Footer
	$html .= '<tr><td style="background:#f8f8f8;border-radius:0 0 12px 12px;padding:16px 32px;border-top:1px solid #e8e8e8;">';
	$html .= '<div style="color:#999;font-size:12px;text-align:center;">';
	$html .= $year . ' &copy; MikroTik Backup System<br>Это автоматическое письмо, не отвечайте на него';
	$html .= '</div></td></tr>';

	$html .= '</table></td></tr></table></body></html>';
	return $html;
}

function buildBackupEmailBody($successCount, $errorCount, $failedDevices, $deviceCount) {
	$time = date('d.m.Y H:i:s');
	$statusColor  = $errorCount > 0 ? '#e74c3c' : '#27ae60';
	$statusText   = $errorCount > 0 ? 'Завершено с ошибками' : 'Успешно завершено';

	$failedBlock = '';
	if ($errorCount > 0 && !empty($failedDevices)) {
		$items = '';
		foreach ($failedDevices as $name) {
			$items .= "<li style='margin:4px 0;color:#c0392b;'>" . htmlspecialchars($name) . "</li>";
		}
		$failedBlock = <<<HTML
<div style="margin-top:20px;padding:16px;background:#fdf2f2;border-radius:8px;border:1px solid #f5c6cb;">
  <div style="font-size:13px;font-weight:700;color:#c0392b;margin-bottom:8px;">&#9888; Устройства с ошибками</div>
  <ul style="margin:0;padding-left:20px;font-size:13px;">{$items}</ul>
</div>
HTML;
	}

	$title = 'Автоматический бэкап MikroTik';
	$body = <<<HTML
<!-- Status line -->
<div style="display:flex;align-items:center;gap:10px;margin-bottom:20px;padding-bottom:16px;border-bottom:1px solid #e8e8e8;">
  <div style="width:10px;height:10px;border-radius:50%;background:{$statusColor};flex-shrink:0;"></div>
  <span style="font-size:14px;font-weight:600;color:{$statusColor};">{$statusText}</span>
</div>

<!-- Stats grid -->
<table width="100%" cellpadding="0" cellspacing="0" style="margin-bottom:20px;">
  <tr>
    <td width="33%" style="padding:4px;">
      <div style="background:#f8f9fa;border-radius:10px;padding:16px;text-align:center;">
        <div style="font-size:28px;font-weight:800;color:#1a1a1a;">{$deviceCount}</div>
        <div style="font-size:12px;color:#888;margin-top:4px;font-weight:500;">Устройств</div>
      </div>
    </td>
    <td width="33%" style="padding:4px;">
      <div style="background:#f0faf4;border-radius:10px;padding:16px;text-align:center;">
        <div style="font-size:28px;font-weight:800;color:#27ae60;">{$successCount}</div>
        <div style="font-size:12px;color:#888;margin-top:4px;font-weight:500;">Успешно</div>
      </div>
    </td>
    <td width="33%" style="padding:4px;">
      <div style="background:#fdf2f2;border-radius:10px;padding:16px;text-align:center;">
        <div style="font-size:28px;font-weight:800;color:#e74c3c;">{$errorCount}</div>
        <div style="font-size:12px;color:#888;margin-top:4px;font-weight:500;">Ошибок</div>
      </div>
    </td>
  </tr>
</table>

<!-- Time -->
<div style="font-size:13px;color:#666;padding:12px 16px;background:#f8f9fa;border-radius:8px;">
  &#128336; Время выполнения: <strong>{$time}</strong>
</div>

{$failedBlock}
HTML;

	return buildEmailHtml($title, $body, $errorCount > 0, $time);
}

function buildErrorEmailBody($errorMessage) {
	$time = date('d.m.Y H:i:s');
	$title = '&#10060; Критическая ошибка бэкапа';
	$errEscaped = htmlspecialchars($errorMessage);
	$body = <<<HTML
<div style="padding:16px;background:#fdf2f2;border-radius:8px;border-left:4px solid #e74c3c;margin-bottom:16px;">
  <div style="font-size:13px;font-weight:700;color:#c0392b;margin-bottom:6px;">Текст ошибки</div>
  <div style="font-size:13px;color:#721c24;font-family:monospace;">{$errEscaped}</div>
</div>
<div style="font-size:13px;color:#666;padding:12px 16px;background:#f8f9fa;border-radius:8px;">
  &#128336; Время: <strong>{$time}</strong>
</div>
HTML;

	return buildEmailHtml('Критическая ошибка бэкапа', $body, true, $time);
}

function sendEmailNotification($subject, $htmlBody, $textBody = '') {
	try {
		$db = initDatabase();
		$cfg = getEmailSettings($db);
		$db->close();

		if (!$cfg['enabled'] || empty($cfg['host']) || empty($cfg['to_email'])) {
			return false;
		}

		$result = smtpSend($cfg, $cfg['to_email'], $subject, $htmlBody, $textBody);
		return $result['success'];

	} catch (Exception $e) {
		error_log("Email notification error: " . $e->getMessage());
		return false;
	}
}


function testEmailConnection($cfg) {
	if (empty($cfg['host']) || empty($cfg['to_email'])) {
		return ['success' => false, 'error' => 'Укажите SMTP-хост и адрес получателя'];
	}
	$subject = 'Тестовое письмо — MikroTik Backup System';
	$time = date('d.m.Y H:i:s');
	$body = <<<HTML
<div style="padding:16px;background:#f0faf4;border-radius:8px;border-left:4px solid #27ae60;margin-bottom:16px;">
  <div style="font-size:14px;font-weight:600;color:#27ae60;">&#10003; Соединение установлено успешно</div>
  <div style="font-size:13px;color:#555;margin-top:6px;">Настройки SMTP корректны. Уведомления будут приходить на этот адрес.</div>
</div>
<div style="font-size:13px;color:#666;padding:12px 16px;background:#f8f9fa;border-radius:8px;">
  &#128336; Время проверки: <strong>{$time}</strong>
</div>
HTML;
	$html = buildEmailHtml('Тестовое письмо', $body, false, $time);
	return smtpSend($cfg, $cfg['to_email'], $subject, $html);
}
?>