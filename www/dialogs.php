<?php
// Окна, общие для всех страниц
$csrf = '<input type="hidden" name="csrf_token" value="' . csrfToken() . '">';
$head = function ($title, $titleId = '') {
	echo '<div class="mdl-h"><h3' . ($titleId ? ' id="' . $titleId . '"' : '') . '>' . $title . '</h3><button type="button" class="btn xs" data-act="close" aria-label="Закрыть">' . icon('x') . '</button></div>';
};
?>
<div class="dlg-scrim" id="passwordDialog" hidden>
	<div class="dlg mdl" role="dialog" aria-label="Сменить пароль" style="width:400px">
		<?php $head('Сменить пароль'); ?>
		<form method="POST" action="?page=settings">
			<?= $csrf ?>
			<input type="hidden" name="action" value="change_password">
			<div class="mdl-b">
				<label class="fl"><span>Новый пароль</span><span class="field"><input type="password" name="new_password" placeholder="Введите новый пароль" autocomplete="new-password" required></span></label>
			</div>
			<div class="mdl-f"><span class="spacer"></span><button type="button" class="btn" data-act="close">Отмена</button><button type="submit" class="btn primary">Сменить</button></div>
		</form>
	</div>
</div>

<div class="dlg-scrim" id="deviceDialog" hidden>
	<div class="dlg mdl" role="dialog" aria-labelledby="deviceTitle" style="width:480px">
		<div class="mdl-h mk-dh">
			<span class="mk-tile"><?= icon('router', 16) ?></span>
			<span class="mk-main-col"><h3 id="deviceTitle">Новое устройство</h3><span class="mk-sub">Подключение по SSH</span></span>
			<button type="button" class="btn xs" data-act="close" aria-label="Закрыть"><?= icon('x') ?></button>
		</div>
		<form method="POST" id="deviceForm" data-busy="Подключаемся к устройству…">
			<?= $csrf ?>
			<input type="hidden" name="action" value="add_device">
			<input type="hidden" name="device_id" value="">
			<div class="mdl-b">
				<label class="fl"><span>Имя устройства</span><span class="field"><input type="text" name="name" placeholder="например, office-gw" autocomplete="off" required></span></label>
				<div class="mk-group">
					<div class="mk-cols-host">
						<label class="fl"><span>IP адрес или имя хоста</span><span class="field"><input type="text" name="ip" placeholder="10.0.0.1" autocomplete="off" required></span></label>
						<label class="fl"><span>Порт SSH</span><span class="field"><input type="number" name="port" value="22" min="1" max="65535"></span></label>
					</div>
					<div class="mk-cols2">
						<label class="fl"><span>Логин</span><span class="field"><input type="text" name="username" placeholder="backup" autocomplete="off" required></span></label>
						<div class="fl"><label for="devicePassword">Пароль</label><span class="field"><input type="password" id="devicePassword" name="password" autocomplete="new-password"><button type="button" class="mk-eye" id="deviceEye" aria-label="Показать пароль" aria-pressed="false"><?= icon('eye') ?></button></span></div>
					</div>
					<p class="dim mk-small" id="passwordHint" hidden>Пароль сохранён. Чтобы не менять его, оставьте поле пустым.</p>
					<div class="mk-test">
						<button type="button" class="btn sm" id="deviceTest"><?= icon('plug') ?>Проверить подключение</button>
						<div class="mk-notice" id="deviceResult" role="status" hidden></div>
					</div>
				</div>
			</div>
			<div class="mdl-f">
				<button type="button" class="btn ghost danger" data-act="delete-device" id="deviceDelete" hidden><?= icon('trash') ?>Удалить</button>
				<span class="spacer"></span>
				<button type="button" class="btn" data-act="close">Отмена</button>
				<button type="submit" class="btn primary" id="deviceSubmit">Добавить</button>
			</div>
		</form>
	</div>
</div>

<div class="dlg-scrim" id="backupDialog" hidden>
	<div class="dlg mdl" role="dialog" aria-label="Создать бэкап" style="width:400px">
		<?php $head('Создать бэкап', 'backupTitle'); ?>
		<form method="POST" id="backupForm" data-busy="Создаём бэкап и проверяем обновления…">
			<?= $csrf ?>
			<input type="hidden" name="action" value="create_backup">
			<input type="hidden" name="device_id" value="">
			<input type="hidden" name="backup_type" value="full">
			<div class="mdl-b">
				<span class="dim mk-small">Тип бэкапа</span>
				<div class="opts">
					<button type="button" class="optc" data-type="full" aria-pressed="true"><b>Полный бэкап</b><small>Бинарный файл .backup со всей конфигурацией</small></button>
					<button type="button" class="optc" data-type="config" aria-pressed="false"><b>Экспорт конфигурации</b><small>Текстовый файл .rsc с настройками</small></button>
				</div>
			</div>
			<div class="mdl-f"><span class="spacer"></span><button type="button" class="btn" data-act="close">Отмена</button><button type="submit" class="btn primary"><?= icon('backups') ?>Создать бэкап</button></div>
		</form>
	</div>
