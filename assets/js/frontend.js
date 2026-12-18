(function ($) {
	"use strict";

	var PARENT_LINES = ".sidrena-cijena--variable, .bazna-najniza30--variable";
	var CARDS = "li.product, .wc-block-product, .wc-block-grid__product, .wp-block-woocommerce-product-template li, .related, .upsells, .cross-sells";
	var CARTS = ".wc-block-mini-cart__drawer, .wp-block-woocommerce-mini-cart-contents, .wc-block-cart, .wp-block-woocommerce-cart, " +
		".wc-block-checkout, .wp-block-woocommerce-checkout, .wc-block-components-order-summary, .wc-block-cart-items, " +
		".wc-block-shopper-list-item, .widget_shopping_cart, .woocommerce-mini-cart, .cart_list, .woocommerce-cart-form, " +
		".cart_totals, #order_review, .woocommerce-checkout-review-order";
	var NOT_MAIN = "dialog, [role='dialog'], [aria-modal='true'], header, footer, [role='banner'], [role='contentinfo']";
	var NAV = ".wd-products-nav, .detail-nav-summary";

	function parseRgb(value) {
		var m = /rgba?\(([^)]+)\)/.exec(value || "");
		if (!m) {
			return null;
		}
		var p = m[1].split(/[\s,\/]+/).filter(Boolean).map(Number);
		return { r: p[0], g: p[1], b: p[2], a: p.length > 3 ? p[3] : 1 };
	}

	function luminance(c) {
		function ch(v) {
			v /= 255;
			return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
		}
		return 0.2126 * ch(c.r) + 0.7152 * ch(c.g) + 0.0722 * ch(c.b);
	}

	function backgroundOf(el) {
		for (var e = el; e && e.nodeType === 1; e = e.parentElement) {
			var c = parseRgb(window.getComputedStyle(e).backgroundColor);
			if (c && c.a > 0) {
				return c;
			}
		}
		return { r: 255, g: 255, b: 255, a: 1 };
	}

	function contrast(a, b) {
		var l1 = luminance(a);
		var l2 = luminance(b);
		return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
	}

	function over(c, a, bg) {
		return { r: c.r * a + bg.r * (1 - a), g: c.g * a + bg.g * (1 - a), b: c.b * a + bg.b * (1 - a) };
	}

	function pulled(c, bg) {
		var black = { r: 0, g: 0, b: 0 };
		var white = { r: 255, g: 255, b: 255 };
		var to = contrast(black, bg) >= contrast(white, bg) ? black : white;
		var best = to;
		var lo = 0;
		var hi = 1;
		for (var i = 0; i < 24; i++) {
			var t = (lo + hi) / 2;
			var x = {
				r: Math.round(c.r + (to.r - c.r) * t),
				g: Math.round(c.g + (to.g - c.g) * t),
				b: Math.round(c.b + (to.b - c.b) * t)
			};
			if (contrast(x, bg) >= 4.5) {
				best = x;
				hi = t;
			} else {
				lo = t;
			}
		}
		return "rgb(" + best.r + ", " + best.g + ", " + best.b + ")";
	}

	function ensureContrast(root) {
		var nodes = (root || document).querySelectorAll(
			".sidrena-cijena:not(.cx-sidrena-checked), .bazna-najniza30:not(.cx-sidrena-checked), " +
				".cx-sidrena-jm:not(.cx-sidrena-checked)"
		);
		if (!nodes.length) {
			return;
		}
		var text = textColour();
		Array.prototype.forEach.call(nodes, function (el) {
			if (text && !el.getClientRects().length && checkWhenShown(el)) {
				return;
			}
			checkLine(el, text);
		});
	}

	function textColour() {
		return frontData().ownColor ? null : parseRgb(
			window.getComputedStyle(document.documentElement).getPropertyValue("--cx-sidrena-text")
		);
	}

	function checkLine(el, text) {
		el.classList.add("cx-sidrena-checked");
		if (!text) {
			return;
		}
		var bg = backgroundOf(el);
		if (contrast(over(text, 0.75 * text.a, bg), bg) >= 4.5) {
			return;
		}
		var full = over(text, text.a, bg);
		if (contrast(full, bg) >= 4.5) {
			el.classList.add("cx-sidrena-solid");
			return;
		}
		el.style.setProperty("color", pulled(full, bg), "important");
	}

	var shownObserver = null;

	function checkWhenShown(el) {
		if (typeof IntersectionObserver === "undefined") {
			return false;
		}
		if (!shownObserver) {
			shownObserver = new IntersectionObserver(function (entries) {
				entries.forEach(function (entry) {
					var line = entry.target;
					if (!entry.isIntersecting || !line.getClientRects().length) {
						return;
					}
					shownObserver.unobserve(line);
					if (!line.classList.contains("cx-sidrena-checked")) {
						checkLine(line, textColour());
					}
				});
			});
		}
		shownObserver.observe(el);
		return true;
	}

	function textBox(el) {
		var range = document.createRange();
		range.selectNodeContents(el);
		var rects = Array.prototype.filter.call(range.getClientRects(), function (r) {
			return r.height > 0;
		});
		if (!rects.length) {
			return null;
		}
		return {
			top: Math.min.apply(null, rects.map(function (r) { return r.top; })),
			bottom: Math.max.apply(null, rects.map(function (r) { return r.bottom; }))
		};
	}

	function tieCaptions(root) {
		var nodes = (root || document).querySelectorAll(".bazna-najniza30");
		Array.prototype.forEach.call(nodes, function (el) {
			el.style.marginTop = "";
			if (!el.offsetParent || !el.parentElement) {
				return;
			}
			var bottom = null;
			Array.prototype.forEach.call(el.parentElement.querySelectorAll(".woocommerce-Price-amount"), function (a) {
				if (a.closest(".bazna-najniza30, .sidrena-cijena")) {
					return;
				}
				var box = textBox(a);
				if (box && (bottom === null || box.bottom > bottom)) {
					bottom = box.bottom;
				}
			});
			var caption = textBox(el);
			if (bottom === null || !caption) {
				return;
			}
			var gap = caption.top - bottom;
			if (gap > 2.5) {
				el.style.marginTop = (parseFloat(window.getComputedStyle(el).marginTop) - (gap - 2)) + "px";
			}
		});
	}

	function frontData() {
		if (typeof sidrenaCijenaFront === "undefined") {
			return {};
		}
		return sidrenaCijenaFront;
	}

	function pageLine() {
		var line = frontData().line;
		var html = line && typeof line.html === "string" ? line.html : "";
		return html ? html : "";
	}

	function scope($f) {
		return $f.closest(".product, .summary, li.product");
	}

	function dropOldIcon() {
		var i;
		var icons = document.querySelectorAll(".sidrena-cijena__icon");
		for (i = 0; i < icons.length; i++) {
			icons[i].remove();
		}
		var infos = document.querySelectorAll(".sidrena-cijena__info");
		for (i = 0; i < infos.length; i++) {
			var holder = infos[i].parentNode;
			var tip = infos[i].querySelector(".sidrena-cijena__tooltip");
			if (holder && tip) {
				holder.appendChild(tip);
				holder.classList.add("sidrena-cijena--has-tooltip");
			}
			infos[i].remove();
		}
	}

	function insidePrice(el) {
		if (el && el.classList && el.classList.contains("price")) {
			var up = el.parentElement;
			return Boolean(up && up.closest && up.closest(".price"));
		}
		return false;
	}

	function hasLineAlready(el) {
		if (!el || el.querySelector(".sidrena-cijena")) {
			return true;
		}
		var wrap = el.closest ? el.closest("p.price, .price") : null;
		if (wrap && wrap !== el && wrap.querySelector(".sidrena-cijena")) {
			return true;
		}

		var sib = el.nextElementSibling;
		if (sib && sib.classList.contains("bazna-najniza30")) {
			sib = sib.nextElementSibling;
		}
		return !!sib && sib.classList.contains("sidrena-cijena");
	}

	function placeLine(el, html) {
		var target = el;
		var where = "beforeend";
		var act = el.querySelector(".actual_price");
		if (act) {
			target = act;
			where = "afterend";
		}
		var low = el.querySelector(".lowest_price");
		if (low && el.contains(low)) {
			var markup = el.innerHTML;
			var head = markup.slice(0, markup.toLowerCase().indexOf("lowest_price"));
			var priced = ["woocommerce-Price-amount", "<ins", "<del", "actual_price"].some(function (mark) {
				return head.indexOf(mark) !== -1;
			});
			if (priced) {
				target = low;
				where = "beforebegin";
			}
		}
		target.insertAdjacentHTML(where, html);
	}

	function keepFirstLine(root) {
		var extra = root ? Array.prototype.slice.call(root.querySelectorAll(".sidrena-cijena"), 1) : [];
		extra.forEach(function (node) {
			node.remove();
		});
	}

	function namedProduct(el) {
		for (var e = el; e && e.nodeType === 1 && e !== document.body; e = e.parentElement) {
			var m = /^product-(\d+)$/.exec(e.id || "");
			if (!m) {
				m = /(?:^|\s)post-(\d+)(?:\s|$)/.exec(e.getAttribute("class") || "");
			}
			if (!m) {
				m = /^(\d+)$/.exec(e.getAttribute("data-product_id") || e.getAttribute("data-product-id") || "");
			}
			if (m) {
				return parseInt(m[1], 10);
			}
		}
		return 0;
	}

	function pageProductRoots(id) {
		var roots = [];
		var byId = document.getElementById("product-" + id);
		if (byId) {
			roots.push(byId);
		}
		Array.prototype.forEach.call(document.querySelectorAll(".post-" + id + ", .wp-block-group.woocommerce.product"), function (e) {
			if (e !== document.body && roots.indexOf(e) === -1) {
				roots.push(e);
			}
		});
		return roots;
	}

	function inFixedLayer(el) {
		for (var e = el; e && e.nodeType === 1 && e !== document.body; e = e.parentElement) {
			if (window.getComputedStyle(e).position === "fixed") {
				return true;
			}
		}
		return false;
	}

	function isPageProductPrice(el) {
		var id = parseInt(frontData().productId, 10) || 0;
		if (!id || !el.closest || el.closest(CARDS) || el.closest(CARTS)) {
			return false;
		}
		var named = namedProduct(el);
		if (named) {
			return named === id;
		}
		var roots = pageProductRoots(id);
		if (roots.length) {
			return roots.some(function (r) {
				return r.contains(el);
			});
		}
		return !el.closest(NOT_MAIN) && !inFixedLayer(el);
	}

	function putPageLine(el) {
		var html = pageLine();
		var skip = !html || !el || !isPageProductPrice(el) ||
			(el.classList.contains("elementor-widget-container") && !!el.querySelector(".price")) ||
			insidePrice(el);
		if (skip) {
			return;
		}
		var fresh = !hasLineAlready(el);
		if (fresh) {
			placeLine(el, html);
		}
		keepFirstLine(el);
		if (fresh) {
			dropOldIcon();
		}
	}

	function addPageLines() {
		var html = pageLine();
		var selectors = frontData().selectors || [];
		if (!selectors.length || !html) {
			return;
		}
		selectors.forEach(function (sel) {
			try {
				var hits = document.querySelectorAll(sel);
				for (var i = 0; i < hits.length; i++) {
					putPageLine(hits[i]);
				}
			} catch (e) {
			}
		});
	}

	function watchPagePrices() {
		var roots = frontData().watchRoots || [];
		if (typeof MutationObserver === "undefined" || !roots.length) {
			return;
		}

		var opts = { childList: true, subtree: true };
		var state = { pairs: [], timer: null, busy: false };

		function observeAll() {
			for (var i = 0; i < state.pairs.length; i++) {
				state.pairs[i][0].observe(state.pairs[i][1], opts);
			}
		}

		function stopAll() {
			for (var i = 0; i < state.pairs.length; i++) {
				state.pairs[i][0].disconnect();
			}
		}

		function passOnce() {
			if (state.busy) {
				return;
			}
			state.busy = true;
			stopAll();
			try {
				addPageLines();
				ensureContrast();
			} finally {
				observeAll();
				state.busy = false;
			}
		}

		function later() {
			clearTimeout(state.timer);
			state.timer = setTimeout(passOnce, 150);
		}

		roots.forEach(function (sel) {
			var found = document.querySelectorAll(sel);
			for (var i = 0; i < found.length; i++) {
				var mo = new MutationObserver(later);
				mo.observe(found[i], opts);
				state.pairs.push([mo, found[i]]);
			}
		});
	}

	var LINE = ".sidrena-cijena:not(.cx-sidrena-checked), .bazna-najniza30:not(.cx-sidrena-checked), .cx-sidrena-jm:not(.cx-sidrena-checked)";
	var CAPTION = ".bazna-najniza30";

	function watchAddedLines() {
		if (typeof MutationObserver === "undefined" || !document.body) {
			return;
		}

		var pending = false;
		var contrast = false;
		var roots = [];
		var later = window.requestAnimationFrame || function (fn) {
			return window.setTimeout(fn, 16);
		};

		function run() {
			var todo = roots;
			pending = false;
			roots = [];
			if (contrast) {
				contrast = false;
				ensureContrast();
			}
			todo.forEach(function (root) {
				if (document.body.contains(root) && root.getClientRects().length) {
					tieCaptions(root);
				}
			});
		}

		new MutationObserver(function (mutations) {
			for (var i = 0; i < mutations.length; i++) {
				var added = mutations[i].addedNodes;
				for (var j = 0; j < added.length; j++) {
					var node = added[j];
					if (node.nodeType !== 1) {
						continue;
					}
					if (node.matches(LINE) || node.querySelector(LINE)) {
						contrast = true;
					}
					if (node.matches(CAPTION)) {
						if (node.parentElement && roots.indexOf(node.parentElement) === -1) {
							roots.push(node.parentElement);
						}
					} else if (node.querySelector(CAPTION) && roots.indexOf(node) === -1) {
						roots.push(node);
					}
				}
			}
			if (!pending && (contrast || roots.length)) {
				pending = true;
				later(run);
			}
		}).observe(document.body, { childList: true, subtree: true });
	}

	function lineText(el) {
		var text = el.querySelector(".sidrena-cijena__text");
		return (text || el).textContent.replace(/\s+/g, " ").trim();
	}

	function parentOwn() {
		return !$(this).closest(CARDS + ", " + NAV + ", .woocommerce-variation-price").length;
	}

	function parentPrice($form) {
		return scope($form).find(".price, .wp-block-woocommerce-product-price").filter(parentOwn).first();
	}

	function restoreInPlace($form) {
		scope($form).find(".sidrena-cijena--chosen").remove();
		scope($form).find(".sidrena-cijena--swapped").each(function () {
			this.innerHTML = $(this).data("cxSidrenaParent");
			$(this).removeClass("sidrena-cijena--swapped");
		});
	}

	function applyInPlace($form, variation) {
		restoreInPlace($form);
		if (!variation.sidrena_cijena_html) {
			return;
		}

		var $line = $(variation.sidrena_cijena_html).filter(".sidrena-cijena").first();
		if (!$line.length) {
			return;
		}
		$line.addClass("sidrena-cijena--chosen");

		var $parentLine = scope($form).find(".sidrena-cijena--variable").filter(parentOwn).first();
		if ($parentLine.length) {
			if (lineText($parentLine.get(0)) !== lineText($line.get(0))) {
				$parentLine.data("cxSidrenaParent", $parentLine.get(0).innerHTML).addClass("sidrena-cijena--swapped");
				$parentLine.get(0).innerHTML = $line.get(0).innerHTML;
			}
		} else {
			var $price = parentPrice($form);
			if (!$price.length) {
				$form.find(".woocommerce-variation-price").append($line);
				return;
			}
			var $caption = $price.next(".bazna-najniza30");
			if ($caption.length) {
				$caption.after($line.addClass("cx-sidrena-own-row"));
			} else {
				$price.append($line);
			}
		}

		ensureContrast(scope($form).get(0));
	}

	var REPEAT_HIDDEN = "cx-sidrena-repeat-hidden";

	function shown(el) {
		return !!el && el.getClientRects().length > 0 && window.getComputedStyle(el).visibility !== "hidden";
	}

	function parentPriceShown($form) {
		var $price = parentPrice($form);
		if (!$price.length || !shown($price.get(0))) {
			return false;
		}
		return $price.find(".woocommerce-Price-amount").filter(function () {
			return !$(this).closest(".sidrena-cijena, .bazna-najniza30, .cx-sidrena-jm").length && shown(this);
		}).length > 0;
	}

	function hideRepeatedPrice($variationPrice) {
		$variationPrice.each(function () {
			if (!$(this).hasClass(REPEAT_HIDDEN)) {
				$(this).data("cxSidrenaDisplay", [this.style.getPropertyValue("display"), this.style.getPropertyPriority("display")]);
				$(this).addClass(REPEAT_HIDDEN);
			}
			this.style.setProperty("display", "none", "important");
		});
	}

	function restoreRepeatedPrice($form) {
		$form.find("." + REPEAT_HIDDEN).each(function () {
			var was = $(this).data("cxSidrenaDisplay") || ["", ""];
			if (was[0]) {
				this.style.setProperty("display", was[0], was[1]);
			} else {
				this.style.removeProperty("display");
			}
			$(this).removeClass(REPEAT_HIDDEN);
		});
	}

	function sizeHasPrice($variationPrice) {
		return $variationPrice.not("." + REPEAT_HIDDEN).find(".price").length > 0;
	}

	function restoreN30($form) {
		scope($form).find(".bazna-najniza30--swapped").each(function () {
			this.innerHTML = $(this).data("cxSidrenaN30");
			$(this).removeClass("bazna-najniza30--swapped");
		});
	}

	function applyVariationN30($form, variation) {
		restoreN30($form);
		var $variationPrice = $(".woocommerce-variation-price", $form);
		if (!variation || !variation.cx_n30_html || sizeHasPrice($variationPrice)) {
			return;
		}
		var $line = $(variation.cx_n30_html).filter(".bazna-najniza30").first();
		var $parentLine = scope($form).find(".bazna-najniza30--variable").filter(parentOwn).first();
		if (!$line.length || !$parentLine.length || $parentLine.get(0).innerHTML === $line.get(0).innerHTML) {
			return;
		}
		$parentLine.data("cxSidrenaN30", $parentLine.get(0).innerHTML).addClass("bazna-najniza30--swapped");
		$parentLine.get(0).innerHTML = $line.get(0).innerHTML;
	}

	function restoreUnit($form) {
		scope($form).find(".cx-sidrena-jm--chosen").remove();
	}

	function applyVariationUnit($form, variation) {
		restoreUnit($form);
		var $variationPrice = $(".woocommerce-variation-price", $form);
		if (!variation || !variation.cx_jm_html || sizeHasPrice($variationPrice)) {
			return;
		}
		var $line = $(variation.cx_jm_html).filter(".cx-sidrena-jm").first();
		var $price = parentPrice($form);
		if (!$line.length || !$price.length) {
			return;
		}
		$line.addClass("cx-sidrena-jm--chosen");
		var $bazna = $price.find(".sidrena-cijena").first();
		var $after = $price.nextAll(".sidrena-cijena").first();
		var $last = $price.nextAll(".bazna-najniza30").filter(":visible").last();
		if ($bazna.length) {
			$bazna.before($line);
		} else if ($after.length) {
			$after.before($line.addClass("cx-sidrena-own-row"));
		} else if ($last.length) {
			$last.after($line.addClass("cx-sidrena-own-row"));
		} else {
			$price.append($line);
		}
		ensureContrast(scope($form).get(0));
	}

	function applyVariationSidrena($f, size) {
		if (!size) {
			return;
		}
		var $box = $f.find(".woocommerce-variation-price");
		restoreRepeatedPrice($f);

		var mode = "box";
		if (size.sidrena_cijena_inplace) {
			mode = "inplace";
			if ($box.find(".price").length) {
				if (parentPriceShown($f)) {
					hideRepeatedPrice($box);
				} else {
					mode = "box-keep";
				}
			}
		}

		if (mode === "inplace") {
			$box.find(".sidrena-cijena").remove();
			applyInPlace($f, size);
		} else {
			restoreInPlace($f);
		}

		var boxed = mode !== "inplace" && $box.length > 0;
		if (boxed && size.sidrena_cijena_html) {
			if ($box.find(".sidrena-cijena").length === 0) {
				var $at = $box.find(".lowest_price").first();
				if ($at.length > 0) {
					$at.before(size.sidrena_cijena_html);
				} else {
					$at = $box.children(".price").first();
					($at.length > 0 ? $at : $box).append(size.sidrena_cijena_html);
				}
			}
			keepFirstLine($box.get(0));
		}

		if (boxed && mode === "box") {
			if ($box.find(".sidrena-cijena").length > 0) {
				scope($f).find(".sidrena-cijena--variable").hide();
			}
			if ($box.find(".bazna-najniza30").length > 0) {
				scope($f).find(".bazna-najniza30--variable").hide();
			}
		}

		applyVariationN30($f, size);
		applyVariationUnit($f, size);
		if (boxed) {
			ensureContrast($box.get(0));
		}
		if (boxed || mode === "inplace") {
			tieCaptions(scope($f).get(0));
		}
	}

	function clearBottomBars() {
		var link = document.querySelector(".cx-sidrena-cjenik-link");
		if (!link || !document.elementsFromPoint) {
			return;
		}

		var vh = window.innerHeight;
		var cover = 0;
		[0.2, 0.5, 0.8].forEach(function (fx) {
			document.elementsFromPoint(window.innerWidth * fx, vh - 2).forEach(function (el) {
				for (var e = el; e && e !== document.body && e !== document.documentElement; e = e.parentElement) {
					if (getComputedStyle(e).position === "fixed") {
						var r = e.getBoundingClientRect();
						if (r.height > 0 && r.height < vh / 3 && r.bottom >= vh - 2) {
							cover = Math.max(cover, vh - r.top);
						}
						break;
					}
				}
			});
		});
		link.style.marginBottom = cover > 0 ? Math.ceil(cover) + "px" : "";
	}

	function followStickyBar() {
		var bar = document.querySelector(".sticky-add-to-cart");
		if (!bar || typeof ResizeObserver === "undefined" || !bar.querySelector(".sticky-add-to-cart__product > .bazna-najniza30")) {
			return;
		}
		var body = document.body;
		var own = body.style.getPropertyValue("padding-bottom");
		var ownPriority = body.style.getPropertyPriority("padding-bottom");
		var set = false;
		new ResizeObserver(function () {
			if (set) {
				body.style.setProperty("padding-bottom", own, ownPriority);
				set = false;
			}
			if (!bar.classList.contains("sticky-add-to-cart--active")) {
				return;
			}
			var need = Math.ceil(bar.getBoundingClientRect().height);
			if (need > parseFloat(getComputedStyle(body).paddingBottom)) {
				body.style.setProperty("padding-bottom", need + 2 + "px");
				set = true;
			}
		}).observe(bar);
	}

	$(function () {
		dropOldIcon();

		clearBottomBars();
		$(window).on("load", clearBottomBars);
		followStickyBar();

		addPageLines();
		ensureContrast();
		watchPagePrices();
		watchAddedLines();

		if (document.fonts && document.fonts.ready) {
			document.fonts.ready.then(function () {
				tieCaptions();
			});
		} else {
			tieCaptions();
		}
		var resizeTimer = null;
		$(window).on("resize orientationchange", function () {
			window.clearTimeout(resizeTimer);
			resizeTimer = window.setTimeout(function () {
				tieCaptions();
				clearBottomBars();
			}, 200);
		});

		$(document.body).on("updated_wc_div wcpa_fields_updated wcpa_price_updated", function () {
			addPageLines();
			ensureContrast();
		});

		$("form.variations_form").each(function (n, form) {
			var $f = $(form);
			var timer = null;

			function showSize(size) {
				clearTimeout(timer);
				timer = null;
				applyVariationSidrena($f, size);
				addPageLines();
			}

			$f.on("show_variation", function (e, size) {
				showSize(size);
			});

			$f.on("found_variation", function (e, size) {
				clearTimeout(timer);
				timer = setTimeout(function () {
					showSize(size);
				}, 0);
			});

			$f.on("reset_data hide_variation", function () {
				clearTimeout(timer);
				timer = null;
				restoreInPlace($f);
				restoreUnit($f);
				restoreN30($f);
				restoreRepeatedPrice($f);
				scope($f).find(PARENT_LINES).show();
				tieCaptions(scope($f).get(0));
				$f.find(".woocommerce-variation-price .sidrena-cijena").remove();
				addPageLines();
			});
		});
	});
})(jQuery);
