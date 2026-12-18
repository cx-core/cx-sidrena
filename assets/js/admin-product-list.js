(function ($) {
	"use strict";

	var cx = window.cxProductList || {};
	var ours = cx.ours || [];

	$(document).on("click", "#doaction, #doaction2", function (event) {
		if (window.bulkActionObserverIds) {
			return;
		}
		var top = "doaction" === this.id;
		var action = String($(top ? "#bulk-action-selector-top" : "#bulk-action-selector-bottom").val() || "-1");
		var ticked = $(".wp-list-table tbody .check-column input[type=checkbox]:checked").length;
		var text = "";

		if ("-1" === action) {
			text = cx.choose || "";
		} else if (-1 !== $.inArray(action, ours) && 0 === ticked) {
			text = cx.tick || "";
		}

		var $line = $(this).siblings(".cx-apply-line");
		if ("" === text) {
			$line.remove();
			return;
		}
		event.preventDefault();
		if (!$line.length) {
			$line = $('<span class="cx-apply-line" role="alert"></span>').insertAfter(this);
		}
		$line.text(text);
	});
})(jQuery);
