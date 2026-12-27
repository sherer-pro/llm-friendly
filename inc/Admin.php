<?php

namespace LLMFriendly;

if (!defined('ABSPATH')) {
	exit;
}

/**
 * WordPress admin settings UI (Settings API).
 *
 * Notes:
 * - The settings page must contain only ONE settings <form> posting to options.php.
 * - The "Regenerate llms.txt" action is rendered as a separate form (admin-post.php)
 *   outside of the main settings form to avoid invalid nested forms.
 */
final class Admin {
	/**
	 * @var Options
	 */
	private $options;

	/**
	 * @var Llms
	 */
	private $llms;
	private $diagnostics;

	/**
	 * Admin constructor.
	 *
	 * @param Options $options Options service.
	 * @param Llms    $llms    llms.txt service.
	 */
	public function __construct($options, $llms, $diagnostics = null) {
		$this->options = $options;
		$this->llms    = $llms;
		$this->diagnostics = $diagnostics;

		if (is_admin()) {
			add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));
			add_action('admin_menu', array($this, 'admin_menu'));
			add_action('admin_init', array($this, 'admin_init'));
			add_action( 'load-options.php', array( $this, 'save_settings_form' ) );
			add_action( 'wp_ajax_llmf_regenerate_llms', array( $this, 'ajax_regenerate_llms' ) );
			add_action('add_meta_boxes', array($this, 'maybe_add_md_override_metabox'), 10, 2);
			add_action('save_post', array($this, 'save_md_override_metabox'), 10, 2);
			add_action('admin_post_llmf_regenerate_llms', array($this, 'handle_regenerate_llms'));
			add_action('wp_ajax_llmf_search_posts', array($this, 'ajax_search_posts'));
			add_action('wp_ajax_llmf_preview_llms', array($this, 'ajax_preview_llms'));
			add_action('wp_ajax_llmf_save_settings', array($this, 'ajax_save_settings'));
			add_action( 'wp_ajax_llmf_compare_modes', array( $this, 'ajax_compare_modes' ) );
			add_action( 'wp_ajax_llmf_search_pins', array( $this, 'ajax_search_pins' ) );
			add_action( 'wp_ajax_llmf_diagnostics', array( $this, 'ajax_diagnostics' ) );
			add_action( 'wp_ajax_llmf_coverage', array( $this, 'ajax_coverage' ) );
		}
	}

	/**
	 * Register settings page.
	 *
	 * @return void
	 */
	public function admin_menu() {
		add_options_page(
			'LLM Friendly',
			'LLM Friendly',
			'manage_options',
			'llm-friendly',
			array($this, 'render_page')
		);
	}

	/**
	 * Register settings sections and fields.
	 *
	 * @return void
	 */
	public function admin_init() {
		register_setting(
			'llmf',
			Options::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_options' ),
				'default'           => $this->options->defaults(),
				'show_in_rest'      => false,
			)
		);

		add_settings_section(
			'llmf_general',
			__('General', 'llm-friendly'),
			'__return_null',
			'llm-friendly'
		);

		add_settings_field(
			'enabled_markdown',
			__('Enable Markdown exports', 'llm-friendly'),
			array($this, 'field_enabled_markdown'),
			'llm-friendly',
			'llmf_general',
			array( 'label_for' => $this->option_field_id( 'enabled_markdown' ) )
		);

		add_settings_field(
			'enabled_content_negotiation',
			__( 'Enable Markdown content negotiation', 'llm-friendly' ),
			array( $this, 'field_enabled_content_negotiation' ),
			'llm-friendly',
			'llmf_general',
			array( 'label_for' => $this->option_field_id( 'enabled_content_negotiation' ) )
		);

		add_settings_field(
			'md_send_noindex',
			__('Send "noindex" header for Markdown exports', 'llm-friendly'),
			array($this, 'field_md_noindex'),
			'llm-friendly',
			'llmf_general',
			array( 'label_for' => $this->option_field_id( 'md_send_noindex' ) )
		);

		add_settings_field(
			'base_path',
			__('Base path for Markdown exports', 'llm-friendly'),
			array($this, 'field_base_path'),
			'llm-friendly',
			'llmf_general',
			array( 'label_for' => $this->option_field_id( 'base_path' ) )
		);

		add_settings_field(
			'post_types',
			__('Post types to include', 'llm-friendly'),
			array($this, 'field_post_types'),
			'llm-friendly',
			'llmf_general'
		);

		add_settings_section(
			'llmf_exclusions',
			__( 'Exclusions', 'llm-friendly' ),
			'__return_null',
			'llm-friendly'
		);

		add_settings_field(
			'excluded_posts',
			__( 'Excluded items', 'llm-friendly' ),
			array( $this, 'field_excluded_posts' ),
			'llm-friendly',
			'llmf_exclusions'
		);

		add_settings_section(
			'llmf_llms',
			__('llms.txt', 'llm-friendly'),
			'__return_null',
			'llm-friendly'
		);

		add_settings_field(
			'enabled_llms_txt',
			__('Enable llms.txt', 'llm-friendly'),
			array($this, 'field_enabled_llms_txt'),
			'llm-friendly',
			'llmf_llms',
			array( 'label_for' => $this->option_field_id( 'enabled_llms_txt' ) )
		);

		add_settings_field(
			'llms_send_noindex',
			__('Send "noindex" header for llms.txt', 'llm-friendly'),
			array($this, 'field_llms_noindex'),
			'llm-friendly',
			'llmf_llms',
			array( 'label_for' => $this->option_field_id( 'llms_send_noindex' ) )
		);

		add_settings_field(
			'llms_regen_mode',
			__('Regeneration mode', 'llm-friendly'),
			array($this, 'field_llms_regen_mode'),
			'llm-friendly',
			'llmf_llms',
			array( 'label_for' => $this->option_field_id( 'llms_regen_mode' ) )
		);

		add_settings_field(
			'llms_recent_limit',
			__('Items per post type', 'llm-friendly'),
			array($this, 'field_llms_recent_limit'),
			'llm-friendly',
			'llmf_llms',
			array( 'label_for' => $this->option_field_id( 'llms_recent_limit' ) )
		);

		add_settings_field(
			'llms_show_excerpt',
			__( 'Show excerpt', 'llm-friendly' ),
			array( $this, 'field_llms_show_excerpt' ),
			'llm-friendly',
			'llmf_llms',
			array( 'label_for' => $this->option_field_id( 'llms_show_excerpt' ) )
		);

		add_settings_field(
			'llms_show_language',
			__( 'Show language labels', 'llm-friendly' ),
			array( $this, 'field_llms_show_language' ),
			'llm-friendly',
			'llmf_llms',
			array( 'label_for' => $this->option_field_id( 'llms_show_language' ) )
		);

		add_settings_field(
			'sitemap_url',
			__('Sitemap URL', 'llm-friendly'),
			array($this, 'field_sitemap_url'),
			'llm-friendly',
			'llmf_llms',
			array( 'label_for' => $this->option_field_id( 'sitemap_url' ) )
		);

		add_settings_field(
			'llms_custom_markdown',
			__('Custom markdown block', 'llm-friendly'),
			array($this, 'field_llms_custom_markdown'),
			'llm-friendly',
			'llmf_llms',
			array( 'label_for' => $this->option_field_id( 'llms_custom_markdown' ) )
		);

		add_settings_field(
			'llms_essential_links',
			__( 'Essential links', 'llm-friendly' ),
			array( $this, 'field_llms_essential_links' ),
			'llm-friendly',
			'llmf_llms',
			array( 'label_for' => $this->option_field_id( 'llms_essential_links' ) )
		);

		add_settings_section(
			'llmf_overrides',
			__('Site meta overrides', 'llm-friendly'),
			'__return_null',
			'llm-friendly'
		);

		add_settings_field(
			'site_title_override',
			__('Site title override', 'llm-friendly'),
			array($this, 'field_site_title_override'),
			'llm-friendly',
			'llmf_overrides',
			array( 'label_for' => $this->option_field_id( 'site_title_override' ) )
		);

		add_settings_field(
			'site_description_override',
			__('Site description override', 'llm-friendly'),
			array($this, 'field_site_description_override'),
			'llm-friendly',
			'llmf_overrides',
			array( 'label_for' => $this->option_field_id( 'site_description_override' ) )
		);

		add_settings_field(
			'site_author_override',
			__( 'Author override', 'llm-friendly' ),
			array( $this, 'field_site_author_override' ),
			'llm-friendly',
			'llmf_overrides',
			array( 'label_for' => $this->option_field_id( 'site_author_override' ) )
		);

		add_settings_section(
			'llmf_crawlers',
			__( 'AI crawler diagnostics', 'llm-friendly' ),
			'__return_null',
			'llm-friendly'
		);

		add_settings_field(
			'crawler_diagnostics',
			__( 'Crawler recommendations', 'llm-friendly' ),
			array( $this, 'field_crawler_diagnostics' ),
			'llm-friendly',
			'llmf_crawlers'
		);
	}

	/**
	 * Sanitize callback for Settings API.
	 *
	 * @param array<string,mixed> $input Raw input.
	 * @return array<string,mixed>
	 */
	public function sanitize_options($input) {
		// Versioned submissions must go through the conditional writer. An
		// ordinary Settings API callback has no write-time revision check.
		if ( is_array( $input ) && ( isset( $input['_llmf_revision'] ) || ( $input['_llmf_complete'] ?? null ) === '2' ) ) {
			add_settings_error( Options::OPTION_KEY, 'llmf_incomplete', Settings::incomplete()['message'] );
			return get_option( Options::OPTION_KEY, $this->options->defaults() );
		}
		if ( is_array( $input ) && ! empty( $input['_llmf_complete'] ) ) {
			$input = $this->complete_form( $input );
			if ( $input === null ) {
				add_settings_error( Options::OPTION_KEY, 'llmf_empty_types', __( 'Select at least one post type to export.', 'llm-friendly' ) );
				return get_option( Options::OPTION_KEY, $this->options->defaults() );
			}
		}
		return $this->options->sanitize($input);
	}

	/** Full forms explicitly clear unchecked fields; partial updates retain absent values. */
	private function complete_form( array $input ): ?array {
		$input['post_types'] = $this->options->sanitize_post_types( $input['post_types'] ?? array(), false );
		if ( ! $input['post_types'] ) {
			return null;
		}
		foreach ( array( 'enabled_markdown', 'enabled_llms_txt', 'enabled_content_negotiation', 'llms_send_noindex', 'md_send_noindex', 'llms_show_excerpt', 'llms_show_language' ) as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				$input[ $key ] = 0;
			}
		}
		$input['excluded_posts'] = $input['excluded_posts'] ?? array();
		return $input;
	}

	private function ajax_complete_form( array $input ): array {
		if ( ( $input['_llmf_complete'] ?? null ) === '2' && ! Settings::full_form_present( $input ) ) {
			wp_send_json_error( Settings::incomplete(), 400 );
		}
		$form = $this->complete_form( $input );
		if ( $form === null ) {
			wp_send_json_error( Settings::error( 'invalid', 'post_types', __( 'Select at least one post type to export.', 'llm-friendly' ) ), 400 );
		}
		return $form;
	}

	/** Place the revision before the first user field and the integrity marker after the last. */
	private function settings_form_start(): void {
		$state = ( new Settings( $this->options ) )->state();
		echo '<input type="hidden" name="llmf_options[_llmf_complete]" value="2" />';
		echo '<input type="hidden" id="llmf-settings-revision" name="llmf_options[_llmf_revision]" value="' . esc_attr( $state['revision'] ) . '" />';
		echo '<input type="hidden" id="llmf-settings-initial" data-routes-pending="' . ( $state['routesPending'] ? '1' : '0' ) . '" data-cache-status="' . esc_attr( $state['cacheStatus'] ) . '" value="' . esc_attr( wp_json_encode( $state['options'], JSON_HEX_AMP | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT ) ) . '" />';
	}

	private function settings_form_end(): void {
		echo '<input type="hidden" name="llmf_options[_llmf_end]" value="2" />';
	}

	private function save_full_settings( array $input ): array {
		if ( ! Settings::full_form_present( $input ) || Settings::exceeds_input_limit( $_POST, (int) ini_get( 'max_input_vars' ) ) ) {
			return Settings::incomplete();
		}
		$revision = $input['_llmf_revision'];
		unset( $input['_llmf_complete'], $input['_llmf_revision'], $input['_llmf_end'] );
		$complete = $this->complete_form( $input );
		if ( ! $complete || $complete['post_types'] !== $input['post_types'] ) {
			return Settings::error( 'invalid', 'post_types', __( 'Select at least one post type to export.', 'llm-friendly' ) );
		}
		return ( new Settings( $this->options ) )->save( $complete, $revision, bin2hex( random_bytes( 16 ) ), true );
	}

	/** load-options.php runs before WordPress's non-conditional update_option(). */
	public function save_settings_form(): void {
		if ( ( $_POST['option_page'] ?? '' ) !== 'llmf' || ( $_POST['action'] ?? '' ) !== 'update' ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( apply_filters( 'option_page_capability_llmf', 'manage_options' ) ) ) {
			wp_die( esc_html__( 'Access denied.', 'llm-friendly' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'llmf-options' );
		$input = is_array( $_POST[ Options::OPTION_KEY ] ?? null ) ? wp_unslash( $_POST[ Options::OPTION_KEY ] ) : array();
		$result = $this->save_full_settings( $input );
		if ( ! isset( $result['code'] ) ) {
			$receipt = bin2hex( random_bytes( 12 ) );
			set_transient( 'llmf_saved_' . get_current_user_id() . '_' . $receipt, $result['revision'], 2 * MINUTE_IN_SECONDS );
			$back = admin_url( 'options-general.php?page=llm-friendly' );
			wp_safe_redirect( add_query_arg( array( 'llmf_saved' => $receipt ), $back ), 303 );
			exit;
		}
		$this->render_failed_settings( $input, $result );
		exit;
	}

	/** Keep rejected text in this response only, never in a transient, URL or log. */
	private function render_failed_settings( array $input, array $error ): void {
		global $title, $parent_file;
		$title = 'LLM Friendly';
		$parent_file = 'options-general.php';
		status_header( $error['status'] );
		wp_enqueue_style( 'llmf-admin', trailingslashit( LLMF_URL ) . 'assets/llmf-admin.css', array(), LLMF_VERSION );
		require ABSPATH . 'wp-admin/admin-header.php';
		$labels = array(
			'base_path'                 => __( 'Base path for Markdown exports', 'llm-friendly' ),
			'sitemap_url'               => __( 'Sitemap URL', 'llm-friendly' ),
			'llms_custom_markdown'      => __( 'Custom Markdown block', 'llm-friendly' ),
			'llms_essential_links'      => __( 'Essential links', 'llm-friendly' ),
			'site_title_override'       => __( 'Site title override', 'llm-friendly' ),
			'site_description_override' => __( 'Site description override', 'llm-friendly' ),
			'site_author_override'      => __( 'Author override', 'llm-friendly' ),
			'llms_recent_limit'         => __( 'Items per post type', 'llm-friendly' ),
		);
		echo '<div class="notice notice-error" role="alert"><p>' . esc_html( $error['message'] );
		if ( isset( $labels[ $error['field'] ] ) ) {
			echo ' <a href="#' . esc_attr( $this->option_field_id( $error['field'] ) ) . '">' . esc_html( $labels[ $error['field'] ] ) . '</a>';
		}
		echo '</p></div>';

		$draft = array();
		foreach ( array_keys( $labels ) as $key ) {
			if ( is_string( $input[ $key ] ?? null ) ) {
				$draft[ $key ] = $input[ $key ];
			}
		}
		// A conflict must never give old controls a fresh revision. Restore the
		// live form and offer the rejected text separately for manual comparison.
		if ( ! Settings::full_form_present( $input ) || $input['_llmf_revision'] !== Settings::revision() || $error['code'] === 'provider' ) {
			$changes = array_diff_assoc( $draft, array_intersect_key( $this->options->get(), $labels ) );
			if ( $changes ) {
				echo '<details open><summary>' . esc_html__( 'Your submitted text for comparison. The form below shows the saved settings.', 'llm-friendly' ) . '</summary>';
				foreach ( $changes as $key => $value ) {
					echo '<p><label>' . esc_html( $labels[ $key ] ) . '<br /><textarea readonly class="large-text">' . esc_textarea( $value ) . '</textarea></label></p>';
				}
				echo '</details>';
			}
		} else {
			$complete = $this->complete_form( $input );
			$clean = $this->options->candidate( $complete ?? $input )->get();
			$this->options = new Options( $draft + $clean );
		}
		$this->render_page();
		require ABSPATH . 'wp-admin/admin-footer.php';
	}

	/**
	 * Return selected post types after applying canonical option sanitization.
	 *
	 * @return array<int,string> Selected post type keys.
	 */
	private function selected_post_types(): array {
		return $this->options->selected_post_types();
	}

	/**
	 * Return a stable DOM id for an option control.
	 *
	 * @param string $key Option key.
	 * @return string Control id.
	 */
	private function option_field_id( string $key ): string {
		return 'llmf-' . str_replace( '_', '-', sanitize_key( $key ) );
	}

	/**
	 * Return a stable DOM id for an option description.
	 *
	 * @param string $key Option key.
	 * @return string Description id.
	 */
	private function option_description_id( string $key ): string {
		return $this->option_field_id( $key ) . '-description';
	}

	/**
	 * Render a standard field description and expose it for assistive tech.
	 *
	 * @param string $key         Option key.
	 * @param string $description Description text.
	 * @return void
	 */
	private function render_field_description( string $key, string $description ): void {
		echo '<p class="description llmf-field-description" id="' . esc_attr( $this->option_description_id( $key ) ) . '">' . esc_html( $description ) . '</p>';
	}

	/**
	 * Return settings navigation items.
	 *
	 * @return array<string,string>
	 */
	private function settings_nav_items(): array {
		$items = array(
			'llmf-overview' => __( 'Overview', 'llm-friendly' ),
			'llmf-scope'    => __( 'Content', 'llm-friendly' ),
			'llmf-markdown' => 'Markdown',
			'llmf-llms'     => 'llms.txt',
			'llmf-metadata' => __( 'Site metadata', 'llm-friendly' ),
			'llmf-maintenance' => __( 'Checks', 'llm-friendly' ),
		);
		if ( Options::settings_sections() ) {
			$items['llmf-integrations'] = __( 'Integrations', 'llm-friendly' );
		}
		$items['llmf-crawlers'] = __( 'Crawler guide', 'llm-friendly' );
		return $items;
	}

	/**
	 * Return the public llms.txt URL.
	 *
	 * @return string
	 */
	private function llms_url(): string {
		return home_url( '/llms.txt' );
	}

	/**
	 * Return the Markdown endpoint URL pattern.
	 *
	 * @return string
	 */
	private function markdown_url_pattern(): string {
		$opt  = $this->options->get();
		$base = isset( $opt['base_path'] ) ? $this->options->sanitize_base_path( (string) $opt['base_path'] ) : 'llm';

		return home_url( '/' . trim( $base, '/' ) . '/{post_type}/{path}.md' );
	}

	/**
	 * Render a copy button for endpoint helpers.
	 *
	 * @param string $label Button label.
	 * @param string $value Value to copy.
	 * @param string $class Extra CSS classes.
	 * @return void
	 */
	private function render_copy_button( string $label, string $value, string $class = 'button button-secondary' ): void {
		echo '<button type="button" class="' . esc_attr( $class ) . '" data-llmf-copy="' . esc_attr( $value ) . '">' . esc_html( $label ) . '</button>';
	}

	/**
	 * Render the title and page-scoped save feedback.
	 *
	 * @return void
	 */
	private function render_app_header(): void {
		echo '<div class="llmf-app-header"><h1>LLM Friendly</h1>';
		echo '<div class="llmf-save-bar" data-llmf-save-bar hidden>';
		echo '<span data-llmf-state role="status" aria-live="polite"></span>';
		echo '<button type="button" class="button" data-llmf-review hidden>' . esc_html__( 'Review changes', 'llm-friendly' ) . '</button>';
		echo '<button type="button" class="button" data-llmf-undo hidden aria-describedby="llmf-undo-help">' . esc_html__( 'Undo', 'llm-friendly' ) . '</button></div>';
		echo '<span id="llmf-undo-help" class="screen-reader-text">' . esc_html__( 'Undo is available until you leave or reload this page.', 'llm-friendly' ) . '</span>';
		echo '<div class="screen-reader-text" id="llmf-copy-status" role="status" aria-live="polite"></div></div>';
	}

	/**
	 * Render the sticky page navigation.
	 *
	 * @return void
	 */
	private function render_app_nav(): void {
		$icons = array( 'llmf-overview' => 'dashboard', 'llmf-scope' => 'admin-post', 'llmf-markdown' => 'media-code', 'llmf-llms' => 'media-text', 'llmf-metadata' => 'admin-site', 'llmf-maintenance' => 'yes-alt', 'llmf-integrations' => 'admin-plugins', 'llmf-crawlers' => 'book-alt' );
		$items = $this->settings_nav_items();
		$label = __( 'LLM Friendly settings sections', 'llm-friendly' );
		echo '<nav class="llmf-settings-nav" aria-label="' . esc_attr( $label ) . '">';
		echo '<select class="llmf-select-section" aria-label="' . esc_attr( $label ) . '" hidden>';
		foreach ( $items as $id => $name ) {
			echo '<option value="' . esc_attr( $id ) . '">' . esc_html( $name ) . '</option>';
		}
		echo '</select><div class="llmf-links">';
		foreach ( $items as $id => $name ) {
			echo '<a class="llmf-settings-nav__link" href="#' . esc_attr( $id ) . '"><span aria-hidden="true" class="dashicons dashicons-' . esc_attr( $icons[ $id ] ) . '"></span>' . esc_html( $name ) . '</a>';
		}
		echo '</div></nav>';
	}

	/**
	 * Open a panel section.
	 *
	 * @param string $id          Panel id.
	 * @param string $title       Panel title.
	 * @param string $description Optional panel description.
	 * @return void
	 */
	private function render_panel_open( string $id, string $title, string $description = '' ): void {
		$title_id = $id . '-title';

		echo '<section class="llmf-panel" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $title_id ) . '">';
		echo '<div class="llmf-panel__header">';
		echo '<h2 id="' . esc_attr( $title_id ) . '">' . esc_html( $title ) . '</h2>';
		if ( $description !== '' ) {
			echo '<p>' . esc_html( $description ) . '</p>';
		}
		echo '</div>';
		echo '<div class="llmf-panel__body">';
	}

	/**
	 * Close a panel section.
	 *
	 * @return void
	 */
	private function render_panel_close(): void {
		echo '</div>';
		echo '</section>';
	}

	/**
	 * Render one settings field row in the custom panel layout.
	 *
	 * @param string   $title    Field title. Empty for self-labeled controls.
	 * @param callable $callback Field renderer.
	 * @param string   $for      Optional control id.
	 * @return void
	 */
	private function render_setting_field( string $title, callable $callback, string $for = '' ): void {
		$class = $title === '' ? 'llmf-field llmf-field--full' : 'llmf-field';

		echo '<div class="' . esc_attr( $class ) . '">';
		if ( $title !== '' ) {
			echo '<div class="llmf-field__meta">';
			if ( $for !== '' ) {
				echo '<label class="llmf-field__label" for="' . esc_attr( $for ) . '">' . esc_html( $title ) . '</label>';
			} else {
				echo '<div class="llmf-field__label">' . esc_html( $title ) . '</div>';
			}
			echo '</div>';
		}
		echo '<div class="llmf-field__control">';
		call_user_func( $callback );
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Render a status badge.
	 *
	 * @param string $label Badge label.
	 * @param string $tone  Badge tone.
	 * @return void
	 */
	private function render_badge( string $label, string $tone = 'neutral' ): void {
		echo '<span class="llmf-badge llmf-badge--' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Return translated cache status label.
	 *
	 * @param string $status Cache status.
	 * @return string Label.
	 */
	private function cache_status_label( string $status ): string {
		if ( $status === 'cached' ) {
			return __( 'Cached', 'llm-friendly' );
		}
		if ( $status === 'disabled' ) {
			return __( 'Disabled', 'llm-friendly' );
		}
		if ( $status === 'needs_regeneration' ) {
			return __( 'Needs regeneration', 'llm-friendly' );
		}

		return __( 'Not cached', 'llm-friendly' );
	}

	/** Display saved rules separately from the result of a real HTTP request. */
	private function render_overview_panel(): void {
		$opt = $this->options->get();
		$this->render_panel_open( 'llmf-overview', __( 'Overview', 'llm-friendly' ) );
		echo '<div class="llmf-start">';
		echo '<a class="button button-primary" href="#llmf-scope">' . esc_html__( 'Choose content', 'llm-friendly' ) . '</a>';
		echo '<a class="button" href="#llmf-maintenance">' . esc_html__( 'Check availability', 'llm-friendly' ) . '</a></div>';

		foreach ( array( 'markdown' => 'Markdown', 'root' => 'llms.txt' ) as $key => $name ) {
			$markdown = $key === 'markdown';
			$enabled  = ! empty( $opt[ $markdown ? 'enabled_markdown' : 'enabled_llms_txt' ] );
			$address  = $markdown ? $this->markdown_url_pattern() : $this->llms_url();
			$section  = $markdown ? 'llmf-markdown' : 'llmf-llms';
			echo '<div class="llmf-channel" data-channel="' . esc_attr( $key ) . '">';
			echo '<div class="llmf-channel-heading"><h3><a href="#' . esc_attr( $section ) . '">' . esc_html( $name ) . '</a></h3>';
			$this->render_badge( $enabled ? __( 'Enabled', 'llm-friendly' ) : __( 'Disabled', 'llm-friendly' ), $enabled ? 'success' : 'muted' );
			echo '</div><div data-channel-body' . ( $enabled ? '' : ' hidden' ) . '>';
			echo '<div class="llmf-address"><code>' . esc_html( $address ) . '</code>';
			$this->render_copy_button( $markdown ? __( 'Copy pattern', 'llm-friendly' ) : __( 'Copy', 'llm-friendly' ), $address );
			if ( ! $markdown ) {
				echo '<a href="' . esc_url( $address ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open llms.txt', 'llm-friendly' ) . '</a>';
			}
			echo '</div><div class="llmf-channel-meta">';
			if ( ! $markdown ) {
				echo '<span data-cache>' . esc_html( $this->cache_status_label( $this->llms->cache_status_from_options( $opt ) ) ) . '</span>';
				echo '<span data-regen>' . esc_html( $opt['llms_regen_mode'] === 'manual' ? __( 'Manual regeneration mode', 'llm-friendly' ) : __( 'Auto regeneration mode', 'llm-friendly' ) ) . '</span>';
			}
			echo '<span data-index>' . esc_html( $opt[ $markdown ? 'md_send_noindex' : 'llms_send_noindex' ] ? 'noindex' : __( 'Indexable', 'llm-friendly' ) ) . '</span>';
			echo '<span data-http>' . esc_html__( 'HTTP not checked', 'llm-friendly' ) . '</span></div></div></div>';
		}
		echo '<p class="llmf-quick"><a href="#llmf-preview">' . esc_html__( 'Preview llms.txt', 'llm-friendly' ) . '</a>';
		echo '<a href="#llmf-compare">' . esc_html__( 'Compare modes', 'llm-friendly' ) . '</a>';
		echo '<a href="#llmf-coverage">' . esc_html__( 'Content coverage', 'llm-friendly' ) . '</a></p>';
		$this->render_panel_close();
	}

	/**
	 * Render Markdown export settings.
	 *
	 * @return void
	 */
	private function render_markdown_panel(): void {
		$this->render_panel_open(
			'llmf-markdown',
			__( 'Markdown exports', 'llm-friendly' ),
			__( 'Configure per-item .md endpoints and their indexing behavior.', 'llm-friendly' )
		);
		$this->render_setting_field( '', array( $this, 'field_enabled_markdown' ) );
		$this->render_setting_field( '', array( $this, 'field_enabled_content_negotiation' ) );
		$this->render_setting_field( '', array( $this, 'field_md_noindex' ) );
		$this->field_mode( 'content_profile', __( 'Content processing', 'llm-friendly' ), 'enhanced', __( 'Enhanced', 'llm-friendly' ) );
		$this->render_setting_field( __( 'Base path for Markdown exports', 'llm-friendly' ), array( $this, 'field_base_path' ), $this->option_field_id( 'base_path' ) );
		echo '<div class="llmf-inline-preview" id="llmf-markdown-pattern-preview">';
		echo '<span>' . esc_html__( 'Current pattern', 'llm-friendly' ) . '</span>';
		echo '<code data-llmf-markdown-pattern="' . esc_attr( home_url( '/' ) ) . '">' . esc_html( $this->markdown_url_pattern() ) . '</code>';
		$this->render_copy_button( __( 'Copy pattern', 'llm-friendly' ), $this->markdown_url_pattern(), 'button button-secondary llmf-copy-small' );
		echo '</div>';
		$this->render_panel_close();
	}

	/**
	 * Render content scope settings.
	 *
	 * @return void
	 */
	private function render_scope_panel(): void {
		$this->render_panel_open(
			'llmf-scope',
			__( 'Content', 'llm-friendly' ),
			__( 'Choose public content types for Markdown and llms.txt. You can exclude individual items below.', 'llm-friendly' )
		);
		$this->render_setting_field( __( 'Post types to include', 'llm-friendly' ), array( $this, 'field_post_types' ) );
		$this->render_panel_close();
	}

	/**
	 * Render exclusion settings.
	 *
	 * @return void
	 */
	private function render_exclusions_panel(): void {
		$this->render_panel_open(
			'llmf-exclusions',
			__( 'Exclusions', 'llm-friendly' ),
			__( 'Exclude individual items from llms.txt and Markdown exports without changing their WordPress visibility.', 'llm-friendly' )
		);
		$this->field_excluded_posts();
		$this->render_panel_close();
	}

	/**
	 * Render llms.txt settings and preview.
	 *
	 * @return void
	 */
	private function render_llms_panel(): void {
		$this->render_panel_open(
			'llmf-llms',
			__( 'llms.txt', 'llm-friendly' ),
			__( 'Control the public llms.txt index, content density, and generated helper sections.', 'llm-friendly' )
		);
		$this->render_setting_field( '', array( $this, 'field_enabled_llms_txt' ) );
		$this->render_setting_field( '', array( $this, 'field_llms_noindex' ) );
		$this->field_mode( 'llms_index_mode', __( 'Index structure', 'llm-friendly' ), 'structured', __( 'Structured catalog', 'llm-friendly' ) );
		$current = $this->options->get()['llms_index_mode'];
		foreach ( array( 'structured' => __( 'Structured catalog', 'llm-friendly' ), 'legacy' => __( 'Legacy (default)', 'llm-friendly' ) ) as $mode => $label ) {
			echo '<details class="llmf-mode" data-llmf-mode="' . esc_attr( $mode ) . '"' . ( $current === $mode ? ' open' : '' ) . '>';
			echo '<summary>' . esc_html( $label ) . '<small' . ( $current === $mode ? ' hidden' : '' ) . '>' . esc_html__( 'Inactive in this mode. Your choices are retained.', 'llm-friendly' ) . '</small></summary>';
			if ( $mode === 'structured' ) {
				$this->field_catalog_controls();
			} else {
				$this->render_setting_field( __( 'Items per post type', 'llm-friendly' ), array( $this, 'field_llms_recent_limit' ), $this->option_field_id( 'llms_recent_limit' ) );
				$this->render_setting_field( '', array( $this, 'field_llms_show_excerpt' ) );
			}
			echo '</details>';
		}
		$this->render_setting_field( __( 'Regeneration mode', 'llm-friendly' ), array( $this, 'field_llms_regen_mode' ) );
		$this->render_setting_field( '', array( $this, 'field_llms_show_language' ) );
		$this->render_setting_field( __( 'Sitemap URL', 'llm-friendly' ), array( $this, 'field_sitemap_url' ), $this->option_field_id( 'sitemap_url' ) );
		$this->render_setting_field( __( 'Custom Markdown block', 'llm-friendly' ), array( $this, 'field_llms_custom_markdown' ), $this->option_field_id( 'llms_custom_markdown' ) );
		$this->render_setting_field( __( 'Essential links', 'llm-friendly' ), array( $this, 'field_llms_essential_links' ), $this->option_field_id( 'llms_essential_links' ) );
		$this->render_preview_panel();
		$this->render_comparison();
		$this->render_panel_close();
	}

	private function field_mode( string $key, string $label, string $value, string $value_label ): void {
		$opt = $this->options->get();
		$id = $this->option_field_id( $key );
		echo '<div class="llmf-field"><div class="llmf-field__meta"><label class="llmf-field__label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></div><div class="llmf-field__control"><select id="' . esc_attr( $id ) . '" name="' . esc_attr( Options::OPTION_KEY ) . '[' . esc_attr( $key ) . ']">';
		echo '<option value="legacy"' . selected( $opt[ $key ], 'legacy', false ) . '>' . esc_html__( 'Legacy (default)', 'llm-friendly' ) . '</option>';
		echo '<option value="' . esc_attr( $value ) . '"' . selected( $opt[ $key ], $value, false ) . '>' . esc_html( $value_label ) . '</option></select>';
		echo '<p class="description">' . esc_html__( 'Opt in separately. Switching back preserves your new settings and manual content.', 'llm-friendly' ) . '</p></div></div>';
	}

	private function field_catalog_controls(): void {
		$opt = $this->options->get();
		$catalog = new Catalog( $this->options, false );
		echo '<div class="llmf-field llmf-field--full" id="llmf-pins"><div class="llmf-field__control"><h3>' . esc_html__( 'Pinned content', 'llm-friendly' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Choose up to 100 public items and arrange their order. The first 10 appear in the short map; the full list has its own index. Legacy Essential links remain separate.', 'llm-friendly' ) . '</p>';
		echo '<input type="hidden" id="llmf-pinned-ids" name="llmf_options[llms_pinned_ids]" value="' . esc_attr( implode( ',', $opt['llms_pinned_ids'] ) ) . '" />';
		echo '<ol data-llmf-pin-list>';
		foreach ( $opt['llms_pinned_ids'] as $id ) {
			$post = get_post( $id );
			$title = $post instanceof \WP_Post && $catalog->eligible( $post ) ? $this->post_picker_title( $post ) : __( 'Unavailable item', 'llm-friendly' );
			echo '<li data-pin-id="' . esc_attr( $id ) . '" data-title="' . esc_attr( $title ) . '"><span>' . esc_html( $title . ' #' . $id ) . '</span> <button type="button" class="button" data-pin-up aria-label="' . esc_attr__( 'Move up', 'llm-friendly' ) . '">↑</button> <button type="button" class="button" data-pin-down aria-label="' . esc_attr__( 'Move down', 'llm-friendly' ) . '">↓</button> <button type="button" class="button" data-pin-remove>' . esc_html__( 'Remove', 'llm-friendly' ) . '</button></li>';
		}
		echo '</ol><div class="llmf-pin-controls"><label for="llmf-pin-type">' . esc_html__( 'Content type', 'llm-friendly' ) . '</label> <select id="llmf-pin-type">';
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type => $obj ) {
			if ( $this->options->is_exportable_post_type( $type ) ) {
				echo '<option value="' . esc_attr( $type ) . '">' . esc_html( $obj->labels->name ) . '</option>';
			}
		}
		echo '</select> <label for="llmf-pin-query">' . esc_html__( 'Search content', 'llm-friendly' ) . '</label> <input type="search" id="llmf-pin-query" aria-controls="llmf-pin-results" /> <button type="button" class="button" data-llmf-pin-search>' . esc_html__( 'Search', 'llm-friendly' ) . '</button></div><div id="llmf-pin-results" data-llmf-pin-results role="group" hidden></div><p data-llmf-pin-status role="status" aria-live="polite"></p></div></div>';
		$groups = array();
		foreach ( $this->options->exportable_post_types() as $type => $obj ) {
			foreach ( get_object_taxonomies( $type, 'objects' ) as $taxonomy => $tax ) {
				if ( ! empty( $tax->public ) && ! empty( $tax->publicly_queryable ) ) {
					$groups[ $type ]['label'] = $obj->labels->name;
					$groups[ $type ]['taxonomies'][ $taxonomy ] = $tax;
				}
			}
		}
		if ( ! $groups ) {
			return;
		}
		echo '<fieldset class="llmf-catalog-topics"><legend><strong>' . esc_html__( 'Catalog topics', 'llm-friendly' ) . '</strong></legend>';
		foreach ( $groups as $type => $group ) {
			echo '<p><strong>' . esc_html( $group['label'] ) . '</strong><input type="hidden" name="llmf_options[catalog_taxonomies][' . esc_attr( $type ) . '][]" value="" /></p>';
			foreach ( $group['taxonomies'] as $taxonomy => $tax ) {
				echo '<label class="llmf-topic"><input type="checkbox" name="llmf_options[catalog_taxonomies][' . esc_attr( $type ) . '][]" value="' . esc_attr( $taxonomy ) . '"' . checked( in_array( $taxonomy, $catalog->taxonomies( $type ), true ), true, false ) . ' /> ' . esc_html( $tax->labels->name ) . '</label> ';
			}
		}
		echo '<p class="description">' . esc_html__( 'Topics are built in background batches. Detailed indexes update automatically, including when the root index uses manual regeneration.', 'llm-friendly' ) . '</p></fieldset>';
	}

	private function render_comparison(): void {
		$opt = $this->options->get();
		echo '<div class="llmf-check" id="llmf-compare" data-llmf-probe hidden>';
		echo '<h3>' . esc_html__( 'Try other modes', 'llm-friendly' ) . '</h3>';
		echo '<p>' . esc_html__( 'Compare a sample with the saved settings. Choices here do not change your site.', 'llm-friendly' ) . '</p>';
		echo '<div class="llmf-check__actions">';
		$modes = array(
			'llms_index_mode' => array( __( 'Index structure', 'llm-friendly' ), 'structured', __( 'Structured catalog', 'llm-friendly' ) ),
			'content_profile' => array( __( 'Content profile', 'llm-friendly' ), 'enhanced', __( 'Enhanced', 'llm-friendly' ) ),
		);
		foreach ( $modes as $key => $mode ) {
			echo '<label>' . esc_html( $mode[0] ) . ' <select data-llmf-trial="' . esc_attr( $key ) . '">';
			echo '<option value="legacy"' . selected( $opt[ $key ], $mode[1], false ) . '>' . esc_html__( 'Legacy (default)', 'llm-friendly' ) . '</option>';
			echo '<option value="' . esc_attr( $mode[1] ) . '"' . selected( $opt[ $key ], 'legacy', false ) . '>' . esc_html( $mode[2] ) . '</option></select></label>';
		}
		echo '</div>';
		$this->render_item_check( 'compare', __( 'Compare', 'llm-friendly' ) );
		echo '<div data-llmf-comparison hidden>';
		echo '<div class="llmf-check__actions" data-llmf-views>';
		echo '<button type="button" class="button" data-llmf-view="root" aria-pressed="true">llms.txt</button>';
		echo '<button type="button" class="button" data-llmf-view="markdown" aria-pressed="false">Markdown</button></div>';
		echo '<div class="llmf-check__actions" data-llmf-sides hidden>';
		echo '<button type="button" class="button" data-llmf-pick="saved" aria-pressed="true">' . esc_html__( 'Saved settings', 'llm-friendly' ) . '</button>';
		echo '<button type="button" class="button" data-llmf-pick="selected" aria-pressed="false">' . esc_html__( 'Trial settings', 'llm-friendly' ) . '</button></div>';
		foreach ( array( 'root', 'markdown' ) as $view ) {
			echo '<div data-llmf-output="' . esc_attr( $view ) . '" hidden>';
			echo '<p data-llmf-differences></p><div class="llmf-compare-grid">';
			foreach ( array( 'saved' => __( 'Saved settings', 'llm-friendly' ), 'selected' => __( 'Trial settings', 'llm-friendly' ) ) as $name => $label ) {
				$title = 'llmf-' . $view . '-' . $name;
				echo '<div data-llmf-side="' . esc_attr( $name ) . '"><h4 id="' . esc_attr( $title ) . '">' . esc_html( $label ) . '</h4>';
				echo '<p data-llmf-mode></p><div data-llmf-notes></div>';
				echo '<pre class="llmf-preview__content" tabindex="0" aria-labelledby="' . esc_attr( $title ) . '"></pre></div>';
			}
			echo '</div></div>';
		}
		$this->render_check_details( 'compare' );
		echo '</div></div>';
	}

	/** Probe controls have no settings names or native constraints on the settings form. */
	private function render_item_check( string $key, string $label ): void {
		$id = 'llmf-' . $key;
		echo '<div class="llmf-check__actions">';
		echo '<label for="' . esc_attr( $id ) . '-id">' . esc_html__( 'Optional item ID', 'llm-friendly' ) . '</label>';
		echo '<input id="' . esc_attr( $id ) . '-id" type="text" inputmode="numeric" class="small-text" autocomplete="off" aria-describedby="' . esc_attr( $id ) . '-hint ' . esc_attr( $id ) . '-status" />';
		$attribute = $key === 'compare' ? 'data-llmf-compare' : 'data-llmf-diagnostics';
		echo '<button type="button" class="button button-secondary" ' . $attribute . '>' . esc_html( $label ) . '</button></div>';
		echo '<p class="description" id="' . esc_attr( $id ) . '-hint">' . esc_html__( 'Leave blank to use a public example. Enter a positive whole number to choose one item.', 'llm-friendly' ) . '</p>';
		$this->render_check_status( $key );
	}

	private function render_check_status( string $key ): void {
		echo '<p id="llmf-' . esc_attr( $key ) . '-status" class="llmf-check__status" data-llmf-' . esc_attr( $key ) . '-status role="status" aria-live="polite" aria-atomic="true"></p>';
	}

	private function render_preview_panel(): void {
		echo '<div class="llmf-check" id="llmf-preview" data-llmf-probe hidden>';
		echo '<h3 id="llmf-preview-title">' . esc_html__( 'Generated preview', 'llm-friendly' ) . '</h3>';
		echo '<p>' . esc_html__( 'Preview uses saved settings and never updates the cache.', 'llm-friendly' ) . '</p>';
		echo '<div class="llmf-check__actions">';
		echo '<button type="button" class="button button-secondary" data-llmf-preview-load>' . esc_html__( 'Load / refresh preview', 'llm-friendly' ) . '</button>';
		echo '<button type="button" class="button button-secondary" data-llmf-preview-copy disabled="disabled">' . esc_html__( 'Copy content', 'llm-friendly' ) . '</button>';
		echo '<a class="button button-secondary" data-llmf-preview-open href="' . esc_url( $this->llms_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open llms.txt', 'llm-friendly' ) . '</a></div>';
		$this->render_check_status( 'preview' );
		echo '<p class="description" data-llmf-preview-dirty hidden>' . esc_html__( 'This preview may be out of date. Refresh it after the settings are saved.', 'llm-friendly' ) . '</p>';
		echo '<div class="llmf-preview__meta" data-llmf-preview-meta></div>';
		echo '<pre class="llmf-preview__content" tabindex="0" aria-labelledby="llmf-preview-title" data-llmf-preview-content hidden></pre>';
		echo '</div>';
	}

	/**
	 * Render site metadata fields.
	 *
	 * @return void
	 */
	private function render_metadata_panel(): void {
		$this->render_panel_open(
			'llmf-metadata',
			__( 'Site metadata', 'llm-friendly' ),
			__( 'Override the site-level metadata used in generated Markdown and llms.txt output.', 'llm-friendly' )
		);
		$this->render_setting_field( __( 'Site title override', 'llm-friendly' ), array( $this, 'field_site_title_override' ), $this->option_field_id( 'site_title_override' ) );
		$this->render_setting_field( __( 'Site description override', 'llm-friendly' ), array( $this, 'field_site_description_override' ), $this->option_field_id( 'site_description_override' ) );
		$this->render_setting_field( __( 'Author override', 'llm-friendly' ), array( $this, 'field_site_author_override' ), $this->option_field_id( 'site_author_override' ) );
		$this->render_panel_close();
	}

	/**
	 * Render the crawler guide.
	 *
	 * @return void
	 */
	private function render_crawlers_panel(): void {
		$this->render_panel_open(
			'llmf-crawlers',
			__( 'Crawler guide', 'llm-friendly' ),
			__( 'Review indexability and crawler policy decisions. This plugin never edits robots.txt automatically.', 'llm-friendly' )
		);
		$this->field_crawler_diagnostics();
		$this->render_panel_close();
	}

	/**
	 * Render the separate maintenance form.
	 *
	 * @return void
	 */
	private function render_maintenance_panel(): void {
		$this->render_panel_open( 'llmf-maintenance', __( 'Checks', 'llm-friendly' ) );
		echo '<noscript><p>' . esc_html__( 'Enable JavaScript to check addresses, scan coverage and compare examples. You can rebuild llms.txt below.', 'llm-friendly' ) . '</p></noscript>';
		echo '<div id="llmf-diagnostics" class="llmf-check" data-llmf-probe hidden>';
		echo '<h3>' . esc_html__( 'Check public addresses', 'llm-friendly' ) . '</h3>';
		echo '<p>' . esc_html__( 'Tests saved addresses as a visitor. Requesting a missing or outdated llms.txt can rebuild it even in manual mode.', 'llm-friendly' ) . '</p>';
		$this->render_item_check( 'diagnostic', __( 'Check availability', 'llm-friendly' ) );
		echo '<div data-llmf-report></div>';
		$this->render_check_details( 'diagnostic' );
		echo '</div>';

		echo '<div id="llmf-coverage" class="llmf-check" data-llmf-probe hidden>';
		echo '<h3>' . esc_html__( 'Content coverage', 'llm-friendly' ) . '</h3>';
		echo '<p>' . esc_html__( 'Each step checks up to 100 published items without passwords. You can return here to continue.', 'llm-friendly' ) . '</p>';
		echo '<div class="llmf-check__actions">';
		foreach ( array(
			'start' => __( 'Start coverage scan', 'llm-friendly' ),
			'continue' => __( 'Continue scan', 'llm-friendly' ),
			'restart' => __( 'Restart scan', 'llm-friendly' ),
			'status' => __( 'Refresh status', 'llm-friendly' ),
		) as $action => $title ) {
			echo '<button type="button" class="button" data-llmf-coverage="' . esc_attr( $action ) . '" hidden>' . esc_html( $title ) . '</button>';
		}
		echo '</div>';
		$this->render_check_status( 'coverage' );
		echo '<div data-llmf-coverage-report></div>';
		$this->render_check_details( 'coverage' );
		echo '</div>';

		$enabled = ! empty( $this->options->get()['enabled_llms_txt'] );
		echo '<div class="llmf-check" id="llmf-rebuild"><h3>' . esc_html__( 'Rebuild llms.txt', 'llm-friendly' ) . '</h3>';
		echo '<p>' . esc_html__( 'Uses saved settings. Undoing a setting does not undo this rebuild.', 'llm-friendly' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="llmf-maintenance-form">';
		echo '<input type="hidden" name="action" value="llmf_regenerate_llms" />';
		wp_nonce_field( 'llmf_regenerate_llms', 'llmf_regenerate_nonce' );
		echo '<button type="submit" class="button button-secondary" id="llmf-regenerate-submit" name="llmf_regenerate_submit"' . ( $enabled ? '' : ' disabled' ) . '>' . esc_html__( 'Regenerate llms.txt now', 'llm-friendly' ) . '</button>';
		echo '</form>';
		echo '<p class="description" data-llmf-rebuild-disabled' . ( $enabled ? ' hidden' : '' ) . '>' . esc_html__( 'llms.txt is disabled in saved settings.', 'llm-friendly' ) . '</p>';
		$this->render_check_status( 'regenerate' );
		echo '</div>';
		$this->render_panel_close();
	}

	private function render_check_details( string $key ): void {
		echo '<details class="llmf-check__details" hidden><summary>' . esc_html__( 'Technical details', 'llm-friendly' ) . '</summary>';
		echo '<pre class="llmf-preview__content" tabindex="0" data-llmf-' . esc_attr( $key ) . '-details></pre></details>';
	}

	private function checks_i18n(): array {
		return array(
			'probeID' => __( 'Enter a positive whole number or leave the ID blank.', 'llm-friendly' ),
			'probeMissing' => __( 'No public example was found. Enter an item ID or check the selected content types.', 'llm-friendly' ),
			'probeDisabled' => __( 'Disabled', 'llm-friendly' ),
			'probeLegacy' => __( 'Legacy (default)', 'llm-friendly' ),
			'probeStructured' => __( 'Structured catalog', 'llm-friendly' ),
			'probeEnhanced' => __( 'Enhanced', 'llm-friendly' ),
			'probeStale' => __( 'Settings changed. Run this check again for the saved version.', 'llm-friendly' ),
			/* translators: 1: localized date and time, 2: short settings revision. */
			'probeVersion' => __( 'Saved settings · %1$s · version %2$s', 'llm-friendly' ),
			'probeNoMap' => __( 'There is no current map to compare against.', 'llm-friendly' ),
			'probeInMap' => __( 'Listed in the published map.', 'llm-friendly' ),
			'probeRefreshed' => __( 'The map was rebuilt during the check.', 'llm-friendly' ),
			'probeWarning' => __( 'Review the technical details below.', 'llm-friendly' ),
			'probeSkipped' => __( 'Skipped', 'llm-friendly' ),
			'probeNone' => __( 'No addresses were checked. Review the enabled formats and selected item.', 'llm-friendly' ),
			'probeCheck' => __( 'Checking public addresses…', 'llm-friendly' ),
			/* translators: 1: successful HTTP probes, 2: failed probes, 3: inconclusive probes, 4: skipped probes. */
			'probeCounts' => __( 'Available %1$s · Failed %2$s · Unable to check %3$s · Skipped %4$s', 'llm-friendly' ),
			'probeBlocked' => __( 'Check whether WordPress can reach this address over HTTP or HTTPS.', 'llm-friendly' ),
			'probeFormat' => __( 'Expected Markdown. Check the server routing and cache.', 'llm-friendly' ),
			'probeHTTP' => __( 'Check the address and permalink settings, then try again.', 'llm-friendly' ),
			'probeLimit' => __( 'The 256 KiB check limit was reached. Open the file to inspect it.', 'llm-friendly' ),
			'probeCatalog' => __( 'Requires the structured catalog.', 'llm-friendly' ),
			'probeCompare' => __( 'Comparing modes…', 'llm-friendly' ),
			'probeSame' => __( 'The displayed text is identical.', 'llm-friendly' ),
			/* translators: 1: first changed line, 2: saved line count, 3: trial line count. */
			'probeDiff' => __( 'First difference on line %1$s. Saved lines %2$s · Trial lines %3$s.', 'llm-friendly' ),
			'probeCopy' => __( 'Copy content', 'llm-friendly' ),
			'probeShortCopy' => __( 'Copy visible excerpt', 'llm-friendly' ),
			'probeMap' => __( 'llms.txt', 'llm-friendly' ),
			'probeProblem' => __( 'Not exportable. Check the content scope, exclusions and provider rules.', 'llm-friendly' ),
			'probeNoAccess' => __( 'This item is unavailable for export.', 'llm-friendly' ),
			'probeIndex' => __( 'Index eligibility', 'llm-friendly' ),
			'probeMarkdown' => __( 'Markdown eligibility', 'llm-friendly' ),
			'probeProgress' => __( 'Reading scan status…', 'llm-friendly' ),
			'probeScan' => __( 'Checking the next batch…', 'llm-friendly' ),
			'probeBatch' => __( 'Batch saved. Continue the scan to check more items.', 'llm-friendly' ),
			'probeBusy' => __( 'Another scan is running. Refresh the status before continuing.', 'llm-friendly' ),
			'probeChanged' => __( 'Scan progress changed. Review the latest numbers before continuing.', 'llm-friendly' ),
			'probeFailed' => __( 'The batch could not be saved. Refresh the status and try again.', 'llm-friendly' ),
			'probeRestart' => __( 'Restart from the first item? This resets progress. If the previous topic list is no longer current, visitors will see a link to all content until the scan finishes.', 'llm-friendly' ),
			'probeReview' => __( 'To review an item, enter its ID in the address check above.', 'llm-friendly' ),
			'probeRebuild' => __( 'Rebuilding llms.txt…', 'llm-friendly' ),
			'probeRebuilt' => __( 'llms.txt was regenerated.', 'llm-friendly' ),
		);
	}

	/**
	 * Return display title for an admin post picker item.
	 *
	 * @param \WP_Post $post Post object.
	 * @return string Non-empty title.
	 */
	private function post_picker_title( \WP_Post $post ): string {
		return Markdown::item_title( $post );
	}

	/** Only registered controls appear in the existing settings form. */
	private function render_extensions_panel(): void {
		$sections = Options::settings_sections();
		if ( ! $sections ) {
			return;
		}

		$values = $this->options->get()['extensions'];
		$this->render_panel_open( 'llmf-integrations', __( 'Integrations', 'llm-friendly' ) );
		foreach ( $sections as $section_id => $section ) {
			echo '<fieldset><legend class="llmf-field__label">' . esc_html( $section['title'] ) . '</legend>';
			if ( $section['description'] !== '' ) {
				echo '<p class="description">' . esc_html( $section['description'] ) . '</p>';
			}
			foreach ( $section['fields'] as $key => $field ) {
				$id = 'llmf-ext-' . $section_id . '-' . strlen( $key ) . '-' . $key;
				$name = Options::OPTION_KEY . '[extensions][' . $section_id . '][' . $key . ']';
				$enabled = ! empty( $values[ $section_id ][ $key ] );
				$this->render_setting_field( '', function () use ( $id, $name, $field, $enabled ) {
					// Distinguish an unchecked box from a provider absent from the submitted form.
					echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="0" />';
					$this->render_checkbox( $id, $name, $field['label'], $field['description'], $enabled );
				} );
			}
			echo '</fieldset>';
		}
		$this->render_panel_close();
	}

	/**
	 * Render a checkbox bound to a boolean plugin option.
	 *
	 * @param string $key         Option key.
	 * @param string $label       Field label.
	 * @param string $description Field description.
	 * @return void
	 */
	private function render_option_checkbox( string $key, string $label, string $description = '' ): void {
		$name = Options::OPTION_KEY . '[' . $key . ']';
		$this->render_checkbox( $this->option_field_id( $key ), $name, $label, $description, ! empty( $this->options->get()[ $key ] ) );
	}

	private function render_checkbox( string $id, string $name, string $label, string $description, bool $enabled ): void {
		$desc_id = $description !== '' ? $id . '-description' : '';
		echo '<label class="llmf-switch-field" for="' . esc_attr( $id ) . '">';
		echo '<input type="checkbox" class="llmf-switch-field__input" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1" ' . checked( 1, (int) $enabled, false );
		if ( $desc_id !== '' ) {
			echo ' aria-describedby="' . esc_attr( $desc_id ) . '"';
		}
		echo ' />';
		echo '<span class="llmf-switch-field__track" aria-hidden="true"><span class="llmf-switch-field__thumb"></span></span>';
		echo '<span class="llmf-switch-field__copy"><span class="llmf-switch-field__label">' . esc_html( $label ) . '</span>';
		if ( $description !== '' ) {
			echo '<span class="description llmf-switch-field__description" id="' . esc_attr( $desc_id ) . '">' . esc_html( $description ) . '</span>';
		}
		echo '</span>';
		echo '</label>';
	}

	/**
	 * Load excluded picker items for a post type.
	 *
	 * @param string         $post_type    Post type key.
	 * @param array<int,int> $excluded_ids Stored excluded IDs.
	 * @return array<int,array{id:int,title:string}> Picker item data.
	 */
	private function excluded_items_for_type( string $post_type, array $excluded_ids ): array {
		if ( empty( $excluded_ids ) ) {
			return array();
		}

		$query_args = array(
			'post_type'              => $post_type,
			'post__in'               => $excluded_ids,
			'orderby'                => 'none',
			'posts_per_page'         => count( $excluded_ids ),
			'post_status'            => 'publish',
			'no_found_rows'          => true,
			'ignore_sticky_posts'    => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		$titles = array();
		$query = new \WP_Query( $query_args );
		foreach ( $query->posts as $post ) {
			if ( ! ( $post instanceof \WP_Post ) || $post->post_type !== $post_type || $post->post_status !== 'publish' || ! empty( $post->post_password )
				|| ! apply_filters( 'llmf_can_export_post', true, $post, 'llms' ) ) {
				continue;
			}
			$titles[ $post->ID ] = $this->post_picker_title( $post );
		}

		// Keep the checked control for a hidden item without exposing its title.
		$items = array();
		foreach ( $excluded_ids as $id ) {
			$items[] = array(
				'id'    => $id,
				'title' => $titles[ $id ] ?? __( 'Unavailable item', 'llm-friendly' ),
			);
		}

		return $items;
	}

	/**
	 * Render one selected excluded item.
	 *
	 * @param string $post_type Post type key.
	 * @param int    $post_id   Post ID.
	 * @param string $title     Display title.
	 * @return void
	 */
	private function render_excluded_item( string $post_type, int $post_id, string $title ): void {
		$field_id = 'llmf-excluded-' . sanitize_key( $post_type ) . '-' . (string) $post_id;

		echo '<div class="llmf-excluded-posts__selected-item" data-post-id="' . esc_attr( (string) $post_id ) . '" data-title="' . esc_attr( $title ) . '">';
		echo '<label class="llmf-inline-checkbox llmf-excluded-posts__selected-label" for="' . esc_attr( $field_id ) . '">';
		echo '<input type="checkbox" id="' . esc_attr( $field_id ) . '" class="llmf-excluded-posts__checkbox" name="' . esc_attr( Options::OPTION_KEY ) . '[excluded_posts][' . esc_attr( $post_type ) . '][]" value="' . esc_attr( (string) $post_id ) . '" checked="checked" /> ';
		echo esc_html( $title ) . ' <span class="description">(' . esc_html( sprintf( '#%d', $post_id ) ) . ')</span>';
		echo '</label>';
		echo '<button type="button" class="button-link llmf-excluded-posts__remove" aria-label="' . esc_attr( sprintf(
			/* translators: %s: Item title. */
			__( 'Remove "%s" from exclusions', 'llm-friendly' ),
			$title
		) ) . '"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>';
		echo '</div>';
	}

	/**
	 * Render settings page.
	 *
	 * @return void
	 */

	/**
	 * Enqueue JS assets for the plugin settings page.
	 *
	 * @param string $hook Current admin screen.
	 *
	 * @return void
	 */
	public function enqueue_admin_assets( $hook ) {
		// Load only on the plugin settings page to avoid cluttering other screens.
		if ( $hook !== 'settings_page_llm-friendly' ) {
			return;
		}

		$handle = 'llmf-admin';
		$src    = trailingslashit( LLMF_URL ) . 'assets/llmf-admin.js';
		$ver    = defined( 'LLMF_VERSION' ) ? (string) LLMF_VERSION : false;
		// The development checkout keeps its release version; invalidate changed assets too.
		$asset_revision = max( (int) filemtime( LLMF_DIR . 'assets/llmf-admin.js' ), (int) filemtime( LLMF_DIR . 'assets/llmf-admin.css' ) );
		$ver = $ver . '.' . $asset_revision;

		wp_enqueue_style(
			$handle,
			trailingslashit( LLMF_URL ) . 'assets/llmf-admin.css',
			array(),
			$ver
		);

		wp_enqueue_script( 'llmf-autosave', trailingslashit( LLMF_URL ) . 'assets/llmf-autosave.js', array(), filemtime( LLMF_DIR . 'assets/llmf-autosave.js' ), true );
		wp_enqueue_script(
			$handle,
			$src,
			array( 'llmf-autosave' ),
			$ver,
			true
		);

		wp_enqueue_script( 'llmf-pickers', trailingslashit( LLMF_URL ) . 'assets/llmf-pickers.js', array( $handle ), filemtime( LLMF_DIR . 'assets/llmf-pickers.js' ), true );
		wp_enqueue_script( 'llmf-checks', trailingslashit( LLMF_URL ) . 'assets/llmf-checks.js', array( $handle ), filemtime( LLMF_DIR . 'assets/llmf-checks.js' ), true );

		wp_localize_script(
			$handle,
			'LLMF_ADMIN',
			array(
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'nonce'          => wp_create_nonce( 'llmf_search_posts' ),
				'previewNonce'   => wp_create_nonce( 'llmf_preview_llms' ),
				'mechanicsNonce' => wp_create_nonce( 'llmf_mechanics' ),
				'llmsUrl'        => $this->llms_url(),
				'markdownPattern' => $this->markdown_url_pattern(),
				'minChars'       => 2,
				'i18n'           => array_merge( $this->checks_i18n(), array(
					'undo' => __( 'Undo', 'llm-friendly' ),
					'retry' => __( 'Retry', 'llm-friendly' ),
					'useSaved' => __( 'Use saved value', 'llm-friendly' ),
					'keep' => __( 'Apply my change', 'llm-friendly' ),
					'autosave' => __( 'Automatic saving', 'llm-friendly' ),
					'saving' => __( 'Saving…', 'llm-friendly' ),
					'saved' => __( 'Saved', 'llm-friendly' ),
					'waiting' => __( 'Checking save…', 'llm-friendly' ),
					'unsaved' => __( 'Not saved', 'llm-friendly' ),
					'pending' => __( 'Editing', 'llm-friendly' ),
					'undoing' => __( 'Undoing…', 'llm-friendly' ),
					'undone' => __( 'Change undone', 'llm-friendly' ),
					'conflict' => __( 'Changed in another window', 'llm-friendly' ),
					'current' => __( 'Saved value', 'llm-friendly' ),
					'draft' => __( 'Your value', 'llm-friendly' ),
					'offline' => __( 'Connection lost. Check your network and try again.', 'llm-friendly' ),
					'denied' => __( 'Access denied. Check your permissions.', 'llm-friendly' ),
					'expired' => __( 'Your session expired. Sign in again and retry.', 'llm-friendly' ),
					'server' => __( 'The server did not respond as expected. Try again.', 'llm-friendly' ),
					'unknown' => __( 'The request timed out. Try again.', 'llm-friendly' ),
					'blocked' => __( 'Complete the current change first.', 'llm-friendly' ),
					'routes' => __( 'The new address is pending.', 'llm-friendly' ),
					'disable' => __( 'Disabled', 'llm-friendly' ),
					'enable' => __( 'Enabled', 'llm-friendly' ),
					'enableType' => __( 'Enable', 'llm-friendly' ),
					'cancel' => __( 'Cancel', 'llm-friendly' ),
					'stage' => __( 'Select any exclusions before enabling this type.', 'llm-friendly' ),
					'count' => __( 'Excluded', 'llm-friendly' ),
					'limit' => __( 'Exclusion limit reached.', 'llm-friendly' ),
					'more' => __( 'Show more', 'llm-friendly' ),
					'filtered' => __( 'No available items in these results.', 'llm-friendly' ),
					'unavailable' => __( 'Unavailable item', 'llm-friendly' ),
					'undoHelp' => __( 'Undo is available until you leave or reload this page.', 'llm-friendly' ),
					'checked' => __( 'Last checked', 'llm-friendly' ),
					'notChecked' => __( 'HTTP not checked', 'llm-friendly' ),
					'indexable' => __( 'Indexable', 'llm-friendly' ),
					'autoRegen' => __( 'Auto regeneration mode', 'llm-friendly' ),
					'manualRegen' => __( 'Manual regeneration mode', 'llm-friendly' ),
					'position' => __( 'Position', 'llm-friendly' ),
					'bulk' => __( 'Remove all these exclusions? These items may become available for export.', 'llm-friendly' ),
					'empty' => __( 'No items are excluded yet.', 'llm-friendly' ),
					'incompleteType' => __( 'Select at least one post type to export.', 'llm-friendly' ),
					'offHint' => __( 'This format is disabled. Changes will apply when you enable it.', 'llm-friendly' ),
					'working' => __( 'Working…', 'llm-friendly' ),
					'completed' => __( 'Completed.', 'llm-friendly' ),
					'operationError' => __( 'The check failed. Your settings are unchanged. Try again.', 'llm-friendly' ),
					'addPin' => __( 'Pin item', 'llm-friendly' ),
					'pinLimit' => __( 'Up to 100 items can be pinned.', 'llm-friendly' ),
					'moveUp' => __( 'Move up', 'llm-friendly' ),
					'moveDown' => __( 'Move down', 'llm-friendly' ),
					'removePin' => __( 'Remove', 'llm-friendly' ),
					'rootSizeWarning' => __( 'The root index is large. Shorten custom notes or manual links if a compact map is needed.', 'llm-friendly' ),
					'available' => __( 'Available', 'llm-friendly' ),
					'failed' => __( 'Failed', 'llm-friendly' ),
					'unable_to_check' => __( 'Unable to check', 'llm-friendly' ),
					'exportable' => __( 'Exportable', 'llm-friendly' ),
					'not_exportable' => __( 'Not exportable', 'llm-friendly' ),
					'shortMapMissing' => __( 'Exportable, but absent from the short map.', 'llm-friendly' ),
					/* translators: 1: scanned count, 2: exportable count, 3: short map count, 4: scan status. */
					'coverageSummary' => __( 'Scanned: %1$s. Exportable: %2$s. In short map: %3$s. Status: %4$s.', 'llm-friendly' ),
					'descriptionSourceLabel' => __( 'Description source', 'llm-friendly' ),
					'endpoint_root' => '/llms.txt',
					'endpoint_markdown' => __( 'Markdown exports', 'llm-friendly' ),
					'endpoint_catalog' => __( 'Content catalog', 'llm-friendly' ),
					'overrideLabel' => __( 'Manual Markdown', 'llm-friendly' ),
					'source_custom' => __( 'Custom description', 'llm-friendly' ),
					'source_seo' => __( 'SEO description', 'llm-friendly' ),
					'source_excerpt' => __( 'Explicit excerpt', 'llm-friendly' ),
					'source_content' => __( 'Content paragraph', 'llm-friendly' ),
					'source_none' => __( 'No description', 'llm-friendly' ),
					'source_legacy' => __( 'Legacy extraction', 'llm-friendly' ),
					'override_automatic' => __( 'Automatic export', 'llm-friendly' ),
					'override_current' => __( 'Reviewed against current source', 'llm-friendly' ),
					'override_outdated' => __( 'Source changed; review needed', 'llm-friendly' ),
					'override_unconfirmed' => __( 'Existing override; source not confirmed', 'llm-friendly' ),
					'scan_complete' => __( 'Complete', 'llm-friendly' ),
					'scan_running' => __( 'In progress', 'llm-friendly' ),
					'scan_stale' => __( 'Content changed; restart needed', 'llm-friendly' ),
					'scan_not_started' => __( 'Not started', 'llm-friendly' ),
					'warning_empty_description' => __( 'No meaningful paragraph was found for a description.', 'llm-friendly' ),
					'warning_empty_markdown' => __( 'The exported body is empty.', 'llm-friendly' ),
					'warning_unresolved_shortcode' => __( 'A shortcode needs review; it was not expanded for analysis.', 'llm-friendly' ),
					'warning_unknown_block' => __( 'An unsupported block needs review.', 'llm-friendly' ),
					'warning_unresolved_seo_template' => __( 'An unresolved SEO template was skipped.', 'llm-friendly' ),
					'warning_seo_api_unavailable' => __( 'SEO metadata could not be read through its API.', 'llm-friendly' ),
					'warning_complex_table_html' => __( 'A complex table was kept as safe HTML to preserve its spans.', 'llm-friendly' ),
					'warning_unavailable_reusable_block' => __( 'A reusable block is hidden, unavailable or recursive.', 'llm-friendly' ),
					'warning_block_depth_limit' => __( 'Nested blocks exceeded the conversion depth limit.', 'llm-friendly' ),
					'warning_block_count_limit' => __( 'The block conversion limit was reached.', 'llm-friendly' ),
					'warning_preview_truncated' => __( 'Preview was shortened for display.', 'llm-friendly' ),
					'searchPlaceholder' => __( 'Start typing from 2 characters…', 'llm-friendly' ),
					'searching'         => __( 'Searching…', 'llm-friendly' ),
					'nothingFound'      => __( 'Nothing found for this query.', 'llm-friendly' ),
					'addAction'         => __( 'Add to exclusions', 'llm-friendly' ),
					/* translators: %s: Item title. */
					'addItemAction'     => __( 'Add "%s" to exclusions', 'llm-friendly' ),
					/* translators: %s: Item title. */
					'removeItemAction'  => __( 'Remove "%s" from exclusions', 'llm-friendly' ),
					'resultsUpdated'    => __( 'Search results updated.', 'llm-friendly' ),
					/* translators: %s: Item title. */
					'itemAdded'         => __( 'Added "%s" to exclusions.', 'llm-friendly' ),
					/* translators: %s: Item title. */
					'itemRemoved'       => __( 'Removed "%s" from exclusions.', 'llm-friendly' ),
					'copySuccess'       => __( 'Copied to clipboard.', 'llm-friendly' ),
					'copyError'         => __( 'Copy failed. Select and copy manually.', 'llm-friendly' ),
					'previewLoading'    => __( 'Generating preview…', 'llm-friendly' ),
					'previewReady'      => __( 'Preview generated.', 'llm-friendly' ),
					'previewError'      => __( 'Preview failed, please try again.', 'llm-friendly' ),
					'previewDisabled'   => __( 'llms.txt is disabled in saved settings.', 'llm-friendly' ),
					'previewTruncated'  => __( 'Preview was truncated for display.', 'llm-friendly' ),
					'searchAgain' => __( 'Press Enter to search again.', 'llm-friendly' ),
					'pinRemoved' => __( 'Removed from pinned content', 'llm-friendly' ),
					'cacheCached'       => __( 'Cached', 'llm-friendly' ),
					'cacheNotCached'    => __( 'Not cached', 'llm-friendly' ),
					'cacheNeedsRegen'   => __( 'Needs regeneration', 'llm-friendly' ),
					'cacheDisabled'     => __( 'Disabled', 'llm-friendly' ),
				) ),
			)
		);
	}

	/**
	 * Render the plugin settings page in wp-admin.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		echo '<div class="wrap llmf-settings-page">';
		$this->render_app_header();

		$receipt = is_string( $_GET['llmf_saved'] ?? null ) ? wp_unslash( $_GET['llmf_saved'] ) : '';
		if ( preg_match( '/^[a-f0-9]{24}$/D', $receipt ) ) {
			$key = 'llmf_saved_' . get_current_user_id() . '_' . $receipt;
			if ( get_transient( $key ) === Settings::revision() && delete_transient( $key ) ) {
				echo '<div class="notice notice-success is-dismissible" role="status"><p>' . esc_html__( 'Settings saved.', 'llm-friendly' ) . '</p></div>';
			}
		}
		$this->render_regeneration_notice();
		echo '<div class="llmf-settings-shell">';
		$this->render_app_nav();
		echo '<div class="llmf-settings-content">';
		echo '<form method="post" action="options.php" class="llmf-settings-form" id="llmf-settings-form">';
		$this->settings_form_start();
		settings_fields( 'llmf' );
		$this->render_overview_panel();
		$this->render_scope_panel();
		$this->render_exclusions_panel();
		$this->render_markdown_panel();
		$this->render_llms_panel();
		$this->render_metadata_panel();
		$this->render_crawlers_panel();
		$this->render_extensions_panel();
		echo '<div class="llmf-form-actions"><p>' . esc_html__( 'Automatic saving and undo require JavaScript. Use the button below to save.', 'llm-friendly' ) . '</p>';
		echo '<button type="submit" class="button button-primary" id="llmf-save-settings" name="llmf_save_settings">' . esc_html__( 'Save changes', 'llm-friendly' ) . '</button></div>';
		$this->settings_form_end();
		echo '</form>';

		// Manual regeneration stays outside the settings form.
		$this->render_maintenance_panel();
		echo '</div></div></div>';
	}

	/**
	 * AJAX search for the exclusion list.
	 *
	 * Triggered by the admin JS as the user types. Returns JSON with matching
	 * posts for the selected type or an error message.
	 *
	 * @return void
	 */
	public function ajax_search_posts() {
		// Check permissions early to avoid leaking post existence.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'llm-friendly' ) ), 403 );
		}

		check_ajax_referer( 'llmf_search_posts', 'nonce' );

		$post_type = is_string( $_GET['post_type'] ?? null ) ? sanitize_key( (string) $_GET['post_type'] ) : '';
		$query     = is_string( $_GET['q'] ?? null ) ? sanitize_text_field( wp_unslash( (string) $_GET['q'] ) ) : '';
		$query     = trim( $query );

		// Require at least 2 characters to avoid unnecessary DB load.
		if ( Options::text_length( $query ) < 2 ) {
			wp_send_json_error( array( 'message' => __( 'Enter at least 2 characters to search.', 'llm-friendly' ) ), 400 );
		}

		// Allow any public exportable type here, including a type the user just
		// checked on the settings page before saving the whole form.
		if ( $post_type === '' || ! $this->options->is_exportable_post_type( $post_type ) ) {
			wp_send_json_error( array( 'message' => __( 'Post type is not allowed.', 'llm-friendly' ) ), 400 );
		}

		$excluded_ids = $this->options->excluded_post_ids( $post_type );

		// Query only published posts and skip heavy calculations.
		$args = array(
			'post_type'              => $post_type,
			'post_status'            => 'publish',
			's'                      => $query,
			'posts_per_page'         => 21,
			'has_password'           => false,
			'offset'                 => $this->picker_offset( $_GET ),
			'orderby'                => array( 'date' => 'DESC', 'ID' => 'DESC' ),
			'order'                  => 'DESC',
			'no_found_rows'          => true,
			'ignore_sticky_posts'    => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- exclude selected posts to prevent duplicates.
			'post__not_in'           => $excluded_ids,
		);

		$found = get_posts( $args );
		$items = array();

		foreach ( array_slice( (array) $found, 0, 20 ) as $p ) {
			if ( ! ( $p instanceof \WP_Post ) || $p->post_type !== $post_type || isset( $items[ $p->ID ] ) ) {
				continue;
			}

			if ( ! $this->options->can_export_post( $p, 'llms_search' ) ) {
				continue;
			}

			$items[ $p->ID ] = array(
				'id'    => (int) $p->ID,
				'title' => $this->post_picker_title( $p ),
			);
		}

		wp_send_json_success( array( 'items' => array_values( $items ), 'more' => count( $found ) > 20 ) );
	}

	private function picker_offset( array $params ): int {
		$page = is_numeric( $params['page'] ?? null ) ? (int) $params['page'] : 1;
		return 20 * ( min( 100000, max( 1, $page ) ) - 1 );
	}

	/**
	 * AJAX read-only preview for generated llms.txt.
	 *
	 * @return void
	 */
	public function ajax_preview_llms() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'llm-friendly' ) ), 403 );
		}

		check_ajax_referer( 'llmf_preview_llms', 'nonce' );

		$this->check_revision();
		$this->check_result( $this->llms->preview() );
	}

	private function mechanics_access(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'llm-friendly' ) ), 403 );
		}
		if ( ! check_ajax_referer( 'llmf_mechanics', 'nonce', false ) ) {
			wp_send_json_error( array( 'code' => 'nonce', 'message' => __( 'Your session expired. Reload the settings and try again.', 'llm-friendly' ) ), 403 );
		}
	}

	/** Older clients send neither the revision nor the strict dashboard flag. */
	private function check_revision(): void {
		if ( ! isset( $_POST['llmf_revision'] ) ) {
			return;
		}
		if ( ! is_string( $_POST['llmf_revision'] ) || Settings::revision() !== wp_unslash( $_POST['llmf_revision'] ) ) {
			wp_send_json_error( array( 'code' => 'conflict', 'message' => __( 'The saved settings changed. Review them before checking again.', 'llm-friendly' ) ), 409 );
		}
	}

	private function check_result( array $result ): void {
		if ( isset( $_POST['llmf_revision'] ) ) {
			Options::refresh_worker_cache( array( Options::OPTION_KEY ) );
			$this->check_revision();
			$result['revision'] = Settings::revision();
		}
		wp_send_json_success( $result );
	}

	private function check_item_id(): int {
		$id = $this->mechanics_post_id();
		if ( ( $_POST['llmf_ui'] ?? '' ) === '1' && ! $id && ( $_POST['post_id'] ?? '' ) !== '' ) {
			wp_send_json_error( array( 'field' => 'post_id', 'message' => __( 'Enter a positive whole number or leave the ID blank.', 'llm-friendly' ) ), 400 );
		}
		return $id;
	}

	private function missing_item(): void {
		wp_send_json_error( array( 'field' => 'post_id', 'message' => __( 'No public item is available for this ID. Check the number or leave it blank to use an example.', 'llm-friendly' ) ), 400 );
	}

	private function mechanics_candidate(): Options {
		$input = isset( $_POST[ Options::OPTION_KEY ] ) && is_array( $_POST[ Options::OPTION_KEY ] ) ? wp_unslash( $_POST[ Options::OPTION_KEY ] ) : array();
		if ( ! empty( $input['_llmf_complete'] ) ) {
			$input = $this->ajax_complete_form( $input );
		}
		return $this->options->candidate( $input );
	}

	/** Read an optional decimal ID after the caller checks permissions and nonce. */
	private function mechanics_post_id(): int {
		if ( ! isset( $_POST['post_id'] ) || ( ! is_string( $_POST['post_id'] ) && ! is_int( $_POST['post_id'] ) ) ) {
			return 0;
		}
		$digits = filter_var( wp_unslash( $_POST['post_id'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^[0-9]+$/D' ) ) );
		return is_string( $digits ) ? (int) filter_var( ltrim( $digits, '0' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) : 0;
	}

	public function ajax_compare_modes(): void {
		$this->mechanics_access();
		$this->check_revision();
		$ui = ( $_POST['llmf_ui'] ?? '' ) === '1';
		$id = $this->check_item_id();

		// The dashboard compares only the two sandboxed controls with saved settings.
		// Existing callers can still submit an unsaved form and request the legacy baseline.
		if ( $ui ) {
			$base = $this->options->snapshot();
			$trial = array();
			foreach ( array( 'llms_index_mode' => 'structured', 'content_profile' => 'enhanced' ) as $key => $alternate ) {
				if ( ! in_array( $_POST[ $key ] ?? null, array( 'legacy', $alternate ), true ) ) {
					wp_send_json_error( array( 'message' => __( 'Select a valid index structure and content profile.', 'llm-friendly' ) ), 400 );
				}
				$trial[ $key ] = $_POST[ $key ];
			}
			$options = $base->candidate( $trial );
			$variants = array( 'saved' => $base, 'selected' => $options );
		} else {
			$options = $this->mechanics_candidate();
			$legacy = $options->candidate( array( 'llms_index_mode' => 'legacy', 'content_profile' => 'legacy' ) );
			$variants = array( 'legacy' => $legacy, 'selected' => $options );
		}

		$post = Diagnostics::example( $options, $id, $ui );
		if ( $ui && $id && ! $post ) {
			$this->missing_item();
		}
		$result = array();
		foreach ( $variants as $key => $config ) {
			$root = ( new Llms( $config, false ) )->preview();
			$access = $post ? Diagnostics::access( $config, $post ) : null;
			$render = array( 'markdown' => '', 'warnings' => array() );
			if ( $post && ( $ui ? $access['markdownAccess'] === 'exportable' : $access['eligibility'] === 'exportable' ) ) {
				$render = ( new Exporter( $config ) )->inspect( $post );
			} elseif ( $post && ! $ui ) {
				$render['warnings'] = $config->denial_warnings( $post, 'llms' );
			}
			if ( strlen( $render['markdown'] ) > 60000 ) {
				$render['markdown'] = Markdown::preview_slice( $render['markdown'], 60000 );
				$render['warnings'][] = 'preview_truncated';
			}
			$result[ $key ] = array(
				'root' => $root['content'], 'markdown' => $render['markdown'], 'warnings' => $render['warnings'],
				'indexMode' => $config->get()['llms_index_mode'], 'contentProfile' => $config->get()['content_profile'],
				'largeRoot' => strlen( $root['content'] ) > 30000, 'rootTruncated' => $root['truncated'],
				'rootEnabled' => $root['enabled'], 'post' => $access,
			);
		}
		$result['generatedAt'] = gmdate( 'c' );
		$this->check_result( $result );
	}

	public function ajax_search_pins(): void {
		$this->mechanics_access();
		$options = $this->mechanics_candidate();
		$type = isset( $_POST['post_type'] ) && is_string( $_POST['post_type'] ) ? sanitize_key( wp_unslash( $_POST['post_type'] ) ) : '';
		$q = isset( $_POST['q'] ) && is_string( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
		if ( ! in_array( $type, $options->selected_post_types( $options->get() ), true ) || Options::text_length( trim( $q ) ) < 2 ) {
			wp_send_json_error( array( 'message' => __( 'Select an exported type and enter at least two characters.', 'llm-friendly' ) ), 400 );
		}
		$skip = array_merge( $options->excluded_post_ids( $type ), $options->get()['llms_pinned_ids'] );
		$query = new \WP_Query( array(
			'post_type' => $type, 'post_status' => 'publish', 'has_password' => false, 's' => $q,
			'post__not_in' => $skip, 'posts_per_page' => 21, 'offset' => $this->picker_offset( $_POST ),
			'orderby' => array( 'date' => 'DESC', 'ID' => 'DESC' ), 'ignore_sticky_posts' => true, 'no_found_rows' => true,
		) );
		$items = array();
		$catalog = new Catalog( $options, false );
		foreach ( array_slice( $query->posts, 0, 20 ) as $post ) {
			if ( $post instanceof \WP_Post && $post->post_type === $type && $catalog->eligible( $post ) && ! in_array( $post->ID, $options->get()['llms_pinned_ids'], true ) ) {
				$items[ $post->ID ] = array( 'id' => $post->ID, 'title' => $this->post_picker_title( $post ) );
			}
		}
		wp_send_json_success( array( 'items' => array_values( $items ), 'more' => count( $query->posts ) > 20 ) );
	}

	private function diagnostics_service(): Diagnostics {
		if ( ! $this->diagnostics instanceof Diagnostics ) {
			$this->diagnostics = new Diagnostics( $this->options, new Catalog( $this->options, false ), new Exporter( $this->options ), false );
		}
		return $this->diagnostics;
	}

	public function ajax_diagnostics(): void {
		$this->mechanics_access();
		$this->check_revision();
		$id = $this->check_item_id();
		$ui = ( $_POST['llmf_ui'] ?? '' ) === '1';
		$report = $this->diagnostics_service()->check( $id, $ui );
		if ( $ui && $id && ! $report['post'] ) {
			$this->missing_item();
		}
		$this->check_result( $report );
	}

	public function ajax_coverage(): void {
		$this->mechanics_access();
		$this->check_revision();
		$ui = ( $_POST['llmf_ui'] ?? '' ) === '1';
		$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] )
			? wp_unslash( $_POST['operation'] )
			: 'status';
		$service = $this->diagnostics_service();
		if ( $ui && in_array( $operation, array( 'start', 'continue', 'restart' ), true ) ) {
			if ( $operation === 'restart' && ( $_POST['confirm_restart'] ?? '' ) !== '1' ) {
				wp_send_json_error( array( 'message' => __( 'Confirm the restart to reset progress.', 'llm-friendly' ) ), 400 );
			}
			$token = is_string( $_POST['scan_token'] ?? null ) ? wp_unslash( $_POST['scan_token'] ) : '';
			$this->check_result( $service->advance( $operation, $token ) );
		}
		if ( $operation === 'start' ) {
			$started = $service->start();
			if ( ( $started['outcome'] ?? '' ) !== 'advanced' ) {
				$this->check_result( $started );
			}
		}
		$this->check_result( in_array( $operation, array( 'start', 'continue' ), true ) ? $service->batch() : $service->progress() );
	}

	/**
	 * AJAX save handler for the main settings form.
	 *
	 * @return void
	 */
	public function ajax_save_settings() {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( apply_filters( 'option_page_capability_llmf', 'manage_options' ) ) ) {
			wp_send_json_error( Settings::error( 'access', '', __( 'Access denied.', 'llm-friendly' ), 403 ), 403 );
		}
		if ( ! check_ajax_referer( 'llmf-options', '_wpnonce', false ) ) {
			wp_send_json_error( Settings::error( 'session', '', __( 'Your session has expired. Sign in again and reload the settings.', 'llm-friendly' ), 403 ), 403 );
		}
		$settings = new Settings( $this->options );
		$input = is_array( $_POST[ Options::OPTION_KEY ] ?? null ) ? wp_unslash( $_POST[ Options::OPTION_KEY ] ) : null;
		if ( isset( $_POST['llmf_mode'] ) ) {
			$mode = $_POST['llmf_mode'];
			$operation = is_string( $_POST['llmf_operation'] ?? null ) ? wp_unslash( $_POST['llmf_operation'] ) : '';
			if ( $operation !== '' && ! preg_match( '/^[A-Za-z0-9_-]{8,100}$/D', $operation ) ) {
				wp_send_json_error( Settings::incomplete(), 400 );
			}
			if ( $mode === 'status' ) {
				Options::refresh_worker_cache( array( Options::OPTION_KEY ) );
				wp_send_json_success( $settings->state( $operation ) );
			}
			$revision = is_string( $_POST['llmf_revision'] ?? null ) ? wp_unslash( $_POST['llmf_revision'] ) : '';
			$patch = is_string( $_POST['llmf_patch'] ?? null ) ? json_decode( wp_unslash( $_POST['llmf_patch'] ), true, 8 ) : null;
			if ( $mode !== 'patch' || $operation === '' || $revision === '' || ! is_array( $patch ) || ! $patch ) {
				wp_send_json_error( Settings::incomplete(), 400 );
			}
			$result = $settings->save( $patch, $revision, $operation );
		} elseif ( ( $_POST['option_page'] ?? '' ) === 'llmf' || isset( $input['_llmf_revision'] ) || ( $input['_llmf_complete'] ?? null ) === '2' ) {
			$result = $this->save_full_settings( $input ?? array() );
		} elseif ( $input === null || isset( $_POST['llmf_patch'] ) || isset( $_POST['llmf_revision'] ) || isset( $_POST['llmf_operation'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Settings payload is missing.', 'llm-friendly' ) ), 400 );
		} else {
			// Preserve the original direct AJAX contract for existing integrations.
			$saved = $this->options->update( $this->ajax_complete_form( $input ) );
			if ( ! $saved ) {
				wp_send_json_error( Settings::error( 'write', '', __( 'Settings could not be saved. Please try again.', 'llm-friendly' ), 500 ), 500 );
			}
			wp_send_json_success( array( 'message' => __( 'Settings saved.', 'llm-friendly' ), 'options' => $saved ) );
		}
		if ( isset( $result['code'] ) ) {
			wp_send_json_error( $result, $result['status'] );
		}
		wp_send_json_success( $result );
	}

	/** Keep manual regeneration separate from both automatic settings writes and undo. */
	private function regeneration_failure(): ?array {
		if ( empty( $this->options->get()['enabled_llms_txt'] ) ) {
			return array( 'status' => 400, 'message' => __( 'llms.txt is disabled in saved settings.', 'llm-friendly' ) );
		}
		if ( Llms::locked() ) {
			return array( 'status' => 503, 'message' => __( 'Another rebuild is running. Wait a moment and try again.', 'llm-friendly' ) );
		}
		if ( ! $this->llms->regenerate( true ) ) {
			return array( 'status' => 503, 'message' => __( 'llms.txt regeneration could not be completed. Please try again.', 'llm-friendly' ) );
		}
		return null;
	}

	public function ajax_regenerate_llms(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'llm-friendly' ) ), 403 );
		}
		check_ajax_referer( 'llmf_regenerate_llms', 'llmf_regenerate_nonce' );
		$this->check_revision();
		$error = $this->regeneration_failure();
		if ( $error ) {
			wp_send_json_error( $error, $error['status'] );
		}
		wp_send_json_success( array( 'cache' => $this->diagnostics_service()->cache_state(), 'revision' => Settings::revision() ) );
	}

	/** The non-JavaScript redirect carries only a random, user-bound, single-use receipt. */
	public function handle_regenerate_llms() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'llm-friendly' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'llmf_regenerate_llms', 'llmf_regenerate_nonce' );
		$back = admin_url( 'options-general.php?page=llm-friendly' );
		$error = $this->regeneration_failure();
		if ( $error ) {
			$link = '<p><a href="' . esc_url( $back . '#llmf-rebuild' ) . '">' . esc_html__( 'Return to checks', 'llm-friendly' ) . '</a></p>';
			wp_die( esc_html( $error['message'] ) . $link, '', array( 'response' => $error['status'] ) );
		}
		$receipt = bin2hex( random_bytes( 12 ) );
		set_transient( 'llmf_rebuilt_' . get_current_user_id() . '_' . $receipt, 1, 2 * MINUTE_IN_SECONDS );
		wp_safe_redirect( add_query_arg( array( 'llmf_rebuilt' => $receipt ), $back ) . '#llmf-rebuilt-notice', 303 );
		exit;
	}

	private function render_regeneration_notice(): void {
		$receipt = is_string( $_GET['llmf_rebuilt'] ?? null ) ? wp_unslash( $_GET['llmf_rebuilt'] ) : '';
		if ( ! preg_match( '/^[a-f0-9]{24}$/D', $receipt ) ) {
			return;
		}
		$key = 'llmf_rebuilt_' . get_current_user_id() . '_' . $receipt;
		if ( get_transient( $key ) && delete_transient( $key ) ) {
			echo '<div class="notice notice-success is-dismissible" id="llmf-rebuilt-notice"><p>' . esc_html__( 'llms.txt was regenerated.', 'llm-friendly' ) . ' ';
			echo '<a href="#llmf-maintenance">' . esc_html__( 'Return to checks', 'llm-friendly' ) . '</a></p></div>';
		}
	}

	/**
	 * Field: Enable Markdown exports.
	 *
	 * @return void
	 */
	public function field_enabled_markdown() {
		$this->render_option_checkbox(
			'enabled_markdown',
			__( 'Enable .md endpoints for selected post types', 'llm-friendly' ),
			__( 'Published items from the selected post types get Markdown export URLs.', 'llm-friendly' )
		);
	}

	/**
	 * Field: Enable Markdown content negotiation on canonical URLs.
	 *
	 * @return void
	 */
	public function field_enabled_content_negotiation() {
		$this->render_option_checkbox(
			'enabled_content_negotiation',
			__( 'Serve Markdown when a client explicitly requests it', 'llm-friendly' ),
			__( 'Adds support for Accept: text/markdown on public singular URLs. Keep this disabled unless page caches and CDNs respect Vary: Accept.', 'llm-friendly' )
		);
	}

	/**
	 * Field: send X-Robots-Tag: noindex for Markdown exports.
	 *
	 * @return void
	 */
	public function field_md_noindex() {
		$this->render_option_checkbox(
			'md_send_noindex',
			__( 'Add X-Robots-Tag: noindex header for .md endpoints', 'llm-friendly' ),
			__( 'Discourages search engines from indexing Markdown export endpoints.', 'llm-friendly' )
		);
	}


	/**
	 * Field: Base path for exports.
	 *
	 * @return void
	 */
	public function field_base_path() {
		$opt = $this->options->get();
		$v = isset($opt['base_path']) ? (string)$opt['base_path'] : 'llm';
		$id = $this->option_field_id( 'base_path' );

		echo '<input type="text" class="regular-text llmf-text-field" id="' . esc_attr( $id ) . '" name="' . esc_attr(Options::OPTION_KEY) . '[base_path]" value="' . esc_attr($v) . '" aria-describedby="' . esc_attr( $this->option_description_id( 'base_path' ) ) . '" />';
		echo '<p class="description llmf-field-description" id="' . esc_attr( $this->option_description_id( 'base_path' ) ) . '">' . esc_html__('Example: "llm" → /llm/{post_type}/{path}.md', 'llm-friendly') . '</p>';
	}

	/**
	 * Field: Post types to include.
	 *
	 * @return void
	 */
	public function field_post_types() {
		$selected = $this->selected_post_types();

		$pts = $this->options->exportable_post_types();

		echo '<fieldset class="llmf-post-type-grid" aria-describedby="llmf-post-types-description">';
		echo '<legend class="screen-reader-text">' . esc_html__( 'Post types to include', 'llm-friendly' ) . '</legend>';
		foreach ($pts as $pt => $obj) {
			$pt = sanitize_key((string)$pt);
			if ($pt === '') continue;

			$label = isset($obj->labels->name) ? (string)$obj->labels->name : $pt;
			$id    = 'llmf-post-type-' . $pt;
			$is_checked = in_array( $pt, $selected, true );

			echo '<label class="llmf-post-type-card" for="' . esc_attr( $id ) . '">';
			echo '<input type="checkbox" id="' . esc_attr( $id ) . '" class="llmf-post-type-toggle" data-post-type="' . esc_attr( $pt ) . '" name="' . esc_attr(Options::OPTION_KEY) . '[post_types][]" value="' . esc_attr($pt) . '" ' . checked( true, $is_checked, false ) . ' />';
			echo '<span class="llmf-post-type-card__body">';
			echo '<span class="llmf-post-type-card__label">' . esc_html($label) . '</span>';
			echo '<code>' . esc_html($pt) . '</code>';
			echo '</span>';
			echo '<span class="llmf-post-type-card__badge"' . ( $is_checked ? '' : ' hidden' ) . '>' . esc_html__( 'Included', 'llm-friendly' ) . '</span>';
			echo '</label>';
		}
		echo '<p class="description llmf-field-description" id="llmf-post-types-description">' . esc_html__('Selected content can appear in each enabled format. Adding a type may publish new exports.', 'llm-friendly') . '</p>';
		echo '</fieldset>';
	}

	/**
	 * Field: Enable llms.txt.
	 *
	 * @return void
	 */
	public function field_enabled_llms_txt() {
		$this->render_option_checkbox(
			'enabled_llms_txt',
			__( 'Serve /llms.txt', 'llm-friendly' ),
			__( 'Publishes the llms.txt index at the site root.', 'llm-friendly' )
		);
	}

	/**
	 * Field: X-Robots-Tag for llms.txt.
	 *
	 * @return void
	 */
	public function field_llms_noindex() {
		$this->render_option_checkbox(
			'llms_send_noindex',
			__( 'Send X-Robots-Tag: noindex for /llms.txt', 'llm-friendly' ),
			__( 'Discourages search engines from indexing the llms.txt file itself.', 'llm-friendly' )
		);
	}

	/**
	 * Field: Regeneration mode.
	 *
	 * @return void
	 */
	public function field_llms_regen_mode() {
		$opt = $this->options->get();
		$v = isset($opt['llms_regen_mode']) ? (string)$opt['llms_regen_mode'] : 'auto';
		$id = $this->option_field_id( 'llms_regen_mode' );

		echo '<fieldset class="llmf-segmented" id="' . esc_attr( $id ) . '" aria-describedby="' . esc_attr( $this->option_description_id( 'llms_regen_mode' ) ) . '">';
		echo '<legend class="screen-reader-text">' . esc_html__( 'Regeneration mode', 'llm-friendly' ) . '</legend>';
		echo '<label class="llmf-segmented__option" for="' . esc_attr( $id . '-auto' ) . '">';
		echo '<input type="radio" id="' . esc_attr( $id . '-auto' ) . '" name="' . esc_attr(Options::OPTION_KEY) . '[llms_regen_mode]" value="auto"' . checked( 'auto', $v, false ) . ' />';
		echo '<span>' . esc_html__('Auto (on publish/update)', 'llm-friendly') . '</span>';
		echo '</label>';
		echo '<label class="llmf-segmented__option" for="' . esc_attr( $id . '-manual' ) . '">';
		echo '<input type="radio" id="' . esc_attr( $id . '-manual' ) . '" name="' . esc_attr(Options::OPTION_KEY) . '[llms_regen_mode]" value="manual"' . checked( 'manual', $v, false ) . ' />';
		echo '<span>' . esc_html__('Manual only', 'llm-friendly') . '</span>';
		echo '</label>';
		echo '</fieldset>';

		$this->render_field_description( 'llms_regen_mode', __( 'In manual mode, use the button in the Checks section to rebuild llms.txt.', 'llm-friendly' ) );
	}

	/**
	 * Field: Items per post type.
	 *
	 * @return void
	 */
	public function field_llms_recent_limit() {
		$opt = $this->options->get();
		$v = isset($opt['llms_recent_limit']) ? (int)$opt['llms_recent_limit'] : 30;
		$id = $this->option_field_id( 'llms_recent_limit' );

		echo '<input type="number" class="small-text llmf-number-field" id="' . esc_attr( $id ) . '" min="1" max="200" name="' . esc_attr(Options::OPTION_KEY) . '[llms_recent_limit]" value="' . esc_attr((string)$v) . '" aria-describedby="' . esc_attr( $this->option_description_id( 'llms_recent_limit' ) ) . '" />';
		$this->render_field_description( 'llms_recent_limit', __( 'How many latest items to list for each post type.', 'llm-friendly' ) );
	}

	/**
	 * Field: Show excerpt for each listed item in llms.txt.
	 *
	 * @return void
	 */
	public function field_llms_show_excerpt() {
		$this->render_option_checkbox(
			'llms_show_excerpt',
			__( 'Add excerpt (if available) under each item in llms.txt', 'llm-friendly' ),
			__( 'Uses post excerpts or generated summaries when available.', 'llm-friendly' )
		);
	}

	public function field_llms_show_language(): void {
		$this->render_option_checkbox(
			'llms_show_language',
			__( 'Show language labels in llms.txt and catalogs', 'llm-friendly' ),
			__( 'Use the site language unless a language provider supplies a tag for each item.', 'llm-friendly' )
		);
	}

	/**
	 * Field: Sitemap URL.
	 *
	 * @return void
	 */
	public function field_sitemap_url() {
		$opt = $this->options->get();
		$v = isset($opt['sitemap_url']) ? (string)$opt['sitemap_url'] : '/sitemap.xml';
		$id = $this->option_field_id( 'sitemap_url' );

		echo '<input type="text" class="regular-text llmf-text-field" id="' . esc_attr( $id ) . '" name="' . esc_attr(Options::OPTION_KEY) . '[sitemap_url]" value="' . esc_attr($v) . '" aria-describedby="' . esc_attr( $this->option_description_id( 'sitemap_url' ) ) . '" />';
		$this->render_field_description( 'sitemap_url', __( 'Same-site absolute URL or site-relative path. Default: /sitemap.xml', 'llm-friendly' ) );
	}

	/**
	 * Field: Custom markdown block for llms.txt.
	 *
	 * Inserted between site meta and the link sections.
	 *
	 * @return void
	 */
	public function field_llms_custom_markdown() {
		$opt = $this->options->get();
		$v = isset($opt['llms_custom_markdown']) ? (string) $opt['llms_custom_markdown'] : '';
		$id = $this->option_field_id( 'llms_custom_markdown' );

		echo '<textarea class="large-text code llmf-code-field" rows="8" id="' . esc_attr( $id ) . '" name="' . esc_attr(Options::OPTION_KEY) . '[llms_custom_markdown]" aria-describedby="' . esc_attr( $this->option_description_id( 'llms_custom_markdown' ) ) . '">' . esc_textarea($v) . '</textarea>';
		$this->render_field_description( 'llms_custom_markdown', __( 'Optional Markdown inserted into llms.txt between the site meta and the content sections. Heading markers are removed so this block cannot break the llms.txt section order.', 'llm-friendly' ) );
	}

	/**
	 * Field: curated important links for llms.txt.
	 *
	 * @return void
	 */
	public function field_llms_essential_links() {
		$opt = $this->options->get();
		$v   = isset( $opt['llms_essential_links'] ) ? (string) $opt['llms_essential_links'] : '';
		$id  = $this->option_field_id( 'llms_essential_links' );

		echo '<textarea class="large-text code llmf-code-field" rows="5" id="' . esc_attr( $id ) . '" name="' . esc_attr( Options::OPTION_KEY ) . '[llms_essential_links]" aria-describedby="' . esc_attr( $this->option_description_id( 'llms_essential_links' ) ) . '">' . esc_textarea( $v ) . '</textarea>';
		$this->render_field_description( 'llms_essential_links', __( 'Optional curated links for the llms.txt Essential section. One per line: Title | URL | Notes. URLs may be absolute or site-relative.', 'llm-friendly' ) );
	}

	/**
	 * Field: AI crawler diagnostics and recommendations.
	 *
	 * @return void
	 */
	public function field_crawler_diagnostics() {
		$opt                  = $this->options->get();
		$sitemap              = $this->options->sitemap_absolute_url();
		$robots               = home_url( '/robots.txt' );
		$openai_crawlers_docs = 'https://developers.openai.com/api/docs/bots';
		$google_ai_docs       = 'https://developers.google.com/search/docs/fundamentals/ai-optimization-guide';
		$google_crawlers_docs = 'https://developers.google.com/search/docs/crawling-indexing/google-common-crawlers';
		$google_robots_docs   = 'https://developers.google.com/search/docs/crawling-indexing/robots/create-robots-txt';

		echo '<div class="llmf-crawler-diagnostics">';
		echo '<div class="llmf-diagnostic-grid">';

		echo '<div class="llmf-diagnostic-card">';
		echo '<div class="llmf-diagnostic-card__top"><h3>' . esc_html__( 'Search visibility', 'llm-friendly' ) . '</h3>';
		if ( empty( $opt['enabled_llms_txt'] ) ) {
			$this->render_badge( __( 'Disabled', 'llm-friendly' ), 'muted' );
		} else {
			$this->render_badge( empty( $opt['llms_send_noindex'] ) ? __( 'Indexable', 'llm-friendly' ) : __( 'Noindex', 'llm-friendly' ), empty( $opt['llms_send_noindex'] ) ? 'success' : 'warning' );
		}
		echo '</div>';
		echo '<p>' . esc_html__( 'The llms.txt noindex header controls whether search engines should index the file itself.', 'llm-friendly' ) . '</p>';
		echo '</div>';

		echo '<div class="llmf-diagnostic-card">';
		echo '<div class="llmf-diagnostic-card__top"><h3>' . esc_html__( 'Markdown exports', 'llm-friendly' ) . '</h3>';
		if ( empty( $opt['enabled_markdown'] ) ) {
			$this->render_badge( __( 'Disabled', 'llm-friendly' ), 'muted' );
		} else {
			$this->render_badge( empty( $opt['md_send_noindex'] ) ? __( 'Indexable', 'llm-friendly' ) : __( 'Noindex', 'llm-friendly' ), empty( $opt['md_send_noindex'] ) ? 'success' : 'warning' );
		}
		echo '</div>';
		echo '<p>' . esc_html__( 'Markdown endpoint headers are separate from normal WordPress post visibility.', 'llm-friendly' ) . '</p>';
		echo '</div>';

		echo '<div class="llmf-diagnostic-card">';
		echo '<div class="llmf-diagnostic-card__top"><h3>' . esc_html__( 'Sitemap', 'llm-friendly' ) . '</h3>';
		$this->render_badge( __( 'Configured', 'llm-friendly' ), 'success' );
		echo '</div>';
		echo '<p><code>' . esc_html( $sitemap ) . '</code></p>';
		echo '<p><a href="' . esc_url( $sitemap ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open sitemap', 'llm-friendly' ) . '</a></p>';
		echo '</div>';

		echo '<div class="llmf-diagnostic-card">';
		echo '<div class="llmf-diagnostic-card__top"><h3>' . esc_html__( 'robots.txt', 'llm-friendly' ) . '</h3>';
		$this->render_badge( __( 'Manual policy', 'llm-friendly' ), 'neutral' );
		echo '</div>';
		echo '<p>' . esc_html__( 'LLM Friendly does not edit robots.txt automatically.', 'llm-friendly' ) . '</p>';
		echo '<p><a href="' . esc_url( $robots ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open robots.txt', 'llm-friendly' ) . '</a></p>';
		echo '</div>';

		echo '</div>';

		$guidance = array(
			array(
				'title'         => __( 'OAI-SearchBot: ChatGPT Search', 'llm-friendly' ),
				'description'   => __( 'Allow OAI-SearchBot when you want eligible pages to appear in ChatGPT search answers. This is independent from GPTBot training policy.', 'llm-friendly' ),
				'example_label' => __( 'Example: allow ChatGPT Search', 'llm-friendly' ),
				'example'       => "User-agent: OAI-SearchBot\nAllow: /",
				'docs'          => $openai_crawlers_docs,
				'docs_label'    => __( 'OpenAI crawler documentation', 'llm-friendly' ),
			),
			array(
				'title'         => __( 'GPTBot: OpenAI training', 'llm-friendly' ),
				'description'   => __( 'Use GPTBot separately when deciding whether crawled content may be used to train OpenAI generative AI foundation models.', 'llm-friendly' ),
				'example_label' => __( 'Example: block OpenAI training', 'llm-friendly' ),
				'example'       => "User-agent: GPTBot\nDisallow: /",
				'docs'          => $openai_crawlers_docs,
				'docs_label'    => __( 'OpenAI crawler documentation', 'llm-friendly' ),
			),
			array(
				'title'         => __( 'ChatGPT-User: user-requested access', 'llm-friendly' ),
				'description'   => __( 'ChatGPT-User is used for user-initiated requests in ChatGPT. OpenAI says robots.txt rules may not apply to these requests, so do not treat it as an automatic crawler policy.', 'llm-friendly' ),
				'example_label' => '',
				'example'       => '',
				'docs'          => $openai_crawlers_docs,
				'docs_label'    => __( 'OpenAI crawler documentation', 'llm-friendly' ),
			),
			array(
				'title'         => __( 'Googlebot: Search and AI features', 'llm-friendly' ),
				'description'   => __( 'Google says llms.txt and Markdown are not specially used for AI Overviews or AI Mode. Normal Search crawling, indexing, and snippet eligibility still apply.', 'llm-friendly' ),
				'example_label' => __( 'Example: allow Google Search crawling', 'llm-friendly' ),
				'example'       => "User-agent: Googlebot\nAllow: /\n\nSitemap: " . $sitemap,
				'docs'          => $google_ai_docs,
				'docs_label'    => __( 'Google AI feature guidance', 'llm-friendly' ),
			),
			array(
				'title'         => __( 'Google-Extended: Gemini training and grounding', 'llm-friendly' ),
				'description'   => __( 'Use Google-Extended to limit training future Gemini models and grounding in some Google AI systems outside Search. Google says this token does not affect Search inclusion or ranking.', 'llm-friendly' ),
				'example_label' => __( 'Example: block Google-Extended', 'llm-friendly' ),
				'example'       => "User-agent: Google-Extended\nDisallow: /",
				'docs'          => $google_crawlers_docs . '#google-extended',
				'docs_label'    => __( 'Google-Extended documentation', 'llm-friendly' ),
			),
		);

		echo '<div class="llmf-crawler-guide">';
		echo '<div class="llmf-crawler-guide__header">';
		echo '<h3>' . esc_html__( 'Crawler policy examples', 'llm-friendly' ) . '</h3>';
		echo '<p>' . esc_html__( 'Use these snippets as starting points for manual robots.txt edits. Combine them with your own private paths, CDN rules, and legal/content policy.', 'llm-friendly' ) . '</p>';
		echo '<p>' . esc_html__( 'Discovery, search indexing, crawler access, and AI training or licensing permissions are separate controls. llms.txt and Markdown exports do not grant usage rights.', 'llm-friendly' ) . '</p>';
		echo '</div>';
		echo '<div class="llmf-crawler-guide__grid">';
		foreach ( $guidance as $item ) {
			echo '<article class="llmf-crawler-guide__item">';
			echo '<h4>' . esc_html( $item['title'] ) . '</h4>';
			echo '<p>' . esc_html( $item['description'] ) . '</p>';
			echo '<div class="llmf-crawler-guide__links">';
			echo '<a href="' . esc_url( $item['docs'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $item['docs_label'] ) . '</a>';
			echo '<a href="' . esc_url( $google_robots_docs ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'robots.txt syntax guide', 'llm-friendly' ) . '</a>';
			echo '</div>';
			if ( $item['example'] !== '' ) {
				echo '<p class="llmf-crawler-guide__example-label">' . esc_html( $item['example_label'] ) . '</p>';
				echo '<pre class="llmf-crawler-guide__example"><code>' . esc_html( $item['example'] ) . '</code></pre>';
			}
			echo '</article>';
		}
		echo '</div>';
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'Recommended robots.txt policy depends on your content strategy; this plugin only surfaces the decision points.', 'llm-friendly' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Field: Exclude posts from llms.txt and Markdown exports.
	 *
	 * Shows the selected post types, enables async title search,
	 * and lets users add/remove items in the exclusion list.
	 *
	 * @return void
	 */
	public function field_excluded_posts() {
		$selected = $this->selected_post_types();
		$pts = $this->options->exportable_post_types();

		if ( empty( $pts ) ) {
			echo '<p class="description">' . esc_html__( 'Select at least one post type above to manage exclusions.', 'llm-friendly' ) . '</p>';
			return;
		}


		// Container for JS data: hints and nonce are already provided via wp_localize_script().
		echo '<div class="llmf-excluded-posts__wrap" id="llmf-excluded-posts">';

		foreach ( $pts as $pt => $obj ) {
			$pt         = sanitize_key( (string) $pt );
			$is_enabled = in_array( $pt, $selected, true );
			$label      = isset( $obj->labels->name ) ? (string) $obj->labels->name : $pt;

			if ( $pt === '' ) {
				continue;
			}

			$excluded_ids = $this->options->excluded_post_ids( $pt );
			$items        = $this->excluded_items_for_type( $pt, $excluded_ids );

			$hidden_class = $is_enabled ? '' : ' llmf-excluded-posts__type--hidden';

			$search_id   = 'llmf-search-' . $pt;
			$results_id  = $search_id . '-results';
			$status_id   = $search_id . '-status';
			$help_id     = $search_id . '-help';
			$selected_id = $search_id . '-selected';

			echo '<div class="llmf-excluded-posts__type' . esc_attr( $hidden_class ) . '" data-post-type="' . esc_attr( $pt ) . '" data-limit="' . esc_attr( $this->options->exclusion_limit( $pt ) ) . '" data-post-label="' . esc_attr( $label ) . '">';
			echo '<div class="llmf-excluded-posts__type-header">';
			echo '<div>';
			echo '<h3 class="llmf-excluded-posts__type-title">' . esc_html( $label ) . ' <code>' . esc_html( $pt ) . '</code></h3>';
			echo '<p class="llmf-excluded-posts__type-meta">';
			printf(
				/* translators: %d: Number of excluded items. */
				esc_html( _n( '%d excluded item', '%d excluded items', count( $items ), 'llm-friendly' ) ),
				(int) count( $items )
			);
			echo '</p>';
			echo '</div>';
			echo '<p class="llmf-exclusion-help">' . esc_html__( 'Removing an exclusion can make that item available for export.', 'llm-friendly' ) . '</p>';
			echo '<button type="button" class="button button-secondary llmf-excluded-posts__clear" data-post-type="' . esc_attr( $pt ) . '"' . ( empty( $items ) ? ' disabled="disabled"' : '' ) . '>' . esc_html__( 'Clear this type', 'llm-friendly' ) . '</button>';
			echo '</div>';

			echo '<div class="llmf-excluded-posts__search">';
			echo '<label class="llmf-excluded-posts__search-label" for="' . esc_attr( $search_id ) . '">' . esc_html__( 'Search by title', 'llm-friendly' ) . '</label>';
			echo '<div class="llmf-excluded-posts__search-control">';
			echo '<input type="text" class="regular-text llmf-excluded-posts__search-input" id="' . esc_attr( $search_id ) . '" data-post-type="' . esc_attr( $pt ) . '" autocomplete="off" role="searchbox" aria-controls="' . esc_attr( $results_id ) . '" aria-describedby="' . esc_attr( $help_id . ' ' . $status_id ) . '" />';
			echo '<div class="llmf-excluded-posts__dropdown" id="' . esc_attr( $results_id ) . '" data-post-type="' . esc_attr( $pt ) . '" role="group" hidden></div>';
			echo '</div>';
			echo '<p class="description llmf-field-description" id="' . esc_attr( $help_id ) . '">' . esc_html__( 'Start typing from 2 characters…', 'llm-friendly' ) . '</p>';
			echo '<div class="llmf-excluded-posts__status" id="' . esc_attr( $status_id ) . '" role="status" aria-live="polite" aria-atomic="true"></div>';
			echo '</div>';

			echo '<p class="llmf-excluded-posts__selected-title" id="' . esc_attr( $selected_id ) . '">' . esc_html__( 'Currently excluded', 'llm-friendly' ) . ' <span class="llmf-excluded-posts__count" data-llmf-excluded-count>' . esc_html( (string) count( $items ) ) . '</span></p>';
			echo '<div class="llmf-excluded-posts__selected" data-post-type="' . esc_attr( $pt ) . '" aria-labelledby="' . esc_attr( $selected_id ) . '">';

			if ( empty( $items ) ) {
				echo '<p class="description llmf-excluded-posts__empty">' . esc_html__( 'No items are excluded yet.', 'llm-friendly' ) . '</p>';
			} else {
				foreach ( $items as $item ) {
					$post_id = isset( $item['id'] ) ? (int) $item['id'] : 0;
					$title   = isset( $item['title'] ) ? (string) $item['title'] : '';
					if ( $post_id <= 0 || $title === '' ) {
						continue;
					}

					$this->render_excluded_item( $pt, $post_id, $title );
				}
			}

			echo '</div>';
			echo '</div>';
		}

		echo '</div>';
	}


	/**
	 * Field: Site title override.
	 *
	 * @return void
	 */
	public function field_site_title_override() {
		$opt = $this->options->get();
		$v = isset($opt['site_title_override']) ? (string)$opt['site_title_override'] : '';
		$id = $this->option_field_id( 'site_title_override' );

		echo '<input type="text" class="regular-text llmf-text-field" id="' . esc_attr( $id ) . '" name="' . esc_attr(Options::OPTION_KEY) . '[site_title_override]" value="' . esc_attr($v) . '" aria-describedby="' . esc_attr( $this->option_description_id( 'site_title_override' ) ) . '" />';
		$this->render_field_description( 'site_title_override', __( 'If empty, uses WordPress setting: Site Title.', 'llm-friendly' ) );
	}

	/**
	 * Field: Site description override.
	 *
	 * @return void
	 */
	public function field_site_description_override() {
		$opt = $this->options->get();
		$v = isset($opt['site_description_override']) ? (string)$opt['site_description_override'] : '';
		$id = $this->option_field_id( 'site_description_override' );

		echo '<input type="text" class="regular-text llmf-text-field" id="' . esc_attr( $id ) . '" name="' . esc_attr(Options::OPTION_KEY) . '[site_description_override]" value="' . esc_attr($v) . '" aria-describedby="' . esc_attr( $this->option_description_id( 'site_description_override' ) ) . '" />';
		$this->render_field_description( 'site_description_override', __( 'If empty, uses WordPress setting: Tagline.', 'llm-friendly' ) );
	}

	/**
	 * Field: Author override.
	 *
	 * @return void
	 */
	public function field_site_author_override() {
		$opt = $this->options->get();
		$v   = isset( $opt['site_author_override'] ) ? (string) $opt['site_author_override'] : '';
		$id  = $this->option_field_id( 'site_author_override' );

		echo '<input type="text" class="regular-text llmf-text-field" id="' . esc_attr( $id ) . '" name="' . esc_attr( Options::OPTION_KEY ) . '[site_author_override]" value="' . esc_attr( $v ) . '" aria-describedby="' . esc_attr( $this->option_description_id( 'site_author_override' ) ) . '" />';
		$this->render_field_description( 'site_author_override', __( 'If empty, Markdown metadata uses the post author display name.', 'llm-friendly' ) );
	}

	/**
	 * Register the "Markdown override" metabox for Classic and Gutenberg editors.
	 *
	 * Gutenberg renders classic metaboxes under the editor (Additional settings),
	 * so we keep a single registration point and do not add a separate sidebar panel.
	 *
	 * @param string  $post_type Current post type.
	 * @param WP_Post $post      Post object.
	 * @return void
	 */
	public function maybe_add_md_override_metabox( $post_type, $post ) {
		if ( ! ( $post instanceof \WP_Post ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}

		$allowed = $this->selected_post_types();
		if ( ! $this->options->is_exportable_post_type( (string) $post_type ) || ! in_array( (string) $post_type, $allowed, true ) ) {
			return;
		}

		$version = LLMF_VERSION . '.' . max( filemtime( LLMF_DIR . 'assets/llmf-editor.css' ), filemtime( LLMF_DIR . 'assets/llmf-editor.js' ) );
		wp_enqueue_style( 'llmf-editor', LLMF_URL . 'assets/llmf-editor.css', array(), $version );
		wp_enqueue_script( 'llmf-editor', LLMF_URL . 'assets/llmf-editor.js', array( 'wp-api-fetch', 'wp-data' ), $version, true );
		wp_localize_script( 'llmf-editor', 'LLMF_EDITOR', array(
			'limit'   => __( 'Shorten the text to fit the limit. Your draft is still here.', 'llm-friendly' ),
			'failure' => __( 'Could not verify the LLM Friendly fields. Copy your draft and try saving the post again.', 'llm-friendly' ),
			'dirty'   => __( 'Save the post to apply these changes.', 'llm-friendly' ),
			'source'  => __( 'Save the source changes before confirming the manual version.', 'llm-friendly' ),
			'saved'   => __( 'LLM Friendly fields saved.', 'llm-friendly' ),
		) );
		add_meta_box(
			'llmf-md-override',
			__( 'Markdown override (LLM Friendly)', 'llm-friendly' ),
			array( $this, 'render_md_override_metabox' ),
			$post_type,
			'normal',
			'high'
		);
	}

	private static $saving_override = 0;

	/** The after-write hook in Diagnostics normally records the source for REST and API writes. */
	public static function is_saving_override( int $id ): bool {
		return self::$saving_override === $id;
	}

	/**
	 * Render the Markdown override metabox (Classic + Gutenberg).
	 *
	 * @param WP_Post $post Current post.
	 * @return void
	 */
	public function render_md_override_metabox( $post ) {
		if ( ! ( $post instanceof \WP_Post ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}

		$data = $this->editor_state( $post );
		wp_nonce_field( 'llmf_md_override_save', 'llmf_md_override_nonce', false );
		echo '<div class="llmf-editor" data-llmf-editor>';
		echo '<input type="hidden" name="llmf_editor_version" value="' . esc_attr( $data['version'] ) . '" />';
		echo '<div class="llmf-editor__summary">';
		echo '<strong id="llmf-review-state" role="status" data-state="' . esc_attr( $data['state'] ) . '">' . esc_html( $data['stateLabel'] ) . '</strong>';
		echo '<a class="button button-secondary" data-llmf-public href="' . esc_url( $data['url'] ) . '" target="_blank" rel="noopener noreferrer"' . ( $data['url'] === '' ? ' hidden' : '' ) . '>' . esc_html__( 'Open Markdown in a new tab', 'llm-friendly' ) . '</a>';
		echo '</div>';
		echo '<p id="llmf-editor-channels">' . esc_html( $data['channels'] ) . '</p>';
		echo '<p class="llmf-editor__error" role="alert" data-llmf-error="general"></p>';

		echo '<div class="llmf-editor__field">';
		$this->editor_label( 'llmf-markdown', __( 'Manual Markdown', 'llm-friendly' ), $data['markdown'], $data['markdownMax'] );
		echo '<textarea class="widefat code" id="llmf-markdown" rows="7" name="llmf_md_content_override" data-maxlength="' . esc_attr( (string) $data['markdownMax'] ) . '" aria-describedby="llmf-markdown-help llmf-markdown-count llmf-markdown-error llmf-review-state">' . esc_textarea( $data['markdown'] ) . '</textarea>';
		echo '<p class="llmf-editor__error" role="alert" id="llmf-markdown-error" data-llmf-error="markdown"></p>';
		echo '<p class="description" id="llmf-markdown-help">' . esc_html__( 'Leave empty to export the post content. You can paste plain Markdown or Gutenberg block markup (<!-- wp: ... -->).', 'llm-friendly' ) . '</p>';
		echo '<label class="llmf-editor__review"' . ( $data['review'] === '' ? ' hidden' : '' ) . '>';
		echo '<input type="checkbox" name="llmf_confirm_override" value="' . esc_attr( $data['review'] ) . '" aria-describedby="llmf-review-state llmf-markdown-error" /> ';
		echo esc_html__( 'I reviewed this override against the current source.', 'llm-friendly' ) . '</label>';
		echo '</div>';

		echo '<div class="llmf-editor__field">';
		$this->editor_label( 'llmf-llms-description', __( 'One-line description', 'llm-friendly' ), $data['description'], $data['descriptionMax'] );
		echo '<input type="text" class="widefat" id="llmf-llms-description" name="llmf_llms_description" data-maxlength="' . esc_attr( (string) $data['descriptionMax'] ) . '" value="' . esc_attr( $data['description'] ) . '" aria-describedby="llmf-description-help llmf-llms-description-count llmf-llms-description-error llmf-description-source" />';
		echo '<p class="llmf-editor__error" role="alert" id="llmf-llms-description-error" data-llmf-error="description"></p>';
		echo '<p class="description" id="llmf-description-help">' . esc_html__( 'Leave empty to use the SEO description, excerpt or a generated summary.', 'llm-friendly' ) . '</p>';
		echo '<p class="description" id="llmf-description-source">' . esc_html( $data['source'] ) . '</p>';
		echo '</div>';
		echo '<p role="status" aria-atomic="true" data-llmf-editor-status></p>';
		echo '</div>';
	}

	private function editor_label( string $id, string $label, string $value, int $limit ): void {
		echo '<div class="llmf-editor__label"><label for="' . esc_attr( $id ) . '"><strong>' . esc_html( $label ) . '</strong></label>';
		echo '<span id="' . esc_attr( $id . '-count' ) . '"><span class="screen-reader-text">' . esc_html__( 'Characters used / limit', 'llm-friendly' ) . ' </span>';
		echo '<span data-llmf-length>' . esc_html( (string) Options::text_length( $value ) ) . '</span> / <span data-llmf-limit>' . esc_html( (string) $limit ) . '</span></span></div>';
	}

	/** The token names the reviewed pair, never the current user's right to edit it. */
	private function review_token( \WP_Post $post, string $markdown, string $fingerprint ): string {
		return trim( $markdown ) === '' ? '' : hash( 'sha256', $post->ID . '|' . $fingerprint . '|' . $markdown );
	}

	private function editor_version( string $markdown, string $description ): string {
		return hash( 'sha256', strlen( $markdown ) . ':' . $markdown . $description );
	}

	private function editor_state( \WP_Post $post ): array {
		$markdown = (string) get_post_meta( $post->ID, Exporter::META_MD_OVERRIDE, true );
		$description = (string) get_post_meta( $post->ID, Options::META_LLMS_DESCRIPTION, true );
		$fingerprint = $markdown !== '' ? Content::fingerprint( $post ) : '';
		$state = Content::override_state( $post, $fingerprint );
		$labels = array(
			'automatic'   => __( 'Automatic export', 'llm-friendly' ),
			'current'     => __( 'Reviewed against current source', 'llm-friendly' ),
			'outdated'    => __( 'Source changed; review needed', 'llm-friendly' ),
			'unconfirmed' => __( 'Existing override; source not confirmed', 'llm-friendly' ),
		);
		$options = $this->options->snapshot();
		$opt = $options->get();
		$url = '';
		if ( $post->post_status !== 'publish' || $post->post_password !== '' ) {
			$channels = __( 'You can prepare these fields now. Export requires a public post without a password.', 'llm-friendly' );
		} elseif ( $options->is_post_excluded( $post ) ) {
			$channels = __( 'This post is excluded. You can still edit these fields.', 'llm-friendly' );
		} else {
			list( $url, $in_map ) = Content::anonymous( static function () use ( $options, $opt, $post ) {
				$eligible = ! empty( $opt['enabled_llms_txt'] ) && $options->is_selected_post_type( $post->post_type, $opt ) && $options->can_export_post( $post, 'llms' );
				return array( $options->index_markdown_url( $post ), $eligible );
			} );
			$channels = $url !== '' ? __( 'Markdown includes the description in its metadata.', 'llm-friendly' ) : __( 'Markdown export is unavailable for this post.', 'llm-friendly' );
			if ( ! $in_map ) {
				$channels .= ' ' . __( 'This post is not eligible for llms.txt.', 'llm-friendly' );
			} elseif ( $opt['llms_index_mode'] === 'structured' ) {
				$channels .= ' ' . __( 'The catalog and any listing in llms.txt include the description.', 'llm-friendly' );
			} else {
				$channels .= ' ' . ( empty( $opt['llms_show_excerpt'] ) ? __( 'Descriptions are disabled in llms.txt.', 'llm-friendly' ) : __( 'Recent entries in llms.txt include the description.', 'llm-friendly' ) );
			}
		}
		$source = '';
		if ( $opt['content_profile'] === 'enhanced' ) {
			$info = Content::description( $post, $options );
			$sources = array( 'custom' => __( 'Custom description', 'llm-friendly' ), 'seo' => __( 'SEO description', 'llm-friendly' ), 'excerpt' => __( 'Explicit excerpt', 'llm-friendly' ), 'content' => __( 'Content paragraph', 'llm-friendly' ), 'none' => __( 'No description', 'llm-friendly' ) );
			/* translators: %s: human-readable description source. */
			$source = sprintf( __( 'Description source: %s', 'llm-friendly' ), $sources[ $info['source'] ] ?? $sources['none'] );
		}

		return array(
			'markdown'       => $markdown,
			'markdownMax'    => $options->markdown_override_max_length(),
			'description'    => $description,
			'version'        => $this->editor_version( $markdown, $description ),
			'descriptionMax' => $options->description_max_length(),
			'state'          => $state,
			'stateLabel'     => $labels[ $state ],
			'review'         => $state === 'current' ? '' : $this->review_token( $post, $markdown, $fingerprint ),
			'channels'       => $channels,
			'url'            => $url,
			'source'         => $source,
		);
	}

	/** Save only fields actually submitted by this post's editor. */
	public function save_md_override_metabox( $post_id, $post ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
			|| wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id )
			|| ( isset( $_POST['post_ID'] ) && $post_id !== (int) $_POST['post_ID'] )
			|| ( ! isset( $_POST['llmf_md_content_override'] ) && ! isset( $_POST['llmf_llms_description'] ) ) ) {
			return;
		}
		$nonce = isset( $_POST['llmf_md_override_nonce'] ) && is_string( $_POST['llmf_md_override_nonce'] )
			? sanitize_text_field( wp_unslash( $_POST['llmf_md_override_nonce'] ) ) : '';
		$post = $post instanceof \WP_Post ? $post : get_post( $post_id );
		$authorized = $post && (int) $post->ID === $post_id && current_user_can( 'edit_post', $post_id ) && wp_verify_nonce( $nonce, 'llmf_md_override_save' );
		if ( ! $authorized ) {
			$errors = array( 'general' => __( 'Your session or permissions changed. Copy the text, reopen the editor and try again.', 'llm-friendly' ) );
		} elseif ( ! $this->options->is_exportable_post_type( $post->post_type ) || ! in_array( $post->post_type, $this->selected_post_types(), true ) ) {
			$errors = array( 'general' => __( 'Export for this post type is no longer enabled. Keep a copy of your text and contact the site administrator.', 'llm-friendly' ) );
		} else {
			$errors = $this->save_editor_fields( $post );
		}

		// Only the block editor asks for JSON. Finish the normal WordPress save hooks first.
		$block = isset( $_POST['llmf_editor_feedback'] ) && '1' === $_POST['llmf_editor_feedback'] && ! empty( $_GET['meta-box-loader'] );
		if ( $block || $errors ) {
			add_filter( 'redirect_post_location', function ( $location, $id ) use ( $post_id, $authorized, $block, $errors ) {
				if ( (int) $id !== $post_id ) {
					return $location;
				}
				$allowed = $authorized && current_user_can( 'edit_post', $post_id );
				if ( $block ) {
					$latest = $allowed ? get_post( $post_id ) : null;
					wp_send_json_success( array( 'errors' => $errors, 'editor' => $latest ? $this->editor_state( $latest ) : null ) );
				}
				// Keep the submitted draft available in the current response only. No draft in a URL or database.
				$message = '<p>' . esc_html( implode( ' ', $errors ) ) . '</p>';
				if ( current_user_can( 'edit_post', $post_id ) ) {
					foreach ( array( 'llmf_md_content_override' => __( 'Manual Markdown', 'llm-friendly' ), 'llmf_llms_description' => __( 'One-line description', 'llm-friendly' ) ) as $name => $label ) {
						if ( isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ) {
							$message .= '<p><label>' . esc_html( $label ) . '<br><textarea readonly rows="5" style="width:100%">' . esc_textarea( wp_unslash( $_POST[ $name ] ) ) . '</textarea></label></p>';
						}
					}
					$message .= '<p><a href="' . esc_url( get_edit_post_link( $post_id, 'raw' ) ) . '">' . esc_html( get_post_type_object( get_post_type( $post_id ) )->labels->edit_item ) . '</a></p>';
				}
				wp_die( $message, esc_html__( 'Check the LLM Friendly fields', 'llm-friendly' ), array( 'response' => $allowed ? 409 : 403, 'back_link' => true ) );
			}, PHP_INT_MAX, 2 );
		}
		return $errors;
	}

	/** Verify the stored value, since an unchanged value and a write failure both return false. */
	private function write_editor_field( int $id, string $key, string $value ): bool {
		$current = get_post_meta( $id, $key, true );
		if ( $value === '' ) {
			if ( $current === '' && ! metadata_exists( 'post', $id, $key ) ) {
				return true;
			}
			delete_post_meta( $id, $key );
			return ! metadata_exists( 'post', $id, $key );
		}
		if ( $current !== $value ) {
			update_post_meta( $id, $key, wp_slash( $value ) );
		}
		return get_post_meta( $id, $key, true ) === $value;
	}

	private function save_editor_fields( \WP_Post $post ): array {
		$id = (int) $post->ID;
		$old = (string) get_post_meta( $id, Exporter::META_MD_OVERRIDE, true );
		$summary = (string) get_post_meta( $id, Options::META_LLMS_DESCRIPTION, true );
		if ( isset( $_POST['llmf_editor_version'] ) && ( ! is_string( $_POST['llmf_editor_version'] )
			|| ! hash_equals( $this->editor_version( $old, $summary ), wp_unslash( $_POST['llmf_editor_version'] ) ) ) ) {
			return array( 'general' => __( 'These fields changed elsewhere. Copy your edits and reopen the post to compare versions.', 'llm-friendly' ) );
		}
		$has_md = isset( $_POST['llmf_md_content_override'] ) && is_string( $_POST['llmf_md_content_override'] );
		$has_desc = isset( $_POST['llmf_llms_description'] ) && is_string( $_POST['llmf_llms_description'] );
		$markdown = $has_md ? Markdown::normalize_newlines( wp_unslash( $_POST['llmf_md_content_override'] ) ) : $old;
		$description = $has_desc ? wp_unslash( $_POST['llmf_llms_description'] ) : $summary;
		$editing = $has_md && $markdown !== Markdown::normalize_newlines( $old );
		$errors = array();
		// Do not re-sanitize a previous editor's unchanged HTML using the current author's permissions.
		if ( $editing ) {
			if ( Options::text_length( $markdown ) > $this->options->markdown_override_max_length() ) {
				$errors['markdown'] = __( 'Manual Markdown exceeds the character limit. Shorten it and save again.', 'llm-friendly' );
			} else {
				$clean = $this->options->sanitize_markdown_override( $markdown );
				if ( $clean !== ( trim( $markdown ) === '' ? '' : trim( $markdown, "\n" ) ) ) {
					$errors['markdown'] = __( 'Some markup is not allowed. Remove it or ask an administrator to review the text.', 'llm-friendly' );
				}
				$markdown = $clean;
			}
		}
		if ( $has_desc && $description !== $summary ) {
			if ( Options::text_length( $description ) > $this->options->description_max_length() ) {
				$errors['description'] = __( 'The description exceeds the character limit. Shorten it and save again.', 'llm-friendly' );
			} else {
				$clean = $this->options->sanitize_llms_description( $description );
				if ( $clean !== trim( (string) preg_replace( '/\s+/u', ' ', $description ) ) ) {
					$errors['description'] = __( 'Use plain text in the description and save again.', 'llm-friendly' );
				}
				$description = $clean;
			}
		}
		if ( $errors ) {
			return $errors;
		}

		$confirm = $has_md && $markdown !== '' && ! empty( $_POST['llmf_confirm_override'] );
		$changed = $editing && $markdown !== $old;
		$source = $confirm || ( $changed && $markdown !== '' ) ? Content::fingerprint( $post ) : '';
		if ( $confirm && ( ! is_string( $_POST['llmf_confirm_override'] )
			|| ! hash_equals( $this->review_token( $post, $old, $source ), wp_unslash( $_POST['llmf_confirm_override'] ) ) ) ) {
			return array( 'markdown' => __( 'The source or manual version changed. Review the latest version and confirm again.', 'llm-friendly' ) );
		}

		if ( $has_desc && ! $this->write_editor_field( $id, Options::META_LLMS_DESCRIPTION, $description ) ) {
			return array( 'description' => __( 'Could not save the description. Check the text and save the post again.', 'llm-friendly' ) );
		}
		if ( ! $has_md || ( ! $changed && ! $confirm && $markdown !== '' ) ) {
			return array();
		}

		// Revoke the previous review before changing the body. A partial write cannot inherit it.
		$review_error = array( 'markdown' => __( 'Could not save the review status. Check the manual version and try again.', 'llm-friendly' ) );
		if ( ! $this->write_editor_field( $id, Content::META_SOURCE_HASH, '' ) ) {
			return $review_error;
		}
		$previous = self::$saving_override;
		self::$saving_override = $id;
		try {
			if ( ! $this->write_editor_field( $id, Exporter::META_MD_OVERRIDE, $markdown ) ) {
				return array( 'markdown' => __( 'Could not save the manual Markdown. Keep a copy and save the post again.', 'llm-friendly' ) );
			}
		} finally {
			self::$saving_override = $previous;
		}
		if ( $markdown !== '' && ! $this->write_editor_field( $id, Content::META_SOURCE_HASH, $source ) ) {
			return $review_error;
		}
		return array();
	}
}
