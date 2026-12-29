<?php

require_once 'config.php';
require_once 'ui.php';

// Обработка выхода ДО любого вывода
if (($_GET['action'] ?? '') === 'logout') {
	session_destroy();
	header('Location: auth.php');
	exit;
}

if (!isAuthenticated()) {
	redirectToLogin();
}

$db = initDatabase();
$pages = ['dashboard' => 'Главная', 'devices' => 'Устройства', 'backups' => 'Бэкапы', 'compare' => 'Сравнение', 'settings' => 'Настройки'];
$page = isset($pages[$_GET['page'] ?? '']) ? $_GET['page'] : 'dashboard';
$ajax = $_GET['ajax'] ?? '';

// Защита от CSRF: каждый POST должен содержать токен текущей сессии
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals(csrfToken(), (string)($_POST['csrf_token'] ?? ''))) {
	http_response_code(403);
	exit('Сессия устарела. Обновите страницу и повторите действие.');
}

// Пока не сменён стандартный пароль, доступна только его смена
$mustChange = !empty($_SESSION['must_change_password']);
if ($mustChange) {
	$isPasswordChange = ($_POST['action'] ?? '') === 'change_password';
	if ($ajax !== '' || ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isPasswordChange)) {
		http_response_code(403);
		exit('Сначала смените стандартный пароль.');
	}
	$page = 'settings';
}

