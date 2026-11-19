( function ( blocks, element, components, blockEditor, serverSideRender ) {
	var el = element.createElement;
	blocks.registerBlockType( 'rsvp-events/list', {
		title: 'RSVP Events',
		icon: 'calendar-alt',
		category: 'widgets',
		attributes: {
			view: { type: 'string', default: 'grid' },
			template: { type: 'string', default: '' }
		},
		edit: function ( props ) {
			return el( 'div', { className: props.className }, [
				el( components.PanelBody, { title: 'Event display', initialOpen: true }, [
					el( components.SelectControl, {
						label: 'View',
						value: props.attributes.view,
						options: [
							{ label: 'Grid', value: 'grid' },
							{ label: 'List', value: 'list' },
							{ label: 'Month calendar', value: 'calendar' }
						],
						onChange: function ( value ) { props.setAttributes( { view: value } ); }
					} ),
					el( components.SelectControl, {
						label: 'Layout template',
						value: props.attributes.template,
						options: [
							{ label: 'Site default', value: '' },
							{ label: 'Cards', value: 'cards' },
							{ label: 'Editorial', value: 'editorial' },
							{ label: 'Compact', value: 'compact' }
						],
						onChange: function ( value ) { props.setAttributes( { template: value } ); }
					} )
				] ),
					el( serverSideRender, { block: 'rsvp-events/list', attributes: props.attributes } )
			] );
		},
		save: function () { return null; }
	} );
} )( window.wp.blocks, window.wp.element, window.wp.components, window.wp.blockEditor, window.wp.serverSideRender );
