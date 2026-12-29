<?php
$telegramSettings = getTelegramSettings($db);
$emailSettings    = getEmailSettings($db);
$customTemplate   = getCustomTemplate($db);
$backupTime       = getSetting($db, 'backup_schedule_time', '02:00');

$telegramReady = !empty($telegramSettings['bot_token']) && !empty($telegramSettings['chat_id']);
$emailReady    = !empty($emailSettings['host']) && !empty($emailSettings['to_email']);
$templateReady = !empty($customTemplate['body']);

// Каналы уведомлений: имя, значок, окно настроек, включён, настроен, пояснение
$channels = [
	'telegram' => ['Telegram', 'chat', 'telegramDialog', (bool)$telegramSettings['enabled'], $telegramReady,
		$telegramReady ? 'Бот отправляет в чат ' . $telegramSettings['chat_id'] : 'Нужны токен бота и ID чата'],
	'email' => ['Email', 'mail', 'emailDialog', (bool)$emailSettings['enabled'], $emailReady,
		$emailReady ? $emailSettings['host'] . ' → ' . $emailSettings['to_email'] : 'Отчёты через SMTP: сервер ещё не указан'],
	'template' => ['Свой шаблон', 'code', 'templateDialog', $customTemplate['enabled'], $templateReady,
		$customTemplate['enabled'] ? 'Своё сообщение для отправки через n8n в Telegram' : 'Письма уходят в стандартном оформлении'],
];
$enabledCount = (int)$channels['telegram'][3] + (int)$channels['email'][3];

$users = [];
$result = $db->query('SELECT username FROM users ORDER BY username');
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
	$users[] = $row['username'];
}

// Данные для предпросмотра шаблона: устройства без свежего бэкапа считаются ошибочными
$deviceList = fetchDevices($db);
$failedNames = array_column(array_filter($deviceList, fn($d) => !$d['recent']), 'name');

