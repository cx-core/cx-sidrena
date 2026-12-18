(function (wp, data) {
	'use strict';

	if (!wp || !wp.blocks || !wp.element || !data || !Array.isArray(data.oznake)) {
		return;
	}

	var el = wp.element.createElement;
	var text = data.text || {};
	var places = Array.isArray(data.places) ? data.places : [];
	var b2b = data.oznake.length > 0 && data.oznake[0].cjenik === 'b2b';

	function about(oznaka) {
		for (var i = 0; i < data.oznake.length; i++) {
			if (data.oznake[i].oznaka === oznaka) {
				return data.oznake[i];
			}
		}
		return { oznaka: oznaka, kod: oznaka, mjesto: null, cjenik: b2b ? 'b2b' : 'removed', arhiva: 'removed' };
	}

	function sentences(kind, state) {
		if (kind === 'arhiva') {
			return [text.archiveEmpty, state === 'removed' ? text.removedOwner : text.archiveOwner];
		}
		switch (state) {
			case 'b2b':
				return [text.b2b, text.b2bOwner];
			case 'unpublished':
				return data.status ? [text.unpublished, text.statusOwner] : [text.unpublished];
			case 'pending':
				return [text.pending, text.pendingOwner];
			default:
				return [text.empty, text.removedOwner];
		}
	}

	function placeholder(props, kind, state) {
		var type = wp.blocks.getBlockType(props.name) || {};
		var link = kind === 'cjenik' && state === 'unpublished' && data.status
			? el('a', { href: data.status }, text.openStatus)
			: null;

		return el(
			wp.components.Placeholder,
			{
				icon: el(wp.blockEditor.BlockIcon, { icon: type.icon }),
				label: type.title,
				instructions: sentences(kind, state).join(' ')
			},
			link
		);
	}

	function removedLabel(kod) {
		return String(text.removed).replace('%s', function () {
			return kod;
		});
	}

	function field(props, info) {
		var removed = info.mjesto === null;
		if (!places.length && !removed) {
			return null;
		}

		var options = [{ value: '', label: text.webshop }].concat(places.map(function (place) {
			return { value: place.oznaka, label: place.naziv };
		}));
		if (removed) {
			options.push({ value: info.oznaka, label: removedLabel(info.kod) });
		}

		return el(
			wp.blockEditor.InspectorControls,
			null,
			el(
				wp.components.PanelBody,
				{ title: wp.i18n.__('Settings') },
				el(wp.components.SelectControl, {
					label: text.field,
					value: removed ? info.oznaka : info.mjesto,
					options: options,
					onChange: function (value) {
						props.setAttributes({ oznaka: value });
					}
				})
			)
		);
	}

	function edit(kind) {
		return function (props) {
			var oznaka = typeof props.attributes.oznaka === 'string' ? props.attributes.oznaka : '';
			var info = about(oznaka);
			var state = info[kind];
			var body = state === 'ready'
				? el(wp.serverSideRender, { block: props.name, attributes: props.attributes })
				: placeholder(props, kind, state);

			return el('div', wp.blockEditor.useBlockProps(), field(props, info), body);
		};
	}

	[['cx-sidrena/cjenik', 'cjenik'], ['cx-sidrena/arhiva', 'arhiva']].forEach(function (block) {
		wp.blocks.registerBlockType(block[0], {
			edit: edit(block[1]),
			save: function () {
				return null;
			}
		});
	});
})(window.wp, window.cxSidrenaBlok);
