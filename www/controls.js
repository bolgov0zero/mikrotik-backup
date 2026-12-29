// Свои выпадающие списки, календарь, выбор времени и очистка поиска вместо стандартных.
// Настоящие поля остаются на странице скрытыми: формы и app.js работают с ними как раньше.
(() => {
	'use strict';

	const ICONS = {
		down: 'M6 9l6 6 6-6',
		left: 'M15 18l-6-6 6-6',
		right: 'M9 18l6-6-6-6',
		check: 'M20 6 9 17l-5-5',
		x: 'M18 6 6 18M6 6l12 12',
		calendar: 'M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z',
		clock: 'M12 6v6l4 2M2 12a10 10 0 1 0 20 0a10 10 0 1 0-20 0z',
		search: 'M21 21l-4.3-4.3M3 11a8 8 0 1 0 16 0a8 8 0 1 0-16 0z',
	};
	const MONTHS = ['Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь', 'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь'];
	const WEEKDAYS = ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];

	const make = (tag, className, text) => {
		const node = document.createElement(tag);
		if (className) node.className = className;
		if (text !== undefined) node.textContent = text;
		return node;
	};
	const icon = (name, size = 14) => {
		const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
		svg.setAttribute('class', 'ic');
		svg.setAttribute('width', size);
		svg.setAttribute('height', size);
		svg.setAttribute('viewBox', '0 0 24 24');
		svg.setAttribute('aria-hidden', 'true');
		const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
		path.setAttribute('d', ICONS[name]);
		svg.appendChild(path);
		return svg;
	};
	const button = (className, text) => {
		const node = make('button', className, text);
		node.type = 'button';
		return node;
	};
	const focus = (node) => node && node.focus({ preventScroll: true });

	// ─── Всплывающая панель: одна на страницу ─────────────────────────────────
	let popup = null;

	function place() {
		const { node, anchor } = popup;
		const rect = anchor.getBoundingClientRect();
		node.style.minWidth = rect.width + 'px';
		const height = node.offsetHeight;
		const below = window.innerHeight - rect.bottom;
		const up = below < height + 8 && rect.top > below;
		node.style.top = Math.max(8, up ? rect.top - height - 4 : rect.bottom + 4) + 'px';
		node.style.left = Math.max(8, Math.min(rect.left, window.innerWidth - node.offsetWidth - 8)) + 'px';
	}
	function openPopup(anchor, node) {
		closePopup();
		popup = { anchor, node };
		document.body.appendChild(node);
		anchor.setAttribute('aria-expanded', 'true');
		place();
	}
	function closePopup(returnFocus) {
		if (!popup) return;
		const { anchor, node } = popup;
		popup = null;
		node.remove();
		anchor.setAttribute('aria-expanded', 'false');
		if (returnFocus) focus(anchor);
	}
	const isOpen = (anchor) => popup !== null && popup.anchor === anchor;

	document.addEventListener('mousedown', (event) => {
		if (popup && !popup.node.contains(event.target) && !popup.anchor.contains(event.target)) closePopup();
	});
	window.addEventListener('resize', () => closePopup());
	window.addEventListener('scroll', (event) => {
		if (popup && !popup.node.contains(event.target)) closePopup();
	}, true);
	// на этапе перехвата: Escape закрывает только панель, а не окно под ней
	document.addEventListener('keydown', (event) => {
		if (!popup) return;
		if (event.key === 'Escape') {
			event.preventDefault();
			event.stopPropagation();
			closePopup(true);
		} else if (event.key === 'Tab') {
			// из списка Tab уходит дальше по странице, в календаре и времени ходит по кругу
			if (popup.node.classList.contains('mk-pop')) {
				closePopup(true);
				return;
			}
			const items = [...popup.node.querySelectorAll('button:not(:disabled)')].filter((item) => item.tabIndex >= 0);
			const next = items[(items.indexOf(document.activeElement) + (event.shiftKey ? -1 : 1) + items.length) % items.length];
			event.preventDefault();
			focus(next);
		}
	}, true);

	// ─── Связь с настоящим полем ──────────────────────────────────────────────
	// Изменение из скрипта (value, selectedIndex) не вызывает событий, поэтому перехватываем запись
	function watch(element, property, refresh) {
		const original = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(element), property);
		Object.defineProperty(element, property, {
			configurable: true,
			get() { return original.get.call(this); },
			set(value) { original.set.call(this, value); refresh(); },
		});
	}
	function emit(element) {
		element.dispatchEvent(new Event('input', { bubbles: true }));
		element.dispatchEvent(new Event('change', { bubbles: true }));
	}
	function replace(native, iconName) {
		const trigger = button('csel');
		trigger.setAttribute('aria-expanded', 'false');
		trigger.style.width = native.style.width;
		const label = native.getAttribute('aria-label') || native.closest('label')?.querySelector('span')?.textContent || '';
		if (label) trigger.setAttribute('aria-label', label);
		const text = make('span');
		if (iconName) trigger.appendChild(icon(iconName));
		trigger.append(text, icon('down', 13));
		native.classList.add('mk-native');
		native.tabIndex = -1;
		native.after(trigger);
		return { trigger, text };
	}
	function follow(native, refresh) {
		watch(native, 'value', refresh);
		native.addEventListener('change', refresh);
		native.form?.addEventListener('reset', () => setTimeout(refresh));
		refresh();
	}

	// ─── Выпадающий список ────────────────────────────────────────────────────
	function enhanceSelect(native) {
		const { trigger, text } = replace(native);
		trigger.setAttribute('role', 'combobox');
		trigger.setAttribute('aria-haspopup', 'listbox');

		const refresh = () => {
			const option = native.options[native.selectedIndex];
			text.textContent = option ? option.textContent : '—';
			trigger.disabled = !native.options.length;
		};
		follow(native, refresh);
		watch(native, 'selectedIndex', refresh);
		new MutationObserver(refresh).observe(native, { childList: true, subtree: true });

		const pick = (index) => {
			const changed = native.selectedIndex !== index;
			closePopup(true);
			if (!changed) return;
			native.selectedIndex = index;
			emit(native);
		};

		const open = () => {
			const panel = make('div', 'pop mk-pop');
			const list = make('div', 'mk-pop-list');
			list.setAttribute('role', 'listbox');
			const items = [...native.options].map((option, index) => {
				const item = button('', '');
				item.setAttribute('role', 'option');
				item.setAttribute('aria-selected', String(index === native.selectedIndex));
				item.append(make('span', '', option.textContent));
				if (index === native.selectedIndex) item.appendChild(icon('check', 13));
				item.addEventListener('click', () => pick(index));
				list.appendChild(item);
				return item;
			});

			// в длинном списке (устройства, даты) можно искать по части названия
			let search = null;
			if (items.length > 8) {
				const field = make('label', 'field');
				search = make('input');
				search.placeholder = 'Найти…';
				search.setAttribute('aria-label', 'Найти в списке');
				field.append(icon('search'), search);
				panel.appendChild(field);
				search.addEventListener('input', () => {
					const query = search.value.trim().toLowerCase();
					items.forEach((item) => { item.hidden = !item.textContent.toLowerCase().includes(query); });
					place();
				});
			}
			panel.appendChild(list);

			let typed = '';
			let typedTimer;
			panel.addEventListener('keydown', (event) => {
				const visible = items.filter((item) => !item.hidden);
				const position = visible.indexOf(document.activeElement);
				const go = (next) => { event.preventDefault(); focus(visible[next]); visible[next]?.scrollIntoView({ block: 'nearest' }); };
				if (event.key === 'ArrowDown') go(Math.min(visible.length - 1, position + 1));
				else if (event.key === 'ArrowUp') go(Math.max(0, position - 1));
				else if (event.key === 'Home' && position >= 0) go(0);
				else if (event.key === 'End' && position >= 0) go(visible.length - 1);
				else if (event.key === 'Enter' && document.activeElement === search && visible.length) {
					event.preventDefault();
					pick(items.indexOf(visible[0]));
				} else if (!search && event.key.length === 1 && event.key !== ' ') {
					typed += event.key.toLowerCase();
					clearTimeout(typedTimer);
					typedTimer = setTimeout(() => { typed = ''; }, 600);
					const found = visible.findIndex((item) => item.textContent.toLowerCase().startsWith(typed));
					if (found >= 0) go(found);
				}
			});

			openPopup(trigger, panel);
			const selected = items[native.selectedIndex];
			selected?.scrollIntoView({ block: 'nearest' });
			focus(search || selected || items[0]);
		};

		trigger.addEventListener('click', () => (isOpen(trigger) ? closePopup() : open()));
		trigger.addEventListener('keydown', (event) => {
			if (event.key === 'ArrowDown' || event.key === 'ArrowUp') { event.preventDefault(); open(); }
		});
	}

	// ─── Календарь ────────────────────────────────────────────────────────────
	const iso = (date) => [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-');
	const fromIso = (value) => {
		const [year, month, day] = value.split('-').map(Number);
		return new Date(year, month - 1, day);
	};

	function enhanceDate(native) {
		const { trigger, text } = replace(native, 'calendar');
		trigger.setAttribute('aria-haspopup', 'dialog');
		trigger.classList.add('mk-date');
		follow(native, () => {
			text.textContent = native.value ? fromIso(native.value).toLocaleDateString('ru-RU') : 'Любая дата';
			trigger.classList.toggle('empty-value', !native.value);
		});

		const pick = (value) => {
			const changed = native.value !== value;
			closePopup(true);
			if (!changed) return;
			native.value = value;
			emit(native);
		};

		const open = () => {
			const panel = make('div', 'pop mk-cal');
			panel.setAttribute('role', 'dialog');
			panel.setAttribute('aria-label', 'Выбор даты');
			let cursor = native.value ? fromIso(native.value) : new Date();

			const move = (days, months = 0) => {
				const next = new Date(cursor.getFullYear(), cursor.getMonth() + months, 1);
				const last = new Date(next.getFullYear(), next.getMonth() + 1, 0).getDate();
				next.setDate(Math.min(cursor.getDate(), last) + days);
				cursor = next;
			};

			const render = (focusDay) => {
				panel.textContent = '';
				const head = make('div', 'mk-cal-h');
				const previous = button('mk-cal-nav');
				previous.setAttribute('aria-label', 'Предыдущий месяц');
				previous.appendChild(icon('left'));
				previous.addEventListener('click', () => { move(0, -1); render(); });
				const next = button('mk-cal-nav');
				next.setAttribute('aria-label', 'Следующий месяц');
				next.appendChild(icon('right'));
				next.addEventListener('click', () => { move(0, 1); render(); });
				head.append(previous, make('b', '', MONTHS[cursor.getMonth()] + ' ' + cursor.getFullYear()), next);

				const grid = make('div', 'mk-cal-g');
				WEEKDAYS.forEach((day) => grid.appendChild(make('span', 'mk-cal-w', day)));
				const first = new Date(cursor.getFullYear(), cursor.getMonth(), 1);
				const offset = (first.getDay() + 6) % 7;
				const today = iso(new Date());
				for (let i = 0; i < 42; i++) {
					const date = new Date(cursor.getFullYear(), cursor.getMonth(), 1 - offset + i);
					const value = iso(date);
					const day = button('', date.getDate());
					if (date.getMonth() !== cursor.getMonth()) day.classList.add('out');
					if (value === today) day.classList.add('today');
					if (value === native.value) day.setAttribute('aria-selected', 'true');
					day.tabIndex = value === iso(cursor) ? 0 : -1;
					day.dataset.date = value;
					day.addEventListener('click', () => pick(value));
					grid.appendChild(day);
				}

				const foot = make('div', 'mk-cal-f');
				const now = button('', 'Сегодня');
				now.addEventListener('click', () => pick(today));
				const clear = button('', 'Очистить');
				clear.disabled = !native.value;
				clear.addEventListener('click', () => pick(''));
				foot.append(now, clear);

				panel.append(head, grid, foot);
				if (focusDay) focus(panel.querySelector('[data-date="' + iso(cursor) + '"]'));
			};

			panel.addEventListener('keydown', (event) => {
				if (!event.target.dataset.date) return;
				const steps = { ArrowLeft: [-1], ArrowRight: [1], ArrowUp: [-7], ArrowDown: [7], PageUp: [0, -1], PageDown: [0, 1] };
				const step = steps[event.key];
				if (!step) return;
				event.preventDefault();
				cursor = fromIso(event.target.dataset.date);
				move(...step);
				render(true);
			});
			// перерисовка убирает нажатую кнопку из панели: не считаем это нажатием снаружи
			panel.addEventListener('mousedown', (event) => event.stopPropagation());

			render();
			openPopup(trigger, panel);
			focus(panel.querySelector('[data-date="' + iso(cursor) + '"]'));
		};

		trigger.addEventListener('click', () => (isOpen(trigger) ? closePopup() : open()));
	}

	// ─── Время ────────────────────────────────────────────────────────────────
	function enhanceTime(native) {
		const { trigger, text } = replace(native, 'clock');
		trigger.setAttribute('aria-haspopup', 'dialog');
		trigger.classList.add('mono');
		follow(native, () => { text.textContent = native.value || '--:--'; });

		const open = () => {
			const panel = make('div', 'pop mk-time');
			panel.setAttribute('role', 'dialog');
			panel.setAttribute('aria-label', 'Выбор времени');
			const column = (title, count, part) => {
				const wrap = make('div', 'mk-time-wrap');
				const list = make('div', 'mk-time-col');
				list.setAttribute('role', 'listbox');
				list.setAttribute('aria-label', title);
				for (let i = 0; i < count; i++) {
					const value = String(i).padStart(2, '0');
					const item = button('', value);
					item.setAttribute('role', 'option');
					item.setAttribute('aria-selected', String(native.value.split(':')[part] === value));
					item.addEventListener('click', () => {
						const parts = (native.value || '00:00').split(':');
						parts[part] = value;
						native.value = parts[0] + ':' + parts[1];
						emit(native);
						list.querySelectorAll('button').forEach((other) => other.setAttribute('aria-selected', String(other === item)));
						if (part === 1) closePopup(true);
						else focus(panel.querySelectorAll('.mk-time-col')[1].querySelector('[aria-selected="true"]'));
					});
					list.appendChild(item);
				}
				wrap.append(make('span', 'mk-cal-w', title), list);
				return wrap;
			};
			panel.append(column('Часы', 24, 0), column('Минуты', 60, 1));
			panel.addEventListener('keydown', (event) => {
				const columns = [...panel.querySelectorAll('.mk-time-col')];
				const current = columns.findIndex((list) => list.contains(event.target));
				if (current < 0) return;
				let target = null;
				if (event.key === 'ArrowDown') target = event.target.nextElementSibling;
				else if (event.key === 'ArrowUp') target = event.target.previousElementSibling;
				else if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') target = columns[1 - current].querySelector('[aria-selected="true"]') || columns[1 - current].firstChild;
				else return;
				event.preventDefault();
				focus(target);
				target?.scrollIntoView({ block: 'nearest' });
			});

			openPopup(trigger, panel);
			panel.querySelectorAll('.mk-time-col').forEach((list) => {
				const selected = list.querySelector('[aria-selected="true"]');
				if (selected) list.scrollTop = selected.offsetTop - list.clientHeight / 2 + selected.offsetHeight / 2;
			});
			focus(panel.querySelector('[aria-selected="true"]'));
		};

		trigger.addEventListener('click', () => (isOpen(trigger) ? closePopup() : open()));
	}

	// ─── Поиск с крестиком ────────────────────────────────────────────────────
	function enhanceSearch(input) {
		const field = input.closest('.field');
		if (!field) return;
		field.classList.add('sf');
		const clear = button('clr');
		clear.setAttribute('aria-label', 'Очистить поиск');
		clear.appendChild(icon('x', 13));
		field.appendChild(clear);

		const refresh = () => { clear.hidden = !input.value; };
		const reset = () => {
			input.value = '';
			input.dispatchEvent(new Event('input', { bubbles: true }));
			focus(input);
		};
		watch(input, 'value', refresh);
		input.addEventListener('input', refresh);
		clear.addEventListener('click', reset);
		input.addEventListener('keydown', (event) => {
			if (event.key !== 'Escape' || !input.value) return;
			event.preventDefault();
			event.stopPropagation();
			reset();
		});
		refresh();
	}

	document.querySelectorAll('select.mk-select').forEach(enhanceSelect);
	document.querySelectorAll('input[type="date"].mk-select').forEach(enhanceDate);
	document.querySelectorAll('input[type="time"]').forEach(enhanceTime);
	document.querySelectorAll('input[type="search"]').forEach(enhanceSearch);
})();