$field = function ($label, $name, $value, $type = 'text', $placeholder = '') {
	echo '<label class="fl"><span>' . $label . '</span><span class="field"><input type="' . $type . '" name="' . $name . '" value="' . e($value) . '" placeholder="' . e($placeholder) . '" autocomplete="' . ($type === 'password' ? 'new-password' : 'off') . '"></span></label>';
};
$dialogHead = function ($title) {
	echo '<div class="mdl-h"><h3>' . $title . '</h3><button type="button" class="btn xs" data-act="close" aria-label="Закрыть">' . icon('x') . '</button></div>';
};
$dialogFoot = function ($test = '') {
	echo '<div class="mdl-f">' . ($test ? '<button type="button" class="btn" data-act="' . $test . '">Проверить</button>' : '')
		. '<span class="spacer"></span><button type="button" class="btn" data-act="close">Отмена</button><button type="submit" class="btn primary">Сохранить</button></div>';
};
$csrf = '<input type="hidden" name="csrf_token" value="' . csrfToken() . '">';
?>
<div class="mk-set">
	<div class="mk-col">
		<section class="mk-card">
			<form class="mk-row" method="POST">
				<?= $csrf ?>
				<input type="hidden" name="action" value="update_schedule">
				<span class="mk-tile"><?= icon('calendar', 15) ?></span>
				<span class="mk-main-col"><b class="mk-title">Расписание бэкапов</b><span class="mk-sub">Следующий запуск: <?= $backupTime > date('H:i') ? 'сегодня' : 'завтра' ?> в <?= e($backupTime) ?></span></span>
				<span class="field"><input type="time" name="backup_time" id="scheduleTime" value="<?= e($backupTime) ?>" aria-label="Время бэкапа" required></span>
				<button type="submit" class="btn sm primary" id="scheduleSave" hidden>Сохранить</button>
			</form>
		</section>

		<section class="mk-card">
			<div class="mk-card-h"><h3>Уведомления</h3><span class="grow"></span><span class="dim mk-small" id="channelSummary">Включено каналов: <?= $enabledCount ?> из 2</span></div>
			<?php foreach ($channels as $key => [$name, $iconName, $dialog, $enabled, $ready, $info]):
				$statusText = !$enabled ? 'Выключено' : ($ready ? 'Включено' : 'Не настроено');
				$statusClass = !$enabled ? 'b-mute' : ($ready ? 'b-ok' : 'b-warn');
			?>
				<div class="mk-row" data-channel="<?= $key ?>" data-ready="<?= $ready ? '1' : '0' ?>" data-dialog="<?= $dialog ?>">
					<span class="mk-tile<?= $enabled ? '' : ' off' ?>"><?= icon($iconName, 15) ?></span>
					<span class="mk-main-col"><span class="mk-line"><b class="mk-title"><?= $name ?></b><span class="badge <?= $statusClass ?>" data-status><?= $statusText ?></span></span><span class="mk-sub"><?= e($info) ?></span></span>
					<button type="button" class="btn sm" data-act="open" data-dialog="<?= $dialog ?>" aria-label="Настроить: <?= $name ?>">Настроить</button>
					<label class="sw"><input type="checkbox" data-toggle aria-label="<?= $name ?>"<?= $enabled ? ' checked' : '' ?>><i></i></label>
				</div>
			<?php endforeach; ?>
		</section>
	</div>

	<div class="mk-col">
		<section class="mk-card">
			<div class="mk-card-h"><h3>Пользователи</h3><span class="grow"></span><button type="button" class="btn sm" data-act="open" data-dialog="userDialog"><?= icon('plus', 13) ?>Добавить</button></div>
			<?php foreach ($users as $name): $me = $name === $_SESSION['username']; ?>
				<div class="mk-row">
					<span class="mk-av"><?= e(mb_strtoupper(mb_substr($name, 0, 1))) ?></span>
					<span class="mk-main-col"><b class="mk-title"><?= e($name) ?></b><span class="mk-sub"><?= $me ? 'Это вы · текущая сессия' : 'Может входить в систему' ?></span></span>
					<?php if ($me): ?>
						<button type="button" class="btn sm" data-act="open" data-dialog="passwordDialog"><?= icon('key', 13) ?>Сменить пароль</button>
					<?php else: ?>
						<button type="button" class="btn sm icon danger" data-act="delete-user" data-name="<?= e($name) ?>" aria-label="Удалить <?= e($name) ?>" title="Удалить"><?= icon('trash') ?></button>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</section>
	</div>
</div>

<div class="dlg-scrim" id="telegramDialog" hidden>
	<div class="dlg mdl" role="dialog" aria-label="Telegram уведомления" style="width:440px">
		<?php $dialogHead('Telegram уведомления'); ?>
		<form method="POST">
			<?= $csrf ?>
			<input type="hidden" name="action" value="save_telegram">
			<div class="mdl-b">
				<?php $field('Токен бота', 'bot_token', $telegramSettings['bot_token'], 'password', '1234567890:ABC...'); ?>
				<?php $field('ID чата', 'chat_id', $telegramSettings['chat_id'], 'text', '-100123456789'); ?>
				<div class="mk-notice" data-result role="status" hidden></div>
			</div>
			<?php $dialogFoot('test-telegram'); ?>
		</form>
	</div>
</div>

