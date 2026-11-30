( function () {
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
				document.body.appendChild( dialog );
			}
			dialog.querySelector( 'h2' ).textContent = link.dataset.eventTitle || link.textContent;
			dialog.querySelector( '.rsvpe-dialog-when' ).textContent = link.dataset.eventWhen || '';
			dialog.querySelector( '.rsvpe-dialog-venue' ).textContent = link.dataset.eventVenue || '';
			dialog.querySelector( '.rsvpe-dialog-summary' ).textContent = link.dataset.eventSummary || '';
			var detail = dialog.querySelector( '.rsvpe-dialog-link' );
			detail.href = link.href;
			detail.textContent = 'View event and RSVP';
			dialog.showModal();
		} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		document.querySelectorAll( '.rsvpe-event-browser' ).forEach( setupBrowser );
		document.querySelectorAll( '.rsvpe-calendar' ).forEach( setupCalendar );
	} );
} )();