</div>

<div class="dlg-scrim" id="updateDialog" hidden>
	<div class="dlg mdl" role="dialog" aria-label="Обновление устройства" style="width:560px">
		<?php $head('Обновление устройства', 'updateTitle'); ?>
		<div class="mdl-b">
			<div class="panel">
				<?php foreach ([
					'ros_version' => 'RouterOS:', 'board' => 'Модель:', 'current_fw' => 'Firmware RouterBoard:', 'upgrade_fw' => 'Доступный firmware:',
					'channel' => 'Канал обновлений:', 'latest_version' => 'Доступная версия RouterOS:', 'update_status' => 'Статус:',
				] as $key => $label): ?>
					<div class="mk-kv" data-row="<?= $key ?>"><span class="dim"><?= $label ?></span><span class="mono" data-value="<?= $key ?>">—</span></div>
				<?php endforeach; ?>
			</div>
			<div class="mk-btns">
				<button type="button" class="btn sm" id="updCheck"><?= icon('check') ?>Проверить обновления</button>
				<button type="button" class="btn sm primary" id="updDownload" disabled><?= icon('download') ?>Обновить RouterOS</button>
				<button type="button" class="btn sm primary" id="updFirmware" disabled><?= icon('up') ?>Апгрейд RouterBoard</button>
				<button type="button" class="btn sm danger" id="updReboot"><?= icon('refresh') ?>Перезагрузить</button>
			</div>
			<div class="panel mono" id="updLog"></div>
		</div>
	</div>
</div>

<div class="dlg-scrim" id="viewDialog" hidden>
	<div class="dlg vwin" role="dialog" aria-label="Просмотр конфигурации">
		<div class="vhead">
			<span class="mk-tile"><?= icon('file', 15) ?></span>
			<span class="mk-main-col"><b class="mk-title mono" id="viewName"></b><span class="mk-sub" id="viewMeta"></span></span>
			<div class="seg vmode">
				<button type="button" data-view="table" aria-pressed="true"><?= icon('table') ?>Таблица</button>
				<button type="button" data-view="text" aria-pressed="false"><?= icon('code') ?>Текст</button>
			</div>
			<span class="field vsearch"><?= icon('search') ?><input type="search" id="viewSearch" aria-label="Поиск" placeholder="Адрес, порт, комментарий" autocomplete="off"><span class="mono dim" id="viewCounter"></span></span>
			<button type="button" class="btn sm icon" id="viewPrev" aria-label="Предыдущее совпадение" data-text-only hidden><?= icon('chevup') ?></button>
			<button type="button" class="btn sm icon" id="viewNext" aria-label="Следующее совпадение" data-text-only hidden><?= icon('down') ?></button>
			<div class="seg" data-text-only hidden>
				<button type="button" id="viewWrap" aria-pressed="true" title="Переносить длинные строки"><?= icon('wrap') ?>Перенос</button>
				<button type="button" id="viewJoin" aria-pressed="false" title="Склеить строки, разорванные знаком \">Склеить «\»</button>
			</div>
			<button type="button" class="btn sm" id="viewCopy"><?= icon('copy') ?><span>Копировать</span></button>
			<a class="btn sm icon" id="viewDownload" href="#" aria-label="Скачать" title="Скачать"><?= icon('download') ?></a>
			<button type="button" class="btn xs" data-act="close" aria-label="Закрыть"><?= icon('x') ?></button>
		</div>
		<div class="vbody">
			<nav class="toc" id="viewToc" aria-label="Разделы"></nav>
			<div class="ublocks" id="viewBody" tabindex="0"></div>
		</div>
	</div>
</div>

<div class="dlg-scrim" id="confirmDialog" hidden style="z-index:600">
	<div class="dlg" role="alertdialog" aria-label="Подтверждение">
		<p id="confirmText"></p>
		<div class="row" style="justify-content:flex-end"><button type="button" class="btn" id="confirmNo">Отмена</button><button type="button" class="btn primary" id="confirmYes">OK</button></div>
	</div>
</div>