// ─── Запросы из страницы ─────────────────────────────────────────────────────
if ($ajax !== '') {
	header('Content-Type: application/json');
	$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';

	switch ($ajax) {
		case 'get_device':
			$device = getDeviceById($db, intval($_GET['id'] ?? 0));
			echo json_encode($device ? ['success' => true, 'device' => $device] : ['success' => false, 'error' => 'Устройство не найдено']);
			break;

		// Следующая порция журнала
		case 'logs':
			$chunk = fetchLogs($db, (string)($_GET['activity_type'] ?? 'all'), (string)($_GET['activity_date'] ?? ''), max(0, intval($_GET['offset'] ?? 0)));
			echo json_encode(['html' => renderLogRows($chunk['rows'], (string)($_GET['last_day'] ?? '')), 'count' => count($chunk['rows']), 'more' => $chunk['more']]);
			break;

		// Следующая порция списка бэкапов
		case 'runs':
			$runs = fetchRuns($db, (string)($_GET['device_id'] ?? 'all'), (string)($_GET['type'] ?? 'all'), (string)($_GET['date'] ?? ''));
			$offset = max(0, intval($_GET['offset'] ?? 0));
			$slice = array_slice($runs, $offset, RUN_PAGE_SIZE);
			echo json_encode(['html' => renderRuns($slice), 'count' => count($slice), 'more' => $offset + count($slice) < count($runs)]);
			break;

		// Проверка подключения до сохранения устройства
		case 'test_device':
			$id = intval($_POST['device_id'] ?? 0);
			$target = [
				'ip'       => trim($_POST['ip'] ?? ''),
				'port'     => intval($_POST['port'] ?? 22) ?: 22,
				'username' => trim($_POST['username'] ?? ''),
				'password' => $_POST['password'] ?? '',
			];
			if ($target['password'] === '' && $id) {
				// сохранённый пароль уходит только на тот адрес и логин, для которых он задан
				$stmt = $db->prepare('SELECT password FROM devices WHERE id = ? AND ip = ? AND port = ? AND username = ?');
				$stmt->bindValue(1, $id, SQLITE3_INTEGER);
				$stmt->bindValue(2, $target['ip'], SQLITE3_TEXT);
				$stmt->bindValue(3, $target['port'], SQLITE3_INTEGER);
				$stmt->bindValue(4, $target['username'], SQLITE3_TEXT);
				$saved = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
				$target['password'] = $saved['password'] ?? '';
			}
			if ($target['ip'] === '' || $target['username'] === '' || $target['password'] === '') {
				echo json_encode(['success' => false, 'message' => 'Укажите адрес, логин и пароль']);
				break;
			}
			$info = getMikrotikDeviceInfo($target);
			echo json_encode($info['success']
				? ['success' => true, 'message' => 'Подключение успешно: ' . $info['model'] . ', RouterOS ' . cleanRosVersion($info['version'])]
				: ['success' => false, 'message' => $info['error']]);
			break;

		case 'toggle_channel':
			$channel = (string)($_POST['channel'] ?? '');
			$enabled = ($_POST['enabled'] ?? '') === '1';
			$ok = $isPost && setChannelEnabled($db, $channel, $enabled);
			if ($ok) {
				$names = ['telegram' => 'Telegram', 'email' => 'Email', 'template' => 'Свой шаблон'];
				$types = ['telegram' => 'telegram_save', 'email' => 'email_save', 'template' => 'custom_template_save'];
				logActivity($db, $types[$channel], $names[$channel] . ($enabled ? ': включено' : ': выключено'));
			}
			echo json_encode(['success' => $ok]);
			break;

		case 'test_telegram':
			$result = testTelegramConnection(trim($_POST['bot_token'] ?? ''), trim($_POST['chat_id'] ?? ''));
			logActivity($db, 'telegram_test', 'Проверка подключения Telegram: ' . $result['message']);
			echo json_encode($result);
			break;

		case 'test_email':
			$testCfg = [
				'host'       => trim($_POST['email_host'] ?? ''),
				'port'       => intval($_POST['email_port'] ?? 587),
				'encryption' => $_POST['email_encryption'] ?? 'tls',
				'username'   => trim($_POST['email_username'] ?? ''),
				'password'   => $_POST['email_password'] ?? '',
				'from_email' => trim($_POST['email_from_email'] ?? ''),
				'from_name'  => trim($_POST['email_from_name'] ?? 'MikroTik Backup'),
				'to_email'   => trim($_POST['email_to'] ?? ''),
				'subject'    => trim($_POST['email_subject'] ?? 'MikroTik Backup Report'),
				'enabled'    => 1,
			];
			$result = testEmailConnection($testCfg);
			$message = $result['success']
				? 'Тестовое письмо успешно отправлено на ' . $testCfg['to_email']
				: 'Ошибка отправки: ' . ($result['error'] ?? 'неизвестная ошибка');
			logActivity($db, 'email_test', 'Проверка Email: ' . ($result['success'] ? 'успешно' : ($result['error'] ?? 'ошибка')));
			echo json_encode(['success' => $result['success'], 'message' => $message]);
			break;

		// Действия обновления RouterOS/RouterBoard
		case 'update_action':
			$actionType = $_POST['action_type'] ?? '';

			// Прямой SELECT (getDeviceById вырезает пароль ради безопасности JSON-ответа)
			$stmt = $db->prepare('SELECT * FROM devices WHERE id = ?');
			$stmt->bindValue(1, intval($_POST['device_id'] ?? 0), SQLITE3_INTEGER);
			$device = $stmt->execute()->fetchArray(SQLITE3_ASSOC);

			if (!$device || !$isPost) {
				echo json_encode(['success' => false, 'error' => 'Устройство не найдено']);
				break;
			}

			set_time_limit(120);

			switch ($actionType) {
				case 'status':
					$result = getMikrotikSystemStatus($device);
					if ($result['success']) {
						saveDeviceVersions($db, $device['id'], $result['ros_version'], $result['latest_version']);
					}
					break;
				case 'check':
					$result = checkDeviceUpdates($db, $device);
					if ($result['success']) {
						logActivity($db, 'device_update_check', 'Проверка обновлений: ' . ($result['latest_version'] ?: 'нет данных'), $device['name']);
					}
					break;
				case 'update':
					$result = mikrotikDownloadUpdate($device);
					if ($result['success']) {
						logActivity($db, 'device_update_download', 'Скачано обновление RouterOS', $device['name']);
					}
					break;
				case 'upgrade_fw':
					$result = mikrotikUpgradeFirmware($device);
					if ($result['success']) {
						logActivity($db, 'device_update_fw', 'Запланирован апгрейд firmware RouterBoard', $device['name']);
					}
					break;
				case 'reboot':
					$result = mikrotikReboot($device);
					if ($result['success']) {
						logActivity($db, 'device_update_reboot', 'Отправлена команда перезагрузки', $device['name']);
					}
					break;
				default:
					$result = ['success' => false, 'error' => 'Неизвестное действие'];
			}
			echo json_encode($result);
			break;

		default:
			http_response_code(404);
			echo json_encode(['success' => false, 'error' => 'Неизвестный запрос']);
	}
	exit;
}

