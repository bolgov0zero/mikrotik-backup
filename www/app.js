// Поведение интерфейса: окна, формы, прокрутка списков, сравнение конфигураций, настройки.
(() => {
	'use strict';

	const $ = (selector, root = document) => root.querySelector(selector);
	const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];
	const make = (tag, className, text) => {
		const node = document.createElement(tag);
		if (className) node.className = className;
		if (text !== undefined) node.textContent = text;
		return node;
	};

	// ─── Отправка форм и ожидание ─────────────────────────────────────────────
	function busy(text) {
		$('#busyText').textContent = text || 'Выполняется…';
		$('#busy').hidden = false;
	}
	window.addEventListener('pageshow', () => { $('#busy').hidden = true; });

	// POST с перезагрузкой страницы, как у обычной формы
	function post(fields, busyText) {
		const form = make('form');
		form.method = 'POST';
		form.hidden = true;
		Object.entries({ csrf_token: APP.csrf, ...fields }).forEach(([name, value]) => {
			const input = make('input');
			input.type = 'hidden';
			input.name = name;
			input.value = value;
			form.appendChild(input);
		});
		document.body.appendChild(form);
		if (busyText) busy(busyText);
		form.submit();
	}

	// Запрос без перезагрузки; ответ всегда разбирается как JSON
	async function request(action, data) {
		const body = data instanceof FormData ? data : new FormData();
		if (!(data instanceof FormData)) Object.entries(data || {}).forEach(([name, value]) => body.append(name, value));
		body.set('csrf_token', APP.csrf);
		const response = await fetch('?ajax=' + action, { method: 'POST', body });
		if (!response.ok) throw new Error(await response.text() || 'HTTP ' + response.status);
		return response.json();
	}

	let toastTimer;
	function toast(text) {
		const node = $('#toast');
		node.textContent = text;
		node.classList.add('on');
		clearTimeout(toastTimer);
		toastTimer = setTimeout(() => node.classList.remove('on'), 2600);
	}

	function showResult(node, ok, text) {
		node.textContent = text;
		node.classList.toggle('bad', !ok);
		node.hidden = false;
	}

	// ─── Окна ─────────────────────────────────────────────────────────────────
	const stack = [];
	function openDialog(id) {
		const dialog = document.getElementById(id);
		if (!dialog) return;
		$$('[data-result]', dialog).forEach((node) => { node.hidden = true; });
		dialog.hidden = false;
		if (!stack.includes(dialog)) stack.push(dialog);
		const first = $('input:not([type=hidden]), textarea', dialog);
		if (first && id !== 'viewDialog') first.focus();
	}
	const closeHooks = {};
	function closeDialog(dialog) {
		dialog.hidden = true;
		const index = stack.indexOf(dialog);
		if (index >= 0) stack.splice(index, 1);
		const form = $('form', dialog);
		// «Отмена» возвращает поля к сохранённым значениям
		if (form) form.reset();
		if (closeHooks[dialog.id]) closeHooks[dialog.id]();
	}

	let confirmAction = null;
	function ask(text, action) {
		confirmAction = action;
		$('#confirmText').textContent = text;
		openDialog('confirmDialog');
		$('#confirmYes').focus();
	}
	$('#confirmNo').addEventListener('click', () => closeDialog($('#confirmDialog')));
	$('#confirmYes').addEventListener('click', () => {
		const action = confirmAction;
		closeDialog($('#confirmDialog'));
		if (action) action();
	});

	document.addEventListener('keydown', (event) => {
		if (event.key !== 'Escape') return;
		if (stack.length) closeDialog(stack[stack.length - 1]);
		else toggleMenu(false);
	});

	// ─── Меню пользователя и тема ─────────────────────────────────────────────
	const menu = $('#userMenu');
	const menuButton = $('[data-act="menu"]');
	function toggleMenu(open) {
		if (!menu) return;
		menu.hidden = !open;
		menuButton.setAttribute('aria-expanded', String(open));
	}
	function setTheme(theme) {
		document.body.dataset.theme = theme;
		document.cookie = 'theme=' + theme + ';path=/;max-age=31536000;SameSite=Lax';
		$$('[data-act="theme"]').forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.theme === theme)));
	}

	// ─── Общие нажатия ────────────────────────────────────────────────────────
	const actions = {
		menu: () => toggleMenu(menu.hidden),
		theme: (button) => setTheme(button.dataset.theme),
		close: (button) => closeDialog(button.closest('.dlg-scrim')),
		open: (button) => { toggleMenu(false); openDialog(button.dataset.dialog); },
		'add-device': () => openDevice(),
		'edit-device': (button) => editDevice(button.dataset.id),
		'delete-device': () => {
			const form = $('#deviceForm');
			ask('Удалить устройство "' + form.dataset.deviceName + '"? Все связанные бэкапы также будут удалены.',
				() => post({ action: 'delete_device', device_id: form.elements.device_id.value }));
		},
		test: (button) => ask('Тестировать подключение к устройству?',
			() => post({ action: 'test_connection', device_id: button.dataset.id }, 'Проверяем подключение…')),
		update: (button) => openUpdate(button.dataset.id, button.dataset.name),
		backup: (button) => openBackup(button.dataset.id, button.dataset.name),
		'mass-backup': () => ask('Запустить массовое резервное копирование для всех устройств? Будут созданы полные бэкапы и экспорты конфигурации.',
			() => post({ action: 'mass_backup' }, 'Массовый бэкап: это может занять несколько минут…')),
		view: (button) => openView(button.dataset.id, button.dataset.name),
		'delete-run': (button) => ask('Удалить бэкап устройства ' + button.dataset.label + '? Файлов: ' + button.dataset.ids.split(',').length + '.',
			() => post({ action: 'delete_run', backup_ids: button.dataset.ids })),
		'delete-user': (button) => ask('Удалить пользователя "' + button.dataset.name + '"?',
			() => post({ action: 'delete_user', username: button.dataset.name })),
		'test-telegram': (button) => testChannel(button, 'test_telegram'),
		'test-email': (button) => testChannel(button, 'test_email'),
	};
	document.addEventListener('click', (event) => {
		if (menu && !menu.hidden && !event.target.closest('.mk-userbox')) toggleMenu(false);
		const button = event.target.closest('[data-act]');
		if (button && actions[button.dataset.act]) actions[button.dataset.act](button);
	});

	$$('form[data-busy]').forEach((form) => form.addEventListener('submit', () => busy(form.dataset.busy)));
	$$('form[data-autosubmit]').forEach((form) => form.addEventListener('change', () => form.submit()));
	setTimeout(() => $$('.auto-hide').forEach((node) => node.remove()), 6000);

	// ─── Подгрузка списков при прокрутке ──────────────────────────────────────
	$$('[data-source]').forEach((box) => {
		const list = $('[data-list]', box);
		let loading = false;
		box.addEventListener('scroll', async () => {
			if (loading || box.dataset.more !== '1' || box.scrollHeight - box.scrollTop - box.clientHeight > 300) return;
			loading = true;
			try {
				const days = $$('tr.mk-day', list);
				const lastDay = days.length ? '&last_day=' + days[days.length - 1].dataset.day : '';
				const response = await fetch('?' + box.dataset.source + '&offset=' + box.dataset.offset + lastDay);
				const data = await response.json();
				list.insertAdjacentHTML('beforeend', data.html);
				box.dataset.offset = Number(box.dataset.offset) + data.count;
				box.dataset.more = data.more ? '1' : '0';
			} catch (error) {
				toast('Не удалось загрузить продолжение списка');
			}
			loading = false;
		});
	});

	// ─── Устройства ───────────────────────────────────────────────────────────
	const search = $('#deviceSearch');
	if (search) {
		search.addEventListener('input', () => {
			const query = search.value.trim().toLowerCase();
			let visible = 0;
			$$('[data-search]').forEach((row) => {
				row.hidden = !row.dataset.search.includes(query);
				if (!row.hidden) visible++;
			});
			$('#noDevices').hidden = visible > 0;
		});
	}

	function openDevice(device) {
		const form = $('#deviceForm');
		form.reset();
		form.elements.action.value = device ? 'edit_device' : 'add_device';
		form.elements.device_id.value = device ? device.id : '';
		form.dataset.deviceName = device ? device.name : '';
		if (device) {
			['name', 'ip', 'port', 'username'].forEach((key) => { form.elements[key].value = device[key]; });
		}
		form.elements.password.required = !device;
		form.elements.password.placeholder = device ? 'Не менять' : 'Введите пароль';
		form.elements.password.type = 'password';
		$('#deviceEye').setAttribute('aria-pressed', 'false');
		$('#deviceTitle').textContent = device ? 'Редактировать устройство' : 'Новое устройство';
		$('#deviceSubmit').textContent = device ? 'Сохранить' : 'Добавить';
		$('#deviceDelete').hidden = !device;
		$('#passwordHint').hidden = !device;
		$('#deviceResult').hidden = true;
		// openDialog не сбрасывает значения, поля уже заполнены
		openDialog('deviceDialog');
	}

	async function editDevice(id) {
		try {
			const response = await fetch('?ajax=get_device&id=' + encodeURIComponent(id));
			const data = await response.json();
			if (!data.success) throw new Error(data.error);
			openDevice(data.device);
		} catch (error) {
			toast('Не удалось загрузить устройство: ' + error.message);
		}
	}

	if ($('#deviceForm')) {
		$('#deviceEye').addEventListener('click', (event) => {
			const input = $('#deviceForm').elements.password;
			const show = input.type === 'password';
			input.type = show ? 'text' : 'password';
			event.currentTarget.setAttribute('aria-pressed', String(show));
		});
		$('#deviceTest').addEventListener('click', async (event) => {
			const button = event.currentTarget;
			const form = $('#deviceForm');
			const result = $('#deviceResult');
			button.disabled = true;
			showResult(result, true, 'Подключаемся…');
			try {
				const data = await request('test_device', new FormData(form));
				showResult(result, data.success, data.message);
			} catch (error) {
				showResult(result, false, error.message);
			}
			button.disabled = false;
		});
	}

	function openBackup(id, name) {
		const form = $('#backupForm');
		form.elements.device_id.value = id;
		$('#backupTitle').textContent = 'Бэкап: ' + name;
		selectBackupType('full');
		openDialog('backupDialog');
	}
	function selectBackupType(type) {
		$('#backupForm').elements.backup_type.value = type;
		$$('#backupForm [data-type]').forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.type === type)));
	}
	$$('#backupForm [data-type]').forEach((button) => button.addEventListener('click', () => selectBackupType(button.dataset.type)));

	// ─── Обновление RouterOS / RouterBoard ────────────────────────────────────
	const update = { id: null, session: 0, changed: false, can: {} };
	const updateButtons = ['updCheck', 'updDownload', 'updFirmware', 'updReboot'];

	function updateLog(text, mark = '•') {
		const log = $('#updLog');
		log.textContent += '[' + new Date().toLocaleTimeString('ru-RU') + '] ' + mark + ' ' + text + '\n';
		log.scrollTop = log.scrollHeight;
	}
	function updateLock(locked) {
		updateButtons.forEach((id) => {
			const allowed = id === 'updDownload' ? update.can.ros : id === 'updFirmware' ? update.can.firmware : true;
			$('#' + id).disabled = locked || !allowed;
		});
	}
	function updateApply(data) {
		['ros_version', 'board', 'current_fw', 'upgrade_fw', 'channel', 'latest_version', 'update_status'].forEach((key) => {
			if (!data[key]) return;
			$('[data-value="' + key + '"]').textContent = data[key];
			$('[data-row="' + key + '"]').hidden = key === 'upgrade_fw' && !data.fw_upgrade_available;
		});
		if (data.installed_version) $('[data-value="ros_version"]').textContent = data.installed_version;
		if (data.ros_update_available) update.can.ros = true;
		if (data.fw_upgrade_available) update.can.firmware = true;
	}

	async function updateRun(action, startText, onSuccess) {
		const session = update.session;
		updateLog(startText);
		updateLock(true);
		let data;
		try {
			data = await request('update_action', { device_id: update.id, action_type: action });
		} catch (error) {
			data = { success: false, error: error.message };
		}
		if (session !== update.session) return; // окно уже закрыли или открыли другое устройство
		updateLock(false);
		if (!data.success) {
			updateLog('Ошибка: ' + (data.error || 'неизвестная'), '✗');
			return;
		}
		onSuccess(data);
	}

	function openUpdate(id, name) {
		update.id = id;
		update.session++;
		update.can = {};
		$('#updateTitle').textContent = 'Обновление устройства «' + name + '»';
		$('#updLog').textContent = '';
		$$('#updateDialog [data-value]').forEach((node) => { node.textContent = '—'; });
		['upgrade_fw', 'latest_version', 'update_status'].forEach((key) => { $('[data-row="' + key + '"]').hidden = true; });
		openDialog('updateDialog');
		updateRun('status', 'Получение информации об устройстве…', (data) => {
			updateApply(data);
			update.changed = true;
			updateLock(false);
			updateLog('Информация получена', '✓');
			if (data.fw_upgrade_available) updateLog('Доступен апгрейд firmware: ' + data.current_fw + ' → ' + data.upgrade_fw);
		});
	}
	closeHooks.updateDialog = () => {
		update.session++;
		// в списке могла появиться или исчезнуть метка обновления
		if (update.changed) location.reload();
	};

	if ($('#updCheck')) {
		$('#updCheck').addEventListener('click', () => updateRun('check', 'Проверка обновлений (до 10 секунд)…', (data) => {
			updateApply(data);
			update.changed = true;
			updateLock(false);
			updateLog(data.ros_update_available ? 'Доступна новая версия: ' + data.latest_version : 'Установлена актуальная версия', '✓');
		}));
		$('#updDownload').addEventListener('click', () => ask('Скачать обновление RouterOS? Устройство скачает пакет, но перезагрузится только после нажатия «Перезагрузить».',
			() => updateRun('update', 'Скачивание обновления (до минуты)…', (data) => {
				if (data.status) updateApply({ update_status: data.status });
				updateLog(data.message || 'Обновление скачано', '✓');
			})));
		$('#updFirmware').addEventListener('click', () => ask('Запланировать апгрейд firmware RouterBoard? Апгрейд применится при следующей перезагрузке.',
			() => updateRun('upgrade_fw', 'Планирование апгрейда firmware…', (data) => updateLog(data.message || 'Апгрейд запланирован', '✓'))));
		$('#updReboot').addEventListener('click', () => ask('Перезагрузить устройство? Оно будет недоступно 1–3 минуты.',
			() => updateRun('reboot', 'Отправка команды перезагрузки…', (data) => {
				updateLog(data.message || 'Команда отправлена', '✓');
				updateLock(true);
			})));
	}

	// ─── Просмотр конфигурации ────────────────────────────────────────────────
	const view = { text: '', hits: [], current: 0, request: 0 };

	async function loadBackup(id) {
		const response = await fetch('view_backup.php?id=' + encodeURIComponent(id));
		if (!response.ok) throw new Error('HTTP ' + response.status);
		const data = await response.json();
		if (!data.success) throw new Error(data.error);
		return data;
	}

	async function openView(id, name) {
		const number = ++view.request;
		view.text = '';
		$('#viewName').textContent = name;
		$('#viewSize').textContent = 'Загрузка…';
		$('#viewSearch').value = '';
		$('#viewCopy span').textContent = 'Копировать';
		$('#viewCode').textContent = '';
		openDialog('viewDialog');
		try {
			const data = await loadBackup(id);
			if (number !== view.request) return;
			view.text = data.content;
			const size = data.size < 1024 ? data.size + ' Б' : (data.size / 1024).toFixed(1) + ' КБ';
			$('#viewSize').textContent = size;
			const fragment = document.createDocumentFragment();
			data.content.replace(/\r/g, '').split('\n').forEach((line, index) => {
				const row = make('div', 'mk-ln');
				row.append(make('span', 'dim', index + 1), make('span', '', line));
				fragment.appendChild(row);
			});
			$('#viewCode').appendChild(fragment);
		} catch (error) {
			$('#viewSize').textContent = 'Ошибка: ' + error.message;
		}
		findInView();
	}

	function findInView() {
		const query = $('#viewSearch').value.trim().toLowerCase();
		const rows = $$('#viewCode .mk-ln');
		rows.forEach((row) => row.classList.remove('hit', 'cur'));
		view.hits = query ? rows.filter((row) => row.lastChild.textContent.toLowerCase().includes(query)) : [];
		view.hits.forEach((row) => row.classList.add('hit'));
		view.current = 0;
		stepInView(0);
	}
	function stepInView(step) {
		const total = view.hits.length;
		if (total) {
			view.hits[view.current].classList.remove('cur');
			view.current = (view.current + step + total) % total;
			view.hits[view.current].classList.add('cur');
			view.hits[view.current].scrollIntoView({ block: 'nearest' });
		}
		$('#viewCounter').textContent = total ? (view.current + 1) + '/' + total : '0/0';
	}

	// По HTTP вне localhost буфер обмена браузера недоступен, поэтому есть запасной способ
	async function copyText(text) {
		if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
		const area = make('textarea');
		area.value = text;
		$('#viewDialog').appendChild(area);
		area.select();
		const done = document.execCommand('copy');
		area.remove();
		if (!done) throw new Error('копирование недоступно');
	}

	if ($('#viewSearch')) {
		$('#viewSearch').addEventListener('input', findInView);
		$('#viewSearch').addEventListener('keydown', (event) => {
			if (event.key === 'Enter') stepInView(event.shiftKey ? -1 : 1);
		});
		$('#viewPrev').addEventListener('click', () => stepInView(-1));
		$('#viewNext').addEventListener('click', () => stepInView(1));
		$('#viewCopy').addEventListener('click', async () => {
			try {
				await copyText(view.text);
				$('#viewCopy span').textContent = 'Скопировано';
			} catch (error) {
				toast('Не удалось скопировать: ' + error.message);
			}
		});
	}

	// ─── Настройки ────────────────────────────────────────────────────────────
	const schedule = $('#scheduleTime');
	if (schedule) {
		schedule.addEventListener('input', () => { $('#scheduleSave').hidden = schedule.value === schedule.defaultValue; });
	}

	const channelTexts = {
		template: ['Своё сообщение для отправки через n8n в Telegram', 'Письма уходят в стандартном оформлении'],
	};
	$$('[data-channel]').forEach((row) => {
		const input = $('[data-toggle]', row);
		input.addEventListener('change', async () => {
			const channel = row.dataset.channel;
			const enabled = input.checked;
			input.disabled = true;
			try {
				const data = await request('toggle_channel', { channel, enabled: enabled ? '1' : '0' });
				if (!data.success) throw new Error('не сохранено');
			} catch (error) {
				input.checked = !enabled;
				input.disabled = false;
				toast('Не удалось переключить: ' + error.message);
				return;
			}
			input.disabled = false;
			const ready = row.dataset.ready === '1';
			const status = $('[data-status]', row);
			status.textContent = !enabled ? 'Выключено' : ready ? 'Включено' : 'Не настроено';
			status.className = 'badge ' + (!enabled ? 'b-mute' : ready ? 'b-ok' : 'b-warn');
			$('.mk-tile', row).classList.toggle('off', !enabled);
			if (channelTexts[channel]) $('.mk-sub', row).textContent = channelTexts[channel][enabled ? 0 : 1];
			const count = ['telegram', 'email'].filter((key) => $('[data-channel="' + key + '"] [data-toggle]').checked).length;
			$('#channelSummary').textContent = 'Включено каналов: ' + count + ' из 2';
			// ненастроенный канал сразу предлагаем настроить
			if (enabled && !ready) openDialog(row.dataset.dialog);
		});
	});

	async function testChannel(button, action) {
		const form = button.closest('form');
		const result = $('[data-result]', form);
		const data = new FormData(form);
		button.disabled = true;
		showResult(result, true, 'Проверяем…');
		try {
			const answer = await request(action, data);
			showResult(result, answer.success, answer.message);
		} catch (error) {
			showResult(result, false, error.message);
		}
		button.disabled = false;
	}

	// Предпросмотр повторяет подстановку из applyCustomTemplate на сервере
	const preview = $('#tplPreview');
	if (preview) {
		const body = $('#tplBody');
		const errorBlock = $('#tplError');
		const failed = JSON.parse(preview.dataset.failed);
		const devices = Number(preview.dataset.devices);
		let cursor = null;

		const fill = (text, values) => Object.entries(values).reduce((result, [key, value]) => result.split('{{' + key + '}}').join(value), text);

		const render = () => {
			const now = new Date();
			const errors = failed.length
				? fill(errorBlock.value.replace(/(<(?:blockquote|i|b)>)(?:\r?\n)+|(?:\r?\n)+(?=<\/(?:blockquote|i|b)>)/gi, '$1'), { failed_devices: failed.join('\n') })
				: '';
			const message = fill(body.value, {
				success_count: (devices - failed.length) * 2,
				error_count: failed.length * 2,
				device_count: devices,
				date: now.toLocaleDateString('ru-RU'),
				time: now.toLocaleTimeString('ru-RU'),
				error_block: errors,
			});

			preview.textContent = '';
			let block = preview.appendChild(make('div'));
			let bold = false;
			let italic = false;
			message.replace(/\r/g, '').split(/(<\/?(?:b|i|blockquote)>)/i).forEach((piece) => {
				const tag = piece.toLowerCase();
				if (tag === '<b>' || tag === '</b>') { bold = tag === '<b>'; return; }
				if (tag === '<i>' || tag === '</i>') { italic = tag === '<i>'; return; }
				if (tag === '<blockquote>' || tag === '</blockquote>') {
					const last = block.lastChild;
					if (last) last.textContent = last.textContent.replace(/\n$/, '');
					block = preview.appendChild(make('div', tag === '<blockquote>' ? 'mk-quote' : ''));
					return;
				}
				const text = !block.lastChild && preview.childElementCount > 1 ? piece.replace(/^\n/, '') : piece;
				if (text) block.appendChild(make('span', (bold ? 'mk-b ' : '') + (italic ? 'mk-i' : ''), text));
			});
		};

		[body, errorBlock].forEach((area) => {
			area.addEventListener('input', render);
			area.addEventListener('blur', () => { cursor = { area, position: area.selectionStart }; });
		});
		$$('[data-insert]').forEach((button) => button.addEventListener('click', () => {
			const variable = button.dataset.insert;
			const only = variable === '{{failed_devices}}' ? errorBlock : variable === '{{error_block}}' ? body : null;
			const area = only || (cursor ? cursor.area : body);
			const position = cursor && cursor.area === area ? cursor.position : area.value.length;
			const added = variable[0] === '<' ? variable + '</' + variable.slice(1) : variable;
			area.value = area.value.slice(0, position) + added + area.value.slice(position);
			cursor = { area, position: position + added.length };
			render();
		}));
		closeHooks.templateDialog = () => { cursor = null; render(); };
		render();
	}

	// ─── Сравнение конфигураций ───────────────────────────────────────────────

	// Строки экспорта: переносы «\» склеиваются, строка с датой выгрузки отбрасывается
	function configLines(text) {
		const lines = [];
		let pending = null;
		text.replace(/\r/g, '').split('\n').forEach((line) => {
			const joined = pending === null ? line : pending + line.replace(/^\s+/, '');
			if (joined.endsWith('\\')) {
				pending = joined.slice(0, -1);
			} else {
				lines.push(joined);
				pending = null;
			}
		});
		if (pending !== null) lines.push(pending);
		while (lines.length && lines[lines.length - 1] === '') lines.pop();
		return lines.filter((line, index) => !(index === 0 && /^# .*by RouterOS/.test(line)));
	}

	// Построчное сравнение: общие начало и конец отрезаются, середина — по наибольшей общей подпоследовательности
	function diffLines(a, b) {
		let start = 0;
		while (start < a.length && start < b.length && a[start] === b[start]) start++;
		let end = 0;
		while (end < a.length - start && end < b.length - start && a[a.length - 1 - end] === b[b.length - 1 - end]) end++;

		const left = a.slice(start, a.length - end);
		const right = b.slice(start, b.length - end);
		const m = left.length;
		const n = right.length;
		const ops = [];
		const same = (i, j) => ops.push({ t: ' ', a: i + 1, b: j + 1, text: a[i] });
		const removed = (i) => ops.push({ t: '-', a: start + i + 1, b: '', text: left[i] });
		const added = (j) => ops.push({ t: '+', a: '', b: start + j + 1, text: right[j] });
		for (let i = 0; i < start; i++) same(i, i);

		if (m * n <= 25e6) {
			const width = n + 1;
			const table = new Uint32Array((m + 1) * width);
			for (let i = m - 1; i >= 0; i--) {
				for (let j = n - 1; j >= 0; j--) {
					table[i * width + j] = left[i] === right[j]
						? table[(i + 1) * width + j + 1] + 1
						: Math.max(table[(i + 1) * width + j], table[i * width + j + 1]);
				}
			}
			let i = 0;
			let j = 0;
			while (i < m || j < n) {
				if (i < m && j < n && left[i] === right[j]) { same(start + i, start + j); i++; j++; }
				else if (i < m && (j >= n || table[(i + 1) * width + j] >= table[i * width + j + 1])) removed(i++);
				else added(j++);
			}
		} else {
			// слишком разные и большие файлы: показываем замену целиком
			left.forEach((line, i) => removed(i));
			right.forEach((line, j) => added(j));
		}
		for (let k = end; k > 0; k--) same(a.length - k, b.length - k);

		markChanges(ops);
		return ops;
	}

	// Подсветка отличающейся части внутри пары «была строка — стала строка»
	function markChanges(ops) {
		ops.forEach((op) => { op.pre = op.text; op.mid = ''; op.post = ''; });
		for (let k = 0; k < ops.length;) {
			if (ops[k].t === ' ') { k++; continue; }
			let e = k;
			while (e < ops.length && ops[e].t !== ' ') e++;
			const block = ops.slice(k, e);
			const added = block.filter((op) => op.t === '+');
			block.filter((op) => op.t === '-').forEach((old, index) => {
				const fresh = added[index];
				if (!fresh) return;
				let head = 0;
				while (head < old.text.length && old.text[head] === fresh.text[head]) head++;
				let tail = 0;
				while (tail < Math.min(old.text.length, fresh.text.length) - head && old.text[old.text.length - 1 - tail] === fresh.text[fresh.text.length - 1 - tail]) tail++;
				if (head + tail < 8) return;
				[old, fresh].forEach((op) => {
					op.pre = op.text.slice(0, head);
					op.mid = op.text.slice(head, op.text.length - tail);
					op.post = op.text.slice(op.text.length - tail);
				});
			});
			k = e;
		}
	}

	// Изменения с тремя строками вокруг; остальное свёрнуто
	function chunks(ops, open) {
		const near = new Array(ops.length).fill(false);
		ops.forEach((op, i) => {
			if (op.t === ' ') return;
			for (let k = Math.max(0, i - 3); k < Math.min(ops.length, i + 4); k++) near[k] = true;
		});
		const result = [];
		let section = '';
		for (let i = 0; i < ops.length;) {
			let e = i;
			while (e < ops.length && near[e] === near[i]) e++;
			const part = ops.slice(i, e);
			if (near[i]) {
				const first = part.find((op) => op.a) || {};
				const second = part.find((op) => op.b) || {};
				const title = ops[i].text.startsWith('/') ? ops[i].text : section;
				result.push({ head: '@@ -' + (first.a || 0) + ',' + part.filter((op) => op.t !== '+').length + ' +' + (second.b || 0) + ',' + part.filter((op) => op.t !== '-').length + ' @@ ' + title, ops: part });
			} else if (open.has(i)) {
				result.push({ ops: part });
			} else {
				result.push({ gap: part.length, key: i });
			}
			part.forEach((op) => { if (op.text.startsWith('/')) section = op.text; });
			i = e;
		}
		return result;
	}

	const data = $('#cmpData');
	if (data) {
		const devices = JSON.parse(data.textContent);
		const state = { mode: 'unified', ops: [], open: new Set(), request: 0 };
		const device = $('#cmpDevice');
		const from = $('#cmpFrom');
		const to = $('#cmpTo');

		const versions = () => devices[device.value].versions;
		const version = (select) => versions().find((item) => String(item.id) === select.value);

		const fillVersions = () => {
			[from, to].forEach((select) => {
				select.textContent = '';
				versions().forEach((item) => {
					const option = make('option', '', item.time);
					option.value = item.id;
					select.appendChild(option);
				});
			});
			// по умолчанию — два последних экспорта
			to.selectedIndex = 0;
			from.selectedIndex = Math.min(1, versions().length - 1);
		};

		const message = (text) => {
			const node = $('#cmpMessage');
			$('h3', node).textContent = text;
			node.hidden = !text;
			$('#cmpStats').hidden = !!text;
			$('#cmpCard').hidden = !!text;
		};

		const content = (node, op) => {
			node.append(op.pre, make('mark', '', op.mid), op.post);
			return node;
		};
		const tone = (op) => (op.t === '+' ? ' df-add' : op.t === '-' ? ' df-del' : '');
		const sign = (op) => (op.t === ' ' ? '' : op.t);
		const unifiedRow = (op) => {
			const row = make('div', 'df-line' + tone(op));
			row.append(make('span', 'df-n', op.a), make('span', 'df-n', op.b), make('span', 'df-s', sign(op)), content(make('span', 'df-t'), op));
			return row;
		};
		const cell = (op, number) => {
			if (!op) return make('div', 'df-cell df-none');
			const node = make('div', 'df-cell' + tone(op));
			node.append(make('span', 'df-n', number), make('span', 'df-s', sign(op)), content(make('span', 'df-t'), op));
			return node;
		};
		const splitRows = (ops) => {
			const rows = [];
			for (let k = 0; k < ops.length;) {
				if (ops[k].t === ' ') {
					const row = make('div', 'df-split');
					row.append(cell(ops[k], ops[k].a), cell(ops[k], ops[k].b));
					rows.push(row);
					k++;
					continue;
				}
				let e = k;
				while (e < ops.length && ops[e].t !== ' ') e++;
				const left = ops.slice(k, e).filter((op) => op.t === '-');
				const right = ops.slice(k, e).filter((op) => op.t === '+');
				for (let q = 0; q < Math.max(left.length, right.length); q++) {
					const row = make('div', 'df-split');
					row.append(cell(left[q], left[q] && left[q].a), cell(right[q], right[q] && right[q].b));
					rows.push(row);
				}
				k = e;
			}
			return rows;
		};

		const render = () => {
			const body = $('#cmpBody');
			body.textContent = '';
			const fragment = document.createDocumentFragment();
			chunks(state.ops, state.open).forEach((chunk) => {
				if (chunk.gap) {
					const button = make('button', 'df-gap');
					button.type = 'button';
					button.innerHTML = APP.expandIcon;
					button.append('Показать неизменённые строки: ' + chunk.gap);
					button.addEventListener('click', () => { state.open.add(chunk.key); render(); });
					fragment.appendChild(button);
					return;
				}
				if (chunk.head) fragment.appendChild(make('div', 'df-hunk', chunk.head));
				const rows = state.mode === 'split' ? splitRows(chunk.ops) : chunk.ops.map(unifiedRow);
				rows.forEach((row) => fragment.appendChild(row));
			});
			body.appendChild(fragment);
		};

		const compare = async () => {
			const number = ++state.request;
			state.ops = [];
			state.open = new Set();
			if (versions().length < 2) return message('Нужно хотя бы два экспорта');
			if (from.value === to.value) return message('Выберите две разные даты');
			const older = version(from);
			const newer = version(to);
			let files;
			try {
				files = await Promise.all([loadBackup(older.id), loadBackup(newer.id)]);
			} catch (error) {
				if (number === state.request) message('Не удалось открыть файл: ' + error.message);
				return;
			}
			if (number !== state.request) return;
			// сервер отдаёт большие файлы не целиком, сравнивать их нельзя
			if (files.some((file) => file.size > 2 * 1024 * 1024)) return message('Файл слишком большой для сравнения');

			state.ops = diffLines(configLines(files[0].content), configLines(files[1].content));
			const adds = state.ops.filter((op) => op.t === '+').length;
			const dels = state.ops.filter((op) => op.t === '-').length;
			if (!adds && !dels) return message('Конфигурация не менялась');

			message('');
			$('#cmpSummary').textContent = 'Изменения в конфигурации ' + devices[device.value].name;
			$('#cmpAdds').textContent = '+' + adds;
			$('#cmpDels').textContent = '−' + dels;
			const green = Math.round(5 * adds / (adds + dels));
			$('#cmpSquares').replaceChildren(...[0, 1, 2, 3, 4].map((i) => make('i', i < green ? 'df-g' : 'df-r')));
			$('#cmpFromFile').textContent = older.file;
			$('#cmpToFile').textContent = newer.file;
			render();
		};

		device.addEventListener('change', () => { fillVersions(); compare(); });
		from.addEventListener('change', compare);
		to.addEventListener('change', compare);
		$('#cmpSwap').addEventListener('click', () => {
			[from.value, to.value] = [to.value, from.value];
			compare();
		});
		$$('[data-mode]').forEach((button) => button.addEventListener('click', () => {
			state.mode = button.dataset.mode;
			$$('[data-mode]').forEach((other) => other.setAttribute('aria-pressed', String(other === button)));
			render();
		}));
		fillVersions();
		compare();
	}

	if (APP.mustChange) openDialog('passwordDialog');
})();
