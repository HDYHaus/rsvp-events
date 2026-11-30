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

	public function test_calendar_view_renders_month_navigation_and_empty_state() {
		$html = do_shortcode( '[rsvp_events view="calendar"]' );

		$this->assertStringContainsString( 'Previous month', $html );
		$this->assertStringContainsString( 'Next month', $html );
		$this->assertStringContainsString( 'rsvpe-calendar-grid', $html );
	}
}
