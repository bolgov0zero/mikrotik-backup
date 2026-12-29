<?php
require_once 'config.php';

// Функция для логирования в файл (для cron)
function logToFile($message) {
	$logFile = '/var/www/html/backup_scheduler.log';
	// При превышении 1 МБ лог переименовывается в .1 (хранится одна старая копия)
	if (is_file($logFile) && filesize($logFile) > 1024 * 1024) {
		@rename($logFile, $logFile . '.1');
	}
	$timestamp = date('Y-m-d H:i:s');
	$logMessage = "[{$timestamp}] {$message}\n";
	file_put_contents($logFile, $logMessage, FILE_APPEND | LOCK_EX);
}

// Возвращает дату запуска по расписанию, если пора выполнять бэкап, иначе null.
// Пропущенный запуск догоняется в течение часа.
function dueBackupDate($db) {
	$backupTime = getSetting($db, 'backup_schedule_time', '02:00');
	$now = time();
	$slot = strtotime(date('Y-m-d') . ' ' . $backupTime);
	if ($slot > $now) {
		$slot = strtotime('-1 day', $slot);
	}
	if ($now - $slot >= 3600) {
		return null;
	}

	$date = date('Y-m-d', $slot);
	if (getSetting($db, 'last_scheduled_backup_date', '') === $date
		&& getSetting($db, 'last_scheduled_backup_time', '') === $backupTime) {
		return null;
	}
	return $date;
}

// Основная логика
try {
	$db = initDatabase();
	$dueDate = dueBackupDate($db);

	if ($dueDate !== null) {
		// Отмечаем запуск сразу, чтобы cron через минуту не начал второй бэкап
		setSetting($db, 'last_scheduled_backup_date', $dueDate);
		setSetting($db, 'last_scheduled_backup_time', getSetting($db, 'backup_schedule_time', '02:00'));

		if ($db->querySingle('SELECT COUNT(*) FROM devices') == 0) {
			logToFile("Прерывание: нет устройств для бэкапа");
		} else {
			logToFile(">>> ЗАПУСК МАССОВОГО БЭКАПА <<<");
			$result = createMassBackup($db, 'logToFile');

			$message = "Автоматический бэкап завершен. Успешно: {$result['success_count']}, Ошибок: {$result['error_count']}";
			logToFile(">>> РЕЗУЛЬТАТ БЭКАПА: {$message} <<<");
			logActivity($db, 'scheduled_backup', $message);

			sendBackupReport($db, 'Автоматический бэкап MikroTik', $result, 'logToFile');
		}
	}

	$db->close();

} catch (Exception $e) {
	$errorMsg = "КРИТИЧЕСКАЯ ОШИБКА: {$e->getMessage()}";
	logToFile($errorMsg);
	
	// Пытаемся записать ошибку в базу
	try {
		$db = initDatabase();
		logActivity($db, 'scheduled_backup_error', $errorMsg);
		
		// Уведомление об ошибке в Telegram
		$telegram_error_msg  = "❌ <b>КРИТИЧЕСКАЯ ОШИБКА БЭКАПА</b>\n";
		$telegram_error_msg .= "📅 Дата: " . date('d.m.Y H:i') . "\n";
		$telegram_error_msg .= "💥 Ошибка: " . $e->getMessage();
		sendTelegramNotification($telegram_error_msg);

		// Уведомление об ошибке на Email
		$errCfg  = getEmailSettings($db);
		$errHtml = buildErrorEmailBody($e->getMessage());
		if ($errCfg['enabled'] && !empty($errCfg['host']) && !empty($errCfg['to_email'])) {
			smtpSend($errCfg, $errCfg['to_email'], '❌ Критическая ошибка бэкапа MikroTik', $errHtml, $telegram_error_msg);
		}
		
		$db->close();
	} catch (Exception $e2) {
		logToFile("Не удалось записать ошибку в базу: {$e2->getMessage()}");
	}
	
	logToFile("=== ПРОВЕРКА ЗАВЕРШЕНА С ОШИБКАМИ ===");
}
?>