<div class="dlg-scrim" id="emailDialog" hidden>
	<div class="dlg mdl" role="dialog" aria-label="Email уведомления" style="width:620px">
		<?php $dialogHead('Email уведомления'); ?>
		<form method="POST">
			<?= $csrf ?>
			<input type="hidden" name="action" value="save_email">
			<div class="mdl-b">
				<div class="mk-cols3">
					<?php $field('SMTP хост', 'email_host', $emailSettings['host'], 'text', 'smtp.gmail.com'); ?>
					<?php $field('Порт', 'email_port', (int)$emailSettings['port'] ?: 587, 'number'); ?>
					<label class="fl"><span>Шифрование</span><select class="mk-select" name="email_encryption">
						<?php foreach (['tls' => 'TLS', 'ssl' => 'SSL', 'none' => 'Нет'] as $value => $title): ?>
							<option value="<?= $value ?>"<?= $emailSettings['encryption'] === $value ? ' selected' : '' ?>><?= $title ?></option>
						<?php endforeach; ?>
					</select></label>
				</div>
				<div class="mk-cols2">
					<?php
					$field('Логин SMTP', 'email_username', $emailSettings['username'], 'text', 'user@example.com');
					$field('Пароль SMTP', 'email_password', $emailSettings['password'], 'password', '••••••••');
					$field('От кого (email)', 'email_from_email', $emailSettings['from_email'], 'email', 'backup@example.com');
					$field('От кого (имя)', 'email_from_name', $emailSettings['from_name'] ?: 'MikroTik Backup');
					$field('Кому (получатель)', 'email_to', $emailSettings['to_email'], 'email', 'admin@example.com');
					$field('Тема письма', 'email_subject', $emailSettings['subject'] ?: 'MikroTik Backup Report');
					?>
				</div>
				<div class="mk-notice" data-result role="status" hidden></div>
			</div>
			<?php $dialogFoot('test-email'); ?>
		</form>
	</div>
</div>

<div class="dlg-scrim" id="templateDialog" hidden>
	<div class="dlg mdl wide" role="dialog" aria-label="Свой шаблон уведомления" style="width:940px">
		<?php $dialogHead('Свой шаблон уведомления'); ?>
		<form method="POST">
			<?= $csrf ?>
			<input type="hidden" name="action" value="save_custom_template">
			<div class="mdl-b">
				<div class="mk-tpl">
					<div class="mk-col">
						<label class="fl"><span>Шаблон письма</span><textarea class="ta mono" rows="9" name="custom_template_body" id="tplBody" placeholder="Введите HTML-шаблон..."><?= e($customTemplate['body']) ?></textarea></label>
						<label class="fl"><span>Блок ошибок: подставляется в {{error_block}}, только если есть ошибки</span><textarea class="ta mono" rows="4" name="custom_template_error_block" id="tplError" placeholder="Пример: Устройства с ошибками: {{failed_devices}}"><?= e($customTemplate['error_block']) ?></textarea></label>
						<div class="mk-vars"><span class="dim">Вставить:</span>
							<?php foreach (['{{success_count}}', '{{error_count}}', '{{device_count}}', '{{date}}', '{{time}}', '{{error_block}}', '{{failed_devices}}', '<b>', '<i>', '<blockquote>'] as $variable): ?>
								<button type="button" class="badge b-mute mono mk-var" data-insert="<?= e($variable) ?>"><?= e($variable) ?></button>
							<?php endforeach; ?>
						</div>
					</div>
					<div class="mk-col">
						<span class="mk-cap">Как выглядит в Telegram</span>
						<div class="mk-bubble" id="tplPreview"
							data-devices="<?= count($deviceList) ?>"
							data-failed="<?= e(json_encode(array_values($failedNames), JSON_UNESCAPED_UNICODE)) ?>"></div>
						<span class="dim mk-small"><?= $failedNames ? 'Пример на ваших устройствах, с ошибкой: ' . e(implode(', ', $failedNames)) : 'Пример на ваших устройствах: ошибок нет, блок ошибок не показывается' ?></span>
					</div>
				</div>
			</div>
			<?php $dialogFoot(); ?>
		</form>
	</div>
</div>

<div class="dlg-scrim" id="userDialog" hidden>
	<div class="dlg mdl" role="dialog" aria-label="Новый пользователь" style="width:400px">
		<?php $dialogHead('Новый пользователь'); ?>
		<form method="POST">
			<?= $csrf ?>
			<input type="hidden" name="action" value="add_user">
			<div class="mdl-b">
				<label class="fl"><span>Логин</span><span class="field"><input type="text" name="username" placeholder="username" autocomplete="off" required></span></label>
				<label class="fl"><span>Пароль</span><span class="field"><input type="password" name="password" placeholder="••••••••" autocomplete="new-password" required></span></label>
			</div>
			<div class="mdl-f"><span class="spacer"></span><button type="button" class="btn" data-act="close">Отмена</button><button type="submit" class="btn primary">Добавить</button></div>
		</form>
	</div>
</div>
