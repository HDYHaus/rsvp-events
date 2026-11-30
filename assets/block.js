( function ( blocks, element, components, blockEditor, serverSideRender ) {
	var el = element.createElement;
	var useBlockProps = blockEditor.useBlockProps;
	blocks.registerBlockType( 'rsvp-events/list', {
		apiVersion: 3,
		title: 'RSVP Events',
		icon: 'calendar-alt',
		category: 'widgets',
		attributes: {
			view: { type: 'string', default: 'grid' }
		},
		edit: function ( props ) {
			var blockProps = useBlockProps( { className: props.className } );
			return el( 'div', blockProps, [
				el( blockEditor.InspectorControls, {}, [
				el( components.PanelBody, { title: 'Event display', initialOpen: true }, [
					el( components.SelectControl, {
						label: 'Display view',
						value: props.attributes.view,
						options: [
							{ label: 'Grid and List Switcher', value: 'grid' },
							{ label: 'Month Calendar', value: 'calendar' }
						],
						onChange: function ( value ) { props.setAttributes( { view: value } ); }
					} )
				] ) ] ),
				el( serverSideRender, { block: 'rsvp-events/list', attributes: props.attributes } )
			] );
		},
		save: function () { return null; }
	} );
	blocks.registerBlockType( 'rsvp-events/event-details', {
		apiVersion: 3,
		title: 'Event details and RSVP',
		icon: 'calendar-alt',
		category: 'widgets',
		edit: function () {
			var blockProps = useBlockProps();
			return el( components.Placeholder, Object.assign( {}, blockProps, { label: 'Event details and RSVP', instructions: 'Displays this event’s date, venue, calendar link, and RSVP form.' } ) );
		},
		save: function () { return null; }
	} );
	} )( window.wp.blocks, window.wp.element, window.wp.components, window.wp.blockEditor, window.wp.serverSideRender );
