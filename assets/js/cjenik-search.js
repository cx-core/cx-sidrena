(function () {
	'use strict';

	if (!document.querySelectorAll) {
		return;
	}

	function matches(tr, query) {
		if (!query) {
			return true;
		}
		return String(tr.getAttribute('data-search') || '').indexOf(query) > -1;
	}

	function pageList(count, open) {
		var shown = [];
		var before = 0;
		for (var page = 1; page <= count; page++) {
			if (count > 9 && page !== 1 && page !== count && Math.abs(page - open) > 2) {
				continue;
			}
			if (before && page > before + 1) {
				shown.push(0);
			}
			shown.push(page);
			before = page;
		}
		return shown;
	}

	function groupsOf(root) {
		var parts = root.querySelectorAll('.cjenik-table, .cjenik-pager');
		var groups = [];
		var open = null;
		var i;
		var j;
		for (i = 0; i < parts.length; i++) {
			var part = parts[i];
			if (part.classList && part.classList.contains('cjenik-pager')) {
				if (open) {
					var size = parseInt(part.getAttribute('data-page-size'), 10);
					open.pager = part;
					open.size = size > 0 ? size : 200;
					groups.push(open);
					open = null;
				}
				continue;
			}
			if (!open) {
				open = { rows: [], wraps: [], pager: null, size: 0, page: 1 };
			}
			var wrap = part.closest ? part.closest('.cjenik-table-wrap') : null;
			if (wrap) {
				open.wraps.push(wrap);
			}
			var rows = part.querySelectorAll('tbody tr');
			for (j = 0; j < rows.length; j++) {
				open.rows.push(rows[j]);
			}
		}
		if (open) {
			groups.push(open);
		}
		return groups;
	}

	function tablesOf(root) {
		var found = root.querySelectorAll('.cjenik-table, .cjenik-upit');
		var list = [];
		var i;
		var j;
		for (i = 0; i < found.length; i++) {
			var table = found[i];
			var parts = [];
			var wrap = table.closest ? table.closest('.cjenik-table-wrap') : null;
			if (wrap) {
				parts.push(wrap);
			}
			var heads = [];
			var cls = ' ' + table.className + ' ';
			if (cls.indexOf(' cjenik-upit ') !== -1) {
				heads = root.querySelectorAll('.cjenik-upit-title, .cjenik-upit-note');
			} else if (cls.indexOf(' cjenik-table--usluge ') !== -1) {
				heads = root.querySelectorAll('.cjenik-usluge-title');
			}
			for (j = 0; j < heads.length; j++) {
				parts.push(heads[j]);
			}
			list.push({ rows: table.querySelectorAll('tbody tr'), parts: parts });
		}
		return list;
	}

	function firstShown(list) {
		for (var i = 0; i < list.length; i++) {
			if (!list[i].hidden) {
				return list[i];
			}
		}
		return null;
	}

	function bind(root) {
		if (root.getAttribute('data-cjenik-search') === '1') {
			return;
		}
		var input = root.querySelector('.cjenik-filter');
		if (!input) {
			return;
		}
		root.setAttribute('data-cjenik-search', '1');
		var groups = groupsOf(root);
		var tables = tablesOf(root);
		var upitRows = root.querySelectorAll('.cjenik-upit tbody tr');
		var empty = root.querySelector('.cjenik-empty-filter');

		function addButton(g, num) {
			var open = g.page === num;
			var button = document.createElement('button');
			button.type = 'button';
			button.className = open ? 'cjenik-page is-current' : 'cjenik-page';
			button.textContent = '' + num;
			if (open) {
				button.setAttribute('aria-current', 'page');
			}
			button.addEventListener('click', function () {
				g.page = num;
				render();
				var top = firstShown(g.wraps);
				if (top && top.scrollIntoView) {
					top.scrollIntoView(true);
				}
			});
			g.pager.appendChild(button);
		}

		function renderGroup(g, q, fromSearch) {
			var found = [];
			var r;
			if (fromSearch) {
				g.page = 1;
			}
			for (r = 0; r < g.rows.length; r++) {
				if (!matches(g.rows[r], q)) {
					g.rows[r].hidden = true;
				} else {
					found.push(g.rows[r]);
				}
			}
			if (!g.pager) {
				found.forEach(function (tr) {
					tr.hidden = false;
				});
				return found.length;
			}
			var pages = Math.max(1, Math.ceil(found.length / g.size));
			g.page = Math.min(g.page, pages);
			var from = g.size * (g.page - 1);
			found.forEach(function (tr, k) {
				tr.hidden = k < from || k >= from + g.size;
			});
			g.pager.innerHTML = '';
			g.pager.hidden = pages < 2;
			if (!g.pager.hidden) {
				pageList(pages, g.page).forEach(function (num) {
					if (num) {
						addButton(g, num);
						return;
					}
					var dots = document.createElement('span');
					dots.className = 'cjenik-page-gap';
					dots.setAttribute('aria-hidden', 'true');
					dots.textContent = '\u2026';
					g.pager.appendChild(dots);
				});
			}
			return found.length;
		}

		function render(fromSearch) {
			var q = input.value ? input.value.toLowerCase().trim() : '';
			var shown = 0;
			var i;
			var j;
			for (i = 0; i < groups.length; i++) {
				shown += renderGroup(groups[i], q, fromSearch);
			}
			Array.prototype.forEach.call(upitRows, function (tr) {
				tr.hidden = !matches(tr, q);
				shown += tr.hidden ? 0 : 1;
			});
			for (i = 0; i < tables.length; i++) {
				var hit = !q;
				for (j = 0; j < tables[i].rows.length && !hit; j++) {
					hit = matches(tables[i].rows[j], q);
				}
				for (j = 0; j < tables[i].parts.length; j++) {
					tables[i].parts[j].hidden = !hit;
				}
			}
			if (empty) {
				empty.hidden = shown !== 0;
			}
		}

		input.addEventListener('input', function () {
			render(true);
		});
		render();
	}

	function bindAll() {
		var roots = document.querySelectorAll('.sidrena-cjenik');
		for (var i = 0; i < roots.length; i++) {
			bind(roots[i]);
		}
	}

	bindAll();
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', bindAll);
	}
})();
