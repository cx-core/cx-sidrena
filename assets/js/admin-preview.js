(function () {
	"use strict";

	var D = window.cxSidrenaPreview || {};
	var T = D.texts || {};
	var KEYS = ["prefix", "discount_badge", "date_style", "line_color", "enable_tooltip", "tooltip"];
	var count = 0;

	function node(tag, cls, text) {
		var el = document.createElement(tag);
		if (cls) {
			el.className = cls;
		}
		if (text !== undefined && text !== null) {
			el.textContent = String(text);
		}
		return el;
	}

	function origin(url) {
		try {
			return new URL(url, window.location.href).origin;
		} catch (e) {
			return "";
		}
	}

	function safeUrl(url) {
		return /^https?:\/\//i.test(String(url || "")) ? String(url) : "";
	}

	function hex(value) {
		var v = String(value || "").trim().toLowerCase();
		if (/^#[0-9a-f]{3}$/.test(v)) {
			return "#" + v[1] + v[1] + v[2] + v[2] + v[3] + v[3];
		}
		return /^#[0-9a-f]{6}$/.test(v) ? v : "";
	}

	function words(prefix) {
		var date = "\\d{1,2}\\.\\d{1,2}\\.\\d{4}\\.?";
		var cuts = [
			["\\s*\\(\\s*" + date + "\\s*\\)\\s*", ""],
			["\\s*:\\s*" + date + "\\s*", ""],
			["\\s+" + date + "\\s*", " "]
		];
		var text = prefix ? String(prefix) : "";
		cuts.forEach(function (cut) {
			text = text.replace(new RegExp(cut[0], "g"), cut[1]);
		});
		return text.split(/\s+/).filter(function (part) {
			return part.length > 0;
		}).join(" ");
	}

	function baznaText(draft, p) {
		var plain = draft.date_style === "plain";
		var w = words(draft.prefix);
		if (w === "" && !plain) {
			w = T.bazna || "Bazna cijena";
		}
		var label = p.date === "" ? w : plain ? (w === "" ? p.date : w + " " + p.date) : w + " (" + p.date + ")";
		return label + (w === "" ? " " : ": ") + p.bazna;
	}

	function badgeText(draft, p) {
		var mode = ["percent", "akcija", "hide"].indexOf(draft.discount_badge) >= 0 ? draft.discount_badge : D.badgeDefault;
		if (!p.badge || mode === "hide") {
			return "";
		}
		if (mode === "percent" && typeof p.percent === "number") {
			return String(T.percent || "−%d%%").replace("%d", String(p.percent)).replace("%%", "%");
		}
		return T.sale || "Sale";
	}

	function drawing(draft, p, small) {
		var shop = node("div", "cx-pv-shop" + (small ? " small" : ""));
		var color = hex(draft.line_color);
		var ph = node("div", "cx-pv-ph");
		var img = node("img");
		img.alt = "";
		img.src = safeUrl(p.image);
		ph.appendChild(img);
		var badge = badgeText(draft, p);
		if (badge) {
			ph.appendChild(node("span", "cx-pv-badge", badge));
		}
		shop.appendChild(ph);
		shop.appendChild(node("h4", "", p.name));
		var price = node("div", "cx-pv-price");
		if (p.sale) {
			price.appendChild(node("del", "", p.regular));
			price.appendChild(document.createTextNode(" "));
			price.appendChild(node("ins", "", p.sale));
		} else {
			price.textContent = p.price;
		}
		shop.appendChild(price);
		var lines = [];
		if (p.sale && p.low && draft.n30_display !== "no") {
			lines.push(node("div", "cx-pv-line", String(T.lowest || "%s").replace("%s", p.low)));
		}
		if (p.unit && !small) {
			lines.push(node("div", "cx-pv-line", p.unit));
		}
		if (p.bazna) {
			var b = node("div", "cx-pv-line", baznaText(draft, p));
			if (draft.enable_tooltip === "yes" && String(draft.tooltip || "").trim() !== "") {
				b.className += " tip";
				b.title = draft.tooltip;
			}
			lines.push(b);
		}
		lines.forEach(function (line) {
			if (color) {
				line.style.color = color;
			}
			shop.appendChild(line);
		});
		return shop;
	}

	function mount(root, opts) {
		var products = D.products || [];
		var draft = {};
		var given = (opts && opts.draft) || {};
		Object.keys(D.saved || {}).forEach(function (k) {
			draft[k] = D.saved[k];
		});
		Object.keys(given).forEach(function (k) {
			draft[k] = given[k];
		});
		var state = { mode: "proizvod", index: 0, ready: false, timer: null, wait: null };
		var name = "cx-pv-frame-" + ++count;

		root.classList.add("cx-pv");
		root.textContent = "";
		var head = node("div", "cx-pv-head");
		head.appendChild(node("span", "cx-pv-title", T.preview || "Preview"));
		var seg = node("span", "cx-pv-seg");
		var segProduct = node("button", "", T.product || "Product");
		var segList = node("button", "", T.list || "List");
		segProduct.type = segList.type = "button";
		seg.appendChild(segProduct);
		seg.appendChild(segList);
		head.appendChild(seg);
		root.appendChild(head);

		if (!products.length && !safeUrl(D.shop)) {
			return { setDraft: function () {}, setMode: function () {}, setProduct: function () {} };
		}
		if (!products.length) {
			state.mode = "popis";
			segProduct.disabled = true;
		}

		var box = node("div", "cx-pv-box");
		var frame = node("iframe", "cx-pv-iframe");
		frame.name = name;
		frame.title = T.preview || "Preview";
		var draw = node("div", "cx-pv-drawing");
		draw.hidden = true;
		box.appendChild(frame);
		box.appendChild(draw);
		root.appendChild(box);

		var chips = node("div", "cx-pv-chips");
		products.forEach(function (p, i) {
			var c = node("button", "cx-pv-chip", p.name);
			c.type = "button";
			c.addEventListener("click", function () {
				api.setProduct(i);
			});
			chips.appendChild(c);
		});
		root.appendChild(chips);
		var drawNote = node("p", "cx-pv-drawnote");
		drawNote.hidden = true;
		drawNote.appendChild(document.createTextNode((T.drawing || "") + " "));
		var link = node("a", "", T.open || "");
		link.target = "_blank";
		link.rel = "noopener";
		drawNote.appendChild(link);
		root.appendChild(drawNote);
		root.appendChild(node("p", "cx-pv-note", T.note || ""));

		var form = node("form");
		form.method = "post";
		form.target = name;
		form.hidden = true;
		root.appendChild(form);

		function url() {
			return state.mode === "popis" ? safeUrl(D.shop) : safeUrl((products[state.index] || {}).url);
		}

		function paint() {
			segProduct.classList.toggle("on", state.mode === "proizvod");
			segList.classList.toggle("on", state.mode === "popis");
			chips.hidden = state.mode === "popis";
			Array.prototype.forEach.call(chips.children, function (c, i) {
				c.classList.toggle("on", i === state.index);
			});
			link.href = url();
			draw.textContent = "";
			if (state.mode === "popis") {
				var grid = node("div", "cx-pv-grid");
				products.slice(0, 3).forEach(function (p) {
					grid.appendChild(drawing(draft, p, true));
				});
				draw.appendChild(grid);
			} else {
				draw.appendChild(drawing(draft, products[state.index], false));
			}
		}

		function showFrame(yes) {
			frame.hidden = !yes;
			draw.hidden = yes;
			drawNote.hidden = yes;
		}

		function send() {
			state.timer = null;
			var target = url();
			if (!target) {
				showFrame(false);
				return;
			}
			form.action = target + (target.indexOf("?") >= 0 ? "&" : "?") + encodeURIComponent(D.query) + "=" + encodeURIComponent(D.nonce);
			form.textContent = "";
			KEYS.concat([D.n30Key]).forEach(function (k) {
				if (draft[k] === undefined || draft[k] === null) {
					return;
				}
				var input = node("input");
				input.type = "hidden";
				input.name = D.field + "[" + k + "]";
				input.value = String(draft[k]);
				form.appendChild(input);
			});
			state.ready = false;
			clearTimeout(state.wait);
			state.wait = setTimeout(function () {
				if (!state.ready) {
					showFrame(false);
				}
			}, D.wait || 6000);
			form.submit();
		}

		function later() {
			paint();
			clearTimeout(state.timer);
			state.timer = setTimeout(send, D.delay || 300);
		}

		window.addEventListener("message", function (e) {
			if (e.source !== frame.contentWindow || e.origin !== origin(url()) || !e.data || e.data.cx !== "preview-ready") {
				return;
			}
			state.ready = true;
			clearTimeout(state.wait);
			showFrame(true);
		});
		segProduct.addEventListener("click", function () {
			api.setMode("proizvod");
		});
		segList.addEventListener("click", function () {
			api.setMode("popis");
		});

		var api = {
			setDraft: function (changes) {
				Object.keys(changes || {}).forEach(function (k) {
					draft[k] = changes[k];
				});
				later();
			},
			setMode: function (mode) {
				state.mode = (mode === "popis" && safeUrl(D.shop)) || !products.length ? "popis" : "proizvod";
				later();
			},
			setProduct: function (index) {
				if (!products.length) {
					return;
				}
				state.index = Math.max(0, Math.min(products.length - 1, Number(index) || 0));
				state.mode = "proizvod";
				later();
			}
		};
		showFrame(true);
		paint();
		send();
		return api;
	}

	window.CxSidrenaPreview = { mount: mount };
})();
