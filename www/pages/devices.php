<?php
$deviceList = fetchDevices($db);
$count = count($deviceList);
?>
<div class="mk-bar">
	<span class="badge b-info"><?= $count ?> <?= plural($count, 'устройство', 'устройства', 'устройств') ?></span>
	<span class="grow"></span>
	<?php if ($count): ?>
		<label class="field sf"><?= icon('search') ?><input type="search" id="deviceSearch" aria-label="Поиск по имени или IP" placeholder="Поиск по имени или IP" autocomplete="off"></label>
	<?php endif; ?>
	<button type="button" class="btn primary" data-act="add-device"><?= icon('plus') ?>Добавить устройство</button>
</div>

<?php if (!$count): ?>
	<div class="empty"><h3>Устройства не добавлены</h3><p>Добавьте первое устройство для начала работы</p></div>
<?php else: ?>
	<section class="mk-card mk-fill">
		<table class="tbl mk-devs">
			<thead><tr><th scope="col" style="width:22%">Устройство</th><th scope="col" style="width:14%">IP:порт</th><th scope="col" style="width:20%">RouterOS</th><th scope="col" style="width:16%">Последний бэкап</th><th scope="col" style="width:12%">Состояние</th><th scope="col" style="width:16%">Действия</th></tr></thead>
			<tbody>
			<?php foreach ($deviceList as $device):
				$fresh = $device['recent'];
				$status = $fresh ? 'Бэкап ОК' : ($device['last_backup'] ? 'Устарел' : 'Нет бэкапа');
				$id = (int)$device['id'];
				$data = ' data-id="' . $id . '" data-name="' . e($device['name']) . '"';
			?>
				<tr data-search="<?= e(mb_strtolower($device['name'] . ' ' . $device['ip'])) ?>">
					<td><div class="c-head"><span class="dot <?= $fresh ? 'ok' : 'warn' ?>"></span><span><b><?= e($device['name']) ?></b><div class="dim mk-small"><?= e($device['model'] ?: '—') ?></div></span></div></td>
					<td><div class="mono"><?= e($device['ip']) ?>:<?= (int)$device['port'] ?></div><div class="dim mk-small"><?= e($device['username']) ?></div></td>
					<td><div class="mk-ros">
						<span class="mono"><?= e($device['current_version'] ?: '—') ?></span>
						<?php if ($device['new_version']): ?>
							<button type="button" class="badge b-info mk-upd" data-act="update"<?= $data ?> title="Есть обновление, найдено <?= $device['update_checked_at'] ? e(toLocalTime($device['update_checked_at'])->format('d.m.Y H:i')) : '' ?>"><?= icon('up', 12) ?><?= e($device['new_version']) ?></button>
						<?php endif; ?>
					</div></td>
					<td><span class="mono <?= $device['last_backup'] ? 'mk-good' : 'mk-none' ?>"><?= $device['last_backup'] ? formatDbDateTime($device['last_backup']) : 'нет данных' ?></span></td>
					<td><span class="badge <?= $fresh ? 'b-ok' : 'b-warn' ?>"><?= $status ?></span></td>
					<td><div class="mk-btns">
						<button type="button" class="btn sm icon" data-act="test"<?= $data ?> aria-label="Проверить подключение" title="Проверить подключение"><?= icon('plug') ?></button>
						<button type="button" class="btn sm icon" data-act="update"<?= $data ?> aria-label="Обновление RouterOS / RouterBoard" title="Обновление RouterOS / RouterBoard"><?= icon('up') ?></button>
						<button type="button" class="btn sm icon" data-act="backup"<?= $data ?> aria-label="Создать бэкап" title="Создать бэкап"><?= icon('backups') ?></button>
						<button type="button" class="btn sm icon" data-act="edit-device"<?= $data ?> aria-label="Редактировать" title="Редактировать"><?= icon('edit') ?></button>
					</div></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<div class="empty" id="noDevices" hidden><h3>Ничего не найдено</h3><p>Измените запрос поиска</p></div>
	</section>
<?php endif; ?>
