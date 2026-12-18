(function () {
	"use strict";

	var cfg = window.cxSetup || {};
	var T = cfg.texts || {};
	var root = document.getElementById("cx-setup") || document.getElementById("cx-set");
	if (root === null) {
		return;
	}
	var basic = root.id === "cx-set" ? document.getElementById("cx-set-basic") : null;

	function fmt(text, value) {
		return String(text || "").replace("%s", String(value));
	}

	root.addEventListener("change", function (e) {
		var input = e.target;
		if (!input || input.type !== "radio") {
			return;
		}
		var seg = input.closest(".cx-seg");
		if (!seg) {
			return;
		}
		seg.querySelectorAll(".cx-seg__item").forEach(function (item) {
			var r = item.querySelector("input");
			item.classList.toggle("is-on", !!(r && r.checked));
		});
	});

	var form1 = document.getElementById("cx-wz-form-1") || basic;
	if (form1 && document.getElementById("cx-wz-oib")) {
		var oib = document.getElementById("cx-wz-oib");
		var msg = document.getElementById("cx-wz-oib-msg");
		var hint = document.getElementById("cx-wz-oib-hint");
		var label = form1.querySelector('label[for="cx-wz-oib"]');
		var adresa = document.getElementById("cx-wz-adresa");
		var fname = document.getElementById("cx-wz-fname");
		var short = { tvrtka: "OIB", obrt: "MBO", opg: "MIBPG" };
		var tried = false;
		var timer = null;
		var asked = 0;

		var kind = function () {
			var r = form1.querySelector('input[name="cx_legal_kind"]:checked');
			return r ? r.value : "tvrtka";
		};
		var clean = function (raw) {
			return String(raw || "").replace(/[\s.\-]+/g, "").replace(/^HR/i, "");
		};
		var oibValid = function (d) {
			var carry = 10;
			for (var i = 0; i < 10; i++) {
				var sum = (carry + Number(d[i])) % 10;
				carry = ((sum === 0 ? 10 : sum) * 2) % 11;
			}
			return (11 - carry) % 10 === Number(d[10]);
		};
		var mboValid = function (d) {
			var sum = 0;
			for (var i = 0, w = 8; w >= 2; i++, w--) {
				sum += Number(d[i]) * w;
			}
			var rest = sum % 11;
			return (rest < 2 ? 0 : 11 - rest) === Number(d[7]);
		};
		var verdict = function (k, raw) {
			var d = clean(raw);
			if (d === "") {
				return { kind: "", text: "" };
			}
			if (!/^\d+$/.test(d)) {
				return { kind: "bad", text: T.digits };
			}
			if (k === "obrt" || k === "opg") {
				if (d.length === 11) {
					return { kind: "bad", text: T.fizicka };
				}
				if (k === "opg") {
					return d.length >= 6 ? { kind: "ok", text: T.mibpgOk } : { kind: "bad", text: T.mibpgLen };
				}
				if (d.length === 8) {
					return mboValid(d) ? { kind: "ok", text: T.mboOk } : { kind: "warn", text: T.mboBad };
				}
				return { kind: "bad", text: T.mboLen };
			}
			if (d.length === 11) {
				return oibValid(d) ? { kind: "ok", text: T.oibOk } : { kind: "bad", text: T.oibBad };
			}
			return { kind: "bad", text: T.oibLen };
		};
		var show = function () {
			var v = verdict(kind(), oib.value);
			var text = v.text;
			var cls = v.kind;
			if (!text && tried) {
				text = kind() === "tvrtka" ? T.needOib : T.needMb;
				cls = "bad";
			}
			msg.textContent = text;
			msg.className = "cx-wz__msg" + (cls ? " is-" + cls : "");
			oib.classList.toggle("is-bad", cls === "bad");
			oib.classList.toggle("is-ok", cls === "ok");
			return v;
		};
		var name = function () {
			window.clearTimeout(timer);
			timer = window.setTimeout(function () {
				var n = ++asked;
				var body = new URLSearchParams();
				body.set("action", cfg.action);
				body.set("nonce", cfg.nonce);
				body.set("file_oib", oib.value);
				body.set("legal_kind", kind());
				if (adresa) {
					body.set("file_adresa", adresa.value);
				}
				fetch(cfg.ajax, { method: "POST", credentials: "same-origin", body: body })
					.then(function (r) {
						return r.json();
					})
					.then(function (j) {
						if (n !== asked || !j || !j.success) {
							return;
						}
						fname.textContent = "";
						if (!j.data.has_id) {
							var miss = document.createElement("span");
							miss.className = "cx-wz__missing";
							miss.textContent = short[kind()] || "OIB";
							fname.appendChild(miss);
							fname.appendChild(document.createTextNode("_"));
						}
						fname.appendChild(document.createTextNode(String(j.data.file_name || "")));
					})
					.catch(function () {});
			}, 300);
		};
		var relabel = function () {
			var k = kind();
			if (label) {
				label.textContent = T["label_" + k] || "";
			}
			oib.placeholder = k === "opg" ? "" : T["ph_" + k] || "";
			if (hint) {
				hint.hidden = k !== "obrt";
			}
		};

		form1.addEventListener("change", function (e) {
			if (e.target && e.target.name === "cx_legal_kind") {
				relabel();
				show();
				name();
			}
		});
		oib.addEventListener("input", function () {
			show();
			name();
		});
		if (adresa) {
			adresa.addEventListener("input", name);
		}
		form1.addEventListener("submit", function (e) {
			if (e.submitter && e.submitter.name === "cx_skip") {
				return;
			}
			var v = verdict(kind(), oib.value);
			if (v.kind === "ok" || v.kind === "warn" || (basic && v.kind === "")) {
				return;
			}
			e.preventDefault();
			tried = true;
			show();
			oib.scrollIntoView({ block: "center" });
			oib.focus();
		});
		relabel();
		if (oib.value) {
			show();
		}
		name();
	}

	var form2 = document.getElementById("cx-wz-form-2") || basic;
	if (form2 && form2.querySelector("tr.cx-wz__row")) {
		var parse = function (raw) {
			var m = /^\s*(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})\.?\s*$/.exec(String(raw || ""));
			if (!m) {
				return null;
			}
			var d = Number(m[1]);
			var mo = Number(m[2]);
			var y = Number(m[3]);
			var dt = new Date(Date.UTC(y, mo - 1, d));
			if (dt.getUTCFullYear() !== y || dt.getUTCMonth() !== mo - 1 || dt.getUTCDate() !== d) {
				return null;
			}
			return { key: y * 10000 + mo * 100 + d, text: d + "." + mo + "." + y + "." };
		};
		var today = parse(cfg.today);
		var rowOf = function (key) {
			return document.getElementById("cx-wz-row-" + key);
		};
		var ownCheck = function (row) {
			var box = row.querySelector(".cx-wz__own");
			var input = box.querySelector('input[type="text"]');
			var out = box.querySelector(".cx-wz__msg");
			var cls = parse(row.getAttribute("data-class") || cfg.otherDate);
			var v = parse(input.value);
			var text = "";
			var ok = false;
			if (input.value.trim() === "") {
				text = "";
			} else if (!v) {
				text = T.ownForm;
			} else if (cls && v.key < cls.key) {
				text = fmt(cfg.early.text, cls.text.replace(/\.$/, ""));
			} else if (today && v.key > today.key) {
				text = cfg.future;
			} else {
				text = fmt(T.ownOk, v.text);
				ok = true;
			}
			out.textContent = text;
			out.className = "cx-wz__msg" + (text ? (ok ? " is-ok" : " is-bad") : "");
			return ok;
		};
		var follow = function (key, value) {
			form2.querySelectorAll('tr[data-parent="' + key + '"][data-follow="1"]').forEach(function (child) {
				var k = child.getAttribute("data-key");
				var r = child.querySelector('input[name="cx_pick[' + k + ']"][value="' + value + '"]');
				if (r && value !== "drugi") {
					r.checked = true;
					r.dispatchEvent(new Event("change", { bubbles: true }));
					child.setAttribute("data-follow", "1");
				}
			});
		};
		form2.addEventListener("change", function (e) {
			var input = e.target;
			if (!input || input.type !== "radio" || input.name.indexOf("cx_pick[") !== 0) {
				return;
			}
			var row = input.closest("tr");
			var key = row.getAttribute("data-key");
			var box = row.querySelector(".cx-wz__own");
			if (e.isTrusted) {
				row.setAttribute("data-follow", "0");
			}
			if (input.value === "drugi") {
				var cls = key === "other" ? cfg.otherDate : row.getAttribute("data-class");
				box.querySelector('input[type="hidden"]').value = cls;
				box.hidden = false;
				box.querySelector('input[type="text"]').focus();
			} else {
				row.setAttribute("data-class", key === "other" ? cfg.otherDate : input.value);
				box.hidden = true;
				follow(key, input.value);
			}
		});
		form2.addEventListener("input", function (e) {
			var row = e.target && e.target.closest ? e.target.closest("tr") : null;
			if (row && e.target.type === "text") {
				ownCheck(row);
			}
		});
		form2.addEventListener("submit", function (e) {
			var bad = null;
			form2.querySelectorAll("tr.cx-wz__row").forEach(function (row) {
				var key = row.getAttribute("data-key");
				var pick = row.querySelector('input[name="cx_pick[' + key + ']"]:checked');
				if (!bad && pick && pick.value === "drugi" && !ownCheck(row)) {
					bad = row;
				}
			});
			if (!bad) {
				return;
			}
			e.preventDefault();
			var out = bad.querySelector(".cx-wz__own .cx-wz__msg");
			if (!out.textContent) {
				out.textContent = T.ownEmpty;
				out.className = "cx-wz__msg is-bad";
			}
			bad.scrollIntoView({ block: "center" });
			bad.querySelector('.cx-wz__own input[type="text"]').focus();
		});
		form2.querySelectorAll("tr.cx-wz__row").forEach(function (row) {
			if (!row.querySelector(".cx-wz__own").hidden) {
				ownCheck(row);
			}
		});
		var refused = document.querySelector(".cx-ui .cx-flash--bad");
		if (refused && refused.getAttribute("data-anchor")) {
			var at = document.getElementById(refused.getAttribute("data-anchor"));
			if (at) {
				at.scrollIntoView({ block: "center" });
			}
		}
		if (rowOf("other")) {
			rowOf("other").setAttribute("data-class", cfg.otherDate);
		}
	}

	var form3 = document.getElementById("cx-wz-form-3");
	var pv = document.getElementById("cx-wz-preview");
	if (form3 && pv && window.CxSidrenaPreview) {
		var draft = function () {
			var b = form3.querySelector('input[name="cx_badge"]:checked');
			return {
				prefix: form3.querySelector('input[name="cx_prefix"]').value,
				discount_badge: b ? b.value : "",
				n30_display: form3.querySelector('input[name="cx_n30"]').checked ? "yes" : "no"
			};
		};
		var api = window.CxSidrenaPreview.mount(pv, { draft: draft() });
		var send = function () {
			api.setDraft(draft());
		};
		form3.addEventListener("input", send);
		form3.addEventListener("change", send);
	}
})();
