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
	// названия разделов: общая часть пути → { остаток пути: название }
	const NAMES = {
		'': {
			'certificate': 'Сертификаты', 'certificate settings': 'Настройки сертификатов', 'certificate scep-server': 'SCEP-сервер', 'disk': 'Диски',
			'disk settings': 'Настройки дисков', 'port': 'Последовательные порты', 'port firmware': 'Прошивки портов',
			'port remote-access': 'Удалённый доступ к портам', 'partitions': 'Разделы памяти', 'radius': 'RADIUS', 'radius incoming': 'RADIUS: входящие',
			'snmp': 'SNMP', 'snmp community': 'SNMP: сообщества', 'file': 'Файлы', 'console settings': 'Настройки консоли', 'dude': 'The Dude', 'lcd': 'LCD-экран',
			'lcd interface': 'LCD: интерфейсы', 'lcd interface pages': 'LCD: страницы', 'lcd pin': 'LCD: PIN-код', 'lcd screen': 'LCD: экраны',
			'container': 'Контейнеры', 'container config': 'Контейнеры: настройки', 'container envs': 'Контейнеры: переменные',
			'container mounts': 'Контейнеры: тома', 'zerotier': 'ZeroTier', 'zerotier interface': 'ZeroTier: сети', 'zerotier controller': 'ZeroTier: контроллер',
			'iot bluetooth': 'IoT: Bluetooth', 'iot lora': 'IoT: LoRa', 'iot modbus': 'IoT: Modbus', 'iot mqtt brokers': 'IoT: брокеры MQTT',
		},
		'interface': {
			'': 'Интерфейсы', '6to4': 'Туннели 6to4', 'amt': 'AMT', 'bonding': 'Bonding', 'bridge': 'Мосты', 'bridge port': 'Порты моста',
			'bridge vlan': 'VLAN моста', 'bridge settings': 'Настройки мостов', 'bridge filter': 'Мост: фильтр', 'bridge nat': 'Мост: NAT',
			'bridge msti': 'Мост: MSTI', 'bridge mlag': 'Мост: MLAG', 'bridge calea': 'Мост: CALEA', 'bridge port-controller': 'Контроллер портов',
			'bridge port-extender': 'Расширитель портов', 'detect-internet': 'Определение интернета', 'dot1x client': '802.1X: клиент',
			'dot1x server': '802.1X: сервер', 'eoip': 'Туннели EoIP', 'eoipv6': 'Туннели EoIPv6', 'ethernet': 'Порты', 'ethernet poe': 'PoE',
			'ethernet switch': 'Коммутатор', 'ethernet switch port': 'Коммутатор: порты', 'ethernet switch vlan': 'Коммутатор: VLAN',
			'ethernet switch port-isolation': 'Изоляция портов', 'ethernet switch rule': 'Коммутатор: правила', 'ethernet switch host': 'Коммутатор: хосты',
			'ethernet switch l3hw-settings': 'Аппаратная маршрутизация', 'ethernet switch qos': 'Коммутатор: QoS', 'gre': 'Туннели GRE', 'gre6': 'Туннели GRE6',
			'ipip': 'Туннели IPIP', 'ipipv6': 'Туннели IPIPv6', 'l2tp-client': 'L2TP-клиент', 'l2tp-server': 'L2TP: подключения',
			'l2tp-server server': 'L2TP-сервер', 'l2tp-ether': 'L2TP Ethernet', 'list': 'Списки интерфейсов', 'list member': 'Состав списков', 'lte': 'LTE',
			'lte apn': 'LTE: точки доступа', 'lte settings': 'LTE: настройки', 'macsec': 'MACsec', 'macsec profile': 'MACsec: профили', 'macvlan': 'MACVLAN',
			'mesh': 'Mesh', 'mesh port': 'Mesh: порты', 'ovpn-client': 'OpenVPN-клиент', 'ovpn-server': 'OpenVPN: подключения',
			'ovpn-server server': 'OpenVPN-сервер', 'ppp-client': 'PPP-клиент', 'ppp-server': 'PPP-сервер', 'pppoe-client': 'PPPoE-клиент',
			'pppoe-server': 'PPPoE: подключения', 'pppoe-server server': 'PPPoE-сервер', 'pptp-client': 'PPTP-клиент', 'pptp-server': 'PPTP: подключения',
			'pptp-server server': 'PPTP-сервер', 'sstp-client': 'SSTP-клиент', 'sstp-server': 'SSTP: подключения', 'sstp-server server': 'SSTP-сервер',
			'veth': 'Виртуальные Ethernet', 'vlan': 'VLAN', 'vpls': 'VPLS', 'vrrp': 'VRRP', 'vxlan': 'VXLAN', 'vxlan vteps': 'VXLAN: узлы', 'w60g': 'Wi-Fi 60 ГГц',
			'wifi': 'Wi-Fi', 'wifi aaa': 'Wi-Fi: авторизация', 'wifi access-list': 'Wi-Fi: список доступа', 'wifi cap': 'Wi-Fi: режим CAP',
			'wifi capsman': 'Wi-Fi: CAPsMAN', 'wifi channel': 'Wi-Fi: каналы', 'wifi configuration': 'Wi-Fi: конфигурации',
			'wifi datapath': 'Wi-Fi: передача данных', 'wifi interworking': 'Wi-Fi: Interworking', 'wifi provisioning': 'Wi-Fi: раздача настроек',
			'wifi security': 'Wi-Fi: безопасность', 'wifi steering': 'Wi-Fi: роуминг', 'wifiwave2': 'Wi-Fi', 'wireguard': 'WireGuard',
			'wireguard peers': 'Пиры WireGuard', 'wireless': 'Wi-Fi', 'wireless access-list': 'Wi-Fi: список доступа', 'wireless align': 'Wi-Fi: юстировка',
			'wireless cap': 'Wi-Fi: режим CAP', 'wireless channels': 'Wi-Fi: каналы', 'wireless connect-list': 'Wi-Fi: список подключений',
			'wireless nstreme': 'Nstreme', 'wireless nstreme-dual': 'Nstreme Dual', 'wireless security-profiles': 'Wi-Fi: профили безопасности',
			'wireless sniffer': 'Wi-Fi: сниффер', 'wireless snooper': 'Wi-Fi: обзор эфира',
		},
		'caps-man': {
			'': 'CAPsMAN', 'aaa': 'CAPsMAN: авторизация', 'access-list': 'CAPsMAN: список доступа', 'channel': 'CAPsMAN: каналы',
			'configuration': 'CAPsMAN: конфигурации', 'datapath': 'CAPsMAN: передача данных', 'interface': 'CAPsMAN: интерфейсы', 'manager': 'CAPsMAN: управление',
			'manager interface': 'CAPsMAN: где слушать', 'provisioning': 'CAPsMAN: раздача настроек', 'rates': 'CAPsMAN: скорости',
			'security': 'CAPsMAN: безопасность',
		},
		'ip': {
			'accounting': 'Учёт трафика', 'address': 'IP-адреса', 'arp': 'ARP', 'cloud': 'Облако MikroTik', 'cloud advanced': 'Облако: дополнительно',
			'cloud back-to-home-users': 'Back To Home: пользователи', 'dhcp-client': 'DHCP-клиент', 'dhcp-client option': 'DHCP-клиент: опции',
			'dhcp-relay': 'DHCP-ретрансляция', 'dhcp-server': 'DHCP-сервер', 'dhcp-server alert': 'DHCP: оповещения', 'dhcp-server config': 'DHCP: настройки',
			'dhcp-server lease': 'Аренды DHCP', 'dhcp-server matcher': 'DHCP: сопоставления', 'dhcp-server network': 'Сети DHCP',
			'dhcp-server option': 'DHCP: опции', 'dhcp-server option sets': 'DHCP: наборы опций', 'dns': 'DNS', 'dns static': 'Записи DNS',
			'dns forwarders': 'DNS: пересылка', 'dns adlist': 'DNS: блок-листы', 'firewall': 'Firewall', 'firewall address-list': 'Списки адресов',
			'firewall filter': 'Фильтр', 'firewall nat': 'NAT', 'firewall mangle': 'Mangle', 'firewall raw': 'Raw', 'firewall calea': 'CALEA',
			'firewall layer7-protocol': 'Протоколы L7', 'firewall service-port': 'Порты служб', 'firewall connection': 'Соединения',
			'firewall connection tracking': 'Отслеживание соединений', 'hotspot': 'Hotspot', 'hotspot ip-binding': 'Hotspot: привязки IP',
			'hotspot profile': 'Hotspot: профили сервера', 'hotspot service-port': 'Hotspot: порты служб', 'hotspot user': 'Hotspot: пользователи',
			'hotspot user profile': 'Hotspot: профили пользователей', 'hotspot walled-garden': 'Hotspot: без авторизации',
			'hotspot walled-garden ip': 'Hotspot: без авторизации (IP)', 'ipsec active-peers': 'IPsec: активные пиры', 'ipsec identity': 'IPsec: ключи',
			'ipsec key': 'IPsec: ключи RSA', 'ipsec mode-config': 'IPsec: выдача настроек', 'ipsec peer': 'IPsec: пиры', 'ipsec policy': 'IPsec: политики',
			'ipsec policy group': 'IPsec: группы политик', 'ipsec profile': 'IPsec: профили', 'ipsec proposal': 'IPsec: алгоритмы',
			'ipsec settings': 'IPsec: настройки', 'kid-control': 'Родительский контроль', 'kid-control device': 'Контроль: устройства', 'media': 'Медиасервер',
			'nat-pmp': 'NAT-PMP', 'nat-pmp interfaces': 'NAT-PMP: интерфейсы', 'neighbor': 'Соседи', 'neighbor discovery': 'Обнаружение: интерфейсы',
			'neighbor discovery-settings': 'Обнаружение соседей', 'packing': 'Упаковка пакетов', 'pool': 'Пулы адресов', 'proxy': 'Веб-прокси',
			'proxy access': 'Прокси: доступ', 'proxy cache': 'Прокси: кэш', 'proxy direct': 'Прокси: напрямую', 'reverse-proxy': 'Обратный прокси',
			'route': 'Маршруты', 'route rule': 'Правила маршрутов', 'route vrf': 'VRF', 'service': 'Службы', 'settings': 'Настройки IP', 'smb': 'SMB',
			'smb shares': 'SMB: папки', 'smb users': 'SMB: пользователи', 'socks': 'SOCKS', 'socks access': 'SOCKS: доступ', 'socks users': 'SOCKS: пользователи',
			'ssh': 'SSH', 'tftp': 'TFTP', 'traffic-flow': 'Traffic Flow', 'traffic-flow ipfix': 'Traffic Flow: IPFIX',
			'traffic-flow target': 'Traffic Flow: получатели', 'upnp': 'UPnP', 'upnp interfaces': 'UPnP: интерфейсы', 'vrf': 'VRF',
		},
		'ipv6': {
			'': 'IPv6', 'address': 'IPv6-адреса', 'dhcp-server binding': 'DHCPv6: привязки', 'nd': 'Объявления ND', 'nd prefix': 'ND: префиксы',
			'nd prefix default': 'ND: префиксы по умолчанию', 'nd proxy': 'ND: прокси', 'neighbor': 'IPv6: соседи', 'settings': 'Настройки IPv6',
		},
		'mpls': {
			'': 'MPLS', 'interface': 'MPLS: интерфейсы', 'ldp': 'LDP', 'ldp accept-filter': 'LDP: фильтр приёма', 'ldp advertise-filter': 'LDP: фильтр анонсов',
			'ldp interface': 'LDP: интерфейсы', 'ldp local-mapping': 'LDP: локальные метки', 'ldp neighbor': 'LDP: соседи',
			'ldp remote-mapping': 'LDP: удалённые метки', 'settings': 'Настройки MPLS', 'forwarding-table': 'MPLS: таблица пересылки',
			'traffic-eng interface': 'Traffic Eng: интерфейсы', 'traffic-eng path': 'Traffic Eng: пути', 'traffic-eng tunnel': 'Traffic Eng: туннели',
		},
		'ppp': {
			'': 'PPP', 'aaa': 'PPP: авторизация', 'active': 'PPP: активные', 'l2tp-secret': 'Секреты L2TP', 'profile': 'Профили PPP',
			'secret': 'Учётные записи PPP',
		},
		'queue': {
			'': 'Очереди', 'interface': 'Очереди интерфейсов', 'simple': 'Простые очереди', 'tree': 'Дерево очередей', 'type': 'Типы очередей',
		},
		'routing': {
			'': 'Маршрутизация', 'bfd configuration': 'BFD', 'bfd interface': 'BFD: интерфейсы', 'bgp aggregate': 'BGP: агрегация',
			'bgp connection': 'BGP: соединения', 'bgp instance': 'BGP: экземпляры', 'bgp network': 'BGP: сети', 'bgp peer': 'BGP: пиры',
			'bgp template': 'BGP: шаблоны', 'filter': 'Фильтры маршрутов', 'filter chain': 'Цепочки фильтров', 'filter community-list': 'Списки community',
			'filter num-list': 'Списки чисел', 'filter rule': 'Правила фильтров', 'filter select-rule': 'Правила выбора', 'gmp': 'Группы multicast',
			'id': 'Router ID', 'igmp-proxy': 'IGMP-прокси', 'igmp-proxy interface': 'IGMP-прокси: интерфейсы', 'igmp-proxy mfc': 'IGMP-прокси: пересылка',
			'isis instance': 'IS-IS', 'isis interface-template': 'IS-IS: интерфейсы', 'ospf area': 'OSPF: области', 'ospf area range': 'OSPF: диапазоны',
			'ospf instance': 'OSPF: экземпляры', 'ospf interface': 'OSPF: интерфейсы', 'ospf interface-template': 'OSPF: интерфейсы', 'ospf network': 'OSPF: сети',
			'ospf static-neighbor': 'OSPF: соседи', 'pimsm instance': 'PIM-SM', 'pimsm interface-template': 'PIM-SM: интерфейсы',
			'pimsm static-rp': 'PIM-SM: точки RP', 'rip': 'RIP', 'rip instance': 'RIP: экземпляры', 'rip interface-template': 'RIP: интерфейсы',
			'rip keys': 'RIP: ключи', 'rip static-neighbor': 'RIP: соседи', 'rpki': 'RPKI', 'rule': 'Правила маршрутизации', 'settings': 'Настройки маршрутизации',
			'table': 'Таблицы маршрутизации',
		},
		'system': {
			'': 'Система', 'backup': 'Резервные копии', 'clock': 'Часы', 'clock manual': 'Часовой пояс вручную', 'console': 'Консоли',
			'device-mode': 'Режим устройства', 'gps': 'GPS', 'hardware': 'Оборудование', 'health': 'Датчики', 'health settings': 'Настройки датчиков',
			'identity': 'Имя устройства', 'leds': 'Индикаторы', 'leds settings': 'Настройки индикаторов', 'license': 'Лицензия', 'logging': 'Журналирование',
			'logging action': 'Приёмники журнала', 'note': 'Заметка', 'ntp client': 'NTP-клиент', 'ntp client servers': 'NTP-серверы', 'ntp server': 'NTP-сервер',
			'ntp key': 'NTP: ключи', 'package': 'Пакеты', 'package local-update mirror': 'Локальное зеркало обновлений', 'package update': 'Обновление RouterOS',
			'ptp': 'PTP', 'reset-configuration': 'Сброс настроек', 'resource irq': 'Прерывания (IRQ)', 'resource irq rps': 'Распределение нагрузки (RPS)',
			'resource pci': 'PCI-устройства', 'resource usb settings': 'USB: настройки', 'routerboard': 'RouterBOARD',
			'routerboard settings': 'Настройки RouterBOARD', 'routerboard mode-button': 'Кнопка Mode', 'routerboard reset-button': 'Кнопка Reset',
			'routerboard wps-button': 'Кнопка WPS', 'routerboard usb': 'USB-питание', 'scheduler': 'Планировщик', 'script': 'Скрипты',
			'script environment': 'Переменные скриптов', 'script job': 'Задачи скриптов', 'serial-terminal': 'Последовательный терминал', 'swos': 'SwOS',
			'upgrade': 'Обновление', 'upgrade mirror': 'Зеркало обновлений', 'ups': 'ИБП', 'watchdog': 'Сторожевой таймер',
		},
		'tool': {
			'bandwidth-server': 'Тест скорости: сервер', 'calea': 'CALEA: приём', 'e-mail': 'Отправка почты', 'graphing': 'Графики',
			'graphing interface': 'Графики: интерфейсы', 'graphing queue': 'Графики: очереди', 'graphing resource': 'Графики: ресурсы',
			'mac-server': 'Доступ по MAC', 'mac-server mac-winbox': 'WinBox по MAC', 'mac-server ping': 'Ping по MAC', 'netwatch': 'Netwatch', 'romon': 'RoMON',
			'romon port': 'RoMON: порты', 'sms': 'SMS', 'sniffer': 'Сниффер пакетов', 'traffic-generator': 'Генератор трафика',
			'traffic-generator packet-template': 'Генератор: шаблоны', 'traffic-generator port': 'Генератор: порты',
			'traffic-generator stream': 'Генератор: потоки', 'traffic-monitor': 'Мониторинг трафика', 'user-manager': 'User Manager',
		},
		'user': {
			'': 'Пользователи', 'aaa': 'Вход через RADIUS', 'group': 'Группы пользователей', 'settings': 'Настройки паролей', 'ssh-keys': 'SSH-ключи',
			'ssh-keys private': 'SSH-ключи: закрытые',
		},
		'user-manager': {
			'': 'User Manager', 'advanced': 'User Manager: дополнительно', 'attribute': 'User Manager: атрибуты', 'database': 'User Manager: база',
			'limitation': 'User Manager: ограничения', 'profile': 'User Manager: профили', 'profile-limitation': 'User Manager: лимиты профилей',
			'router': 'User Manager: роутеры', 'user': 'User Manager: пользователи', 'user group': 'User Manager: группы',
			'user-profile': 'User Manager: назначения',
		},
	};
	const TITLES = {};
	Object.entries(NAMES).forEach(([root, items]) => Object.entries(items).forEach(([rest, text]) => {
		TITLES['/' + [root, rest].filter(Boolean).join(' ')] = text;
	}));

	// незнакомый раздел называется по ближайшему знакомому: «Коммутатор: qos port»
	function title(name) {
		if (TITLES[name]) return TITLES[name];
		// у IPv6 те же разделы, что у IP
		const twin = name.startsWith('/ipv6 ') && TITLES['/ip ' + name.slice(6)];
		if (twin) return twin + ' IPv6';
		const words = name.split(' ');
		for (let count = words.length - 1; count > 0; count--) {
			const known = TITLES[words.slice(0, count).join(' ')];
			if (known) return known + ': ' + words.slice(count).join(' ');
		}
		const plain = name.slice(1);
		return plain.charAt(0).toUpperCase() + plain.slice(1);
	}
	const GROUPS = [
		['Интерфейсы', (name) => name.startsWith('/interface') || name.startsWith('/caps-man')],
		['IP', (name) => /^\/ip(v6)? (?!firewall)/.test(name)],
		['Firewall', (name) => /^\/ip(v6)? firewall/.test(name)],
		['Маршрутизация и PPP', (name) => /^\/(routing|ppp|mpls)\b/.test(name)],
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
	// цвет действия по смыслу; незнакомые значения (приёмники журнала и т. п.) — как запись в журнал
	const TONE_GROUPS = {
		ok: 'accept allow fasttrack-connection encrypt lookup create-enabled create-dynamic-enabled',
		crit: 'drop reject tarpit deny discard unreachable block',
		info: 'masquerade dst-nat src-nat netmap redirect same endpoint-independent-nat arp-reply',
		violet: 'jump return passthrough lookup-only-in-table query-radius none',
		warn: 'add-src-to-address-list add-dst-to-address-list create-disabled',
		teal: 'mark-connection mark-packet mark-routing change-dscp change-mss change-ttl change-hop-limit clear-df set-priority route strip-ipv4-options notrack fwmark',
		pink: 'log sniff-pc sniff-tzsp capture echo memory disk remote email',
	};
	const TONES = {};
	Object.entries(TONE_GROUPS).forEach(([tone, words]) => words.split(' ').forEach((word) => { TONES[word] = tone; }));
	const tone = (action) => TONES[action] || 'pink';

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
			let previous = '';
			for (const match of text.matchAll(pattern)) {
				const [token, quoted, key, ip, command, , word] = match;
				const type = quoted ? 'tk-str' : key ? 'tk-key' : ip ? 'tk-ip' : command ? 'tk-cmd'
					: word && previous === 'action=' ? 'tk-act tk-' + tone(word) : '';
				appendText(code, token, type);
				previous = token;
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
				if (key === 'action') appendText(cell, short, 'badge b-' + tone(value));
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
				item.title = title(name) + ' — ' + name;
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
