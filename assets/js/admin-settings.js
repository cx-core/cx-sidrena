(function () {
	"use strict";

	var cfg = window.cxSettings || {};
	var T = cfg.texts || {};
	var root = document.getElementById("cx-set");
	if (root === null) {
		return;
	}

	function el(tag, cls, text) {
		var node = document.createElement(tag);
		if (cls) {
			node.className = cls;
		}
		if (text !== undefined) {
			node.textContent = text;
		}
		return node;
	}
	function fmt(text, a, b) {
		return String(text || "").replace("%1$s", String(a)).replace("%2$s", String(b));
	}

	var monSwitch = root.querySelector('input[name="cx_mon_mail"]');
	var monRows = root.querySelector(".cx-set__mon");
	if (monSwitch && monRows) {
		monSwitch.addEventListener("change", function () {
			monRows.hidden = !monSwitch.checked;
		});
	}

	var testBtn = document.getElementById("cx-set-test-btn");
	var testOut = document.getElementById("cx-set-test");
	var addr = document.getElementById("cx-set-mon-addr");
	if (testBtn && testOut && addr) {
		var label = testBtn.textContent;
		var say = function (kind, text, tell) {
			testOut.textContent = "";
			testOut.className = "cx-set__test" + (kind ? " is-" + kind : "");
			testOut.appendChild(document.createTextNode(text));
			if (tell && cfg.tell) {
				testOut.appendChild(document.createTextNode(" "));
				var a = el("a", "", T.failTell);
				a.href = cfg.tell;
				testOut.appendChild(a);
			}
		};
		testBtn.addEventListener("click", function () {
			var body = new URLSearchParams();
			body.set("action", cfg.mail.action);
			body.set("nonce", cfg.mail.nonce);
			body.set("to", addr.value);
			testBtn.disabled = true;
			testBtn.textContent = T.sending;
			fetch(cfg.ajax, { method: "POST", credentials: "same-origin", body: body })
				.then(function (r) {
					return r.json();
				})
				.then(function (j) {
					var a = j && j.success ? j.data : null;
					if (!a) {
						say("bad", T.fail, true);
					} else if (a.result === "ok") {
						say("ok", fmt(T.ok, a.to, a.at), false);
					} else if (a.result === "bad") {
						say("bad", a.text, false);
					} else if (a.result === "wait") {
						say("warn", T.wait, false);
					} else {
						say("bad", T.fail, true);
					}
				})
				.catch(function () {
					say("bad", T.fail, true);
				})
				.then(function () {
					testBtn.disabled = false;
					testBtn.textContent = label;
				});
		});
	}

	var look = document.getElementById("cx-set-appearance");
	if (look) {
		var colour = document.getElementById("cx_line_color");
		var tipOn = look.querySelector('input[name="sidrena_cijena_enable_tooltip"]');
		var tipRow = look.querySelector(".cx-set__tip");
		var pick = function (name) {
			var r = look.querySelector('input[name="' + name + '"]:checked');
			return r ? r.value : "";
		};
		look.addEventListener("change", function (e) {
			if (e.target && e.target.name === "cx_line_color_mode" && colour) {
				colour.hidden = e.target.value !== "own";
			}
			if (e.target === tipOn && tipRow) {
				tipRow.hidden = !tipOn.checked;
			}
		});
		var pv = document.getElementById("cx-set-preview");
		if (pv && window.CxSidrenaPreview) {
			var draft = function () {
				var n30 = look.querySelector('input[name="cx_n30_display"]');
				var tip = look.querySelector('textarea[name="sidrena_cijena_tooltip"]');
				return {
					prefix: look.querySelector('input[name="sidrena_cijena_prefix"]').value,
					date_style: pick("sidrena_cijena_date_style"),
					line_color: pick("cx_line_color_mode") === "own" && colour ? colour.value : "",
					discount_badge: pick("cx_discount_badge"),
					enable_tooltip: tipOn && tipOn.checked ? "yes" : "no",
					tooltip: tip ? tip.value : "",
					n30_display: n30 ? (n30.checked ? "yes" : "no") : ""
				};
			};
			var api = window.CxSidrenaPreview.mount(pv, { draft: draft() });
			var send = function () {
				api.setDraft(draft());
			};
			look.addEventListener("input", send);
			look.addEventListener("change", send);
		}
	}

	var sampleBtn = document.getElementById("cx-set-sample-btn");
	var samples = cfg.samples || null;
	var sheet = null;
	function closeSample() {
		if (sheet) {
			sheet.parentNode.removeChild(sheet);
			sheet = null;
			if (sampleBtn) {
				sampleBtn.focus();
			}
		}
	}
	function drawSample(kind) {
		var keep = sheet;
		var m = samples[kind];
		sheet = el("div", "cx-sheet cx-set__sample");
		sheet.setAttribute("role", "dialog");
		sheet.setAttribute("aria-modal", "true");
		sheet.setAttribute("aria-labelledby", "cx-set-sample-title");
		var box = el("div", "cx-sheet__box");
		var head = el("div", "cx-tell__head");
		var title = el("h2", "cx-tell__title", T.sample);
		title.id = "cx-set-sample-title";
		var shut = el("button", "button cx-tell__close", T.close);
		shut.type = "button";
		shut.addEventListener("click", closeSample);
		head.appendChild(title);
		head.appendChild(shut);
		box.appendChild(head);
		var seg = el("div", "cx-seg");
		seg.setAttribute("role", "group");
		["late", "outside"].forEach(function (k) {
			var b = el("button", "cx-seg__item" + (k === kind ? " is-on" : ""), T[k]);
			b.type = "button";
			b.setAttribute("aria-pressed", k === kind ? "true" : "false");
			b.addEventListener("click", function () {
				drawSample(k);
			});
			seg.appendChild(b);
		});
		box.appendChild(seg);
		var dl = el("dl", "cx-set__mailhead");
		var field = document.getElementById("cx-set-mon-addr");
		var typed = field ? field.value.trim() : "";
		var to = typed !== "" && field.checkValidity() ? typed : m.to;
		var body = m.body;
		var g = cfg.goesTo;
		if (g && to !== m.to) {
			var want = to.toLowerCase() === String(g.adminEmail).toLowerCase() ? g.admin : g.own;
			[g.admin, g.own].forEach(function (line) {
				if (line && body.slice(-line.length) === line) {
					body = body.slice(0, body.length - line.length) + want;
				}
			});
		}
		[["from", m.from], ["to", to], ["subject", m.subject]].forEach(function (row) {
			dl.appendChild(el("dt", "", T[row[0]]));
			dl.appendChild(el("dd", "", row[1]));
		});
		box.appendChild(dl);
		box.appendChild(el("pre", "cx-set__mailbody", body));
		box.appendChild(el("p", "cx-set__mailnote", T.note));
		sheet.appendChild(box);
		sheet.addEventListener("click", function (e) {
			if (e.target === sheet) {
				closeSample();
			}
		});
		if (keep) {
			keep.parentNode.replaceChild(sheet, keep);
		} else {
			(document.querySelector(".cx-ui") || document.body).appendChild(sheet);
		}
		shut.focus();
	}
	if (sampleBtn && samples) {
		sampleBtn.addEventListener("click", function () {
			drawSample("late");
		});
		document.addEventListener("keydown", function (e) {
			if (sheet && e.key === "Escape") {
				closeSample();
			}
		});
	}
})();
