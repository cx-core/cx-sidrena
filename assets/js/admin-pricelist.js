(function () {
	"use strict";

	var form = document.getElementById("cx-pl-form");
	if (!form) {
		return;
	}
	var cfg = window.cxPricelist || {};
	var T = cfg.texts || {};
	var PAGE = cfg.page || 50;
	var body = document.querySelector("#cx-pl-items-table tbody");
	var upitBody = document.querySelector("#cx-pl-upit-table tbody");
	var more = document.getElementById("cx-pl-more");
	var search = document.getElementById("cx-pl-search");
	var segs = Array.prototype.slice.call(form.querySelectorAll("[data-cx-place]"));
	var placeField = document.getElementById("cx-pl-outlet");
	var importLink = document.getElementById("cx-pl-import");

	var CATALOG_TEXT = ["naziv", "sku", "marka", "url", "cijena_redovna", "cijena_akcijska", "naziv_posebnog_oblika", "jedinica_mjere", "cijena_jedinice_mjere", "sidrena_cijena", "sidrena_datum", "cjm_suffix"];
	var UPIT_TEXT = ["naziv", "kriteriji"];

	function readList(id) {
		var el = document.getElementById(id);
		try {
			var list = JSON.parse(el ? el.textContent : "");
			return Array.isArray(list) ? list : null;
		} catch (e) {
			return null;
		}
	}

	var rows = readList("cx-pl-rows");
	var upit = readList("cx-pl-upit");
	var loaded = rows !== null && upit !== null;
	rows = rows || [];
	upit = upit || [];

	function hasText(list, keys) {
		return list.some(function (row) {
			return keys.some(function (key) {
				return row && row[key] != null && String(row[key]).trim() !== "";
			});
		});
	}
	function ownText(row) {
		if (!row || !row.datum_auto) {
			return row;
		}
		var copy = Object.assign({}, row);
		copy.sidrena_datum = "";
		return copy;
	}
	var catalogShown = hasText(rows, CATALOG_TEXT);
	var upitShown = hasText(upit, UPIT_TEXT);

	var codes = segs.map(function (b) {
		return b.getAttribute("data-cx-place") || "";
	});
	var keyed = codes.map(function (c) {
		return c.toUpperCase();
	});
	function placeOf(row) {
		var mark = String((row && row.poslovnica) || "").trim();
		var at = keyed.indexOf(mark.toUpperCase());
		return mark === "" || mark.toLowerCase() === "webshop" || at < 1 ? "" : codes[at];
	}
	var place = placeField ? placeField.value : "";
	function inPlace(row) {
		return !segs.length || placeOf(row) === place;
	}

	function dateValue(row) {
		return row.datum_auto && !row.id ? cfg.today || "" : row.sidrena_datum || "";
	}
	function isRealDate(value) {
		var t = String(value == null ? "" : value).replace(/^[ \t\n\v\f\r]+|[ \t\n\v\f\r]+$/g, "");
		if (!t) {
			return true;
		}
		var m = /^(\d{1,2})\.[ \t\n\v\f\r]*(\d{1,2})\.[ \t\n\v\f\r]*(\d{4})$/.exec(t.replace(/\.+$/, ""));
		if (!m) {
			return false;
		}
		var d = +m[1];
		var mo = +m[2];
		var y = +m[3];
		var leap = (y % 4 === 0 && y % 100 !== 0) || y % 400 === 0;
		var days = [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
		return y >= 1 && mo >= 1 && mo <= 12 && d >= 1 && d <= days[mo - 1];
	}
	function ymd(date) {
		var m = /^\s*(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})\.?\s*$/.exec(String(date || ""));
		return m ? +m[3] * 10000 + +m[2] * 100 + +m[1] : 0;
	}
	function isService(row) {
		return row.vrsta === "usluga";
	}
	function newFromToday(row) {
		return isService(row) && !row.id && (row.datum_auto || !String(row.sidrena_datum || "").trim() || ymd(row.sidrena_datum) === ymd(cfg.today));
	}
	function datePlaceholder(row) {
		if (!isService(row)) {
			return cfg.baseDate || "";
		}
		return !row.id ? cfg.todayShow || "" : row.neobjavljeno ? "" : row.datum_usluge || "";
	}

	function el(tag, attrs, text) {
		var node = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) {
				node.setAttribute(k, attrs[k] === true ? "" : String(attrs[k]));
			}
		});
		if (text != null) {
			node.textContent = text;
		}
		return node;
	}
	function input(row, key, extra) {
		var attrs = Object.assign({ class: "cx-in", type: "text", "data-k": key }, extra || {});
		var field = el("input", attrs);
		field.value = key === "sidrena_datum" ? dateValue(row) : row[key] == null ? "" : String(row[key]);
		return field;
	}
	function cell(child) {
		var td = el("td");
		(Array.isArray(child) ? child : [child]).forEach(function (c) {
			if (c) {
				td.appendChild(c);
			}
		});
		return td;
	}
	function dirty() {
		form.dispatchEvent(new Event("change", { bubbles: true }));
	}

	var seq = 0;
	var opened = new Set();
	var box = body.closest(".cx-pl__scroll");
	function boxWidth() {
		box.style.setProperty("--cx-pl-w", box.clientWidth + "px");
	}
	boxWidth();
	if (window.ResizeObserver) {
		new ResizeObserver(boxWidth).observe(box);
	} else {
		window.addEventListener("resize", boxWidth);
	}
	function rowEl(row) {
		var tr = el("tr", { class: "cx-pl__row" });
		tr.rowRef = row;
		var id = "cx-pl-r" + ++seq;
		var name = input(row, "naziv", { "aria-label": T.name || "" });
		var marks = [];
		if (row.neobjavljeno) {
			marks.push(el("p", { class: "cx-pl__mark", role: "status" }, T.unpub || ""));
		}
		if (row.bez_bazne) {
			marks.push(el("p", { class: "cx-pl__mark", role: "status" }, T.noBazna || ""));
		}
		tr.appendChild(cell([name].concat(marks)));

		var kind = el("select", { class: "cx-in", "data-k": "vrsta" });
		[["proizvod", T.goods], ["usluga", T.service]].forEach(function (o) {
			var opt = el("option", { value: o[0] }, o[1] || o[0]);
			opt.selected = (isService(row) ? "usluga" : "proizvod") === o[0];
			kind.appendChild(opt);
		});
		tr.appendChild(cell(kind));
		tr.appendChild(cell(input(row, "cijena_redovna", { inputmode: "decimal", class: "cx-in cx-pl__num" })));
		tr.appendChild(cell(input(row, "cijena_akcijska", { inputmode: "decimal", class: "cx-in cx-pl__num", placeholder: "–" })));
		tr.appendChild(cell(input(row, "sidrena_cijena", { inputmode: "decimal", class: "cx-in cx-pl__num", placeholder: newFromToday(row) ? T.regular || "" : "" })));

		var date = input(row, "sidrena_datum", { class: "cx-in cx-pl__date", placeholder: datePlaceholder(row) });
		var bad = el("p", { class: "cx-pl__mark cx-pl__bad", id: id + "-bad", role: "status" }, T.badDate || "");
		var help = row.id ? null : el("p", { class: "cx-pl__help", id: id + "-help" }, isService(row) ? T.newHelpSvc || "" : T.newHelp || "");
		tr.appendChild(cell([date, help, bad]));
		syncDate(tr);

		var isOpen = opened.has(row);
		var more = el("button", { type: "button", class: "cx-btn cx-btn--ghost cx-pl__open", "data-cx-open": true, "aria-expanded": isOpen ? "true" : "false", "aria-controls": id + "-more" });
		more.appendChild(document.createTextNode(T.moreRow || ""));
		more.appendChild(el("span", { class: "cx-pl__arrow", "aria-hidden": "true" }, isOpen ? "▴" : "▾"));
		tr.appendChild(cell(more));
		var del = el("button", { type: "button", class: "cx-btn cx-btn--ghost cx-pl__del", "data-cx-del": true, "aria-label": T.delete || "", title: T.delete || "" }, "🗑");
		tr.appendChild(cell(del));
		var frag = document.createDocumentFragment();
		frag.appendChild(tr);
		if (isOpen) {
			frag.appendChild(moreEl(row, id + "-more", true));
		}
		return frag;
	}

	function field(label, control, forId) {
		var box = el("div", { class: "cx-pl__f" });
		box.appendChild(el(forId ? "label" : "span", { class: "cx-pl__fl", for: forId || null }, label || ""));
		(Array.isArray(control) ? control : [control]).forEach(function (c) {
			box.appendChild(c);
		});
		return box;
	}
	function moreEl(row, id, isOpen) {
		var tr = el("tr", { class: "cx-pl__xrow", id: id });
		tr.rowRef = row;
		tr.hidden = !isOpen;
		var td = el("td", { colspan: 8 });
		var grid = el("div", { class: "cx-pl__grid" });
		[
			["sku", T.sku, {}],
			["marka", T.brand, {}],
			["barkod", T.barcode, {}],
			["jedinica_mjere", T.unit, { placeholder: "kg" }],
			["cijena_jedinice_mjere", T.unitPrice, { inputmode: "decimal", class: "cx-in cx-pl__num" }],
			["naziv_posebnog_oblika", T.oblik, { placeholder: "akcija" }],
		].forEach(function (f) {
			var fid = id + "-" + f[0];
			grid.appendChild(field(f[1], input(row, f[0], Object.assign({ id: fid }, f[2])), fid));
		});
		var stock = el("select", { class: "cx-in", "data-k": "dostupnost", id: id + "-dostupnost" });
		[["dostupno", T.inStock], ["nedostupno", T.outStock]].forEach(function (o) {
			var opt = el("option", { value: o[0] }, o[1] || o[0]);
			opt.selected = (row.dostupnost === "nedostupno" ? "nedostupno" : "dostupno") === o[0];
			stock.appendChild(opt);
		});
		grid.appendChild(field(T.stock, stock, id + "-dostupnost"));
		grid.appendChild(field(T.url, input(row, "url", { type: "url", id: id + "-url" }), id + "-url"));
		if (cfg.cjm) {
			var box = el("input", { type: "checkbox", "data-k": "cjm", value: "yes" });
			box.checked = row.cjm === "yes";
			var boxLabel = el("label", { class: "cx-pl__check" });
			boxLabel.appendChild(box);
			boxLabel.appendChild(document.createTextNode(" " + (T.cjmBox || "")));
			var suffix = input(row, "cjm_suffix", { placeholder: T.cjmPh || "", "aria-label": T.cjmAria || "" });
			suffix.hidden = row.cjm !== "yes";
			grid.appendChild(field(T.cjmUnit, [boxLabel, suffix]));
		}
		var code = row.id ? '[sidrena-cijena id="' + (cfg.codeId || "") + row.id + '"]' : "";
		var shown = code ? [el("code", { class: "cx-pl__code" }, code), el("button", { type: "button", class: "cx-btn cx-btn--ghost", "data-cx-copy": code }, T.copy || "")] : [el("span", { class: "cx-pl__help" }, T.codeLater || "")];
		grid.appendChild(field(T.code, shown));
		td.appendChild(grid);
		tr.appendChild(td);
		return tr;
	}
	function openMore(tr, open) {
		var btn = tr.querySelector("[data-cx-open]");
		var sub = document.getElementById(btn.getAttribute("aria-controls"));
		if (!sub && open) {
			sub = moreEl(tr.rowRef, btn.getAttribute("aria-controls"), true);
			tr.parentNode.insertBefore(sub, tr.nextSibling);
		}
		if (open) {
			opened.add(tr.rowRef);
		} else {
			opened.delete(tr.rowRef);
		}
		if (sub) {
			sub.hidden = !open;
		}
		btn.setAttribute("aria-expanded", open ? "true" : "false");
		btn.querySelector(".cx-pl__arrow").textContent = open ? "▴" : "▾";
	}
	function mainRow(row) {
		return Array.prototype.slice.call(body.querySelectorAll("tr.cx-pl__row")).filter(function (one) {
			return one.rowRef === row;
		})[0];
	}

	function syncDate(tr) {
		var date = tr.querySelector('[data-k="sidrena_datum"]');
		var bad = tr.querySelector(".cx-pl__bad");
		var help = tr.querySelector(".cx-pl__help");
		var wrong = !isRealDate(date.value);
		bad.hidden = !wrong;
		if (help) {
			help.hidden = wrong;
		}
		date.setAttribute("aria-describedby", wrong ? bad.id : help ? help.id : "");
		if (!wrong && !help) {
			date.removeAttribute("aria-describedby");
		}
	}

	var shown = PAGE;
	function view() {
		var q = search && !search.hidden ? search.value.trim().toLowerCase() : "";
		return rows.filter(function (row) {
			return inPlace(row) && (!q || [row.naziv, row.sku, row.barkod].map(function (v) {
				return String(v || "");
			}).join("\n").toLowerCase().indexOf(q) !== -1);
		});
	}
	function counts() {
		segs.forEach(function (b) {
			var code = b.getAttribute("data-cx-place") || "";
			var n = rows.filter(function (r) {
				return placeOf(r) === code;
			}).length;
			n += upit.filter(function (r) {
				return placeOf(r) === code;
			}).length;
			var out = b.querySelector("[data-cx-count]");
			if (out) {
				out.textContent = String(n);
			}
		});
	}
	function draw() {
		body.textContent = "";
		var list = view();
		var all = rows.filter(inPlace).length;
		if (search) {
			search.hidden = all <= PAGE && !search.value;
		}
		if (!loaded) {
			counts();
			return;
		}
		if (!list.length) {
			var tr = el("tr");
			tr.appendChild(el("td", { colspan: 8, class: "cx-pl__empty" }, all ? T.noMatch || "" : T.empty || ""));
			body.appendChild(tr);
		}
		list.slice(0, shown).forEach(function (row) {
			body.appendChild(rowEl(row));
		});
		var left = list.length - Math.min(shown, list.length);
		more.hidden = left <= 0;
		more.textContent = (T.more || "%d").replace("%d", String(Math.min(PAGE, left)));
		if (left > 0) {
			more.setAttribute("aria-describedby", "cx-pl-shown");
		}
		var note = document.getElementById("cx-pl-shown");
		if (!note) {
			note = el("span", { id: "cx-pl-shown", class: "cx-pl__shown" });
			more.parentNode.appendChild(note);
		}
		note.textContent = left > 0 ? (T.shown || "").replace("%1$d", String(shown)).replace("%2$d", String(list.length)) : "";
		drawUpit();
		counts();
	}
	function drawUpit() {
		upitBody.textContent = "";
		var list = upit.filter(inPlace);
		if (!list.length) {
			var tr = el("tr");
			tr.appendChild(el("td", { colspan: 3, class: "cx-pl__empty" }, T.emptyUpit || ""));
			upitBody.appendChild(tr);
		}
		list.forEach(function (row) {
			var tr = el("tr");
			tr.rowRef = row;
			var name = cell(input(row, "naziv", { "aria-label": T.name || "" }));
			name.className = "cx-pl__uname";
			name.setAttribute("data-cx-label", T.name || "");
			tr.appendChild(name);
			var how = cell(input(row, "kriteriji", { "aria-label": T.how || "" }));
			how.className = "cx-pl__uhow";
			how.setAttribute("data-cx-label", T.how || "");
			tr.appendChild(how);
			var drop = cell(el("button", { type: "button", class: "cx-btn cx-btn--ghost cx-pl__del", "data-cx-udel": true, "aria-label": T.delete || "", title: T.delete || "" }, "🗑"));
			drop.className = "cx-pl__udel";
			tr.appendChild(drop);
			upitBody.appendChild(tr);
		});
	}

	function edit(e) {
		var t = e.target;
		var tr = t.closest ? t.closest("tr") : null;
		var key = t.getAttribute ? t.getAttribute("data-k") : null;
		if (!tr || !tr.rowRef || !key) {
			return;
		}
		if (t.type === "checkbox") {
			tr.rowRef[key] = t.checked ? "yes" : "";
			tr.querySelector('[data-k="cjm_suffix"]').hidden = !t.checked;
			return;
		}
		tr.rowRef[key] = t.value;
		if (t.classList.contains("is-bad") && String(t.value).trim()) {
			t.classList.remove("is-bad");
			t.removeAttribute("aria-invalid");
		}
		if (key === "sidrena_datum") {
			tr.rowRef.datum_auto = false;
			if (e.type === "change" || isRealDate(t.value)) {
				syncDate(tr);
			}
		}
		if (key === "vrsta" || key === "sidrena_datum") {
			var help = tr.querySelector(".cx-pl__help");
			if (help) {
				help.textContent = isService(tr.rowRef) ? T.newHelpSvc || "" : T.newHelp || "";
			}
			tr.querySelector('[data-k="sidrena_datum"]').placeholder = datePlaceholder(tr.rowRef);
			tr.querySelector('[data-k="sidrena_cijena"]').placeholder = newFromToday(tr.rowRef) ? T.regular || "" : "";
		}
	}
	body.addEventListener("input", edit);
	body.addEventListener("change", edit);
	upitBody.addEventListener("input", edit);

	body.addEventListener("click", function (e) {
		var toggle = e.target.closest ? e.target.closest("[data-cx-open]") : null;
		if (toggle) {
			openMore(toggle.closest("tr"), toggle.getAttribute("aria-expanded") !== "true");
			return;
		}
		var btn = e.target.closest ? e.target.closest("[data-cx-del]") : null;
		if (!btn) {
			return;
		}
		var at = rows.indexOf(btn.closest("tr").rowRef);
		if (at !== -1) {
			rows.splice(at, 1);
		}
		draw();
		dirty();
	});
	upitBody.addEventListener("click", function (e) {
		var btn = e.target.closest ? e.target.closest("[data-cx-udel]") : null;
		if (!btn) {
			return;
		}
		var at = upit.indexOf(btn.closest("tr").rowRef);
		if (at !== -1) {
			upit.splice(at, 1);
		}
		draw();
		dirty();
	});

	function placeMark() {
		return place;
	}
	document.getElementById("cx-pl-add").addEventListener("click", function () {
		var row = { id: "", naziv: "", vrsta: "proizvod", cijena_redovna: "", cijena_akcijska: "", sidrena_cijena: "", sidrena_datum: "", poslovnica: placeMark(), dostupnost: "dostupno", datum_auto: true };
		rows.push(row);
		opened.add(row);
		if (search) {
			search.value = "";
		}
		shown = Math.max(shown, rows.filter(inPlace).length);
		draw();
		dirty();
		var last = mainRow(row);
		if (last) {
			last.querySelector("[data-k='naziv']").focus();
		}
	});
	document.getElementById("cx-pl-upit-add").addEventListener("click", function () {
		upit.push({ id: "", naziv: "", kriteriji: "", poslovnica: placeMark(), vrsta: "usluga" });
		draw();
		dirty();
		var last = upitBody.querySelector("tr:last-child [data-k='naziv']");
		if (last) {
			last.focus();
		}
	});
	more.addEventListener("click", function () {
		shown += PAGE;
		draw();
	});
	if (search) {
		search.addEventListener("input", function (e) {
			e.stopPropagation();
			shown = PAGE;
			draw();
		});
		search.addEventListener("change", function (e) {
			e.stopPropagation();
		});
	}
	segs.forEach(function (b) {
		b.addEventListener("click", function () {
			place = b.getAttribute("data-cx-place") || "";
			segs.forEach(function (o) {
				o.classList.toggle("is-on", o === b);
				o.setAttribute("aria-selected", o === b ? "true" : "false");
			});
			if (placeField) {
				placeField.value = place;
			}
			if (importLink) {
				var url = new URL(importLink.href, window.location.href);
				url.searchParams.set("outlet", place || "webshop");
				url.searchParams.set("za", place || "webshop");
				importLink.href = url.toString();
			}
			var here = new URL(window.location.href);
			if (place) {
				here.searchParams.set("outlet", place);
			} else {
				here.searchParams.delete("outlet");
			}
			window.history.replaceState(null, "", here.toString());
			shown = PAGE;
			if (search) {
				search.value = "";
			}
			draw();
		});
	});

	if (!loaded) {
		var off = document.getElementById("cx-pl-load-error");
		off.textContent = T.unread || "";
		off.hidden = false;
		["cx-pl-add", "cx-pl-upit-add", "cx-pl-save"].forEach(function (id) {
			var b = document.getElementById(id);
			if (b) {
				b.disabled = true;
			}
		});
	}

	function incomplete(row) {
		var own = hasText([ownText(row)], CATALOG_TEXT);
		return own && (!String(row.naziv || "").trim() || !String(row.cijena_redovna || "").trim());
	}
	function showIncomplete(row) {
		if (segs.length && placeOf(row) !== place) {
			segs[codes.indexOf(placeOf(row))].click();
		}
		if (search) {
			search.value = "";
		}
		var at = view().indexOf(row);
		shown = Math.max(shown, at + 1);
		draw();
		var tr = mainRow(row);
		if (!tr) {
			return;
		}
		var first = null;
		["naziv", "cijena_redovna"].forEach(function (key) {
			var field = tr.querySelector('[data-k="' + key + '"]');
			if (!field) {
				openMore(tr, true);
				field = document.getElementById(tr.querySelector("[data-cx-open]").getAttribute("aria-controls")).querySelector('[data-k="' + key + '"]');
			}
			if (!String(row[key] || "").trim()) {
				field.classList.add("is-bad");
				field.setAttribute("aria-invalid", "true");
				first = first || field;
			}
		});
		var msg = el("p", { class: "cx-wz__msg is-bad cx-pl__need", id: "cx-pl-need", role: "alert" }, T.need || "");
		tr.querySelector('[data-k="naziv"]').parentNode.appendChild(msg);
		first.setAttribute("aria-describedby", "cx-pl-need");
		if (first.closest(".cx-pl__xrow")) {
			openMore(tr, true);
		}
		first.focus();
	}

	form.addEventListener("submit", function (e) {
		if (!loaded) {
			e.preventDefault();
			return;
		}
		var missing = rows.filter(incomplete)[0];
		if (missing) {
			e.preventDefault();
			e.stopImmediatePropagation();
			showIncomplete(missing);
			return;
		}
		var sent = rows.map(function (row) {
			var copy = Object.assign({}, row);
			if (!copy.id && copy.datum_auto && isService(copy)) {
				copy.sidrena_datum = "";
			} else if (!copy.id && copy.datum_auto) {
				copy.sidrena_datum = cfg.today || "";
			}
			return copy;
		});
		document.getElementById("cx-pl-catalog-json").value = JSON.stringify(sent);
		document.getElementById("cx-pl-upit-json").value = JSON.stringify(upit);
		document.getElementById("cx-pl-catalog-loaded").value = "1";
		document.getElementById("cx-pl-catalog-cleared").value = catalogShown && !hasText(rows.map(ownText), CATALOG_TEXT) ? "1" : "";
		document.getElementById("cx-pl-upit-cleared").value = upitShown && !hasText(upit, UPIT_TEXT) ? "1" : "";
	});

	draw();
})();

