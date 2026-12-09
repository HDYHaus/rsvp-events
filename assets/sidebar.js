( function ( wp, settings ) {
	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var useEntityProp = wp.coreData.useEntityProp;
	var Panel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	var components = wp.components;

	function toLocal( value ) {
		if ( ! value ) { return ''; }
		var date = new Date( value.replace( ' ', 'T' ) + ( value.indexOf( 'Z' ) === -1 ? 'Z' : '' ) );
		if ( isNaN( date.getTime() ) ) { return ''; }
		if ( /^[+-]\d{2}:\d{2}$/.test( settings.timezone ) ) {
			var fixedOffset = ( Number( settings.timezone.slice( 1, 3 ) ) * 60 + Number( settings.timezone.slice( 4, 6 ) ) ) * ( '-' === settings.timezone.charAt( 0 ) ? -1 : 1 );
			var shifted = new Date( date.getTime() + fixedOffset * 60000 );
			return shifted.toISOString().slice( 0, 16 );
		}
		var parts = new Intl.DateTimeFormat( 'en-GB', {
			timeZone: settings.timezone, year: 'numeric', month: '2-digit', day: '2-digit',
			hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
		} ).formatToParts( date ).reduce( function ( result, part ) { result[ part.type ] = part.value; return result; }, {} );
		return parts.year + '-' + parts.month + '-' + parts.day + 'T' + parts.hour + ':' + parts.minute;
	}

	function toUtc( value ) {
		if ( ! value ) { return ''; }
		var match = value.match( /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/ );
		if ( ! match ) { return ''; }
		var localAsUtc = Date.UTC( Number( match[1] ), Number( match[2] ) - 1, Number( match[3] ), Number( match[4] ), Number( match[5] ) );
		if ( /^[+-]\d{2}:\d{2}$/.test( settings.timezone ) ) {
			var fixedOffset = ( Number( settings.timezone.slice( 1, 3 ) ) * 60 + Number( settings.timezone.slice( 4, 6 ) ) ) * ( '-' === settings.timezone.charAt( 0 ) ? -1 : 1 );
			return new Date( localAsUtc - fixedOffset * 60000 ).toISOString().slice( 0, 19 ).replace( 'T', ' ' );
		}
		var formatter = new Intl.DateTimeFormat( 'en-GB', {
			timeZone: settings.timezone, year: 'numeric', month: '2-digit', day: '2-digit',
			hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23'
		} );
		var candidate = localAsUtc;
		for ( var i = 0; i < 2; i++ ) {
			var parts = formatter.formatToParts( new Date( candidate ) ).reduce( function ( result, part ) { result[ part.type ] = part.value; return result; }, {} );
			var represented = Date.UTC( Number( parts.year ), Number( parts.month ) - 1, Number( parts.day ), Number( parts.hour ), Number( parts.minute ), Number( parts.second ) );
			candidate = localAsUtc - ( represented - candidate );
		}
		return new Date( candidate ).toISOString().slice( 0, 19 ).replace( 'T', ' ' );
	}

	function EventPanel() {
		var entity = useEntityProp( 'postType', 'post', 'meta' );
		var meta = entity[0] || {};
		var setMeta = entity[1];
		var open = useState( false );
		var advancedOpen = open[0];
		var setAdvancedOpen = open[1];
		var fieldSetup = useState( false );
		var fieldSetupDone = fieldSetup[0];
		var setFieldSetupDone = fieldSetup[1];
		function update( key, value ) {
			var next = Object.assign( {}, meta );
			next[ '_rsvpe_' + key ] = value;
			setMeta( next );
		}
		function updateMany( values ) {
			var next = Object.assign( {}, meta );
			Object.keys( values ).forEach( function ( key ) { next[ '_rsvpe_' + key ] = values[ key ]; } );
			setMeta( next );
		}
		function textField( key, label, type ) {
			var value = meta[ '_rsvpe_' + key ];
			return el( components.TextControl, {
				label: label, type: type || 'text', value: 'start' === key || 'end' === key ? toLocal( value ) : ( value || '' ),
				onChange: function ( next ) { update( key, 'start' === key || 'end' === key ? toUtc( next ) : next ); }
			} );
		}
		function numberField( key, label, min ) {
			return el( components.__experimentalNumberControl || components.TextControl, {
				label: label, type: 'number', min: min, value: meta[ '_rsvpe_' + key ] || 0,
				onChange: function ( value ) { update( key, parseInt( value, 10 ) || 0 ); }
			} );
		}
		function rsvpField( key, label, defaultShow, defaultRequired ) {
			var visible = meta[ '_rsvpe_show_' + key ] === undefined ? !! Number( defaultShow ) : !! Number( meta[ '_rsvpe_show_' + key ] );
			var required = meta[ '_rsvpe_require_' + key ] === undefined ? !! Number( defaultRequired ) : !! Number( meta[ '_rsvpe_require_' + key ] );
			return el( Fragment, {}, [
				el( components.ToggleControl, { label: 'Ask for ' + label, checked: visible, onChange: function ( value ) { updateMany( { [ 'show_' + key ]: value ? 1 : 0, [ 'require_' + key ]: value ? ( required ? 1 : 0 ) : 0 } ); } } ),
				visible ? el( components.ToggleControl, { label: 'Require ' + label, checked: required, onChange: function ( value ) { update( 'require_' + key, value ? 1 : 0 ); } } ) : null
			] );
		}
		function setCustomFields( enabled ) {
			var values = { fields_custom: enabled ? 1 : 0 };
			if ( enabled ) {
				[ 'name', 'email', 'phone' ].forEach( function ( key ) {
					var hasSavedChoice = fieldSetupDone || ( settings.fieldMetaPresent && settings.fieldMetaPresent[ key ] );
					values[ 'show_' + key ] = hasSavedChoice && meta[ '_rsvpe_show_' + key ] !== undefined ? meta[ '_rsvpe_show_' + key ] : ( Number( settings.defaultFields[ 'show_' + key ] ) || 0 );
					values[ 'require_' + key ] = hasSavedChoice && meta[ '_rsvpe_require_' + key ] !== undefined ? meta[ '_rsvpe_require_' + key ] : ( Number( settings.defaultFields[ 'require_' + key ] ) || 0 );
				} );
				setFieldSetupDone( true );
			}
			updateMany( values );
		}
		var recurrenceValue = settings.seriesOccurrence ? ( settings.seriesRecurrence || '' ) : ( meta._rsvpe_recurrence || '' );
		var untilValue = settings.seriesOccurrence ? ( settings.seriesUntil || '' ) : ( meta._rsvpe_until || '' );
		return el( Panel, { name: 'rsvpe-event-panel', title: 'Event', className: 'rsvpe-event-sidebar' }, [
			el( components.Notice, { status: meta._rsvpe_start ? 'success' : 'info', isDismissible: false }, meta._rsvpe_start ? 'This post is an event.' : 'Add a start date to make this post an event.' ),
			textField( 'start', 'Start date and time', 'datetime-local' ),
			textField( 'end', 'End date and time', 'datetime-local' ),
			textField( 'venue', 'Venue' ),
			el( components.PanelBody, { title: 'RSVP confirmation email', initialOpen: false }, [
				el( components.Notice, { status: 'info', isDismissible: false }, 'Leave either field blank to use the site default. Plain text only. Placeholders: {name}, {event_title}, {guest_count}, {status}, {event_date}, {venue}, {event_url}, {calendar_url}.' ),
				el( components.TextControl, { label: 'Email subject override', value: meta._rsvpe_email_subject || '', onChange: function ( value ) { update( 'email_subject', value ); } } ),
				el( components.TextareaControl, { label: 'Email message override', value: meta._rsvpe_email_message || '', rows: 6, onChange: function ( value ) { update( 'email_message', value ); } } )
			] ),
			el( components.ToggleControl, { label: 'Accept RSVPs for this event', checked: meta._rsvpe_rsvp_enabled === undefined || !! Number( meta._rsvpe_rsvp_enabled ), onChange: function ( value ) { update( 'rsvp_enabled', value ? 1 : 0 ); } } ),
			settings.seriesOccurrence ? el( components.Notice, { status: 'info', isDismissible: false }, 'Part of the “' + settings.seriesTitle + '” series (' + ( 'weekly' === recurrenceValue ? 'weekly' : 'monthly' ) + ').' ) : el( components.SelectControl, {
				label: 'Repeat event', value: recurrenceValue,
				options: [ { label: 'Does not repeat', value: '' }, { label: 'Weekly', value: 'weekly' }, { label: 'Monthly', value: 'monthly' } ],
				onChange: function ( value ) { update( 'recurrence', value ); }
			} ),
			! settings.seriesOccurrence && recurrenceValue ? el( Fragment, {}, [
				el( components.TextControl, { label: 'Repeat until', type: 'date', value: untilValue, onChange: function ( value ) { update( 'until', value ); } } ),
				el( components.Notice, { status: 'info', isDismissible: false }, 'Each occurrence is created as its own WordPress post and grouped in this series.' )
			] ) : null,
			meta._rsvpe_series ? el( components.SelectControl, {
				label: 'Apply changes to', value: meta._rsvpe_series_scope || 'this',
				options: [ { label: 'This event only', value: 'this' }, { label: 'This event and future occurrences', value: 'future' } ],
				onChange: function ( value ) { update( 'series_scope', value ); }
			} ) : null,
			el( components.Button, { variant: 'secondary', onClick: function () { setAdvancedOpen( ! advancedOpen ); }, 'aria-expanded': advancedOpen }, advancedOpen ? 'Hide advanced RSVP settings' : 'Advanced RSVP settings' ),
			advancedOpen ? el( components.PanelBody, { title: 'RSVP settings', initialOpen: true }, [
				el( components.ToggleControl, { label: 'Customize RSVP fields for this event', checked: !! Number( meta._rsvpe_fields_custom ), onChange: function ( value ) { setCustomFields( value ); } } ),
				! Number( meta._rsvpe_fields_custom ) ? el( components.Notice, { status: 'info', isDismissible: false }, 'Using the RSVP form field defaults from Settings → RSVP Events.' ) : el( Fragment, {}, [
					rsvpField( 'name', 'name', settings.defaultFields.show_name, settings.defaultFields.require_name ),
					rsvpField( 'email', 'email', settings.defaultFields.show_email, settings.defaultFields.require_email ),
					rsvpField( 'phone', 'telephone', settings.defaultFields.show_phone, settings.defaultFields.require_phone )
				] ),
				numberField( 'capacity', 'Capacity (0 = unlimited)', 0 ),
				numberField( 'max_guests', 'Maximum guests per RSVP', 1 ),
				el( components.ToggleControl, { label: 'Paid event', checked: !! Number( meta._rsvpe_paid ), onChange: function ( value ) { update( 'paid', value ? 1 : 0 ); } } ),
				textField( 'price', 'Price note' ),
				el( components.SelectControl, { label: 'Default RSVP status', value: meta._rsvpe_default_status || 'confirmed', options: [ { label: 'Confirmed', value: 'confirmed' }, { label: 'Pending owner review', value: 'pending' } ], onChange: function ( value ) { update( 'default_status', value ); } } ),
				el( components.SelectControl, { label: 'Who can RSVP', value: meta._rsvpe_access || 'default', options: [ { label: 'Use site default', value: 'default' }, { label: 'Visitors and logged-in users', value: 'both' }, { label: 'Logged-in users only', value: 'logged_in' }, { label: 'Visitors only', value: 'visitors' } ], onChange: function ( value ) { update( 'access', value ); } } ),
				el( components.ToggleControl, { label: 'Show confirmed guest count publicly', checked: !! Number( meta._rsvpe_show_count ), onChange: function ( value ) { update( 'show_count', value ? 1 : 0 ); } } ),
				el( components.ToggleControl, { label: 'Count pending RSVPs toward capacity', checked: !! Number( meta._rsvpe_pending_capacity ), onChange: function ( value ) { update( 'pending_capacity', value ? 1 : 0 ); } } ),
				el( components.ToggleControl, { label: 'Require approval for free RSVPs', checked: !! Number( meta._rsvpe_approval ), onChange: function ( value ) { update( 'approval', value ? 1 : 0 ); } } )
			] ) : null
		] );
	}

	if ( Panel ) {
		wp.plugins.registerPlugin( 'rsvpe-event-sidebar', { render: EventPanel } );
	}
} )( window.wp, window.rsvpeEditor || { timezone: 'UTC' } );
