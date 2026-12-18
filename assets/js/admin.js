(function ($) {
	"use strict";

	function bindLineColor() {
		var $color = $("#cx_line_color");
		if (!$color.length) {
			return;
		}
		var $warn = $("#cx-line-color-warn");

		function onWhite(hex) {
			var m = /^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(hex || "");
			if (!m) {
				return 21;
			}
			var l = [m[1], m[2], m[3]].map(function (h) {
				var v = parseInt(h, 16) / 255;
				return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
			});
			return 1.05 / (0.2126 * l[0] + 0.7152 * l[1] + 0.0722 * l[2] + 0.05);
		}

		function warnIfFaint() {
			var own = $('input[name="cx_line_color_mode"]:checked').val() === "own";
			$warn.prop("hidden", !(own && onWhite($color.val()) < 4.5));
		}

		$color.on("input change", function () {
			$('input[name="cx_line_color_mode"][value="own"]').prop("checked", true);
			warnIfFaint();
		});
		$(document).on("change", 'input[name="cx_line_color_mode"]', warnIfFaint);
		warnIfFaint();
	}

	$(function () {
		bindLineColor();

		$(document).on("input change", ".cx-neto__q, .cx-neto__u", function () {
			var $box = $(this).closest(".cx-neto");
			var text = $box.attr("data-stale");
			if (!text) {
				return;
			}
			var $status = $box.find(".cx-neto-status");
			if (!$status.length) {
				$status = $('<p class="description cx-neto-status"></p>').appendTo($box.find(".cx-neto__help"));
			}
			$status.text(text).addClass("cx-neto-status--stale");
		});

		openAdvancedForHash();
		$(window).on("hashchange", openAdvancedForHash);

		var mainDirty = false;
		$(document).on("input change", "[form='cx-settings-form'], #cx-settings-form :input", function () {
			mainDirty = true;
		});
		$(document).on("submit", "#sidrena-poslovnice-form, #sidrena-cijena-catalog-form", function (e) {
			var msg = window.sidrenaCijenaAdmin && sidrenaCijenaAdmin.unsavedConfirm;
			if (mainDirty && msg && !window.confirm(msg)) {
				e.preventDefault();
			}
		});
	});

	function openAdvancedForHash() {
		var details = document.getElementById("cx-advanced");
		var id = window.location.hash.slice(1);
		if (!details || !id) {
			return;
		}
		var target = document.getElementById(id);
		if (target && details.contains(target) && !details.open) {
			details.open = true;
			target.scrollIntoView();
		}
	}
})(jQuery);