// Обработка действий
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	switch ($_POST['action'] ?? '') {
		case 'add_device':
			$port = !empty($_POST['port']) ? intval($_POST['port']) : 22;
			$stmt = $db->prepare('INSERT INTO devices (name, ip, port, username, password) VALUES (?, ?, ?, ?, ?)');
			$stmt->bindValue(1, $_POST['name'], SQLITE3_TEXT);
			$stmt->bindValue(2, $_POST['ip'], SQLITE3_TEXT);
			$stmt->bindValue(3, $port, SQLITE3_INTEGER);
			$stmt->bindValue(4, $_POST['username'], SQLITE3_TEXT);
			$stmt->bindValue(5, $_POST['password'], SQLITE3_TEXT);
			$stmt->execute();
			
			// Получаем ID добавленного устройства
			$deviceId = $db->lastInsertRowID();
			
			// Получаем информацию об устройстве для определения модели
			$deviceInfo = [
				'ip' => $_POST['ip'],
				'port' => $port,
				'username' => $_POST['username'],
				'password' => $_POST['password']
			];
			
			$modelInfo = getMikrotikDeviceInfo($deviceInfo);
			$model = $modelInfo['success'] ? $modelInfo['model'] : 'Unknown';
			
			// Обновляем устройство с информацией о модели
			$stmt = $db->prepare('UPDATE devices SET model = ? WHERE id = ?');
			$stmt->bindValue(1, $model, SQLITE3_TEXT);
			$stmt->bindValue(2, $deviceId, SQLITE3_INTEGER);
			$stmt->execute();
			
			logActivity($db, 'device_add', 'Добавлено новое устройство', $_POST['name']);
			break;
			
		case 'edit_device':
			$deviceId = $_POST['device_id'];
			$port = !empty($_POST['port']) ? intval($_POST['port']) : 22;
			
			// Получаем текущие данные устройства
			$stmt = $db->prepare('SELECT * FROM devices WHERE id = ?');
			$stmt->bindValue(1, $deviceId, SQLITE3_INTEGER);
			$currentDevice = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
			
			if ($currentDevice) {
				// Если пароль не указан, используем старый
				$password = !empty($_POST['password']) ? $_POST['password'] : $currentDevice['password'];
				
				// Обновляем основные данные устройства
				$stmt = $db->prepare('UPDATE devices SET name = ?, ip = ?, port = ?, username = ?, password = ? WHERE id = ?');
				$stmt->bindValue(1, $_POST['name'], SQLITE3_TEXT);
				$stmt->bindValue(2, $_POST['ip'], SQLITE3_TEXT);
				$stmt->bindValue(3, $port, SQLITE3_INTEGER);
				$stmt->bindValue(4, $_POST['username'], SQLITE3_TEXT);
				$stmt->bindValue(5, $password, SQLITE3_TEXT);
				$stmt->bindValue(6, $deviceId, SQLITE3_INTEGER);
				$stmt->execute();
				
				// Получаем обновленную информацию об устройстве для определения модели
				$deviceInfo = [
					'ip' => $_POST['ip'],
					'port' => $port,
					'username' => $_POST['username'],
					'password' => $password
				];
				
				$modelInfo = getMikrotikDeviceInfo($deviceInfo);
				$model = $modelInfo['success'] ? $modelInfo['model'] : 'Unknown';
				
				// Обновляем модель устройства
				$stmt = $db->prepare('UPDATE devices SET model = ? WHERE id = ?');
				$stmt->bindValue(1, $model, SQLITE3_TEXT);
				$stmt->bindValue(2, $deviceId, SQLITE3_INTEGER);
				$stmt->execute();
				
				logActivity($db, 'device_edit', 'Устройство отредактировано', $_POST['name']);
				$_SESSION['settings_success'] = 'Устройство "' . $_POST['name'] . '" успешно обновлено';
			}
			break;
			
		case 'delete_device':
			$deviceId = $_POST['device_id'];
			
			// Получаем информацию об устройстве перед удалением
			$stmt = $db->prepare('SELECT * FROM devices WHERE id = ?');
			$stmt->bindValue(1, $deviceId, SQLITE3_INTEGER);
			$device = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
			
			if ($device) {
				// Получаем информацию об устройстве для удаления связанных файлов бэкапов
				$stmt = $db->prepare('SELECT * FROM backups WHERE device_id = ?');
				$stmt->bindValue(1, $deviceId, SQLITE3_INTEGER);
				$backups = $stmt->execute();
				
				while ($backup = $backups->fetchArray(SQLITE3_ASSOC)) {
					$backupPath = $backup['type'] === 'full' ? 'backup/bkp/' : 'backup/rsc/';
					$filePath = $backupPath . $backup['filename'];
					if (file_exists($filePath)) {
						unlink($filePath);
					}
				}
				
				// Удаляем устройство и каскадно удаляем бэкапы
				$stmt = $db->prepare('DELETE FROM devices WHERE id = ?');
				$stmt->bindValue(1, $deviceId, SQLITE3_INTEGER);
				$stmt->execute();
				
				logActivity($db, 'device_delete', 'Устройство удалено', $device['name']);
			}
			break;
			
		case 'delete_run':
			$ids = array_filter(array_map('intval', explode(',', $_POST['backup_ids'] ?? '')));
			foreach ($ids as $backupId) {
				$stmt = $db->prepare('SELECT b.*, d.name as device_name FROM backups b LEFT JOIN devices d ON b.device_id = d.id WHERE b.id = ?');
				$stmt->bindValue(1, $backupId, SQLITE3_INTEGER);
				$backup = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
				if (!$backup) continue;

				if (file_exists(backupPath($backup))) {
					unlink(backupPath($backup));
				}
				$stmt = $db->prepare('DELETE FROM backups WHERE id = ?');
				$stmt->bindValue(1, $backupId, SQLITE3_INTEGER);
				$stmt->execute();
				logActivity($db, 'backup_delete', 'Бэкап удален', $backup['device_name'], $backup['filename']);
			}
			break;
			
		case 'change_password':
			if (($_POST['new_password'] ?? '') === '' || $_POST['new_password'] === 'admin') {
				$_SESSION['settings_error'] = 'Задайте новый пароль, отличный от «admin»';
				break;
			}
			$stmt = $db->prepare('UPDATE users SET password = ? WHERE username = ?');
			$stmt->bindValue(1, password_hash($_POST['new_password'], PASSWORD_DEFAULT), SQLITE3_TEXT);
			$stmt->bindValue(2, $_SESSION['username'], SQLITE3_TEXT);
			$stmt->execute();
			
			logActivity($db, 'password_change', 'Пароль пользователя изменен');
			unset($_SESSION['must_change_password'], $_SESSION['settings_error']);
			$_SESSION['settings_success'] = 'Пароль изменён';
			break;
			
		case 'add_user':
			$stmt = $db->prepare('INSERT INTO users (username, password) VALUES (?, ?)');
			$stmt->bindValue(1, $_POST['username'], SQLITE3_TEXT);
			$stmt->bindValue(2, password_hash($_POST['password'], PASSWORD_DEFAULT), SQLITE3_TEXT);
			$stmt->execute();
			
			logActivity($db, 'user_add', 'Добавлен новый пользователь: ' . $_POST['username']);
			break;

		case 'delete_user':
			$usernameToDelete = $_POST['username'];
			
			// Не позволяем удалить последнего пользователя
			$userCount = $db->querySingle('SELECT COUNT(*) FROM users');
			if ($userCount <= 1) {
				$_SESSION['settings_error'] = 'Нельзя удалить последнего пользователя';
				break;
			}
			
			$stmt = $db->prepare('DELETE FROM users WHERE username = ?');
			$stmt->bindValue(1, $usernameToDelete, SQLITE3_TEXT);
			$stmt->execute();
			
			logActivity($db, 'user_delete', 'Пользователь удален: ' . $usernameToDelete);
			$_SESSION['settings_success'] = 'Пользователь ' . $usernameToDelete . ' удален';
			break;
			
		case 'create_backup':
			$deviceId = $_POST['device_id'];
			$type = $_POST['backup_type'];
			
			// Получаем информацию об устройстве
			$stmt = $db->prepare('SELECT * FROM devices WHERE id = ?');
			$stmt->bindValue(1, $deviceId, SQLITE3_INTEGER);
			$device = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
			
			if ($device) {
				// Используем вашу рабочую функцию бэкапирования
				$backupResult = createMikrotikBackup($device, $type);
				
				if ($backupResult['success']) {
					// Сохраняем информацию о бэкапе в базу
					$stmt = $db->prepare('INSERT INTO backups (device_id, type, filename, ros_version) VALUES (?, ?, ?, ?)');
					$stmt->bindValue(1, $deviceId, SQLITE3_INTEGER);
					$stmt->bindValue(2, $type, SQLITE3_TEXT);
					$stmt->bindValue(3, $backupResult['filename'], SQLITE3_TEXT);
					$stmt->bindValue(4, $backupResult['ros_version'], SQLITE3_TEXT);
					$stmt->execute();
					
					// Заодно проверяем обновления RouterOS
					set_time_limit(0);
					saveDeviceVersions($db, $device['id'], $backupResult['ros_version'], '');
					checkDeviceUpdates($db, $device);
					
					$_SESSION['backup_success'] = $backupResult['message'];
					logActivity($db, 'backup_create', 'Создан новый бэкап', $device['name'], $backupResult['filename']);
				} else {
					$_SESSION['backup_error'] = 'Ошибка создания бэкапа: ' . $backupResult['error'];
					logActivity($db, 'backup_error', 'Ошибка создания бэкапа: ' . $backupResult['error'], $device['name']);
				}
			} else {
				$_SESSION['backup_error'] = 'Устройство не найдено';
			}
			break;
			
		case 'mass_backup':
			set_time_limit(0);
			$massBackupResult = createMassBackup($db);

			if ($massBackupResult['success']) {
				$_SESSION['backup_success'] = $massBackupResult['message'];
				logActivity($db, 'mass_backup', 'Массовое резервное копирование завершено. Успешно: ' . $massBackupResult['success_count'] . ', Ошибок: ' . $massBackupResult['error_count']);
			} else {
				$_SESSION['backup_error'] = 'Ошибка массового бэкапа: ' . $massBackupResult['message'];
			}

			sendBackupReport($db, 'Массовый бэкап MikroTik', $massBackupResult);
			break;
			
		case 'update_schedule':
			$backupTime = $_POST['backup_time'];
			setSetting($db, 'backup_schedule_time', $backupTime);
			$_SESSION['settings_success'] = 'Время автоматического бэкапа обновлено: ' . $backupTime;
			logActivity($db, 'schedule_update', 'Обновлено время автоматического бэкапа: ' . $backupTime);
			break;
			
		case 'test_connection':
			$deviceId = $_POST['device_id'];
			$stmt = $db->prepare('SELECT * FROM devices WHERE id = ?');
			$stmt->bindValue(1, $deviceId, SQLITE3_INTEGER);
			$device = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
			
			if ($device) {
				$ssh = sshConnect($device);
				if ($ssh['success']) {
					$_SESSION['test_success'] = 'Подключение успешно установлено';
					if (isset($ssh['connection'])) {
						ssh2_disconnect($ssh['connection']);
					}
					logActivity($db, 'connection_test', 'Тест подключения успешен', $device['name']);
				} else {
					$_SESSION['test_error'] = 'Ошибка подключения: ' . $ssh['error'];
					logActivity($db, 'connection_error', 'Ошибка подключения: ' . $ssh['error'], $device['name']);
				}
			}
			break;
		
		// Добавить эти case в существующий switch($_POST['action']):
		case 'save_telegram':
			$bot_token = trim($_POST['bot_token'] ?? '');
			$chat_id = trim($_POST['chat_id'] ?? '');
			$enabled = getTelegramSettings($db)['enabled'] ? 1 : 0;
			
			saveTelegramSettings($db, $bot_token, $chat_id, $enabled);
			
			$_SESSION['settings_success'] = 'Настройки Telegram сохранены';
			logActivity($db, 'telegram_save', 'Настройки Telegram сохранены');
			break;
			
		case 'save_email':
			$emailData = [
				'host'       => trim($_POST['email_host'] ?? ''),
				'port'       => intval($_POST['email_port'] ?? 587),
				'encryption' => $_POST['email_encryption'] ?? 'tls',
				'username'   => trim($_POST['email_username'] ?? ''),
				'password'   => $_POST['email_password'] ?? '',
				'from_email' => trim($_POST['email_from_email'] ?? ''),
				'from_name'  => trim($_POST['email_from_name'] ?? 'MikroTik Backup'),
				'to_email'   => trim($_POST['email_to'] ?? ''),
				'subject'    => trim($_POST['email_subject'] ?? 'MikroTik Backup Report'),
				'enabled'    => getEmailSettings($db)['enabled'] ? 1 : 0,
			];
			saveEmailSettings($db, $emailData);
			$_SESSION['settings_success'] = 'Настройки Email сохранены';
			logActivity($db, 'email_save', 'Настройки Email сохранены');
			break;

		case 'save_custom_template':
			saveCustomTemplate(
				$db,
				getCustomTemplate($db)['enabled'],
				$_POST['custom_template_body'] ?? '',
				$_POST['custom_template_error_block'] ?? ''
			);
			$_SESSION['settings_success'] = 'Кастомный шаблон сохранён';
			logActivity($db, 'custom_template_save', 'Кастомный шаблон сохранён');
			break;
	}
	
	// Перенаправляем чтобы избежать повторной отправки формы
	header('Location: ' . $_SERVER['REQUEST_URI']);
	exit;
}

