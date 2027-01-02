<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RSVPE_Plugin {
	const CATEGORY_SLUG = 'rsvp-event';
	const TABLE_SUFFIX   = 'rsvpe_rsvps';
	const EVENT_IDS_OPTION = 'rsvpe_event_post_ids';
	private static $instance;
	private static $syncing_series = false;

	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public static function activate() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = $wpdb->prefix . self::TABLE_SUFFIX;
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			name varchar(190) NOT NULL,
			email varchar(190) NOT NULL DEFAULT '',
			phone varchar(60) NOT NULL DEFAULT '',
			guests smallint(5) unsigned NOT NULL DEFAULT 1,
			status varchar(20) NOT NULL DEFAULT 'confirmed',
			payment_status varchar(20) NOT NULL DEFAULT 'unpaid',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY event_id (event_id),
			KEY event_email (event_id,email),
			KEY user_event (user_id,event_id),
			KEY status (status)
		) {$charset};";
		dbDelta( $sql );
		self::rebuild_event_registry();
		self::ensure_category();
		self::restore_event_categories();
		if ( ! get_option( 'rsvpe_settings' ) ) {
			add_option( 'rsvpe_settings', self::default_settings() );
		}
		flush_rewrite_rules();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'rsvpe_generate_occurrences' );
		flush_rewrite_rules();
	}

	private static function default_settings() {
		return array(
			'access'      => 'both',
			'email'       => 1,
			'email_subject' => __( 'RSVP received: {event_title}', 'rsvp-events' ),
			'email_message' => __( "Hello {name},\n\nYour RSVP for {event_title} has been recorded for {guest_count} guest(s). Status: {status}.\n\nEvent date: {event_date}\nVenue: {venue}\nAdd to calendar: {calendar_url}\n\n{event_url}", 'rsvp-events' ),
			'show_name'   => 1,
			'require_name' => 1,
			'show_email'  => 1,
			'require_email' => 1,
			'show_phone'  => 1,
			'require_phone' => 0,
			'template'    => 'cards',
			'notify_admin'=> 1,
		);
	}

	private static function ensure_category() {
		if ( ! term_exists( self::CATEGORY_SLUG, 'category' ) ) {
			wp_insert_term( __( 'Events', 'rsvp-events' ), 'category', array( 'slug' => self::CATEGORY_SLUG ) );
		}
	}

	/** Rebuild the event ID registry in bounded post batches during migration. */
	private static function rebuild_event_registry() {
		$event_ids = array();
		$page      = 1;
		$batch     = 200;
		do {
			$post_ids = get_posts( array(
				'post_type'              => 'post',
				'post_status'            => 'any',
				'posts_per_page'         => $batch,
				'paged'                  => $page,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			) );
			foreach ( $post_ids as $post_id ) {
				if ( get_post_meta( $post_id, '_rsvpe_start', true ) ) {
					$event_ids[] = (int) $post_id;
				}
			}
			$page++;
		} while ( count( $post_ids ) === $batch );
		update_option( self::EVENT_IDS_OPTION, $event_ids, false );
	}

	/** Ensure existing installs have a registry before event queries run. */
	private static function ensure_event_registry() {
		if ( null === get_option( self::EVENT_IDS_OPTION, null ) ) {
			self::rebuild_event_registry();
		}
	}

	/** Return registered event post IDs. */
	private static function get_event_post_ids() {
		self::ensure_event_registry();
		$event_ids = get_option( self::EVENT_IDS_OPTION, array() );
		return array_values( array_unique( array_filter( array_map( 'absint', (array) $event_ids ) ) ) );
	}

	/** Add a post to the event ID registry. */
	private static function register_event_post( $post_id ) {
		$event_ids = self::get_event_post_ids();
		$post_id   = absint( $post_id );
		if ( $post_id && ! in_array( $post_id, $event_ids, true ) ) {
			$event_ids[] = $post_id;
			sort( $event_ids, SORT_NUMERIC );
			update_option( self::EVENT_IDS_OPTION, $event_ids, false );
		}
	}

	/** Remove a post from the event ID registry. */
	private static function unregister_event_post( $post_id ) {
		$event_ids = self::get_event_post_ids();
		$event_ids = array_values( array_diff( $event_ids, array( absint( $post_id ) ) ) );
		update_option( self::EVENT_IDS_OPTION, $event_ids, false );
	}

	/** Restore the Events category assignment on registered event posts. */
	private static function restore_event_categories() {
		$term = get_term_by( 'slug', self::CATEGORY_SLUG, 'category' );
		if ( ! $term || is_wp_error( $term ) ) {
			return;
		}
		foreach ( self::get_event_post_ids() as $event_id ) {
			if ( 'post' !== get_post_type( $event_id ) || ! metadata_exists( 'post', $event_id, '_rsvpe_start' ) ) {
				self::unregister_event_post( $event_id );
				continue;
			}
			if ( ! has_term( (int) $term->term_id, 'category', $event_id ) ) {
				wp_set_object_terms( $event_id, self::CATEGORY_SLUG, 'category', true );
			}
		}
	}

	private function __construct() {
		add_action( 'init', array( $this, 'register' ) );
		add_action( 'created_category', array( $this, 'restore_category_assignments' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( RSVPE_FILE ), array( $this, 'plugin_action_links' ) );
		add_action( 'add_meta_boxes_post', array( $this, 'add_event_box' ) );
		add_action( 'save_post_post', array( $this, 'save_event' ), 10, 2 );
		add_action( 'added_post_meta', array( $this, 'sync_event_registry' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'sync_event_registry' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'remove_event_from_registry' ), 10, 3 );
		add_action( 'rest_after_insert_post', array( $this, 'save_rest_event' ), 10, 3 );
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'editor_assets' ) );
		add_action( 'enqueue_block_assets', array( $this, 'editor_content_assets' ) );
		add_shortcode( 'rsvp_events', array( $this, 'shortcode' ) );
		add_action( 'init', array( $this, 'register_block' ) );
		add_action( 'admin_post_rsvpe_submit', array( $this, 'submit_rsvp' ) );
		add_action( 'admin_post_nopriv_rsvpe_submit', array( $this, 'submit_rsvp' ) );
		add_action( 'admin_post_rsvpe_calendar', array( $this, 'download_ics' ) );
		add_action( 'admin_post_nopriv_rsvpe_calendar', array( $this, 'download_ics' ) );
		add_action( 'admin_post_rsvpe_status', array( $this, 'update_status' ) );
		add_action( 'pre_get_posts', array( $this, 'event_category_order' ) );
		add_filter( 'the_content', array( $this, 'event_content' ) );
		add_action( 'rsvpe_generate_occurrences', array( $this, 'generate_occurrences' ), 10, 1 );
		add_action( 'before_delete_post', array( $this, 'delete_event_rsvps' ) );
		add_filter( 'manage_posts_columns', array( $this, 'event_admin_columns' ) );
		add_action( 'manage_posts_custom_column', array( $this, 'event_admin_column' ), 10, 2 );
	}

	public function register() {
		self::ensure_category();
	}

	/** Keep the event registry synchronized with the durable start metadata. */
	public function sync_event_registry( $meta_id, $post_id, $meta_key, $meta_value ) {
		if ( '_rsvpe_start' !== $meta_key ) {
			return;
		}
		if ( 'post' === get_post_type( $post_id ) && '' !== (string) $meta_value ) {
			self::register_event_post( $post_id );
		} else {
			self::unregister_event_post( $post_id );
		}
	}

	/** Remove an event when its start metadata is deleted. */
	public function remove_event_from_registry( $meta_ids, $post_id, $meta_key ) {
		if ( '_rsvpe_start' === $meta_key ) {
			self::unregister_event_post( $post_id );
		}
	}

	/** Restore event assignments when the Events category is created manually. */
	public function restore_category_assignments( $term_id ) {
		$term = get_term( $term_id, 'category' );
		if ( $term && ! is_wp_error( $term ) && self::CATEGORY_SLUG === $term->slug ) {
			self::restore_event_categories();
		}
	}

	public function register_block() {
		wp_register_style(
			'rsvpe-block-editor-style',
			RSVPE_URL . 'assets/events.css',
			array(),
			RSVPE_VERSION
		);
		wp_register_script(
			'rsvpe-block',
			RSVPE_URL . 'assets/block.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render' ),
			RSVPE_VERSION,
			true
		);
		register_block_type( 'rsvp-events/list', array(
			'api_version'     => 3,
			'editor_script'   => 'rsvpe-block',
			'editor_style'    => 'rsvpe-block-editor-style',
			'render_callback' => function( $attributes ) {
				$view     = isset( $attributes['view'] ) ? sanitize_key( $attributes['view'] ) : 'grid';
				$template = isset( $attributes['template'] ) ? sanitize_key( $attributes['template'] ) : '';
				return $this->shortcode( array( 'view' => $view, 'template' => $template ) );
			},
			'attributes'      => array(
				'view'     => array( 'type' => 'string', 'default' => 'grid' ),
				'template' => array( 'type' => 'string', 'default' => '' ),
			),
		) );
		register_block_type( 'rsvp-events/event-details', array(
			'api_version'     => 3,
			'editor_script'   => 'rsvpe-block',
			'editor_style'    => 'rsvpe-block-editor-style',
			'render_callback' => function() {
				$id = get_the_ID();
				return $id && get_post_meta( $id, '_rsvpe_start', true ) ? $this->event_detail( $id ) : '';
			},
		) );
		$this->register_event_meta();
		$this->register_patterns();
	}

	public function assets() {
		wp_enqueue_style( 'rsvpe-style', RSVPE_URL . 'assets/events.css', array(), RSVPE_VERSION );
		if ( ! is_admin() ) {
			wp_enqueue_script( 'rsvpe-front', RSVPE_URL . 'assets/events.js', array(), RSVPE_VERSION, true );
		}
	}

	public function editor_assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->post_type ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only editor context; no form data is processed.
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		$owner_id = $post_id ? absint( get_post_meta( $post_id, '_rsvpe_series_owner', true ) ) : 0;
		$series_id = $owner_id ?: $post_id;
		wp_enqueue_script( 'rsvpe-sidebar', RSVPE_URL . 'assets/sidebar.js', array( 'wp-plugins', 'wp-edit-post', 'wp-editor', 'wp-element', 'wp-components', 'wp-core-data' ), RSVPE_VERSION, true );
		wp_localize_script( 'rsvpe-sidebar', 'rsvpeEditor', array(
			'timezone'          => wp_timezone_string() ?: 'UTC',
			'defaultFields'     => wp_parse_args( get_option( 'rsvpe_settings', array() ), self::default_settings() ),
			'fieldMetaPresent'  => array(
				'name'  => metadata_exists( 'post', $post_id, '_rsvpe_show_name' ),
				'email' => metadata_exists( 'post', $post_id, '_rsvpe_show_email' ),
				'phone' => metadata_exists( 'post', $post_id, '_rsvpe_show_phone' ),
			),
			'seriesOccurrence'  => (bool) $owner_id,
			'seriesRecurrence'  => $series_id ? get_post_meta( $series_id, '_rsvpe_recurrence', true ) : '',
			'seriesUntil'       => $series_id ? get_post_meta( $series_id, '_rsvpe_until', true ) : '',
			'seriesTitle'       => $series_id ? get_the_title( $series_id ) : '',
		) );
	}

	public function editor_content_assets() {
		if ( is_admin() ) {
			wp_enqueue_style( 'rsvpe-editor-content', RSVPE_URL . 'assets/events.css', array(), RSVPE_VERSION );
		}
	}

	private function register_event_meta() {
		$fields = array(
			'_rsvpe_start' => 'string', '_rsvpe_end' => 'string', '_rsvpe_venue' => 'string',
			'_rsvpe_email_subject' => 'string', '_rsvpe_email_message' => 'string',
			'_rsvpe_capacity' => 'integer', '_rsvpe_max_guests' => 'integer', '_rsvpe_paid' => 'integer',
			'_rsvpe_rsvp_enabled' => 'integer', '_rsvpe_fields_custom' => 'integer',
			'_rsvpe_show_name' => 'integer', '_rsvpe_require_name' => 'integer',
			'_rsvpe_show_email' => 'integer', '_rsvpe_require_email' => 'integer',
			'_rsvpe_show_phone' => 'integer', '_rsvpe_require_phone' => 'integer',
			'_rsvpe_price' => 'string', '_rsvpe_default_status' => 'string', '_rsvpe_access' => 'string',
			'_rsvpe_show_count' => 'integer', '_rsvpe_pending_capacity' => 'integer', '_rsvpe_approval' => 'integer',
			'_rsvpe_recurrence' => 'string', '_rsvpe_until' => 'string', '_rsvpe_template' => 'string',
			'_rsvpe_series' => 'string', '_rsvpe_series_owner' => 'integer', '_rsvpe_series_scope' => 'string',
		);
		foreach ( $fields as $key => $type ) {
			$args = array(
				'type'              => $type,
				'single'            => true,
				'show_in_rest'      => true,
				'auth_callback'     => function( $allowed, $meta_key, $post_id ) { return current_user_can( 'edit_post', $post_id ); },
				'sanitize_callback' => function( $value ) use ( $key, $type ) { return $this->sanitize_event_meta( $key, $type, $value ); },
			);
			if ( '_rsvpe_rsvp_enabled' === $key ) {
				$args['default'] = 1;
			}
			register_post_meta( 'post', $key, $args );
		}
	}

	private function sanitize_event_meta( $key, $type, $value ) {
		if ( 'integer' === $type ) {
			return absint( $value );
		}
		if ( '_rsvpe_email_message' === $key ) {
			return $this->sanitize_email_message( $value );
		}
		if ( '_rsvpe_email_subject' === $key ) {
			return $this->sanitize_email_subject( $value );
		}
		$value = sanitize_text_field( $value );
		$allowed = array(
			'_rsvpe_default_status' => array( 'confirmed', 'pending' ),
			'_rsvpe_access' => array( 'default', 'both', 'logged_in', 'visitors' ),
			'_rsvpe_recurrence' => array( '', 'weekly', 'monthly' ),
			'_rsvpe_template' => array( '', 'cards', 'editorial', 'compact' ),
			'_rsvpe_series_scope' => array( 'this', 'future' ),
		);
		if ( isset( $allowed[ $key ] ) && ! in_array( $value, $allowed[ $key ], true ) ) {
			return '';
		}
		if ( '_rsvpe_until' === $key && $value && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return '';
		}
		if ( in_array( $key, array( '_rsvpe_start', '_rsvpe_end' ), true ) && $value && ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ) {
			return '';
		}
		return $value;
	}

	/**
	 * Sanitize plain-text email content while preserving newlines and encoded URLs.
	 *
	 * @param mixed $value Email message template.
	 * @return string
	 */
	private function sanitize_email_message( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = wp_strip_all_tags( wp_check_invalid_utf8( $value, true ) );
		return preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value );
	}

	/**
	 * Sanitize a plain-text email subject without HTML-encoding punctuation.
	 *
	 * @param mixed $value Email subject template.
	 * @return string
	 */
	private function sanitize_email_subject( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = wp_strip_all_tags( wp_check_invalid_utf8( $value, true ) );
		$value = str_replace( array( "\r", "\n" ), ' ', $value );
		return preg_replace( '/[\x00-\x1F\x7F]/', '', $value );
	}

	private function register_patterns() {
		if ( ! function_exists( 'register_block_pattern' ) ) {
			return;
		}
		register_block_pattern_category( 'rsvp-events', array( 'label' => __( 'RSVP Events', 'rsvp-events' ) ) );
		register_block_pattern( 'rsvp-events/event-listing', array(
			'title'      => __( 'Event listing', 'rsvp-events' ),
			'categories' => array( 'rsvp-events' ),
			'content'    => '<!-- wp:group {"layout":{"type":"constrained"}} --><div class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading">' . esc_html__( 'Upcoming events', 'rsvp-events' ) . '</h2><!-- /wp:heading --><!-- wp:paragraph --><p>' . esc_html__( 'Browse upcoming events and choose a layout that works for you.', 'rsvp-events' ) . '</p><!-- /wp:paragraph --><!-- wp:rsvp-events/list {"view":"grid"} /--></div><!-- /wp:group -->',
		) );
		register_block_pattern( 'rsvp-events/month-calendar', array(
			'title'      => __( 'Month calendar', 'rsvp-events' ),
			'categories' => array( 'rsvp-events' ),
			'content'    => '<!-- wp:group {"layout":{"type":"constrained"}} --><div class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading">' . esc_html__( 'Event calendar', 'rsvp-events' ) . '</h2><!-- /wp:heading --><!-- wp:paragraph --><p>' . esc_html__( 'Select an event to see its summary and RSVP details.', 'rsvp-events' ) . '</p><!-- /wp:paragraph --><!-- wp:rsvp-events/list {"view":"calendar"} /--></div><!-- /wp:group -->',
		) );
		register_block_pattern( 'rsvp-events/single-event', array(
			'title'      => __( 'Single event with RSVP', 'rsvp-events' ),
			'categories' => array( 'rsvp-events' ),
			'postTypes'  => array( 'post' ),
			'content'    => '<!-- wp:group {"layout":{"type":"constrained"}} --><div class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading">' . esc_html__( 'About this event', 'rsvp-events' ) . '</h2><!-- /wp:heading --><!-- wp:paragraph --><p>' . esc_html__( 'Add your event description here.', 'rsvp-events' ) . '</p><!-- /wp:paragraph --><!-- wp:rsvp-events/event-details /--></div><!-- /wp:group -->',
		) );
	}

	public function register_settings() {
		register_setting( 'rsvpe_settings_group', 'rsvpe_settings', array( $this, 'sanitize_settings' ) );
	}

	public function sanitize_settings( $input ) {
		$input = is_array( $input ) ? $input : array();
		$defaults = self::default_settings();
		$email_subject = $this->sanitize_email_subject( $input['email_subject'] ?? '' );
		$email_message = $this->sanitize_email_message( $input['email_message'] ?? '' );
		return array(
			'access'        => in_array( $input['access'] ?? '', array( 'both', 'logged_in', 'visitors' ), true ) ? $input['access'] : 'both',
			'email'         => empty( $input['email'] ) ? 0 : 1,
			'email_subject' => $email_subject ? $email_subject : $defaults['email_subject'],
			'email_message' => $email_message ? $email_message : $defaults['email_message'],
			'show_name'     => empty( $input['show_name'] ) ? 0 : 1,
			'require_name'  => empty( $input['show_name'] ) || empty( $input['require_name'] ) ? 0 : 1,
			'show_email'    => empty( $input['show_email'] ) ? 0 : 1,
			'require_email' => empty( $input['show_email'] ) || empty( $input['require_email'] ) ? 0 : 1,
			'show_phone'    => empty( $input['show_phone'] ) ? 0 : 1,
			'require_phone' => empty( $input['show_phone'] ) || empty( $input['require_phone'] ) ? 0 : 1,
			'template'      => 'cards',
			'notify_admin'  => empty( $input['notify_admin'] ) ? 0 : 1,
		);
	}

	public function admin_menu() {
		add_menu_page( __( 'RSVP Events', 'rsvp-events' ), __( 'RSVP Events', 'rsvp-events' ), 'edit_posts', 'rsvpe-rsvps', array( $this, 'rsvps_page' ), 'dashicons-calendar-alt', 58 );
		add_submenu_page( 'rsvpe-rsvps', __( 'Event RSVPs', 'rsvp-events' ), __( 'RSVPs', 'rsvp-events' ), 'edit_posts', 'rsvpe-rsvps', array( $this, 'rsvps_page' ) );
		add_submenu_page( 'rsvpe-rsvps', __( 'RSVP Events Settings', 'rsvp-events' ), __( 'Settings', 'rsvp-events' ), 'manage_options', 'rsvpe-settings', array( $this, 'settings_page' ) );
	}

	public function plugin_action_links( $links ) {
		$settings_link = '<a href="' . esc_url( admin_url( 'admin.php?page=rsvpe-settings' ) ) . '">' . esc_html__( 'Settings', 'rsvp-events' ) . '</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}

	public function settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s = wp_parse_args( get_option( 'rsvpe_settings', array() ), self::default_settings() );
		?>
		<div class="wrap"><h1><?php esc_html_e( 'RSVP Events settings', 'rsvp-events' ); ?></h1>
		<form method="post" action="options.php"><?php settings_fields( 'rsvpe_settings_group' ); ?>
		<table class="form-table"><tbody>
		<tr><th><?php esc_html_e( 'Who can RSVP by default', 'rsvp-events' ); ?></th><td><select name="rsvpe_settings[access]"><option value="both" <?php selected( $s['access'], 'both' ); ?>><?php esc_html_e( 'Visitors and logged-in users', 'rsvp-events' ); ?></option><option value="logged_in" <?php selected( $s['access'], 'logged_in' ); ?>><?php esc_html_e( 'Logged-in users only', 'rsvp-events' ); ?></option><option value="visitors" <?php selected( $s['access'], 'visitors' ); ?>><?php esc_html_e( 'Visitors only', 'rsvp-events' ); ?></option></select></td></tr>
		<tr><th><?php esc_html_e( 'Email confirmations', 'rsvp-events' ); ?></th><td><label><input type="checkbox" name="rsvpe_settings[email]" value="1" <?php checked( $s['email'] ); ?>> <?php esc_html_e( 'Send confirmation email when an address is available', 'rsvp-events' ); ?></label></td></tr>
		<tr><th><?php esc_html_e( 'Confirmation email subject', 'rsvp-events' ); ?></th><td><input class="regular-text" type="text" name="rsvpe_settings[email_subject]" value="<?php echo esc_attr( $s['email_subject'] ); ?>"><p class="description"><?php esc_html_e( 'Placeholders: {name}, {event_title}, {guest_count}, {status}, {event_date}, {venue}, {event_url}, {calendar_url}.', 'rsvp-events' ); ?></p></td></tr>
		<tr><th><?php esc_html_e( 'Confirmation email message', 'rsvp-events' ); ?></th><td><textarea class="large-text" rows="10" name="rsvpe_settings[email_message]"><?php echo esc_textarea( $s['email_message'] ); ?></textarea><p class="description"><?php esc_html_e( 'Plain text. Add a virtual meeting URL here, or use the per-event override. Blank per-event fields use these defaults.', 'rsvp-events' ); ?></p></td></tr>
		<tr><th><?php esc_html_e( 'Default RSVP form fields', 'rsvp-events' ); ?></th><td>
		<label><input type="checkbox" name="rsvpe_settings[show_name]" value="1" <?php checked( $s['show_name'] ); ?>> <?php esc_html_e( 'Ask for name', 'rsvp-events' ); ?></label> <label><input type="checkbox" name="rsvpe_settings[require_name]" value="1" <?php checked( $s['require_name'] ); ?>> <?php esc_html_e( 'Require name', 'rsvp-events' ); ?></label><br>
		<label><input type="checkbox" name="rsvpe_settings[show_email]" value="1" <?php checked( $s['show_email'] ); ?>> <?php esc_html_e( 'Ask for email', 'rsvp-events' ); ?></label> <label><input type="checkbox" name="rsvpe_settings[require_email]" value="1" <?php checked( $s['require_email'] ); ?>> <?php esc_html_e( 'Require email', 'rsvp-events' ); ?></label><br>
		<label><input type="checkbox" name="rsvpe_settings[show_phone]" value="1" <?php checked( $s['show_phone'] ); ?>> <?php esc_html_e( 'Ask for telephone', 'rsvp-events' ); ?></label> <label><input type="checkbox" name="rsvpe_settings[require_phone]" value="1" <?php checked( $s['require_phone'] ); ?>> <?php esc_html_e( 'Require telephone', 'rsvp-events' ); ?></label>
		</td></tr>
		<tr><th><?php esc_html_e( 'Admin notifications', 'rsvp-events' ); ?></th><td><label><input type="checkbox" name="rsvpe_settings[notify_admin]" value="1" <?php checked( $s['notify_admin'] ); ?>> <?php esc_html_e( 'Email the site administrator for new RSVPs', 'rsvp-events' ); ?></label></td></tr>
		</tbody></table><?php submit_button(); ?></form>
		<p><?php esc_html_e( 'Events are regular posts assigned to the Events category. Use [rsvp_events view="calendar"], [rsvp_events view="grid"], or [rsvp_events view="list"].', 'rsvp-events' ); ?></p></div>
		<?php
	}

	public function add_event_box() {
		$post = get_post();
		if ( $post && function_exists( 'use_block_editor_for_post' ) && use_block_editor_for_post( $post ) ) {
			return;
		}
		add_meta_box( 'rsvpe-event-details', __( 'Event details and RSVP settings', 'rsvp-events' ), array( $this, 'event_box' ), 'post', 'side', 'high' );
	}

	public function event_box( $post ) {
		$fields = array(
			'start' => get_post_meta( $post->ID, '_rsvpe_start', true ),
			'end' => get_post_meta( $post->ID, '_rsvpe_end', true ),
			'venue' => get_post_meta( $post->ID, '_rsvpe_venue', true ),
			'email_subject' => get_post_meta( $post->ID, '_rsvpe_email_subject', true ),
			'email_message' => get_post_meta( $post->ID, '_rsvpe_email_message', true ),
			'capacity' => get_post_meta( $post->ID, '_rsvpe_capacity', true ),
			'max_guests' => get_post_meta( $post->ID, '_rsvpe_max_guests', true ),
			'price' => get_post_meta( $post->ID, '_rsvpe_price', true ),
			'paid' => get_post_meta( $post->ID, '_rsvpe_paid', true ),
			'status' => get_post_meta( $post->ID, '_rsvpe_default_status', true ),
			'access' => get_post_meta( $post->ID, '_rsvpe_access', true ),
			'show_count' => get_post_meta( $post->ID, '_rsvpe_show_count', true ),
			'pending_capacity' => get_post_meta( $post->ID, '_rsvpe_pending_capacity', true ),
			'approval' => get_post_meta( $post->ID, '_rsvpe_approval', true ),
			'rsvp_enabled' => get_post_meta( $post->ID, '_rsvpe_rsvp_enabled', true ),
			'fields_custom' => get_post_meta( $post->ID, '_rsvpe_fields_custom', true ),
			'show_name' => get_post_meta( $post->ID, '_rsvpe_show_name', true ),
			'require_name' => get_post_meta( $post->ID, '_rsvpe_require_name', true ),
			'show_email' => get_post_meta( $post->ID, '_rsvpe_show_email', true ),
			'require_email' => get_post_meta( $post->ID, '_rsvpe_require_email', true ),
			'show_phone' => get_post_meta( $post->ID, '_rsvpe_show_phone', true ),
			'require_phone' => get_post_meta( $post->ID, '_rsvpe_require_phone', true ),
			'recurrence' => get_post_meta( $post->ID, '_rsvpe_recurrence', true ),
			'until' => get_post_meta( $post->ID, '_rsvpe_until', true ),
			'template' => get_post_meta( $post->ID, '_rsvpe_template', true ),
			'series' => get_post_meta( $post->ID, '_rsvpe_series', true ),
			'series_scope' => 'this',
		);
		$owner_id = absint( get_post_meta( $post->ID, '_rsvpe_series_owner', true ) );
		if ( $owner_id ) {
			$fields['recurrence'] = get_post_meta( $owner_id, '_rsvpe_recurrence', true );
			$fields['until'] = get_post_meta( $owner_id, '_rsvpe_until', true );
		}
		wp_nonce_field( 'rsvpe_save_event', 'rsvpe_nonce' );
		?>
		<p><?php esc_html_e( 'Enter a start date to turn this regular post into an event. It will be assigned to the Events category when published.', 'rsvp-events' ); ?></p>
		<div class="rsvpe-admin-grid">
		<label><?php esc_html_e( 'Start date and time', 'rsvp-events' ); ?><input type="datetime-local" name="rsvpe[start]" value="<?php echo esc_attr( $this->datetime_local( $fields['start'] ) ); ?>"></label>
		<label><?php esc_html_e( 'End date and time', 'rsvp-events' ); ?><input type="datetime-local" name="rsvpe[end]" value="<?php echo esc_attr( $this->datetime_local( $fields['end'] ) ); ?>"></label>
		<label><?php esc_html_e( 'Venue', 'rsvp-events' ); ?><input type="text" name="rsvpe[venue]" value="<?php echo esc_attr( $fields['venue'] ); ?>"></label>
		<label><?php esc_html_e( 'Confirmation email subject (optional)', 'rsvp-events' ); ?><input type="text" name="rsvpe[email_subject]" value="<?php echo esc_attr( $fields['email_subject'] ); ?>"><small><?php esc_html_e( 'Leave blank to use the site default.', 'rsvp-events' ); ?></small></label>
		<label><?php esc_html_e( 'Confirmation email message (optional)', 'rsvp-events' ); ?><textarea name="rsvpe[email_message]" rows="5"><?php echo esc_textarea( $fields['email_message'] ); ?></textarea><small><?php esc_html_e( 'Plain text. Leave blank to use the site default. Placeholders: {name}, {event_title}, {guest_count}, {status}, {event_date}, {venue}, {event_url}, {calendar_url}.', 'rsvp-events' ); ?></small></label>
		<label><?php esc_html_e( 'RSVPs', 'rsvp-events' ); ?><span><input type="checkbox" name="rsvpe[rsvp_enabled]" value="1" <?php checked( '' === $fields['rsvp_enabled'] || $fields['rsvp_enabled'] ); ?>> <?php esc_html_e( 'Accept RSVPs for this event', 'rsvp-events' ); ?></span></label>
		<p class="description"><?php esc_html_e( 'Turn this off for open events. The event date, venue, and calendar link will still display.', 'rsvp-events' ); ?></p>
		<label><?php esc_html_e( 'Capacity (0 = unlimited)', 'rsvp-events' ); ?><input type="number" min="0" name="rsvpe[capacity]" value="<?php echo esc_attr( $fields['capacity'] ); ?>"></label>
		<label><?php esc_html_e( 'Maximum guests per RSVP', 'rsvp-events' ); ?><input type="number" min="1" name="rsvpe[max_guests]" value="<?php echo esc_attr( $fields['max_guests'] ?: 1 ); ?>"></label>
		<label><?php esc_html_e( 'Paid event', 'rsvp-events' ); ?><span><input type="checkbox" name="rsvpe[paid]" value="1" <?php checked( $fields['paid'] ); ?>> <?php esc_html_e( 'Yes — payment is handled separately', 'rsvp-events' ); ?></span></label>
		<label><?php esc_html_e( 'Price note (display only)', 'rsvp-events' ); ?><input type="text" name="rsvpe[price]" value="<?php echo esc_attr( $fields['price'] ); ?>" placeholder="e.g. €25 per guest"></label>
		<label><?php esc_html_e( 'Default RSVP status', 'rsvp-events' ); ?><select name="rsvpe[status]"><option value="confirmed" <?php selected( $fields['status'] ?: 'confirmed', 'confirmed' ); ?>><?php esc_html_e( 'Confirmed', 'rsvp-events' ); ?></option><option value="pending" <?php selected( $fields['status'], 'pending' ); ?>><?php esc_html_e( 'Pending owner review', 'rsvp-events' ); ?></option></select></label>
		<label><?php esc_html_e( 'Who can RSVP', 'rsvp-events' ); ?><select name="rsvpe[access]"><option value="default" <?php selected( $fields['access'] ?: 'default', 'default' ); ?>><?php esc_html_e( 'Use site default', 'rsvp-events' ); ?></option><option value="both" <?php selected( $fields['access'], 'both' ); ?>><?php esc_html_e( 'Visitors and logged-in users', 'rsvp-events' ); ?></option><option value="logged_in" <?php selected( $fields['access'], 'logged_in' ); ?>><?php esc_html_e( 'Logged-in users only', 'rsvp-events' ); ?></option><option value="visitors" <?php selected( $fields['access'], 'visitors' ); ?>><?php esc_html_e( 'Visitors only', 'rsvp-events' ); ?></option></select></label>
		<label><?php esc_html_e( 'RSVP count', 'rsvp-events' ); ?><span><input type="checkbox" name="rsvpe[show_count]" value="1" <?php checked( $fields['show_count'] ); ?>> <?php esc_html_e( 'Show confirmed guests publicly', 'rsvp-events' ); ?></span></label>
		<label><?php esc_html_e( 'Pending RSVPs and capacity', 'rsvp-events' ); ?><span><input type="checkbox" name="rsvpe[pending_capacity]" value="1" <?php checked( $fields['pending_capacity'] ); ?>> <?php esc_html_e( 'Count pending RSVPs toward capacity', 'rsvp-events' ); ?></span></label>
		<label><?php esc_html_e( 'Require approval', 'rsvp-events' ); ?><span><input type="checkbox" name="rsvpe[approval]" value="1" <?php checked( $fields['approval'] ); ?>> <?php esc_html_e( 'Free RSVPs start pending', 'rsvp-events' ); ?></span></label>
		<fieldset><legend><?php esc_html_e( 'RSVP form fields', 'rsvp-events' ); ?></legend>
		<p class="description"><?php esc_html_e( 'These choices apply when Customize fields for this event is checked. Otherwise the site-wide defaults are used.', 'rsvp-events' ); ?></p>
		<label><span><input type="checkbox" name="rsvpe[fields_custom]" value="1" <?php checked( $fields['fields_custom'] ); ?>> <?php esc_html_e( 'Customize fields for this event', 'rsvp-events' ); ?></span></label>
		<?php foreach ( array( 'name' => __( 'Name', 'rsvp-events' ), 'email' => __( 'Email', 'rsvp-events' ), 'phone' => __( 'Telephone', 'rsvp-events' ) ) as $field => $label ) : ?>
		<?php /* translators: %s: RSVP field label (Name, Email, or Telephone). */ ?>
		<label><span><input type="checkbox" name="rsvpe[show_<?php echo esc_attr( $field ); ?>]" value="1" <?php checked( $fields['show_' . $field] ); ?>> <?php echo esc_html( sprintf( __( 'Ask for %s', 'rsvp-events' ), $label ) ); ?></span></label>
		<?php /* translators: %s: RSVP field label (Name, Email, or Telephone). */ ?>
		<label><span><input type="checkbox" name="rsvpe[require_<?php echo esc_attr( $field ); ?>]" value="1" <?php checked( $fields['require_' . $field] ); ?>> <?php echo esc_html( sprintf( __( 'Require %s', 'rsvp-events' ), $label ) ); ?></span></label>
		<?php endforeach; ?>
		</fieldset>
		<label><?php esc_html_e( 'Repeat event', 'rsvp-events' ); ?><select name="rsvpe[recurrence]"><option value="" <?php selected( $fields['recurrence'], '' ); ?>><?php esc_html_e( 'Does not repeat', 'rsvp-events' ); ?></option><option value="weekly" <?php selected( $fields['recurrence'], 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'rsvp-events' ); ?></option><option value="monthly" <?php selected( $fields['recurrence'], 'monthly' ); ?>><?php esc_html_e( 'Monthly', 'rsvp-events' ); ?></option></select></label>
		<label><?php esc_html_e( 'Repeat until', 'rsvp-events' ); ?><input type="date" name="rsvpe[until]" value="<?php echo esc_attr( $fields['until'] ); ?>"><small><?php esc_html_e( 'Occurrences become individual event posts.', 'rsvp-events' ); ?></small></label>
		<?php if ( $fields['series'] ) : ?><label><?php esc_html_e( 'Series edit scope', 'rsvp-events' ); ?><select name="rsvpe[series_scope]"><option value="this"><?php esc_html_e( 'This event only', 'rsvp-events' ); ?></option><option value="future"><?php esc_html_e( 'This event and future occurrences', 'rsvp-events' ); ?></option></select></label><?php endif; ?>
		</div>
		<?php
	}

	public function save_event( $post_id, $post ) {
		if ( self::$syncing_series || empty( $_POST['rsvpe_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['rsvpe_nonce'] ) ), 'rsvpe_save_event' ) || wp_is_post_revision( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$data  = isset( $_POST['rsvpe'] ) && is_array( $_POST['rsvpe'] ) ? map_deep( wp_unslash( $_POST['rsvpe'] ), 'sanitize_text_field' ) : array();
		// This custom sanitizer strips markup and control bytes while preserving encoded URLs and line breaks.
		$email_message = isset( $_POST['rsvpe']['email_message'] ) ? $this->sanitize_email_message( wp_unslash( $_POST['rsvpe']['email_message'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- See sanitizer rationale above.
		$start = sanitize_text_field( $data['start'] ?? '' );
		$end   = sanitize_text_field( $data['end'] ?? '' );
		if ( $start ) {
			$this->set_meta( $post_id, '_rsvpe_start', $this->local_to_mysql( $start, $post_id ) );
			$this->set_meta( $post_id, '_rsvpe_end', $end ? $this->local_to_mysql( $end, $post_id ) : '' );
			$this->set_meta( $post_id, '_rsvpe_venue', sanitize_text_field( $data['venue'] ?? '' ) );
			$this->set_meta( $post_id, '_rsvpe_email_subject', $this->sanitize_email_subject( $data['email_subject'] ?? '' ) );
			$this->set_meta( $post_id, '_rsvpe_email_message', $email_message );
			$this->set_meta( $post_id, '_rsvpe_capacity', absint( $data['capacity'] ?? 0 ) );
			$this->set_meta( $post_id, '_rsvpe_max_guests', max( 1, absint( $data['max_guests'] ?? 1 ) ) );
			$this->set_meta( $post_id, '_rsvpe_paid', empty( $data['paid'] ) ? 0 : 1 );
			$this->set_meta( $post_id, '_rsvpe_price', sanitize_text_field( $data['price'] ?? '' ) );
			$this->set_meta( $post_id, '_rsvpe_default_status', in_array( $data['status'] ?? '', array( 'pending', 'confirmed' ), true ) ? $data['status'] : 'confirmed' );
			$this->set_meta( $post_id, '_rsvpe_access', in_array( $data['access'] ?? '', array( 'default', 'both', 'visitors', 'logged_in' ), true ) ? $data['access'] : 'default' );
			$this->set_meta( $post_id, '_rsvpe_show_count', empty( $data['show_count'] ) ? 0 : 1 );
			$this->set_meta( $post_id, '_rsvpe_pending_capacity', empty( $data['pending_capacity'] ) ? 0 : 1 );
			$this->set_meta( $post_id, '_rsvpe_approval', empty( $data['approval'] ) ? 0 : 1 );
			$this->set_meta( $post_id, '_rsvpe_rsvp_enabled', empty( $data['rsvp_enabled'] ) ? 0 : 1 );
			$this->set_meta( $post_id, '_rsvpe_fields_custom', empty( $data['fields_custom'] ) ? 0 : 1 );
			foreach ( array( 'name', 'email', 'phone' ) as $field ) {
				$show = empty( $data[ 'show_' . $field ] ) ? 0 : 1;
				$this->set_meta( $post_id, '_rsvpe_show_' . $field, $show );
				$this->set_meta( $post_id, '_rsvpe_require_' . $field, $show && ! empty( $data[ 'require_' . $field ] ) ? 1 : 0 );
			}
			$this->set_meta( $post_id, '_rsvpe_template', in_array( $data['template'] ?? '', array( 'cards', 'editorial', 'compact' ), true ) ? $data['template'] : '' );
			wp_set_object_terms( $post_id, self::CATEGORY_SLUG, 'category', true );
			$recurrence = in_array( $data['recurrence'] ?? '', array( 'weekly', 'monthly' ), true ) ? $data['recurrence'] : '';
			$this->set_meta( $post_id, '_rsvpe_recurrence', $recurrence );
			$until = sanitize_text_field( $data['until'] ?? '' );
			$this->set_meta( $post_id, '_rsvpe_until', preg_match( '/^\d{4}-\d{2}-\d{2}$/', $until ) ? $until : '' );
			if ( get_post_meta( $post_id, '_rsvpe_series', true ) && ( $data['series_scope'] ?? 'this' ) === 'future' ) {
				$this->sync_future_occurrences( $post_id, $post );
			}
			if ( $recurrence && ! wp_is_post_autosave( $post_id ) ) {
				$this->sync_series( $post_id, $post, $recurrence, $until );
			}
		} else {
			delete_post_meta( $post_id, '_rsvpe_start' );
		}
	}

	public function save_rest_event( $post, $request, $creating ) {
		if ( ! $post || 'post' !== $post->post_type || wp_is_post_autosave( $post->ID ) || self::$syncing_series ) {
			return;
		}
		$start = get_post_meta( $post->ID, '_rsvpe_start', true );
		if ( ! $start ) {
			return;
		}
		wp_set_object_terms( $post->ID, self::CATEGORY_SLUG, 'category', true );
		if ( 'future' === get_post_meta( $post->ID, '_rsvpe_series_scope', true ) && get_post_meta( $post->ID, '_rsvpe_series', true ) ) {
			$this->sync_future_occurrences( $post->ID, $post );
			update_post_meta( $post->ID, '_rsvpe_series_scope', 'this' );
		}
		$recurrence = get_post_meta( $post->ID, '_rsvpe_recurrence', true );
		if ( in_array( $recurrence, array( 'weekly', 'monthly' ), true ) ) {
			$until = get_post_meta( $post->ID, '_rsvpe_until', true );
			$this->sync_series( $post->ID, $post, $recurrence, $until );
		}
	}

	private function set_meta( $id, $key, $value ) {
		update_post_meta( $id, $key, $value );
	}

	/**
	 * Write privacy-safe diagnostics when WordPress debug logging is enabled.
	 *
	 * @param string $message Diagnostic message without RSVP personal data.
	 * @return void
	 */
	private static function log_error( $message ) {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG || ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) {
			return;
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional opt-in diagnostics; messages exclude RSVP personal data and are gated by WP_DEBUG_LOG.
		error_log( '[RSVP Events] ' . sanitize_text_field( $message ) );
	}

	/**
	 * Log failed RSVP table writes without guest-submitted fields.
	 *
	 * @param string $operation Failed operation.
	 * @param int    $event_id  Event post ID.
	 * @return void
	 */
	private static function log_database_error( $operation, $event_id ) {
		global $wpdb;
		$error = sanitize_text_field( $wpdb->last_error );
		self::log_error( sprintf( '%1$s failed for event %2$d. Database error: %3$s', $operation, absint( $event_id ), $error ?: 'No database error details were provided.' ) );
	}

	private function datetime_local( $mysql ) {
		if ( ! $mysql ) {
			return '';
		}
		$ts = get_date_from_gmt( $mysql, 'Y-m-d H:i' );
		return $ts ? str_replace( ' ', 'T', $ts ) : '';
	}

	private function local_to_mysql( $value, $event_id = 0 ) {
		try {
			$date = new DateTimeImmutable( str_replace( 'T', ' ', $value ), wp_timezone() );
			return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		} catch ( Exception $exception ) {
			self::log_error( sprintf( 'Event date/time conversion failed for event %1$d (%2$s).', absint( $event_id ), get_class( $exception ) ) );
			return '';
		}
	}

	private function sync_series( $source_id, $source_post, $frequency, $until ) {
		// Occurrences can pass through the same save hooks as the series master.
		// Always generate from the master so a date suffix never becomes part of
		// the next occurrence's title or date calculations.
		$owner_id = absint( get_post_meta( $source_id, '_rsvpe_series_owner', true ) );
		if ( $owner_id ) {
			$source_id   = $owner_id;
			$source_post = get_post( $owner_id );
			if ( ! $source_post ) {
				return;
			}
			$frequency = get_post_meta( $source_id, '_rsvpe_recurrence', true );
			$until     = get_post_meta( $source_id, '_rsvpe_until', true );
		}
		if ( ! in_array( $frequency, array( 'weekly', 'monthly' ), true ) ) {
			return;
		}
		$start = get_post_meta( $source_id, '_rsvpe_start', true );
		if ( ! $start ) {
			return;
		}
		$start_ts = strtotime( $start . ' UTC' );
		$end      = get_post_meta( $source_id, '_rsvpe_end', true );
		$duration = $end ? max( 0, strtotime( $end . ' UTC' ) - $start_ts ) : 0;
		$limit    = $until ? strtotime( $until . ' 23:59:59 UTC' ) : strtotime( '+12 months', $start_ts );
		$series   = get_post_meta( $source_id, '_rsvpe_series', true );
		if ( ! $series ) {
			$series = wp_generate_uuid4();
			update_post_meta( $source_id, '_rsvpe_series', $series );
		}
		$timestamp = $start_ts;
		$existing_occurrences = $this->get_series_occurrences( $series );
		for ( $i = 0; $i < 120; $i++ ) {
			$timestamp = $this->recurrence_timestamp( $start_ts, $i + 1, $frequency );
			if ( ! $timestamp || $timestamp > $limit ) {
				break;
			}
			$occurrence = gmdate( 'Y-m-d H:i:s', $timestamp );
			if ( isset( $existing_occurrences[ $occurrence ] ) ) {
				$id = (int) $existing_occurrences[ $occurrence ];
				if ( $timestamp > current_time( 'timestamp' ) ) {
					$this->copy_event_fields( $source_id, $id );
				}
				continue;
			}
			$title = sprintf( '%s — %s', $source_post->post_title, wp_date( get_option( 'date_format' ), $timestamp ) );
			self::$syncing_series = true;
			try {
				$id = wp_insert_post( array(
				'post_type' => 'post', 'post_status' => 'publish', 'post_title' => $title,
				'post_content' => $source_post->post_content, 'post_excerpt' => $source_post->post_excerpt,
				'post_author' => $source_post->post_author, 'post_category' => wp_get_post_categories( $source_id ),
				'meta_input' => array( '_rsvpe_series' => $series, '_rsvpe_series_owner' => $source_id, '_rsvpe_occurrence' => gmdate( 'Y-m-d H:i:s', $timestamp ) ),
				), true );
			} finally {
				self::$syncing_series = false;
			}
			if ( is_wp_error( $id ) ) {
				self::log_error( sprintf( 'Recurring occurrence creation failed for event %1$d (%2$s).', absint( $source_id ), sanitize_key( $id->get_error_code() ) ) );
			} elseif ( ! $id ) {
				self::log_error( sprintf( 'Recurring occurrence creation returned no post ID for event %d.', absint( $source_id ) ) );
			}
			if ( $id && ! is_wp_error( $id ) ) {
				$this->copy_event_fields( $source_id, $id );
				update_post_meta( $id, '_rsvpe_start', gmdate( 'Y-m-d H:i:s', $timestamp ) );
				update_post_meta( $id, '_rsvpe_end', $duration ? gmdate( 'Y-m-d H:i:s', $timestamp + $duration ) : '' );
				update_post_meta( $id, '_rsvpe_series', $series );
				update_post_meta( $id, '_rsvpe_series_owner', $source_id );
				update_post_meta( $id, '_rsvpe_occurrence', gmdate( 'Y-m-d H:i:s', $timestamp ) );
				$existing_occurrences[ $occurrence ] = (int) $id;
			}
		}
	}

	/**
	 * Find existing occurrences for a series using the event category and primed post metadata.
	 *
	 * This scans only event posts once per generation run instead of issuing a postmeta join for
	 * every occurrence date.
	 *
	 * @param string $series Series UUID.
	 * @return array<string,int> Occurrence date mapped to post ID.
	 */
	private function get_series_occurrences( $series ) {
		$occurrences = array();
		foreach ( $this->get_event_posts( array( 'publish', 'future', 'draft', 'pending' ) ) as $event ) {
			if ( $series === get_post_meta( $event->ID, '_rsvpe_series', true ) ) {
				$occurrence = get_post_meta( $event->ID, '_rsvpe_occurrence', true );
				if ( $occurrence ) {
					$occurrences[ $occurrence ] = (int) $event->ID;
				}
			}
		}
		return $occurrences;
	}

	/**
	 * Get posts in the Events category with post metadata primed in one batch.
	 *
	 * @param string|array $post_status Post status or statuses.
	 * @return WP_Post[]
	 */
	private function get_event_posts( $post_status = 'publish' ) {
		$event_ids = self::get_event_post_ids();
		if ( ! $event_ids ) {
			return array();
		}
		return get_posts( array(
			'post_type'              => 'post',
			'post_status'            => $post_status,
			'post__in'               => $event_ids,
			'posts_per_page'         => count( $event_ids ),
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'update_post_meta_cache' => true,
			'update_post_term_cache' => false,
		) );
	}

	private function recurrence_timestamp( $start_timestamp, $occurrence_number, $frequency ) {
		$start = ( new DateTimeImmutable( '@' . $start_timestamp ) )->setTimezone( new DateTimeZone( 'UTC' ) );
		if ( 'weekly' === $frequency ) {
			return $start->modify( '+' . absint( $occurrence_number ) . ' weeks' )->getTimestamp();
		}

		// Calculate each monthly date from the original anchor. This keeps a
		// January 31 series on the last day of each month without drifting into
		// March or permanently changing its day after February.
		$month = $start->modify( 'first day of this month' )->modify( '+' . absint( $occurrence_number ) . ' months' );
		$day   = min( (int) $start->format( 'j' ), (int) $month->format( 't' ) );
		return $month->setDate( (int) $month->format( 'Y' ), (int) $month->format( 'n' ), $day )
			->setTime( (int) $start->format( 'H' ), (int) $start->format( 'i' ), (int) $start->format( 's' ) )
			->getTimestamp();
	}

	private function sync_future_occurrences( $edited_id, $edited_post ) {
		$series = get_post_meta( $edited_id, '_rsvpe_series', true );
		$start = get_post_meta( $edited_id, '_rsvpe_start', true );
		if ( ! $series || ! $start ) { return; }
		$cutoff = strtotime( $start . ' UTC' );
		$source_end = get_post_meta( $edited_id, '_rsvpe_end', true );
		$duration = $source_end ? max( 0, strtotime( $source_end . ' UTC' ) - $cutoff ) : 0;
		$posts = $this->get_event_posts( array( 'publish', 'future', 'draft', 'pending' ) );
		$owner_id = absint( get_post_meta( $edited_id, '_rsvpe_series_owner', true ) ) ?: $edited_id;
		$base_title = get_the_title( $owner_id );
		foreach ( $posts as $future ) {
			if ( $future->ID === $edited_id || $series !== get_post_meta( $future->ID, '_rsvpe_series', true ) ) { continue; }
			$occurrence = get_post_meta( $future->ID, '_rsvpe_occurrence', true );
			if ( ! $occurrence || strtotime( $occurrence . ' UTC' ) <= $cutoff ) { continue; }
			$future_start = new DateTimeImmutable( $occurrence, new DateTimeZone( 'UTC' ) );
			$source_start = new DateTimeImmutable( $start, new DateTimeZone( 'UTC' ) );
			$new_start = $future_start->setTime( (int) $source_start->format( 'H' ), (int) $source_start->format( 'i' ), (int) $source_start->format( 's' ) );
			self::$syncing_series = true;
			try {
				wp_update_post( array( 'ID' => $future->ID, 'post_title' => sprintf( '%s — %s', $base_title, wp_date( get_option( 'date_format' ), $new_start->getTimestamp() ) ), 'post_content' => $edited_post->post_content, 'post_excerpt' => $edited_post->post_excerpt ) );
			} finally {
				self::$syncing_series = false;
			}
			$this->copy_event_fields( $edited_id, $future->ID );
			update_post_meta( $future->ID, '_rsvpe_start', $new_start->format( 'Y-m-d H:i:s' ) );
			update_post_meta( $future->ID, '_rsvpe_end', $duration ? $new_start->modify( '+' . $duration . ' seconds' )->format( 'Y-m-d H:i:s' ) : '' );
		}
	}

	private function copy_event_fields( $from, $to ) {
		$keys = array( '_rsvpe_venue', '_rsvpe_email_subject', '_rsvpe_email_message', '_rsvpe_capacity', '_rsvpe_max_guests', '_rsvpe_paid', '_rsvpe_price', '_rsvpe_default_status', '_rsvpe_access', '_rsvpe_show_count', '_rsvpe_pending_capacity', '_rsvpe_approval', '_rsvpe_template', '_rsvpe_rsvp_enabled', '_rsvpe_fields_custom', '_rsvpe_show_name', '_rsvpe_require_name', '_rsvpe_show_email', '_rsvpe_require_email', '_rsvpe_show_phone', '_rsvpe_require_phone' );
		foreach ( $keys as $key ) {
			$value = get_post_meta( $from, $key, true );
			if ( in_array( $key, array( '_rsvpe_email_subject', '_rsvpe_email_message' ), true ) || '' !== $value ) {
				update_post_meta( $to, $key, $value );
			}
		}
		$terms = wp_get_object_terms( $from, 'category', array( 'fields' => 'ids' ) );
		if ( ! is_wp_error( $terms ) ) {
			wp_set_object_terms( $to, $terms, 'category' );
		}
	}

	public function generate_occurrences( $post_id ) {
		$post = get_post( $post_id );
		if ( $post ) {
			$this->sync_series( $post_id, $post, get_post_meta( $post_id, '_rsvpe_recurrence', true ), get_post_meta( $post_id, '_rsvpe_until', true ) );
		}
	}

	public function event_category_order( $query ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin list filter.
		if ( is_admin() && $query->is_main_query() && 'post' === $query->get( 'post_type' ) && ! empty( $_GET['rsvpe_series'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin list filter.
			$series = sanitize_text_field( wp_unslash( $_GET['rsvpe_series'] ) );
			$series_ids = array();
			foreach ( $this->get_event_posts( array( 'publish', 'future', 'draft', 'pending' ) ) as $event ) {
				if ( $series === get_post_meta( $event->ID, '_rsvpe_series', true ) ) {
					$series_ids[] = (int) $event->ID;
				}
			}
			$query->set( 'post__in', $series_ids ? $series_ids : array( 0 ) );
			return;
		}
		if ( ! is_admin() && $query->is_main_query() && $query->is_category( self::CATEGORY_SLUG ) && ! $query->get( 'orderby' ) ) {
			$events = $this->get_event_posts();
			usort( $events, function( $left, $right ) {
				return strcmp( get_post_meta( $left->ID, '_rsvpe_start', true ), get_post_meta( $right->ID, '_rsvpe_start', true ) );
			} );
			$query->set( 'post__in', $events ? wp_list_pluck( $events, 'ID' ) : array( 0 ) );
			$query->set( 'orderby', 'post__in' );
			$query->set( 'order', 'ASC' );
		}
	}

	public function event_admin_columns( $columns ) {
		if ( ! isset( $columns['title'] ) ) {
			return $columns;
		}
		$columns['rsvpe_series'] = __( 'Event series', 'rsvp-events' );
		return $columns;
	}

	public function event_admin_column( $column, $post_id ) {
		if ( 'rsvpe_series' !== $column ) {
			return;
		}
		$series = get_post_meta( $post_id, '_rsvpe_series', true );
		if ( ! $series ) {
			return;
		}
		$owner = absint( get_post_meta( $post_id, '_rsvpe_series_owner', true ) );
		$owner = $owner ?: $post_id;
		$title = get_the_title( $owner );
		$url = add_query_arg( array( 'post_type' => 'post', 'rsvpe_series' => rawurlencode( $series ) ), admin_url( 'edit.php' ) );
		/* translators: %s: The title of the recurring event series. */
		echo '<a href="' . esc_url( $url ) . '">' . esc_html( $title ? sprintf( __( 'View series: %s', 'rsvp-events' ), $title ) : __( 'View series', 'rsvp-events' ) ) . '</a>';
	}

	public function event_content( $content ) {
		// wp_trim_excerpt() applies `the_content` while `get_the_excerpt()` is running.
		// Do not append event details in that context: event_detail() requests the
		// excerpt for the calendar description, which would otherwise recurse.
		if ( doing_filter( 'get_the_excerpt' ) || ! is_singular( 'post' ) || ! in_the_loop() || ! is_main_query() || ! get_post_meta( get_the_ID(), '_rsvpe_start', true ) ) {
			return $content;
		}
		$raw_content = get_post_field( 'post_content', get_the_ID() );
		if ( has_block( 'rsvp-events/event-details', $raw_content ) ) {
			return $content;
		}
		return $content . $this->event_detail( get_the_ID() );
	}

	public function shortcode( $attributes ) {
		$attributes = shortcode_atts( array( 'view' => 'grid', 'template' => '' ), $attributes, 'rsvp_events' );
		$view       = in_array( $attributes['view'], array( 'calendar', 'grid', 'list' ), true ) ? $attributes['view'] : 'grid';
		$template   = 'cards';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only calendar month selector.
		$month      = isset( $_GET['rsvpe_month'] ) ? sanitize_text_field( wp_unslash( $_GET['rsvpe_month'] ) ) : current_time( 'Y-m' );
		if ( ! preg_match( '/^\d{4}-\d{2}$/', $month ) ) {
			$month = current_time( 'Y-m' );
		}
		$from       = 'calendar' === $view ? $month . '-01 00:00:00' : current_time( 'mysql', true );
		$to         = 'calendar' === $view ? gmdate( 'Y-m-t 23:59:59', strtotime( $from ) ) : gmdate( 'Y-m-d H:i:s', strtotime( '+12 months', strtotime( $from . ' UTC' ) ) );
		$events = array();
		foreach ( $this->get_event_posts() as $event ) {
			$start = get_post_meta( $event->ID, '_rsvpe_start', true );
			if ( $start && $start >= $from && $start <= $to ) {
				$events[] = $event;
			}
		}
		usort( $events, function( $left, $right ) {
			return strcmp( get_post_meta( $left->ID, '_rsvpe_start', true ), get_post_meta( $right->ID, '_rsvpe_start', true ) );
		} );
		$events = array_slice( $events, 0, 100 );
		if ( 'calendar' === $view ) {
			return $this->calendar_view( $events, $month );
		}
		$html = '<div class="rsvpe-event-browser"><div class="rsvpe-view-switch" role="group" aria-label="' . esc_attr__( 'Event layout', 'rsvp-events' ) . '"><button type="button" data-rsvpe-view="grid" aria-pressed="' . ( 'list' === $view ? 'false' : 'true' ) . '">' . esc_html__( 'Grid', 'rsvp-events' ) . '</button><button type="button" data-rsvpe-view="list" aria-pressed="' . ( 'list' === $view ? 'true' : 'false' ) . '">' . esc_html__( 'List', 'rsvp-events' ) . '</button>' . $this->timezone_toggle() . '</div>';
		$html .= '<div class="rsvpe-events rsvpe-' . esc_attr( $view ) . ' rsvpe-' . esc_attr( $template ) . '">';
		foreach ( $events as $event ) {
			$html .= $this->event_card( $event->ID, $template, $view );
		}
		if ( ! $events ) {
			$html .= '<p class="rsvpe-empty">' . esc_html__( 'No events scheduled for this month.', 'rsvp-events' ) . '</p>';
		}
		return $html . '</div></div>';
	}

	private function event_card( $id, $template, $view ) {
		$start = get_post_meta( $id, '_rsvpe_start', true );
		$start_timestamp = strtotime( $start . ' UTC' );
		$venue = get_post_meta( $id, '_rsvpe_venue', true );
		$price = get_post_meta( $id, '_rsvpe_price', true );
		$html  = '<article class="rsvpe-card rsvpe-card-' . esc_attr( $template ) . '">';
		if ( has_post_thumbnail( $id ) ) {
			$html .= '<a class="rsvpe-image" href="' . esc_url( get_permalink( $id ) ) . '">' . get_the_post_thumbnail( $id, 'large' ) . '</a>';
		}
		$html .= '<div class="rsvpe-card-body"><time data-rsvpe-time data-rsvpe-format="datetime" datetime="' . esc_attr( get_date_from_gmt( $start, 'c' ) ) . '">' . esc_html( wp_date( get_option( 'date_format' ) . ' · ' . get_option( 'time_format' ), $start_timestamp ) ) . '</time> <span class="rsvpe-timezone-label" data-rsvpe-timezone-label data-rsvpe-site-label="' . esc_attr( $this->event_timezone_label( $start_timestamp ) ) . '">' . esc_html( $this->event_timezone_label( $start_timestamp ) ) . '</span>';
		$html .= '<h3><a href="' . esc_url( get_permalink( $id ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a></h3>';
		if ( $venue ) { $html .= '<p class="rsvpe-venue">' . esc_html( $venue ) . '</p>'; }
		if ( $price ) { $html .= '<p class="rsvpe-price">' . esc_html( $price ) . '</p>'; }
		$html .= '<p class="rsvpe-excerpt">' . esc_html( wp_trim_words( get_the_excerpt( $id ), 18 ) ) . '</p>';
		$html .= '<a class="rsvpe-link" href="' . esc_url( get_permalink( $id ) ) . '">' . esc_html__( 'Event details and RSVP', 'rsvp-events' ) . ' <span aria-hidden="true">→</span></a></div></article>';
		return $html;
	}

	/**
	 * Return the site's timezone and the event's UTC offset at its start time.
	 *
	 * @param int $timestamp Event timestamp.
	 * @return string
	 */
	private function event_timezone_label( $timestamp ) {
		$timezone = wp_timezone_string();
		$offset   = wp_date( 'P', $timestamp );
		if ( 'UTC' === $timezone ) {
			return 'UTC';
		}
		if ( preg_match( '/^[+-]\d{2}:\d{2}$/', $timezone ) ) {
			return 'UTC' . $timezone;
		}
		if ( ! $timezone ) {
			return 'UTC' . $offset;
		}
		return sprintf( '%1$s (UTC%2$s)', $timezone, $offset );
	}

	/**
	 * Render a progressive-enhancement control for visitor-local event times.
	 *
	 * @return string
	 */
	private function timezone_toggle() {
		return '<label class="rsvpe-timezone-control" data-rsvpe-timezone-control hidden><span>' . esc_html__( 'Display times in', 'rsvp-events' ) . '</span> <select data-rsvpe-timezone-select data-rsvpe-site-timezone="' . esc_attr( wp_timezone_string() ?: 'UTC' ) . '" aria-label="' . esc_attr__( 'Display event times in timezone', 'rsvp-events' ) . '"></select></label>';
	}

	private function calendar_view( $events, $month ) {
		$ts         = strtotime( $month . '-01' );
		$year       = (int) gmdate( 'Y', $ts );
		$month_num  = (int) gmdate( 'n', $ts );
		$days       = (int) gmdate( 't', $ts );
		$first_day  = (int) gmdate( 'N', $ts );
		$prev       = gmdate( 'Y-m', strtotime( '-1 month', $ts ) );
		$next       = gmdate( 'Y-m', strtotime( '+1 month', $ts ) );
		$map        = array();
		foreach ( $events as $event ) {
			$day = (int) get_date_from_gmt( get_post_meta( $event->ID, '_rsvpe_start', true ), 'j' );
			$map[ $day ][] = $event;
		}
		$base = remove_query_arg( 'rsvpe_month' );
		$html = '<div class="rsvpe-calendar"><header><a href="' . esc_url( add_query_arg( 'rsvpe_month', $prev, $base ) ) . '" aria-label="' . esc_attr__( 'Previous month', 'rsvp-events' ) . '">‹</a><h2>' . esc_html( wp_date( 'F Y', $ts ) ) . '</h2>' . $this->timezone_toggle() . '<a href="' . esc_url( add_query_arg( 'rsvpe_month', $next, $base ) ) . '" aria-label="' . esc_attr__( 'Next month', 'rsvp-events' ) . '">›</a></header><div class="rsvpe-calendar-grid">';
		foreach ( array( __( 'Mon', 'rsvp-events' ), __( 'Tue', 'rsvp-events' ), __( 'Wed', 'rsvp-events' ), __( 'Thu', 'rsvp-events' ), __( 'Fri', 'rsvp-events' ), __( 'Sat', 'rsvp-events' ), __( 'Sun', 'rsvp-events' ) ) as $weekday ) {
			$html .= '<div class="rsvpe-weekday">' . esc_html( $weekday ) . '</div>';
		}
		for ( $i = 1; $i < $first_day; $i++ ) { $html .= '<div class="rsvpe-day is-empty"></div>'; }
		for ( $day = 1; $day <= $days; $day++ ) {
			$html .= '<div class="rsvpe-day"><span>' . esc_html( $day ) . '</span>';
			foreach ( $map[ $day ] ?? array() as $event ) {
				$event_id = $event->ID;
				$start = get_post_meta( $event_id, '_rsvpe_start', true );
				$start_timestamp = strtotime( $start . ' UTC' );
				$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $start_timestamp ) . ' ' . $this->event_timezone_label( $start_timestamp );
				$venue = get_post_meta( $event_id, '_rsvpe_venue', true );
				$summary = wp_trim_words( get_the_excerpt( $event_id ), 24 );
				$end = get_post_meta( $event_id, '_rsvpe_end', true );
				$html .= '<a class="rsvpe-calendar-event" href="' . esc_url( get_permalink( $event_id ) ) . '" data-event-title="' . esc_attr( get_the_title( $event_id ) ) . '" data-event-when="' . esc_attr( $when ) . '" data-event-start="' . esc_attr( get_date_from_gmt( $start, 'c' ) ) . '" data-event-end="' . esc_attr( $end ? get_date_from_gmt( $end, 'c' ) : '' ) . '" data-event-timezone="' . esc_attr( $this->event_timezone_label( strtotime( $start . ' UTC' ) ) ) . '" data-event-venue="' . esc_attr( $venue ) . '" data-event-summary="' . esc_attr( $summary ) . '">' . esc_html( get_the_title( $event_id ) ) . '</a>';
			}
			$html .= '</div>';
		}
		return $html . '</div></div>';
	}

	private function event_detail( $id ) {
		$start = get_post_meta( $id, '_rsvpe_start', true );
		$end   = get_post_meta( $id, '_rsvpe_end', true );
		$venue = get_post_meta( $id, '_rsvpe_venue', true );
		$price = get_post_meta( $id, '_rsvpe_price', true );
		$show  = get_post_meta( $id, '_rsvpe_show_count', true );
		$settings = $this->event_rsvp_settings( $id );
		$access = get_post_meta( $id, '_rsvpe_access', true );
		$access = ( 'default' === $access || ! $access ) ? $settings['access'] : $access;
		$html = '<section class="rsvpe-detail"><dl>';
		$start_timestamp = strtotime( $start . ' UTC' );
		$html .= '<div><dt>' . esc_html__( 'When', 'rsvp-events' ) . '</dt><dd><time data-rsvpe-time data-rsvpe-format="datetime" datetime="' . esc_attr( get_date_from_gmt( $start, 'c' ) ) . '">' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $start_timestamp ) ) . '</time>';
		if ( $end ) { $end_timestamp = strtotime( $end . ' UTC' ); $html .= ' – <time data-rsvpe-time data-rsvpe-format="time" datetime="' . esc_attr( get_date_from_gmt( $end, 'c' ) ) . '">' . esc_html( wp_date( get_option( 'time_format' ), $end_timestamp ) ) . '</time>'; }
		$html .= ' <span class="rsvpe-timezone-label" data-rsvpe-timezone-label data-rsvpe-site-label="' . esc_attr( $this->event_timezone_label( $start_timestamp ) ) . '">' . esc_html( $this->event_timezone_label( $start_timestamp ) ) . '</span>';
		$html .= '</dd></div>';
		if ( $venue ) { $html .= '<div><dt>' . esc_html__( 'Where', 'rsvp-events' ) . '</dt><dd>' . esc_html( $venue ) . '</dd></div>'; }
		if ( $price ) { $html .= '<div><dt>' . esc_html__( 'Price', 'rsvp-events' ) . '</dt><dd>' . esc_html( $price ) . '</dd></div>'; }
		if ( $show ) { $html .= '<div><dt>' . esc_html__( 'Confirmed guests', 'rsvp-events' ) . '</dt><dd>' . esc_html( $this->guest_count( $id, array( 'confirmed' ) ) ) . '</dd></div>'; }
		$google_calendar_url = $this->google_calendar_url( $id );
		$html .= '</dl>' . $this->timezone_toggle() . '<div class="rsvpe-calendar-actions"><a class="rsvpe-google-calendar-link" href="' . esc_url( $google_calendar_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Add to Google Calendar', 'rsvp-events' ) . '</a><a class="rsvpe-calendar-link" href="' . esc_url( admin_url( 'admin-post.php?action=rsvpe_calendar&event=' . $id ) ) . '">' . esc_html__( 'Download calendar file (.ics)', 'rsvp-events' ) . '</a></div>';
		if ( empty( $settings['rsvp_enabled'] ) ) {
			// Event details and calendar link remain useful when registration is off.
		} elseif ( $this->event_rsvp_closed( $id ) ) {
			$html .= '<p class="rsvpe-closed">' . esc_html__( 'RSVPs are closed for this event.', 'rsvp-events' ) . '</p>';
		} elseif ( is_user_logged_in() && 'visitors' === $access ) {
			$html .= '<p>' . esc_html__( 'This event accepts visitor RSVPs only.', 'rsvp-events' ) . '</p>';
		} elseif ( ! is_user_logged_in() && 'logged_in' === $access ) {
			$html .= '<p>' . esc_html__( 'Please log in to RSVP to this event.', 'rsvp-events' ) . '</p>';
		} else {
			$html .= $this->rsvp_form( $id, $settings );
		}
		return $html . '</section>';
	}

	/**
	 * Build a prefilled Google Calendar event URL.
	 *
	 * @param int $event_id Event post ID.
	 * @return string
	 */
	private function google_calendar_url( $event_id ) {
		$start = get_post_meta( $event_id, '_rsvpe_start', true );
		$start_timestamp = $start ? strtotime( $start . ' UTC' ) : false;
		if ( false === $start_timestamp ) {
			$start_timestamp = current_time( 'timestamp', true );
		}
		$end = get_post_meta( $event_id, '_rsvpe_end', true );
		$end_timestamp = $end ? strtotime( $end . ' UTC' ) : 0;
		if ( ! $end_timestamp || $end_timestamp <= $start_timestamp ) {
			$end_timestamp = $start_timestamp + HOUR_IN_SECONDS;
		}
		$details = wp_specialchars_decode( trim( wp_strip_all_tags( get_the_excerpt( $event_id ) ) . "\n\n" . get_permalink( $event_id ) ) );
		$query = http_build_query( array(
			'action'   => 'TEMPLATE',
			'text'     => wp_specialchars_decode( get_the_title( $event_id ) ),
			'dates'    => gmdate( 'Ymd\\THis\\Z', $start_timestamp ) . '/' . gmdate( 'Ymd\\THis\\Z', $end_timestamp ),
			'details'  => $details,
			'location' => wp_specialchars_decode( get_post_meta( $event_id, '_rsvpe_venue', true ) ),
		), '', '&', PHP_QUERY_RFC3986 );
		return 'https://calendar.google.com/calendar/render?' . $query;
	}

	private function rsvp_form( $event_id, $settings ) {
		$user = wp_get_current_user();
		$show_name = ! empty( $settings['show_name'] );
		$show_email = ! empty( $settings['show_email'] );
		$show_phone = ! empty( $settings['show_phone'] );
		$required_name = $show_name && ! empty( $settings['require_name'] );
		$required_email = $show_email && ! empty( $settings['require_email'] );
		$required_phone = ! empty( $settings['require_phone'] );
		$max = max( 1, (int) get_post_meta( $event_id, '_rsvpe_max_guests', true ) );
		$existing = $this->find_rsvp( $event_id, get_current_user_id(), $user->user_email );
		$name = $existing ? $existing->name : ( $user->exists() ? $user->display_name : '' );
		$email = $existing ? $existing->email : ( $user->exists() ? $user->user_email : '' );
		$phone = $existing ? $existing->phone : '';
		$guests = $existing ? (int) $existing->guests : 1;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice text from a safe redirect.
		$notice = isset( $_GET['rsvpe_message'] ) ? sanitize_text_field( wp_unslash( $_GET['rsvpe_message'] ) ) : '';
		$html = '<div class="rsvpe-form-wrap"><h2>' . esc_html__( 'RSVP', 'rsvp-events' ) . '</h2>';
		if ( $notice ) { $html .= '<p class="rsvpe-notice" id="rsvpe-notice" role="status" tabindex="-1">' . esc_html( $notice ) . '</p>'; }
		$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="rsvpe_submit"><input type="hidden" name="event_id" value="' . esc_attr( $event_id ) . '">';
		$html .= wp_nonce_field( 'rsvpe_rsvp_' . $event_id, '_wpnonce', true, false );
		if ( $show_name ) { $html .= '<label>' . esc_html__( 'Name', 'rsvp-events' ) . ( $required_name ? ' <span>*</span>' : '' ) . '<input ' . ( $required_name ? 'required' : '' ) . ' name="name" value="' . esc_attr( $name ) . '" autocomplete="name"></label>'; }
		if ( $show_email ) { $html .= '<label>' . esc_html__( 'Email', 'rsvp-events' ) . ( $required_email ? ' <span>*</span>' : '' ) . '<input type="email" ' . ( $required_email ? 'required' : '' ) . ' name="email" value="' . esc_attr( $email ) . '" autocomplete="email"></label>'; }
		if ( $show_phone ) { $html .= '<label>' . esc_html__( 'Telephone', 'rsvp-events' ) . ( $required_phone ? ' <span>*</span>' : '' ) . '<input type="tel" ' . ( $required_phone ? 'required' : '' ) . ' name="phone" value="' . esc_attr( $phone ) . '" autocomplete="tel"></label>'; }
		$html .= '<label>' . esc_html__( 'Number of guests (including you)', 'rsvp-events' ) . '<input type="number" min="1" max="' . esc_attr( $max ) . '" name="guests" value="' . esc_attr( min( $guests, $max ) ) . '" required></label>';
		$html .= '<button type="submit">' . esc_html( $existing ? __( 'Update RSVP', 'rsvp-events' ) : __( 'Send RSVP', 'rsvp-events' ) ) . '</button></form></div>';
		return $html;
	}

	private function event_rsvp_settings( $event_id ) {
		$settings = wp_parse_args( get_option( 'rsvpe_settings', array() ), self::default_settings() );
		$enabled = get_post_meta( $event_id, '_rsvpe_rsvp_enabled', true );
		$settings['rsvp_enabled'] = '' === $enabled ? 1 : absint( $enabled );
		if ( get_post_meta( $event_id, '_rsvpe_fields_custom', true ) ) {
			foreach ( array( 'name', 'email', 'phone' ) as $field ) {
				$settings[ 'show_' . $field ] = absint( get_post_meta( $event_id, '_rsvpe_show_' . $field, true ) );
				$settings[ 'require_' . $field ] = $settings[ 'show_' . $field ] ? absint( get_post_meta( $event_id, '_rsvpe_require_' . $field, true ) ) : 0;
			}
		}
		return $settings;
	}

	/** Check whether an event has reached its RSVP closing time. */
	private function event_rsvp_closed( $event_id ) {
		$end   = get_post_meta( $event_id, '_rsvpe_end', true );
		$start = get_post_meta( $event_id, '_rsvpe_start', true );
		$close = $end ?: $start;
		$timestamp = $close ? strtotime( $close . ' UTC' ) : false;
		return false !== $timestamp && $timestamp <= time();
	}

	public function submit_rsvp() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Event ID is required to select the event-specific nonce action below.
		$event_id = absint( $_POST['event_id'] ?? 0 );
		check_admin_referer( 'rsvpe_rsvp_' . $event_id );
		$event = get_post( $event_id );
		if ( ! $event || ! get_post_meta( $event_id, '_rsvpe_start', true ) || ! $this->event_rsvp_settings( $event_id )['rsvp_enabled'] ) {
			wp_die( esc_html__( 'This RSVP form has expired. Please return to the event and try again.', 'rsvp-events' ), '', array( 'response' => 400 ) );
		}
		if ( $this->event_rsvp_closed( $event_id ) ) {
			wp_die( esc_html__( 'RSVPs are closed for this event.', 'rsvp-events' ), '', array( 'response' => 400 ) );
		}
		$settings = $this->event_rsvp_settings( $event_id );
		$access = get_post_meta( $event_id, '_rsvpe_access', true );
		$access = ( 'default' === $access || ! $access ) ? $settings['access'] : $access;
		if ( ( 'logged_in' === $access && ! is_user_logged_in() ) || ( 'visitors' === $access && is_user_logged_in() ) ) {
			$this->redirect_message( $event_id, __( 'RSVP access is restricted for this event.', 'rsvp-events' ) );
		}
		$name = $settings['show_name'] ? sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ) : '';
		$email = $settings['show_email'] ? sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ) : '';
		$phone = $settings['show_phone'] ? sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ) : '';
		$guests = max( 1, absint( $_POST['guests'] ?? 1 ) );
		if ( ( $settings['show_name'] && $settings['require_name'] && ! $name ) || ( $settings['show_email'] && $settings['require_email'] && ! is_email( $email ) ) || ( $email && ! is_email( $email ) ) || ( $settings['show_phone'] && $settings['require_phone'] && ! $phone ) ) {
			$this->redirect_message( $event_id, __( 'Please check the required RSVP details.', 'rsvp-events' ) );
		}
		$max = max( 1, (int) get_post_meta( $event_id, '_rsvpe_max_guests', true ) );
		if ( $guests > $max ) {
			/* translators: %d: Maximum number of guests allowed per RSVP. */
			$this->redirect_message( $event_id, sprintf( __( 'You can reserve up to %d guests per RSVP.', 'rsvp-events' ), $max ) );
		}
		$user_id = get_current_user_id();
		$user = wp_get_current_user();
		// A logged-in organizer submitting for another email must not claim that RSVP
		// as their own account record or overwrite their existing RSVP for this event.
		if ( $user_id && $email && strtolower( $email ) !== strtolower( $user->user_email ) ) {
			$user_id = 0;
		}
		$existing = $this->find_rsvp( $event_id, $user_id, $email );
		if ( $existing ) {
			// Preserve the account association when an organizer edits an existing
			// guest RSVP by email.
			$user_id = (int) $existing->user_id;
		}
		$capacity = absint( get_post_meta( $event_id, '_rsvpe_capacity', true ) );
		$pending_counts = get_post_meta( $event_id, '_rsvpe_pending_capacity', true );
		$statuses = $pending_counts ? array( 'pending', 'confirmed' ) : array( 'confirmed' );
		$occupied = $this->guest_count( $event_id, $statuses );
		$old_counted = $existing && in_array( $existing->status, $statuses, true ) ? (int) $existing->guests : 0;
		$paid = get_post_meta( $event_id, '_rsvpe_paid', true );
		$approval = get_post_meta( $event_id, '_rsvpe_approval', true );
		$status = $paid ? ( get_post_meta( $event_id, '_rsvpe_default_status', true ) ?: 'pending' ) : ( $approval ? 'pending' : 'confirmed' );
		$new_counted = in_array( $status, $statuses, true ) ? $guests : 0;
		if ( $capacity && $occupied - $old_counted + $new_counted > $capacity ) {
			$this->redirect_message( $event_id, __( 'Sorry, there are not enough places left for this RSVP.', 'rsvp-events' ) );
		}
		$now = current_time( 'mysql', true );
		$row = array( 'event_id' => $event_id, 'user_id' => $user_id, 'name' => $name, 'email' => $email, 'phone' => $phone, 'guests' => $guests, 'status' => $status, 'payment_status' => $paid ? 'unpaid' : 'not_required', 'updated_at' => $now );
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE_SUFFIX;
		if ( $existing ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes use the plugin's custom table; related read caches are invalidated below.
			$write_result = $wpdb->update( $table, $row, array( 'id' => $existing->id ) );
			$rsvp_id = (int) $existing->id;
		} else {
			$row['created_at'] = $now;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes use the plugin's custom table; related read caches are invalidated below.
			$write_result = $wpdb->insert( $table, $row );
			$rsvp_id = (int) $wpdb->insert_id;
		}
		if ( false === $write_result ) {
			self::log_database_error( $existing ? 'Updating an RSVP' : 'Creating an RSVP', $event_id );
			$this->redirect_message( $event_id, __( 'We could not save your RSVP. Please try again later.', 'rsvp-events' ) );
		}
		if ( ! $existing ) {
			/**
			 * Notify integrations after a new RSVP row has been written successfully.
			 * Existing RSVP updates and failed writes do not fire this action.
			 * No visitor-supplied contact details are exposed to callbacks.
			 *
			 * @param string $event_slug Public event slug.
			 * @param string $status     Initial RSVP status: confirmed or pending.
			 * @param int    $rsvp_id    Internal RSVP row ID for local idempotency only.
			 */
			do_action( 'rsvpe_rsvp_created', sanitize_title( $event->post_name ), sanitize_key( $status ), $rsvp_id );
		}
		$this->invalidate_rsvp_cache( $event_id );
		if ( $settings['email'] && $email ) {
			if ( ! $this->send_confirmation( $event_id, $email, $name, $guests, $status ) ) {
				self::log_error( sprintf( 'Guest confirmation email delivery failed for event %d.', absint( $event_id ) ) );
			}
		}
		if ( $settings['notify_admin'] ) {
			/* translators: %s: The title of the event. */
			$admin_subject = sprintf( __( 'New RSVP: %s', 'rsvp-events' ), get_the_title( $event_id ) );
			/* translators: 1: Guest name. 2: Event title. 3: Guest count. 4: RSVP status. */
			$admin_message = sprintf( __( '%1$s has submitted an RSVP for %2$s (%3$d guests, status: %4$s).', 'rsvp-events' ), $name ?: __( 'A guest', 'rsvp-events' ), get_the_title( $event_id ), $guests, $status );
			if ( ! wp_mail( get_option( 'admin_email' ), $admin_subject, $admin_message ) ) {
				self::log_error( sprintf( 'Admin notification email delivery failed for event %d.', absint( $event_id ) ) );
			}
		}
		$this->redirect_message( $event_id, 'pending' === $status ? __( 'Your RSVP has been received and is awaiting confirmation.', 'rsvp-events' ) : __( 'Your RSVP is confirmed.', 'rsvp-events' ) );
	}

	private function redirect_message( $event_id, $message ) {
		wp_safe_redirect( add_query_arg( 'rsvpe_message', rawurlencode( $message ), get_permalink( $event_id ) ), 303, 'RSVP Events' );
		exit;
	}

	private function find_rsvp( $event_id, $user_id, $email ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE_SUFFIX;
		$cache_key = 'find_' . absint( $event_id ) . '_' . md5( absint( $user_id ) . '|' . strtolower( (string) $email ) ) . '_' . $this->rsvp_cache_version( $event_id );
		$found = false;
		$cached = wp_cache_get( $cache_key, 'rsvpe', false, $found );
		if ( $found ) {
			return $cached;
		}
		$row = null;
		// Match the submitted email first. A logged-in account may be submitting
		// for a guest whose email differs from the account email.
		if ( $email ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- RSVP records use this plugin's indexed custom table; the result is cached below.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE event_id = %d AND email = %s ORDER BY id DESC LIMIT 1', $table, $event_id, $email ) );
		}
		if ( ! $row && $user_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- RSVP records use this plugin's indexed custom table; the result is cached below.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE event_id = %d AND user_id = %d ORDER BY id DESC LIMIT 1', $table, $event_id, $user_id ) );
		}
		wp_cache_set( $cache_key, $row, 'rsvpe', 5 * MINUTE_IN_SECONDS );
		return $row;
	}

	private function guest_count( $event_id, $statuses ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE_SUFFIX;
		$statuses = array_values( array_unique( array_map( 'sanitize_key', (array) $statuses ) ) );
		if ( ! $statuses ) {
			return 0;
		}
		$statuses = array_slice( $statuses, 0, 2 );
		if ( 1 === count( $statuses ) ) {
			$statuses[] = $statuses[0];
		}
		$cache_key = 'count_' . absint( $event_id ) . '_' . md5( implode( '|', $statuses ) ) . '_' . $this->rsvp_cache_version( $event_id );
		$found = false;
		$cached = wp_cache_get( $cache_key, 'rsvpe', false, $found );
		if ( $found ) {
			return (int) $cached;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Required aggregate over this plugin's indexed custom table; the result is cached below.
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(guests),0) FROM %i WHERE event_id = %d AND status IN (%s, %s)', $table, $event_id, $statuses[0], $statuses[1] ) );
		wp_cache_set( $cache_key, $count, 'rsvpe', 5 * MINUTE_IN_SECONDS );
		return $count;
	}

	/**
	 * Get the current cache version for one event's RSVP data.
	 *
	 * @param int $event_id Event post ID.
	 * @return int
	 */
	private function rsvp_cache_version( $event_id ) {
		$version = wp_cache_get( 'version_' . absint( $event_id ), 'rsvpe' );
		return false === $version ? 1 : (int) $version;
	}

	/**
	 * Invalidate every cached RSVP read for an event after a write.
	 *
	 * @param int $event_id Event post ID.
	 * @return void
	 */
	private function invalidate_rsvp_cache( $event_id ) {
		$event_id = absint( $event_id );
		$key = 'version_' . $event_id;
		wp_cache_set( $key, $this->rsvp_cache_version( $event_id ) + 1, 'rsvpe', DAY_IN_SECONDS );
	}

	private function send_confirmation( $event_id, $email, $name, $guests, $status ) {
		$start = get_post_meta( $event_id, '_rsvpe_start', true );
		$settings = wp_parse_args( get_option( 'rsvpe_settings', array() ), self::default_settings() );
		$title = get_the_title( $event_id );
		$calendar = $this->google_calendar_url( $event_id );
		$subject_template = get_post_meta( $event_id, '_rsvpe_email_subject', true );
		$message_template = get_post_meta( $event_id, '_rsvpe_email_message', true );
		if ( '' === $subject_template ) {
			$subject_template = $settings['email_subject'];
		}
		if ( '' === $message_template ) {
			$message_template = $settings['email_message'];
		}
		$replacements = array(
			'{name}'        => $name,
			'{event_title}' => $title,
			'{guest_count}' => (string) absint( $guests ),
			'{status}'      => ucfirst( str_replace( '_', ' ', sanitize_key( $status ) ) ),
			'{event_date}'  => $start ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $start . ' UTC' ) ) . ' ' . $this->event_timezone_label( strtotime( $start . ' UTC' ) ) : '',
			'{venue}'       => get_post_meta( $event_id, '_rsvpe_venue', true ),
			'{event_url}'   => get_permalink( $event_id ),
			'{calendar_url}'=> $calendar,
		);
		foreach ( $replacements as $key => $replacement ) {
			$replacements[ $key ] = wp_specialchars_decode( (string) $replacement );
		}
		$subject = strtr( $this->sanitize_email_subject( $subject_template ), $replacements );
		$message = strtr( $this->sanitize_email_message( $message_template ), $replacements );
		return wp_mail( $email, $subject, $message );
	}

	public function download_ics() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only event identifier for a calendar download.
		$id = absint( $_GET['event'] ?? 0 );
		$start = get_post_meta( $id, '_rsvpe_start', true );
		if ( ! $id || ! $start || 'publish' !== get_post_status( $id ) ) {
			wp_die( esc_html__( 'Event not found.', 'rsvp-events' ), '', array( 'response' => 404 ) );
		}
		$end = get_post_meta( $id, '_rsvpe_end', true );
		if ( ! $end ) { $end = gmdate( 'Y-m-d H:i:s', strtotime( $start . ' UTC' ) + HOUR_IN_SECONDS ); }
		$escape = function( $value ) { return str_replace( array( "\\", ";", ",", "\n" ), array( "\\\\", "\\;", "\\,", "\\n" ), $value ); };
		// This is RFC 5545 text/calendar output, not HTML; the event fields use iCalendar escaping below.
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="event-' . $id . '.ics"' );
		echo "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//RSVP Events//EN\r\nBEGIN:VEVENT\r\n";
		echo 'UID:' . esc_html( $id . '@' . wp_parse_url( home_url(), PHP_URL_HOST ) ) . "\r\n";
		echo 'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ) . "\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text iCalendar date value.
		echo 'DTSTART:' . gmdate( 'Ymd\THis\Z', strtotime( $start . ' UTC' ) ) . "\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text iCalendar date value.
		echo 'DTEND:' . gmdate( 'Ymd\THis\Z', strtotime( $end . ' UTC' ) ) . "\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text iCalendar date value.
		echo 'SUMMARY:' . $escape( get_the_title( $id ) ) . "\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Event title is escaped for RFC 5545 text/calendar.
		echo 'DESCRIPTION:' . $escape( wp_strip_all_tags( get_permalink( $id ) ) ) . "\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- URL is escaped for RFC 5545 text/calendar.
		echo 'LOCATION:' . $escape( get_post_meta( $id, '_rsvpe_venue', true ) ) . "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Venue is escaped for RFC 5545 text/calendar.
		exit;
	}

	public function rsvps_page() {
		if ( ! current_user_can( 'edit_posts' ) ) { return; }
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE_SUFFIX;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only RSVP event filters.
		$event_id = absint( $_GET['event'] ?? 0 );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only RSVP event filters.
		$event_search = isset( $_GET['event_search'] ) ? sanitize_text_field( wp_unslash( $_GET['event_search'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only RSVP event filters.
		$event_period = isset( $_GET['event_period'] ) ? sanitize_key( wp_unslash( $_GET['event_period'] ) ) : 'all';
		if ( ! in_array( $event_period, array( 'all', 'upcoming', 'past' ), true ) ) { $event_period = 'all'; }
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only RSVP event pagination.
		$event_page = max( 1, absint( $_GET['event_page'] ?? 1 ) );
		$events = $this->get_event_posts( array( 'publish', 'future', 'draft' ) );
		$event_map = array();
		$filtered_events = array();
		$now = current_time( 'mysql', true );
		foreach ( $events as $event ) {
			$event_map[ (int) $event->ID ] = $event;
			$start = get_post_meta( $event->ID, '_rsvpe_start', true );
			$title = get_the_title( $event->ID );
			if ( $event_search && false === stripos( $title, $event_search ) ) { continue; }
			if ( 'upcoming' === $event_period && ( ! $start || $start < $now ) ) { continue; }
			if ( 'past' === $event_period && ( ! $start || $start >= $now ) ) { continue; }
			$filtered_events[] = $event;
		}
		usort( $filtered_events, function( $left, $right ) use ( $now ) {
			$left_start = get_post_meta( $left->ID, '_rsvpe_start', true );
			$right_start = get_post_meta( $right->ID, '_rsvpe_start', true );
			$left_upcoming = $left_start && $left_start >= $now;
			$right_upcoming = $right_start && $right_start >= $now;
			if ( $left_upcoming !== $right_upcoming ) { return $left_upcoming ? -1 : 1; }
			return $left_upcoming ? strcmp( $left_start, $right_start ) : strcmp( $right_start, $left_start );
		} );
		if ( ! isset( $event_map[ $event_id ] ) ) { $event_id = 0; }
		$per_page = 20;
		$total_events = count( $filtered_events );
		$total_pages = max( 1, (int) ceil( $total_events / $per_page ) );
		$event_page = min( $event_page, $total_pages );
		$page_events = array_slice( $filtered_events, ( $event_page - 1 ) * $per_page, $per_page );
		$rows = array();
		if ( $event_id ) {
			$cache_key = 'list_' . absint( $event_id ) . '_' . $this->rsvp_cache_version( $event_id );
			$found = false;
			$rows = wp_cache_get( $cache_key, 'rsvpe', false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- This custom-table admin listing is cached below.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE event_id = %d ORDER BY created_at DESC', $table, $event_id ) );
				wp_cache_set( $cache_key, $rows, 'rsvpe', 5 * MINUTE_IN_SECONDS );
			}
		}
		?>
		<div class="wrap"><h1><?php esc_html_e( 'Event RSVPs', 'rsvp-events' ); ?></h1>
		<?php if ( ! $event_id ) : ?>
		<form method="get" class="rsvpe-event-filters"><input type="hidden" name="page" value="rsvpe-rsvps">
			<label for="rsvpe-event-search"><?php esc_html_e( 'Search events', 'rsvp-events' ); ?></label>
			<input type="search" id="rsvpe-event-search" name="event_search" value="<?php echo esc_attr( $event_search ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'Search by event title', 'rsvp-events' ); ?>">
			<label for="rsvpe-event-period"><?php esc_html_e( 'Date', 'rsvp-events' ); ?></label>
			<select id="rsvpe-event-period" name="event_period"><option value="all" <?php selected( $event_period, 'all' ); ?>><?php esc_html_e( 'All events', 'rsvp-events' ); ?></option><option value="upcoming" <?php selected( $event_period, 'upcoming' ); ?>><?php esc_html_e( 'Upcoming', 'rsvp-events' ); ?></option><option value="past" <?php selected( $event_period, 'past' ); ?>><?php esc_html_e( 'Past', 'rsvp-events' ); ?></option></select>
			<button type="submit" class="button"><?php esc_html_e( 'Filter events', 'rsvp-events' ); ?></button>
			<?php if ( $event_search || 'all' !== $event_period ) : ?><a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'rsvpe-rsvps', 'event' => $event_id ?: false ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Clear filters', 'rsvp-events' ); ?></a><?php endif; ?>
		</form>
		<h2><?php esc_html_e( 'Events', 'rsvp-events' ); ?></h2>
		<?php if ( ! $page_events ) : ?><p><?php esc_html_e( 'No events match these filters.', 'rsvp-events' ); ?></p><?php else : ?>
		<p><?php
		/* translators: %s: Number of matching events. */
		printf( esc_html( _n( '%s event found.', '%s events found.', $total_events, 'rsvp-events' ) ), esc_html( number_format_i18n( $total_events ) ) );
		?></p>
		<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Event', 'rsvp-events' ); ?></th><th><?php esc_html_e( 'Date', 'rsvp-events' ); ?></th><th><?php esc_html_e( 'Status', 'rsvp-events' ); ?></th><th><?php esc_html_e( 'Manage', 'rsvp-events' ); ?></th></tr></thead><tbody>
		<?php foreach ( $page_events as $event ) : $start = get_post_meta( $event->ID, '_rsvpe_start', true ); $view_url = add_query_arg( array( 'page' => 'rsvpe-rsvps', 'event' => $event->ID, 'event_search' => $event_search, 'event_period' => $event_period, 'event_page' => $event_page ), admin_url( 'admin.php' ) ); $event_url = 'publish' === $event->post_status ? get_permalink( $event->ID ) : get_preview_post_link( $event->ID ); $status_object = get_post_status_object( $event->post_status ); ?>
		<tr><td><strong><a href="<?php echo esc_url( $event_url ); ?>"><?php echo esc_html( get_the_title( $event->ID ) ); ?></a></strong><?php if ( current_user_can( 'edit_post', $event->ID ) ) : ?><div class="row-actions"><span class="edit"><a href="<?php echo esc_url( get_edit_post_link( $event->ID ) ); ?>"><?php esc_html_e( 'Edit', 'rsvp-events' ); ?></a></span></div><?php endif; ?></td><td><?php echo $start ? esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $start . ' UTC' ) ) . ' ' . $this->event_timezone_label( strtotime( $start . ' UTC' ) ) ) : esc_html__( 'Date not set', 'rsvp-events' ); ?></td><td><?php echo esc_html( $status_object ? $status_object->label : $event->post_status ); ?></td><td><a class="button button-primary" href="<?php echo esc_url( $view_url ); ?>"><?php esc_html_e( 'View RSVPs', 'rsvp-events' ); ?></a></td></tr>
		<?php endforeach; ?></tbody></table>
		<?php if ( $total_pages > 1 ) : $pagination_args = array( 'page' => 'rsvpe-rsvps', 'event_search' => $event_search, 'event_period' => $event_period ); if ( $event_id ) { $pagination_args['event'] = $event_id; } ?>
		<div class="tablenav"><div class="tablenav-pages"><span class="displaying-num"><?php
		/* translators: 1: Current page number. 2: Total number of pages. */
		printf( esc_html__( 'Page %1$s of %2$s', 'rsvp-events' ), esc_html( number_format_i18n( $event_page ) ), esc_html( number_format_i18n( $total_pages ) ) );
		?></span>
		<?php if ( $event_page > 1 ) : ?><a class="button" href="<?php echo esc_url( add_query_arg( array_merge( $pagination_args, array( 'event_page' => $event_page - 1 ) ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Previous', 'rsvp-events' ); ?></a><?php endif; ?>
		<?php if ( $event_page < $total_pages ) : ?><a class="button" href="<?php echo esc_url( add_query_arg( array_merge( $pagination_args, array( 'event_page' => $event_page + 1 ) ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Next', 'rsvp-events' ); ?></a><?php endif; ?></div></div>
		<?php endif; endif; ?>
		<?php endif; ?>
		<?php if ( $event_id && isset( $event_map[ $event_id ] ) ) : ?><p><a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'rsvpe-rsvps', 'event_search' => $event_search, 'event_period' => $event_period, 'event_page' => $event_page ), admin_url( 'admin.php' ) ) ); ?>">&larr; <?php esc_html_e( 'Back to events', 'rsvp-events' ); ?></a> <a href="<?php echo esc_url( 'publish' === $event_map[ $event_id ]->post_status ? get_permalink( $event_id ) : get_preview_post_link( $event_id ) ); ?>"><?php esc_html_e( 'View event', 'rsvp-events' ); ?></a> <?php if ( current_user_can( 'edit_post', $event_id ) ) : ?><a href="<?php echo esc_url( get_edit_post_link( $event_id ) ); ?>"><?php esc_html_e( 'Edit event', 'rsvp-events' ); ?></a><?php endif; ?></p><h2 id="rsvpe-rsvp-records"><?php
		/* translators: %s: Title of the event whose RSVP records are displayed. */
		printf( esc_html__( 'RSVPs for %s', 'rsvp-events' ), esc_html( get_the_title( $event_id ) ) );
		?></h2><?php if ( ! $rows ) : ?><p><?php esc_html_e( 'No RSVPs for this event yet.', 'rsvp-events' ); ?></p><?php else : ?>
		<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Name', 'rsvp-events' ); ?></th><th>Email</th><th><?php esc_html_e( 'Telephone', 'rsvp-events' ); ?></th><th><?php esc_html_e( 'Guests', 'rsvp-events' ); ?></th><th><?php esc_html_e( 'Status', 'rsvp-events' ); ?></th><th><?php esc_html_e( 'Payment', 'rsvp-events' ); ?></th><th><?php esc_html_e( 'Update', 'rsvp-events' ); ?></th></tr></thead><tbody>
		<?php foreach ( $rows as $row ) : ?><tr><td><?php echo esc_html( $row->name ); ?></td><td><?php echo esc_html( $row->email ); ?></td><td><?php echo esc_html( $row->phone ); ?></td><td><?php echo esc_html( $row->guests ); ?></td><td><?php echo esc_html( ucfirst( $row->status ) ); ?></td><td><?php echo esc_html( ucfirst( str_replace( '_', ' ', $row->payment_status ) ) ); ?></td><td><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="rsvpe_status"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>"><input type="hidden" name="rsvp_id" value="<?php echo esc_attr( $row->id ); ?>"><input type="hidden" name="event_search" value="<?php echo esc_attr( $event_search ); ?>"><input type="hidden" name="event_period" value="<?php echo esc_attr( $event_period ); ?>"><input type="hidden" name="event_page" value="<?php echo esc_attr( $event_page ); ?>"><?php wp_nonce_field( 'rsvpe_status_' . $row->id ); ?><select name="status"><option value="pending" <?php selected( $row->status, 'pending' ); ?>><?php esc_html_e( 'Pending', 'rsvp-events' ); ?></option><option value="confirmed" <?php selected( $row->status, 'confirmed' ); ?>><?php esc_html_e( 'Confirmed', 'rsvp-events' ); ?></option><option value="declined" <?php selected( $row->status, 'declined' ); ?>><?php esc_html_e( 'Declined', 'rsvp-events' ); ?></option><option value="cancelled" <?php selected( $row->status, 'cancelled' ); ?>><?php esc_html_e( 'Cancelled', 'rsvp-events' ); ?></option></select> <select name="payment"><option value="unpaid" <?php selected( $row->payment_status, 'unpaid' ); ?>><?php esc_html_e( 'Unpaid', 'rsvp-events' ); ?></option><option value="paid" <?php selected( $row->payment_status, 'paid' ); ?>><?php esc_html_e( 'Paid', 'rsvp-events' ); ?></option><option value="not_required" <?php selected( $row->payment_status, 'not_required' ); ?>><?php esc_html_e( 'N/A', 'rsvp-events' ); ?></option></select> <button class="button"><?php esc_html_e( 'Save', 'rsvp-events' ); ?></button></form></td></tr><?php endforeach; ?>
		</tbody></table><?php endif; endif; ?></div><?php
	}

	public function update_status() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- RSVP ID is needed to select the nonce action verified immediately below.
		$id = absint( $_POST['rsvp_id'] ?? 0 );
		check_admin_referer( 'rsvpe_status_' . $id );
		$event_id = absint( $_POST['event_id'] ?? 0 );
		if ( ! current_user_can( 'edit_post', $event_id ) ) { wp_die( esc_html__( 'You are not allowed to update this RSVP.', 'rsvp-events' ) ); }
		$status_input = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		$payment_input = isset( $_POST['payment'] ) ? sanitize_key( wp_unslash( $_POST['payment'] ) ) : '';
		$status = in_array( $status_input, array( 'pending', 'confirmed', 'declined', 'cancelled' ), true ) ? $status_input : 'pending';
		$payment = in_array( $payment_input, array( 'unpaid', 'paid', 'not_required' ), true ) ? $payment_input : 'unpaid';
		$event_search = isset( $_POST['event_search'] ) ? sanitize_text_field( wp_unslash( $_POST['event_search'] ) ) : '';
		$event_period = isset( $_POST['event_period'] ) ? sanitize_key( wp_unslash( $_POST['event_period'] ) ) : 'all';
		if ( ! in_array( $event_period, array( 'all', 'upcoming', 'past' ), true ) ) { $event_period = 'all'; }
		$event_page = max( 1, absint( $_POST['event_page'] ?? 1 ) );
		global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes use the plugin's custom table; related read caches are invalidated below.
		$write_result = $wpdb->update( $wpdb->prefix . self::TABLE_SUFFIX, array( 'status' => $status, 'payment_status' => $payment, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $id, 'event_id' => $event_id ) );
		if ( false === $write_result ) { self::log_database_error( 'Updating RSVP status', $event_id ); }
		$this->invalidate_rsvp_cache( $event_id );
		wp_safe_redirect( add_query_arg( array( 'page' => 'rsvpe-rsvps', 'event' => $event_id, 'event_search' => $event_search, 'event_period' => $event_period, 'event_page' => $event_page ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public function delete_event_rsvps( $post_id ) {
		if ( 'post' !== get_post_type( $post_id ) ) { return; }
		self::unregister_event_post( $post_id );
		if ( ! get_post_meta( $post_id, '_rsvpe_start', true ) ) { return; }
		global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This deletes plugin-owned custom table records; related read caches are invalidated below.
		$delete_result = $wpdb->delete( $wpdb->prefix . self::TABLE_SUFFIX, array( 'event_id' => $post_id ) );
		if ( false === $delete_result ) { self::log_database_error( 'Deleting event RSVPs', $post_id ); }
		$this->invalidate_rsvp_cache( $post_id );
	}
}
