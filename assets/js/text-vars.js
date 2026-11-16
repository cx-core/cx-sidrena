window.cxSidrenaTextVars = function () {
	var body = document.body;
	if (!body || !window.getComputedStyle) {
		return;
	}
	var style = window.getComputedStyle(body);
	var color = style.color;
	var m = /^rgba?\(([^)]+)\)$/.exec(color);
	var color75;
	if (m) {
		var p = m[1].split(/[\s,\/]+/).filter(Boolean);
		var a = p.length > 3 ? parseFloat(p[3]) / (/%$/.test(p[3]) ? 100 : 1) : 1;
		color = "rgba(" + p[0] + ", " + p[1] + ", " + p[2] + ", " + a + ")";
		color75 = "rgba(" + p[0] + ", " + p[1] + ", " + p[2] + ", " + Math.round(a * 75) / 100 + ")";
	} else {
		var mix = "color-mix(in srgb, " + color + " 75%, transparent)";
		color75 = window.CSS && CSS.supports && CSS.supports("color", mix) ? mix : color;
	}
	var root = document.documentElement.style;
	root.setProperty("--cx-sidrena-text", color);
	root.setProperty("--cx-sidrena-text-75", color75);
	root.setProperty("--cx-sidrena-font", style.fontFamily);
};
window.cxSidrenaTextVars();
