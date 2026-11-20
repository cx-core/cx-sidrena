(function ($) {
	"use strict";

	var PARENT_LINES = ".sidrena-cijena--variable, .bazna-najniza30--variable";
	var CARDS = "li.product, .wc-block-product, .wc-block-grid__product, .wp-block-woocommerce-product-template li, .related, .upsells, .cross-sells";
	var CARTS = ".wc-block-mini-cart__drawer, .wp-block-woocommerce-mini-cart-contents, .wc-block-cart, .wp-block-woocommerce-cart, " +
		".wc-block-checkout, .wp-block-woocommerce-checkout, .wc-block-components-order-summary, .wc-block-cart-items, " +
		".wc-block-shopper-list-item, .widget_shopping_cart, .woocommerce-mini-cart, .cart_list, .woocommerce-cart-form, " +
		".cart_totals, #order_review, .woocommerce-checkout-review-order";
	var NOT_MAIN = "dialog, [role='dialog'], [aria-modal='true'], header, footer, [role='banner'], [role='contentinfo']";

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
		var text = config().ownColor ? null : parseRgb(
			window.getComputedStyle(document.documentElement).getPropertyValue("--cx-sidrena-text")
		);
		Array.prototype.forEach.call(nodes, function (el) {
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
		});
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

	function config() {
		return typeof sidrenaCijenaFront !== "undefined" ? sidrenaCijenaFront : {};
	}

	function sidrenaHtml() {
		return config().html || "";
	}

	function scope($form) {
		return $form.closest(".product, .summary, li.product");
	}

	function stripLegacyIcon() {
		document.querySelectorAll(".sidrena-cijena__icon").forEach(function (el) {
			el.remove();
		});

		document.querySelectorAll(".sidrena-cijena__info").forEach(function (info) {
			var tooltip = info.querySelector(".sidrena-cijena__tooltip");
			var parent = info.parentNode;
			if (tooltip && parent) {
				parent.appendChild(tooltip);
				parent.classList.add("sidrena-cijena--has-tooltip");
			}
			info.remove();
		});
	}

	function isNestedPrice(el) {
		if (!el || !el.classList || !el.classList.contains("price")) {
			return false;
		}

		var parent = el.parentElement;
		return !!(parent && parent.closest && parent.closest(".price"));
	}

	function alreadyHasSidrena(el) {
		if (!el) {
			return true;
		}

		if (el.querySelector(".sidrena-cijena")) {
			return true;
		}

		var outer = el.closest && el.closest("p.price, .price");
		if (outer && outer !== el && outer.querySelector(".sidrena-cijena")) {
			return true;
		}

		var next = el.nextElementSibling;
		if (next && next.classList.contains("bazna-najniza30")) {
			next = next.nextElementSibling;
		}
		if (next && next.classList.contains("sidrena-cijena")) {
			return true;
		}

		return false;
	}

	function insertSidrena(el, html) {
		var lowest = el.querySelector(".lowest_price");
		var actual = el.querySelector(".actual_price");

		if (lowest && el.contains(lowest)) {
			var before = el.innerHTML.slice(0, el.innerHTML.toLowerCase().indexOf("lowest_price"));
			if (
				before.indexOf("woocommerce-Price-amount") !== -1 ||
				before.indexOf("<ins") !== -1 ||
				before.indexOf("<del") !== -1 ||
				before.indexOf("actual_price") !== -1
			) {
				lowest.insertAdjacentHTML("beforebegin", html);
				return;
			}
		}

		if (actual) {
			actual.insertAdjacentHTML("afterend", html);
			return;
		}

		el.insertAdjacentHTML("beforeend", html);
	}

	function dedupeIn(root) {
		if (!root) {
			return;
		}

		var nodes = root.querySelectorAll(".sidrena-cijena");
		for (var i = 1; i < nodes.length; i++) {
			nodes[i].remove();
		}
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
		var id = parseInt(config().productId, 10) || 0;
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

	function injectInto(el) {
		var html = sidrenaHtml();
		if (!html || !el || !isPageProductPrice(el)) {
			return;
		}

		if (
			el.classList.contains("elementor-widget-container") &&
			el.querySelector(".price")
		) {
			return;
		}

		if (isNestedPrice(el)) {
			return;
		}

		if (alreadyHasSidrena(el)) {
			dedupeIn(el);
			return;
		}

		insertSidrena(el, html);
		dedupeIn(el);
		stripLegacyIcon();
	}

	function injectBuilderPrices() {
		var html = sidrenaHtml();
		var selectors = config().selectors || [];
		if (!html || !selectors.length) {
			return;
		}

		selectors.forEach(function (selector) {
			try {
				document.querySelectorAll(selector).forEach(injectInto);
			} catch (e) {
			}
		});
	}

	function watchBuilderPrices() {
		var roots = config().watchRoots || [];
		if (!roots.length || typeof MutationObserver === "undefined") {
			return;
		}

		var watched = [];
		var debounceTimer = null;
		var running = false;

		function connectAll() {
			watched.forEach(function (entry) {
				entry.observer.observe(entry.root, { childList: true, subtree: true });
			});
		}

		function disconnectAll() {
			watched.forEach(function (entry) {
				entry.observer.disconnect();
			});
		}

		function runInject() {
			if (running) {
				return;
			}

			running = true;
			disconnectAll();
			try {
				injectBuilderPrices();
				ensureContrast();
			} finally {
				connectAll();
				running = false;
			}
		}

		function scheduleRun() {
			clearTimeout(debounceTimer);
			debounceTimer = setTimeout(runInject, 150);
		}

		roots.forEach(function (selector) {
			document.querySelectorAll(selector).forEach(function (root) {
				var observer = new MutationObserver(scheduleRun);
				observer.observe(root, { childList: true, subtree: true });
				watched.push({ observer: observer, root: root });
			});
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

	function parentPrice($form) {
		return scope($form).find(".price, .wp-block-woocommerce-product-price").filter(function () {
			return !$(this).closest(CARDS + ", .woocommerce-variation-price").length;
		}).first();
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

		var $parentLine = scope($form).find(".sidrena-cijena--variable").filter(function () {
			return !$(this).closest(CARDS + ", .woocommerce-variation-price").length;
		}).first();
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

	function restoreN30($form) {
		scope($form).find(".bazna-najniza30--swapped").each(function () {
			this.innerHTML = $(this).data("cxSidrenaN30");
			$(this).removeClass("bazna-najniza30--swapped");
		});
	}

	function applyVariationN30($form, variation) {
		restoreN30($form);
		var $variationPrice = $form.find(".woocommerce-variation-price");
		if (!variation || !variation.cx_n30_html || $variationPrice.find(".price").length) {
			return;
		}
		var $line = $(variation.cx_n30_html).filter(".bazna-najniza30").first();
		var $parentLine = scope($form).find(".bazna-najniza30--variable").filter(function () {
			return !$(this).closest(CARDS + ", .woocommerce-variation-price").length;
		}).first();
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
		var $variationPrice = $form.find(".woocommerce-variation-price");
		if (!variation || !variation.cx_jm_html || $variationPrice.find(".price").length) {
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

	function applyVariationSidrena($form, variation) {
		var $variationPrice = $form.find(".woocommerce-variation-price");
		if (!variation) {
			return;
		}

		if (variation.sidrena_cijena_inplace) {
			$variationPrice.find(".sidrena-cijena").remove();
			applyInPlace($form, variation);
			applyVariationN30($form, variation);
			applyVariationUnit($form, variation);
			tieCaptions(scope($form).get(0));
			return;
		}
		restoreInPlace($form);
		if (!$variationPrice.length) {
			applyVariationN30($form, variation);
			applyVariationUnit($form, variation);
			return;
		}

		if (variation.sidrena_cijena_html) {
			if (!$variationPrice.find(".sidrena-cijena").length) {
				var $lowest = $variationPrice.find(".lowest_price").first();
				var $sizePrice = $variationPrice.children(".price").first();
				if ($lowest.length) {
					$lowest.before(variation.sidrena_cijena_html);
				} else if ($sizePrice.length) {
					$sizePrice.append(variation.sidrena_cijena_html);
				} else {
					$variationPrice.append(variation.sidrena_cijena_html);
				}
			}

			dedupeIn($variationPrice.get(0));
		}

		if ($variationPrice.find(".sidrena-cijena").length) {
			scope($form).find(".sidrena-cijena--variable").hide();
		}
		if ($variationPrice.find(".bazna-najniza30").length) {
			scope($form).find(".bazna-najniza30--variable").hide();
		}
		applyVariationN30($form, variation);
		applyVariationUnit($form, variation);

		ensureContrast($variationPrice.get(0));
		tieCaptions(scope($form).get(0));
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

	$(function () {
		stripLegacyIcon();
		clearBottomBars();
		$(window).on("load", clearBottomBars);
		injectBuilderPrices();
		ensureContrast();
		watchBuilderPrices();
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

		$(document.body).on(
			"updated_wc_div wcpa_fields_updated wcpa_price_updated",
			function () {
				injectBuilderPrices();
				ensureContrast();
			}
		);

		$("form.variations_form").each(function () {
			var $form = $(this);
			var pending = null;

			function showForVariation(variation) {
				window.clearTimeout(pending);
				pending = null;
				applyVariationSidrena($form, variation);
				injectBuilderPrices();
			}

			$form.on("show_variation", function (event, variation) {
				showForVariation(variation);
			});

			$form.on("found_variation", function (event, variation) {
				window.clearTimeout(pending);
				pending = window.setTimeout(function () {
					showForVariation(variation);
				}, 0);
			});

			$form.on("reset_data hide_variation", function () {
				window.clearTimeout(pending);
				pending = null;
				restoreInPlace($form);
				restoreUnit($form);
				restoreN30($form);
				scope($form).find(PARENT_LINES).show();
				tieCaptions(scope($form).get(0));
				$form.find(".woocommerce-variation-price .sidrena-cijena").remove();
				injectBuilderPrices();
			});
		});
	});
})(jQuery);
