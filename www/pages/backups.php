<?php
$filterDevice = (string)($_GET['device_id'] ?? 'all');
$filterType = (string)($_GET['type'] ?? 'all');
$filterDate = (string)($_GET['date'] ?? '');
$filtered = $filterDevice !== 'all' || $filterType !== 'all' || $filterDate !== '';

$runs = fetchRuns($db, $filterDevice, $filterType, $filterDate);
$fileCount = array_sum(array_map(fn($run) => count($run['parts']), $runs));
$slice = array_slice($runs, 0, RUN_PAGE_SIZE);
$deviceList = fetchDevices($db);
$typeUrl = fn($type) => '?' . http_build_query(['page' => 'backups', 'device_id' => $filterDevice, 'type' => $type, 'date' => $filterDate]);
?>
<div class="mk-bar">
	<?php if ($filtered): ?><span class="badge b-info">Фильтр активен</span><?php endif; ?>
	<span class="dim"><?= count($runs) ?> <?= plural(count($runs), 'бэкап', 'бэкапа', 'бэкапов') ?> · файлов: <?= $fileCount ?></span>
	<span class="grow"></span>
	<button type="button" class="btn primary" data-act="mass-backup"><?= icon('backups') ?>Массовый бэкап</button>
</div>

<form class="mk-card mk-filters" method="GET" data-autosubmit>
	<input type="hidden" name="page" value="backups">
	<input type="hidden" name="type" value="<?= e($filterType) ?>">
	<select class="mk-select" name="device_id" aria-label="Устройство" style="width:220px">
		<option value="all">Все устройства</option>
		<?php foreach ($deviceList as $device): ?>
			<option value="<?= (int)$device['id'] ?>"<?= $filterDevice === (string)$device['id'] ? ' selected' : '' ?>><?= e($device['name']) ?></option>
		<?php endforeach; ?>
	</select>
	<div class="seg">
		<?php foreach (['all' => 'Все', 'full' => 'Бинарные', 'config' => 'Экспорт'] as $type => $title): ?>
			<a class="mk-seg-link<?= $filterType === $type ? ' on' : '' ?>" href="<?= e($typeUrl($type)) ?>"><?= $title ?></a>
		<?php endforeach; ?>
	</div>
	<input class="mk-select" type="date" name="date" aria-label="Дата" value="<?= e($filterDate) ?>">
	<?php if ($filtered): ?><a class="btn sm" href="?page=backups">Сбросить</a><?php endif; ?>
</form>

<?php if (!$runs): ?>
	<div class="empty">
		<h3><?= $filtered ? 'Бэкапы не найдены' : 'Бэкапов пока нет' ?></h3>
		<p><?= $filtered ? 'Попробуйте изменить фильтры' : 'Создайте первый бэкап на странице «Устройства»' ?></p>
	</div>
<?php else: ?>
	<section class="mk-card mk-fill"
		data-more="<?= count($runs) > count($slice) ? '1' : '0' ?>" data-offset="<?= count($slice) ?>"
		data-source="<?= e(http_build_query(['ajax' => 'runs', 'device_id' => $filterDevice, 'type' => $filterType, 'date' => $filterDate])) ?>">
		<div data-list><?= renderRuns($slice) ?></div>
	</section>
<?php endif; ?>
