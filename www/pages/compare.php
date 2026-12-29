<?php
// Экспорты по устройствам: сравнивать можно только текстовые .rsc
$exports = [];
$result = $db->query("SELECT b.id, b.device_id, b.filename, b.type, b.created_at, d.name AS device_name
	FROM backups b JOIN devices d ON b.device_id = d.id
	WHERE b.type != 'full' ORDER BY d.name COLLATE NOCASE, b.created_at DESC, b.id DESC");
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
	if (!file_exists(backupPath($row))) continue;
	$exports[$row['device_id']]['name'] = $row['device_name'];
	$exports[$row['device_id']]['versions'][] = [
		'id' => (int)$row['id'],
		'time' => toLocalTime($row['created_at'])->format('d.m.Y H:i'),
		'file' => $row['filename'],
	];
}
?>
<?php if (!$exports): ?>
	<div class="empty"><h3>Экспортов пока нет</h3><p>Сравниваются экспорты конфигурации (.rsc). Создайте бэкап на странице «Устройства».</p></div>
<?php else: ?>
	<div class="mk-card mk-filters">
		<label class="mk-pick"><span>Устройство</span><select class="mk-select" id="cmpDevice" style="width:190px">
			<?php foreach ($exports as $id => $device): ?>
				<option value="<?= (int)$id ?>"><?= e($device['name']) ?></option>
			<?php endforeach; ?>
		</select></label>
		<label class="mk-pick"><span>Было</span><select class="mk-select" id="cmpFrom" style="width:170px"></select></label>
		<button type="button" class="btn icon mk-swap" id="cmpSwap" aria-label="Поменять местами" title="Поменять местами"><?= icon('swap', 15) ?></button>
		<label class="mk-pick"><span>Стало</span><select class="mk-select" id="cmpTo" style="width:170px"></select></label>
		<span class="grow"></span>
		<div class="seg">
			<button type="button" data-mode="unified" aria-pressed="true"><?= icon('unified') ?>Одна колонка</button>
			<button type="button" data-mode="split" aria-pressed="false"><?= icon('columns') ?>Две колонки</button>
		</div>
	</div>

	<div class="empty" id="cmpMessage" hidden><h3></h3><p>Сравниваются экспорты конфигурации (.rsc). Бинарные бэкапы сравнить нельзя.</p></div>

	<div class="mk-bar" id="cmpStats" hidden>
		<span id="cmpSummary"></span>
		<b class="df-plus" id="cmpAdds"></b><b class="df-minus" id="cmpDels"></b>
		<span class="df-squares" id="cmpSquares" aria-hidden="true"></span>
		<span class="grow"></span>
		<span class="dim mk-small">Строка с датой выгрузки не сравнивается</span>
	</div>

	<section class="mk-card mk-fill-col" id="cmpCard" hidden>
		<div class="df-h"><?= icon('file') ?><span class="mono" id="cmpFromFile"></span><span class="dim">→</span><span class="mono" id="cmpToFile"></span></div>
		<div class="df-body mk-inner" id="cmpBody"></div>
	</section>

	<script type="application/json" id="cmpData"><?= json_encode($exports, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php endif; ?>
