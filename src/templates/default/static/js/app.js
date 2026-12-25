/*!
 * PHP Server Monitor — app.js (vanilla, no jQuery)
 */
(function () {
	'use strict';

	var $ = function (sel, root) { return (root || document).querySelector(sel); };
	var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
	var store = {
		get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
		set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) { /* ignore */ } }
	};

	/* ---------------------------------------------------------- theme */
	function applyTheme(theme) {
		document.documentElement.setAttribute('data-bs-theme', theme);
		document.dispatchEvent(new CustomEvent('dfs:theme', { detail: theme }));
	}
	window.dfsToggleTheme = function () {
		var next = document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
		store.set('dfs-theme', next);
		applyTheme(next);
	};

	/* ---------------------------------------------------------- sidebar */
	window.dfsToggleSidebar = function () {
		var collapsed = document.documentElement.classList.toggle('sidebar-collapsed');
		store.set('dfs-sidebar', collapsed ? 'collapsed' : 'open');
	};

	/* ---------------------------------------------------------- toasts */
	window.dfsToast = function (message, variant) {
		variant = variant || 'info';
		var stack = document.getElementById('dfs-toasts');
		if (!stack) { return; }
		var icons = { success: 'check-circle-fill', danger: 'exclamation-octagon-fill', warning: 'exclamation-triangle-fill', info: 'info-circle-fill' };
		var el = document.createElement('div');
		el.className = 'dfs-toast is-' + variant;
		el.setAttribute('role', 'status');
		var icon = document.createElement('i');
		icon.className = 'bi bi-' + (icons[variant] || icons.info);
		var txt = document.createElement('span');
		txt.textContent = message;
		var close = document.createElement('button');
		close.type = 'button';
		close.className = 'dfs-toast-close';
		close.setAttribute('aria-label', 'Dismiss');
		close.innerHTML = '&times;';
		close.addEventListener('click', function () { el.remove(); });
		el.appendChild(icon);
		el.appendChild(txt);
		el.appendChild(close);
		stack.appendChild(el);
		setTimeout(function () {
			el.classList.add('is-leaving');
			setTimeout(function () { el.remove(); }, 220);
		}, 4200);
	};

	/* ---------------------------------------------------------- confirm modals */
	function initModals(root) {
		$$('.show-modal', root).forEach(function (el) {
			if (el.dataset.dfsBound) { return; }
			el.dataset.dfsBound = '1';
			el.addEventListener('click', function (e) {
				e.preventDefault();
				var id = el.getAttribute('data-modal-id') || 'main';
				var modalEl = document.getElementById(id + 'Modal');
				if (!modalEl || !window.bootstrap) {
					if (el.tagName === 'A' && confirm('Are you sure?')) { window.location = el.href; }
					return;
				}
				var param = el.getAttribute('data-modal-param');
				if (param) {
					param.split(',').slice(0, 9).forEach(function (value, i) {
						$$('span.modalP' + (i + 1), modalEl).forEach(function (s) { s.textContent = value; });
					});
				}
				var ok = $('.modalOKButton', modalEl);
				if (ok) { ok._dfsOrigin = el; }
				bootstrap.Modal.getOrCreateInstance(modalEl).show();
			});
		});
		$$('.modalOKButton', root).forEach(function (btn) {
			if (btn.dataset.dfsBound) { return; }
			btn.dataset.dfsBound = '1';
			btn.addEventListener('click', function (e) {
				e.preventDefault();
				var origin = btn._dfsOrigin;
				if (!origin) { return; }
				if (origin.tagName === 'A') {
					window.location = origin.getAttribute('href');
				} else {
					var hidden = origin.nextElementSibling;
					if (hidden && hidden.tagName === 'INPUT' && hidden.type === 'hidden') { hidden.value = 1; }
					var form = origin.closest('form');
					if (form) { form.submit(); }
				}
			});
		});
	}

	/* ---------------------------------------------------------- clickable rows / cards */
	function initClickable(root) {
		$$('[data-href]', root).forEach(function (el) {
			if (el.dataset.dfsBound) { return; }
			el.dataset.dfsBound = '1';
			el.addEventListener('click', function (e) {
				if (e.target.closest('a, button, input, select, label, .dropdown-menu, .form-check-input')) { return; }
				window.location = el.getAttribute('data-href');
			});
		});
	}

	/* ---------------------------------------------------------- password visibility toggles */
	function initPasswordToggles(root) {
		$$('.pw-toggle', root).forEach(function (btn) {
			if (btn.dataset.dfsBound) { return; }
			btn.dataset.dfsBound = '1';
			btn.addEventListener('click', function () {
				var input = document.getElementById(btn.getAttribute('data-target'));
				if (!input) { return; }
				var icon = $('i', btn);
				if (input.type === 'password') {
					input.type = 'text';
					if (icon) { icon.className = 'bi bi-eye-slash'; }
				} else {
					input.type = 'password';
					if (icon) { icon.className = 'bi bi-eye'; }
				}
			});
		});
	}

	/* ---------------------------------------------------------- AJAX single & all checks */
	function getServerCsrf() {
		var holder = $('[data-server-csrf]');
		return holder ? holder.getAttribute('data-server-csrf') : '';
	}

	function initSingleChecks(root) {
		$$('.js-check-one', root).forEach(function (btn) {
			if (btn.dataset.dfsCheckBound) { return; }
			btn.dataset.dfsCheckBound = '1';
			btn.addEventListener('click', function (e) {
				e.preventDefault();
				e.stopPropagation();
				var id = btn.getAttribute('data-server-id');
				var csrf = getServerCsrf();
				if (!id || !csrf) { return; }
				var icon = $('i', btn);
				btn.disabled = true;
				if (icon) { icon.classList.add('dfs-spin'); }
				var body = new URLSearchParams();
				body.set('action', 'check');
				body.set('id', id);
				body.set('csrf', csrf);
				fetch('index.php?xhr=1&mod=server&action=check&id=' + encodeURIComponent(id), {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded' },
					body: body.toString()
				}).then(function (r) { return r.json(); })
				.then(function (res) {
					if (!res.ok) {
						window.dfsToast(res.error || 'Check failed', 'danger');
						return;
					}
					var statusWord = res.status === 'on' ? 'online' : (res.status === 'warning' ? 'warning' : 'offline');
					var variant = res.status === 'on' ? 'success' : (res.status === 'warning' ? 'warning' : 'danger');
					window.dfsToast(res.label + ' is ' + statusWord + ' (' + res.rtime_ms + ' ms)', variant);
					if (btn.getAttribute('data-reload') === '1') {
						setTimeout(function () { window.location.reload(); }, 400);
						return;
					}
					// Update card or row in place
					var card = btn.closest('.monitor-card');
					if (card) {
						card.classList.remove('is-up', 'is-warn', 'is-down');
						card.classList.add(res.status_class);
						var dot = $('.dot', card);
						if (dot) { dot.className = 'dot ' + res.status_class; }
						var lat = $('.mc-latency', card);
						if (lat) { lat.textContent = res.status !== 'off' ? res.rtime_ms + ' ms' : '—'; }
						var lc = $('.mc-last-check', card);
						if (lc) { lc.innerHTML = '<i class="bi bi-clock-history"></i>' + res.last_check_nice; }
					}
					var tr = btn.closest('tr');
					if (tr) {
						var trDot = $('.dot', tr);
						if (trDot) { trDot.className = 'dot ' + res.status_class; }
						var rt = $('.js-rtime', tr);
						if (rt) { rt.textContent = res.status !== 'off' ? res.rtime_ms + ' ms' : '—'; }
					}
				}).catch(function () {
					window.dfsToast('Network error while checking monitor', 'danger');
				}).finally(function () {
					btn.disabled = false;
					if (icon) { icon.classList.remove('dfs-spin'); }
				});
			});
		});
	}

	function initCheckAll() {
		$$('a[href*="mod=server_update"]').forEach(function (link) {
			if (link.dataset.dfsCheckAllBound) { return; }
			link.dataset.dfsCheckAllBound = '1';
			link.addEventListener('click', function (e) {
				e.preventDefault();
				var href = link.getAttribute('href');
				var sep = href.indexOf('?') !== -1 ? '&' : '?';
				var icon = $('i', link);
				if (link.dataset.dfsBusy === '1') { return; }
				link.dataset.dfsBusy = '1';
				if (icon) { icon.classList.add('dfs-spin'); }
				window.dfsToast('Running checks on all active monitors…', 'info');
				fetch(href + sep + 'xhr=1', {
					credentials: 'same-origin',
					headers: { 'X-Requested-With': 'XMLHttpRequest' }
				}).then(function (r) { return r.json(); })
				.then(function (res) {
					if (res && res.ok) {
						window.dfsToast('Checked ' + res.checked + ' monitors (' + res.online + ' up, ' + res.offline + ' down)', res.offline > 0 ? 'warning' : 'success');
						if (document.getElementById('status-board')) {
							refreshStatusBoard();
						} else if (document.getElementById('servers-scope')) {
							setTimeout(function () { window.location.reload(); }, 600);
						}
					} else {
						window.dfsToast('Update failed', 'danger');
					}
				}).catch(function () {
					window.dfsToast('Error running monitor checks', 'danger');
				}).finally(function () {
					link.dataset.dfsBusy = '0';
					if (icon) { icon.classList.remove('dfs-spin'); }
				});
			});
		});
	}

	/* ---------------------------------------------------------- status layout + xhr */
	function xhr(mod, params, method) {
		var body = new URLSearchParams();
		Object.keys(params || {}).forEach(function (k) { body.append(k, params[k]); });
		return fetch('index.php?xhr=1&mod=' + encodeURIComponent(mod), {
			method: method || 'GET',
			credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded' },
			body: method === 'POST' ? body.toString() : undefined
		});
	}
	window.psm_xhr = xhr;

	window.psm_setLayout = function (layout) {
		layout = parseInt(layout, 10) || 0;
		var grid = $('#flow-layout'), list = $('#list-layout');
		if (grid) { grid.hidden = !!layout; }
		if (list) { list.hidden = !layout; }
		var b = $('#block-layout'), t = $('#table-layout');
		if (b) { b.classList.toggle('active', !layout); }
		if (t) { t.classList.toggle('active', !!layout); }
	};
	window.psm_saveLayout = function (layout) {
		window.psm_setLayout(layout);
		var csrf = $('input[name=csrf]');
		xhr('server_status', { action: 'saveLayout', csrf: csrf ? csrf.value : '', layout: layout }, 'POST');
	};

	function refreshStatusBoard() {
		fetch(window.location.href, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
			.then(function (r) { return r.text(); })
			.then(function (html) {
				var doc = new DOMParser().parseFromString(html, 'text/html');
				var fresh = doc.getElementById('status-board') || doc.body;
				var current = $('#status-board');
				if (fresh && current) {
					current.innerHTML = fresh.innerHTML;
					window.psm_setLayout(current.getAttribute('data-layout'));
					initClickable(current);
					initSingleChecks(current);
				}
			})
			.catch(function () { /* keep last state */ });
	}

	function initStatusRefresh() {
		var content = $('#status-board');
		if (!content) { return; }
		var seconds = parseInt(content.getAttribute('data-refresh') || '0', 10);
		window.psm_setLayout(content.getAttribute('data-layout'));
		if (seconds <= 0) { return; }
		setInterval(refreshStatusBoard, seconds * 1000);
	}

	/* ---------------------------------------------------------- server form */
	function initServerForm() {
		var type = $('#type');
		if (!type) { return; }
		var show = function (sel, on) { $$(sel).forEach(function (el) { el.hidden = !on; }); };
		var ports = $('#popular_ports'), port = $('#port');
		var methods = $('#popular_request_methods'), method = $('#request_method');

		function onPorts() {
			if (type.value !== 'service' || !ports) { return; }
			var v = ports.value;
			if (v === 'custom') { show('.port', true); return; }
			if (port && v !== '' && v !== null) { port.value = v; }
			show('.port', false);
		}
		function onMethods() {
			if (type.value !== 'website' || !methods) { return; }
			var v = methods.value;
			if (v === 'custom') { show('.requestMethod', true); return; }
			if (method) { method.value = v; }
			show('.requestMethod', false);
		}
		function onType() {
			show('.types', false);
			if (type.value === 'website') { show('.typeWebsite', true); onMethods(); }
			else if (type.value === 'service') { show('.typeService', true); onPorts(); }
		}
		type.addEventListener('change', onType);
		if (ports) { ports.addEventListener('change', onPorts); }
		if (methods) { methods.addEventListener('change', onMethods); }
		onType();
	}

	/* ---------------------------------------------------------- table search + status filter pills */
	function applyScopeFilters(scope) {
		var input = $('.search_input', scope);
		var term = input ? input.value.trim().toLowerCase() : '';
		var activePill = $('.filter-pill.active', scope);
		var state = activePill ? activePill.getAttribute('data-filter') : 'all';
		var kbd = $('.search-kbd', scope);
		var count = $('.search-count', scope);
		if (kbd) { kbd.style.display = term ? 'none' : ''; }

		var activePane = $('.tab-pane.active', scope) || scope;
		var visible = 0;
		$$('table tbody tr:not(.no-result)', activePane).forEach(function (tr) {
			var rowState = tr.getAttribute('data-state') || 'all';
			var stateMatch = (state === 'all' || rowState === state);
			var textMatch = !term || tr.textContent.toLowerCase().indexOf(term) !== -1;
			var hit = stateMatch && textMatch;
			tr.hidden = !hit;
			if (hit) { visible++; }
		});
		$$('.no-result', activePane).forEach(function (el) { el.style.display = visible === 0 ? 'table-row' : 'none'; });
		if (count) { count.textContent = term ? visible : ''; }
	}

	function initSearch() {
		$$('[data-search-scope]').forEach(function (scope) {
			var input = $('.search_input', scope);
			if (input) {
				input.addEventListener('input', function () { applyScopeFilters(scope); });
			}
			$$('.filter-pill', scope).forEach(function (pill) {
				pill.addEventListener('click', function () {
					$$('.filter-pill', scope).forEach(function (p) { p.classList.remove('active'); });
					pill.classList.add('active');
					applyScopeFilters(scope);
				});
			});
			$$('[data-bs-toggle="tab"]', scope).forEach(function (tab) {
				tab.addEventListener('shown.bs.tab', function () { applyScopeFilters(scope); });
			});
		});

		// Global '/' keyboard shortcut to focus search box
		document.addEventListener('keydown', function (e) {
			if (e.key === '/' && !e.ctrlKey && !e.metaKey && !e.altKey) {
				var tag = (document.activeElement && document.activeElement.tagName) || '';
				if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (document.activeElement && document.activeElement.isContentEditable)) {
					return;
				}
				var searchInput = $('.search_input');
				if (searchInput) {
					e.preventDefault();
					searchInput.focus();
				}
			}
		});
	}

	/* ---------------------------------------------------------- bulk actions toolbar */
	function initBulkActions() {
		var form = document.getElementById('bulk-servers-form');
		if (!form) { return; }
		var selectAll = document.getElementById('bulk-select-all');
		var toolbar = document.getElementById('bulk-toolbar');
		var countEl = document.getElementById('bulk-count');
		var actionInput = document.getElementById('bulk-action-input');

		function update() {
			var checked = $$('.js-bulk-check:checked', form);
			countEl.textContent = checked.length;
			toolbar.hidden = checked.length === 0;
			var all = $$('.js-bulk-check', form);
			if (selectAll) {
				selectAll.checked = all.length > 0 && checked.length === all.length;
				selectAll.indeterminate = checked.length > 0 && checked.length < all.length;
			}
		}
		if (selectAll) {
			selectAll.addEventListener('change', function () {
				$$('.js-bulk-check', form).forEach(function (cb) {
					var tr = cb.closest('tr');
					if (tr && tr.hidden) { return; }
					cb.checked = selectAll.checked;
				});
				update();
			});
		}
		$$('.js-bulk-check', form).forEach(function (cb) {
			cb.addEventListener('change', update);
		});
		$$('.js-bulk-btn', form).forEach(function (btn) {
			btn.addEventListener('click', function () {
				var act = btn.getAttribute('data-bulk');
				if (act === 'delete') {
					var n = $$('.js-bulk-check:checked', form).length;
					if (!confirm('Delete ' + n + ' selected monitor(s) and all their history?')) { return; }
				}
				actionInput.value = act;
				form.submit();
			});
		});
	}

	/* ---------------------------------------------------------- multi-selects */
	function initTomSelect() {
		if (!window.TomSelect) { return; }
		$$('select.ts-multi').forEach(function (el) {
			new TomSelect(el, {
				plugins: ['remove_button', 'checkbox_options'],
				placeholder: el.getAttribute('data-placeholder') || '',
				hidePlaceholder: true,
				maxOptions: null
			});
		});
	}

	/* ---------------------------------------------------------- tabs: keep active tab in hash */
	function initTabs() {
		var hash = window.location.hash;
		if (hash && window.bootstrap) {
			var trigger = $('[data-bs-toggle="tab"][href="' + hash + '"]');
			if (trigger) { bootstrap.Tab.getOrCreateInstance(trigger).show(); }
		}
		$$('[data-bs-toggle="tab"]').forEach(function (t) {
			t.addEventListener('shown.bs.tab', function () { history.replaceState(null, '', t.getAttribute('href')); });
		});
	}

	/* ---------------------------------------------------------- legacy SW cleanup */
	if ('serviceWorker' in navigator) {
		navigator.serviceWorker.getRegistrations().then(function (regs) { regs.forEach(function (r) { r.unregister(); }); }).catch(function () {});
	}

	document.addEventListener('DOMContentLoaded', function () {
		initModals(document);
		initClickable(document);
		initPasswordToggles(document);
		initSingleChecks(document);
		initCheckAll();
		initServerForm();
		initSearch();
		initBulkActions();
		initTomSelect();
		initTabs();
		initStatusRefresh();
		$$('[data-bs-toggle="tooltip"]').forEach(function (el) { if (window.bootstrap) { new bootstrap.Tooltip(el); } });
		var autofocus = $('#label');
		if (autofocus && !document.activeElement.matches('input')) { autofocus.focus(); }
	});
})();