// Уведомления о результате последнего действия
$notices = [];
foreach (['backup_success' => false, 'backup_error' => true, 'test_success' => false, 'test_error' => true, 'settings_success' => false, 'settings_error' => true] as $key => $isError) {
	if (isset($_SESSION[$key])) {
		$notices[] = [$_SESSION[$key], $isError];
		unset($_SESSION[$key]);
	}
}

$theme = ($_COOKIE['theme'] ?? '') === 'light' ? 'light' : 'dark';
$currentUser = $_SESSION['username'];
$version = json_decode((string)@file_get_contents(__DIR__ . '/version.json'), true)['version'] ?? '';
$navIcons = ['dashboard' => 'dashboard', 'devices' => 'router', 'backups' => 'backups', 'compare' => 'compare', 'settings' => 'gear'];
// Версия в адресе заставляет браузер взять новые стили и скрипт после обновления
$asset = fn($file) => e($file . '?v=' . @filemtime(__DIR__ . '/' . $file));
?>
<!DOCTYPE html>
<html lang="ru">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title>MikroTik Backup System</title>
	<link rel="stylesheet" href="<?= $asset('app.css') ?>">
</head>
<body class="app" data-theme="<?= $theme ?>">
<div class="mk-shell">
	<aside class="mk-side">
		<div class="mk-logo">
			<span class="mk-mark"><svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2L2 7v10l10 5 10-5V7L12 2zm0 2.3l7.5 3.75L12 11.8 4.5 8.05 12 4.3zM3.5 9.1l8 4v7.6l-8-4V9.1zm9.5 11.6V13.1l8-4v7.6l-8 4z"/></svg></span>
			<span><b>MikroTik</b><small>Backup System</small></span>
		</div>
		<nav class="mk-nav" aria-label="Разделы">
			<?php foreach ($pages as $id => $title): ?>
				<a class="sn" href="?page=<?= $id ?>"<?= $page === $id ? ' aria-current="true"' : '' ?>><?= icon($navIcons[$id], 15) ?><span class="t"><?= $title ?></span></a>
			<?php endforeach; ?>
			<a class="sn" href="?action=logout"><?= icon('out', 15) ?><span class="t">Выход</span></a>
		</nav>
		<div class="mk-foot">
			<div>Версия: <span class="mono mk-ver"><?= e($version) ?></span></div>
			<div>2026 © bolgov0zero</div>
		</div>
	</aside>

	<main class="mk-main">
		<div class="mk-head">
			<h2><?= $pages[$page] ?></h2>
			<div class="mk-userbox">
				<button type="button" class="mk-user" data-act="menu" aria-expanded="false" aria-haspopup="true"><span class="mk-av" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($currentUser, 0, 1))) ?></span><b><?= e($currentUser) ?></b><?= icon('down', 13) ?></button>
				<div class="mk-menu" id="userMenu" hidden>
					<span class="dim">Тема</span>
					<div class="seg">
						<button type="button" data-act="theme" data-theme="dark" aria-pressed="<?= $theme === 'dark' ? 'true' : 'false' ?>"><?= icon('moon') ?>Графит</button>
						<button type="button" data-act="theme" data-theme="light" aria-pressed="<?= $theme === 'light' ? 'true' : 'false' ?>"><?= icon('sun') ?>Молоко</button>
					</div>
					<button type="button" class="mk-mi" data-act="open" data-dialog="passwordDialog"><?= icon('key') ?>Сменить пароль</button>
					<a class="mk-mi" href="?action=logout"><?= icon('out') ?>Выход</a>
				</div>
			</div>
		</div>

		<?php foreach ($notices as [$text, $isError]): ?>
			<div class="mk-notice<?= $isError ? ' bad' : '' ?> auto-hide" role="status"><?= e($text) ?></div>
		<?php endforeach; ?>
		<?php if ($mustChange): ?>
			<div class="mk-notice bad" role="alert">Смените стандартный пароль «admin», чтобы продолжить работу.</div>
		<?php endif; ?>

		<?php include __DIR__ . '/pages/' . $page . '.php'; ?>
	</main>
</div>

<?php include __DIR__ . '/dialogs.php'; ?>

<div class="mk-busy" id="busy" hidden><div class="mk-busy-box" role="status"><span class="mk-spin"></span><span id="busyText">Выполняется…</span></div></div>
<div class="toast" id="toast" role="status"></div>

<script>
const APP = <?= json_encode([
	'csrf' => csrfToken(),
	'mustChange' => $mustChange,
	'expandIcon' => icon('expand', 13),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<script src="<?= $asset('controls.js') ?>"></script>
<script src="<?= $asset('viewer.js') ?>"></script>
<script src="<?= $asset('app.js') ?>"></script>
</body>
</html>
