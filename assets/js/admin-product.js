(function ($) {
	"use strict";

	$(document).on("click", ".cx-bazna__toggle", function () {
		var $box = $(this).closest(".cx-bazna");
		var $edit = $box.children(".cx-bazna__edit");
		var open = $edit.prop("hidden");

		$edit.prop("hidden", !open);
		$edit.find(":input").prop("disabled", !open);
		$(this).attr("aria-expanded", open ? "true" : "false");

		if ($box.closest(".woocommerce_variation").length) {
			$edit.find("input[name$='[open]']").trigger("change");
		}
		if (open) {
			$edit.find(".wc_input_price").first().trigger("focus");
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
})(jQuery);
