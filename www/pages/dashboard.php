<?php
$filterType = (string)($_GET['activity_type'] ?? 'all');
$filterDate = (string)($_GET['activity_date'] ?? '');
$filtered = $filterType !== 'all' || $filterDate !== '';
$chunk = fetchLogs($db, $filterType, $filterDate, 0);

$deviceList = fetchDevices($db);
$stale = array_values(array_filter($deviceList, fn($d) => !$d['recent']));
$backupTotal = (int)$db->querySingle('SELECT COUNT(*) FROM backups');

// Ошибки за последние 24 часа
$errors = [];
$recent = $db->query("SELECT * FROM activity_logs WHERE created_at > datetime('now', '-24 hours') ORDER BY created_at DESC");
while ($row = $recent->fetchArray(SQLITE3_ASSOC)) {
	if (isErrorEntry($row)) $errors[] = $row;
}

$backupTime = getSetting($db, 'backup_schedule_time', '02:00');

$types = $db->query('SELECT DISTINCT action_type FROM activity_logs ORDER BY action_type');
?>
<div class="tiles">
	<div class="tile">
		<div class="tile-h"><span>Устройств</span><?= icon('router', 15) ?></div>
		<div class="tile-v"><?= count($deviceList) ?></div>
		<div class="tile-s">бэкапов всего: <?= $backupTotal ?></div>
	</div>
	<div class="tile<?= $stale ? ' tone-crit' : '' ?>">
		<div class="tile-h"><span>Без свежего бэкапа</span><?= icon('backups', 15) ?></div>
		<div class="tile-v"><?= count($stale) ?></div>
		<div class="tile-s mk-clip" title="<?= e(implode(', ', array_column($stale, 'name'))) ?>"><?= $stale ? e(implode(', ', array_column($stale, 'name'))) : 'у всех свежие копии' ?></div>
	</div>
	<div class="tile<?= $errors ? ' tone-warn' : '' ?>">
		<div class="tile-h"><span>Ошибок за сутки</span><?= icon('warn', 15) ?></div>
		<div class="tile-v"><?= count($errors) ?></div>
		<div class="tile-s"><?= $errors ? 'последняя в ' . toLocalTime($errors[0]['created_at'])->format('H:i') : 'ошибок не было' ?></div>
	</div>
	<div class="tile">
		<div class="tile-h"><span>Следующий бэкап</span><?= icon('clock', 15) ?></div>
		<div class="tile-v"><?= e($backupTime) ?></div>
		<div class="tile-s"><?= $backupTime > date('H:i') ? 'сегодня' : 'завтра' ?></div>
	</div>
</div>

<section class="mk-card mk-fill-col">
	<form class="mk-card-h" method="GET" data-autosubmit>
		<input type="hidden" name="page" value="dashboard">
		<h3>Журнал событий</h3>
		<?php if ($filtered): ?><span class="badge b-info">Фильтр активен</span><?php endif; ?>
		<span class="grow"></span>
		<select class="mk-select" name="activity_type" aria-label="Тип события">
			<option value="all">Все события</option>
			<?php while ($type = $types->fetchArray(SQLITE3_ASSOC)): ?>
				<option value="<?= e($type['action_type']) ?>"<?= $filterType === $type['action_type'] ? ' selected' : '' ?>><?= e(activityLabel($type['action_type'])) ?></option>
			<?php endwhile; ?>
		</select>
		<input class="mk-select" type="date" name="activity_date" aria-label="Дата" value="<?= e($filterDate) ?>">
		<?php if ($filtered): ?><a class="btn sm" href="?page=dashboard">Сбросить</a><?php endif; ?>
	</form>

	<?php if ($chunk['rows']): ?>
		<div class="mk-inner"
			 data-more="<?= $chunk['more'] ? '1' : '0' ?>" data-offset="<?= count($chunk['rows']) ?>"
			 data-source="<?= e(http_build_query(['ajax' => 'logs', 'activity_type' => $filterType, 'activity_date' => $filterDate])) ?>">
			<table class="tbl mk-log">
				<thead><tr><th scope="col" style="width:9%">Время</th><th scope="col" style="width:55%">Событие</th><th scope="col" style="width:22%">Устройство</th><th scope="col" style="width:14%">Кто</th></tr></thead>
				<tbody data-list><?= renderLogRows($chunk['rows']) ?></tbody>
			</table>
		</div>
	<?php else: ?>
		<div class="empty"><h3>Событий не найдено</h3><?php if ($filtered): ?><p>Попробуйте изменить параметры фильтра</p><?php endif; ?></div>
	<?php endif; ?>
</section>
