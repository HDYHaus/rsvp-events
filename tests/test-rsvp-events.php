<?php
/**
 * Integration checks for the public event display and RSVP storage schema.
 */
class RSVPE_Release_Readiness_Test extends WP_UnitTestCase {
	public function set_up() {
		parent::set_up();
		RSVPE_Plugin::activate();
	}

	public function test_event_listing_renders_a_published_event_and_rsvp_form() {
		$event_id = self::factory()->post->create( array(
			'post_title'   => 'Readiness test event',
			'post_status'  => 'publish',
			'post_content' => 'A disposable event for automated integration checks.',
		) );
		update_post_meta( $event_id, '_rsvpe_start', gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) );
		wp_set_object_terms( $event_id, RSVPE_Plugin::CATEGORY_SLUG, 'category' );

		$html = do_shortcode( '[rsvp_events view="grid"]' );

		$this->assertStringContainsString( 'Readiness test event', $html );
		$this->assertStringContainsString( 'Event details and RSVP', $html );
		$this->assertStringContainsString( 'rsvpe-events', $html );
	}

	public function test_rsvp_table_has_fields_needed_for_guest_and_status_records() {
		global $wpdb;
		$table   = $wpdb->prefix . RSVPE_Plugin::TABLE_SUFFIX;
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}", 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is derived from the trusted WordPress prefix and plugin constant.

		$this->assertContains( 'event_id', $columns );
		$this->assertContains( 'email', $columns );
		$this->assertContains( 'guests', $columns );
		$this->assertContains( 'status', $columns );
		$this->assertContains( 'payment_status', $columns );
	}

	public function test_admin_guest_rsvp_lookup_does_not_match_admin_account_rsvp() {
		global $wpdb;
		$event_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$user_id  = self::factory()->user->create( array( 'user_email' => 'organizer@example.test' ) );
		wp_set_current_user( $user_id );
		$table = $wpdb->prefix . RSVPE_Plugin::TABLE_SUFFIX;
		$wpdb->insert( $table, array(
			'event_id'       => $event_id,
			'user_id'        => $user_id,
			'name'           => 'Organizer',
			'email'          => 'organizer@example.test',
			'phone'          => '',
			'guests'         => 1,
			'status'         => 'confirmed',
			'payment_status' => 'not_required',
			'created_at'     => current_time( 'mysql', true ),
			'updated_at'     => current_time( 'mysql', true ),
		) );
		$organizer_rsvp_id = (int) $wpdb->insert_id;

		$method = new ReflectionMethod( 'RSVPE_Plugin', 'find_rsvp' );
		$method->setAccessible( true );
		$wpdb->insert( $table, array(
			'event_id'       => $event_id,
			'user_id'        => 0,
			'name'           => 'Guest',
			'email'          => 'guest@example.test',
			'phone'          => '',
			'guests'         => 1,
			'status'         => 'confirmed',
			'payment_status' => 'not_required',
			'created_at'     => current_time( 'mysql', true ),
			'updated_at'     => current_time( 'mysql', true ),
		) );
		$guest = $method->invoke( RSVPE_Plugin::instance(), $event_id, 0, 'guest@example.test' );
		$this->assertNotSame( $organizer_rsvp_id, (int) $guest->id );
		$this->assertSame( 'guest@example.test', $guest->email );
		$this->assertSame( 0, (int) $guest->user_id );
	}

	public function test_rsvp_closes_at_event_end_and_stays_open_before_end() {
		$event_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$method   = new ReflectionMethod( 'RSVPE_Plugin', 'event_rsvp_closed' );
		$method->setAccessible( true );

		update_post_meta( $event_id, '_rsvpe_start', gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) );
		update_post_meta( $event_id, '_rsvpe_end', gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) );
		$this->assertFalse( $method->invoke( RSVPE_Plugin::instance(), $event_id ) );

		update_post_meta( $event_id, '_rsvpe_end', gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ) );
		$this->assertTrue( $method->invoke( RSVPE_Plugin::instance(), $event_id ) );

		delete_post_meta( $event_id, '_rsvpe_end' );
		$this->assertTrue( $method->invoke( RSVPE_Plugin::instance(), $event_id ) );
	}

	public function test_calendar_view_renders_month_navigation_and_empty_state() {
		$html = do_shortcode( '[rsvp_events view="calendar"]' );

		$this->assertStringContainsString( 'Previous month', $html );
		$this->assertStringContainsString( 'Next month', $html );
		$this->assertStringContainsString( 'rsvpe-calendar-grid', $html );
	}

	public function test_event_registry_migration_finds_existing_events_and_restores_category() {
		self::factory()->post->create_many( 205, array( 'post_status' => 'publish' ) );
		$event_id = self::factory()->post->create( array(
			'post_title'  => 'Uncategorized registry event',
			'post_status' => 'publish',
		) );
		update_post_meta( $event_id, '_rsvpe_start', '2027-01-01 18:00:00' );
		$term = get_term_by( 'slug', RSVPE_Plugin::CATEGORY_SLUG, 'category' );
		$this->assertNotWPError( wp_delete_term( $term->term_id, 'category' ) );
		delete_option( RSVPE_Plugin::EVENT_IDS_OPTION );

		RSVPE_Plugin::activate();
		$registered_ids = get_option( RSVPE_Plugin::EVENT_IDS_OPTION );
		$this->assertContains( $event_id, $registered_ids );
		$this->assertSame( 1, count( array_filter( $registered_ids, function( $id ) use ( $event_id ) { return (int) $event_id === (int) $id; } ) ) );
		$this->assertTrue( has_term( RSVPE_Plugin::CATEGORY_SLUG, 'category', $event_id ) );

		$method = new ReflectionMethod( 'RSVPE_Plugin', 'get_event_posts' );
		$method->setAccessible( true );
		$events = $method->invoke( RSVPE_Plugin::instance(), 'publish' );
		$this->assertContains( $event_id, wp_list_pluck( $events, 'ID' ) );

		$registered_ids_before_second_migration = $registered_ids;
		RSVPE_Plugin::activate();
		$this->assertSame( $registered_ids_before_second_migration, get_option( RSVPE_Plugin::EVENT_IDS_OPTION ) );
	}

	public function test_event_registry_tracks_metadata_changes_and_deletion() {
		$event_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $event_id, '_rsvpe_start', '2027-01-01 18:00:00' );
		$this->assertContains( $event_id, get_option( RSVPE_Plugin::EVENT_IDS_OPTION ) );

		delete_post_meta( $event_id, '_rsvpe_start' );
		$this->assertNotContains( $event_id, get_option( RSVPE_Plugin::EVENT_IDS_OPTION ) );

		update_post_meta( $event_id, '_rsvpe_start', '2027-01-01 18:00:00' );
		wp_delete_post( $event_id, true );
		$this->assertNotContains( $event_id, get_option( RSVPE_Plugin::EVENT_IDS_OPTION ) );
	}

	public function test_recreated_events_category_restores_registered_posts() {
		$event_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $event_id, '_rsvpe_start', '2027-01-01 18:00:00' );
		$term = get_term_by( 'slug', RSVPE_Plugin::CATEGORY_SLUG, 'category' );
		wp_delete_term( $term->term_id, 'category' );
		$this->assertFalse( has_term( RSVPE_Plugin::CATEGORY_SLUG, 'category', $event_id ) );
		global $wpdb;
		$table = $wpdb->prefix . RSVPE_Plugin::TABLE_SUFFIX;
		$wpdb->insert( $table, array(
			'event_id'      => $event_id,
			'user_id'       => 0,
			'name'          => 'Category recovery guest',
			'email'         => 'category-recovery@example.test',
			'phone'         => '',
			'guests'        => 1,
			'status'        => 'confirmed',
			'payment_status'=> 'not_required',
			'created_at'    => current_time( 'mysql', true ),
			'updated_at'    => current_time( 'mysql', true ),
		) );

		wp_insert_term( 'Events', 'category', array( 'slug' => RSVPE_Plugin::CATEGORY_SLUG ) );
		$this->assertTrue( has_term( RSVPE_Plugin::CATEGORY_SLUG, 'category', $event_id ) );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_id = %d', $table, $event_id ) ) );
	}

	public function test_recurring_occurrences_are_registered_as_events() {
		$event_id = self::factory()->post->create( array(
			'post_title'  => 'Registry recurrence master',
			'post_status' => 'publish',
		) );
		$start = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		update_post_meta( $event_id, '_rsvpe_start', $start );
		update_post_meta( $event_id, '_rsvpe_end', gmdate( 'Y-m-d H:i:s', strtotime( $start . ' UTC' ) + HOUR_IN_SECONDS ) );
		update_post_meta( $event_id, '_rsvpe_recurrence', 'weekly' );
		update_post_meta( $event_id, '_rsvpe_until', gmdate( 'Y-m-d', time() + 15 * DAY_IN_SECONDS ) );

		RSVPE_Plugin::instance()->generate_occurrences( $event_id );
		$registered_ids = get_option( RSVPE_Plugin::EVENT_IDS_OPTION );
		$this->assertGreaterThan( 1, count( $registered_ids ) );
		$method = new ReflectionMethod( 'RSVPE_Plugin', 'get_event_posts' );
		$method->setAccessible( true );
		$events = $method->invoke( RSVPE_Plugin::instance(), array( 'publish', 'future' ) );
		$this->assertGreaterThan( 1, count( $events ) );
	}

	public function test_rest_event_updates_keep_the_post_registered_and_categorized() {
		$event_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $event_id, '_rsvpe_start', '2027-01-01 18:00:00' );
		wp_remove_object_terms( $event_id, RSVPE_Plugin::CATEGORY_SLUG, 'category' );
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $event_id );

		do_action( 'rest_after_insert_post', get_post( $event_id ), $request, false );

		$this->assertContains( $event_id, get_option( RSVPE_Plugin::EVENT_IDS_OPTION ) );
		$this->assertTrue( has_term( RSVPE_Plugin::CATEGORY_SLUG, 'category', $event_id ) );
	}

	public function test_rsvp_confirmation_notice_is_focusable_after_redirect() {
		$event_id = self::factory()->post->create( array(
			'post_title'  => 'RSVP confirmation notice event',
			'post_status' => 'publish',
		) );
		$settings_method = new ReflectionMethod( 'RSVPE_Plugin', 'default_settings' );
		$settings_method->setAccessible( true );
		$form_method = new ReflectionMethod( 'RSVPE_Plugin', 'rsvp_form' );
		$form_method->setAccessible( true );
		$had_notice = isset( $_GET['rsvpe_message'] );
		$old_notice = $had_notice ? $_GET['rsvpe_message'] : null;
		$_GET['rsvpe_message'] = 'Your RSVP is confirmed.';
		try {
			$html = $form_method->invoke( RSVPE_Plugin::instance(), $event_id, $settings_method->invoke( null ) );
		} finally {
			if ( $had_notice ) {
				$_GET['rsvpe_message'] = $old_notice;
			} else {
				unset( $_GET['rsvpe_message'] );
			}
		}

		$this->assertStringContainsString( '<p class="rsvpe-notice" id="rsvpe-notice" role="status" tabindex="-1">Your RSVP is confirmed.</p>', $html );
	}

	public function test_confirmation_email_uses_event_template_and_prefilled_google_calendar_link() {
		$event_id = self::factory()->post->create( array(
			'post_title'   => 'Email & Calendar event',
			'post_status'  => 'publish',
			'post_content' => 'Event details for the calendar invitation.',
		) );
		update_post_meta( $event_id, '_rsvpe_start', '2026-12-10 18:00:00' );
		update_post_meta( $event_id, '_rsvpe_end', '2026-12-10 19:00:00' );
		update_post_meta( $event_id, '_rsvpe_venue', 'Google Meet' );
		update_post_meta( $event_id, '_rsvpe_email_subject', 'You are booked for {event_title}' );
		update_post_meta( $event_id, '_rsvpe_email_message', "Hi {name},\n\n{event_title}: {guest_count} guest(s), status {status}.\nEvent date: {event_date}\nVenue: {venue}\nMeet here: https://meet.example.test/room\nAdd to calendar: {calendar_url}\n{event_url}" );

		$captured = array();
		$capture_mail = function( $args ) use ( &$captured ) {
			$captured = $args;
			return $args;
		};
		add_filter( 'wp_mail', $capture_mail );
		try {
			$method = new ReflectionMethod( 'RSVPE_Plugin', 'send_confirmation' );
			$method->setAccessible( true );
			$method->invoke( RSVPE_Plugin::instance(), $event_id, 'guest@example.test', 'Mary', 2, 'confirmed' );
		} finally {
			remove_filter( 'wp_mail', $capture_mail );
		}

		$this->assertSame( 'You are booked for Email & Calendar event', $captured['subject'] );
		$this->assertStringContainsString( "Hi Mary,\n\nEmail & Calendar event: 2 guest(s), status Confirmed.", $captured['message'] );
		$this->assertStringContainsString( 'Event date: ' . wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( '2026-12-10 18:00:00 UTC' ) ), $captured['message'] );
		$this->assertStringContainsString( 'Venue: Google Meet', $captured['message'] );
		$this->assertStringContainsString( get_permalink( $event_id ), $captured['message'] );
		$this->assertStringNotContainsString( '\\n', $captured['message'] );
		$this->assertStringContainsString( 'https://meet.example.test/room', $captured['message'] );
		$this->assertSame( 1, preg_match( '~https://calendar\.google\.com/calendar/render\?[^\\s]+~', $captured['message'], $matches ) );
		wp_parse_str( (string) wp_parse_url( $matches[0], PHP_URL_QUERY ), $calendar_args );
		$this->assertSame( 'TEMPLATE', $calendar_args['action'] );
		$this->assertSame( 'Email & Calendar event', $calendar_args['text'] );
		$this->assertSame( '20261210T180000Z/20261210T190000Z', $calendar_args['dates'] );
		$this->assertSame( 'Google Meet', $calendar_args['location'] );
		$this->assertStringContainsString( get_permalink( $event_id ), $calendar_args['details'] );

		update_option( 'rsvpe_settings', RSVPE_Plugin::instance()->sanitize_settings( array(
			'email_subject'  => 'Site default: {event_title}',
			'email_message'  => "Global greeting for {name}.\nMeeting: https://meet.example.test/room?path=%2Fabc\n{calendar_url}",
		) ) );
		delete_post_meta( $event_id, '_rsvpe_email_subject' );
		delete_post_meta( $event_id, '_rsvpe_email_message' );
		add_filter( 'wp_mail', $capture_mail );
		try {
			$method->invoke( RSVPE_Plugin::instance(), $event_id, 'guest@example.test', 'Mary', 2, 'confirmed' );
		} finally {
			remove_filter( 'wp_mail', $capture_mail );
		}
		$this->assertSame( 'Site default: Email & Calendar event', $captured['subject'] );
		$this->assertStringContainsString( "Global greeting for Mary.\nMeeting: https://meet.example.test/room?path=%2Fabc\nhttps://calendar.google.com/calendar/render?", $captured['message'] );
	}
}
