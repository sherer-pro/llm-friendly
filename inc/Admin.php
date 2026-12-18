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
		$form = $this->complete_form( $input );
		if ( $form === null ) {
			wp_send_json_error( array( 'message' => __( 'Select at least one post type to export.', 'llm-friendly' ) ), 400 );
		}
		return $form;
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
	 * Return a Unicode-aware string length.
	 *
	 * @param string $value Text value.
	 * @return int Character length.
	 */
	private function text_length( string $value ): int {
		if ( function_exists( 'mb_strlen' ) ) {
			return (int) mb_strlen( $value, 'UTF-8' );
		}

		if ( preg_match_all( '/./us', $value, $matches ) ) {
			return count( $matches[0] );
		}

		return strlen( $value );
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
			'llmf-overview'    => __( 'Overview', 'llm-friendly' ),
			'llmf-markdown'    => __( 'Markdown exports', 'llm-friendly' ),
			'llmf-scope'       => __( 'Content scope', 'llm-friendly' ),
			'llmf-exclusions'  => __( 'Exclusions', 'llm-friendly' ),
			'llmf-llms'        => __( 'llms.txt', 'llm-friendly' ),
			'llmf-metadata'    => __( 'Site metadata', 'llm-friendly' ),
			'llmf-crawlers'    => __( 'AI crawler diagnostics', 'llm-friendly' ),
		);
		if ( Options::settings_sections() ) {
			$items['llmf-integrations'] = __( 'Integrations', 'llm-friendly' );
		}
		$items['llmf-maintenance'] = __( 'Maintenance', 'llm-friendly' );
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
	 * Render the page hero and endpoint actions.
	 *
	 * @return void
	 */
	private function render_app_header(): void {
		$llms_url         = $this->llms_url();
		$markdown_pattern = $this->markdown_url_pattern();

		echo '<div class="llmf-app-header">';
		echo '<div class="llmf-app-header__main">';
		echo '<p class="llmf-app-header__eyebrow">' . esc_html__( 'LLM access settings', 'llm-friendly' ) . '</p>';
		echo '<h1>LLM Friendly</h1>';
		echo '<p class="llmf-app-header__summary">' . esc_html__( 'Control Markdown exports, llms.txt, AI crawler guidance, and exclusions from one place.', 'llm-friendly' ) . '</p>';
		echo '</div>';
		echo '<div class="llmf-app-header__actions">';
		echo '<a class="button button-primary" href="' . esc_url( $llms_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open llms.txt', 'llm-friendly' ) . '</a>';
		$this->render_copy_button( __( 'Copy llms.txt URL', 'llm-friendly' ), $llms_url );
		$this->render_copy_button( __( 'Copy Markdown pattern', 'llm-friendly' ), $markdown_pattern );
		echo '</div>';
		echo '<div class="screen-reader-text" id="llmf-copy-status" role="status" aria-live="polite" aria-atomic="true"></div>';
		echo '</div>';
	}

	/**
	 * Render the sticky page navigation.
	 *
	 * @return void
	 */
	private function render_app_nav(): void {
		echo '<nav class="llmf-settings-nav" aria-label="' . esc_attr__( 'LLM Friendly settings sections', 'llm-friendly' ) . '">';
		foreach ( $this->settings_nav_items() as $id => $label ) {
			echo '<a class="llmf-settings-nav__link" href="#' . esc_attr( $id ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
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

	/**
	 * Return tone for a cache status.
	 *
	 * @param string $status Cache status.
	 * @return string Tone.
	 */
	private function cache_status_tone( string $status ): string {
		if ( $status === 'cached' ) {
			return 'success';
		}
		if ( $status === 'disabled' ) {
			return 'muted';
		}
		if ( $status === 'needs_regeneration' ) {
			return 'warning';
		}

		return 'warning';
	}

	/**
	 * Count excluded items across all post types.
	 *
	 * @param array<string,mixed> $opt Current options.
	 * @return int Excluded item count.
	 */
	private function excluded_total( array $opt ): int {
		$total = 0;
		$map   = isset( $opt['excluded_posts'] ) && is_array( $opt['excluded_posts'] ) ? $opt['excluded_posts'] : array();
		foreach ( $map as $ids ) {
			if ( is_array( $ids ) ) {
				$total += count( $ids );
			}
		}

		return $total;
	}

	/**
	 * Render one overview card.
	 *
	 * @param string $title       Card title.
	 * @param string $value       Main value.
	 * @param string $description Supporting text.
	 * @param string $badge       Badge label.
	 * @param string $tone        Badge tone.
	 * @return void
	 */
	private function render_status_card( string $title, string $value, string $description, string $badge, string $tone ): void {
		echo '<div class="llmf-status-card">';
		echo '<div class="llmf-status-card__top">';
		echo '<h3>' . esc_html( $title ) . '</h3>';
		$this->render_badge( $badge, $tone );
		echo '</div>';
		echo '<p class="llmf-status-card__value">' . esc_html( $value ) . '</p>';
		echo '<p class="llmf-status-card__description">' . esc_html( $description ) . '</p>';
		echo '</div>';
	}

	/**
	 * Render the overview panel.
	 *
	 * @return void
	 */
	private function render_overview_panel(): void {
		$opt              = $this->options->get();
		$selected         = $this->selected_post_types();
		$excluded_total   = $this->excluded_total( $opt );
		$cache_status     = $this->llms->cache_status_from_options( $opt );
		$markdown_enabled = ! empty( $opt['enabled_markdown'] );
		$llms_enabled     = ! empty( $opt['enabled_llms_txt'] );
		$regen_mode       = isset( $opt['llms_regen_mode'] ) && (string) $opt['llms_regen_mode'] === 'manual' ? 'manual' : 'auto';
		$md_noindex       = ! empty( $opt['md_send_noindex'] );
		$llms_noindex     = ! empty( $opt['llms_send_noindex'] );
		$sitemap_url      = $this->options->sitemap_absolute_url();

		$this->render_panel_open(
			'llmf-overview',
			__( 'Overview', 'llm-friendly' ),
			__( 'Current saved state for public AI-readable endpoints and export coverage.', 'llm-friendly' )
		);

		echo '<div class="llmf-status-grid">';
		$this->render_status_card(
			__( 'Markdown exports', 'llm-friendly' ),
			$markdown_enabled ? __( 'Enabled', 'llm-friendly' ) : __( 'Disabled', 'llm-friendly' ),
			$this->markdown_url_pattern(),
			$markdown_enabled ? __( 'Enabled', 'llm-friendly' ) : __( 'Disabled', 'llm-friendly' ),
			$markdown_enabled ? 'success' : 'muted'
		);
		$this->render_status_card(
			__( 'llms.txt', 'llm-friendly' ),
			$llms_enabled ? __( 'Published', 'llm-friendly' ) : __( 'Disabled', 'llm-friendly' ),
			$this->llms_url(),
			$llms_enabled ? __( 'Enabled', 'llm-friendly' ) : __( 'Disabled', 'llm-friendly' ),
			$llms_enabled ? 'success' : 'muted'
		);
		$this->render_status_card(
			__( 'Content scope', 'llm-friendly' ),
			sprintf(
				/* translators: %d: Number of selected post types. */
				_n( '%d post type', '%d post types', count( $selected ), 'llm-friendly' ),
				count( $selected )
			),
			sprintf(
				/* translators: %d: Number of excluded items. */
				_n( '%d excluded item', '%d excluded items', $excluded_total, 'llm-friendly' ),
				$excluded_total
			),
			count( $selected ) > 0 ? __( 'Ready', 'llm-friendly' ) : __( 'Needs setup', 'llm-friendly' ),
			count( $selected ) > 0 ? 'success' : 'warning'
		);
		$this->render_status_card(
			__( 'Cache', 'llm-friendly' ),
			$this->cache_status_label( $cache_status ),
			$regen_mode === 'manual' ? __( 'Manual regeneration mode', 'llm-friendly' ) : __( 'Auto regeneration mode', 'llm-friendly' ),
			$this->cache_status_label( $cache_status ),
			$this->cache_status_tone( $cache_status )
		);
		$this->render_status_card(
			__( 'Regeneration', 'llm-friendly' ),
			$regen_mode === 'manual' ? __( 'Manual only', 'llm-friendly' ) : __( 'Automatic', 'llm-friendly' ),
			$regen_mode === 'manual' ? __( 'Use Maintenance to rebuild llms.txt.', 'llm-friendly' ) : __( 'Cache rebuilds after publish/update events.', 'llm-friendly' ),
			$regen_mode === 'manual' ? __( 'Manual', 'llm-friendly' ) : __( 'Auto', 'llm-friendly' ),
			$regen_mode === 'manual' ? 'neutral' : 'success'
		);
		$this->render_status_card(
			__( 'Noindex headers', 'llm-friendly' ),
			$md_noindex || $llms_noindex ? __( 'Configured', 'llm-friendly' ) : __( 'Indexable', 'llm-friendly' ),
			sprintf(
				/* translators: 1: Markdown endpoint indexability, 2: llms.txt indexability. */
				__( 'Markdown: %1$s. llms.txt: %2$s.', 'llm-friendly' ),
				$md_noindex ? __( 'noindex', 'llm-friendly' ) : __( 'indexable', 'llm-friendly' ),
				$llms_noindex ? __( 'noindex', 'llm-friendly' ) : __( 'indexable', 'llm-friendly' )
			),
			$md_noindex || $llms_noindex ? __( 'Noindex', 'llm-friendly' ) : __( 'Indexable', 'llm-friendly' ),
			$md_noindex || $llms_noindex ? 'warning' : 'success'
		);
		$this->render_status_card(
			__( 'Sitemap', 'llm-friendly' ),
			$sitemap_url,
			__( 'Used as the sitemap reference in generated llms.txt.', 'llm-friendly' ),
			__( 'Configured', 'llm-friendly' ),
			'success'
		);
		echo '</div>';

		echo '<div class="llmf-endpoint-strip">';
		echo '<div>';
		echo '<span class="llmf-endpoint-strip__label">' . esc_html__( 'llms.txt URL', 'llm-friendly' ) . '</span>';
		echo '<code>' . esc_html( $this->llms_url() ) . '</code>';
		echo '</div>';
		$this->render_copy_button( __( 'Copy', 'llm-friendly' ), $this->llms_url(), 'button button-secondary llmf-copy-small' );
		echo '</div>';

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
			__( 'Content scope', 'llm-friendly' ),
			__( 'Choose which public content types are exported and listed for AI readers.', 'llm-friendly' )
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
		$this->field_catalog_controls();
		echo '<p class="description">' . esc_html__( 'Item count and excerpt controls below apply to legacy mode. Structured mode lists up to five recently modified items per type with descriptions.', 'llm-friendly' ) . '</p>';
		$this->render_setting_field( __( 'Regeneration mode', 'llm-friendly' ), array( $this, 'field_llms_regen_mode' ) );
		$this->render_setting_field( __( 'Items per post type', 'llm-friendly' ), array( $this, 'field_llms_recent_limit' ), $this->option_field_id( 'llms_recent_limit' ) );
		$this->render_setting_field( '', array( $this, 'field_llms_show_excerpt' ) );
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
			$title = $post ? get_the_title( $post ) : sprintf(
				/* translators: %d: Post ID. */
				__( 'Item #%d', 'llm-friendly' ),
				$id
			);
			echo '<li data-pin-id="' . esc_attr( $id ) . '"><span>' . esc_html( $title ) . '</span> <button type="button" class="button" data-pin-up aria-label="' . esc_attr__( 'Move up', 'llm-friendly' ) . '">↑</button> <button type="button" class="button" data-pin-down aria-label="' . esc_attr__( 'Move down', 'llm-friendly' ) . '">↓</button> <button type="button" class="button" data-pin-remove>' . esc_html__( 'Remove', 'llm-friendly' ) . '</button></li>';
		}
		echo '</ol><label for="llmf-pin-type">' . esc_html__( 'Content type', 'llm-friendly' ) . '</label> <select id="llmf-pin-type">';
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type => $obj ) {
			if ( $this->options->is_exportable_post_type( $type ) ) {
				echo '<option value="' . esc_attr( $type ) . '">' . esc_html( $obj->labels->name ) . '</option>';
			}
		}
		echo '</select> <label for="llmf-pin-query">' . esc_html__( 'Search content', 'llm-friendly' ) . '</label> <input type="search" id="llmf-pin-query" minlength="2" /> <button type="button" class="button" data-llmf-pin-search>' . esc_html__( 'Search', 'llm-friendly' ) . '</button><div data-llmf-pin-results></div><p data-llmf-pin-status role="status" aria-live="polite"></p></div></div>';
		echo '<fieldset class="llmf-catalog-topics"><legend><strong>' . esc_html__( 'Catalog topics', 'llm-friendly' ) . '</strong></legend>';
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type => $obj ) {
			if ( ! $this->options->is_exportable_post_type( $type ) ) {
				continue;
			}
			echo '<p><strong>' . esc_html( $obj->labels->name ) . '</strong><input type="hidden" name="llmf_options[catalog_taxonomies][' . esc_attr( $type ) . '][]" value="" /></p>';
			foreach ( get_object_taxonomies( $type, 'objects' ) as $taxonomy => $tax ) {
				if ( empty( $tax->public ) || empty( $tax->publicly_queryable ) ) {
					continue;
				}
				echo '<label class="llmf-topic"><input type="checkbox" name="llmf_options[catalog_taxonomies][' . esc_attr( $type ) . '][]" value="' . esc_attr( $taxonomy ) . '"' . checked( in_array( $taxonomy, $catalog->taxonomies( $type ), true ), true, false ) . ' /> ' . esc_html( $tax->labels->name ) . '</label> ';
			}
		}
		echo '<p class="description">' . esc_html__( 'Topics are built in background batches. Detailed indexes update automatically, including when the root index uses manual regeneration.', 'llm-friendly' ) . '</p></fieldset>';
	}

	private function render_comparison(): void {
		echo '<div class="llmf-preview" id="llmf-compare"><h3>' . esc_html__( 'Compare modes before saving', 'llm-friendly' ) . '</h3>';
		echo '<p>' . esc_html__( 'Uses the current form values. Comparison does not save settings, refresh caches, or change public URLs.', 'llm-friendly' ) . '</p>';
		echo '<label for="llmf-compare-id">' . esc_html__( 'Optional item ID for Markdown comparison', 'llm-friendly' ) . '</label> <input type="number" min="1" id="llmf-compare-id" /> <button type="button" class="button" data-llmf-compare>' . esc_html__( 'Compare', 'llm-friendly' ) . '</button>';
		echo '<p data-llmf-compare-status role="status" aria-live="polite"></p><div class="llmf-compare-grid"><div><h4>' . esc_html__( 'Legacy output', 'llm-friendly' ) . '</h4><pre class="llmf-preview__content" tabindex="0" data-llmf-legacy></pre></div><div><h4>' . esc_html__( 'Selected modes', 'llm-friendly' ) . '</h4><pre class="llmf-preview__content" tabindex="0" data-llmf-selected></pre></div></div></div>';
	}

	/**
	 * Render the generated llms.txt preview controls.
	 *
	 * @return void
	 */
	private function render_preview_panel(): void {
		echo '<div class="llmf-preview" id="llmf-preview">';
		echo '<div class="llmf-preview__header">';
		echo '<div>';
		echo '<h3>' . esc_html__( 'Generated preview', 'llm-friendly' ) . '</h3>';
		echo '<p>' . esc_html__( 'Preview uses saved settings and never updates the cache.', 'llm-friendly' ) . '</p>';
		echo '</div>';
		echo '<div class="llmf-preview__actions">';
		echo '<button type="button" class="button button-secondary" data-llmf-preview-load>' . esc_html__( 'Load / refresh preview', 'llm-friendly' ) . '</button>';
		echo '<button type="button" class="button button-secondary" data-llmf-preview-copy disabled="disabled">' . esc_html__( 'Copy content', 'llm-friendly' ) . '</button>';
		echo '<a class="button button-secondary" href="' . esc_url( $this->llms_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open llms.txt', 'llm-friendly' ) . '</a>';
		echo '</div>';
		echo '</div>';
		echo '<p class="llmf-preview__dirty" data-llmf-preview-dirty hidden>' . esc_html__( 'Preview uses saved settings. Save changes to preview edits.', 'llm-friendly' ) . '</p>';
		echo '<div class="llmf-preview__meta" data-llmf-preview-meta></div>';
		echo '<pre class="llmf-preview__content" tabindex="0" data-llmf-preview-content>' . esc_html__( 'Load the preview to inspect generated llms.txt content.', 'llm-friendly' ) . '</pre>';
		echo '<div class="screen-reader-text" data-llmf-preview-status role="status" aria-live="polite" aria-atomic="true"></div>';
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
	 * Render AI crawler diagnostics.
	 *
	 * @return void
	 */
	private function render_crawlers_panel(): void {
		$this->render_panel_open(
			'llmf-crawlers',
			__( 'AI crawler diagnostics', 'llm-friendly' ),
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
		$this->render_panel_open(
			'llmf-maintenance',
			__( 'Maintenance', 'llm-friendly' ),
			__( 'Run manual actions that are separate from settings save.', 'llm-friendly' )
		);
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="llmf-maintenance-form">';
		echo '<input type="hidden" name="action" value="llmf_regenerate_llms" />';
		wp_nonce_field( 'llmf_regenerate_llms', 'llmf_regenerate_nonce' );
		echo '<button type="submit" class="button button-secondary" id="llmf-regenerate-submit" name="llmf_regenerate_submit">' . esc_html__( 'Regenerate llms.txt now', 'llm-friendly' ) . '</button>';
		echo '</form>';
		echo '<p class="description">' . esc_html__( 'Rebuilds cached llms.txt immediately.', 'llm-friendly' ) . '</p>';
		echo '<div id="llmf-diagnostics"><h3>' . esc_html__( 'Diagnostics and coverage', 'llm-friendly' ) . '</h3>';
		echo '<p>' . esc_html__( 'Checks saved settings and public HTTP responses. Coverage scans 100 published, password-free candidates per batch and can be continued later.', 'llm-friendly' ) . '</p>';
		echo '<label for="llmf-diagnostic-id">' . esc_html__( 'Optional item ID', 'llm-friendly' ) . '</label> <input type="number" min="1" id="llmf-diagnostic-id" /> <button type="button" class="button" data-llmf-diagnostics>' . esc_html__( 'Check availability', 'llm-friendly' ) . '</button> <button type="button" class="button" data-llmf-coverage="start">' . esc_html__( 'Start coverage scan', 'llm-friendly' ) . '</button> <button type="button" class="button" data-llmf-coverage="continue">' . esc_html__( 'Continue scan', 'llm-friendly' ) . '</button>';
		echo '<p data-llmf-diagnostic-status role="status" aria-live="polite"></p><div data-llmf-report></div><details><summary>' . esc_html__( 'Technical details', 'llm-friendly' ) . '</summary><pre class="llmf-preview__content" tabindex="0" data-llmf-diagnostic-details></pre></details></div>';
		$this->render_panel_close();
	}

	/**
	 * Return display title for an admin post picker item.
	 *
	 * @param \WP_Post $post Post object.
	 * @return string Non-empty title.
	 */
	private function post_picker_title( \WP_Post $post ): string {
		$title = get_the_title( $post );

		return $title !== '' ? (string) $title : sprintf(
			/* translators: %d: Post ID. */
			__( 'Item #%d', 'llm-friendly' ),
			$post->ID
		);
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

		wp_enqueue_script(
			$handle,
			$src,
			array(),
			$ver,
			true
		);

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
				'i18n'           => array(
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
					'selectedEmpty'     => __( 'No items are excluded yet.', 'llm-friendly' ),
					'searchError'       => __( 'Search failed, please try again.', 'llm-friendly' ),
					'copySuccess'       => __( 'Copied to clipboard.', 'llm-friendly' ),
					'copyError'         => __( 'Copy failed. Select and copy manually.', 'llm-friendly' ),
					'previewLoading'    => __( 'Generating preview…', 'llm-friendly' ),
					'previewReady'      => __( 'Preview generated.', 'llm-friendly' ),
					'previewError'      => __( 'Preview failed, please try again.', 'llm-friendly' ),
					'previewDisabled'   => __( 'llms.txt is disabled in saved settings.', 'llm-friendly' ),
					'previewTruncated'  => __( 'Preview was truncated for display.', 'llm-friendly' ),
					'cacheCached'       => __( 'Cached', 'llm-friendly' ),
					'cacheNotCached'    => __( 'Not cached', 'llm-friendly' ),
					'cacheNeedsRegen'   => __( 'Needs regeneration', 'llm-friendly' ),
					'cacheDisabled'     => __( 'Disabled', 'llm-friendly' ),
					'unsavedChanges'    => __( 'Unsaved changes', 'llm-friendly' ),
					'savingSettings'    => __( 'Saving settings...', 'llm-friendly' ),
					'settingsSaved'     => __( 'Settings saved.', 'llm-friendly' ),
					'settingsSaveError' => __( 'Settings could not be saved. Please try again.', 'llm-friendly' ),
					'exclusionsChanged' => __( 'Exclusions changed. Save settings to apply.', 'llm-friendly' ),
					'clearTypeAction'   => __( 'Clear this type', 'llm-friendly' ),
				),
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

		$notice       = isset( $_GET['llmf_msg'] ) ? sanitize_key( wp_unslash( (string) $_GET['llmf_msg'] ) ) : '';
		$notice_nonce = isset( $_GET['llmf_msg_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['llmf_msg_nonce'] ) ) : '';

		if ( $notice === 'regen_ok' && wp_verify_nonce( $notice_nonce, 'llmf_admin_notice' ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' .
			     esc_html__('llms.txt was regenerated.', 'llm-friendly') .
			     '</p></div>';
		}

		echo '<div class="llmf-settings-shell">';
		$this->render_app_nav();
		echo '<div class="llmf-settings-content">';

		// Main Settings API form (ONLY ONE form that posts to options.php).
		echo '<form method="post" action="options.php" class="llmf-settings-form" id="llmf-settings-form">';
		echo '<input type="hidden" name="llmf_options[_llmf_complete]" value="1" />';
		settings_fields('llmf');
		$this->render_overview_panel();
		$this->render_markdown_panel();
		$this->render_scope_panel();
		$this->render_exclusions_panel();
		$this->render_llms_panel();
		$this->render_metadata_panel();
		$this->render_crawlers_panel();
		$this->render_extensions_panel();
		echo '<div class="llmf-form-actions">';
		echo '<button type="submit" class="button button-primary" id="llmf-save-settings" name="llmf_save_settings">' . esc_html__( 'Save changes', 'llm-friendly' ) . '</button>';
		echo '</div>';
		echo '<div class="llmf-save-bar" data-llmf-save-bar hidden>';
		echo '<div class="llmf-save-bar__message">' . esc_html__( 'Unsaved changes', 'llm-friendly' ) . '</div>';
		echo '<div class="llmf-save-bar__actions">';
		echo '<button type="button" class="button button-secondary" data-llmf-discard>' . esc_html__( 'Discard changes', 'llm-friendly' ) . '</button>';
		echo '<button type="submit" class="button button-primary" id="llmf-save-settings-sticky" name="llmf_save_settings">' . esc_html__( 'Save changes', 'llm-friendly' ) . '</button>';
		echo '</div>';
		echo '</div>';
		echo '</form>';

		// Separate form for manual regeneration (admin-post.php), NOT nested.
		$this->render_maintenance_panel();

		echo '</div>';
		echo '</div>';
		echo '</div>';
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

		$post_type = isset( $_GET['post_type'] ) ? sanitize_key( (string) $_GET['post_type'] ) : '';
		$query     = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['q'] ) ) : '';
		$query     = trim( $query );

		// Require at least 2 characters to avoid unnecessary DB load.
		if ( $this->text_length( $query ) < 2 ) {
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
			'posts_per_page'         => 20,
			'orderby'                => 'date',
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

		foreach ( (array) $found as $p ) {
			if ( ! ( $p instanceof \WP_Post ) ) {
				continue;
			}

			if ( ! $this->options->can_export_post( $p, 'llms_search' ) ) {
				continue;
			}

			$items[] = array(
				'id'    => (int) $p->ID,
				'title' => $this->post_picker_title( $p ),
			);
		}

		wp_send_json_success( array( 'items' => $items ) );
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

		wp_send_json_success( $this->llms->preview() );
	}

	private function mechanics_access(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'llm-friendly' ) ), 403 );
		}
		check_ajax_referer( 'llmf_mechanics', 'nonce' );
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
		$options = $this->mechanics_candidate();
		$legacy = $options->candidate( array( 'llms_index_mode' => 'legacy', 'content_profile' => 'legacy' ) );
		$id = $this->mechanics_post_id();
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post ) {
			$posts = ( new Catalog( $options, false ) )->scan()['posts'];
			$post = $posts[0] ?? null;
		}
		$result = array();
		foreach ( array( 'legacy' => $legacy, 'selected' => $options ) as $key => $config ) {
			$root = Content::anonymous( function () use ( $config ) { return ( new Llms( $config, false ) )->preview(); } );
			$catalog = new Catalog( $config, false );
			$render = $post && $catalog->eligible( $post ) ? ( new Exporter( $config ) )->inspect( $post ) : array( 'markdown' => '', 'warnings' => $post ? $config->denial_warnings( $post, 'llms' ) : array(), 'dependencies' => array() );
			$bytes = strlen( $render['markdown'] );
			if ( $bytes > 60000 ) {
				$render['markdown'] = function_exists( 'mb_strcut' ) ? mb_strcut( $render['markdown'], 0, 60000, 'UTF-8' ) : substr( $render['markdown'], 0, 60000 );
				$render['warnings'][] = 'preview_truncated';
			}
			$result[ $key ] = array( 'root' => $root['content'], 'markdown' => $render['markdown'], 'warnings' => $render['warnings'], 'indexMode' => $config->get()['llms_index_mode'], 'contentProfile' => $config->get()['content_profile'], 'largeRoot' => strlen( $root['content'] ) > 30000 );
		}
		wp_send_json_success( $result );
	}

	public function ajax_search_pins(): void {
		$this->mechanics_access();
		$options = $this->mechanics_candidate();
		$type = isset( $_POST['post_type'] ) && is_string( $_POST['post_type'] ) ? sanitize_key( wp_unslash( $_POST['post_type'] ) ) : '';
		$q = isset( $_POST['q'] ) && is_string( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
		if ( ! in_array( $type, $options->selected_post_types( $options->get() ), true ) || ( function_exists( 'mb_strlen' ) ? mb_strlen( $q, 'UTF-8' ) : strlen( $q ) ) < 2 ) {
			wp_send_json_error( array( 'message' => __( 'Select an exported type and enter at least two characters.', 'llm-friendly' ) ), 400 );
		}
		$query = new \WP_Query( array( 'post_type' => $type, 'post_status' => 'publish', 'has_password' => false, 's' => $q, 'posts_per_page' => 20, 'no_found_rows' => true, 'update_post_meta_cache' => true ) );
		$items = array();
		$catalog = new Catalog( $options, false );
		foreach ( $query->posts as $post ) {
			if ( $catalog->eligible( $post ) && ! in_array( $post->ID, $options->get()['llms_pinned_ids'], true ) ) {
				$items[] = array( 'id' => $post->ID, 'title' => $this->post_picker_title( $post ) );
			}
		}
		wp_send_json_success( array( 'items' => $items ) );
	}

	private function diagnostics_service(): Diagnostics {
		if ( ! $this->diagnostics instanceof Diagnostics ) {
			$this->diagnostics = new Diagnostics( $this->options, new Catalog( $this->options, false ), new Exporter( $this->options ), false );
		}
		return $this->diagnostics;
	}

	public function ajax_diagnostics(): void {
		$this->mechanics_access();
		wp_send_json_success( $this->diagnostics_service()->check( $this->mechanics_post_id() ) );
	}

	public function ajax_coverage(): void {
		$this->mechanics_access();
		$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] )
			? filter_var( wp_unslash( $_POST['operation'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^(?:start|continue|status)$/D' ) ) )
			: 'status';
		$service = $this->diagnostics_service();
		if ( $operation === 'start' ) {
			$service->start();
		}
		wp_send_json_success( in_array( $operation, array( 'start', 'continue' ), true ) ? $service->batch() : $service->progress() );
	}

	/**
	 * AJAX save handler for the main settings form.
	 *
	 * @return void
	 */
	public function ajax_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'llm-friendly' ) ), 403 );
		}

		check_ajax_referer( 'llmf-options', '_wpnonce' );

		if ( ! isset( $_POST[ Options::OPTION_KEY ] ) || ! is_array( $_POST[ Options::OPTION_KEY ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Settings payload is missing.', 'llm-friendly' ) ), 400 );
		}

		$input = $this->ajax_complete_form( wp_unslash( $_POST[ Options::OPTION_KEY ] ) );
		$saved = $this->options->update( $input );
		if ( ! $saved ) {
			wp_send_json_error( array( 'message' => __( 'Settings could not be saved. Please try again.', 'llm-friendly' ) ), 500 );
		}

		wp_send_json_success(
			array(
				'message' => __( 'Settings saved.', 'llm-friendly' ),
				'options' => $saved,
			)
		);
	}

	/**
	 * Handle manual llms.txt regeneration.
	 *
	 * @return void
	 */
	public function handle_regenerate_llms() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'llm-friendly' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'llmf_regenerate_llms', 'llmf_regenerate_nonce' );

		if ( ! $this->llms->regenerate( true ) ) {
			wp_die( esc_html__( 'llms.txt regeneration could not be completed. Please try again.', 'llm-friendly' ), '', array( 'response' => 503 ) );
		}

		$back = wp_get_referer();
		if ( ! $back ) {
			$back = admin_url( 'options-general.php?page=llm-friendly' );
		}

		$notice_url = add_query_arg(
			array(
				'llmf_msg'       => 'regen_ok',
				'llmf_msg_nonce' => wp_create_nonce( 'llmf_admin_notice' ),
			),
			$back
		);

		wp_safe_redirect( $notice_url );
		exit;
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
			if ( $is_checked ) {
				echo '<span class="llmf-post-type-card__badge">' . esc_html__( 'Included', 'llm-friendly' ) . '</span>';
			}
			echo '</label>';
		}
		echo '<p class="description llmf-field-description" id="llmf-post-types-description">' . esc_html__('These types will appear in llms.txt and will have Markdown exports.', 'llm-friendly') . '</p>';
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

		$this->render_field_description( 'llms_regen_mode', __( 'In manual mode, use the button in the Maintenance section to rebuild llms.txt.', 'llm-friendly' ) );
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
		$this->render_badge( empty( $opt['llms_send_noindex'] ) ? __( 'Indexable', 'llm-friendly' ) : __( 'Noindex', 'llm-friendly' ), empty( $opt['llms_send_noindex'] ) ? 'success' : 'warning' );
		echo '</div>';
		echo '<p>' . esc_html__( 'The llms.txt noindex header controls whether search engines should index the file itself.', 'llm-friendly' ) . '</p>';
		echo '</div>';

		echo '<div class="llmf-diagnostic-card">';
		echo '<div class="llmf-diagnostic-card__top"><h3>' . esc_html__( 'Markdown exports', 'llm-friendly' ) . '</h3>';
		$this->render_badge( empty( $opt['md_send_noindex'] ) ? __( 'Indexable', 'llm-friendly' ) : __( 'Noindex', 'llm-friendly' ), empty( $opt['md_send_noindex'] ) ? 'success' : 'warning' );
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

		echo '<p class="description llmf-field-description" id="llmf-excluded-posts-description">' . wp_kses(
			__( 'Find items by title in real time, add them to the exclusion list, and remove them with one click. Excluded items are omitted from llms.txt and Markdown exports.', 'llm-friendly' ),
			array()
		) . '</p>';

		// Container for JS data: hints and nonce are already provided via wp_localize_script().
		echo '<div class="llmf-excluded-posts__wrap" id="llmf-excluded-posts" aria-describedby="llmf-excluded-posts-description">';
		echo '<p class="llmf-excluded-posts__dirty" data-llmf-exclusions-dirty hidden>' . esc_html__( 'Exclusions changed. Save settings to apply.', 'llm-friendly' ) . '</p>';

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

			echo '<div class="llmf-excluded-posts__type' . esc_attr( $hidden_class ) . '" data-post-type="' . esc_attr( $pt ) . '" data-post-label="' . esc_attr( $label ) . '">';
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
			echo '<button type="button" class="button button-secondary llmf-excluded-posts__clear" data-post-type="' . esc_attr( $pt ) . '"' . ( empty( $items ) ? ' disabled="disabled"' : '' ) . '>' . esc_html__( 'Clear this type', 'llm-friendly' ) . '</button>';
			echo '</div>';

			echo '<div class="llmf-excluded-posts__search">';
			echo '<label class="llmf-excluded-posts__search-label" for="' . esc_attr( $search_id ) . '">' . esc_html__( 'Search by title', 'llm-friendly' ) . '</label>';
			echo '<div class="llmf-excluded-posts__search-control">';
			echo '<input type="text" class="regular-text llmf-excluded-posts__search-input" id="' . esc_attr( $search_id ) . '" data-post-type="' . esc_attr( $pt ) . '" placeholder="' . esc_attr__( 'Start typing from 2 characters…', 'llm-friendly' ) . '" aria-autocomplete="list" aria-expanded="false" aria-controls="' . esc_attr( $results_id ) . '" aria-describedby="' . esc_attr( $help_id . ' ' . $status_id ) . '" />';
			echo '<div class="llmf-excluded-posts__dropdown" id="' . esc_attr( $results_id ) . '" data-post-type="' . esc_attr( $pt ) . '" role="list" hidden></div>';
			echo '</div>';
			echo '<p class="description llmf-field-description" id="' . esc_attr( $help_id ) . '">' . esc_html__( 'Type at least two characters to search. Results appear in the dropdown instantly.', 'llm-friendly' ) . '</p>';
			echo '<div class="screen-reader-text llmf-excluded-posts__status" id="' . esc_attr( $status_id ) . '" role="status" aria-live="polite" aria-atomic="true"></div>';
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
		if ( ! ( $post instanceof \WP_Post ) ) {
			return;
		}

		$allowed = $this->selected_post_types();
		if ( ! $this->options->is_exportable_post_type( (string) $post_type ) || ! in_array( (string) $post_type, $allowed, true ) ) {
			return;
		}

		add_meta_box(
			'llmf-md-override',
			__( 'Markdown override (LLM Friendly)', 'llm-friendly' ),
			array( $this, 'render_md_override_metabox' ),
			$post_type,
			'normal',
			'high'
		);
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

		$val = get_post_meta( $post->ID, Exporter::META_MD_OVERRIDE, true );
		$val = is_string( $val ) ? $val : '';
		$state = Content::override_state( $post );
		if ( in_array( $state, array( 'outdated', 'unconfirmed' ), true ) ) {
			echo '<p class="notice notice-warning">' . esc_html( $state === 'outdated' ? __( 'The source content changed after this Markdown override was saved. Review the manual version.', 'llm-friendly' ) : __( 'This existing override has no source fingerprint. Review and confirm it if it still matches the source.', 'llm-friendly' ) ) . '</p>';
		}
		if ( $this->options->get()['content_profile'] === 'enhanced' ) {
			$info = Content::description( $post, $this->options );
			$sources = array( 'custom' => __( 'Custom description', 'llm-friendly' ), 'seo' => __( 'SEO description', 'llm-friendly' ), 'excerpt' => __( 'Explicit excerpt', 'llm-friendly' ), 'content' => __( 'Content paragraph', 'llm-friendly' ), 'none' => __( 'No description', 'llm-friendly' ) );
			/* translators: %s: human-readable description source. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Description source: %s', 'llm-friendly' ), $sources[ $info['source'] ] ?? $sources['none'] ) ) . '</p>';
		}
		$description = get_post_meta( $post->ID, Options::META_LLMS_DESCRIPTION, true );
		$description = is_string( $description ) ? $description : '';
		$description_max = $this->options->description_max_length();

		wp_nonce_field( 'llmf_md_override_save', 'llmf_md_override_nonce' );

		echo '<p class="description">' . esc_html__( 'If filled, this text will replace the post content in the Markdown export.', 'llm-friendly' ) . '</p>';
		echo '<textarea style="width:100%;min-height:240px" name="llmf_md_content_override">' . esc_textarea( $val ) . '</textarea>';
		echo '<p><label><input type="checkbox" name="llmf_confirm_override" value="1" /> ' . esc_html__( 'I reviewed this override against the current source.', 'llm-friendly' ) . '</label></p>';
		echo '<p class="description">' . esc_html__( 'Leave empty to export the post content. You can paste plain Markdown or Gutenberg block markup (<!-- wp: ... -->).', 'llm-friendly' ) . '</p>';
		echo '<hr />';
		echo '<p><label for="llmf-llms-description"><strong>' . esc_html__( 'llms.txt description (overrides excerpt)', 'llm-friendly' ) . '</strong></label></p>';
		echo '<input type="text" class="widefat" id="llmf-llms-description" name="llmf_llms_description" maxlength="' . esc_attr( (string) $description_max ) . '" value="' . esc_attr( $description ) . '" />';
		echo '<p class="description">' . esc_html__( 'Optional one-line summary used in llms.txt and Markdown metadata. Leave empty to use the SEO meta description, excerpt, or a generated summary.', 'llm-friendly' ) . '</p>';
	}

	/**
	 * Save Classic Editor metabox value.
	 *
	 * @param int     $post_id
	 * @param WP_Post $post
	 * @return void
	 */
	public function save_md_override_metabox( $post_id, $post ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( $post_id ) ) {
			return;
		}

		if ( function_exists( 'wp_is_post_autosave' ) && wp_is_post_autosave( $post_id ) ) {
			return;
		}

		if ( ! isset( $_POST['llmf_md_override_nonce'] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST['llmf_md_override_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'llmf_md_override_save' ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( ! ( $post instanceof \WP_Post ) ) {
			$post = get_post( $post_id );
			if ( ! ( $post instanceof \WP_Post ) ) {
				return;
			}
		}

		$allowed = $this->selected_post_types();
		if ( ! $this->options->is_exportable_post_type( (string) $post->post_type ) || ! in_array( (string) $post->post_type, $allowed, true ) ) {
			return;
		}

		if ( isset( $_POST['llmf_md_content_override'] ) && is_string( $_POST['llmf_md_content_override'] ) ) {
			$value = $this->options->sanitize_markdown_override( wp_unslash( $_POST['llmf_md_content_override'] ) );
			if ( $value === '' ) {
				delete_post_meta( $post_id, Exporter::META_MD_OVERRIDE );
				delete_post_meta( $post_id, Content::META_SOURCE_HASH );
			} else {
				$old_value = get_post_meta( $post_id, Exporter::META_MD_OVERRIDE, true );
				update_post_meta( $post_id, Exporter::META_MD_OVERRIDE, wp_slash( $value ) );
				if ( $old_value !== $value || ! empty( $_POST['llmf_confirm_override'] ) ) {
					update_post_meta( $post_id, Content::META_SOURCE_HASH, Content::fingerprint( $post ) );
				}
			}
		}

		if ( isset( $_POST['llmf_llms_description'] ) && is_string( $_POST['llmf_llms_description'] ) ) {
			$description = $this->options->sanitize_llms_description( wp_unslash( $_POST['llmf_llms_description'] ) );
			if ( $description === '' ) {
				delete_post_meta( $post_id, Options::META_LLMS_DESCRIPTION );
			} else {
				update_post_meta( $post_id, Options::META_LLMS_DESCRIPTION, wp_slash( $description ) );
			}
		}
	}


}
