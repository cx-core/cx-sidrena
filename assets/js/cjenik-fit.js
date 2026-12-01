(function () {
	'use strict';

	if (!window.matchMedia || !document.querySelectorAll || !document.documentElement.classList) {
		return;
	}
	var FIT = 'cjenik-fit';
	var CARDS = 'cjenik-cards';
	var phone = window.matchMedia('(max-width: 720px)');
	var tables = Array.prototype.slice.call(document.querySelectorAll('.sidrena-cjenik .cjenik-table, .sidrena-cjenik .cjenik-upit'));
	if (!tables.length) {
		return;
	}

	var width = function () {
		return window.innerWidth + 'x' + document.documentElement.clientWidth;
	};
	var measured = '';

	var shown = [];
	var collect = function () {
		shown = [];
		tables.forEach(function (table) {
			var body = table.tBodies && table.tBodies[0];
			for (var i = 0; body && i < body.rows.length; i++) {
				if (!body.rows[i].hidden) {
					shown.push(body.rows[i]);
				}
			}
		});
	};
	var reader = function () {
		var lo = 0;
		var hi = shown.length - 1;
		var found = -1;
		while (lo <= hi) {
			var mid = (lo + hi) >> 1;
			if (shown[mid].getBoundingClientRect().bottom > 0) {
				found = mid;
				hi = mid - 1;
			} else {
				lo = mid + 1;
			}
		}
		if (found < 0) {
			return null;
		}
		var box = shown[found].getBoundingClientRect();
		return box.top < 1 && box.height > 0 ? { row: shown[found], top: box.top, height: box.height } : null;
	};
	var place = null;
	var corrected = null;
	var remember = function () {
		if (width() !== measured || window.pageYOffset === corrected) {
			return;
		}
		corrected = null;
		place = reader();
	};
	var layouts = function () {
		return tables.map(function (table) {
			return table.className;
		}).join('|');
	};

	var fit = function () {
		collect();
		var anchor = width() !== measured && place ? place : reader();
		measured = width();
		var before = layouts();
		tables.forEach(function (table) {
			var frame = table.parentElement;
			if (phone.matches || !frame) {
				table.classList.remove(CARDS);
				table.classList.remove(FIT);
				return;
			}
			var held = frame.style.minHeight;
			frame.style.minHeight = frame.getBoundingClientRect().height + 'px';
			table.classList.remove(CARDS);
			table.classList.add(FIT);
			if (frame.scrollWidth > frame.clientWidth) {
				table.classList.remove(FIT);
				table.classList.add(CARDS);
			}
			frame.style.minHeight = held;
		});
		var kept = false;
		if (anchor && layouts() !== before) {
			var now = anchor.row.getBoundingClientRect();
			if (now.height > 0) {
				var want = anchor.top < 0 ? anchor.top * now.height / anchor.height : anchor.top;
				if (Math.abs(now.top - want) >= 1) {
					window.scrollBy(0, now.top - want);
				}
				kept = true;
			}
		}
		if (kept) {
			place = anchor;
			corrected = window.pageYOffset;
		} else {
			place = reader();
			corrected = null;
		}
	};

	var queued = false;
	var later = function () {
		if (queued) {
			return;
		}
		queued = true;
		window.requestAnimationFrame(function () {
			queued = false;
			if (width() !== measured) {
				fit();
			}
		});
	};

	fit();
	window.addEventListener('scroll', remember, { passive: true });
	window.addEventListener('resize', later);
	window.addEventListener('load', fit);
	if (document.fonts && document.fonts.ready) {
		document.fonts.ready.then(fit);
	}
	if (window.MutationObserver) {
		var watch = new MutationObserver(fit);
		tables.forEach(function (table) {
			var body = table.tBodies && table.tBodies[0];
			if (body) {
				watch.observe(body, { attributes: true, attributeFilter: ['hidden'], subtree: true });
			}
		});
	}
})();
