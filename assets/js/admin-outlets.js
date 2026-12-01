(function ($) {
	"use strict";

	var SENT_KEY = "cxSidrenaOutletsSent";
	var SENT_MAX_AGE = 60 * 60 * 1000;

	function bindPoslovnice() {
		var $form = $("#sidrena-poslovnice-form");
		if (!$form.length || typeof sidrenaCijenaAdmin === "undefined") {
			return;
		}

		var i18n = sidrenaCijenaAdmin.i18n || {};
		var $list = $("#sidrena-poslovnice");
		var $json = $("#sidrena-poslovnice-json");
		var $loaded = $("#sidrena-poslovnice-loaded");
		var $refused = $("#sidrena-poslovnice-refused");
		var $archive = $("#sidrena-poslovnice-archive");
		var $webCode = $("#sidrena_cijena_file_oznaka");
		var $webMsg = $webCode.siblings(".js-msg");
		if (!$list.length || !$json.length) {
			return;
		}
		var woo = !sidrenaCijenaAdmin.standalone;
		var labels = sidrenaCijenaAdmin.productLabels || {};
		var choices = sidrenaCijenaAdmin.catalogChoices || [];
		var uid = 0;

		function fmt(text, args) {
			var next = 0;
			return String(text || "").replace(/%(\d+\$)?s/g, function (m, pos) {
				var k = pos ? parseInt(pos, 10) - 1 : next++;
				return args[k] == null ? "" : String(args[k]);
			});
		}

		function normCode(value) {
			var v = String(value == null ? "" : value)
				.replace(/<[^>]*>/g, "")
				.replace(/%[a-fA-F0-9]{2}/g, "")
				.replace(/[^A-Za-z0-9-]/g, "");
			return v.replace(/^-+|-+$/g, "");
		}

		function codeKey(value) {
			return normCode(value).toUpperCase();
		}

		function idList(value) {
			return ($.isArray(value) ? value : []).map(String);
		}

		var archiveKeys = (function () {
			try {
				return idList(JSON.parse($archive.val() || "[]")).map(codeKey);
			} catch (e) {
				return [];
			}
		})();

		function field(cls, label, $control, helpText, wide) {
			var id = "sidrena-p" + $control.data("uid") + "-" + cls;
			var $wrap = $("<p>", {
				class: "sidrena-poslovnica__field" + (wide ? " sidrena-poslovnica__field--wide" : ""),
			});
			$control.attr("id", id);
			$("<label>", { for: id }).text(label || "").appendTo($wrap);
			$control.appendTo($wrap);
			$("<span>", { class: "cx-field__msg js-msg", id: id + "-msg", hidden: true }).appendTo($wrap);
			if (helpText) {
				$("<span>", { class: "description js-help", id: id + "-help" }).text(helpText).appendTo($wrap);
				$control.attr("aria-describedby", id + "-help");
			}
			return $wrap;
		}

		function textInput(className, value, n, type) {
			return $("<input>", {
				type: type || "text",
				class: className,
				value: value == null ? "" : value,
			}).data("uid", n);
		}

		function productControl(products, n) {
			if (woo) {
				var $select = $("<select>", {
					class: "sidrena-poslovnica__select js-products",
					multiple: "multiple",
					"aria-label": i18n.outletPicked || "",
				});
				products.forEach(function (id) {
					$("<option>", {
						value: id,
						text: labels[id] || "#" + id,
						selected: true,
					}).appendTo($select);
				});
				return $select;
			}

			if (!choices.length) {
				return $("<p>", { class: "description js-products-empty" }).text(i18n.noCatalog || "");
			}

			var selected = {};
			products.forEach(function (id) {
				selected[id] = true;
			});
			var $box = $("<div>", { class: "sidrena-poslovnica__checks js-products" });
			choices.forEach(function (choice) {
				var $label = $("<label>");
				$("<input>", {
					type: "checkbox",
					value: String(choice.id),
					checked: !!selected[String(choice.id)],
				}).appendTo($label);
				$label.append(document.createTextNode(" " + (choice.label || "")));
				$box.append($label);
			});
			return $box;
		}

		function pickerLanguage() {
			var p = window.wc_enhanced_select_params;
			if (!p) {
				return undefined;
			}
			return {
				errorLoading: function () {
					return p.i18n_searching;
				},
				inputTooShort: function (args) {
					var left = args.minimum - args.input.length;
					return 1 === left ? p.i18n_input_too_short_1 : String(p.i18n_input_too_short_n).replace("%qty%", left);
				},
				inputTooLong: function (args) {
					var over = args.input.length - args.maximum;
					return 1 === over ? p.i18n_input_too_long_1 : String(p.i18n_input_too_long_n).replace("%qty%", over);
				},
				loadingMore: function () {
					return p.i18n_load_more;
				},
				maximumSelected: function (args) {
					return 1 === args.maximum
						? p.i18n_selection_too_long_1
						: String(p.i18n_selection_too_long_n).replace("%qty%", args.maximum);
				},
				noResults: function () {
					return p.i18n_no_matches;
				},
				searching: function () {
					return p.i18n_searching;
				},
			};
		}

		function initSelect($card) {
			var $select = $card.find("select.js-products");
			if (!$select.length || typeof $.fn.selectWoo !== "function") {
				return;
			}
			var options = {
				width: "100%",
				placeholder: i18n.searchProducts || "",
				ajax: {
					url: sidrenaCijenaAdmin.ajaxUrl,
					dataType: "json",
					delay: 250,
					data: function (params) {
						return {
							term: params.term,
							action: "woocommerce_json_search_products_and_variations",
							security: sidrenaCijenaAdmin.productSearchNonce,
						};
					},
					processResults: function (data) {
						var results = [];
						if (data && typeof data === "object") {
							$.each(data, function (id, text) {
								results.push({ id: id, text: text });
							});
						}
						return { results: results };
					},
				},
				minimumInputLength: 2,
			};
			var language = pickerLanguage();
			if (language) {
				options.language = language;
			}
			$select.selectWoo(options);
		}

		function card(row) {
			var n = ++uid;
			var products = idList(row.products);
			var locked = !!row.objavljeno;
			var dodjela = "svi" === row.dodjela ? "svi" : "odabrani";
			if (woo && ("bez" === row.dodjela || ("odabrani" === dodjela && !products.length && !!row.id && !!row.vlastiti))) {
				dodjela = "bez";
			}
			var $card = $("<article>", { class: "sidrena-poslovnica" });
			$card.data("row", {
				id: row.id || "",
				loaded: idList(row.products_loaded !== undefined ? row.products_loaded : row.products),
				objavljeno: locked,
				oznaka: row.stored_oznaka !== undefined ? row.stored_oznaka : row.oznaka || "",
				vlastiti: !!row.vlastiti,
				imported: row.imported || null,
			});
			$("<input>", { type: "hidden", class: "js-id", value: row.id || "" }).appendTo($card);
			var $grid = $("<div>", { class: "sidrena-poslovnica__grid" }).appendTo($card);
			field("naziv", i18n.outletName, textInput("js-naziv", row.naziv, n), i18n.outletNameHelp, true).appendTo($grid);
			field("oblik", i18n.outletOblik, textInput("js-oblik", row.oblik, n).attr("aria-required", "true"), i18n.outletOblikHelp).appendTo($grid);
			field("adresa", i18n.outletAddress, textInput("js-adresa", row.adresa, n).attr("aria-required", "true"), i18n.outletAddressHelp).appendTo($grid);
			var $code = textInput("js-oznaka", row.oznaka || "", n).attr("placeholder", i18n.outletCodeEmpty || "");
			if (locked) {
				$code.prop("readOnly", true);
			}
			field("oznaka", i18n.outletCode, $code, locked ? i18n.outletCodeLocked : i18n.outletCodeHelp).appendTo($grid);
			field(
				"pohrana",
				i18n.outletSeq,
				textInput("js-pohrana", row.pohrana || 1, n, "number").attr({ min: row.pohrana_min || row.pohrana || 1, step: 1 }),
				i18n.outletSeqHelp
			).appendTo($grid);

			var group = "sidrena-p" + n + "-dodjela";
			var $set = $("<fieldset>", { class: "sidrena-poslovnica__products" }).appendTo($grid);
			$("<legend>").text(i18n.outletProducts || "").appendTo($set);
			var opts = [
				["svi", i18n.outletAll],
				["odabrani", i18n.outletPicked],
			];
			if (woo) {
				opts.push(["bez", i18n.outletNone]);
			}
			opts.forEach(function (opt) {
				var $label = $("<label>", { class: "sidrena-poslovnica__choice" });
				$("<input>", {
					type: "radio",
					class: "js-dodjela",
					name: group,
					id: group + "-" + opt[0],
					value: opt[0],
					checked: opt[0] === dodjela,
					disabled: "bez" === opt[0] && "bez" !== dodjela && !row.vlastiti,
				}).appendTo($label);
				$label.append(document.createTextNode(" " + (opt[1] || "")));
				$set.append($label);
			});
			if (woo) {
				$("<p>", { class: "description sidrena-poslovnica__none js-none-note", id: group + "-none" }).appendTo($set);
			}
			var $picker = $("<div>", { class: "sidrena-poslovnica__picker js-picker", hidden: "odabrani" !== dodjela }).appendTo($set);
			productControl(products, n).appendTo($picker);
			$("<span>", { class: "cx-field__msg js-msg", id: group + "-msg", hidden: true }).appendTo($picker);
			$("<span>", { class: "description", id: group + "-help" })
				.text(woo ? i18n.outletSearchHelp || "" : i18n.outletProductsHelp || "")
				.appendTo($picker);
			$("<p>", { class: "description sidrena-poslovnica__prices js-prices" }).text(i18n.outletPrices || "").appendTo($set);
			if (woo) {
				noteTexts($card);
			}

			$("<p>", { class: "sidrena-poslovnica__actions" })
				.append(
					$("<button>", {
						type: "button",
						class: "button-link button-link-delete js-remove-outlet",
					})
						.append($("<span>", { class: "dashicons dashicons-trash", "aria-hidden": "true" }))
						.append(document.createTextNode(i18n.removeOutlet || ""))
				)
				.appendTo($card);

			return $card;
		}

		function addCard(row) {
			var $card = card(row);
			$list.append($card);
			initSelect($card);
			return $card;
		}

		function render(rows) {
			$list.empty();
			rows.forEach(function (row) {
				addCard(row || {});
			});
		}

		function dodjelaOf($card) {
			var v = $card.find(".js-dodjela:checked").val();
			return "svi" === v || "bez" === v ? v : "odabrani";
		}

		function fmtCount(text, args) {
			var next = 0;
			return String(text || "").replace(/%(\d+\$)?[sd]/g, function (m, pos) {
				var k = pos ? parseInt(pos, 10) - 1 : next++;
				return args[k] == null ? "" : String(args[k]);
			});
		}

		function importLink(row) {
			if (!row.id || !row.oznaka || !sidrenaCijenaAdmin.importUrl) {
				return null;
			}
			return $("<a>", { href: sidrenaCijenaAdmin.importUrl + "&za=" + encodeURIComponent(row.oznaka) }).text(i18n.outletImportLink || "");
		}

		function noteTexts($card) {
			var row = $card.data("row") || {};
			var choice = dodjelaOf($card);
			var $none = $card.find(".js-none-note");
			var $prices = $card.find(".js-prices");
			if (sidrenaCijenaAdmin.istiCjenik) {
				$none.empty().prop("hidden", true);
				$prices.empty().prop("hidden", true);
				return;
			}
			var off = $card.find(".js-dodjela[value=bez]").prop("disabled");
			$none.empty().prop("hidden", !off);
			if (off) {
				$none.text(row.id ? (i18n.outletNoneLocked || "") + " " : i18n.outletNoneNew || "");
				if (row.id) {
					$none.append(importLink(row));
				}
			}
			var text;
			if ("bez" === choice) {
				text = row.imported && row.imported.on
					? fmtCount(i18n.outletPricesImported, [row.imported.on, row.imported.items || 0])
					: i18n.outletNoneHelp || "";
			} else {
				text = i18n.outletPricesWeb || "";
			}
			$prices.text(text + " ");
			var link = importLink(row);
			if (link) {
				$prices.append(link);
			}
		}

		function pickedProducts($card) {
			var $select = $card.find("select.js-products");
			if ($select.length) {
				var value = $select.val() || [];
				if (!$.isArray(value)) {
					value = [value];
				}
				return value.map(String);
			}

			var ids = [];
			$card.find(".js-products input:checked").each(function () {
				ids.push(String($(this).val()));
			});
			return ids;
		}

		function pickedLabels($card) {
			var out = {};
			$card.find("select.js-products option:selected").each(function () {
				out[String($(this).val())] = $(this).text();
			});
			return out;
		}

		function collectCard($card) {
			var row = $card.data("row") || {};
			var choice = dodjelaOf($card);
			var dodjela = "svi" === choice ? "svi" : "odabrani";
			var out = {
				id: $card.find(".js-id").val() || "",
				naziv: $card.find(".js-naziv").val() || "",
				oblik: $card.find(".js-oblik").val() || "",
				adresa: $card.find(".js-adresa").val() || "",
				oznaka: $card.find(".js-oznaka").val() || "",
				pohrana: $card.find(".js-pohrana").val() || 1,
				dodjela: dodjela,
				products: [],
			};
			if ("odabrani" === choice) {
				out.products = pickedProducts($card);
				out.products_loaded = row.loaded || [];
			} else if ("bez" === choice) {
				out.products_loaded = row.loaded || [];
			}
			return out;
		}

		function collect() {
			var rows = [];
			$list.find(".sidrena-poslovnica").each(function () {
				rows.push(collectCard($(this)));
			});
			return rows;
		}

		function clearMsg($control, $msg) {
			$msg.prop("hidden", true).text("");
			var describedBy = String($control.attr("aria-describedby") || "")
				.split(/\s+/)
				.filter(function (id) {
					return id && id !== $msg.attr("id");
				})
				.join(" ");
			if (describedBy) {
				$control.attr("aria-describedby", describedBy);
			} else {
				$control.removeAttr("aria-describedby");
			}
			$control.removeAttr("aria-invalid").removeClass("cx-field--invalid");
			if ($control[0] && $control[0].setCustomValidity) {
				$control[0].setCustomValidity("");
			}
		}

		function setMsg($control, $msg, text) {
			$msg.text(text).prop("hidden", false);
			var ids = String($control.attr("aria-describedby") || "").split(/\s+/);
			if (ids.indexOf($msg.attr("id")) < 0) {
				ids.unshift($msg.attr("id"));
			}
			$control.attr("aria-describedby", ids.join(" ").trim()).attr("aria-invalid", "true").addClass("cx-field--invalid");
			if ($control[0] && $control[0].setCustomValidity) {
				$control[0].setCustomValidity(text);
			}
		}

		function productsTarget($card) {
			var $search = $card.find(".js-picker .select2-search__field").first();
			if ($search.length) {
				return $search;
			}
			var $check = $card.find(".js-products input[type=checkbox]").first();
			if ($check.length) {
				return $check;
			}
			return $card.find(".js-dodjela[value=odabrani]");
		}

		function clearCard($card) {
			$card.find(".js-naziv, .js-oblik, .js-adresa, .js-oznaka").each(function () {
				var $c = $(this);
				clearMsg($c, $c.siblings(".js-msg"));
			});
			var $pmsg = $card.find(".js-picker > .js-msg");
			$card.find(".js-picker .select2-search__field, .js-products input[type=checkbox], .js-dodjela").each(function () {
				clearMsg($(this), $pmsg);
			});
		}

		function isEmptyNew(sent) {
			return !sent.id && "" === sent.naziv.trim() && "" === sent.adresa.trim() && "" === normCode(sent.oznaka) && !sent.products.length;
		}

		function codeProblems(cards) {
			var taken = {};
			var web = webKey();
			if (web) {
				taken[web] = { webshop: true };
			}
			cards.forEach(function (c) {
				if (c.unchanged) {
					taken[c.key] = { card: c };
				}
			});
			archiveKeys.forEach(function (k) {
				if (k && !taken[k]) {
					taken[k] = { archive: true };
				}
			});
			var out = {};
			cards.forEach(function (c) {
				if (c.skip || c.unchanged) {
					return;
				}
				if (c.id && c.row.objavljeno) {
					out[c.n] = { locked: true };
					return;
				}
				if ("" === c.key) {
					return;
				}
				if (taken[c.key]) {
					out[c.n] = { holder: taken[c.key], code: c.key };
				}
				taken[c.key] = { card: c };
			});
			return out;
		}

		function webKey() {
			return codeKey($webCode.val()) || "001";
		}

		function webShown() {
			return normCode($webCode.val()) || "001";
		}

		function webStoredKey() {
			return codeKey($webCode.length ? $webCode[0].defaultValue : "") || "001";
		}

		function webProblem(cards) {
			if (webKey() === webStoredKey()) {
				return null;
			}
			var web = webKey();
			var hit = null;
			cards.forEach(function (c) {
				if (!hit && !c.skip && c.unchanged && c.key === web) {
					hit = c;
				}
			});
			cards.forEach(function (c) {
				if (!hit && !c.skip && "" !== c.key && c.key === web) {
					hit = c;
				}
			});
			return hit ? { card: hit, code: webShown() } : null;
		}

		function webMessage(code, card) {
			var text = card && card.naziv ? fmt(i18n.outletWebCodeTaken, [code, card.naziv]) : fmt(i18n.outletWebCodeOther, [code]);
			if ("" === codeKey($webCode.val())) {
				text = (i18n.outletWebCodeEmpty || "") + " " + text;
			}
			return text;
		}

		function cardsState() {
			var cards = [];
			$list.find(".sidrena-poslovnica").each(function (n) {
				var $card = $(this);
				var row = $card.data("row") || {};
				var sent = collectCard($card);
				var key = codeKey(sent.oznaka);
				cards.push({
					n: n,
					$card: $card,
					row: row,
					sent: sent,
					choice: dodjelaOf($card),
					id: sent.id,
					key: key,
					naziv: sent.naziv.trim(),
					skip: isEmptyNew(sent),
					unchanged: !!sent.id && "" !== key && key === codeKey(row.oznaka),
				});
			});
			return cards;
		}

		function codeMessage(problem) {
			if (problem.locked) {
				return i18n.outletCodeLocked || "";
			}
			var holder = problem.holder || {};
			if (holder.archive) {
				return fmt(i18n.outletCodeArchive, [problem.code]);
			}
			if (holder.webshop) {
				return fmt(i18n.outletCodeWebshop, [problem.code]);
			}
			if (holder.card && holder.card.naziv) {
				return fmt(i18n.outletCodeTaken, [problem.code, holder.card.naziv]);
			}
			return fmt(i18n.outletCodeOther, [problem.code]);
		}

		function check() {
			var cards = cardsState();
			var codes = codeProblems(cards);
			var wrong = [];
			clearMsg($webCode, $webMsg);
			var web = webProblem(cards);
			if (web) {
				setMsg($webCode, $webMsg, webMessage(web.code, web.card));
				wrong.push($webCode);
			}
			cards.forEach(function (c) {
				clearCard(c.$card);
				if (c.skip) {
					return;
				}
				var $oblik = c.$card.find(".js-oblik");
				var $adresa = c.$card.find(".js-adresa");
				var $code = c.$card.find(".js-oznaka");
				if ("" === c.sent.oblik.trim()) {
					setMsg($oblik, $oblik.siblings(".js-msg"), i18n.outletNoOblik || "");
					wrong.push($oblik);
				}
				if ("" === c.sent.adresa.trim()) {
					setMsg($adresa, $adresa.siblings(".js-msg"), i18n.outletNoAddress || "");
					wrong.push($adresa);
				}
				if (codes[c.n]) {
					setMsg($code, $code.siblings(".js-msg"), codeMessage(codes[c.n]));
					wrong.push($code);
				}
				if ("odabrani" === c.choice && !c.sent.products.length && !c.row.vlastiti) {
					var $target = productsTarget(c.$card);
					setMsg($target, c.$card.find(".js-picker > .js-msg"), i18n.outletNoProducts || "");
					c.$card.find(".js-picker > .js-msg").prop("hidden", false);
					wrong.push($target);
				}
			});
			return wrong;
		}

		function reach($el) {
			var el = $el && $el[0];
			if (!el) {
				return;
			}
			if (el.scrollIntoView) {
				el.scrollIntoView({ block: "center" });
			}
			if (el.focus) {
				el.focus({ preventScroll: true });
			}
			if (el.reportValidity) {
				el.reportValidity();
			}
		}

		function webshopFields() {
			return {
				oblik: $("#sidrena_cijena_file_oblik").val(),
				oznaka: $("#sidrena_cijena_file_oznaka").val(),
				pohrana: $("#sidrena_cijena_file_pohrana").val(),
			};
		}

		function remember() {
			var cards = [];
			$list.find(".sidrena-poslovnica").each(function () {
				var $card = $(this);
				var row = $card.data("row") || {};
				var sent = collectCard($card);
				cards.push({
					id: sent.id,
					naziv: sent.naziv,
					oblik: sent.oblik,
					adresa: sent.adresa,
					oznaka: sent.oznaka,
					pohrana: sent.pohrana,
					dodjela: dodjelaOf($card),
					products: pickedProducts($card),
					products_loaded: row.loaded || [],
					labels: pickedLabels($card),
					objavljeno: !!row.objavljeno,
					stored_oznaka: row.oznaka || "",
				});
			});
			try {
				window.sessionStorage.setItem(
					SENT_KEY,
					JSON.stringify({ at: Date.now(), cards: cards, loaded: readLoaded(), web: webshopFields() })
				);
			} catch (e) {
			}
		}

		function readLoaded() {
			try {
				var ids = JSON.parse($loaded.val() || "[]");
				return $.isArray(ids) ? ids.map(String) : [];
			} catch (e) {
				return [];
			}
		}

		function dropRefusalFromAddress() {
			if (!window.history || "function" !== typeof window.history.replaceState) {
				return;
			}
			var kept = window.location.search
				.replace(/^\?/, "")
				.split("&")
				.filter(function (part) {
					return "" !== part && "cx_outlet_error" !== part.split("=")[0];
				});
			try {
				window.history.replaceState(
					window.history.state,
					"",
					window.location.pathname + (kept.length ? "?" + kept.join("&") : "") + window.location.hash
				);
			} catch (e) {
			}
		}

		function takeSent() {
			var raw = null;
			try {
				raw = window.sessionStorage.getItem(SENT_KEY);
				window.sessionStorage.removeItem(SENT_KEY);
			} catch (e) {
				return null;
			}
			if (!raw) {
				return null;
			}
			try {
				var sent = JSON.parse(raw);
				if (!sent || !$.isArray(sent.cards) || !(Date.now() - (sent.at || 0) < SENT_MAX_AGE)) {
					return null;
				}
				return sent;
			} catch (e) {
				return null;
			}
		}

		function parseRefusal(text) {
			var out = [];
			String(text || "")
				.split("|")
				.forEach(function (part) {
					var m = /^(adresa|vrsta|oznaka|arhiva):(\d+)$/.exec(part.trim());
					var isti = /^isti:([A-Za-z0-9-]+)$/.exec(part.trim());
					if (isti) {
						out.push({ reason: "isti", code: isti[1] });
					} else if (m) {
						out.push({ reason: m[1], n: parseInt(m[2], 10) });
					} else if ("oznaka:webshop" === part.trim()) {
						out.push({ reason: "webshop" });
					} else if ("nepotvrdeno" === part.trim()) {
						out.push({ reason: "nepotvrdeno" });
					} else if ("zauzeto" === part.trim()) {
						out.push({ reason: "zauzeto" });
					}
				});
			return out;
		}

		function showRefused(text) {
			if ($refused.length && text) {
				$refused.text(text).prop("hidden", false);
			}
		}

		function istiText(reasons, rows) {
			var hit = null;
			reasons.forEach(function (r) {
				if (!hit && "isti" === r.reason) {
					hit = r;
				}
			});
			if (!hit) {
				return "";
			}
			var name = hit.code;
			(rows || []).forEach(function (row) {
				if (row && String(row.oznaka) === hit.code && row.naziv) {
					name = String(row.naziv);
				}
			});
			return fmt(i18n.istiRefused || "", [name]);
		}

		function restore(sent, reasons, rows) {
			var now = {};
			rows.forEach(function (row) {
				if (row && row.id) {
					now[String(row.id)] = row;
				}
			});
			var cards = sent.cards.map(function (c) {
				var cur = c.id ? now[String(c.id)] : null;
				var row = $.extend({}, c);
				$.each(c.labels || {}, function (id, text) {
					if (!labels[id]) {
						labels[id] = text;
					}
				});
				if (cur) {
					row.objavljeno = !!cur.objavljeno;
					row.vlastiti = !!cur.vlastiti;
					row.imported = cur.imported || null;
					row.stored_oznaka = cur.oznaka;
					row.pohrana_min = cur.pohrana;
					row.pohrana = Math.max(parseInt(c.pohrana, 10) || 1, parseInt(cur.pohrana, 10) || 1);
					if (row.objavljeno && codeKey(c.oznaka) !== codeKey(cur.oznaka)) {
						row.oznaka = cur.oznaka;
						row.code_locked_now = true;
					}
				} else {
					row.pohrana_min = 1;
				}
				return row;
			});
			render(cards);
			$loaded.val(JSON.stringify($.isArray(sent.loaded) ? sent.loaded : readLoaded()));
			if (sent.web) {
				$("#sidrena_cijena_file_oblik").val(sent.web.oblik);
				$("#sidrena_cijena_file_oznaka").val(sent.web.oznaka);
				var $wp = $("#sidrena_cijena_file_pohrana");
				var min = parseInt($wp.attr("min"), 10) || 1;
				$wp.val(Math.max(min, parseInt(sent.web.pohrana, 10) || 1));
			}

			var $cards = $list.find(".sidrena-poslovnica");
			var state = cardsState();
			var codes = codeProblems(state);
			var other = false;
			var isti = istiText(reasons, rows);
			reasons.forEach(function (r) {
				if ("zauzeto" === r.reason || "isti" === r.reason) {
					return;
				}
				other = true;
				if ("webshop" === r.reason) {
					var holder = null;
					state.forEach(function (c) {
						if (!holder && !c.skip && c.key === webKey()) {
							holder = c;
						}
					});
					setMsg($webCode, $webMsg, webMessage(webShown(), holder) || "");
					return;
				}
				var $card = $cards.eq(r.n);
				if (!$card.length) {
					return;
				}
				var $c;
				var text;
				if ("adresa" === r.reason) {
					$c = $card.find(".js-adresa");
					text = i18n.outletNoAddress;
				} else if ("vrsta" === r.reason) {
					$c = $card.find(".js-oblik");
					text = i18n.outletNoOblik;
				} else if ("arhiva" === r.reason) {
					$c = $card.find(".js-oznaka");
					text = codeMessage({ holder: { archive: true }, code: codeKey($c.val()) });
				} else {
					$c = $card.find(".js-oznaka");
					var problem;
					if (cards[r.n] && cards[r.n].code_locked_now) {
						problem = { locked: true };
					} else if (codes[r.n] && !codes[r.n].locked) {
						problem = codes[r.n];
					} else {
						problem = { holder: {}, code: codeKey($c.val()) };
					}
					text = codeMessage(problem);
				}
				setMsg($c, $c.siblings(".js-msg"), text || "");
			});
			var webToo = reasons.some(function (r) {
				return "webshop" === r.reason;
			});
			showRefused(isti || (webToo ? i18n.outletsRefusedFields : other || !reasons.length ? i18n.outletsRefused : i18n.outletsBusy));
		}

		function storedOnly(reasons) {
			var has = {};
			reasons.forEach(function (r) {
				has[r.reason] = true;
			});
			var why = [];
			if (has.adresa) {
				why.push(i18n.outletsWhyAddress || "");
			}
			if (has.vrsta) {
				why.push(i18n.outletsWhyOblik || "");
			}
			if (has.oznaka || has.arhiva) {
				why.push(i18n.outletsWhyCode || "");
			}
			if (has.webshop) {
				why.push(i18n.outletsWhyWebCode || "");
			}
			if (!why.length) {
				return;
			}
			showRefused(fmt(i18n.outletsRefusedStored, [why.join(" ")]));
		}

		var initial = null;
		try {
			initial = JSON.parse($json.val());
		} catch (e) {
			initial = null;
		}
		if (!$.isArray(initial)) {
			$("#sidrena-poslovnice-unreadable, #sidrena-poslovnice-saveoff").prop("hidden", false);
			$form
				.find("button[type=submit], input[type=submit], #sidrena-poslovnica-add")
				.prop("disabled", true)
				.attr("aria-describedby", "sidrena-poslovnice-unreadable");
			$form.on("submit", function (e) {
				e.preventDefault();
			});
			return;
		}

		var refusal = null;
		try {
			refusal = new URLSearchParams(window.location.search).get("cx_outlet_error");
		} catch (e) {
			refusal = null;
		}
		if (null !== refusal) {
			dropRefusalFromAddress();
		}
		var shownAny = initial.length > 0 || readLoaded().length > 0;
		var sent = takeSent();
		var reasons = null !== refusal ? parseRefusal(refusal) : [];
		var unconfirmed = reasons.some(function (r) {
			return "nepotvrdeno" === r.reason;
		});
		if (unconfirmed) {
			render(initial);
			showRefused(i18n.outletsUnconfirmed || "");
		} else if (null !== refusal && sent) {
			restore(sent, reasons, initial);
		} else {
			render(initial);
			if (null !== refusal) {
				storedOnly(reasons);
				showRefused(istiText(reasons, initial));
			}
		}
		if (
			reasons.some(function (r) {
				return "isti" === r.reason;
			})
		) {
			$("#sidrena_cijena_isti_cjenik").prop("checked", true);
		}

		$("#sidrena-poslovnica-add").on("click", function () {
			var $card = addCard({ oblik: "prodavaonica", oznaka: "", pohrana: 1, dodjela: "svi", products: [] });
			$card.find(".js-naziv").trigger("focus");
		});

		$list.on("click", ".js-remove-outlet", function () {
			$(this).closest(".sidrena-poslovnica").remove();
		});

		$list.on("change", ".js-dodjela", function () {
			var $card = $(this).closest(".sidrena-poslovnica");
			$card.find(".js-picker").prop("hidden", "odabrani" !== dodjelaOf($card));
			var $pmsg = $card.find(".js-picker > .js-msg");
			$card.find(".js-picker .select2-search__field, .js-products input[type=checkbox], .js-dodjela").each(function () {
				clearMsg($(this), $pmsg);
			});
			if (woo) {
				noteTexts($card);
			}
		});

		$webCode.on("input change", function () {
			clearMsg($webCode, $webMsg);
		});

		$list.on("input change", ".js-naziv, .js-oblik, .js-adresa, .js-oznaka", function () {
			clearMsg($(this), $(this).siblings(".js-msg"));
		});
		$list.on("change", "select.js-products, .js-products input[type=checkbox]", function () {
			var $card = $(this).closest(".sidrena-poslovnica");
			var $pmsg = $card.find(".js-picker > .js-msg");
			$card.find(".js-picker .select2-search__field, .js-products input[type=checkbox], .js-dodjela").each(function () {
				clearMsg($(this), $pmsg);
			});
		});

		function openPickers() {
			return $list.find("select.js-products").filter(function () {
				var s = $(this).data("select2");
				return !!(s && s.isOpen && s.isOpen());
			});
		}
		$form.on("mousedown", "button[type=submit], input[type=submit]", function (e) {
			if (openPickers().length) {
				e.stopPropagation();
			}
		});

		$form.on("click", "button[type=submit], input[type=submit]", function (e) {
			var wrong = check();
			if (wrong.length) {
				e.preventDefault();
				var $open = openPickers();
				if (!$open.length) {
					reach(wrong[0]);
					return;
				}
				$open.selectWoo("close");
				window.setTimeout(function () {
					reach(wrong[0]);
				}, 20);
			}
		});

		$form.on("submit", function (e) {
			var wrong = check();
			if (wrong.length) {
				e.preventDefault();
				reach(wrong[0]);
				return;
			}
			$refused.prop("hidden", true).text("");
			$json.val(JSON.stringify(collect()));
			$("#sidrena-poslovnice-ok").val("1");
			var kept = cardsState().some(function (c) {
				return !c.skip;
			});
			$("#sidrena-poslovnice-cleared").val(shownAny && !kept ? "1" : "");
			remember();
		});
	}

	$(function () {
		bindPoslovnice();
	});
})(jQuery);
