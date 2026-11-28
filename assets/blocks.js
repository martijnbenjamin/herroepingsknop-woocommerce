/*
 * Blokken voor de blokeditor: het herroepingsformulier en de herroepingsknop.
 * Geen build-stap: gewone JavaScript op de globals van WordPress. De uitvoer op
 * de site komt van de server (render_callback), gelijk aan de shortcodes.
 */
( function ( wp ) {
	if ( ! wp || ! wp.blocks || ! wp.element || ! wp.blockEditor || ! wp.components ) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var Placeholder = wp.components.Placeholder;
	var PanelBody = wp.components.PanelBody;
	var TextControl = wp.components.TextControl;
	var SelectControl = wp.components.SelectControl;
	var data = window.d072HerrBlocks || {};

	wp.blocks.registerBlockType( 'd072/herroepingsformulier', {
		apiVersion: 3,
		title: data.formTitle || 'Herroepingsformulier',
		description: data.formDescription || '',
		icon: 'undo',
		category: 'widgets',
		supports: { html: false, multiple: false, reusable: false },
		edit: function () {
			return el(
				'div',
				useBlockProps(),
				el( Placeholder, {
					icon: 'undo',
					label: data.formTitle || 'Herroepingsformulier',
					instructions: data.formHint || '',
				} )
			);
		},
		save: function () {
			return null;
		},
	} );

	wp.blocks.registerBlockType( 'd072/herroepingsknop', {
		apiVersion: 3,
		title: data.buttonTitle || 'Herroepingsknop',
		description: data.buttonDescription || '',
		icon: 'undo',
		category: 'widgets',
		supports: { html: false },
		attributes: {
			label: { type: 'string', default: '' },
			stijl: { type: 'string', default: 'knop' },
		},
		edit: function ( props ) {
			var label = props.attributes.label || data.defaultLabel || 'Overeenkomst herroepen';
			var isLink = 'link' === props.attributes.stijl;
			var style = isLink
				? { textDecoration: 'underline' }
				: {
						display: 'inline-block',
						background: data.accent || '#1a1a1a',
						color: data.ink || '#ffffff',
						borderRadius: '7px',
						padding: '11px 18px',
						fontWeight: 600,
				  };

			return el(
				Fragment,
				null,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: data.buttonTitle || 'Herroepingsknop', initialOpen: true },
						el( TextControl, {
							label: data.labelLabel || 'Tekst',
							help: data.labelHelp || '',
							value: props.attributes.label,
							placeholder: data.defaultLabel || '',
							onChange: function ( value ) {
								props.setAttributes( { label: value } );
							},
						} ),
						el( SelectControl, {
							label: data.styleLabel || 'Weergave',
							value: props.attributes.stijl,
							options: [
								{ label: data.styleButton || 'Knop', value: 'knop' },
								{ label: data.styleLink || 'Link', value: 'link' },
							],
							onChange: function ( value ) {
								props.setAttributes( { stijl: value } );
							},
						} )
					)
				),
				el( 'div', useBlockProps(), el( 'span', { style: style }, label ) )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
