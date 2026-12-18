(function ($) {
	"use strict";

	var iep = window.inlineEditPost;
	if (!iep || typeof iep.edit !== "function" || typeof iep.save !== "function") {
		return;
	}
	var text = window.cxQuickEdit || {};
	var originalEdit = iep.edit;
	var originalSave = iep.save;
	var FIELDS = ".cx-qe__amount, .cx-qe__date, .cx-qe__reason, .cx-qe__q, .cx-qe__u, .cx-qe__box";

	function rowId(id) {
		return typeof id === "object" ? iep.getId(id) : id;
	}

	function was($el) {
		return $el.is(":checkbox") ? $el.prop("checked") : String($el.val());
	}

	function changed($el) {
		return $el.length > 0 && was($el) !== $el.data("cxWas");
	}

	function fill(id) {
		var $edit = $("#edit-" + id);
		var $group = $edit.find(".cx-qe");
		var $data = $("#post-" + id).find(".cx-qe-data").first();
		if (!$group.length || !$data.length || $data.attr("data-kind") === "none") {
			return;
		}
		var kind = $data.attr("data-kind");
		var simple = kind === "simple";
		var hasBox = $data.attr("data-box") === "1";
		var get = function (name) {
			return $data.attr("data-" + name) || "";
		};

		$group.prop("hidden", false);
		$group.find(".cx-qe__simple").prop("hidden", !simple);
		$group.find(".cx-qe__variable").prop("hidden", kind !== "variable");
		$group.find(".cx-qe__edit").attr("href", get("edit"));
		$group.find(".cx-qe__boxrow").prop("hidden", !hasBox);
		if (simple) {
			$group.find(".cx-qe__amount").val(get("amount")).attr("placeholder", get("regular"));
			$group.find(".cx-qe__date").val(get("date")).attr("placeholder", get("rule"));
			var $rule = $group.find(".cx-qe__rule");
			$rule.text(String($rule.attr("data-text") || "").replace("%s", get("rule")));
			$group.find(".cx-qe__reason").val("");
			$group.find(".cx-qe__q").val(get("q"));
			$group.find(".cx-qe__u").val(get("u"));
		}
		$group.find(".cx-qe__box").prop("checked", get("out") === "1");
		$group.data("cxName", get("name"));

		$group.find(FIELDS).each(function () {
			var $el = $(this);
			var on = $el.hasClass("cx-qe__box") ? hasBox : simple;
			$el.prop("disabled", !on).data("cxWas", was($el));
		});
		clearAll($group);
	}

	function clearAll($group) {
		$group.find(".cx-qe__bad").removeClass("cx-qe__bad");
		$group.find(".cx-qe__error").remove();
	}

	function mark($el, message) {
		$el.addClass("cx-qe__bad");
		$el.closest(".cx-qe__field").after($("<p class=\"cx-qe__error\" role=\"alert\"></p>").text(message));
	}

	function goodAmount(value) {
		var plain = value.replace(/\s+/g, "");
		return /^\d+([.,]\d+)?$/.test(plain) && Number(plain.replace(",", ".")) > 0;
	}

	function goodDate(value) {
		var m = /^\s*(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})\.?\s*$/.exec(value);
		if (!m) {
			return false;
		}
		var d = Number(m[1]), mo = Number(m[2]), y = Number(m[3]);
		var day = new Date(Date.UTC(y, mo - 1, d));
		return day.getUTCFullYear() === y && day.getUTCMonth() === mo - 1 && day.getUTCDate() === d;
	}

	function netoProblem(quantity, unit, name) {
		var m = /^(\d{1,9})(?:[.,](\d{1,4}))?$/.exec(quantity);
		var fraction = m && m[2] ? m[2].replace(/0+$/, "") : "";
		var zero = m && Number(m[1]) === 0 && fraction === "";
		if (!m || zero || ((unit === "g" || unit === "ml") && fraction.length > 1)) {
			return { unit: false, message: String(text.neto || "").replace("%s", name) };
		}
		return unit ? null : { unit: true, message: String(text.unit || "").replace("%s", name) };
	}

	function plan($group) {
		var $amount = $group.find(".cx-qe__amount");
		var $date = $group.find(".cx-qe__date");
		var $reason = $group.find(".cx-qe__reason");
		var $q = $group.find(".cx-qe__q");
		var $u = $group.find(".cx-qe__u");
		var $box = $group.find(".cx-qe__box");
		var name = $group.data("cxName") || "";
		var send = [];
		var ok = true;

		var amount = $.trim(String($amount.val() || ""));
		if (!$amount.prop("disabled") && amount !== "" && (changed($amount) || changed($date) || changed($reason))) {
			if (!goodAmount(amount)) {
				mark($amount, text.amount || "");
				ok = false;
			}
			if ($.trim(String($date.val() || "")) !== "" && !goodDate(String($date.val()))) {
				mark($date, text.date || "");
				ok = false;
			}
			send.push($group.find(".cx-qe__open")[0], $amount[0], $date[0], $reason[0]);
		}
		if (!$q.prop("disabled") && (changed($q) || changed($u))) {
			var quantity = $.trim(String($q.val() || "").replace(/\u00a0/g, " "));
			var problem = quantity === "" ? null : netoProblem(quantity, String($u.val() || ""), name);
			if (problem) {
				mark(problem.unit ? $u : $q, problem.message);
				ok = false;
			}
			send.push($q[0], $u[0]);
		}
		if (!$box.prop("disabled") && changed($box)) {
			send.push($group.find(".cx-qe__boxform")[0], $box[0]);
		}

		return ok ? send : null;
	}

	iep.edit = function (id) {
		var result = originalEdit.apply(this, arguments);
		fill(rowId(id));
		return result;
	};

	iep.save = function (id) {
		var $group = $("#edit-" + rowId(id)).find(".cx-qe");
		if (!$group.length || $group.prop("hidden")) {
			return originalSave.apply(this, arguments);
		}
		clearAll($group);
		var send = plan($group);
		if (null === send) {
			$group.find(".cx-qe__bad").first().trigger("focus");
			return false;
		}

		var $all = $group.find("input, select");
		var before = $all.map(function () {
			return this.disabled;
		}).get();
		$all.prop("disabled", true);
		$(send).prop("disabled", false);
		try {
			return originalSave.apply(this, arguments);
		} finally {
			$all.each(function (i) {
				this.disabled = before[i];
			});
		}
	};

	$(document).on("input change", ".cx-qe .cx-qe__bad", function () {
		$(this).removeClass("cx-qe__bad").closest(".cx-qe__field").next(".cx-qe__error").remove();
	});
})(jQuery);
