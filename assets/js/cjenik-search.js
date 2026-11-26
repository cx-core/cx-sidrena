(function () {
	'use strict';

	if (!document.querySelectorAll) {
		return;
	}

	function matches(row, q) {
		return !q || (row.getAttribute('data-search') || '').indexOf(q) !== -1;
	}

	function pageList(total, current) {
		var list = [];
		var n;
		if (total <= 9) {
			for (n = 1; n <= total; n++) {
				list.push(n);
			}
			return list;
		}
		var keep = {};
		keep[1] = true;
		keep[total] = true;
		for (n = current - 2; n <= current + 2; n++) {
			if (n >= 1 && n <= total) {
				keep[n] = true;
			}
		}
		var nums = [];
		for (n = 1; n <= total; n++) {
			if (keep[n]) {
				nums.push(n);
			}
		}
		var prev = 0;
		for (n = 0; n < nums.length; n++) {
			if (prev && nums[n] - prev > 1) {
				list.push(0);
			}
			list.push(nums[n]);
			prev = nums[n];
		}
		return list;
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
			var btn = document.createElement('button');
			btn.type = 'button';
			btn.className = 'cjenik-page' + (num === g.page ? ' is-current' : '');
			btn.textContent = String(num);
			if (num === g.page) {
				btn.setAttribute('aria-current', 'page');
			}
			btn.addEventListener('click', function () {
				g.page = num;
				render(false);
				var to = firstShown(g.wraps);
				if (to && to.scrollIntoView) {
					to.scrollIntoView(true);
				}
			});
			g.pager.appendChild(btn);
		}

		function renderGroup(g, q, resetPage) {
			var matched = [];
			var i;
			if (resetPage) {
				g.page = 1;
			}
			for (i = 0; i < g.rows.length; i++) {
				if (matches(g.rows[i], q)) {
					matched.push(g.rows[i]);
				} else {
					g.rows[i].hidden = true;
				}
			}
			if (!g.pager) {
				for (i = 0; i < matched.length; i++) {
					matched[i].hidden = false;
				}
				return matched.length;
			}
			var pages = Math.ceil(matched.length / g.size);
			if (pages < 1) {
				pages = 1;
			}
			if (g.page > pages) {
				g.page = pages;
			}
			var start = (g.page - 1) * g.size;
			var end = start + g.size;
			for (i = 0; i < matched.length; i++) {
				matched[i].hidden = i < start || i >= end;
			}
			g.pager.innerHTML = '';
			if (pages <= 1) {
				g.pager.hidden = true;
				return matched.length;
			}
			g.pager.hidden = false;
			var items = pageList(pages, g.page);
			for (i = 0; i < items.length; i++) {
				if (items[i] === 0) {
					var gap = document.createElement('span');
					gap.className = 'cjenik-page-gap';
					gap.textContent = '\u2026';
					gap.setAttribute('aria-hidden', 'true');
					g.pager.appendChild(gap);
				} else {
					addButton(g, items[i]);
				}
			}
			return matched.length;
		}

		function render(resetPage) {
			var q = (input.value || '').toLowerCase().trim();
			var shown = 0;
			var i;
			var j;
			for (i = 0; i < groups.length; i++) {
				shown += renderGroup(groups[i], q, resetPage);
			}
			for (i = 0; i < upitRows.length; i++) {
				var showUpit = matches(upitRows[i], q);
				upitRows[i].hidden = !showUpit;
				if (showUpit) {
					shown++;
				}
			}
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
		render(false);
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