(function () {
	"use strict";

	var form = document.getElementById("cx-pl-oform");
	if (!form) {
		return;
	}
	var cfg = window.cxPricelist || {};
	var T = cfg.texts || {};
	var byId = function (id) {
		return document.getElementById(id);
	};
	var save = byId("cx-pl-o-save");
	var data = null;
	try {
		data = JSON.parse(byId("cx-pl-o-data").textContent);
	} catch (e) {
		data = null;
	}
	if (!data || !Array.isArray(data.places)) {
		byId("cx-pl-o-unread").hidden = false;
		save.disabled = true;
		form.addEventListener("submit", function (e) {
			e.preventDefault();
		});
		return;
	}
	var kind = data.kind;
	var places = data.places;
	var at = "place" === kind ? data.at : -1;
	var me = "place" === kind ? places[at] : null;
	var f = {
		naziv: byId("cx-pl-o-naziv"),
		oblik: byId("cx-pl-o-oblik"),
		adresa: byId("cx-pl-o-adresa"),
		oznaka: byId("cx-pl-o-oznaka"),
		pohrana: byId("cx-pl-o-pohrana"),
	};

	function el(tag, attrs, text) {
		var node = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			node.setAttribute(k, attrs[k]);
		});
		if (text !== undefined) {
			node.textContent = text;
		}
		return node;
	}
	function dirty() {
		form.dispatchEvent(new Event("change", { bubbles: true }));
	}
	function fmt(text, arg) {
		return String(text || "").replace(/%(s|d)/, String(arg));
	}

	function normCode(value) {
		var v = String(value == null ? "" : value)
			.replace(/<[^>]*>/g, "")
			.replace(/%[a-fA-F0-9]{2}/g, "")
			.replace(/[^A-Za-z0-9-]/g, "");
		return v.replace(/^-+|-+$/g, "");
	}
	function key(value) {
		return normCode(value).toUpperCase();
	}
	var archive = (data.archive || []).map(key);
	var locked = !!(me && me.objavljeno);

	function codeToBe() {
		var typed = normCode(f.oznaka.value);
		if ("webshop" === kind) {
			return typed;
		}
		if (!typed) {
			return data.next || "";
		}
		return me && key(typed) === key(me.oznaka) ? me.oznaka : typed.toUpperCase();
	}
	function codeProblem() {
		var typed = normCode(f.oznaka.value);
		if (!typed || locked) {
			return "";
		}
		var k = typed.toUpperCase();
		if ("webshop" === kind) {
			if (k === key(data.web)) {
				return "";
			}
			return places.some(function (p) {
				return key(p.oznaka) === k;
			})
				? fmt(T.placeTaken, typed)
				: "";
		}
		if (me && k === key(me.oznaka)) {
			return "";
		}
		if ("WEBSHOP" === k) {
			return fmt(T.word, k);
		}
		if (k === key(data.web)) {
			return fmt(T.webTaken, k);
		}
		var other = places.some(function (p, i) {
			return i !== at && key(p.oznaka) === k;
		});
		if (other) {
			return fmt(T.taken, k);
		}
		return archive.indexOf(k) !== -1 ? fmt(T.archive, k) : "";
	}

	function setMsg(field, text) {
		var msg = byId(field.id + "-msg");
		var help = byId(field.id + "-help");
		msg.textContent = text || "";
		msg.hidden = !text;
		if (help) {
			help.hidden = !!text;
		}
		field.classList.toggle("is-bad", !!text);
		if (text) {
			field.setAttribute("aria-invalid", "true");
		} else {
			field.removeAttribute("aria-invalid");
		}
		field.setAttribute("aria-describedby", text ? msg.id : help ? help.id : "");
	}

	var asked = 0;
	var timer = 0;
	function fileName() {
		window.clearTimeout(timer);
		timer = window.setTimeout(function () {
			var n = ++asked;
			var body = new URLSearchParams();
			body.set("action", cfg.nameAct || "");
			body.set("nonce", cfg.nameKey || "");
			body.set("webshop", "webshop" === kind ? "1" : "0");
			body.set("oblik", f.oblik.value);
			body.set("adresa", f.adresa ? f.adresa.value : "");
			body.set("oznaka", codeToBe());
			body.set("pohrana", f.pohrana.value);
			fetch(cfg.ajax, { method: "POST", credentials: "same-origin", body: body })
				.then(function (r) {
					return r.json();
				})
				.then(function (j) {
					if (n === asked && j && j.success) {
						byId("cx-pl-o-fname").textContent = String(j.data.file_name || "");
					}
				})
				.catch(function () {});
		}, 300);
	}
	["oblik", "adresa", "oznaka", "pohrana"].forEach(function (k) {
		if (f[k]) {
			f[k].addEventListener("input", function () {
				if ("oznaka" === k) {
					setMsg(f.oznaka, codeProblem());
				} else if (f[k].classList.contains("is-bad") && f[k].value.trim()) {
					setMsg(f[k], "");
				}
				fileName();
			});
		}
	});
	if (f.naziv) {
		f.naziv.addEventListener("input", function () {
			if (f.naziv.value.trim()) {
				setMsg(f.naziv, "");
			}
		});
	}

	var radios = Array.prototype.slice.call(form.querySelectorAll('input[name="cx_pl_mode"]'));
	function mode() {
		var on = radios.filter(function (r) {
			return r.checked;
		})[0];
		return on ? on.value : "svi";
	}
	function showMode() {
		Array.prototype.forEach.call(form.querySelectorAll("[data-cx-extra]"), function (x) {
			x.hidden = x.getAttribute("data-cx-extra") !== mode();
		});
	}
	radios.forEach(function (r) {
		r.addEventListener("change", showMode);
	});

	var labels = data.labels || {};
	var picked = me && Array.isArray(me.products) ? me.products.map(String) : [];
	var chips = byId("cx-pl-o-chips");
	var find = byId("cx-pl-o-find");
	var sugg = byId("cx-pl-o-sugg");
	var pickMsg = byId("cx-pl-o-pick-msg");
	function drawChips() {
		if (!chips) {
			return;
		}
		chips.textContent = "";
		picked.forEach(function (id) {
			var name = labels[id] || "#" + id;
			var chip = el("span", { class: "cx-pl__chip" }, name + " ");
			var x = el("button", { type: "button", class: "cx-pl__x", "data-cx-unpick": id, "aria-label": (T.unpick || "") + " " + name }, "×");
			chip.appendChild(x);
			chips.appendChild(chip);
		});
	}
	function suggest(list) {
		sugg.textContent = "";
		var left = list
			.filter(function (o) {
				return picked.indexOf(String(o.id)) === -1;
			})
			.slice(0, 6);
		left.forEach(function (o) {
			sugg.appendChild(el("button", { type: "button", class: "cx-pl__opt", "data-cx-pick": String(o.id), "data-cx-label": o.label }, o.label));
		});
		if (!left.length) {
			sugg.appendChild(el("div", { class: "cx-pl__none" }, T.noMatch || ""));
		}
		sugg.hidden = false;
	}
	var searched = 0;
	var findTimer = 0;
	function search() {
		var q = find.value.trim();
		window.clearTimeout(findTimer);
		if (!q) {
			sugg.hidden = true;
			return;
		}
		if (!cfg.woo) {
			var low = q.toLowerCase();
			suggest(
				(data.choices || []).filter(function (c) {
					return String(c.label).toLowerCase().indexOf(low) !== -1;
				})
			);
			return;
		}
		if (q.length < 2) {
			sugg.hidden = true;
			return;
		}
		findTimer = window.setTimeout(function () {
			var n = ++searched;
			var url = cfg.ajax + "?action=woocommerce_json_search_products_and_variations&security=" + encodeURIComponent(cfg.findKey || "") + "&term=" + encodeURIComponent(q);
			fetch(url, { credentials: "same-origin" })
				.then(function (r) {
					return r.json();
				})
				.then(function (j) {
					if (n !== searched) {
						return;
					}
					suggest(
						Object.keys(j && "object" === typeof j ? j : {}).map(function (id) {
							return { id: id, label: String(j[id]) };
						})
					);
				})
				.catch(function () {});
		}, 250);
	}
	if (find) {
		drawChips();
		find.addEventListener("input", search);
		sugg.addEventListener("click", function (e) {
			var b = e.target.closest ? e.target.closest("[data-cx-pick]") : null;
			if (!b) {
				return;
			}
			var id = b.getAttribute("data-cx-pick");
			labels[id] = b.getAttribute("data-cx-label");
			picked.push(id);
			find.value = "";
			sugg.hidden = true;
			pickMsg.hidden = true;
			drawChips();
			dirty();
			find.focus();
		});
		chips.addEventListener("click", function (e) {
			var b = e.target.closest ? e.target.closest("[data-cx-unpick]") : null;
			if (!b) {
				return;
			}
			picked = picked.filter(function (id) {
				return id !== b.getAttribute("data-cx-unpick");
			});
			drawChips();
			dirty();
			find.focus();
		});
	}

	function asStored(p) {
		return { id: p.id, naziv: p.naziv, oblik: p.oblik, adresa: p.adresa, oznaka: p.oznaka, pohrana: p.pohrana, dodjela: p.dodjela };
	}
	function asTyped() {
		var m = mode();
		var out = {
			id: me ? me.id : "",
			naziv: f.naziv.value,
			oblik: f.oblik.value,
			adresa: f.adresa.value,
			oznaka: f.oznaka.value,
			pohrana: f.pohrana.value,
			dodjela: "svi" === m ? "svi" : "odabrani",
			products: [],
		};
		var shown = me && Array.isArray(me.products) ? me.products.map(String) : [];
		if ("odabrani" === m) {
			out.products = picked.slice();
			out.products_loaded = shown;
		} else if ("datoteka" === m) {
			out.products_loaded = shown;
		}
		return out;
	}

	var SENT = "cxPlOutletSent";
	var screenKey = kind + ":" + (me ? me.id : "");
	function keep() {
		try {
			var v = {};
			Object.keys(f).forEach(function (k) {
				if (f[k]) {
					v[k] = f[k].value;
				}
			});
			window.sessionStorage.setItem(SENT, JSON.stringify({ at: Date.now(), screen: screenKey, v: v, mode: mode(), picked: picked, labels: labels }));
		} catch (e) {
		}
	}
	function takeBack() {
		var raw = null;
		try {
			raw = window.sessionStorage.getItem(SENT);
			window.sessionStorage.removeItem(SENT);
		} catch (e) {
			return;
		}
		if (!raw || !document.querySelector(".cx-ui .cx-flash--bad")) {
			return;
		}
		var sent = null;
		try {
			sent = JSON.parse(raw);
		} catch (e) {
			return;
		}
		if (!sent || sent.screen !== screenKey || !(Date.now() - (sent.at || 0) < 3600000)) {
			return;
		}
		Object.keys(f).forEach(function (k) {
			if (f[k] && !f[k].readOnly && "string" === typeof sent.v[k]) {
				f[k].value = sent.v[k];
			}
		});
		radios.forEach(function (r) {
			r.checked = r.value === sent.mode;
		});
		picked = Array.isArray(sent.picked) ? sent.picked.map(String) : picked;
		Object.keys(sent.labels || {}).forEach(function (id) {
			labels[id] = labels[id] || sent.labels[id];
		});
		drawChips();
		showMode();
		if (f.oznaka) {
			setMsg(f.oznaka, codeProblem());
		}
		fileName();
		dirty();
	}
	takeBack();

	function problems() {
		var first = null;
		var mark = function (field, text) {
			setMsg(field, text);
			first = first || field;
		};
		if ("webshop" !== kind) {
			if (!f.naziv.value.trim()) {
				mark(f.naziv, T.noName);
			}
			if (!f.oblik.value.trim()) {
				mark(f.oblik, T.noOblik);
			}
			if (!f.adresa.value.trim()) {
				mark(f.adresa, T.noAddress);
			}
		}
		var code = codeProblem();
		if (code) {
			mark(f.oznaka, code);
		}
		if (find && "odabrani" === mode() && !picked.length && !(me && me.vlastiti)) {
			pickMsg.textContent = T.noProducts || "";
			pickMsg.hidden = false;
			first = first || find;
		}
		return first;
	}

	var removing = false;
	function hidden(name, value) {
		var input = form.querySelector('input[name="' + name + '"]');
		if (!input) {
			input = el("input", { type: "hidden", name: name });
			form.appendChild(input);
		}
		input.value = value;
	}
	form.addEventListener("submit", function (e) {
		if (!removing) {
			var first = problems();
			if (first) {
				e.preventDefault();
				e.stopImmediatePropagation();
				first.focus();
				return;
			}
		}
		var list = [];
		places.forEach(function (p, i) {
			if (i === at) {
				if (!removing) {
					list.push(asTyped());
				}
				return;
			}
			list.push(asStored(p));
		});
		if ("new" === kind) {
			list.push(asTyped());
		}
		hidden("cx_outlet_at", "new" === kind ? String(list.length - 1) : String(at));
		byId("cx-pl-o-json").value = JSON.stringify(list);
		byId("cx-pl-o-ok").value = "1";
		byId("cx-pl-o-cleared").value = removing && !list.length ? "1" : "";
		keep();
	});

	var remove = byId("cx-pl-o-remove");
	var sheet = null;
	var opener = null;
	function closeSheet() {
		if (sheet && sheet.querySelector("#cx-pl-o-remove-ok:disabled")) {
			return;
		}
		if (sheet && sheet.parentNode) {
			sheet.parentNode.removeChild(sheet);
		}
		sheet = null;
		if (opener) {
			opener.focus();
		}
	}
	document.addEventListener("keydown", function (e) {
		if (!sheet) {
			return;
		}
		if ("Escape" === e.key) {
			e.preventDefault();
			closeSheet();
			return;
		}
		if ("Tab" !== e.key) {
			return;
		}
		var items = sheet.querySelectorAll("button:not([disabled])");
		if (!items.length) {
			return;
		}
		var first = items[0];
		var last = items[items.length - 1];
		var inside = sheet.contains(document.activeElement);
		if (e.shiftKey && (!inside || document.activeElement === first)) {
			e.preventDefault();
			last.focus();
		} else if (!e.shiftKey && (!inside || document.activeElement === last)) {
			e.preventDefault();
			first.focus();
		}
	});
	if (remove && me) {
		remove.addEventListener("click", function () {
			opener = remove;
			var name = me.naziv || me.oznaka;
			var n = data.own || 0;
			sheet = el("div", { class: "cx-sheet cx-pl__ask", role: "dialog", "aria-modal": "true", "aria-labelledby": "cx-pl-ask-title" });
			var box = el("div", { class: "cx-sheet__box" });
			box.appendChild(el("h2", { class: "cx-pl__ask-title", id: "cx-pl-ask-title" }, fmt(T.askTitle, name)));
			box.appendChild(el("p", { class: "cx-pl__ask-text" }, [T.askNoList, n > 0 ? fmt(T.askItems, n) : "", T.askArchive].filter(Boolean).join(" ")));
			var foot = el("div", { class: "cx-pl__ask-foot" });
			var no = el("button", { type: "button", class: "cx-btn" }, T.cancel || "");
			var yes = el("button", { type: "button", class: "cx-btn cx-pl__danger-btn", id: "cx-pl-o-remove-ok" }, T.askOk || "");
			no.addEventListener("click", closeSheet);
			yes.addEventListener("click", function () {
				removing = true;
				yes.disabled = true;
				if (form.requestSubmit) {
					form.requestSubmit();
				} else {
					save.click();
				}
			});
			foot.appendChild(no);
			foot.appendChild(yes);
			box.appendChild(foot);
			sheet.appendChild(box);
			sheet.addEventListener("click", function (e) {
				if (e.target === sheet) {
					closeSheet();
				}
			});
			(document.querySelector(".cx-ui") || document.body).appendChild(sheet);
			no.focus();
		});
	}
})();

(function () {
	"use strict";

	var card = document.getElementById("cx-pl-card");
	var line = card ? card.querySelector(".cx-flash[data-anchor]") : null;
	if (line && line.scrollIntoView) {
		line.scrollIntoView({ block: "nearest" });
	}
})();
