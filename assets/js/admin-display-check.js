(function () {
	'use strict';

	var C = window.cxDisplayCheck;
	var screen = document.getElementById('cx-status');
	if (!C || !screen) {
		return;
	}
	var LOAD_TIMEOUT = 25000;
	var SETTLE = 1500;
	var REVEAL = 1000;
	var TOP = 80;
	var measuring = false;

	var byId = function (id) {
		return document.getElementById(id);
	};
	var show = function (el, on) {
		if (el) {
			el.hidden = !on;
		}
	};
	var node = function (tag, cls, text) {
		var n = document.createElement(tag);
		n.className = cls;
		if (text !== undefined) {
			n.textContent = text;
		}
		return n;
	};

	var inSight = function (el) {
		if (!el || !el.isConnected) {
			return false;
		}
		var win = el.ownerDocument.defaultView;
		var r = el.getBoundingClientRect();
		if (r.width < 1 || r.height < 1) {
			return false;
		}
		if (r.right + win.scrollX <= 0 || r.bottom + win.scrollY <= 0) {
			return false;
		}
		var cs = win.getComputedStyle(el);
		if (cs.visibility === 'hidden' || cs.visibility === 'collapse') {
			return false;
		}
		for (var e = el; e && e.nodeType === 1; e = e.parentElement) {
			var s = win.getComputedStyle(e);
			if (s.display === 'none' || parseFloat(s.opacity) === 0) {
				return false;
			}
		}
		return true;
	};

	var LISTS = '.products, .related, .upsells, .cross-sells, .wc-block-product-template, .wp-block-woocommerce-product-collection,'
		+ ' .wc-block-grid, .wc-block-mini-cart, .woocommerce-mini-cart, .widget, .wp-block-woocommerce-related-products';
	var own = function (doc, sel) {
		return Array.prototype.slice.call(doc.querySelectorAll(sel)).filter(function (el) {
			return !el.closest(LISTS);
		});
	};

	var boxed = function (els) {
		for (var i = 0; i < els.length; i++) {
			var r = els[i].getBoundingClientRect();
			if (r.width >= 1 && r.height >= 1) {
				return els[i];
			}
		}
		return null;
	};

	var inView = function (el) {
		var r = el.getBoundingClientRect();
		var h = Math.min(el.ownerDocument.defaultView.innerHeight, window.innerHeight);
		return r.top >= 0 && r.bottom <= h;
	};

	var bring = function (el) {
		return new Promise(function (resolve) {
			if (el) {
				var win = el.ownerDocument.defaultView;
				win.scrollTo(win.scrollX, Math.max(0, win.scrollY + el.getBoundingClientRect().top - TOP));
			}
			setTimeout(resolve, REVEAL);
		});
	};

	var words = function (s) {
		return String(s || '').replace(/\s+/g, ' ').trim().toLowerCase();
	};

	var place = function (a) {
		try {
			var u = new URL(a.getAttribute('href'), a.ownerDocument.baseURI);
			var q = u.searchParams.get('sidrena_cijena_cjenik');
			return u.host + u.pathname.replace(/\/+$/, '') + (q !== null ? '?' + q : '');
		} catch (e) {
			return '';
		}
	};

	var cjenikTwice = function (doc) {
		var ours = doc.querySelector('.cx-sidrena-cjenik-link a[href]');
		if (!ours) {
			return false;
		}
		var said = words(ours.textContent);
		var where = place(ours);
		return Array.prototype.some.call(doc.querySelectorAll('a[href]'), function (a) {
			if (a.closest('.cx-sidrena-cjenik-link')) {
				return false;
			}
			return (said !== '' && words(a.textContent) === said) || (where !== '' && place(a) === where);
		});
	};

	var measure = function (doc) {
		var lines = own(doc, '.sidrena-cijena');
		var out = { found: lines.length > 0, line: false, caption: false, struck: null, cjenik: cjenikTwice(doc) };
		return bring(boxed(lines))
			.then(function () {
				out.line = lines.some(function (l) {
					var amount = l.querySelector('.sidrena-cijena__amount .woocommerce-Price-amount') || l.querySelector('.sidrena-cijena__amount');
					return inSight(l) && inSight(amount);
				});
				var cap = boxed(own(doc, '.bazna-najniza30'));
				return cap && !inView(cap) ? bring(cap) : null;
			})
			.then(function () {
				var caps = own(doc, '.bazna-najniza30').filter(inSight);
				caps.forEach(function (c) {
					var del = c.parentElement ? c.parentElement.querySelector('del') : null;
					if (del) {
						out.struck = out.struck === true || inSight(del);
					}
				});
				out.caption = caps.length > 0;
				return out;
			});
	};

	var loadAt = function (width) {
		return new Promise(function (resolve) {
			var frame = document.createElement('iframe');
			frame.className = 'cx-display__frame';
			frame.setAttribute('aria-hidden', 'true');
			frame.setAttribute('tabindex', '-1');
			frame.setAttribute('sandbox', 'allow-scripts allow-same-origin');
			frame.style.width = width + 'px';
			var ended = false;
			var finish = function (out) {
				if (ended) {
					return;
				}
				ended = true;
				clearTimeout(timer);
				frame.remove();
				resolve(out);
			};
			var timer = setTimeout(function () {
				finish({ error: 'timeout' });
			}, LOAD_TIMEOUT);
			frame.addEventListener('load', function () {
				var doc = null;
				try {
					doc = frame.contentDocument;
				} catch (e) {
					doc = null;
				}
				if (!doc || !doc.body || doc.URL === 'about:blank') {
					finish({ error: 'blocked' });
					return;
				}
				var cls = doc.body.classList;
				if (!cls.contains('single-product') && !cls.contains('postid-' + C.product) && !doc.getElementById('product-' + C.product)) {
					finish({ error: 'not_product' });
					return;
				}
				setTimeout(function () {
					var m;
					try {
						m = measure(doc);
					} catch (e) {
						m = Promise.reject(e);
					}
					m.then(finish, function () {
						finish({ error: 'other' });
					});
				}, SETTLE);
			});
			frame.src = C.url;
			document.body.appendChild(frame);
		});
	};

	var store = function (state, widths, reason) {
		var body = new URLSearchParams();
		body.set('action', 'cx_sidrena_display_seen');
		body.set('nonce', C.nonce);
		body.set('state', state);
		body.set('widths', JSON.stringify(widths));
		body.set('reason', reason || '');
		return fetch(C.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) {
			return r.json();
		});
	};

	var render = function (res) {
		var row = byId('cx-row-display');
		if (row) {
			var t = document.createElement('template');
			t.innerHTML = res.row || '<div id="cx-row-display" hidden></div>';
			row.replaceWith(t.content.firstElementChild || node('div', ''));
		}
		var card = byId('cx-card');
		if (card && res.card) {
			var c = document.createElement('template');
			c.innerHTML = res.card;
			if (c.content.firstElementChild) {
				card.replaceWith(c.content.firstElementChild);
			}
		}
		var twice = byId('cx-row-x-cjenik');
		if (twice) {
			twice.remove();
		}
		var five = byId('cx-row-display');
		if (five && res.cjenik) {
			var k = document.createElement('template');
			k.innerHTML = res.cjenik;
			if (k.content.firstElementChild) {
				five.parentNode.insertBefore(k.content.firstElementChild, five.nextSibling);
			}
		}
	};

	var busyRow = function () {
		var row = byId('cx-row-display');
		if (!row) {
			return null;
		}
		var before = row.cloneNode(true);
		var lab = node('div', 'cx-row__lab');
		lab.appendChild(node('span', 'cx-row__title', C.t.title));
		lab.appendChild(node('span', 'cx-row__desc', C.t.checking));
		row.textContent = '';
		row.hidden = false;
		row.className = 'cx-row cx-row--busy';
		row.setAttribute('data-level', 'busy');
		row.setAttribute('aria-busy', 'true');
		var ic = node('span', 'cx-row__ic', '…');
		ic.setAttribute('aria-hidden', 'true');
		row.appendChild(ic);
		row.appendChild(lab);
		row.appendChild(node('div', 'cx-row__ctl'));
		return before;
	};

	var busyCard = function (on) {
		var card = byId('cx-card');
		var btns = card ? card.querySelectorAll('.cx-display__again') : [];
		Array.prototype.forEach.call(btns, function (b) {
			if (on && !b.hasAttribute('data-cx-label')) {
				b.setAttribute('data-cx-label', b.textContent);
				b.textContent = C.t.checking;
				b.disabled = true;
				b.setAttribute('aria-busy', 'true');
			} else if (!on && b.hasAttribute('data-cx-label')) {
				b.textContent = b.getAttribute('data-cx-label');
				b.removeAttribute('data-cx-label');
				b.disabled = false;
				b.removeAttribute('aria-busy');
			}
		});
	};

	var run = function () {
		if (measuring) {
			return;
		}
		measuring = true;
		var before = busyRow();
		busyCard(true);
		var same = false;
		try {
			same = new URL(C.url, window.location.href).origin === window.location.origin;
		} catch (e) {
			same = false;
		}
		var widths = {};
		var reason = '';
		var chain = Promise.resolve();
		if (!same) {
			reason = 'other_origin';
		} else {
			C.widths.forEach(function (w) {
				chain = chain.then(function () {
					if (reason) {
						return null;
					}
					return loadAt(w).then(function (out) {
						if (out.error) {
							reason = out.error;
						} else {
							widths[w] = out;
						}
					});
				});
			});
		}
		chain
			.then(function () {
				return store(reason ? 'unchecked' : 'checked', reason ? {} : widths, reason);
			})
			.then(function (r) {
				if (!r || !r.success) {
					throw new Error('not stored');
				}
				render(r.data);
			})
			.catch(function () {
				var row = byId('cx-row-display');
				if (row && before) {
					row.replaceWith(before);
				}
			})
			.then(function () {
				busyCard(false);
				measuring = false;
			});
	};

	screen.addEventListener('click', function (e) {
		if (e.target.closest('.cx-display__again')) {
			run();
		}
	});
	if (C.due) {
		run();
	}
})();
