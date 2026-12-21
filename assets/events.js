( function () {
	var visitorTimezone = '';
	var activeTimezone = '';
	var activeCalendarEvent = null;

	function formatVisitorTime( value, format ) {
		var date = new Date( value );
		if ( Number.isNaN( date.getTime() ) ) { return ''; }
		var options = 'time' === format ? { timeStyle: 'short' } : { dateStyle: 'medium', timeStyle: 'short' };
		options.timeZone = activeTimezone || visitorTimezone;
		return new Intl.DateTimeFormat( undefined, options ).format( date );
	}

	function formatCalendarTime( link ) {
		if ( activeTimezone === ( link.dataset.eventTimezone || '' ) || ! link.dataset.eventStart ) { return link.dataset.eventWhen || ''; }
		var start = formatVisitorTime( link.dataset.eventStart, 'datetime' );
		var endValue = link.dataset.eventEnd;
		if ( ! endValue ) {
			var end = new Date( link.dataset.eventStart );
			end.setTime( end.getTime() + 60 * 60 * 1000 );
			endValue = end.toISOString();
		}
		var endTime = formatVisitorTime( endValue, 'time' );
		return start + ( endTime ? ' – ' + endTime : '' ) + ' ' + activeTimezone;
	}

	function renderTimezoneState() {
		var controls = document.querySelectorAll( '[data-rsvpe-timezone-select]' );
		var siteTimezone = controls.length ? controls[0].dataset.rsvpeSiteTimezone : '';
		document.querySelectorAll( '[data-rsvpe-time]' ).forEach( function ( time ) {
			if ( ! Object.prototype.hasOwnProperty.call( time.dataset, 'siteText' ) ) {
				time.dataset.siteText = time.textContent;
			}
			time.textContent = activeTimezone && activeTimezone !== siteTimezone ? formatVisitorTime( time.dateTime, time.dataset.rsvpeFormat || 'datetime' ) : time.dataset.siteText;
		} );
		document.querySelectorAll( '[data-rsvpe-timezone-label]' ).forEach( function ( label ) {
			if ( ! Object.prototype.hasOwnProperty.call( label.dataset, 'siteLabel' ) ) {
				label.dataset.siteLabel = label.textContent;
			}
			var select = label.closest( '.rsvpe-detail, .rsvpe-event-browser, .rsvpe-calendar' );
			var control = select ? select.querySelector( '[data-rsvpe-timezone-select]' ) : null;
			label.textContent = control && activeTimezone !== control.dataset.rsvpeSiteTimezone ? activeTimezone : label.dataset.siteLabel;
		} );
		if ( activeCalendarEvent ) {
			document.querySelector( '.rsvpe-dialog-when' ).textContent = formatCalendarTime( activeCalendarEvent );
		}
	}

	function setupTimezoneControls() {
		var controls = document.querySelectorAll( '[data-rsvpe-timezone-control]' );
		if ( ! controls.length || ! window.Intl || ! Intl.DateTimeFormat ) { return; }
		try {
			visitorTimezone = Intl.DateTimeFormat().resolvedOptions().timeZone;
			if ( ! visitorTimezone ) { return; }
		} catch ( error ) {
			return;
		}
		activeTimezone = visitorTimezone;
		var zones = typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf( 'timeZone' ) : [ 'Australia/Sydney', 'Australia/Melbourne', 'Australia/Brisbane', 'Australia/Perth', 'Europe/London', 'Europe/Tirane', 'America/New_York', 'America/Los_Angeles', 'Asia/Tokyo', 'Pacific/Auckland' ];
		controls.forEach( function ( control ) {
			var select = control.querySelector( '[data-rsvpe-timezone-select]' );
			if ( ! select ) { return; }
			var siteTimezone = select.dataset.rsvpeSiteTimezone || 'UTC';
			var allZones = Array.from( new Set( [ visitorTimezone, siteTimezone ].concat( zones ) ) );			allZones.forEach( function ( zone ) {
				var option = document.createElement( 'option' );
				option.value = zone;
				option.textContent = zone === visitorTimezone ? zone + ' (your device)' : ( zone === siteTimezone ? zone + ' (event timezone)' : zone );
				select.appendChild( option );
			} );
			select.value = visitorTimezone;
			select.addEventListener( 'change', function () {
				activeTimezone = select.value;
				controls.forEach( function ( otherControl ) {
					var otherSelect = otherControl.querySelector( '[data-rsvpe-timezone-select]' );
					if ( otherSelect ) { otherSelect.value = activeTimezone; }
				} );
				renderTimezoneState();
			} );
			control.hidden = false;
		} );
	}

	function setupBrowser( browser ) {
		var events = browser.querySelector( '.rsvpe-events' );
		if ( ! events || events.classList.contains( 'rsvpe-calendar' ) ) { return; }
		var controls = browser.querySelectorAll( '[data-rsvpe-view]' );
		controls.forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var view = button.getAttribute( 'data-rsvpe-view' );
				events.classList.toggle( 'rsvpe-list', 'list' === view );
				events.classList.toggle( 'rsvpe-grid', 'grid' === view );
				controls.forEach( function ( control ) { control.setAttribute( 'aria-pressed', control === button ? 'true' : 'false' ); } );
			} );
		} );
	}

	function setupRsvpNotice() {
		var notice = document.querySelector( '.rsvpe-notice' );
		if ( ! notice ) { return; }
		try {
			notice.focus( { preventScroll: true } );
		} catch ( error ) {
			notice.focus();
		}
		var reducedMotion = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
		notice.scrollIntoView( { behavior: reducedMotion ? 'auto' : 'smooth', block: 'center' } );
	}

	function setupCalendar( calendar ) {
		calendar.addEventListener( 'click', function ( event ) {
			var link = event.target.closest( '.rsvpe-calendar-event' );
			if ( ! link || ! window.HTMLDialogElement ) { return; }
			event.preventDefault();
			var dialog = document.querySelector( '#rsvpe-event-dialog' );
			if ( ! dialog ) {
				dialog = document.createElement( 'dialog' );
				dialog.id = 'rsvpe-event-dialog';
				dialog.className = 'rsvpe-event-dialog';
				dialog.setAttribute( 'aria-labelledby', 'rsvpe-dialog-title' );
				dialog.innerHTML = '<form method="dialog"><button class="rsvpe-dialog-close" aria-label="Close">×</button></form><h2 id="rsvpe-dialog-title"></h2><p class="rsvpe-dialog-when"></p><p class="rsvpe-dialog-venue"></p><p class="rsvpe-dialog-summary"></p><a class="rsvpe-dialog-link"></a>';
				dialog.addEventListener( 'click', function ( click ) { if ( click.target === dialog ) { dialog.close(); } } );
				dialog.addEventListener( 'close', function () { activeCalendarEvent = null; } );
				document.body.appendChild( dialog );
			}
			activeCalendarEvent = link;
			dialog.querySelector( 'h2' ).textContent = link.dataset.eventTitle || link.textContent;
			dialog.querySelector( '.rsvpe-dialog-when' ).textContent = formatCalendarTime( link );
			dialog.querySelector( '.rsvpe-dialog-venue' ).textContent = link.dataset.eventVenue || '';
			dialog.querySelector( '.rsvpe-dialog-summary' ).textContent = link.dataset.eventSummary || '';
			var detail = dialog.querySelector( '.rsvpe-dialog-link' );
			detail.href = link.href;
			detail.textContent = 'View event and RSVP';
			dialog.showModal();
		} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		setupRsvpNotice();
		setupTimezoneControls();
		document.querySelectorAll( '.rsvpe-event-browser' ).forEach( setupBrowser );
		document.querySelectorAll( '.rsvpe-calendar' ).forEach( setupCalendar );
	} );
} )();
