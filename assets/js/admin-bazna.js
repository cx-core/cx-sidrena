(function () {
	'use strict';

	var C = window.cxBazna;
	if (!C) {
		return;
	}
	var T = C.t;
	var sprintf = function (fmt) {
		var args = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		return String(fmt).replace(/%(\d+\$)?([sd])/g, function (m, pos) {
			var v = pos ? args[parseInt(pos, 10) - 1] : args[i++];
			return String(v === undefined ? '' : v);
		});
	};
	var $ = function (sel, root) {
		return (root || document).querySelector(sel);
	};
	var $$ = function (sel, root) {
		return Array.prototype.slice.call((root || document).querySelectorAll(sel));
	};
	var sleep = function (ms) {
		return new Promise(function (r) {
			setTimeout(r, ms);
		});
	};

	function post(action, fields, nonce) {
		var body = fields instanceof FormData ? fields : new FormData();
		if (!(fields instanceof FormData)) {
			Object.keys(fields || {}).forEach(function (k) {
				body.append(k, fields[k]);
			});
		}
		body.append('action', action);
		body.append('nonce', nonce);
		return fetch(C.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) {
			return r.json().catch(function () {
				return { success: false, data: { code: 'bad_response', message: T.error } };
			});
		}).then(function (j) {
			return { ok: !!(j && j.success), data: (j && j.data) || {} };
		});
	}

	async function postRetry(action, fields, nonce, onRetry) {
		for (var i = 0; ; i++) {
			try {
				return await post(action, fields, nonce);
			} catch (e) {
				if (i >= 4) {
					throw e;
				}
				if (onRetry) {
					onRetry();
				}
				await sleep(1500 * (i + 1));
			}
		}
	}

	var fmtDate = function (d) {
		var m = /^(\d{1,2})\.(\d{1,2})\.(\d{4})\.?$/.exec(String(d || '').trim());
		return m ? parseInt(m[1], 10) + '.' + parseInt(m[2], 10) + '.' + m[3] + '.' : String(d || '');
	};
	var fmtYmd = function (ymd) {
		var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(ymd || '');
		return m ? parseInt(m[3], 10) + '.' + parseInt(m[2], 10) + '.' + m[1] + '.' : String(ymd || '');
	};
	var fmtPrice = function (a) {
		return a === null || a === undefined || a === '' ? '' : C.priceFormat.replace('%s', String(a).replace('.', C.decimal));
	};
	var el = function (tag, attrs, kids) {
		var e = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'text') {
				e.textContent = attrs[k];
			} else if (k === 'class') {
				e.className = attrs[k];
			} else {
				e.setAttribute(k, attrs[k]);
			}
		});
		(kids || []).forEach(function (k) {
			if (k !== null && k !== undefined) {
				e.appendChild(typeof k === 'string' ? document.createTextNode(k) : k);
			}
		});
		return e;
	};

	function initDates() {
		var table = $('.cx-dates__table');
		if (!table) {
			return;
		}
		var rows = $$('.cx-dates__row', table);
		var follow = function (term, value) {
			rows.forEach(function (r) {
				if (r.dataset.parent === term && r.dataset.set === '0') {
					var radio = $('input[value="' + value + '"]', r);
					if (radio) {
						radio.checked = true;
					}
					follow(r.dataset.term, value);
				}
			});
		};
		table.addEventListener('change', function (e) {
			var row = e.target.closest('.cx-dates__row');
			if (!row || e.target.type !== 'radio') {
				return;
			}
			if (row.dataset.parent) {
				row.dataset.set = '1';
				var hint = $('.cx-dates__follows', row);
				if (hint) {
					hint.hidden = true;
				}
			}
			follow(row.dataset.term, e.target.value);
		});
	}

	function initStatus() {
		var box = $('#cx-status');
		var F = T && C.fix;
		if (!box || !F) {
			return;
		}
		var notice = $('#cx-fill-notice');
		var sheet = null;
		var opener = null;

		var say = function (text, kind) {
			notice.className = 'notice inline cx-fill-notice notice-' + (kind || 'success');
			$('p', notice).textContent = text;
			notice.hidden = !text;
		};
		var focusNotice = function () {
			if (!notice.hidden) {
				notice.setAttribute('tabindex', '-1');
				notice.focus();
			}
		};
		var toast = function (text) {
			if (text && window.cxUi && window.cxUi.toast) {
				window.cxUi.toast(text);
			}
		};
		var mountPreview = function () {
			var el = $('#cx-preview-one');
			if (el && window.CxSidrenaPreview && !el.dataset.mounted) {
				el.dataset.mounted = '1';
				window.CxSidrenaPreview.mount(el, {});
			}
		};
		mountPreview();
		var refresh = async function () {
			var r = await fetch(window.location.href.split('#')[0], { credentials: 'same-origin' });
			var doc = new DOMParser().parseFromString(await r.text(), 'text/html');
			var fresh = doc.getElementById('cx-status');
			if (fresh) {
				box.innerHTML = fresh.innerHTML;
				mountPreview();
				if (nestOpen) {
					setNest(true);
				}
			}
			var pill = document.querySelector('.cx-head__pill');
			var newPill = doc.querySelector('.cx-head__pill');
			if (pill && newPill) {
				pill.replaceWith(newPill);
			} else if (pill) {
				pill.remove();
			}
			box.dataset.refreshed = String(parseInt(box.dataset.refreshed || '0', 10) + 1);
		};
		var allRows = function () {
			var node = $('#cx-fix-data');
			try {
				return node ? JSON.parse(node.textContent) : null;
			} catch (x) {
				return null;
			}
		};

		var closeSheet = function () {
			if (!sheet) {
				return;
			}
			sheet.parentNode.removeChild(sheet);
			sheet = null;
			if (opener && opener.isConnected && opener.focus) {
				opener.focus();
			}
		};
		var finish = async function (message) {
			closeSheet();
			await refresh();
			say(message || '');
			toast(message || '');
			focusNotice();
		};
		var current = null;
		var host = function () {
			return current && current.isConnected ? current : sheet;
		};
		var sheetError = function (text) {
			var h = host();
			if (!h) {
				say(text, 'error');
				return;
			}
			var e = $('.cx-fix__error', h);
			e.textContent = text;
			e.hidden = !text;
		};
		var showProgress = function (d) {
			var h = host();
			if (!h) {
				return;
			}
			var p = $('.cx-fix__progress', h);
			p.hidden = false;
			$('progress', p).max = Math.max(1, d.total);
			$('progress', p).value = d.processed;
			$('.cx-fix__count', p).textContent = d.processed + ' / ' + d.total;
		};

		var poll = async function (job, shown) {
			var bar = $('#cx-fill-progress');
			bar.hidden = false;
			bar.dataset.job = job;
			var words = $('.cx-fill-progress__text', bar);
			if (words && shown) {
				words.textContent = shown === 'regular' ? F.barRegular : shown === 'lowest' ? F.barLowest : F.barMixed;
			}
			$$('.cx-fix-all, .cx-fix__use').forEach(function (b) {
				b.disabled = true;
			});
			for (;;) {
				var res;
				try {
					res = await postRetry('cx_sidrena_status_progress', { job: job }, C.statusNonce, function () {
						say(T.retry, 'warning');
					});
				} catch (e) {
					sheetError(T.error);
					return;
				}
				if (!res.ok) {
					sheetError(res.data.message || T.error);
					return;
				}
				var d = res.data;
				bar = $('#cx-fill-progress') || bar;
				$('progress', bar).max = Math.max(1, d.total);
				$('progress', bar).value = d.processed;
				$('.cx-fill-progress__count', bar).textContent = d.processed + ' / ' + d.total;
				showProgress(d);
				if (d.finished) {
					await finish(d.message);
					return;
				}
				await sleep(1500);
			}
		};

		var write = async function (btn, ids, all, shown, label) {
			current = btn.closest('.cx-fix');
			btn.disabled = true;
			btn.textContent = F.working;
			sheetError('');
			var res;
			try {
				res = await post('cx_sidrena_status_fill', { ids: ids.join(','), all: all ? '1' : '0', shown: shown }, C.statusNonce);
			} catch (x) {
				res = { ok: false, data: { message: T.error } };
			}
			if (!res.ok) {
				btn.disabled = false;
				btn.textContent = label;
				sheetError(res.data.message || T.error);
				return;
			}
			if (res.data.finished) {
				await finish(res.data.message);
			} else {
				showProgress(res.data);
				poll(res.data.job, shown);
			}
		};

		var fixBody = function (data, ids, all, inRow) {
			var body = el('div', { class: 'cx-fix__body' });
			if (!inRow) {
				body.appendChild(el('p', { class: 'cx-fix__why' }, [F.why]));
			}
			var tableOf = function (rows, scrollClass) {
				var table = el('table', { class: 'cx-fix__table' });
				var hr = el('tr', {}, [el('th', {}, [F.product]), el('th', {}, [F.regular]), el('th', {}, [F.becomes]), el('th', {}, [''])]);
				table.appendChild(el('thead', {}, [hr]));
				var tb = el('tbody', {});
				rows.forEach(function (r) {
					var open = el('a', { href: r.edit, class: 'cx-fix__open' }, [F.open]);
					var becomes = [r.becomes];
					if (r.kind === 'lowest') {
						var at = r.becomes.indexOf(r.amount);
						becomes = at < 0 ? [el('strong', {}, [r.becomes])] : [r.becomes.slice(0, at), el('strong', {}, [r.amount]), r.becomes.slice(at + r.amount.length)];
						becomes.push(el('span', { class: 'cx-fix__note' }, [F.lowNote]));
					} else if (r.kind === 'by_hand') {
						becomes = [el('span', { class: 'cx-fix__hand' }, [r.becomes])];
					}
					var attrs = { 'data-id': String(r.id) };
					if (r.kind === 'lowest' || r.kind === 'by_hand') {
						attrs['data-kind'] = r.kind;
					}
					tb.appendChild(el('tr', attrs, [el('td', {}, [r.name]), el('td', {}, [r.regular]), el('td', {}, becomes), el('td', {}, [open])]));
				});
				table.appendChild(tb);
				return el('div', { class: scrollClass }, [table]);
			};
			var moreLine = function (text) {
				var seeAll = el('a', { href: F.seeAllUrl, class: 'cx-fix__all' }, [F.seeAll]);
				return el('p', { class: 'cx-fix__more' }, [text, ' · ', seeAll]);
			};
			var hand = data.hand || [];
			if (hand.length && !inRow) {
				body.classList.add(data.rows.length ? 'cx-fix__body--groups' : 'cx-fix__body--hand');
			}
			if (hand.length) {
				body.appendChild(el('h3', { class: 'cx-fix__group' }, [data.handTitle]));
				body.appendChild(el('p', { class: 'cx-fix__why cx-fix__why--hand' }, [F.handWhy]));
				body.appendChild(tableOf(hand, 'cx-fix__scroll cx-fix__scroll--hand'));
				if (data.handMore > 0) {
					body.appendChild(moreLine(data.handMoreText));
				}
				body.appendChild(el('p', { class: 'cx-fix__implink' }, [el('a', { href: F.importUrl }, [F.importLnk])]));
				if (data.rows.length) {
					body.appendChild(el('h3', { class: 'cx-fix__group' }, [data.clickTitle]));
				}
			}
			if (data.rows.length) {
				body.appendChild(tableOf(data.rows, 'cx-fix__scroll'));
				if (data.more > 0) {
					body.appendChild(moreLine(data.moreText));
				}
			}
			var err = el('p', { class: 'cx-fix__error', role: 'alert' });
			err.hidden = true;
			body.appendChild(err);
			if (data.rows.length) {
				var shown = data.label === 'mixed' || data.label === 'lowest' ? data.label : 'regular';
				var label = shown === 'mixed' ? F.useMixed : shown === 'lowest' ? F.useLowest : F.use;
				var use = el('button', { type: 'button', class: 'button button-primary cx-fix__use' }, [label]);
				use.addEventListener('click', function () {
					write(use, ids, all, shown, label);
				});
				var imp = inRow
					? el('a', { href: F.importUrl, class: 'cx-fix__import cx-fix__import--link' }, [shown === 'lowest' ? F.importLnk : F.changed])
					: el('a', { href: F.importUrl, class: 'button cx-fix__import' }, [shown === 'lowest' ? F.importBtn : F.import]);
				body.appendChild(el('div', { class: 'cx-fix__buttons' }, [use, imp]));
				body.appendChild(el('p', { class: 'cx-fix__consent' }, [el('span', {}, [F.consent]), ' ', el('span', { class: 'cx-fix__by' }, [F.savedWith])]));
			}
			var prog = el('div', { class: 'cx-fix__progress' }, [el('progress', { max: '1', value: '0' }), el('span', { class: 'cx-fix__count' }), el('p', {}, [F.bigNote])]);
			prog.hidden = true;
			body.appendChild(prog);
			return body;
		};

		var openSheet = function (from, data, ids, all) {
			if (!data || !data.n) {
				return;
			}
			closeSheet();
			opener = from;
			sheet = el('div', { class: 'cx-sheet cx-fix', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'cx-fix-title' });
			var boxEl = el('div', { class: 'cx-sheet__box' });
			var head = el('div', { class: 'cx-fix__head' });
			var title = el('h2', { class: 'cx-fix__title', id: 'cx-fix-title', tabindex: '-1' }, [data.title || F.title1]);
			var shut = el('button', { type: 'button', class: 'button cx-fix__close' }, [F.close]);
			shut.addEventListener('click', closeSheet);
			head.appendChild(title);
			head.appendChild(shut);
			boxEl.appendChild(head);
			var body = fixBody(data, ids, all, false);
			sheet.classList.toggle('cx-fix--groups', body.classList.contains('cx-fix__body--groups'));
			boxEl.appendChild(body);
			sheet.appendChild(boxEl);
			sheet.addEventListener('click', function (e) {
				if (e.target === sheet) {
					closeSheet();
				}
			});
			(document.querySelector('.cx-ui') || document.body).appendChild(sheet);
			if (body.classList.contains('cx-fix__body--groups')) {
				var rowsHeight = function (box, n) {
					var h = box.querySelector('thead') ? box.querySelector('thead').getBoundingClientRect().height : 0;
					var rows = box.querySelectorAll('tbody tr');
					for (var i = 0; i < Math.min(n, rows.length); i++) {
						h += rows[i].getBoundingClientRect().height;
					}
					return Math.ceil(h) + 1;
				};
				var handBox = $('.cx-fix__scroll--hand', body);
				var clickBox = $('.cx-fix__scroll:not(.cx-fix__scroll--hand)', body);
				if (handBox) {
					body.style.setProperty('--cx-hand-max', rowsHeight(handBox, 3) + 'px');
				}
				if (clickBox) {
					body.style.setProperty('--cx-click-min', rowsHeight(clickBox, 2) + 'px');
				}
			}
			title.focus();
		};

		var nestOpen = false;
		var setNest = function (on) {
			var t = $('#cx-row-bazna .cx-row__toggle');
			var n = $('#cx-attention');
			if (!t || !n) {
				nestOpen = false;
				return;
			}
			nestOpen = on;
			t.setAttribute('aria-expanded', on ? 'true' : 'false');
			n.hidden = !on;
			var holder = $('#cx-fix-nest');
			if (on && holder && !holder.firstChild) {
				var data = allRows();
				if (data && data.n) {
					holder.appendChild(fixBody(data, [], true, true));
				}
			}
		};

		document.addEventListener('keydown', function (e) {
			if (sheet && (e.key === 'Escape' || e.key === 'Esc')) {
				closeSheet();
			}
		});

		box.addEventListener('click', async function (e) {
			var tog = e.target.closest('.cx-row__toggle');
			var all = e.target.closest('.cx-fix-all');
			var keep = e.target.closest('.cx-keep-earlier');
			if (tog) {
				setNest(tog.getAttribute('aria-expanded') !== 'true');
			} else if (all && !all.disabled) {
				openSheet(all, allRows(), [], true);
			} else if (keep && !keep.disabled) {
				keep.disabled = true;
				var res = await post('cx_sidrena_two_cat_ok', { id: keep.dataset.id }, C.statusNonce).catch(function () {
					return { ok: false, data: {} };
				});
				if (!res.ok) {
					keep.disabled = false;
					say(res.data.message || T.error, 'error');
					return;
				}
				keep.closest('tr').remove();
				await refresh();
				say('');
				var head = $('#cx-attention');
				if (head) {
					head.setAttribute('tabindex', '-1');
					head.focus();
				}
			}
		});

		box.addEventListener('submit', function (e) {
			var form = e.target.closest('.cx-update-form');
			if (!form) {
				return;
			}
			if (form.dataset.busy === '1') {
				e.preventDefault();
				return;
			}
			form.dataset.busy = '1';
			box.querySelectorAll('.cx-update-now').forEach(function (b) {
				b.textContent = b.dataset.busy || b.textContent;
				b.setAttribute('aria-busy', 'true');
				b.disabled = true;
			});
		});

		var O = C.outside || {};
		var checking = false;
		box.addEventListener('click', async function (e) {
			var btn = e.target.closest('.cx-outside-check');
			if (!btn || checking) {
				return;
			}
			checking = true;
			var row = $('#cx-row-outside');
			var line = row ? $('.cx-row__desc', row) : null;
			var icon = row ? $('.cx-row__ic', row) : null;
			var was = line ? line.textContent : '';
			var wasIcon = icon ? icon.textContent : '';
			var fromCard = !!btn.closest('#cx-card');
			box.querySelectorAll('.cx-outside-check').forEach(function (b) {
				b.disabled = true;
			});
			if (line) {
				line.textContent = O.checking || '';
			}
			if (icon) {
				icon.textContent = '…';
			}
			var res = await post('cx_sidrena_status_outside', {}, C.statusNonce).catch(function () {
				return { ok: false, data: { code: 'network', message: T.error } };
			});
			var said = function (text) {
				var r = $('#cx-row-outside');
				var p = r ? $('.cx-row__said', r) : null;
				if (p) {
					p.textContent = text || '';
					p.hidden = !text;
				}
			};
			if (!res.ok) {
				if (line) {
					line.textContent = was;
				}
				if (icon) {
					icon.textContent = wasIcon;
				}
				box.querySelectorAll('.cx-outside-check').forEach(function (b) {
					b.disabled = false;
				});
				said(res.data.message || T.error);
				checking = false;
				btn.focus();
				return;
			}
			await refresh().catch(function () {});
			said(res.data.message || '');
			toast(res.data.message || '');
			var again = fromCard ? $('#cx-card .cx-outside-check') : $('#cx-row-outside .cx-outside-check');
			(again || $('#cx-row-outside .cx-outside-check') || box).focus();
			checking = false;
		});

		var running = $('#cx-fill-progress');
		if (running && running.dataset.job) {
			poll(running.dataset.job);
		}
		if (window.location.hash === '#cx-attention') {
			setNest(true);
		}
	}

	function initImport() {
		var root = $('#cx-import');
		if (null === root) {
			return;
		}
		var S = {};
		var RUN = null;
		var step = function (name) {
			return $('.cx-import__step[data-step="' + name + '"]', root);
		};
		var running = step('running');
		var runHead = $('.cx-import__running-head', running);
		var ownHead = runHead.textContent;
		var note = $('.cx-import__note', running);
		var showNote = function (text) {
			note.textContent = text || '';
			note.hidden = !text;
		};
		var showError = function (section, text, link) {
			var e = $('.cx-import__error', section);
			e.textContent = text || '';
			if (text && link) {
				e.appendChild(document.createTextNode(' '));
				e.appendChild(el('a', { href: link.href, text: link.text }));
			}
			e.hidden = !text;
		};
		var showInfo = function (text) {
			var i = $('.cx-import__info', step('confirm'));
			i.textContent = text || '';
			i.hidden = !text;
		};
		var steps = $$('[data-steps="bazne"] li', root);
		var show = function (names) {
			$$('.cx-import__step', root).forEach(function (s) {
				s.hidden = names.indexOf(s.dataset.step) < 0;
			});
			var at = names.indexOf('running') >= 0 || names.indexOf('done') >= 0 ? 3 : (names.indexOf('preview') >= 0 ? 1 : 0);
			steps.forEach(function (li, i) {
				li.classList.toggle('is-done', i < at);
				li.classList.toggle('is-on', i >= at && (at === 1 ? i <= 2 : i === at));
			});
			root.classList.toggle('is-running', names.indexOf('running') >= 0);
		};
		var waits = function (row) {
			return !S.datesSaved && row.new && (row.new.date_from === 'category' || row.new.date_from === 'day_added');
		};
		var dateCell = function (v, shown) {
			if (!v) {
				return T.none;
			}
			var suffix = v.date_from === 'category' ? ' ' + T.fromCategory : (v.date_from === 'day_added' ? ' ' + T.dayAdded : '');
			var amount = shown !== undefined && shown !== null && shown !== '' ? (typeof shown === 'object' ? shown.bazna : shown) : v.bazna;
			return fmtPrice(amount) + ' · ' + fmtDate(v.date) + suffix;
		};
		var codeLines = function (list, fmt) {
			return el('td', { class: 'cx-import__codes' }, (list || []).map(function (c) {
				var label = (T.codeLabels || {})[c[0]] || c[0];
				var text = fmt === 'kept'
					? sprintf(T.codeKept, label, c[1])
					: sprintf(T.codeChange, label, c[1] === '' ? T.none : c[1], c[2] === '' ? T.none : c[2]);
				return el('div', { text: text });
			}));
		};
		var lowestCell = function (l) {
			if (!l) {
				return '';
			}
			return (l.now === null || l.now === undefined || l.now === '' ? T.none : fmtPrice(l.now)) + ' → ' + fmtPrice(l.new);
		};
		var pager = function (holder, page, pages, go) {
			holder.textContent = '';
			if (pages < 2) {
				return;
			}
			var prev = el('button', { type: 'button', class: 'button', text: T.prev });
			var next = el('button', { type: 'button', class: 'button', text: T.next });
			prev.disabled = page <= 1;
			next.disabled = page >= pages;
			prev.addEventListener('click', function () {
				go(page - 1);
			});
			next.addEventListener('click', function () {
				go(page + 1);
			});
			holder.appendChild(prev);
			holder.appendChild(el('span', { class: 'cx-import__page', text: ' ' + sprintf(T.page, page, pages) + ' ' }));
			holder.appendChild(next);
		};

		var listSeq = 0;
		var loadList = async function (list, page) {
			var seq = ++listSeq;
			S.list = list;
			$$('.cx-import__count', root).forEach(function (b) {
				b.setAttribute('aria-pressed', b.dataset.list === list ? 'true' : 'false');
				b.classList.toggle('is-active', b.dataset.list === list);
			});
			var res = await post('cx_sidrena_import_preview', { job: S.job, list: list, page: page }, C.importNonce).catch(function () {
				return { ok: false, data: { message: T.error } };
			});
			if (seq !== listSeq) {
				return;
			}
			var table = $('.cx-import__table', root);
			var head = $('thead', table);
			var body = $('tbody', table);
			table.dataset.shown = '';
			head.textContent = '';
			body.textContent = '';
			if (!res.ok) {
				showError(step('confirm'), res.data.message || T.error);
				return;
			}
			var cols = {
				update: [T.product].concat(S.hasBazna ? [T.now, T.new] : [], S.hasLowest ? [T.lowest] : [], S.hasCodes ? [T.codesHead] : []),
				unchanged: [T.product, T.bazna].concat(S.hasCodes ? [T.codesHead] : []),
				not_found: [T.line, T.sku, T.nameInFile],
				invalid: [T.line, T.sku, T.reason]
			}[list];
			head.appendChild(el('tr', {}, cols.map(function (c) {
				return el('th', { scope: 'col', text: c });
			})));
			if (!res.data.rows.length) {
				body.appendChild(el('tr', {}, [el('td', { colspan: String(cols.length), text: T.empty })]));
			}
			res.data.rows.forEach(function (r) {
				var cells;
				var product = function () {
					return el('td', {}, [
						r.edit_url ? el('a', { href: r.edit_url, text: r.name }) : r.name,
						' ',
						el('small', { class: 'cx-import__sku', text: r.sku })
					]);
				};
				if (list === 'update') {
					var newCell = el('td', {}, [r.bazna_same ? T.noChange : dateCell(r.new, r.shown && r.shown.new)]);
					if (waits(r)) {
						newCell.appendChild(el('span', { class: 'cx-import__waits', text: ' ' + T.waits }));
					}
					cells = [product()];
					if (S.hasBazna) {
						cells.push(el('td', { text: dateCell(r.now, r.shown && r.shown.now) }), newCell);
					}
					if (S.hasLowest) {
						cells.push(el('td', { class: 'cx-import__lowest', text: lowestCell(r.lowest) }));
					}
					if (S.hasCodes) {
						cells.push(codeLines(r.codes, 'change'));
					}
				} else if (list === 'unchanged') {
					cells = [product(), el('td', { text: dateCell(r.now, r.shown && r.shown.now) })];
					if (S.hasCodes) {
						cells.push(codeLines(r.codes_kept, 'kept'));
					}
				} else if (list === 'not_found') {
					cells = [el('td', { text: String(r.line) }), el('td', { text: r.sku }), el('td', { text: r.name || '' })];
				} else {
					cells = [el('td', { text: String(r.line) }), el('td', { text: r.sku }), el('td', { text: r.message })];
				}
				var tr = el('tr', {}, cells);
				if (list === 'update' && waits(r)) {
					tr.className = 'cx-import__row--waits';
				}
				body.appendChild(tr);
			});
			pager($('.cx-import__pages', step('preview')), res.data.page, res.data.pages, function (p) {
				loadList(list, p);
			});
			var note = $('.cx-import__shown-note', root);
			if (note) {
				var anyShown = res.data.rows.some(function (r) {
					return !!r.shown;
				});
				note.textContent = anyShown ? T.shownNote || '' : '';
				note.hidden = !anyShown || !T.shownNote;
			}
			table.dataset.shown = list + ':' + res.data.page;
		};

		var loadHistory = function (page) {
			document.dispatchEvent(new CustomEvent('cx-import:history', { detail: { page: page || 1 } }));
		};

		var clearPreview = function () {
			listSeq++;
			var table = $('.cx-import__table', root);
			$('thead', table).textContent = '';
			$('tbody', table).textContent = '';
			table.dataset.shown = '';
			$('.cx-import__pages', step('preview')).textContent = '';
		};

		var restart = function () {
			S = {};
			clearPreview();
			$('#cx-import-file').value = '';
			showError(step('upload'), '');
			showError(step('confirm'), '');
			showInfo('');
			show(['upload']);
		};

		var finish = function (r, mode) {
			r = r || { updated: 0, skipped: 0, skipped_rows: [] };
			RUN = null;
			if (mode === 'other') {
				running.hidden = true;
				var go = $('.cx-import__go', root);
				go.disabled = S.importable < 1;
				showError(step('confirm'), '');
				showInfo(T.otherDone);
				go.focus();
				loadHistory(1);
				return;
			}
			var own = mode === 'own' && S.file;
			$('.cx-import__result p', root).textContent = [sprintf(T.imported, r.updated)].concat(own ? [
				sprintf(T.confirmedBy, root.dataset.who || '', fmtYmd(root.dataset.day || '')),
				sprintf(T.fingerprint, S.file.short)
			] : []).join(' ');
			var stopped = $('.cx-import__stopped', root);
			stopped.hidden = !(r.cancelled > 0);
			$('p', stopped).textContent = r.cancelled > 0 ? sprintf(T.stopped, r.cancelled) : '';
			var sk = $('.cx-import__skipped', root);
			var list = $('ul', sk);
			list.textContent = '';
			sk.hidden = !(r.skipped_rows && r.skipped_rows.length);
			if (!sk.hidden) {
				$('.cx-import__skipped-head', sk).textContent = sprintf(T.notImported, r.skipped_rows.length);
				r.skipped_rows.forEach(function (x) {
					list.appendChild(el('li', { text: x.sku + ': ' + x.message }));
				});
			}
			var waited = $('.cx-import__waited', root);
			var noDate = own ? S.noDate : 0;
			waited.hidden = !noDate;
			$('.cx-import__waited-text', waited).textContent = noDate ? sprintf(T.waited, noDate) : '';
			show(['done']);
			$('.cx-import__result', root).focus();
			$$('button', step('confirm')).forEach(function (b) {
				b.disabled = false;
			});
			loadHistory(1);
		};

		var follow = async function (id, who, mode, total) {
			RUN = { id: id, who: who, mode: mode, stop: false, inflight: null };
			var run = RUN;
			var bar = $('.cx-import__progress', running);
			if (bar.dataset.id !== String(id)) {
				var n = who ? who.total : (total || 0);
				var done0 = who ? who.processed : 0;
				bar.dataset.id = String(id);
				$('progress', bar).max = Math.max(1, n);
				$('progress', bar).value = done0;
				$('.cx-fill-progress__count', bar).textContent = n ? done0 + ' / ' + n : '';
				showNote('');
			}
			runHead.textContent = mode === 'other' ? T.otherRunning : ownHead;
			var whoLine = $('.cx-import__running-who', running);
			whoLine.textContent = who ? sprintf(T.runningWho, who.by, who.started) : '';
			whoLine.hidden = !who;
			$('.cx-import__resume', running).hidden = true;
			$('.cx-import__stop', running).disabled = false;
			showError(running, '');
			running.hidden = false;
			var last = -1;
			var d;
			for (;;) {
				var st;
				try {
					run.inflight = postRetry('cx_sidrena_import_step', { import_id: id }, C.importNonce, function () {
						showError(running, T.retry);
					});
					st = await run.inflight;
				} catch (x) {
					run.inflight = null;
					if (run.stop) {
						return;
					}
					showNote('');
					showError(running, T.lost);
					$('.cx-import__resume', running).hidden = false;
					return;
				}
				run.inflight = null;
				if (run.stop || RUN !== run) {
					return;
				}
				if (!st.ok) {
					if (st.data.code === 'not_found') {
						RUN = null;
						restart();
						showError(step('upload'), st.data.message || T.error);
						loadHistory(1);
						return;
					}
					showError(running, st.data.message || T.error);
					$('.cx-import__resume', running).hidden = false;
					return;
				}
				d = st.data;
				showError(running, '');
				$('progress', bar).max = Math.max(1, d.total);
				$('progress', bar).value = d.processed;
				$('.cx-fill-progress__count', bar).textContent = d.processed + ' / ' + d.total;
				if (d.finished) {
					break;
				}
				if (d.processed === last) {
					await sleep(1500);
				}
				last = d.processed;
			}
			finish(d.result, mode);
		};

		$('.cx-import__resume', running).addEventListener('click', function () {
			var r = RUN;
			if (r) {
				follow(r.id, r.who, r.mode);
			}
		});

		$('.cx-import__stop', running).addEventListener('click', async function () {
			var r = RUN;
			if (!r || !window.confirm(r.who ? sprintf(T.stopAskWho, r.who.by, r.who.started) : T.stopAsk)) {
				return;
			}
			var btn = this;
			btn.disabled = true;
			showNote('');
			r.stop = true;
			if (r.inflight) {
				await r.inflight.catch(function () {});
			}
			var res = await post('cx_sidrena_import_cancel', { import_id: r.id }, C.importNonce).catch(function () {
				return { ok: false, data: { message: T.error } };
			});
			if (!res.ok) {
				btn.disabled = false;
				if (res.data.code === 'not_found') {
					follow(r.id, r.who, r.mode);
					return;
				}
				if (res.data.code === 'busy') {
					follow(r.id, r.who, r.mode);
					showNote(T.notStopped);
					return;
				}
				showError(running, res.data.message || T.error);
				$('.cx-import__resume', running).hidden = false;
				return;
			}
			finish(res.data.result, r.mode);
		});

		$('#cx-import-upload').addEventListener('submit', async function (e) {
			e.preventDefault();
			var up = step('upload');
			var file = $('#cx-import-file').files[0];
			if (!file) {
				showError(up, T.noFile);
				return;
			}
			var btn = $('button[type="submit"]', up);
			btn.disabled = true;
			showError(up, '');
			var label = btn.textContent;
			btn.textContent = T.reading;
			var fd = new FormData();
			fd.append('file', file);
			var res = await post('cx_sidrena_import_upload', fd, C.importNonce).catch(function () {
				return { ok: false, data: { message: T.error } };
			});
			btn.disabled = false;
			btn.textContent = label;
			if (!res.ok) {
				showError(up, res.data.message || T.error);
				return;
			}
			var d = res.data;
			clearPreview();
			S = {
				job: d.job,
				file: d.file,
				counts: d.counts,
				datesSaved: d.dates_saved !== false,
				hasLowest: !!d.has_lowest,
				hasBazna: d.has_bazna !== false,
				hasCodes: !!d.has_codes
			};
			if (d.consent) {
				$('#cx-import-consent-text').textContent = d.consent;
			}
			$('.cx-import__file', root).textContent = d.file.name + ' · ' + d.file.short;
			$$('.cx-import__count', root).forEach(function (b) {
				$('.cx-status__num', b).textContent = String(d.counts[b.dataset.list] || 0);
			});
			var noDate = S.datesSaved ? 0 : (d.counts.no_date || 0);
			var nd = $('.cx-import__nodate', root);
			nd.hidden = !noDate;
			nd.textContent = noDate ? sprintf(T.noDateRows, noDate) : '';
			S.importable = Math.max(0, (d.counts.update || 0) - noDate);
			S.noDate = noDate;
			var go = $('.cx-import__go', root);
			go.textContent = d.button || sprintf(T.importN, S.importable);
			go.disabled = S.importable < 1;
			go.hidden = !!d.same_text;
			var same = $('.cx-import__same', root);
			same.textContent = d.same_text || '';
			same.hidden = !d.same_text;
			showInfo('');
			show(['preview', 'confirm']);
			$('.cx-import__preview-head', root).focus();
			var first = ['update', 'not_found', 'invalid', 'unchanged'].filter(function (l) {
				return d.counts[l] > 0;
			})[0] || 'update';
			loadList(first, 1);
		});

		$$('.cx-import__count', root).forEach(function (b) {
			b.addEventListener('click', function () {
				loadList(b.dataset.list, 1);
			});
		});
		$$('.cx-import__restart', root).forEach(function (b) {
			b.addEventListener('click', restart);
		});

		$('.cx-import__go', root).addEventListener('click', async function () {
			var conf = step('confirm');
			var go = this;
			go.disabled = true;
			showError(conf, '');
			showInfo('');
			var res = await post('cx_sidrena_import_confirm', {
				job: S.job,
				clicked: '1',
				sha256: S.file.sha256
			}, C.importNonce).catch(function () {
				return { ok: false, data: { message: T.error } };
			});
			if (!res.ok) {
				var other = res.data.code === 'running' ? res.data.running : null;
				if (other && other.kind === 'import' && other.import_id) {
					showError(conf, res.data.message || T.error);
					follow(other.import_id, other, 'other');
					running.scrollIntoView({ block: 'nearest' });
					runHead.focus({ preventScroll: true });
					return;
				}
				go.disabled = false;
				showError(conf, res.data.message || T.error, other && other.kind === 'fill' ? { href: C.statusUrl, text: T.openStatus } : null);
				return;
			}
			$$('button', conf).forEach(function (b) {
				b.disabled = true;
			});
			show(['preview', 'confirm', 'running']);
			$('.cx-import__running-head', running).focus();
			follow(res.data.import_id, null, 'own', res.data.total);
		});

		loadHistory(1);
		post('cx_sidrena_import_current', {}, C.importNonce).then(function (res) {
			var cur = res.ok && res.data.running;
			if (cur && cur.kind === 'import' && cur.import_id && !RUN) {
				show(['running']);
				follow(cur.import_id, cur, 'found');
			} else if (res.ok && res.data.fill && !RUN) {
				showError(step('upload'), T.fillRunning, { href: C.statusUrl, text: T.openStatus });
			}
			root.dataset.current = cur ? 'running' : (res.ok && res.data.fill ? 'fill' : 'none');
		}).catch(function () {
			root.dataset.current = 'error';
		});
	}

	initDates();
	initStatus();
	initImport();
})();
