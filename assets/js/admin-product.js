(function ($) {
	"use strict";

	var cx = window.cxProduct || {};

	function setOpen($box, open) {
		var $edit = $box.children(".cx-bazna__edit");
		var $toggle = $box.find(".cx-bazna__toggle").first();

		$edit.prop("hidden", !open);
		$edit.find(":input").prop("disabled", !open);
		$toggle.attr("aria-expanded", open ? "true" : "false").prop("hidden", open);
		if (!open) {
			$edit.find("input[type=text]").each(function () {
				this.value = this.defaultValue;
			});
		}
	}

	$(document).on("click", ".cx-bazna__toggle", function () {
		var $box = $(this).closest(".cx-bazna");
		setOpen($box, true);
		if ($box.closest(".woocommerce_variation").length) {
			$box.find(".cx-bazna__edit input[name$='[open]']").trigger("change");
		}
		$box.find(".cx-bazna__edit .wc_input_price").first().trigger("focus");
	});

	$(document).on("click", ".cx-bazna__cancel", function () {
		var $box = $(this).closest(".cx-bazna");
		setOpen($box, false);
		$box.find(".cx-bazna__toggle").first().trigger("focus");
	});

	$(document).on("click", ".cx-bazna__save", function () {
		if ($(this).closest(".woocommerce_variation").length) {
			$("#variable_product_options").find(".save-variation-changes").first().trigger("click");
			return;
		}
		var $button = $("#" + String($(this).data("cxSubmit") || "save-post"));
		if ($button.length) {
			$button.first().trigger("click");
		}
	});

	$(document).on("focus", ".cx-bazna__date", function () {
		var $input = $(this);
		if ($input.hasClass("hasDatepicker") || !$.fn.datepicker) {
			return;
		}
		$input.datepicker({ dateFormat: "d.m.yy.", firstDay: 1, changeMonth: true, changeYear: true, onSelect: function () {
			$input.trigger("change");
		} });
		$input.datepicker("show");
	});

	$(document).on("change", ".cx-unit__box", function () {
		$(this).closest(".cx-unit").find(".cx-unit__more").prop("hidden", !this.checked);
	});

	$(document).on("change", ".cx-exclude-box", function () {
		var $group = $(this).closest(".cx-exclude");
		var was = "1" === String($(this).data("cxWas"));
		$group.find(".cx-exclude-warning").prop("hidden", !this.checked);
		$group.find(".cx-exclude-later").prop("hidden", this.checked === was);
	});

	$(document).on("click", ".cx-hist__all", function () {
		var $button = $(this);
		var $hist = $button.closest(".cx-hist");
		var $body = $hist.find(".cx-hist__table tbody");
		var $note = $hist.find(".cx-hist__note");
		var total = parseInt($hist.data("cxTotal"), 10) || 0;
		var allText = String(cx.all || "Show all (%d)").replace("%d", total);

		if ($button.attr("aria-expanded") === "true") {
			$body.html($hist.data("cxFirst"));
			$note.prop("hidden", true);
			$button.attr("aria-expanded", "false").text(allText);
			if ($button[0].scrollIntoView) {
				$button[0].scrollIntoView({ block: "center" });
			}
			return;
		}
		if ($hist.data("cxAll") !== undefined) {
			$body.html($hist.data("cxAll"));
			$note.prop("hidden", "" === $hist.data("cxNote"));
			$button.attr("aria-expanded", "true").text(cx.less || "Show less");
			return;
		}
		if ($button.data("cxBusy")) {
			return;
		}
		$button.data("cxBusy", true);
		$hist.attr("aria-busy", "true");
		$button.after('<span class="spinner is-active cx-hist__busy" aria-hidden="true"></span>');
		$.post(cx.ajax, { action: cx.action, item: $hist.data("cxItem"), nonce: $hist.data("cxNonce") })
			.done(function (answer) {
				if (!answer || !answer.success || !answer.data) {
					$note.text(cx.failed || "").prop("hidden", false);
					return;
				}
				$hist.data("cxFirst", $body.html());
				$hist.data("cxAll", String(answer.data.html || ""));
				$hist.data("cxNote", String(answer.data.note || ""));
				$body.html($hist.data("cxAll"));
				$note.text($hist.data("cxNote")).prop("hidden", "" === $hist.data("cxNote"));
				$button.attr("aria-expanded", "true").text(cx.less || "Show less");
			})
			.fail(function () {
				$note.text(cx.failed || "").prop("hidden", false);
			})
			.always(function () {
				$button.data("cxBusy", false);
				$hist.removeAttr("aria-busy");
				$hist.find(".cx-hist__busy").remove();
			});
	});
})(jQuery);
