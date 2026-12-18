(function () {
	"use strict";

	var cfg = window.cxUi || {};
	var ui = (window.cxUi = cfg);

	function toast(text) {
		var el = document.getElementById("cx-toast");
		if (!el) {
			el = document.createElement("div");
			el.id = "cx-toast";
			el.className = "cx-toast";
			el.setAttribute("role", "status");
			el.setAttribute("aria-live", "polite");
			(document.querySelector(".cx-ui") || document.body).appendChild(el);
		}
		el.textContent = String(text || "");
		el.classList.add("is-on");
		window.clearTimeout(toast.timer);
		toast.timer = window.setTimeout(function () {
			el.classList.remove("is-on");
		}, 2600);
	}
	ui.toast = toast;

	function writeClipboard(text) {
		var api = navigator.clipboard;
		if (api && window.isSecureContext) {
			return api.writeText(text);
		}
		return new Promise(function (resolve, reject) {
			var area = document.createElement("textarea");
			area.value = text;
			area.setAttribute("readonly", "");
			area.style.position = "fixed";
			area.style.left = "-9999px";
			area.style.top = "0";
			document.body.appendChild(area);
			area.select();
			var ok = false;
			try {
				ok = document.execCommand("copy");
			} catch (e) {
				ok = false;
			}
			document.body.removeChild(area);
			if (ok) {
				resolve();
			} else {
				reject(new Error("copy"));
			}
		});
	}

	document.addEventListener("click", function (e) {
		var btn = e.target.closest ? e.target.closest(".sidrena-cijena-copy, [data-cx-copy]") : null;
		if (!btn) {
			return;
		}
		var text = btn.getAttribute("data-cx-copy") || btn.getAttribute("data-copy") || "";
		if (!text) {
			return;
		}
		if (undefined === btn.cxLabel) {
			btn.cxLabel = btn.innerHTML;
		}
		var restore = function () {
			btn.innerHTML = btn.cxLabel;
		};
		var said = btn.getAttribute("data-cx-toast");
		writeClipboard(text).then(function () {
			btn.textContent = (cfg.copied || "Copied") + (said ? " \u2713" : "");
			if (said) {
				toast(said);
			}
			window.clearTimeout(btn.cxBack);
			btn.cxBack = window.setTimeout(restore, said ? 1300 : 1600);
		});
	});

	var dirty = [];
	function markDirty(form) {
		if (dirty.indexOf(form) === -1) {
			dirty.push(form);
		}
		var bar = form.querySelector(".cx-savebar");
		if (bar) {
			bar.hidden = false;
		}
	}
	function onEdit(e) {
		var form = e.target.form || (e.target.closest ? e.target.closest("form") : null);
		if (form && form.hasAttribute("data-cx-form")) {
			markDirty(form);
		}
	}
	document.addEventListener("input", onEdit);
	document.addEventListener("change", onEdit);
	document.addEventListener("submit", function (e) {
		var i = dirty.indexOf(e.target);
		if (i !== -1) {
			dirty.splice(i, 1);
		}
	});
	document.addEventListener("click", function (e) {
		var discard = e.target.closest ? e.target.closest("[data-cx-discard]") : null;
		if (!discard || !discard.form) {
			return;
		}
		e.preventDefault();
		var i = dirty.indexOf(discard.form);
		if (i !== -1) {
			dirty.splice(i, 1);
		}
		window.location.reload();
	});
	window.addEventListener("beforeunload", function (e) {
		if (dirty.length) {
			e.preventDefault();
			e.returnValue = "";
		}
	});

	function followOldAnchor() {
		var map = cfg.anchors || {};
		var id = window.location.hash.slice(1);
		if (!id || !Object.prototype.hasOwnProperty.call(map, id)) {
			return;
		}
		var to = String(map[id]);
		var here = window.location.href.split("#")[0];
		if (to.split("#")[0] === here) {
			return;
		}
		window.location.replace(to);
	}
	followOldAnchor();
	window.addEventListener("hashchange", followOldAnchor);

	function showFlash() {
		var line = document.querySelector(".cx-ui .cx-flash");
		if (!line) {
			return;
		}
		toast(line.textContent);
		var near = line.getAttribute("data-anchor");
		var to = near ? document.getElementById(near) : null;
		if (to && to.parentNode) {
			to.parentNode.insertBefore(line, to.nextSibling);
		}
	}
	showFlash();

	var tell = cfg.tell || null;
	var sheet = null;
	var opener = null;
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
	function mailto(kind, words) {
		var k = tell.kinds[kind];
		return "mailto:" + tell.mail + "?subject=" + encodeURIComponent(k.subject) + "&body=" + encodeURIComponent(words + "\n\n" + tell.data);
	}
	function closeSheet() {
		if (!sheet) {
			return;
		}
		sheet.parentNode.removeChild(sheet);
		sheet = null;
		if (opener && opener.focus) {
			opener.focus();
		}
	}
	function drawSheet(kind, words, sent) {
		var t = tell.texts;
		var k = tell.kinds[kind];
		var keep = sheet;
		sheet = el("div", "cx-sheet cx-tell");
		sheet.setAttribute("role", "dialog");
		sheet.setAttribute("aria-modal", "true");
		sheet.setAttribute("aria-labelledby", "cx-tell-title");
		sheet.setAttribute("data-kind", kind);
		var box = el("div", "cx-sheet__box");
		var head = el("div", "cx-tell__head");
		var title = el("h2", "cx-tell__title", k.title);
		title.id = "cx-tell-title";
		var shut = el("button", "button cx-tell__close", t.close);
		shut.type = "button";
		shut.addEventListener("click", closeSheet);
		head.appendChild(title);
		head.appendChild(shut);
		box.appendChild(head);
		var body = el("div", "cx-tell__body");
		if (sent) {
			body.appendChild(el("p", "cx-tell__ready", t.ready));
			body.appendChild(el("p", "cx-tell__to", t.readyTo));
			var foot = el("div", "cx-tell__foot");
			var done = el("button", "button button-primary cx-tell__done", t.done);
			done.type = "button";
			done.addEventListener("click", closeSheet);
			foot.appendChild(done);
			body.appendChild(foot);
		} else {
			var seg = el("div", "cx-seg cx-tell__seg");
			seg.setAttribute("role", "group");
			Object.keys(tell.kinds).forEach(function (key) {
				var b = el("button", "cx-seg__item" + (key === kind ? " is-on" : ""), tell.kinds[key].segment);
				b.type = "button";
				b.setAttribute("aria-pressed", key === kind ? "true" : "false");
				b.setAttribute("data-kind", key);
				b.addEventListener("click", function () {
					drawSheet(key, area.value, false);
				});
				seg.appendChild(b);
			});
			body.appendChild(seg);
			var label = el("label", "cx-tell__label", t.field);
			label.setAttribute("for", "cx-tell-text");
			var area = el("textarea", "cx-tell__text");
			area.id = "cx-tell-text";
			area.rows = 4;
			area.placeholder = k.hint;
			area.value = words || "";
			var empty = el("p", "cx-tell__empty", t.empty);
			empty.id = "cx-tell-empty";
			empty.hidden = true;
			body.appendChild(label);
			body.appendChild(area);
			body.appendChild(empty);
			body.appendChild(el("p", "cx-tell__with", t.with));
			body.appendChild(el("pre", "cx-tell__data", tell.data));
			var bottom = el("div", "cx-tell__foot");
			bottom.appendChild(el("span", "cx-tell__from", t.from));
			var send = el("button", "button button-primary cx-tell__send", t.open);
			send.type = "button";
			send.addEventListener("click", function () {
				var words = area.value.replace(/^\s+|\s+$/g, "");
				if (!words) {
					area.classList.add("is-bad");
					area.setAttribute("aria-invalid", "true");
					area.setAttribute("aria-describedby", "cx-tell-empty");
					empty.hidden = false;
					area.focus();
					return;
				}
				ui.tellOpen(mailto(kind, words));
				drawSheet(kind, words, true);
			});
			bottom.appendChild(send);
			body.appendChild(bottom);
		}
		box.appendChild(body);
		sheet.appendChild(box);
		sheet.addEventListener("click", function (e) {
			if (e.target === sheet) {
				closeSheet();
			}
		});
		var wrap = document.querySelector(".cx-ui") || document.body;
		if (keep && keep.parentNode) {
			keep.parentNode.replaceChild(sheet, keep);
		} else {
			wrap.appendChild(sheet);
		}
		var first = sheet.querySelector(sent ? ".cx-tell__done" : ".cx-tell__text");
		if (first) {
			first.focus();
		}
	}
	ui.tellOpen = function (address) {
		window.location.href = address;
	};
	ui.tell = function (kind, from) {
		if (!tell || !tell.kinds[kind]) {
			return;
		}
		opener = from || document.activeElement;
		drawSheet(kind, "", false);
	};
	if (tell) {
		document.addEventListener("click", function (e) {
			var a = e.target.closest ? e.target.closest('a[href^="mailto:"]') : null;
			if (!a || !a.closest(".cx-ui")) {
				return;
			}
			var href = a.getAttribute("href");
			if (href.indexOf("mailto:" + tell.mail) !== 0) {
				return;
			}
			var kind = "bug";
			Object.keys(tell.kinds).forEach(function (key) {
				if (tell.kinds[key].url === href) {
					kind = key;
				}
			});
			e.preventDefault();
			ui.tell(kind, a);
		});
		document.addEventListener("keydown", function (e) {
			if (sheet && (e.key === "Escape" || e.key === "Esc")) {
				closeSheet();
			}
		});
		if (cfg.open && tell.kinds[cfg.open]) {
			ui.tell(cfg.open, null);
		}
	}
})();
