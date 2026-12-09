( function () {
	var visitorTimezone = '';
	var useVisitorTimezone = false;
	var activeCalendarEvent = null;

	function formatVisitorTime( value, format ) {
		var date = new Date( value );
		if ( Number.isNaN( date.getTime() ) ) { return ''; }
		var options = 'time' === format ? { timeStyle: 'short' } : { dateStyle: 'medium', timeStyle: 'short' };
		options.timeZone = visitorTimezone;
		return new Intl.DateTimeFormat( undefined, options ).format( date );
	}

	function formatCalendarTime( link ) {
		if ( ! useVisitorTimezone || ! link.dataset.eventStart ) { return link.dataset.eventWhen || ''; }
		var start = formatVisitorTime( link.dataset.eventStart, 'datetime' );
		var endValue = link.dataset.eventEnd;
		if ( ! endValue ) {
			var end = new Date( link.dataset.eventStart );
			end.setTime( end.getTime() + 60 * 60 * 1000 );
			endValue = end.toISOString();
		}
		var endTime = formatVisitorTime( endValue, 'time' );
		return start + ( endTime ? ' – ' + endTime : '' ) + ' ' + visitorTimezone;
	}

	function renderTimezoneState() {
		document.querySelectorAll( '[data-rsvpe-time]' ).forEach( function ( time ) {
			if ( ! Object.prototype.hasOwnProperty.call( time.dataset, 'siteText' ) ) {
				time.dataset.siteText = time.textContent;
			}
			time.textContent = useVisitorTimezone ? formatVisitorTime( time.dateTime, time.dataset.rsvpeFormat || 'datetime' ) : time.dataset.siteText;
		} );
		document.querySelectorAll( '[data-rsvpe-timezone-label]' ).forEach( function ( label ) {
			if ( ! Object.prototype.hasOwnProperty.call( label.dataset, 'siteLabel' ) ) {
				label.dataset.siteLabel = label.textContent;
			}
			label.textContent = useVisitorTimezone ? visitorTimezone : label.dataset.siteLabel;
		} );
		document.querySelectorAll( '[data-rsvpe-timezone-toggle]' ).forEach( function ( button ) {
			var siteTimezone = button.dataset.rsvpeSiteTimezone || 'UTC';
			button.setAttribute( 'aria-pressed', useVisitorTimezone ? 'true' : 'false' );
			var template = useVisitorTimezone ? button.dataset.rsvpeShowSite : button.dataset.rsvpeShowLocal;
			button.textContent = template ? template.replace( '%s', useVisitorTimezone ? siteTimezone : visitorTimezone ) : ( useVisitorTimezone ? siteTimezone : visitorTimezone );
		} );
		if ( activeCalendarEvent ) {
			document.querySelector( '.rsvpe-dialog-when' ).textContent = formatCalendarTime( activeCalendarEvent );
		}
	}

	function setupTimezoneControls() {
		var buttons = document.querySelectorAll( '[data-rsvpe-timezone-toggle]' );
		if ( ! buttons.length || ! window.Intl || ! Intl.DateTimeFormat ) { return; }
		try {
			visitorTimezone = Intl.DateTimeFormat().resolvedOptions().timeZone;
			if ( ! visitorTimezone ) { return; }
		} catch ( error ) {
			return;
		}
		var siteTimezone = buttons[0].dataset.rsvpeSiteTimezone || 'UTC';
		if ( siteTimezone !== visitorTimezone ) {
			buttons.forEach( function ( button ) { button.hidden = false; } );
		}
		document.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-rsvpe-timezone-toggle]' );
			if ( ! button ) { return; }
			useVisitorTimezone = ! useVisitorTimezone;
			renderTimezoneState();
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
		setupTimezoneControls();
		document.querySelectorAll( '.rsvpe-event-browser' ).forEach( setupBrowser );
		document.querySelectorAll( '.rsvpe-calendar' ).forEach( setupCalendar );
	} );
} )();
