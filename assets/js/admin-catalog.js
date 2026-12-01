(function ($) {
	"use strict";

	function bindCatalogRepeater() {
		var $form = $("#sidrena-cijena-catalog-form");
		if (!$form.length) {
			return;
		}

		var i18n = typeof sidrenaCijenaAdmin !== "undefined" ? sidrenaCijenaAdmin.i18n || {} : {};
		var $json = $("#sidrena-cijena-catalog-json");
		var $tbody = $("#sidrena-cijena-catalog tbody");
		var $count = $("#sidrena-cijena-catalog-count");

		// For text and for a value="" attribute: a quote in a name ended the attribute, so the field showed only what
		// came before it, and a save stored that (CX-SID-142). .html() of a text node does not escape quotes.
		function escAttr(value) {
			return $("<div>")
				.text(value == null ? "" : String(value))
				.html()
				.replace(/"/g, "&quot;")
				.replace(/'/g, "&#39;");
		}

		// CX-SID-142: a list that does not parse is never replaced by an empty one. Its part shows Norman's C1, nothing
		// can be added or saved (C2 under the button), and the form is not sent. Only a page that read both lists says so
		// to the server (_loaded), and _cleared says the owner deleted every row the page showed.
		var CATALOG_TEXT = ["naziv", "sku", "marka", "url", "cijena_redovna", "cijena_akcijska", "naziv_posebnog_oblika", "jedinica_mjere", "cijena_jedinice_mjere", "sidrena_cijena", "sidrena_datum", "cjm_suffix"];
		var UPIT_TEXT = ["naziv", "kriteriji"];

		// A row's own text: the date the form gave a new row (CX-SID-136, datum_auto) is not the owner's.
		function ownText(row) {
			return row && row.datum_auto ? $.extend({}, row, { sidrena_datum: "" }) : row;
		}

		function hasText(rows, fields) {
			return rows.some(function (row) {
				return fields.some(function (key) {
					return row && row[key] != null && $.trim(String(row[key])) !== "";
				});
			});
		}

		function readList($field) {
			try {
				var list = JSON.parse($field.val());
				return $.isArray(list) ? list : null;
			} catch (e) {
				return null;
			}
		}

		function showLoadError($box) {
			$box.addClass("notice notice-error inline").prop("hidden", false);
			// Filled after it is shown, so a screen reader announces it (role=alert). The text is the server's.
			$box.html("<p>" + ($box.attr("data-cx-message") || "") + "</p>");
		}

		function emptyRow(partial) {
			return $.extend(
				{
					id: "",
					naziv: "",
					sku: "",
					marka: "",
					barkod: "",
					url: "",
					cijena_redovna: "",
					cijena_akcijska: "",
					naziv_posebnog_oblika: "",
					jedinica_mjere: "",
					cijena_jedinice_mjere: "",
					sidrena_cijena: "",
					sidrena_datum: "",
					vrsta: "proizvod",
					poslovnica: "",
					dostupnost: "dostupno",
					cjm: "",
					cjm_suffix: "",
					neobjavljeno: false,
					bez_bazne: false,
					datum_auto: false,
				},
				partial || {}
			);
		}

		// Placeholders show what will apply, never the default date of goods to a service (CX-SID-130).
		function isService(row) {
			return row.vrsta === "usluga";
		}

		// CX-SID-136 (Hrvoje 5093) and CX-SID-232: a new row, goods or a service, starts with today's date in its date
		// field, a value the owner changes when the item is offered from before. Until the owner types in that field the
		// date is the form's (datum_auto): it does not make a row non-empty. Saved, it is a goods row's own date; a service
		// left with it is new from today (the server's rule of a new service, CX-SID-130).
		function autoDate() {
			return i18n.todayValue || "";
		}

		function dateValue(row) {
			return row.datum_auto && !row.id ? autoDate() : row.sidrena_datum;
		}

		// A date d.m.Y. as a number YYYYMMDD, 0 when it is not one (CX_Sidrena_Catalog::ymd()).
		function ymd(date) {
			var m = /^\s*(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})\.?\s*$/.exec(String(date || ""));
			return m ? parseInt(m[3], 10) * 10000 + parseInt(m[2], 10) * 100 + parseInt(m[1], 10) : 0;
		}

		// CX-SID-244: empty or a real date, as the server reads one (CX_Sidrena_Money::is_real_date(), the same rule):
		// d.m.Y, leading zeros and the final dot optional, a day the calendar has. Only ASCII whitespace, and dots at the
		// end count as one, as the date is stored. A future date is real.
		function isRealDate(value) {
			var t = String(value === undefined || value === null ? "" : value).replace(/^[ \t\n\v\f\r]+|[ \t\n\v\f\r]+$/g, "");
			if (!t) {
				return true;
			}
			var m = /^(\d{1,2})\.[ \t\n\v\f\r]*(\d{1,2})\.[ \t\n\v\f\r]*(\d{4})$/.exec(t.replace(/\.+$/, ""));
			if (!m) {
				return false;
			}
			var d = parseInt(m[1], 10);
			var mo = parseInt(m[2], 10);
			var y = parseInt(m[3], 10);
			var leap = (y % 4 === 0 && y % 100 !== 0) || y % 400 === 0;
			var days = [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
			return y >= 1 && mo >= 1 && mo <= 12 && d >= 1 && d <= days[mo - 1];
		}

		// Norman W1 (CX-SID-244): under a date that is not a real date, typed or stored, the same line; it stands in for
		// F1/F2 while it shows, and the field is described by it. Yellow as the row's other marks, never red: Save sends.
		function badDateHtml(row, id) {
			var bad = !isRealDate(dateValue(row));
			return (
				'<p class="sidrena-cijena-unpub sidrena-cijena-datum-bad js-datum-bad" role="status" id="' +
				id +
				'"' +
				(bad ? "" : " hidden") +
				">" +
				escAttr(i18n.badDate || "") +
				"</p>"
			);
		}

		function syncBadDate($tr) {
			var $datum = $tr.find(".js-datum");
			var $bad = $tr.find(".js-datum-bad");
			var $help = $tr.find(".js-datum-help");
			var bad = !isRealDate($datum.val());
			$bad.prop("hidden", !bad);
			$help.prop("hidden", bad);
			if (bad) {
				$datum.attr("aria-describedby", $bad.attr("id"));
			} else if ($help.length) {
				$datum.attr("aria-describedby", $help.attr("id"));
			} else {
				$datum.removeAttr("aria-describedby");
			}
		}

		// A new service whose date is still the form's, empty or today's: the server gives it today's regular price as its
		// bazna (CX-SID-232, Norman d). Any other date is the day it was offered from, with its own bazna.
		function newFromToday(row) {
			return (
				isService(row) &&
				!row.id &&
				(row.datum_auto || !$.trim(row.sidrena_datum || "") || ymd(row.sidrena_datum) === ymd(i18n.todayValue))
			);
		}

		// Norman F1 and F2: under the date of a new row, what to write when the item is offered from before, by its Type.
		// A saved row has its date.
		var helpSeq = 0;
		function dateHelpText(row) {
			return isService(row) ? i18n.datumHelpUsluga || "" : i18n.datumHelpRoba || "";
		}

		function dateHelpHtml(row, id) {
			if (row.id || !(i18n.datumHelpRoba || i18n.datumHelpUsluga)) {
				return "";
			}
			return (
				'<p class="description sidrena-cijena-datum-help js-datum-help" id="' +
				id +
				'"' +
				(isRealDate(dateValue(row)) ? "" : " hidden") +
				">" +
				escAttr(dateHelpText(row)) +
				"</p>"
			);
		}

		function datePlaceholder(row) {
			if (!isService(row)) {
				return i18n.datePlaceholder || "";
			}
			if (!row.id) {
				return i18n.todayDate || "";
			}
			// A stored service shows the date it is published with; one that is not in the price list shows none, so its
			// empty field does not read as filled (Norman 130 SHOULD 2).
			return row.neobjavljeno ? "" : row.datum_usluge || "";
		}

		// Norman d: "Redovna cijena" only while the new service's date is today's; once the owner changes it the field is
		// empty, so it does not look filled while the service stays out of the price list.
		function baznaPlaceholder(row) {
			return newFromToday(row) ? i18n.regularPrice || "" : "";
		}

		function unpubHtml(row) {
			return (
				(row.neobjavljeno
					? '<input type="hidden" class="js-unpub" value="1" /><p class="sidrena-cijena-unpub" role="status">' +
					  escAttr(i18n.unpubRow || "") +
					  "</p>"
					: "") +
				// CX-SID-133 (Norman 3272, Rook 3273): a product saved without a bazna cijena, marked as a service is.
				(row.bez_bazne
					? '<input type="hidden" class="js-nobazna" value="1" /><p class="sidrena-cijena-unpub" role="status">' +
					  escAttr(i18n.noBaznaRow || "") +
					  "</p>"
					: "")
			);
		}

		function syncServiceRow($tr) {
			var $datum = $tr.find(".js-datum");
			var row = {
				id: $.trim($tr.find(".js-id").val() || ""),
				vrsta: $tr.find(".js-vrsta").val() === "usluga" ? "usluga" : "proizvod",
				neobjavljeno: $tr.find(".js-unpub").length > 0,
				datum_usluge: $datum.attr("data-datum-usluge") || "",
				sidrena_datum: $datum.val() || "",
				datum_auto: $datum.attr("data-datum-auto") === "1",
			};
			$tr.find(".js-datum-help").text(dateHelpText(row));
			$datum.attr("placeholder", datePlaceholder(row));
			$tr.find(".js-sidrena").attr("placeholder", baznaPlaceholder(row));
		}

		function iconButton(cls, icon, label, extraClass) {
			return (
				'<button type="button" class="sidrena-cijena-icon-btn ' +
				(extraClass || "") +
				" " +
				cls +
				'" title="' +
				escAttr(label) +
				'" aria-label="' +
				escAttr(label) +
				'">' +
				'<span class="dashicons ' +
				icon +
				'" aria-hidden="true"></span>' +
				"</button>"
			);
		}

		function shortcodeFor(id) {
			id = $.trim(String(id || ""));
			if (!id) {
				return "";
			}
			var prefix = typeof sidrenaCijenaAdmin !== "undefined" && sidrenaCijenaAdmin.catalogIdPrefix ? sidrenaCijenaAdmin.catalogIdPrefix : "";
			return '[sidrena-cijena id="' + prefix + id + '"]';
		}

		function shortcodeCell(id) {
			var code = shortcodeFor(id);
			if (!code) {
				return (
					'<td class="sidrena-cijena-catalog-shortcode"><span class="sidrena-cijena-catalog-shortcode__empty">' +
					escAttr(i18n.saveForCode || "Save price list for shortcode") +
					"</span></td>"
				);
			}
			return (
				'<td class="sidrena-cijena-catalog-shortcode">' +
				'<code class="js-shortcode">' +
				escAttr(code) +
				"</code>" +
				'<button type="button" class="sidrena-cijena-icon-btn sidrena-cijena-copy" data-copy="' +
				escAttr(code) +
				'" title="' +
				escAttr(i18n.copyShortcode || "Copy shortcode") +
				'" aria-label="' +
				escAttr(i18n.copyShortcode || "Copy shortcode") +
				'">' +
				'<span class="dashicons dashicons-clipboard" aria-hidden="true"></span>' +
				"</button>" +
				"</td>"
			);
		}

		function cjmStored(row) {
			if (sidrenaCijenaAdmin && sidrenaCijenaAdmin.cjmEnabled) {
				return "";
			}
			return (
				'<input type="hidden" class="js-cjm-stored" value="' +
				escAttr(row.cjm === "yes" ? "yes" : "") +
				'" />' +
				'<input type="hidden" class="js-cjm-suffix" value="' +
				escAttr(row.cjm_suffix) +
				'" />'
			);
		}

		function cjmCell(row) {
			var enabled = !!(sidrenaCijenaAdmin && sidrenaCijenaAdmin.cjmEnabled);
			if (!enabled) {
				return "";
			}
			var on = row.cjm === "yes";
			return (
				'<td class="sidrena-cijena-cjm">' +
				'<label class="sidrena-cijena-catalog-cjm"><input type="checkbox" class="js-cjm sidrena-cijena-cjm-toggle" value="yes"' +
				(on ? " checked" : "") +
				" /> " +
				escAttr(i18n.cjm || "CJM") +
				"</label>" +
				'<span class="sidrena-cijena-cjm-suffix"' +
				(on ? "" : " hidden") +
				"><input type=\"text\" class=\"js-cjm-suffix\" placeholder=\"" +
				escAttr(i18n.cjmPlaceholder || "per kg/l") +
				'" value="' +
				escAttr(row.cjm_suffix) +
				'" /></span></td>'
			);
		}

		function vrstaCell(row) {
			var vrsta = row.vrsta === "usluga" ? "usluga" : "proizvod";
			return (
				'<td><select class="js-vrsta">' +
				'<option value="proizvod"' +
				(vrsta === "proizvod" ? " selected" : "") +
				">" +
				escAttr(i18n.vrstaProizvod || "Product") +
				"</option>" +
				'<option value="usluga"' +
				(vrsta === "usluga" ? " selected" : "") +
				">" +
				escAttr(i18n.vrstaUsluga || "Service") +
				"</option>" +
				"</select></td>"
			);
		}

		function rowHtml(row) {
			row = emptyRow(row);
			var helpId = "sidrena-cijena-datum-help-" + ++helpSeq;
			var help = dateHelpHtml(row, helpId);
			var badId = "sidrena-cijena-datum-bad-" + helpSeq;
			var described = !isRealDate(dateValue(row)) ? badId : help ? helpId : "";
			return (
				"<tr>" +
				'<td><input type="hidden" class="js-id" value="' +
				escAttr(row.id) +
				'" />' +
				'<input type="hidden" class="js-poslovnica" value="' +
				escAttr(row.poslovnica) +
				'" />' +
				cjmStored(row) +
				'<input type="text" class="js-naziv regular-text" value="' +
				escAttr(row.naziv) +
				'" />' +
				unpubHtml(row) +
				"</td>" +
				// The columns every row needs first (CX-SID-100), as the table head in tab-proizvodi.php. Reading and
				// saving go by class, not by position.
				'<td><input type="url" class="js-url" value="' +
				escAttr(row.url) +
				'" /></td>' +
				'<td><input type="text" class="js-regular" inputmode="decimal" value="' +
				escAttr(row.cijena_redovna) +
				'" /></td>' +
				'<td><input type="text" class="js-sidrena" inputmode="decimal" placeholder="' +
				escAttr(baznaPlaceholder(row)) +
				'" value="' +
				escAttr(row.sidrena_cijena) +
				'" /></td>' +
				"<td>" +
				'<input type="text" class="js-datum" data-datum-usluge="' +
				escAttr(row.datum_usluge || "") +
				'"' +
				(row.datum_auto && !row.id ? ' data-datum-auto="1"' : "") +
				(described ? ' aria-describedby="' + described + '"' : "") +
				' placeholder="' +
				escAttr(datePlaceholder(row)) +
				'" value="' +
				escAttr(dateValue(row)) +
				'" />' +
				help +
				badDateHtml(row, badId) +
				"</td>" +
				shortcodeCell(row.id) +
				'<td><input type="text" class="js-sale" inputmode="decimal" value="' +
				escAttr(row.cijena_akcijska) +
				'" /></td>' +
				vrstaCell(row) +
				'<td><input type="text" class="js-sku" value="' +
				escAttr(row.sku) +
				'" /></td>' +
				'<td><input type="text" class="js-marka" value="' +
				escAttr(row.marka) +
				'" /></td>' +
				// CX-SID-134: the row's barcode, as typed (the server drops its spaces).
				'<td><input type="text" class="js-barkod" value="' +
				escAttr(row.barkod) +
				'" /></td>' +
				'<td><input type="text" class="js-oblik" placeholder="' +
				escAttr(i18n.oblikPlaceholder || "akcija") +
				'" value="' +
				escAttr(row.naziv_posebnog_oblika) +
				'" /></td>' +
				'<td><input type="text" class="js-jedinica" placeholder="' +
				escAttr(i18n.jedinicaPlaceholder || "kg") +
				'" value="' +
				escAttr(row.jedinica_mjere) +
				'" /></td>' +
				'<td><input type="text" class="js-jedinica-cijena" inputmode="decimal" value="' +
				escAttr(row.cijena_jedinice_mjere) +
				'" /></td>' +
				cjmCell(row) +
				'<td><select class="js-dostupnost">' +
				'<option value="dostupno"' +
				(row.dostupnost === "nedostupno" ? "" : " selected") +
				">" +
				escAttr(i18n.dostupno || "In stock") +
				"</option>" +
				'<option value="nedostupno"' +
				(row.dostupnost === "nedostupno" ? " selected" : "") +
				">" +
				escAttr(i18n.nedostupno || "Out of stock") +
				"</option>" +
				"</select></td>" +
				'<td class="sidrena-cijena-catalog-actions">' +
				iconButton("js-add", "dashicons-plus-alt2", i18n.addRow || "Add row") +
				iconButton("js-dup", "dashicons-admin-page", i18n.duplicate || "Duplicate") +
				iconButton("js-del", "dashicons-trash", i18n.remove || "Remove", "is-danger") +
				"</td>" +
				"</tr>"
			);
		}

		function collect() {
			var rows = [];
			$tbody.find("tr").each(function () {
				var $tr = $(this);
				rows.push({
					id: $.trim($tr.find(".js-id").val() || ""),
					naziv: $.trim($tr.find(".js-naziv").val() || ""),
					sku: $.trim($tr.find(".js-sku").val() || ""),
					marka: $.trim($tr.find(".js-marka").val() || ""),
					barkod: $.trim($tr.find(".js-barkod").val() || ""),
					url: $.trim($tr.find(".js-url").val() || ""),
					cijena_redovna: $.trim($tr.find(".js-regular").val() || ""),
					cijena_akcijska: $.trim($tr.find(".js-sale").val() || ""),
					naziv_posebnog_oblika: $.trim($tr.find(".js-oblik").val() || ""),
					jedinica_mjere: $.trim($tr.find(".js-jedinica").val() || ""),
					cijena_jedinice_mjere: $.trim($tr.find(".js-jedinica-cijena").val() || ""),
					sidrena_cijena: $.trim($tr.find(".js-sidrena").val() || ""),
					sidrena_datum: $.trim($tr.find(".js-datum").val() || ""),
					vrsta: $tr.find(".js-vrsta").val() === "usluga" ? "usluga" : "proizvod",
					poslovnica: $.trim($tr.find(".js-poslovnica").val() || ""),
					dostupnost: $tr.find(".js-dostupnost").val() === "nedostupno" ? "nedostupno" : "dostupno",
					cjm: $tr.find(".js-cjm").length
						? $tr.find(".js-cjm").is(":checked")
							? "yes"
							: ""
						: $.trim($tr.find(".js-cjm-stored").val() || "") === "yes"
						? "yes"
						: "",
					cjm_suffix: $.trim($tr.find(".js-cjm-suffix").val() || ""),
					neobjavljeno: $tr.find(".js-unpub").length > 0,
					bez_bazne: $tr.find(".js-nobazna").length > 0,
					datum_auto: $tr.find(".js-datum").attr("data-datum-auto") === "1",
					// CX-SID-242: a stored service keeps its grey publication date when the page is redrawn (add, copy,
					// remove, the pager); only for its placeholder, the server never reads it.
					datum_usluge: $tr.find(".js-datum").attr("data-datum-usluge") || "",
				});
			});
			return rows;
		}

		var PAGE_SIZE = 50;
		var $pager = $("#sidrena-cijena-catalog-pager");
		var $pageLabel = $("#sidrena-cijena-catalog-page");
		var $prev = $("#sidrena-cijena-catalog-prev");
		var $next = $("#sidrena-cijena-catalog-next");

		function updateCount() {
			if (!$count.length) {
				return;
			}
			var tpl = i18n.rowCount || "%d products";
			$count.text(tpl.replace("%d", String(viewRows.length)));
		}

		var $scope = $("#sidrena-cijena-catalog-scope");
		var scoped = $scope.length > 0;
		var allRows = [];
		var viewRows = [];
		var activeScope = "";
		var page = 1;
		var pageSlots = 0;

		function currentScope() {
			return scoped ? String($scope.val() || "") : "";
		}

		function blankRow() {
			return emptyRow({ poslovnica: currentScope(), datum_auto: true });
		}

		function pageCount() {
			return Math.max(1, Math.ceil(viewRows.length / PAGE_SIZE));
		}

		function updatePager() {
			var pages = pageCount();
			if (pages < 2) {
				$pager.attr("hidden", "hidden");
				return;
			}
			var tpl = i18n.pageStatus || "Page %1$d of %2$d";
			$pageLabel.text(tpl.replace("%1$d", String(page)).replace("%2$d", String(pages)));
			$prev.prop("disabled", page <= 1);
			$next.prop("disabled", page >= pages);
			$pager.removeAttr("hidden");
		}

		function renderPage() {
			if (!catalogLoaded) {
				$tbody.empty();
				$pager.attr("hidden", "hidden");
				return;
			}
			var pages = pageCount();
			if (page > pages) {
				page = pages;
			}
			if (page < 1) {
				page = 1;
			}
			var start = (page - 1) * PAGE_SIZE;
			var slice = viewRows.slice(start, start + PAGE_SIZE);
			if (!slice.length) {
				pageSlots = 0;
				slice = [blankRow()];
			} else {
				pageSlots = slice.length;
			}
			$tbody.html(slice.map(rowHtml).join(""));
			updateCount();
			updatePager();
		}

		function outletCodes() {
			var list = (sidrenaCijenaAdmin && sidrenaCijenaAdmin.outlets) || [];
			return list.map(function (outlet) {
				return String(outlet.oznaka || "");
			});
		}

		function scopeMark(value) {
			var mark = String(value || "");
			if (mark.toLowerCase() === "webshop") {
				return "";
			}
			if (mark !== "" && outletCodes().indexOf(mark) === -1) {
				return "";
			}
			return mark;
		}

		function rowsFor(code) {
			return allRows.filter(function (row) {
				return scopeMark(row.poslovnica) === code;
			});
		}

		function syncViewFromAll() {
			var source = scoped ? rowsFor(activeScope) : allRows;
			viewRows = source.map(function (row) {
				return $.extend({}, row);
			});
		}

		function writeViewToAll() {
			if (!scoped) {
				allRows = viewRows.map(function (row) {
					return $.extend({}, row);
				});
				return;
			}
			var code = activeScope;
			var current = viewRows.map(function (row) {
				var copy = $.extend({}, row);
				copy.poslovnica = code;
				return copy;
			});
			var next = [];
			var inserted = false;
			allRows.forEach(function (row) {
				if (scopeMark(row.poslovnica) === code) {
					if (!inserted) {
						current.forEach(function (item) {
							next.push(item);
						});
						inserted = true;
					}
					return;
				}
				next.push($.extend({}, row));
			});
			if (!inserted) {
				current.forEach(function (item) {
					next.push(item);
				});
			}
			allRows = next;
		}

		function isBlankRow(row) {
			return (
				!$.trim(row.naziv) &&
				!$.trim(row.sku) &&
				!$.trim(row.marka) &&
				!$.trim(row.barkod) &&
				!$.trim(row.url) &&
				!$.trim(row.cijena_redovna) &&
				!$.trim(row.cijena_akcijska) &&
				!$.trim(row.naziv_posebnog_oblika) &&
				!$.trim(row.jedinica_mjere) &&
				!$.trim(row.cijena_jedinice_mjere) &&
				!$.trim(row.sidrena_cijena) &&
				(row.datum_auto || !$.trim(row.sidrena_datum)) &&
				row.vrsta !== "usluga" &&
				row.dostupnost !== "nedostupno" &&
				row.cjm !== "yes" &&
				!$.trim(row.cjm_suffix)
			);
		}

		function commitPage() {
			var current = collect();
			if (scoped) {
				current = current.map(function (row) {
					row.poslovnica = activeScope;
					return row;
				});
			}
			if (!pageSlots) {
				viewRows = current.filter(function (row) {
					return !isBlankRow(row);
				});
			} else {
				var start = (page - 1) * PAGE_SIZE;
				viewRows = viewRows.slice(0, start).concat(current, viewRows.slice(start + pageSlots));
			}
			writeViewToAll();
		}

		function showPageOf(index) {
			page = Math.floor(index / PAGE_SIZE) + 1;
			renderPage();
			var local = index - (page - 1) * PAGE_SIZE;
			$tbody.find("tr").eq(local).find(".js-naziv").trigger("focus");
		}

		var catalogRead = readList($json);
		var catalogLoaded = catalogRead !== null;
		allRows = catalogLoaded ? catalogRead : [];
		var catalogShown = hasText(allRows, CATALOG_TEXT);
		activeScope = currentScope();
		syncViewFromAll();
		renderPage();

		$("#sidrena-cijena-catalog-add").on("click", function () {
			commitPage();
			viewRows.push(blankRow());
			writeViewToAll();
			showPageOf(viewRows.length - 1);
		});

		$tbody.on("click", ".js-add", function () {
			var index = $tbody.find("tr").index($(this).closest("tr"));
			commitPage();
			var at = (page - 1) * PAGE_SIZE + index + 1;
			viewRows.splice(at, 0, blankRow());
			writeViewToAll();
			showPageOf(at);
		});

		$tbody.on("click", ".js-dup", function () {
			var $tr = $(this).closest("tr");
			var index = $tbody.find("tr").index($tr);
			var copy = emptyRow({
				naziv: $tr.find(".js-naziv").val(),
				sku: $tr.find(".js-sku").val(),
				marka: $tr.find(".js-marka").val(),
				barkod: $tr.find(".js-barkod").val(),
				url: $tr.find(".js-url").val(),
				cijena_redovna: $tr.find(".js-regular").val(),
				cijena_akcijska: $tr.find(".js-sale").val(),
				naziv_posebnog_oblika: $tr.find(".js-oblik").val(),
				jedinica_mjere: $tr.find(".js-jedinica").val(),
				cijena_jedinice_mjere: $tr.find(".js-jedinica-cijena").val(),
				sidrena_cijena: $tr.find(".js-sidrena").val(),
				sidrena_datum: $tr.find(".js-datum").val(),
				vrsta: $tr.find(".js-vrsta").val(),
				poslovnica: currentScope() || $tr.find(".js-poslovnica").val(),
				dostupnost: $tr.find(".js-dostupnost").val(),
				cjm: $tr.find(".js-cjm").is(":checked") ? "yes" : $tr.find(".js-cjm-stored").val() || "",
				cjm_suffix: $tr.find(".js-cjm-suffix").val(),
			});
			// CX-SID-136: the copy is a new row; without a date of its own it starts with today's, as a new row does.
			copy.datum_auto = $tr.find(".js-datum").attr("data-datum-auto") === "1" || !$.trim(copy.sidrena_datum || "");
			commitPage();
			var at = (page - 1) * PAGE_SIZE + index + 1;
			viewRows.splice(at, 0, copy);
			writeViewToAll();
			showPageOf(at);
		});

		$tbody.on("click", ".js-del", function () {
			var index = $tbody.find("tr").index($(this).closest("tr"));
			commitPage();
			var at = (page - 1) * PAGE_SIZE + index;
			if (viewRows.length) {
				viewRows.splice(at, 1);
			}
			writeViewToAll();
			renderPage();
		});

		$prev.on("click", function () {
			if (page <= 1) {
				return;
			}
			commitPage();
			page -= 1;
			renderPage();
		});

		$next.on("click", function () {
			if (page >= pageCount()) {
				return;
			}
			commitPage();
			page += 1;
			renderPage();
		});

		var $upitJson = $("#sidrena-cijena-upit-json");
		var $upitBody = $("#sidrena-cijena-upit tbody");
		var upitRows = [];

		function emptyUpit(partial) {
			return $.extend(
				{
					id: "",
					naziv: "",
					kriteriji: "",
					poslovnica: "",
					vrsta: "usluga",
				},
				partial || {}
			);
		}

		// CX-SID-76: a row is a service unless marked a product (also a row without the key); a product is saved, but
		// warned about in its row (ZZP art. 7(1)).
		function upitVrsta(row) {
			return row && row.vrsta === "proizvod" ? "proizvod" : "usluga";
		}

		function blankUpit() {
			return emptyUpit({ poslovnica: currentScope() });
		}

		function upitHtml(row) {
			row = emptyUpit(row);
			return (
				"<tr>" +
				'<td><input type="hidden" class="js-id" value="' +
				escAttr(row.id) +
				'" />' +
				'<input type="hidden" class="js-poslovnica" value="' +
				escAttr(row.poslovnica) +
				'" />' +
				'<input type="text" class="js-naziv regular-text" value="' +
				escAttr(row.naziv) +
				'" /></td>' +
				'<td><input type="text" class="js-kriteriji regular-text" value="' +
				escAttr(row.kriteriji) +
				'" /></td>' +
				'<td><select class="js-upit-vrsta">' +
				'<option value="usluga"' +
				(upitVrsta(row) === "usluga" ? " selected" : "") +
				">" +
				escAttr(i18n.vrstaUsluga || "Service") +
				"</option>" +
				'<option value="proizvod"' +
				(upitVrsta(row) === "proizvod" ? " selected" : "") +
				">" +
				escAttr(i18n.vrstaProizvod || "Product") +
				"</option>" +
				"</select>" +
				'<p class="sidrena-cijena-upit-warn" role="status"' +
				(upitVrsta(row) === "proizvod" ? "" : " hidden") +
				">" +
				escAttr(i18n.upitProductWarn || "") +
				"</p></td>" +
				'<td class="sidrena-cijena-catalog-actions">' +
				iconButton("js-del", "dashicons-trash", i18n.remove || "Remove", "is-danger") +
				"</td>" +
				"</tr>"
			);
		}

		function collectUpit() {
			var rows = [];
			$upitBody.find("tr").each(function () {
				var $tr = $(this);
				rows.push({
					id: $.trim($tr.find(".js-id").val() || ""),
					naziv: $.trim($tr.find(".js-naziv").val() || ""),
					kriteriji: $.trim($tr.find(".js-kriteriji").val() || ""),
					poslovnica: $.trim($tr.find(".js-poslovnica").val() || ""),
					vrsta: $tr.find(".js-upit-vrsta").val() === "proizvod" ? "proizvod" : "usluga",
				});
			});
			return rows;
		}

		function renderUpit(rows) {
			if (!rows.length) {
				rows = [blankUpit()];
			}
			$upitBody.html(rows.map(upitHtml).join(""));
		}

		function upitFor(code) {
			return upitRows.filter(function (row) {
				return scopeMark(row.poslovnica) === code;
			});
		}

		function commitUpit() {
			if (!scoped) {
				return;
			}
			var code = activeScope;
			var current = collectUpit().map(function (row) {
				row.poslovnica = code;
				return row;
			});
			var next = [];
			var inserted = false;
			upitRows.forEach(function (row) {
				if (scopeMark(row.poslovnica) === code) {
					if (!inserted) {
						current.forEach(function (item) {
							next.push(item);
						});
						inserted = true;
					}
					return;
				}
				next.push(row);
			});
			if (!inserted) {
				current.forEach(function (item) {
					next.push(item);
				});
			}
			upitRows = next;
		}

		function showUpit() {
			if (!$upitBody.length) {
				return;
			}
			if (!upitLoaded) {
				$upitBody.empty();
				return;
			}
			renderUpit(scoped ? upitFor(activeScope) : upitRows);
		}

		var upitRead = $upitJson.length ? readList($upitJson) : [];
		var upitLoaded = upitRead !== null;
		upitRows = upitLoaded ? upitRead : [];
		var upitShown = hasText(upitRows, UPIT_TEXT);
		showUpit();

		var allLoaded = catalogLoaded && upitLoaded;
		if (!allLoaded) {
			var described = [];
			if (!catalogLoaded) {
				showLoadError($("#sidrena-cijena-catalog-load-error"));
				described.push("sidrena-cijena-catalog-load-error");
				$tbody.empty();
			}
			if (!upitLoaded) {
				showLoadError($("#sidrena-cijena-upit-load-error"));
				described.push("sidrena-cijena-upit-load-error");
			}
			$("#sidrena-cijena-catalog-save-off").prop("hidden", false);
			described.push("sidrena-cijena-catalog-save-off");
			$form.find('button[type="submit"]').prop("disabled", true).attr("aria-describedby", described.join(" "));
			$("#sidrena-cijena-catalog-add, #sidrena-cijena-upit-add").prop("disabled", true);
		}

		$("#sidrena-cijena-upit-add").on("click", function () {
			$upitBody.append(upitHtml(blankUpit()));
			$upitBody.find("tr:last .js-naziv").trigger("focus");
		});

		// CX-SID-136: typing in the date makes it the owner's; until then the form keeps it (today's). The bazna's
		// placeholder of a new service follows the date as it is typed (CX-SID-232).
		$tbody.on("input", ".js-datum", function () {
			$(this).removeAttr("data-datum-auto");
			syncServiceRow($(this).closest("tr"));
			// CX-SID-244: W1 goes while typing as soon as the date reads right; it comes when the field is left (change).
			if (isRealDate($(this).val())) {
				syncBadDate($(this).closest("tr"));
			}
		});

		$tbody.on("change", ".js-datum", function () {
			syncBadDate($(this).closest("tr"));
		});

		$tbody.on("change", ".js-vrsta", function () {
			var $tr = $(this).closest("tr");
			syncServiceRow($tr);
			// On a phone the table scrolls sideways: the help under the date is far to the left of Vrsta, so a new row's
			// is brought into view when its text changes with the Type (Norman 130 SHOULD 1).
			var $help = $tr.find(".js-datum-help");
			if ($help.length && $help[0].scrollIntoView) {
				$help[0].scrollIntoView({ block: "nearest", inline: "nearest" });
			}
		});

		$upitBody.on("change", ".js-upit-vrsta", function () {
			$(this).closest("td").find(".sidrena-cijena-upit-warn").prop("hidden", $(this).val() !== "proizvod");
		});

		$upitBody.on("click", ".js-del", function () {
			$(this).closest("tr").remove();
			if (!$upitBody.find("tr").length) {
				$upitBody.append(upitHtml(blankUpit()));
			}
		});

		$scope.on("change", function () {
			commitPage();
			commitUpit();
			activeScope = currentScope();
			page = 1;
			syncViewFromAll();
			renderPage();
			showUpit();
		});

		$form.on("submit", function (event) {
			if (!allLoaded) {
				event.preventDefault();
				return false;
			}
			commitPage();
			var sentUpit;
			if (scoped) {
				commitUpit();
				sentUpit = upitRows;
			} else {
				sentUpit = collectUpit();
			}
			$upitJson.val(JSON.stringify(sentUpit));
			// CX-SID-232: a new service with the form's own date goes without it, so the server takes its own day (a page
			// opened before midnight still has yesterday's). A date the owner typed goes as typed.
			$json.val(
				JSON.stringify(
					allRows.map(function (row) {
						return row && !row.id && row.datum_auto && isService(row) ? $.extend({}, row, { sidrena_datum: "" }) : row;
					})
				)
			);
			$("#sidrena-cijena-catalog-loaded").val("1");
			$("#sidrena-cijena-catalog-cleared").val(catalogShown && !hasText(allRows.map(ownText), CATALOG_TEXT) ? "1" : "");
			$("#sidrena-cijena-upit-cleared").val(upitShown && !hasText(sentUpit, UPIT_TEXT) ? "1" : "");
		});
	}

	$(function () {
		bindCatalogRepeater();
	});
})(jQuery);
