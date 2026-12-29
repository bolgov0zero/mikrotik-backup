// Просмотрщик конфигурации: оглавление разделов слева, справа — таблицы или текст экспорта RouterOS.
window.createConfigViewer = ({ load, copy, openDialog, toast }) => {
	const $ = (selector) => document.querySelector(selector);
	const dialog = $('#viewDialog');
	if (!dialog) return null;

	const make = (tag, className, text) => {
		const node = document.createElement(tag);
		if (className) node.className = className;
		if (text !== undefined) node.textContent = text;
		return node;
	};
	const store = {
		get(key, fallback) { try { return localStorage.getItem(key) ?? fallback; } catch (error) { return fallback; } },
		set(key, value) { try { localStorage.setItem(key, value); } catch (error) { /* хранилище недоступно: настройка не запомнится */ } },
	};

	// ─── Словари ──────────────────────────────────────────────────────────────
	const TITLES = {
		'/interface bridge': 'Мосты', '/interface bridge port': 'Порты моста', '/interface bridge vlan': 'VLAN моста',
		'/interface ethernet': 'Порты', '/interface ethernet switch': 'Коммутатор', '/interface vlan': 'VLAN', '/interface bonding': 'Bonding',
		'/interface list': 'Списки интерфейсов', '/interface list member': 'Состав списков', '/interface wireguard': 'WireGuard',
		'/interface wireguard peers': 'Пиры WireGuard', '/interface ipip': 'Туннели IPIP', '/interface gre': 'Туннели GRE', '/interface eoip': 'Туннели EoIP',
		'/interface wifi': 'Wi-Fi', '/interface wireless': 'Wi-Fi', '/interface pppoe-client': 'PPPoE-клиент',
		'/ip pool': 'Пулы адресов', '/ip dhcp-server': 'DHCP-сервер', '/ip dhcp-server network': 'Сети DHCP', '/ip dhcp-server lease': 'Аренды DHCP',
		'/ip dhcp-client': 'DHCP-клиент', '/ip address': 'IP-адреса', '/ip dns': 'DNS', '/ip dns static': 'Записи DNS', '/ip route': 'Маршруты',
		'/ip service': 'Службы', '/ip neighbor discovery-settings': 'Обнаружение соседей', '/ip ipsec peer': 'IPsec: пиры', '/ip ipsec identity': 'IPsec: ключи',
		'/ip ipsec policy': 'IPsec: политики', '/ip ipsec proposal': 'IPsec: алгоритмы', '/ip ipsec profile': 'IPsec: профили',
		'/ip firewall address-list': 'Списки адресов', '/ip firewall filter': 'Фильтр', '/ip firewall nat': 'NAT', '/ip firewall mangle': 'Mangle',
		'/ip firewall raw': 'Raw', '/ip firewall service-port': 'Порты служб',
		'/ppp secret': 'Учётные записи PPP', '/ppp profile': 'Профили PPP', '/routing table': 'Таблицы маршрутизации', '/routing rule': 'Правила маршрутизации',
		'/snmp': 'SNMP', '/system clock': 'Часы', '/system identity': 'Имя устройства', '/system logging': 'Журналирование', '/system note': 'Заметка',
		'/system ntp client': 'NTP-клиент', '/system ntp client servers': 'NTP-серверы', '/system scheduler': 'Планировщик', '/system script': 'Скрипты',
		'/user': 'Пользователи', '/user group': 'Группы пользователей', '/tool netwatch': 'Netwatch',
	};
	const GROUPS = [
		['Интерфейсы', (name) => name.startsWith('/interface')],
		['IP', (name) => /^\/ip(v6)? (?!firewall)/.test(name)],
		['Firewall', (name) => /^\/ip(v6)? firewall/.test(name)],
		['Маршруты и PPP', (name) => name.startsWith('/routing') || name.startsWith('/ppp')],
		['Система и прочее', () => true],
	];
	const COLUMNS = {
		target: 'Объект', name: 'Имя', comment: 'Комментарий', chain: 'Цепочка', action: 'Действие', address: 'Адрес', network: 'Сеть',
		interface: 'Интерфейс', 'dst-address': 'Назначение', 'src-address': 'Источник', gateway: 'Шлюз', distance: 'Метрика', protocol: 'Протокол',
		'dst-port': 'Порт', 'src-port': 'Порт источника', 'to-addresses': 'На адрес', 'to-ports': 'На порт', 'vlan-id': 'VLAN ID', ranges: 'Диапазон',
		list: 'Список', bridge: 'Мост', disabled: 'Отключено', 'in-interface': 'Вход', 'out-interface': 'Выход', 'src-address-list': 'Список источника',
		'dst-address-list': 'Список назначения', 'connection-state': 'Состояние',
	};
	const ORDER = ['target', 'name', 'comment', 'chain', 'action', 'src-address', 'src-address-list', 'address', 'ranges', 'dst-address', 'gateway',
		'protocol', 'dst-port', 'to-addresses', 'to-ports', 'bridge', 'interface', 'in-interface', 'out-interface', 'vlan-id', 'list', 'network', 'distance'];
	const MAX_COLUMNS = 7;
	const TONES = { accept: 'b-ok', drop: 'b-crit', reject: 'b-crit', tarpit: 'b-crit', masquerade: 'b-info', 'dst-nat': 'b-info', 'src-nat': 'b-info' };

	// ─── Разбор экспорта ──────────────────────────────────────────────────────

	// Команды, разорванные знаком «\», склеиваются; отступ продолжения отбрасывается
	function logicalLines(lines) {
		const result = [];
		let open = false;
		lines.forEach((line, index) => {
			const last = result[result.length - 1];
			const text = open ? line.replace(/^\s+/, '') : line;
			if (open) {
				last.text += text;
				last.parts.push(index);
			} else {
				result.push({ text, number: index + 1, parts: [index] });
			}
			const current = result[result.length - 1];
			open = !current.text.startsWith('#') && /\\$/.test(current.text);
			if (open) current.text = current.text.slice(0, -1);
		});
		return result;
	}

	// \D0\9F и \" из экспорта превращаются обратно в буквы
	function unescapeValue(value) {
		let text = value.replace(/^"|"$/g, '');
		text = text.replace(/(?:\\[0-9A-F]{2})+/g, (sequence) => {
			const bytes = new Uint8Array(sequence.split('\\').slice(1).map((hex) => parseInt(hex, 16)));
			try {
				return new TextDecoder('utf-8', { fatal: true }).decode(bytes);
			} catch (error) {
				return new TextDecoder('windows-1251').decode(bytes);
			}
		});
		const special = { n: '\n', r: '', t: ' ', _: ' ' };
		return text.replace(/\\(.)/g, (match, symbol) => (symbol in special ? special[symbol] : symbol));
	}

	// «add name=x», «set [ find default-name=ether1 ] comment=y», «set www disabled=yes»
	function parseCommand(text) {
		const pieces = text.match(/\[(?:"(?:[^"\\]|\\.)*"|[^\]"])*\]|[\w.-]+=(?:"(?:[^"\\]|\\.)*"|\[[^\]]*\]|\S*)|"(?:[^"\\]|\\.)*"|\S+/g) || [];
		const command = pieces.shift();
		if (command !== 'add' && command !== 'set') return null;
		const values = new Map();
		pieces.forEach((piece) => {
			const pair = piece.match(/^([\w.-]+)=([\s\S]*)$/);
			if (pair) {
				values.set(pair[1], unescapeValue(pair[2]));
				return;
			}
			const target = piece.startsWith('[') ? piece.slice(1, -1).trim().replace(/^find\s+/, '').replace(/^(?:default-)?name=/, '') : piece;
			values.set('target', unescapeValue(target));
		});
		return values;
	}

	function parseExport(content) {
		const raw = content.replace(/\r/g, '').split('\n');
		while (raw.length && raw[raw.length - 1] === '') raw.pop();
		const lines = logicalLines(raw);
		const sections = new Map();
		let section = null;
		lines.forEach((line) => {
			if (line.text.startsWith('/')) {
				// «/ip address» или сразу с командой: «/ip address add ...»
				const inline = line.text.match(/^(\/.*?)\s+((?:add|set)\s.*)$/);
				const name = inline ? inline[1] : line.text.trim();
				if (!sections.has(name)) sections.set(name, { name, items: [] });
				section = sections.get(name);
				line.section = name;
				if (inline) section.items.push({ line, text: inline[2], values: parseCommand(inline[2]) });
				return;
			}
			if (!section || line.text.startsWith('#') || !line.text.trim()) return;
			section.items.push({ line, text: line.text, values: parseCommand(line.text) });
		});
		return { raw, lines, sections: [...sections.values()].filter((item) => item.items.length) };
	}

	// ─── Состояние и разметка ─────────────────────────────────────────────────
	const state = {
		mode: store.get('viewerMode', 'table'), wrap: store.get('viewerWrap', '1') === '1', join: store.get('viewerJoin', '0') === '1',
		content: '', data: null, query: '', hits: [], hit: 0, current: '', asText: new Set(), request: 0, jumped: -1,
	};
	const body = $('#viewBody');
	const toc = $('#viewToc');
	const search = $('#viewSearch');
	const title = (name) => TITLES[name] || name;

	// Добавляет текст в узел, выделяя найденное
	function appendText(node, text, className) {
		const span = (part, extra) => node.appendChild(make('span', [className, extra].filter(Boolean).join(' '), part));
		if (!state.query) { span(text); return; }
		const lower = text.toLowerCase();
		let from = 0;
		for (let at = lower.indexOf(state.query); at >= 0; at = lower.indexOf(state.query, from)) {
			if (at > from) span(text.slice(from, at));
			span(text.slice(at, at + state.query.length), 'tk-hit');
			from = at + state.query.length;
		}
		if (from < text.length) span(text.slice(from));
	}

	function codeLine(number, text) {
		const row = make('div', 'cv-ln' + (text.startsWith('/') ? ' sec' : ''));
		const code = make('span', 'cv-t');
		if (text.startsWith('#')) appendText(code, text, 'tk-com');
		else if (text.startsWith('/')) appendText(code, text, 'tk-sec');
		else {
			const pattern = /("(?:[^"\\]|\\.)*"?)|([\w.-]+=)|(\b\d{1,3}(?:\.\d{1,3}){3}(?:\/\d+)?\b)|(^(?:add|set)\b)|(\s+)|([^\s="]+)|([\s\S])/g;
			for (const match of text.matchAll(pattern)) {
				const [token, quoted, key, ip, command, , word] = match;
				const type = quoted ? 'tk-str' : key ? 'tk-key' : ip ? 'tk-ip' : command ? 'tk-cmd'
					: word === 'drop' || word === 'reject' ? 'tk-bad' : word === 'accept' ? 'tk-good' : '';
				appendText(code, token, type);
			}
		}
		row.append(make('span', 'cv-n', number), make('span', 'cv-m'), code);
		return row;
	}

	const matches = (item) => !state.query || item.line.text.toLowerCase().includes(state.query);

	function tableFor(section, items) {
		const parsed = items.filter((item) => item.values);
		const keys = new Set();
		parsed.forEach((item) => item.values.forEach((value, key) => keys.add(key)));
		const rank = (key) => (ORDER.includes(key) ? ORDER.indexOf(key) : ORDER.length);
		const columns = [...keys].filter((key) => key !== 'disabled').sort((a, b) => rank(a) - rank(b));
		const shown = columns.slice(0, MAX_COLUMNS);
		if (keys.has('disabled')) shown.push('disabled');
		const extra = columns.slice(MAX_COLUMNS);
		const needRest = extra.length > 0 || parsed.length < items.length;

		const table = make('table', 'tbl compact cfg');
		const head = table.createTHead().insertRow();
		[...shown.map((key) => COLUMNS[key] || key), ...(needRest ? ['Ещё'] : [])].forEach((text) => {
			const cell = make('th', '', text);
			cell.scope = 'col';
			head.appendChild(cell);
		});
		const rows = table.createTBody();
		items.forEach((item) => {
			const row = rows.insertRow();
			if (!item.values) {
				// строку необычного вида показываем как есть, чтобы ничего не потерять
				const cell = row.insertCell();
				cell.colSpan = shown.length + (needRest ? 1 : 0);
				appendText(cell, item.text, 'mono');
				return;
			}
			// в службах «отключено» — обычное состояние, а не выключенное правило
			if (item.values.get('disabled') === 'yes' && section.name !== '/ip service') row.className = 'off';
			shown.forEach((key) => {
				const cell = row.insertCell();
				const value = item.values.get(key);
				if (value === undefined) { cell.appendChild(make('span', 'dim', '—')); return; }
				const short = value.length > 90 ? value.slice(0, 90) + '…' : value;
				if (short !== value) cell.title = value.slice(0, 2000);
				if (key === 'action') appendText(cell, short, 'badge ' + (TONES[value] || 'b-mute'));
				else appendText(cell, short, key === 'comment' ? 'cm' : /^\d{1,3}(\.\d{1,3}){3}/.test(value) || key.endsWith('port') || key.endsWith('ports') ? 'mono' : '');
			});
			if (needRest) {
				const cell = row.insertCell();
				cell.className = 'rest';
				extra.filter((key) => item.values.has(key)).forEach((key) => {
					const chip = make('span', 'vchip');
					appendText(chip, key + '=', 'tk-key');
					const value = item.values.get(key);
					appendText(chip, value.length > 60 ? value.slice(0, 60) + '…' : value);
					chip.title = key + '=' + value.slice(0, 2000);
					cell.appendChild(chip);
				});
			}
		});
		return table;
	}

	function sectionBlock(section, items) {
		const block = make('section', 'ub');
		block.dataset.sec = section.name;
		const head = make('div', 'ub-h');
		const asText = state.asText.has(section.name);
		const peek = make('button', 'btn sm ghost', asText ? 'Таблицей' : 'Текстом');
		peek.type = 'button';
		peek.addEventListener('click', () => {
			if (asText) state.asText.delete(section.name);
			else state.asText.add(section.name);
			render(section.name);
		});
		head.append(make('b', '', title(section.name)), make('span', 'mono dim', section.name), make('span', 'badge b-mute', items.length), make('span', 'grow'), peek);
		block.appendChild(head);
		if (asText) {
			const code = make('div', 'cv-code wrap');
			items.forEach((item) => item.line.parts.forEach((index) => code.appendChild(codeLine(index + 1, state.data.raw[index]))));
			block.appendChild(code);
		} else {
			const scroll = make('div', 'tscroll');
			scroll.appendChild(tableFor(section, items));
			block.appendChild(scroll);
		}
		return block;
	}

	function renderTables() {
		const fragment = document.createDocumentFragment();
		state.data.sections.forEach((section) => {
			const items = section.items.filter(matches);
			if (items.length) fragment.appendChild(sectionBlock(section, items));
		});
		if (!fragment.childNodes.length) {
			const empty = make('div', 'empty');
			empty.appendChild(make('h3', '', state.query ? 'Ничего не найдено' : 'Разделов нет — откройте текстом'));
			fragment.appendChild(empty);
		}
		body.className = 'ublocks';
		body.replaceChildren(fragment);
		state.hits = [];
	}

	function renderText() {
		const source = state.join
			? state.data.lines
			: state.data.raw.map((text, index) => ({ text, number: index + 1 }));
		const fragment = document.createDocumentFragment();
		state.hits = [];
		const seen = new Set();
		source.forEach((line) => {
			const row = codeLine(line.number, line.text);
			const name = line.text.startsWith('/') ? line.text.replace(/\s+(?:add|set)\s.*$/, '').trim() : '';
			if (name && !seen.has(name)) {
				seen.add(name);
				row.dataset.sec = name;
			}
			if (state.query && line.text.toLowerCase().includes(state.query)) state.hits.push(row);
			fragment.appendChild(row);
		});
		body.className = 'cv-code' + (state.wrap ? ' wrap' : '');
		body.replaceChildren(fragment);
	}

	function renderToc() {
		const counts = new Map(state.data.sections.map((section) => [section.name, state.query ? section.items.filter(matches).length : section.items.length]));
		const left = state.data.sections.map((section) => section.name);
		const fragment = document.createDocumentFragment();
		GROUPS.forEach(([group, belongs]) => {
			const names = left.filter((name) => belongs(name));
			names.forEach((name) => left.splice(left.indexOf(name), 1));
			if (!names.length) return;
			fragment.appendChild(make('div', 'kick', group));
			names.forEach((name) => {
				const item = make('button', 'sn' + (state.query && !counts.get(name) ? ' none' : ''));
				item.type = 'button';
				item.title = name;
				item.dataset.toc = name;
				item.append(make('span', 'toc-t', title(name)), make('em', '', counts.get(name)));
				item.addEventListener('click', () => { setCurrent(name); scrollToSection(name); });
				fragment.appendChild(item);
			});
		});
		toc.replaceChildren(fragment);
		setCurrent(counts.has(state.current) ? state.current : state.data.sections[0]?.name || '');
	}

	function setCurrent(name) {
		state.current = name;
		toc.querySelectorAll('[data-toc]').forEach((item) => {
			const on = item.dataset.toc === name;
			item.setAttribute('aria-current', String(on));
			if (on) item.scrollIntoView({ block: 'nearest' });
		});
	}
	const offset = (node) => node.getBoundingClientRect().top - body.getBoundingClientRect().top + body.scrollTop;
	function scrollToSection(name) {
		const node = [...body.querySelectorAll('[data-sec]')].find((item) => item.dataset.sec === name);
		if (node) body.scrollTop = name === state.data.sections[0].name ? 0 : offset(node) - 2;
		// до конца списка разделы не доезжают до верха: выбранный не должен перескакивать
		state.jumped = body.scrollTop;
	}

	function counter() {
		let text = '';
		if (state.query && state.data) {
			text = state.mode === 'text'
				? (state.hits.length ? (state.hit + 1) + '/' + state.hits.length : '0/0')
				: String(state.data.sections.reduce((sum, section) => sum + section.items.filter(matches).length, 0));
		}
		$('#viewCounter').textContent = text;
	}
	function showHit(step) {
		if (state.mode !== 'text' || !state.hits.length) return;
		state.hits[state.hit]?.classList.remove('cur');
		state.hit = (state.hit + step + state.hits.length) % state.hits.length;
		const row = state.hits[state.hit];
		row.classList.add('cur');
		body.scrollTop = offset(row) - body.clientHeight / 2;
		counter();
	}

	function render(keep) {
		if (!state.data) return;
		const table = state.mode === 'table';
		dialog.querySelectorAll('[data-view]').forEach((item) => item.setAttribute('aria-pressed', String(item.dataset.view === state.mode)));
		dialog.querySelectorAll('[data-text-only]').forEach((item) => { item.hidden = table; });
		$('#viewWrap').setAttribute('aria-pressed', String(state.wrap));
		$('#viewJoin').setAttribute('aria-pressed', String(state.join));
		const position = body.scrollTop;
		if (table) renderTables();
		else renderText();
		renderToc();
		if (keep === true) body.scrollTop = position;
		else if (keep) { setCurrent(keep); scrollToSection(keep); }
		else body.scrollTop = 0;
		state.hit = 0;
		counter();
	}

	// ─── Открытие и управление ────────────────────────────────────────────────
	async function open(id, name) {
		const number = ++state.request;
		Object.assign(state, { content: '', data: null, query: '', hits: [], hit: 0, current: '', asText: new Set() });
		search.value = '';
		$('#viewName').textContent = name;
		$('#viewMeta').textContent = 'Загрузка…';
		$('#viewCopy span').textContent = 'Копировать';
		$('#viewDownload').href = 'download_backup.php?id=' + encodeURIComponent(id);
		toc.replaceChildren();
		body.replaceChildren();
		counter();
		openDialog('viewDialog');
		try {
			const file = await load(id);
			if (number !== state.request) return;
			state.content = file.content;
			state.data = parseExport(file.content);
			const header = state.data.raw[0]?.match(/^# (\S+ \S+) by RouterOS (\S+)/);
			const size = file.size < 1024 ? file.size + ' Б' : (file.size / 1024).toFixed(1).replace('.', ',') + ' КБ';
			// файлы больше 2 МБ сервер отдаёт не целиком
			const cut = file.size > 2 * 1024 * 1024 && 'показано только начало — скачайте файл целиком';
			$('#viewMeta').textContent = [size, cut || 'строк: ' + state.data.raw.length, header && 'RouterOS ' + header[2], header && header[1]].filter(Boolean).join(' · ');
			render();
		} catch (error) {
			if (number === state.request) $('#viewMeta').textContent = 'Ошибка: ' + error.message;
		}
	}

	let typing;
	search.addEventListener('input', () => {
		clearTimeout(typing);
		typing = setTimeout(() => {
			state.query = search.value.trim().toLowerCase();
			render();
			if (state.hits.length) { state.hit = 0; showHit(0); }
		}, 150);
	});
	search.addEventListener('keydown', (event) => {
		if (event.key === 'Enter') showHit(event.shiftKey ? -1 : 1);
	});
	$('#viewPrev').addEventListener('click', () => showHit(-1));
	$('#viewNext').addEventListener('click', () => showHit(1));
	dialog.querySelectorAll('[data-view]').forEach((item) => item.addEventListener('click', () => {
		if (state.mode === item.dataset.view) return;
		const current = state.current;
		state.mode = item.dataset.view;
		store.set('viewerMode', state.mode);
		render(current);
	}));
	$('#viewWrap').addEventListener('click', () => {
		state.wrap = !state.wrap;
		store.set('viewerWrap', state.wrap ? '1' : '0');
		render(true);
	});
	$('#viewJoin').addEventListener('click', () => {
		state.join = !state.join;
		store.set('viewerJoin', state.join ? '1' : '0');
		render(state.current);
	});
	$('#viewCopy').addEventListener('click', async () => {
		try {
			await copy(state.content);
			$('#viewCopy span').textContent = 'Скопировано';
		} catch (error) {
			toast('Не удалось скопировать: ' + error.message);
		}
	});
	// оглавление следует за прокруткой
	body.addEventListener('scroll', () => {
		if (!state.data || Math.abs(body.scrollTop - state.jumped) < 2) return;
		state.jumped = -1;
		let name = state.data.sections[0]?.name || '';
		body.querySelectorAll('[data-sec]').forEach((node) => {
			if (offset(node) <= body.scrollTop + 24) name = node.dataset.sec;
		});
		if (name !== state.current) setCurrent(name);
	});

	return { open };
};
