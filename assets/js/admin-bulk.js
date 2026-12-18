(function () {
	'use strict';

	var C = window.cxBulk;
	var panel = document.getElementById('cx-bulk');
	if (!C || !panel) {
		return;
	}
	var T = C.t;
	var FIELDS = C.fields;
	var COUNTERS = ['updated', 'skipped', 'missing', 'created', 'special', 'unpub', 'unclear', 'other'];

	var sprintf = function (fmt) {
		var args = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		return String(fmt).replace(/%(\d+\$)?([sd])/g, function (m, pos) {
			var v = pos ? args[parseInt(pos, 10) - 1] : args[i++];
			return String(v === undefined || v === null ? '' : v);
		});
	};
	var el = function (tag, attrs, kids) {
		var e = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			var v = attrs[k];
			if (v === null || v === undefined || v === false) {
				return;
			}
			if (k === 'text') {
				e.textContent = v;
			} else if (k === 'class') {
				e.className = v;
			} else if (v === true) {
				e.setAttribute(k, '');
			} else {
				e.setAttribute(k, v);
			}
		});
		(kids || []).forEach(function (k) {
			if (k !== null && k !== undefined && k !== false) {
				e.appendChild(typeof k === 'string' ? document.createTextNode(k) : k);
			}
		});
		return e;
	};
	var num = function (v) {
		return parseInt(v, 10) || 0;
	};

	var answer = function (r) {
		return r.json().catch(function () {
			return { success: false, data: {} };
		}).then(function (j) {
			return { ok: !!(j && j.success), data: (j && j.data) || {} };
		});
	};

	var param = function (pairs) {
		return pairs.map(function (p) {
			return encodeURIComponent(p[0]) + '=' + encodeURIComponent(p[1] === null || p[1] === undefined ? '' : p[1]);
		}).join('&');
	};

	var S = {
		cilj: C.places.length ? '' : 'webshop',
		into: '',
		step: 'file',
		busy: false,
		error: '',
		errorAt: '',
		job: null,
		map: {},
		guessedAny: false,
		run: null,
		result: null
	};

	var placeName = function (oznaka) {
		var p = C.places.filter(function (x) {
			return x.oznaka === oznaka;
		})[0];
		return p ? p.name : oznaka;
	};
	var goText = function () {
		if (S.cilj === 'webshop') {
			return T.goWebshop;
		}
		return S.cilj ? sprintf(T.goPlace, placeName(S.cilj)) : T.go;
	};
	var errLine = function (at) {
		return S.error && S.errorAt === at ? el('p', { class: 'cx-ui__err', role: 'alert', tabindex: '-1', text: S.error }) : null;
	};
	var fail = function (text, at) {
		S.error = text || T.error;
		S.errorAt = at;
	};

	function targetCard() {
		var sel = el('select', { id: 'cx-bulk-za', disabled: !!S.into });
		if (C.places.length) {
			sel.appendChild(el('option', { value: '', text: T.choose }));
		}
		sel.appendChild(el('option', { value: 'webshop', text: T.shop }));
		C.places.forEach(function (p) {
			sel.appendChild(el('option', { value: p.oznaka, text: p.label }));
		});
		sel.value = S.cilj;
		sel.addEventListener('change', function () {
			if (S.into) {
				sel.value = S.into;
				return;
			}
			S.cilj = sel.value;
			if (S.errorAt === 'cilj') {
				S.error = '';
				S.errorAt = '';
			}
			render();
			var again = document.getElementById('cx-bulk-za');
			if (again) {
				again.focus();
			}
		});
		return el('section', { class: 'cx-ui__card cx-uvoz__target' }, [
			el('label', { for: 'cx-bulk-za', text: T.into }),
			el('div', {}, [sel]),
			errLine('cilj')
		]);
	}

	function stepsBar() {
		var at = { file: 0, columns: 1, run: 2, done: 3 }[S.step];
		var labels = [T.stepFile, T.stepColumns, T.stepImport];
		return el('ol', { class: 'cx-ui__steps', 'aria-hidden': 'true' }, labels.map(function (label, i) {
			return el('li', { class: i < at ? 'is-done' : (i === at ? 'is-on' : '') }, [
				el('span', { class: 'n', text: i < at ? '✓' : String(i + 1) }),
				el('span', { class: 'cx-ui__steplab', text: label })
			]);
		}));
	}

	function fileStep() {
		var input = el('input', { type: 'file', id: 'cx-bulk-file', accept: '.csv,.xml,.txt,text/csv,text/xml,application/xml' });
		var zone = el('div', { class: 'cx-ui__drop' }, [
			el('span', { class: 'cx-ui__dropicon', 'aria-hidden': 'true', text: '⇪' }),
			el('label', { for: 'cx-bulk-file', text: T.selectFile }),
			el('p', { class: 'cx-ui__muted', text: T.orDrop }),
			input
		]);
		['dragenter', 'dragover'].forEach(function (ev) {
			zone.addEventListener(ev, function (e) {
				e.preventDefault();
				zone.classList.add('is-over');
			});
		});
		['dragleave', 'drop'].forEach(function (ev) {
			zone.addEventListener(ev, function () {
				zone.classList.remove('is-over');
			});
		});
		zone.addEventListener('drop', function (e) {
			e.preventDefault();
			if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
				input.files = e.dataTransfer.files;
			}
		});
		var go = el('button', { type: 'button', class: 'button button-primary', text: S.busy ? T.reading : T.upload, disabled: S.busy });
		go.addEventListener('click', function () {
			upload(input.files && input.files[0]);
		});
		var tpl = el('button', { type: 'submit', class: 'button', form: 'cx-bulk-template', text: T.template });
		return [
			el('h3', { tabindex: '-1', 'data-focus': '1', class: 'screen-reader-text', text: T.stepFile }),
			errLine('file'),
			zone,
			el('div', { class: 'cx-ui__foot' }, [go, tpl])
		];
	}

	function upload(file) {
		if (!file) {
			fail(T.noFile, 'file');
			render();
			return;
		}
		var form = new FormData();
		form.append('action', 'sidrena_cijena_import_parse');
		form.append('nonce', C.nonce);
		form.append('file', file);
		S.busy = true;
		S.error = '';
		render();
		fetch(C.ajaxUrl, { method: 'POST', body: form, credentials: 'same-origin' }).then(answer).then(function (res) {
			S.busy = false;
			if (!res.ok || !res.data.token) {
				fail(res.data.message, 'file');
				render();
				return;
			}
			S.job = res.data;
			S.job.filename = S.job.filename || file.name;
			var g = S.job.guessed || {};
			S.map = {};
			S.guessedAny = false;
			FIELDS.forEach(function (f) {
				S.map[f[0]] = g[f[0]] || '';
				S.guessedAny = S.guessedAny || !!g[f[0]];
			});
			setStep('columns');
		}).catch(function () {
			S.busy = false;
			fail(T.error, 'file');
			render();
		});
	}

	function columnsStep() {
		var first = (S.job.preview || [])[0] || {};
		var another = el('button', { type: 'button', class: 'button-link cx-ui__link', text: T.another });
		another.addEventListener('click', function () {
			reset();
		});
		var rows = FIELDS.map(function (f) {
			var sel = el('select', { id: 'cx-bulk-map-' + f[0], 'data-field': f[0] });
			sel.appendChild(el('option', { value: '', text: T.none }));
			(S.job.fields || []).forEach(function (col) {
				sel.appendChild(el('option', { value: col, text: col }));
			});
			sel.value = S.map[f[0]];
			var eg = el('td', { class: 'cx-ui__mono', text: S.map[f[0]] ? String(first[S.map[f[0]]] || '') : '' });
			sel.addEventListener('change', function () {
				S.map[f[0]] = sel.value;
				eg.textContent = sel.value ? String(first[sel.value] || '') : '';
			});
			return el('tr', {}, [
				el('th', { scope: 'row' }, [el('label', { for: 'cx-bulk-map-' + f[0], text: f[1] })]),
				el('td', {}, [sel]),
				eg
			]);
		});
		var go = el('button', { type: 'button', class: 'button button-primary', id: 'cx-bulk-go', text: goText() });
		go.addEventListener('click', start);
		var back = el('button', { type: 'button', class: 'button', text: T.back });
		back.addEventListener('click', function () {
			reset();
		});
		return [
			el('p', { class: 'cx-ui__muted' }, [sprintf(T.fileRows, S.job.filename, num(S.job.total)), ' · ', another]),
			el('h3', { tabindex: '-1', 'data-focus': '1', text: T.which }),
			el('p', { text: S.guessedAny ? T.picked : T.notPicked }),
			el('div', { class: 'cx-import__scroll' }, [
				el('table', { class: 'cx-ui__table cx-bulk__map' }, [
					el('thead', {}, [el('tr', {}, [
						el('th', { scope: 'col', text: T.colField }),
						el('th', { scope: 'col', text: T.colFile }),
						el('th', { scope: 'col', text: T.colFirst })
					])]),
					el('tbody', {}, rows)
				])
			]),
			el('p', { class: 'description', text: T.matching }),
			errLine('columns'),
			el('div', { class: 'cx-ui__foot' }, [go, back])
		];
	}

	function start() {
		if (!S.cilj) {
			fail(T.noTarget, 'cilj');
			render();
			var sel = document.getElementById('cx-bulk-za');
			if (sel) {
				sel.focus();
			}
			return;
		}
		S.error = '';
		S.into = S.cilj;
		S.run = { offset: 0, total: num(S.job.total), percent: 0 };
		setStep('run');
		var state = { offset: 0 };
		COUNTERS.forEach(function (k) {
			state[k] = 0;
		});
		state.examples = [];
		state.barcode = null;
		batch(state);
	}

	function batch(state) {
		var pairs = [
			['action', 'sidrena_cijena_import_run'],
			['nonce', C.nonce],
			['token', S.job.token],
			['offset', state.offset]
		];
		COUNTERS.forEach(function (k, i) {
			pairs.push([k, i < 4 ? state[k] : state[k] || 0]);
		});
		pairs.push(['import_poslovnica', S.into]);
		FIELDS.forEach(function (f) {
			pairs.push(['map[' + f[0] + ']', S.map[f[0]]]);
		});
		fetch(C.ajaxUrl, {
			method: 'POST',
			body: param(pairs),
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			credentials: 'same-origin'
		}).then(answer).then(function (res) {
			if (!res.ok) {
				S.into = '';
				fail(res.data.message, 'columns');
				setStep('columns');
				return;
			}
			var d = res.data;
			S.run = { offset: num(d.offset), total: num(d.total), percent: Number(d.percent) || 0 };
			var examples = state.examples.concat(d.unclear_examples || []).slice(0, 5);
			var barcode = state.barcode || d.barcode_excel || null;
			if (!d.done) {
				var next = { offset: d.offset, examples: examples, barcode: barcode };
				COUNTERS.forEach(function (k) {
					next[k] = d[k];
				});
				render();
				batch(next);
				return;
			}
			S.result = { d: d, examples: examples, barcode: barcode };
			setStep('done');
		}).catch(function () {
			S.into = '';
			fail(T.error, 'columns');
			setStep('columns');
		});
	}

	function runStep() {
		var pct = Math.max(0, Math.min(100, S.run ? S.run.percent : 0));
		return [
			el('h3', { tabindex: '-1', 'data-focus': '1', text: T.importing }),
			el('div', { class: 'cx-ui__progress', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String(Math.round(pct)) }, [
				el('i', { style: 'width:' + pct + '%' })
			]),
			el('p', { class: 'cx-ui__muted', text: S.run ? sprintf(T.rowsOf, S.run.offset, S.run.total) : '' }),
			el('p', { class: 'description', text: T.keepOpen })
		];
	}

	function doneStep() {
		var d = S.result.d;
		var line = d.updated + ' ' + T.updated + ' · ' + d.skipped + ' ' + T.skipped + ' · ' + d.missing + ' ' + T.missing +
			(typeof d.created !== 'undefined' ? ' · ' + d.created + ' ' + T.created : '');
		var extra = [];
		if (d.special) {
			extra.push(el('p', { text: d.special + ' ' + T.special }));
		}
		if (d.unpub) {
			extra.push(el('p', { text: sprintf(T.unpub, d.unpub) }));
		}
		if (d.other) {
			extra.push(el('p', { text: d.other + ' ' + T.other }));
		}
		if (d.unclear) {
			extra.push(el('p', { text: d.unclear + ' ' + T.unclear }));
			extra.push(el('ul', {}, S.result.examples.map(function (e) {
				var where = sprintf(e.xml ? T.unclearItem : T.unclearRow, e.line);
				return el('li', { text: where + (e.naziv ? ' (' + e.naziv + ')' : '') + ', ' + e.column + ': ' + e.value });
			})));
		}
		if (S.result.barcode) {
			var b = S.result.barcode;
			extra.push(el('p', { text: sprintf(b.xml ? T.unclearItem : T.unclearRow, b.line) + ': ' + b.message }));
		}
		var again = el('button', { type: 'button', class: 'button', text: T.again });
		again.addEventListener('click', function () {
			reset();
		});
		var items = C.itemsUrl + (C.itemsUrl.indexOf('?') === -1 ? '?' : '&') + 'outlet=' + encodeURIComponent(S.into);
		return [
			el('div', { class: 'cx-ui__done', tabindex: '-1', 'data-focus': '1' }, [
				el('span', { class: 'cx-ui__st', 'aria-hidden': 'true', text: '✓' }),
				el('p', {}, [el('strong', { text: T.importDone }), ' ' + line])
			]),
			el('div', {}, extra),
			el('p', { class: 'cx-ui__muted', text: T.published }),
			el('div', { class: 'cx-ui__foot' }, [
				again,
				el('a', { class: 'button button-primary', href: items, text: T.openItems })
			])
		];
	}

	function setStep(step) {
		S.step = step;
		render();
		var head = (S.error && panel.querySelector('.cx-ui__err')) || panel.querySelector('[data-focus]');
		if (head && S.errorAt !== 'cilj') {
			head.focus();
		}
	}

	function reset() {
		S.into = '';
		S.job = null;
		S.map = {};
		S.run = null;
		S.result = null;
		S.busy = false;
		S.error = '';
		S.errorAt = '';
		setStep('file');
	}

	function render() {
		panel.textContent = '';
		panel.appendChild(targetCard());
		var body;
		switch (S.step) {
			case 'columns':
				body = columnsStep();
				break;
			case 'run':
				body = runStep();
				break;
			case 'done':
				body = doneStep();
				break;
			default:
				body = fileStep();
		}
		panel.appendChild(el('section', { class: 'cx-ui__card cx-uvoz__flow', 'data-step': S.step }, [stepsBar()].concat(body)));
	}

	render();
})();
