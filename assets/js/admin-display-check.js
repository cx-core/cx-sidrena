(function () {
	'use strict';

	var C = window.cxDisplayCheck;
	var box = document.getElementById('cx-display');
	if (!C || !box) {
		return;
	}
	var LOAD_TIMEOUT = 25000;
	var SETTLE = 1500;
	var REVEAL = 1000;
	var TOP = 80;
	var running = false;

	var byId = function (id) {
		return document.getElementById(id);
	};
	var show = function (el, on) {
		if (el) {
			el.hidden = !on;
		}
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

	var measure = function (doc) {
		var lines = own(doc, '.sidrena-cijena');
		var out = { found: lines.length > 0, line: false, caption: false, struck: null };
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
			var done = false;
			var finish = function (out) {
				if (done) {
					return;
				}
				done = true;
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
		var missed = res.missed || [];
		show(byId('cx-display-bad'), missed.length > 0);
		show(byId('cx-display-unchecked'), res.state === 'unchecked');
		show(byId('cx-display-ok'), !!res.seen);
		show(byId('cx-status-all-set'), missed.length === 0);
		var where = box.querySelector('.cx-display__where');
		if (where) {
			where.textContent = res.where || '';
		}
		var link = box.querySelector('.cx-display__product');
		if (link && res.url) {
			link.href = res.url;
		}
		box.setAttribute('data-state', res.state);
	};

	var run = function () {
		if (running) {
			return;
		}
		running = true;
		show(byId('cx-display-checking'), true);
		show(byId('cx-display-unchecked'), false);
		show(byId('cx-display-ok'), false);
		box.setAttribute('data-state', 'checking');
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
				if (r && r.success) {
					render(r.data);
				}
			})
			.catch(function () {
			})
			.then(function () {
				running = false;
				show(byId('cx-display-checking'), false);
				if (box.getAttribute('data-state') === 'checking') {
					box.setAttribute('data-state', 'none');
				}
			});
	};

	Array.prototype.slice.call(box.querySelectorAll('.cx-display__again')).forEach(function (b) {
		b.addEventListener('click', run);
	});
	if (C.due) {
		run();
	}
})();
