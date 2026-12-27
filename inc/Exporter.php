<?php

namespace LLMFriendly;

use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Converts WP content into LLM-friendly Markdown.
 */
final class Exporter {
	/** Invalidate cached representations when conversion rules change. */
	private const FORMAT = 'markdown-5';
	/**
	 * Post meta key used to override Markdown body.
	 */
	public const META_MD_OVERRIDE = '_llmf_md_content_override';

	/**
	 * @var Options
	 */
	private Options $options;
	private bool $enhanced = false;
	private string $canonical = '';
	private ?WP_Post $link_source = null;
	private array $link_settings = array();
	private array $warnings = array();
	private int $handled_blocks = 0;

	/**
	 * @param Options $options
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * Output post as Markdown and exit.
	 *
	 * @param WP_Post $post      Post being exported.
	 * @param bool    $send_body Whether to emit the Markdown body.
	 *
	 * @return void
	 */
	public function output_markdown( WP_Post $post, bool $send_body = true ): void {
		$md = $this->public_markdown_for_post( $post );
		if ( $md === null ) {
			$this->send_not_found();
		}

		$headers = $this->markdown_headers_for_post( $post );

		Response::send_conditional_headers(
			$headers,
			Response::etag_from_string( $md ),
			$this->post_modified_timestamp( $post ),
			false
		);

		if ( $send_body ) {
			echo $md; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/markdown output is sanitized while being built.
		}
		exit;
	}

	/**
	 * Build the shared public representation without visitor privileges or passwords.
	 *
	 * @param WP_Post $post Post being exported.
	 * @return string|null Public Markdown, or null when export is forbidden.
	 */
	private function public_markdown_for_post( WP_Post $post ): ?string {
		return $this->with_render_context( $post, function () use ( $post ) {
			if ( ! $this->options->can_export_post( $post, 'markdown' ) ) {
				return null;
			}

			$modified = $this->post_modified_timestamp( $post );
			$ver      = defined( 'LLMF_VERSION' ) ? (string) LLMF_VERSION : '0';

			// Markdown override affects cache key (post meta updates don't change post_modified).
			$override      = $this->get_markdown_override( $post );
			$trees         = $this->source_trees( $post, $override );
			$override_hash = $override !== '' ? $trees['body']['fingerprint'] : '0';
			$fallback_html = $this->fallback_html( $post, $override );
			$fallback_hash = hash( 'sha256', $fallback_html );
			$metadata      = $this->markdown_metadata_for_post( $post, $trees['source'] );
			$metadata_hash = $this->metadata_hash( $metadata );

			$settings = $this->options->get();
			$profile = $settings['content_profile'];
			$source_hash = $trees['source']['fingerprint'];

			// Themes and plugins can change the output of render_block() without editing the post.
			$render_environment = array(
				get_stylesheet(),
				get_template(),
				(array) get_option( 'active_plugins', array() ),
				is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array(),
			);
			$context = $this->options->cache_context( 'markdown', $settings, $post );
			if ( $context !== '' ) {
				$render_environment['context'] = $context;
			}
			$environment_hash = md5( (string) wp_json_encode( $render_environment ) );
			$key = 'llmf_md_' . md5( $ver . '|' . Content::FORMAT . '|' . self::FORMAT . '|' . $profile . '|' . $post->ID . '|' . $modified . '|' . $override_hash . '|' . $metadata_hash . '|' . $source_hash . '|' . $fallback_hash . '|' . $environment_hash );
			$md  = get_transient( $key );
			if ( ! is_string( $md ) || $md === '' ) {
				$md  = $this->post_to_markdown( $post, $override, $metadata, $fallback_html, $trees );
				$ttl = (int) apply_filters( 'llmf_markdown_cache_ttl', 3600, $post );
				if ( $ttl < 0 ) {
					$ttl = 0;
				}
				set_transient( $key, $md, $ttl );
			}

			return $md;
		} );
	}

	/** Previews use the same anonymous rendering path as public responses. */
	public function inspect( WP_Post $post ): array {
		return $this->with_render_context( $post, function () use ( $post ) {
			if ( ! $this->options->can_export_post( $post, 'markdown' ) ) {
				return array( 'markdown' => '', 'warnings' => $this->options->denial_warnings( $post, 'markdown' ), 'dependencies' => array() );
			}
			$override = $this->get_markdown_override( $post );
			$trees = $this->source_trees( $post, $override );
			$md = $this->post_to_markdown( $post, $override, array(), $this->fallback_html( $post, $override ), $trees );
			return array( 'markdown' => $md, 'warnings' => array_values( array_unique( $this->warnings ) ), 'dependencies' => array_keys( $trees['body']['dependencies'] ) );
		} );
	}

	/** Keep the review fingerprint tied to the original source even when an override supplies the body. */
	private function source_trees( WP_Post $post, string $override ): array {
		$parsed = array();
		$source = Content::analyze_source( $post->post_content, $parsed );
		$override = Markdown::normalize_newlines( $override );
		if ( trim( $override ) === '' ) {
			$body = $source;
		} else {
			if ( strpos( $override, '<!-- wp:' ) !== false ) {
				$examples = array();
				$markup = Markdown::mask_markdown_literals( $override, $examples );
				if ( strpos( $markup, '<!-- wp:' ) !== false ) {
					$body = Content::analyze_source( $markup, $parsed );
					$body['examples'] = $examples;
					return array( 'source' => $source, 'body' => $body );
				}
			}
			// Plain Markdown is authoritative, including hard breaks and fenced examples.
			$body = array(
				'markdown'     => $override,
				'blocks'       => array(),
				'warnings'     => array(),
				'dependencies' => array(),
				'fingerprint'  => hash( 'sha256', $override ),
			);
		}
		return array( 'source' => $source, 'body' => $body );
	}

	/** Static diagnostics skip block rendering, shortcode execution and Markdown output filters. */
	public function analyze( WP_Post $post ): array {
		return $this->with_render_context( $post, function () use ( $post ) {
			$override = $this->get_markdown_override( $post );
			$trees = $this->source_trees( $post, $override );
			$enhanced = $this->options->get()['content_profile'] === 'enhanced';
			$description = $enhanced ? Content::description( $post, $this->options, $trees['source'] )
				: array( 'text' => $this->options->llms_description_for_post( $post ), 'source' => 'legacy', 'warnings' => array() );
			$body = $trees['body'];
			$allowed = $this->options->can_export_post( $post, 'markdown' );
			$warnings = $allowed ? $body['warnings'] : array( 'not_exportable' );
			if ( $allowed && $enhanced && $this->has_complex_table( $body['blocks'] ) ) {
				$warnings[] = 'complex_table_html';
			}
			// A blank post may rely on a fallback provider. Its output cannot be inferred statically.
			if ( $allowed && ! $body['blocks'] && ! isset( $body['markdown'] ) && ( trim( $override ) !== '' || trim( $post->post_content ) !== '' ) ) {
				$warnings[] = 'empty_markdown';
			}
			return array(
				'warnings'      => $warnings,
				'dependencies'  => $allowed ? array_keys( $body['dependencies'] ) : array(),
				'description'   => $description,
				'overrideState' => Content::override_state( $post, $trees['source']['fingerprint'] ),
			);
		} );
	}

	private function has_complex_table( array $blocks ): bool {
		foreach ( $blocks as $block ) {
			$html = (string) ( $block['innerHTML'] ?? '' );
			if ( stripos( $html, '<table' ) !== false && $this->has_table_span( $html ) ) {
				return true;
			}
			if ( ! empty( $block['innerBlocks'] ) && $this->has_complex_table( $block['innerBlocks'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** Supply the source post to render_block() and template tags without changing the main query. */
	private function with_render_context( WP_Post $post, callable $render ) {
		$loop_globals = array( 'post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages' );
		$saved = array();
		foreach ( $loop_globals as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$saved[ $key ] = $GLOBALS[ $key ];
			}
		}
		$has_supports = class_exists( '\WP_Block_Supports' );
		$block_to_render = $has_supports ? \WP_Block_Supports::$block_to_render : null;
		$GLOBALS['post'] = $post;
		try {
			return Markdown::public_document( $render );
		} finally {
			foreach ( $loop_globals as $key ) {
				if ( array_key_exists( $key, $saved ) ) {
					$GLOBALS[ $key ] = $saved[ $key ];
				} else {
					unset( $GLOBALS[ $key ] );
				}
			}
			if ( $has_supports ) {
				\WP_Block_Supports::$block_to_render = $block_to_render;
			}
		}
	}

	private function fallback_html( WP_Post $post, string $override ): string {
		if ( trim( $override ) !== '' ) {
			return '';
		}

		if ( trim( $post->post_content ) !== '' ) {
			/**
			 * Supply the public body for a template that replaces stored content.
			 * An empty result preserves normal block conversion. Manual overrides take priority.
			 *
			 * @param string  $html     Ready-to-convert public HTML, empty by default.
			 * @param WP_Post $post     Post being exported anonymously.
			 * @param array   $settings Effective settings including preview values.
			 */
			$template = apply_filters( 'llmf_markdown_template_html', '', $post, $this->options->get() );
			return is_string( $template ) ? trim( wp_kses_post( self::visible_html( $template ) ) ) : '';
		}

		/**
		 * Provide public HTML for a post with empty stored content and no Markdown override.
		 *
		 * Evaluated anonymously before cache lookup. The sanitized fragment is part of the cache key.
		 * Return ready-to-convert HTML. WordPress blocks and shortcodes are not executed in it.
		 *
		 * @param string  $html Public HTML fragment, empty by default.
		 * @param WP_Post $post Post being exported.
		 * @param array $settings Effective settings, including unsaved preview values.
		 */
		$html = apply_filters( 'llmf_markdown_fallback_html', '', $post, $this->options->get() );

		return is_string( $html ) ? wp_kses_post( self::visible_html( $html ) ) : '';
	}

	/**
	 * Build HTTP headers for a Markdown export.
	 *
	 * @param WP_Post $post Post being exported.
	 * @return array<int,string> Header lines.
	 */
	private function markdown_headers_for_post( WP_Post $post ): array {
		$headers = array(
			'Content-Type: text/markdown; charset=UTF-8',
			'X-Content-Type-Options: nosniff',
		);

		$link_values = array();
		$canonical = $this->options->canonical_url( $post );
		if ( $canonical !== '' ) {
			$link_values[] = '<' . $canonical . '>; rel="canonical"';
		}

		$opt = $this->options->get();
		if ( ! empty( $opt['enabled_llms_txt'] ) ) {
			$llms_url = Markdown::url_destination( home_url( '/llms.txt' ), array( 'http', 'https' ), false );
			if ( $llms_url !== '' ) {
				$link_values[] = '<' . $llms_url . '>; rel="describedby"; type="text/markdown"';
			}
		}

		if ( ! empty( $link_values ) ) {
			$headers[] = 'Link: ' . implode( ', ', $link_values );
		}

		if ( ! empty( $opt['md_send_noindex'] ) ) {
			$headers[] = 'X-Robots-Tag: noindex';
		}

		return $headers;
	}

	/**
	 * Send a not-found response for hidden Markdown exports.
	 *
	 * @return void
	 */
	private function send_not_found(): void {
		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}

		status_header( 404 );
		echo esc_html__( 'Not Found', 'llm-friendly' );
		exit;
	}

	/**
	 * Build the JSON metadata block for a Markdown export.
	 *
	 * @param WP_Post $post Post object.
	 * @param array|null $source Precomputed analysis of the original source.
	 * @return array<string,mixed>
	 */
	private function markdown_metadata_for_post( WP_Post $post, ?array $source = null ): array {
		$settings = $this->options->get();
		$title = Markdown::item_title( $post );
		$url   = $this->options->canonical_url( $post, $settings );

		$meta = array(
			'title'         => $title,
			'url'           => $url,
			'datePublished' => get_the_date( 'Y-m-d', $post ),
			'dateModified'  => get_the_modified_date( 'Y-m-d', $post ),
			'language'      => $this->options->post_language( $post, $settings ),
			'description'   => $this->options->get()['content_profile'] === 'enhanced'
				? Content::description( $post, $this->options, $source )['text'] : $this->options->llms_description_for_post( $post ),
			'author'        => $this->options->author_name_for_post( $post ),
			'publisher'     => $this->options->publisher_name(),
		);

		/**
		 * Filter the metadata array emitted at the top of each Markdown export.
		 *
		 * @param array<string,mixed> $meta Markdown metadata.
		 * @param WP_Post            $post Post object.
		 * @param array              $settings Effective settings, including unsaved preview values.
		 */
		$filtered = apply_filters( 'llmf_markdown_metadata', $meta, $post, $settings );

		return is_array( $filtered ) ? $filtered : $meta;
	}

	/**
	 * Hash metadata for the Markdown export cache key.
	 *
	 * @param array<string,mixed> $metadata Metadata array.
	 * @return string
	 */
	private function metadata_hash( array $metadata ): string {
		$encoded = wp_json_encode( $metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( is_string( $encoded ) && $encoded !== '' ) {
			return md5( $encoded );
		}

		return md5( serialize( $metadata ) );
	}

	/**
	 * Build Markdown for a post.
	 *
	 * @param WP_Post             $post Post object.
	 * @param string              $override_md Custom Markdown that should replace post content.
	 * @param array<string,mixed> $meta Metadata for the JSON block.
	 * @param string              $fallback_html Public HTML supplied by a template or fallback provider.
	 * @param array|null          $trees Analyzed source and effective body, shared with the cache lookup.
	 *
	 * @return string
	 */
	private function post_to_markdown( WP_Post $post, string $override_md = '', array $meta = array(), string $fallback_html = '', ?array $trees = null ): string {
		$this->link_settings = $this->options->get();
		$this->link_source = trim( $override_md ) === '' ? $post : null;
		$this->enhanced = $this->link_settings['content_profile'] === 'enhanced';
		$this->canonical = (string) get_permalink( $post );
		$trees = $trees ?? $this->source_trees( $post, $override_md );
		$this->warnings = $trees['body']['warnings'];
		$title = Markdown::item_title( $post );
		if ( empty( $meta ) ) {
			$meta = $this->markdown_metadata_for_post( $post, $trees['source'] );
		}

		$meta_json = wp_json_encode( $meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );

		if ( isset( $trees['body']['markdown'] ) ) {
			$body = $trees['body']['markdown'];
		} elseif ( $fallback_html !== '' ) {
			$body = $this->html_block_to_md( $fallback_html );
		} else {
			// Both profiles must render only the checked tree, including nested reusable sources.
			$body = trim( $this->blocks_to_markdown( $trees['body']['blocks'] ) );
		}
		if ( trim( $body ) === '' ) {
			$this->warnings[] = 'empty_markdown';
		}
		$out   = array();
		$out[] = $this->code_fence( $meta_json ? $meta_json : '{}', 'json' );
		$out[] = '';
		$out[] = '# ' . $title;
		$out[] = '';
		if ( isset( $trees['body']['markdown'] ) ) {
			// The automatic converter's block normalizer would remove Markdown hard breaks.
			return implode( "\n", $out ) . "\n" . rtrim( $body, "\n" ) . "\n";
		}
		$out[] = $body;

		$document = rtrim( Markdown::normalize_blocks( implode( "\n", $out ), $this->enhanced ) ) . "\n";
		return ! empty( $trees['body']['examples'] ) ? strtr( $document, $trees['body']['examples'] ) : $document;
	}

	private function resolved_html_references( string $html ): string {
		// Only actual tags have attributes; encoded HTML examples are literal code/text.
		return preg_replace_callback( '~<[a-z][a-z0-9:-]*\b[^>]*>~i', function ( $tag ) {
			return preg_replace_callback( '~\b(href|src)\s*=\s*(["\'])(.*?)\2~is', function ( $match ) {
				$url = strtolower( $match[1] ) === 'href' ? $this->link_destination( $match[3] ) : $this->reference_destination( $match[3] );
				return $match[1] . '=' . $match[2] . esc_attr( $url ) . $match[2];
			}, $tag[0] );
		}, $html );
	}

	/** Filter resolved HTTP links only. Keep media, local anchors and manual overrides intact. */
	private function link_destination( string $url ): string {
		$original = $this->reference_destination( $url );
		if ( ! $this->link_source || strpos( ltrim( $url ), '#' ) === 0 || ! preg_match( '~^https?://~i', $original ) ) {
			return $original;
		}

		$filtered = apply_filters( 'llmf_markdown_link_url', $original, $this->link_source, $this->link_settings );
		if ( $filtered === $original || ! is_string( $filtered ) || ! preg_match( '~^https?://~i', $filtered ) ) {
			return $original;
		}
		$clean = Markdown::url_destination( $filtered, array( 'http', 'https' ), false );
		return $clean !== '' && wp_parse_url( $clean, PHP_URL_HOST ) ? $clean : $original;
	}

	/** Relative references belong to the HTML source, including fragment-only links. */
	private function reference_destination( string $url ): string {
		return $this->canonical !== '' ? Content::absolute_url( $url, $this->canonical ) : Markdown::url_destination( $url );
	}

	/**
	 * Get the custom Markdown from the post meta.
	 *
	 * @param WP_Post $post Post to read the override from.
	 *
	 * @return string Clean text content or an empty string.
	 */
	private function get_markdown_override( WP_Post $post ): string {
		$val = get_post_meta( $post->ID, self::META_MD_OVERRIDE, true );

		return is_string( $val ) ? $val : '';
	}

	/**
	 * Convert Gutenberg blocks to Markdown.
	 *
	 * @param array<int,mixed> $blocks
	 * @param int $list_depth
	 *
	 * @return string
	 */
	private function blocks_to_markdown( $blocks, $list_depth = 0 ) {
		$out = array();

		foreach ( (array) $blocks as $b ) {
			if ( ! is_array( $b ) ) {
				continue;
			}

			$name         = isset( $b['blockName'] ) ? (string) $b['blockName'] : '';
			// A string handles the block. The empty string suppresses output, null keeps the standard renderer.
			if ( $name !== '' && $this->link_source ) {
				$custom = apply_filters( 'llmf_markdown_block', null, $b, $this->link_source, $this->link_settings );
				if ( is_string( $custom ) ) {
					$this->handled_blocks ++;
					if ( trim( $custom ) !== '' ) {
						$out[] = $custom;
						$out[] = '';
					}
					continue;
				}
			}
			$attrs        = isset( $b['attrs'] ) && is_array( $b['attrs'] ) ? $b['attrs'] : array();
			$inner        = isset( $b['innerBlocks'] ) && is_array( $b['innerBlocks'] ) ? $b['innerBlocks'] : array();
			$innerHTML    = isset( $b['innerHTML'] ) ? (string) $b['innerHTML'] : '';
			$innerContent = isset( $b['innerContent'] ) && is_array( $b['innerContent'] ) ? $b['innerContent'] : array();
			if ( $this->enhanced && $name === 'core/shortcode' ) {
				$out[] = wp_strip_all_tags( $innerHTML );
				continue;
			}

			if ( $name === 'core/heading' ) {
				$level = isset( $attrs['level'] ) ? (int) $attrs['level'] : 2;
				$level = max( 1, min( 6, $level ) );
				$text  = $this->html_inline_to_md( $innerHTML );
				$out[] = str_repeat( '#', $level ) . ' ' . $text;
				$out[] = '';
				continue;
			}

			if ( $name === 'core/paragraph' ) {
				$text = $this->html_inline_to_md( $innerHTML );
				if ( $text !== '' ) {
					$out[] = $text;
					$out[] = '';
				}
				continue;
			}

			if ( $name === 'core/list' ) {
				$ordered = ! empty( $attrs['ordered'] );
				$start   = isset( $attrs['start'] ) ? (int) $attrs['start'] : 1;
				$lines   = $this->list_blocks_to_md( $inner, $ordered, $start, $list_depth );
				if ( empty( $inner ) ) {
					$lines = $this->html_block_to_md( $innerHTML );
				}
				if ( $lines !== '' ) {
					$out[] = $lines;
					$out[] = '';
				}
				continue;
			}

			if ( in_array( $name, array( 'core/group', 'core/columns', 'core/column', 'core/cover' ), true ) ) {
				$before = $this->handled_blocks;
				$txt = trim( $this->blocks_to_markdown( $inner, $list_depth ) );
				if ( $txt === '' && $before === $this->handled_blocks ) {
					$txt = trim( $this->html_block_to_md( $this->block_html( $b ) ) );
				}
				if ( $txt !== '' ) {
					$out[] = $txt;
					$out[] = '';
				}
				continue;
			}

			if ( $name === 'core/media-text' ) {
				$chunks = array();
				$media  = isset( $attrs['mediaUrl'] ) ? Markdown::url_destination( $this->reference_destination( (string) $attrs['mediaUrl'] ), array( 'http', 'https' ), true ) : '';
				if ( $media !== '' ) {
					$alt      = isset( $attrs['mediaAlt'] ) ? (string) $attrs['mediaAlt'] : '';
					$chunks[] = $this->build_image_markdown( $media, $alt, '' );
				}
				$nested = trim( $this->blocks_to_markdown( $inner, $list_depth ) );
				if ( $nested !== '' ) {
					$chunks[] = $nested;
				}
				if ( ! empty( $chunks ) ) {
					$out[] = implode( "\n\n", array_filter( $chunks ) );
					$out[] = '';
				}
				continue;
			}

			if ( $name === 'core/buttons' ) {
				$txt = trim( $this->blocks_to_markdown( $inner, $list_depth ) );
				if ( $txt !== '' ) {
					$out[] = $txt;
					$out[] = '';
				}
				continue;
			}

			if ( $name === 'core/button' || $name === 'core/file' ) {
				$txt = trim( $this->html_block_to_md( $this->block_html( $b ) ) );
				if ( $txt !== '' ) {
					$out[] = $txt;
					$out[] = '';
				}
				continue;
			}

			if ( $name === 'core/embed' ) {
				$txt = $this->embed_block_to_md( $b );
				if ( $txt !== '' ) {
					$out[] = $txt;
					$out[] = '';
				}
				continue;
			}

			if ( $name === 'core/details' ) {
				$txt = $this->details_block_to_md( $b, $list_depth );
				if ( $txt !== '' ) {
					$out[] = $txt;
					$out[] = '';
				}
				continue;
			}

			if ( $name === 'core/quote' || $name === 'core/pullquote' ) {
				$html = function_exists( 'render_block' ) ? (string) render_block( $b ) : $innerHTML;
				$txt  = trim( $this->html_block_to_md( $html ) );
				if ( $txt !== '' ) {
					$out[] = $txt;
					$out[] = '';
				}
				continue;
			}

			if ( $name === 'core/code' ) {
				$code  = isset( $attrs['content'] ) ? (string) $attrs['content'] : '';
				if ( $code === '' && $innerHTML !== '' ) {
					$code = wp_strip_all_tags( $innerHTML, true );
				}
				$code  = html_entity_decode( $code, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$out[] = $this->code_fence( $code );
				$out[] = '';
				continue;
			}

			if ( $name === 'core/preformatted' || $name === 'core/verse' ) {
				$text = $this->enhanced ? html_entity_decode( wp_strip_all_tags( $innerHTML ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $this->html_inline_to_md( $innerHTML );
				if ( $text !== '' ) {
					$out[] = $this->code_fence( $text );
					$out[] = '';
				}
				continue;
			}

			if ( $name === 'core/image' ) {
				// Single image handling to reuse caption/alt parsing logic.
				$image = $this->extract_image_data_from_block( $b );
				if ( $image['url'] !== '' ) {
					$out[] = $this->build_image_markdown( $image['url'], $image['alt'], $image['caption'] );
					$out[] = '';
				}
				continue;
			}

			if ( $name === 'core/gallery' ) {
				// A gallery is a sequence of images; export each one to Markdown.
				$gallery_md = $this->gallery_blocks_to_md( $inner, $innerHTML, $b );
				if ( $gallery_md !== '' ) {
					$out[] = $gallery_md;
					$out[] = '';
				}
				continue;
			}

			if ( $name === 'core/table' ) {
				$md_table = $this->core_table_to_markdown( $b );
				if ( $md_table !== '' ) {
					$out[] = $md_table;
					$out[] = '';
				}
				continue;
			}

			if ( $name === 'core/html' || $name === 'core/freeform' ) {
				$html = function_exists( 'render_block' ) ? (string) render_block( $b ) : $innerHTML;
				if ( trim( $html ) === '' && $innerHTML !== '' ) {
					$html = $innerHTML;
				}
				$txt = trim( $this->html_block_to_md( $html ) );
				if ( $txt !== '' ) {
					$out[] = $txt;
					$out[] = '';
				}
				continue;
			}

			if ( $name === 'core/separator' || $name === 'core/spacer' ) {
				continue;
			}

			if ( $name !== '' ) {
				$html = function_exists( 'render_block' ) ? (string) render_block( $b ) : $innerHTML;
				$txt  = trim( $this->html_block_to_md( $html ) );
				if ( $txt !== '' ) {
					$out[] = $txt;
					$out[] = '';
				}
			} else {
				$txt = trim( $this->html_block_to_md( $this->enhanced && empty( $innerContent ) ? $innerHTML : implode( '', $innerContent ) ) );
				if ( $txt !== '' ) {
					$out[] = $txt;
					$out[] = '';
				}
			}
		}

		$md = implode( "\n", $out );

		return trim( $this->normalize_newlines( $md ) ) . "\n";
	}

	/**
	 * Remove scripts and styles including their non-visible text before KSES strips the tags.
	 */
	private static function visible_html( string $html ): string {
		return (string) preg_replace( '~<(script|style)\b[^>]*>.*?(?:</\1\s*>|\z)~is', '', $html );
	}

	/**
	 * Convert inline HTML to Markdown-ish text.
	 *
	 * Supports: links, code, kbd, strong/em, del/s, br.
	 *
	 * @param string $html
	 *
	 * @return string
	 */
	private function html_inline_to_md( $html ) {
		$html = wp_kses_post( self::visible_html( (string) $html ) );
		$converted = $this->enhanced_inline_to_md( $html );
		if ( $converted !== null ) {
			return $converted;
		}
		if ( $this->enhanced ) {
			$html = preg_replace_callback( '~<img\b[^>]*>~is', function ( $match ) {
				$image = $this->extract_image_data_from_html( $match[0] );
				return $this->build_image_markdown( $image['url'], $image['alt'], '' );
			}, $html );
		}

		// Protect code before replacing links or stripping HTML, also without ext-dom.
		$protected = array();
		$prefix = 'LLMF_CODE_' . hash( 'sha256', $html ) . '_';
		$html = preg_replace_callback( '~<(code|kbd)\b[^>]*>(.*?)</\1>~is', function ( $match ) use ( &$protected, $prefix ) {
			$chunks = preg_split( '~(<a\b[^>]*>.*?</a>)~is', $match[2], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
			$code = '';
			foreach ( $chunks as $chunk ) {
				if ( preg_match( '~^<a\b[^>]*href=["\']([^"\']*)["\'][^>]*>(.*?)</a>$~is', $chunk, $link ) ) {
					$label = $this->inline_code( html_entity_decode( wp_strip_all_tags( $link[2] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
					$href = $this->link_destination( $link[1] );
					$code .= $href !== '' ? '[' . $label . '](' . $href . ')' : $label;
				} else {
					$code .= $this->inline_code( html_entity_decode( wp_strip_all_tags( $chunk ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				}
			}
			$key = $prefix . count( $protected ) . '_END';
			$protected[ $key ] = $code;
			return $key;
		}, $html );

		$html = preg_replace_callback(
			'~<a[^>]+href=["\']([^"\']+)["\'][^>]*>(.*?)</a>~is',
			function ( $m ) {
				$href = $this->link_destination( (string) $m[1] );
				$text = Markdown::link_text( (string) $m[2] );
				if ( $href === '' ) {
					return $text;
				}
				return '[' . $text . '](' . $href . ')';
			},
			$html
		);

		$html = preg_replace_callback( '~<(strong|b|em|i|del|s)\b[^>]*>(.*?)</\1>~is', static function ( $match ) {
			$marker = in_array( strtolower( $match[1] ), array( 'strong', 'b' ), true ) ? '**' : ( in_array( strtolower( $match[1] ), array( 'del', 's' ), true ) ? '~~' : '*' );
			preg_match( '/^(\s*)(.*?)(\s*)$/s', $match[2], $space );
			return $space[1] . ( $space[2] !== '' ? $marker . $space[2] . $marker : '' ) . $space[3];
		}, $html );

		$html = preg_replace( '~<br\s*/?>~i', "\n", $html );

		// Preserve paragraph-like breaks when inline conversion is used on larger HTML fragments.
		$html = preg_replace( '~</p>\s*<p[^>]*>~i', "\n\n", $html );
		$html = preg_replace( '~</p>~i', "\n\n", $html );
		$html = preg_replace( '~<p[^>]*>~i', '', $html );


		$text = wp_strip_all_tags( $html );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		$text = $this->normalize_newlines( $text );
		$text = preg_replace( "/[ \t]+/", " ", $text );
		$text = preg_replace( "/\n{3,}/", "\n\n", $text );

		return strtr( trim( (string) $text ), $protected );
	}

	/** DOM values are already decoded once; keep code spans out of text normalization. */
	private function enhanced_inline_to_md( string $html ): ?string {
		$doc = $this->dom_from_html_fragment( '<body>' . $html . '</body>' );
		if ( ! $doc ) {
			return null;
		}
		$root = $doc->getElementsByTagName( 'body' )->item( 0 );
		if ( ! $root ) {
			return null;
		}
		$protected = array();
		$prefix = 'LLMF_INLINE_' . hash( 'sha256', $html ) . '_';
		$protect = function ( string $text ) use ( &$protected, $prefix ): string {
			$key = $prefix . count( $protected ) . '_END';
			$protected[ $key ] = $this->inline_code( $text );
			return $key;
		};
		$walk = function ( $node, bool $code = false ) use ( &$walk, $protect ): string {
			if ( $node instanceof \DOMText ) {
				if ( $code ) {
					$text = (string) $node->nodeValue;
					preg_match( '/^(\s*)(.*?)(\s*)$/s', $text, $space );
					return $space[1] . ( $space[2] !== '' ? $protect( $space[2] ) : '' ) . $space[3];
				}
				return (string) $node->nodeValue;
			}
			if ( ! ( $node instanceof \DOMElement ) ) {
				return '';
			}
			$tag = strtolower( $node->tagName );
			if ( $tag === 'code' || $tag === 'kbd' ) {
				if ( $node->getElementsByTagName( 'a' )->length === 0 ) {
					return $protect( (string) $node->textContent );
				}
				$text = '';
				foreach ( $node->childNodes as $child ) { $text .= $walk( $child, true ); }
				return $text;
			}
			if ( $tag === 'br' ) {
				return "\n";
			}
			if ( $this->enhanced && $tag === 'img' ) {
				return $this->build_image_markdown( (string) $node->getAttribute( 'src' ), (string) $node->getAttribute( 'alt' ), '' );
			}
			if ( $this->enhanced && ( $tag === 'audio' || $tag === 'video' ) ) {
				$urls = array( (string) $node->getAttribute( 'src' ) );
				foreach ( $node->getElementsByTagName( 'source' ) as $source ) { $urls[] = (string) $source->getAttribute( 'src' ); }
				$links = array();
				foreach ( $urls as $url ) {
					$url = Content::absolute_url( $url, $this->canonical );
					if ( $url !== '' ) {
						$label = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
						$links[] = '[' . Markdown::link_text( $label !== '' ? $label : $url ) . '](' . $url . ')';
					}
				}
				return implode( "\n", array_unique( $links ) );
			}
			$text = '';
			foreach ( $node->childNodes as $child ) {
				$text .= $walk( $child, $code );
			}
			if ( $tag === 'a' ) {
				$href = $this->link_destination( (string) $node->getAttribute( 'href' ) );
				preg_match( '/^(\s*)(.*?)(\s*)$/s', $text, $space );
				$label = str_replace( array( '[', ']' ), array( '\\[', '\\]' ), $space[2] );
				return $href === '' ? $text : $space[1] . '[' . $label . '](' . $href . ')' . $space[3];
			}
			if ( in_array( $tag, array( 'strong', 'b', 'em', 'i', 'del', 's' ), true ) ) {
				$marker = in_array( $tag, array( 'strong', 'b' ), true ) ? '**' : ( in_array( $tag, array( 'del', 's' ), true ) ? '~~' : '*' );
				preg_match( '/^(\s*)(.*?)(\s*)$/s', $text, $space );
				return $space[1] . ( $space[2] !== '' ? $marker . $space[2] . $marker : '' ) . $space[3];
			}
			return $text . ( in_array( $tag, array( 'p', 'li' ), true ) || ( $this->enhanced && $tag === 'div' ) ? "\n\n" : '' );
		};
		$text = '';
		foreach ( $root->childNodes as $child ) {
			$text .= $walk( $child );
		}
		$text = preg_replace( '/[ \t]+/', ' ', $this->normalize_newlines( $text ) );
		$text = preg_replace( '/\n{3,}/', "\n\n", $text );
		return strtr( trim( $text ), $protected );
	}

	/**
	 * Minimal escaping for Markdown.
	 *
	 * @param string $s
	 *
	 * @return string
	 */
	private function escape_md( $s ) {
		return Markdown::link_text( $s );
	}

	/**
	 * Normalize line breaks to Unix format \n.
	 *
	 * @param string $s Any string with arbitrary line breaks.
	 *
	 * @return string String with a unified \n separator.
	 */
	private function normalize_newlines( string $s ): string {
		return Markdown::normalize_newlines( $s );
	}

	/**
	 * Return rendered block HTML, falling back to stored inner HTML/content.
	 *
	 * @param array<string,mixed> $block Gutenberg block array.
	 * @return string HTML fragment.
	 */
	private function block_html( array $block ): string {
		if ( $this->enhanced ) {
			// Enhanced conversion prefers the stored HTML of this block.
			return (string) ( $block['innerHTML'] ?? '' );
		}
		$html = '';
		if ( function_exists( 'render_block' ) ) {
			$html = (string) render_block( $block );
		}

		if ( trim( $html ) === '' && isset( $block['innerHTML'] ) ) {
			$html = (string) $block['innerHTML'];
		}

		if ( trim( $html ) === '' && isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
			$chunks = array();
			foreach ( $block['innerContent'] as $chunk ) {
				if ( is_string( $chunk ) ) {
					$chunks[] = $chunk;
				}
			}
			$html = implode( '', $chunks );
		}

		return (string) $html;
	}

	/**
	 * Build a Markdown code fence that cannot be closed by code content.
	 *
	 * @param string $code Raw code.
	 * @param string $language Optional info string.
	 * @return string Markdown fenced code block.
	 */
	private function code_fence( string $code, string $language = '' ): string {
		$code = $this->enhanced ? $code : html_entity_decode( $code, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$code = $this->normalize_newlines( $code );

		$max_ticks = 2;
		if ( preg_match_all( '/`+/', $code, $matches ) ) {
			foreach ( $matches[0] as $ticks ) {
				$max_ticks = max( $max_ticks, strlen( (string) $ticks ) );
			}
		}

		$fence    = str_repeat( '`', max( 3, $max_ticks + 1 ) );
		$language = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $language );

		return $fence . $language . "\n" . ( $this->enhanced ? rtrim( $code, "\n" ) : rtrim( $code ) ) . "\n" . $fence;
	}

	/**
	 * Build an inline code span that supports literal backticks.
	 *
	 * @param string $text Raw inline code text.
	 * @return string Markdown inline code span.
	 */
	private function inline_code( string $text ): string {
		$text = $this->normalize_newlines( $text );
		$text = str_replace( "\n", ' ', $text );
		if ( $text === '' ) {
			return '';
		}

		$max_ticks = 0;
		if ( preg_match_all( '/`+/', $text, $matches ) ) {
			foreach ( $matches[0] as $ticks ) {
				$max_ticks = max( $max_ticks, strlen( (string) $ticks ) );
			}
		}

		$ticks = str_repeat( '`', max( 1, $max_ticks + 1 ) );
		if ( $max_ticks > 0 || ( trim( $text, ' ' ) !== '' && preg_match( '/^\s|\s$/', $text ) ) ) {
			return $ticks . ' ' . $text . ' ' . $ticks;
		}

		return $ticks . $text . $ticks;
	}

	/**
	 * Convert an embed block into a preserved source URL.
	 *
	 * @param array<string,mixed> $block Gutenberg block array.
	 * @return string Markdown link or fallback text.
	 */
	private function embed_block_to_md( array $block ): string {
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$url   = isset( $attrs['url'] ) ? Markdown::url_destination( $attrs['url'], array( 'http', 'https' ), false ) : '';

		if ( $url !== '' ) {
			$provider = isset( $attrs['providerNameSlug'] ) ? Markdown::plain_text_line( $attrs['providerNameSlug'] ) : '';
			$label    = $provider !== ''
				? sprintf(
					/* translators: %s: Embed provider name. */
					__( 'Embed: %s', 'llm-friendly' ),
					$provider
				)
				: __( 'Embedded content', 'llm-friendly' );
			$caption  = isset( $attrs['caption'] ) ? Markdown::plain_text_line( $this->html_inline_to_md( (string) $attrs['caption'] ) ) : '';

			return '- [' . Markdown::link_text( $label ) . '](' . $url . ')' . ( $caption !== '' ? ': ' . $caption : '' );
		}

		return trim( $this->html_block_to_md( $this->block_html( $block ) ) );
	}

	/**
	 * Convert a details block while preserving the summary as text.
	 *
	 * @param array<string,mixed> $block Gutenberg block array.
	 * @param int                 $list_depth Current list depth.
	 * @return string Markdown details content.
	 */
	private function details_block_to_md( array $block, int $list_depth ): string {
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$inner = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : array();
		$html  = $this->block_html( $block );

		$summary = isset( $attrs['summary'] ) ? Markdown::plain_text_line( $attrs['summary'] ) : '';
		if ( $summary === '' && preg_match( '~<summary[^>]*>(.*?)</summary>~is', $html, $m ) ) {
			$summary = Markdown::plain_text_line( $this->html_inline_to_md( (string) $m[1] ) );
		}

		$before = $this->handled_blocks;
		$body = trim( $this->blocks_to_markdown( $inner, $list_depth ) );
		if ( $body === '' && $html !== '' && $before === $this->handled_blocks ) {
			$html_without_summary = preg_replace( '~<summary[^>]*>.*?</summary>~is', '', $html );
			$body = trim( $this->html_block_to_md( (string) $html_without_summary ) );
		}

		$parts = array();
		if ( $summary !== '' ) {
			$parts[] = '**' . Markdown::plain_text_line( $summary ) . '**';
		}
		if ( $body !== '' ) {
			$parts[] = $body;
		}

		return trim( implode( "\n\n", $parts ) );
	}

	/**
	 * Safely parse an HTML fragment into DOM with external entities disabled.
	 *
	 * Use a restricted libxml parser without DOCTYPE/ENTITY to minimize
	 * XXE/SSRF risk when handling user blocks and Markdown overrides.
	 *
	 * @param string $html  HTML fragment without wrapping in <html>.
	 * @param int    $flags Additional libxml flags (merged with safe defaults).
	 *
	 * @return \DOMDocument|null DOM document or null on failure/disabled DOM.
	 */
	private function dom_from_html_fragment( string $html, int $flags = 0 ): ?\DOMDocument {
		if ( ! class_exists( 'DOMDocument' ) ) {
			return null;
		}

		// Remove potential DOCTYPE/ENTITY declarations so libxml does not process them.
		$safe_html = preg_replace( '/<!DOCTYPE\b[^>]*(?:\[[\s\S]*?\]\s*)?>/i', '', (string) $html );
		$safe_html = preg_replace( '/<!ENTITY\b[^>]*>/i', '', (string) $safe_html );

		$previous_libxml_errors = libxml_use_internal_errors( true );
		$doc = new \DOMDocument( '1.0', 'UTF-8' );

		$safe_flags = LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD;
		if ( defined( 'LIBXML_NONET' ) ) {
			$safe_flags |= LIBXML_NONET;
		}

		try {
			$loaded = $doc->loadHTML( '<?xml encoding="utf-8" ?>' . $safe_html, $safe_flags | $flags );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous_libxml_errors );
		}

		if ( ! $loaded ) {
			return null;
		}

		return $doc;
	}

	/**
	 * Convert list blocks (core/list -> core/list-item) to Markdown.
	 *
	 * @param array<int,mixed> $innerBlocks
	 * @param bool $ordered
	 * @param int $start
	 * @param int $depth
	 *
	 * @return string
	 */
	private function list_blocks_to_md( $innerBlocks, $ordered, $start, $depth, int $indent_width = 0 ) {
		// Use one list renderer for both Gutenberg serializations and Classic HTML.
		$tag = $ordered ? 'ol' : 'ul';
		$html = '<' . $tag . ' start="' . (int) $start . '">';
		foreach ( (array) $innerBlocks as $block ) {
			if ( is_array( $block ) ) {
				$html .= $this->stored_list_html( $block );
			}
		}
		$doc = $this->dom_from_html_fragment( $html . '</' . $tag . '>' );
		if ( $doc ) {
			return $this->dom_list_to_md( $doc->getElementsByTagName( $tag )->item( 0 ), $ordered, $depth, $indent_width );
		}

		$lines = array();
		$i     = 0;

		foreach ( (array) $innerBlocks as $b ) {
			if ( ! is_array( $b ) ) {
				continue;
			}

			$name      = isset( $b['blockName'] ) ? (string) $b['blockName'] : '';
			$inner     = isset( $b['innerBlocks'] ) && is_array( $b['innerBlocks'] ) ? $b['innerBlocks'] : array();
			$innerHTML = isset( $b['innerHTML'] ) ? (string) $b['innerHTML'] : '';

			if ( $name !== 'core/list-item' ) {
				$txt = '';
				if ( function_exists( 'render_block' ) ) {
					$txt = trim( $this->html_block_to_md( (string) render_block( $b ) ) );
				} else {
					$txt = trim( $this->html_block_to_md( $innerHTML ) );
				}
				if ( $txt !== '' ) {
					$indent  = str_repeat( ' ', $indent_width );
					$prefix  = $ordered ? ( (int) $start + $i ) . '. ' : '- ';
					$lines[] = $indent . $prefix . $txt;
					$i ++;
				}
				continue;
			}

			$itemText = trim( $this->html_inline_to_md( $innerHTML ) );

			$indent  = str_repeat( ' ', $indent_width );
			$prefix  = $ordered ? ( (int) $start + $i ) . '. ' : '- ';
			$lines[] = $indent . $prefix . str_replace( "\n", "\n" . $indent . str_repeat( ' ', strlen( $prefix ) ), $itemText );

			foreach ( $inner as $child ) {
				if ( is_array( $child ) && isset( $child['blockName'] ) && $child['blockName'] === 'core/list' ) {
					$childAttrs   = isset( $child['attrs'] ) && is_array( $child['attrs'] ) ? $child['attrs'] : array();
					$childOrdered = ! empty( $childAttrs['ordered'] );
					$childStart   = isset( $childAttrs['start'] ) ? (int) $childAttrs['start'] : 1;
					$childInner   = isset( $child['innerBlocks'] ) && is_array( $child['innerBlocks'] ) ? $child['innerBlocks'] : array();
					$nested       = $this->list_blocks_to_md( $childInner, $childOrdered, $childStart, (int) $depth + 1, $indent_width + strlen( $prefix ) );
					if ( $nested !== '' ) {
						$lines[] = $nested;
					}
				}
			}

			$i ++;
		}

		return rtrim( implode( "\n", $lines ) );
	}

	/** Reassemble static list slots without running dynamic blocks or duplicating children. */
	private function stored_list_html( array $block ): string {
		$name = $block['blockName'] ?? '';
		if ( ! in_array( $name, array( 'core/list', 'core/list-item' ), true ) ) {
			return $this->block_html( $block );
		}
		$children = $block['innerBlocks'] ?? array();
		$html = '';
		$i = 0;
		if ( ! empty( $block['innerContent'] ) ) {
			foreach ( $block['innerContent'] as $chunk ) {
				$html .= is_string( $chunk ) ? $chunk : ( isset( $children[ $i ] ) ? $this->stored_list_html( $children[ $i ++ ] ) : '' );
			}
			return $html;
		}
		$html = (string) ( $block['innerHTML'] ?? '' );
		if ( empty( $children ) ) {
			return $html;
		}
		$nested = '';
		foreach ( $children as $child ) { $nested .= $this->stored_list_html( $child ); }
		if ( $name === 'core/list-item' ) {
			return preg_match( '~</li>\s*$~i', $html ) ? preg_replace_callback( '~</li>\s*$~i', static function () use ( $nested ) { return $nested . '</li>'; }, $html ) : '<li>' . $html . $nested . '</li>';
		}
		$tag = empty( $block['attrs']['ordered'] ) ? 'ul' : 'ol';
		return '<' . $tag . ' start="' . (int) ( $block['attrs']['start'] ?? 1 ) . '">' . $nested . '</' . $tag . '>';
	}

	/**
	 * Convert block-level HTML to Markdown.
	 *
	 * Supports headings, paragraphs, blockquotes (incl. wp-block-quote),
	 * pullquotes (figure.wp-block-pullquote), pre/code, lists, and falls back to inline conversion.
	 *
	 * @param string $html
	 *
	 * @return string
	 */
	private function html_block_to_md( $html ) {
		$html = self::visible_html( (string) $html );
		if ( trim( $html ) === '' ) {
			return '';
		}

		$doc = $this->dom_from_html_fragment( '<div>' . $html . '</div>' );

		if ( ! ( $doc instanceof \DOMDocument ) ) {
			if ( preg_match_all( '~<blockquote\b[^>]*>(.*?)</blockquote>~is', $html, $m ) ) {
				$chunks = array();
				foreach ( $m[1] as $chunk ) {
					$t        = $this->html_inline_to_md( (string) $chunk );
					$chunks[] = $this->prefix_quote( $t );
				}
				$chunks = array_values( array_filter( array_map( 'trim', $chunks ) ) );
				if ( ! empty( $chunks ) ) {
					return trim( implode( "\n\n", $chunks ) );
				}
			}

			return trim( $this->html_inline_to_md( $html ) );
		}

		$root = $doc->getElementsByTagName( 'div' )->item( 0 );
		if ( ! $root ) {
			return trim( $this->html_inline_to_md( $html ) );
		}

		$parts = array();

		foreach ( $root->childNodes as $node ) {
			if ( $node->nodeType === XML_TEXT_NODE ) {
				$t = trim( (string) $node->textContent );
				if ( $t !== '' ) {
					$parts[] = $t;
				}
				continue;
			}

			if ( ! ( $node instanceof \DOMElement ) ) {
				continue;
			}

			$tag = strtolower( $node->tagName );
			if ( $this->enhanced && in_array( $tag, array( 'div', 'section', 'article' ), true ) ) {
				$parts[] = $this->html_block_to_md( $this->dom_inner_html( $node ) );
				continue;
			}
			if ( $this->enhanced && $tag === 'table' ) {
				$parts[] = $this->core_table_to_markdown( array( 'innerHTML' => $doc->saveHTML( $node ) ) );
				continue;
			}

			if ( preg_match( '~^h([1-6])$~', $tag, $mm ) ) {
				$lvl = (int) $mm[1];
				$txt = trim( $this->html_inline_to_md( $this->dom_inner_html( $node ) ) );
				if ( $txt !== '' ) {
					$parts[] = str_repeat( '#', $lvl ) . ' ' . $txt;
				}
				continue;
			}

			if ( $tag === 'p' ) {
				$txt = trim( $this->html_inline_to_md( $this->dom_inner_html( $node ) ) );
				if ( $txt !== '' ) {
					$parts[] = $txt;
				}
				continue;
			}

			if ( $tag === 'blockquote' ) {
				$q = $this->dom_blockquote_to_md( $node );
				if ( $q !== '' ) {
					$parts[] = $q;
				}
				continue;
			}

			if ( $tag === 'figure' ) {
				$fig = $this->dom_figure_to_md( $node );
				if ( $fig !== '' ) {
					$parts[] = $fig;
					continue;
				}
			}

			if ( $tag === 'pre' ) {
				$code = (string) $node->textContent;
				$code = $this->enhanced ? $code : html_entity_decode( $code, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$code = $this->enhanced ? rtrim( $code, "\n" ) : rtrim( $code );
				if ( $code !== '' ) {
					$parts[] = $this->code_fence( $code );
				}
				continue;
			}

			if ( $tag === 'ul' || $tag === 'ol' ) {
				$parts[] = $this->dom_list_to_md( $node, $tag === 'ol', 0 );
				continue;
			}

			$txt = trim( $this->html_inline_to_md( $doc->saveHTML( $node ) ) );
			if ( $txt !== '' ) {
				$parts[] = $txt;
			}
		}

		$parts = array_values( array_filter( array_map( 'trim', $parts ) ) );

		return trim( implode( "\n\n", $parts ) );
	}

	/**
	 * Prefix text as Markdown quote.
	 *
	 * @param string $text
	 *
	 * @return string
	 */
	private function prefix_quote( $text ) {
		$text  = str_replace( array( "\r\n", "\r" ), "\n", (string) $text );
		$lines = explode( "\n", $text );

		$out = array();
		foreach ( $lines as $ln ) {
			$ln    = rtrim( $ln );
			$out[] = $ln === '' ? '>' : '> ' . $ln;
		}

		return implode( "\n", $out );
	}

	/**
	 * @param \DOMNode $node
	 *
	 * @return string
	 */
	private function dom_inner_html( $node ) {
		$html = '';
		if ( ! $node || ! isset( $node->childNodes ) ) {
			return $html;
		}

		foreach ( $node->childNodes as $child ) {
			$html .= $node->ownerDocument->saveHTML( $child );
		}

		return $html;
	}

	/**
	 * Convert DOM blockquote into Markdown quote.
	 *
	 * @param \DOMElement $bq
	 *
	 * @return string
	 */
	private function dom_blockquote_to_md( $bq ) {
		if ( ! ( $bq instanceof \DOMElement ) ) {
			return '';
		}

		$paras = array();
		$body = '';
		foreach ( $bq->childNodes as $child ) {
			if ( $child instanceof \DOMElement && strtolower( $child->tagName ) === 'cite' ) {
				$t = trim( $this->html_inline_to_md( $body ) );
				if ( $t !== '' ) { $paras[] = $t; }
				$body = '';
				$t = trim( $this->html_inline_to_md( $this->dom_inner_html( $child ) ) );
				if ( $t !== '' ) {
					$paras[] = $t;
				}
			} else {
				$body .= $bq->ownerDocument->saveHTML( $child );
			}
		}
		$t = trim( $this->html_inline_to_md( $body ) );
		if ( $t !== '' ) { $paras[] = $t; }

		$text = trim( implode( "\n\n", $paras ) );
		if ( $text === '' ) {
			return '';
		}

		return $this->prefix_quote( $text );
	}

	/**
	 * Convert DOM figure (supports pullquote, image+caption).
	 *
	 * @param \DOMElement $fig
	 *
	 * @return string
	 */
	private function dom_figure_to_md( $fig ) {
		if ( ! ( $fig instanceof \DOMElement ) ) {
			return '';
		}

		$class = (string) $fig->getAttribute( 'class' );
		if ( $this->enhanced && $fig->getElementsByTagName( 'table' )->length > 0 ) {
			return $this->core_table_to_markdown( array( 'innerHTML' => $fig->ownerDocument->saveHTML( $fig ) ) );
		}
		if ( $this->enhanced && $fig->getElementsByTagName( 'img' )->length > 1 ) {
			$images = array();
			foreach ( $fig->getElementsByTagName( 'img' ) as $img ) {
				$images[] = $this->build_image_markdown( (string) $img->getAttribute( 'src' ), (string) $img->getAttribute( 'alt' ), '' );
			}
			foreach ( $fig->getElementsByTagName( 'figcaption' ) as $caption ) {
				$images[] = $this->html_inline_to_md( $this->dom_inner_html( $caption ) );
			}
			return implode( "\n\n", array_filter( $images ) );
		}

		// Pullquote: <figure class="wp-block-pullquote"><blockquote>..</blockquote><figcaption>..</figcaption></figure>
		if ( strpos( $class, 'wp-block-pullquote' ) !== false ) {
			$bq = null;
			foreach ( $fig->getElementsByTagName( 'blockquote' ) as $el ) {
				$bq = $el;
				break;
			}

			if ( $bq instanceof \DOMElement ) {
				$quote = $this->dom_blockquote_to_md( $bq );

				$cap = '';
				foreach ( $fig->getElementsByTagName( 'figcaption' ) as $fc ) {
					$cap = Markdown::plain_text_line( $this->html_inline_to_md( $this->dom_inner_html( $fc ) ) );
					break;
				}

				if ( $cap !== '' ) {
					$quote = rtrim( $quote ) . "\n> \n> — " . $cap;
				}

				return trim( $quote );
			}
		}

		// Image figure
		foreach ( $fig->getElementsByTagName( 'img' ) as $img ) {
			if ( ! ( $img instanceof \DOMElement ) ) {
				continue;
			}

			$src = Markdown::url_destination( $this->reference_destination( (string) $img->getAttribute( 'src' ) ), array( 'http', 'https' ), true );
			if ( $src === '' ) {
				continue;
			}

			$alt   = trim( (string) $img->getAttribute( 'alt' ) );
			$label = $alt !== '' ? $alt : __( 'image', 'llm-friendly' );

			$out = '![' . $this->escape_md( $label ) . '](' . $src . ')';

			foreach ( $fig->getElementsByTagName( 'figcaption' ) as $fc ) {
				$caption = preg_replace( '~<details\b[^>]*>.*?</details>~is', '', $this->dom_inner_html( $fc ) );
				$cap = Markdown::plain_text_line( $this->html_inline_to_md( $caption ) );
				if ( $cap !== '' ) {
					$out .= "\n\n" . $cap;
				}
				break;
			}

			foreach ( $fig->getElementsByTagName( 'details' ) as $details ) {
				$description = preg_replace( '~<summary\b[^>]*>.*?</summary>~is', '', $this->dom_inner_html( $details ) );
				$description = trim( $this->html_block_to_md( $description ) );
				if ( $description !== '' ) {
					$out .= "\n\n" . $description;
				}
			}

			return $out;
		}

		return '';
	}

	/**
	 * Build Markdown for an image with alt text and caption.
	 *
	 * @param string $url     Image URL.
	 * @param string $alt     Alt attribute.
	 * @param string $caption Image caption.
	 *
	 * @return string Markdown fragment with the image.
	 */
	private function build_image_markdown( string $url, string $alt, string $caption ): string {
		$url = $this->reference_destination( $url );
		$url     = Markdown::url_destination( $url, array( 'http', 'https' ), true );
		$alt     = Markdown::plain_text_line( $alt );
		$caption = Markdown::plain_text_line( $caption );

		if ( $url === '' ) {
			return '';
		}

		$label = $alt !== '' ? $alt : ( $caption !== '' ? $caption : __( 'image', 'llm-friendly' ) );
		$md    = '![' . $this->escape_md( $label ) . '](' . $url . ')';

		if ( $caption !== '' && $caption !== $alt ) {
			// Keep caption on its own line so it is not lost during parsing.
			$md .= "\n" . $caption;
		}

		return $md;
	}

	/**
	 * Extract image data from a Gutenberg core/image block or similar HTML.
	 *
	 * @param array<string,mixed> $block Block array with attrs/innerHTML keys.
	 *
	 * @return array{url:string,alt:string,caption:string} Clean image data.
	 */
	private function extract_image_data_from_block( array $block ): array {
		$attrs         = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$innerHTML     = isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';
		$innerContent  = isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ? $block['innerContent'] : array();
		$inner_html    = trim( $innerHTML );
		$rendered_html = '';

		// Pull data from attributes if WordPress stored them.
		$url     = isset( $attrs['url'] ) ? (string) $attrs['url'] : '';
		$alt     = isset( $attrs['alt'] ) ? (string) $attrs['alt'] : '';
		$caption = '';

		// Caption may be in attrs['caption'] (if saved without figure) or in figcaption.
		if ( isset( $attrs['caption'] ) && is_string( $attrs['caption'] ) ) {
			$caption = $this->html_inline_to_md( $attrs['caption'] );
		}

		if ( $caption === '' && preg_match( '~<figcaption[^>]*>(.*?)</figcaption>~is', $inner_html, $m ) ) {
			$caption = $this->html_inline_to_md( $m[1] );
		}

		// If innerHTML is empty, build HTML from innerContent.
		if ( $inner_html === '' && ! empty( $innerContent ) ) {
			$content_html = array();
			foreach ( $innerContent as $chunk ) {
				if ( is_string( $chunk ) && trim( $chunk ) !== '' ) {
					$content_html[] = $chunk;
				}
			}
			$inner_html = trim( implode( '', $content_html ) );
		}

		// On some Gutenberg versions, rendering the block yields full figure/img HTML.
		if ( function_exists( 'render_block' ) ) {
			$rendered_html = (string) render_block( $block );
		}

		// Collect HTML candidates to extract missing url/alt/caption values in order.
		$html_candidates = array_filter( array( $inner_html, $rendered_html ), function ( $val ) {
			return is_string( $val ) && trim( $val ) !== '';
		} );

		foreach ( $html_candidates as $candidate_html ) {
			$parsed = $this->extract_image_data_from_html( (string) $candidate_html, $caption );

			// Fill missing fields only when empty to avoid overwriting attribute values.
			if ( $url === '' && $parsed['url'] !== '' ) {
				$url = $parsed['url'];
			}
			if ( $alt === '' && $parsed['alt'] !== '' ) {
				$alt = $parsed['alt'];
			}
			if ( $caption === '' && $parsed['caption'] !== '' ) {
				$caption = $parsed['caption'];
			}

			// Stop parsing once all fields are collected.
			if ( $url !== '' && $alt !== '' && $caption !== '' ) {
				break;
			}
		}

		return array(
			'url'     => $url,
			'alt'     => $alt,
			'caption' => $caption,
		);
	}

	/**
	 * Safely extract image data from an HTML fragment with figure/img.
	 *
	 * @param string $html             Raw HTML with <img> or <figure>.
	 * @param string $default_caption  Caption to use if HTML provides none.
	 *
	 * @return array{url:string,alt:string,caption:string} Final src/alt/caption values.
	 */
	private function extract_image_data_from_html( string $html, string $default_caption = '' ): array {
		$clean_html = trim( $html );
		$data       = array(
			'url'     => '',
			'alt'     => '',
			'caption' => $default_caption,
		);

		if ( $clean_html === '' ) {
			return $data;
		}

		$doc = $this->dom_from_html_fragment( '<div>' . $clean_html . '</div>' );

		if ( $doc instanceof \DOMDocument ) {
			$root = $doc->getElementsByTagName( 'div' )->item( 0 );

			if ( $root ) {
				// First try figure: it can contain both alt and caption.
				$figures = $root->getElementsByTagName( 'figure' );
				if ( $figures->length > 0 ) {
					foreach ( $figures as $figure ) {
						if ( ! ( $figure instanceof \DOMElement ) ) {
							continue;
						}

						$img_nodes = $figure->getElementsByTagName( 'img' );
						if ( $img_nodes->length === 0 ) {
							continue;
						}

						$img = $img_nodes->item( 0 );
						if ( ! ( $img instanceof \DOMElement ) ) {
							continue;
						}

						$data['url'] = trim( (string) $img->getAttribute( 'src' ) );
						$data['alt'] = trim( (string) $img->getAttribute( 'alt' ) );

						$figcaptions = $figure->getElementsByTagName( 'figcaption' );
						if ( $figcaptions->length > 0 ) {
							$data['caption'] = $this->html_inline_to_md( $doc->saveHTML( $figcaptions->item( 0 ) ) );
						}

						// Found a complete data set, return it.
						return $data;
					}
				}

				// If no figure exists, look for the first img at the root level.
				$imgs = $root->getElementsByTagName( 'img' );
				if ( $imgs->length > 0 ) {
					$img = $imgs->item( 0 );
					if ( $img instanceof \DOMElement ) {
						$data['url'] = trim( (string) $img->getAttribute( 'src' ) );
						$data['alt'] = trim( (string) $img->getAttribute( 'alt' ) );
					}
				}
			}
		}

		// Basic regex fallback in case DOM is unavailable or lacks figure/img tags.
		if ( $data['url'] === '' && preg_match( '~<img[^>]+src=[\"\\\']([^\"\\\']+)[\"\\\']~i', $clean_html, $mm ) ) {
			$data['url'] = trim( (string) $mm[1] );
		}
		if ( $data['alt'] === '' && preg_match( '~<img[^>]+alt=[\"\\\']([^\"\\\']*)[\"\\\']~i', $clean_html, $mm ) ) {
			$data['alt'] = trim( (string) $mm[1] );
		}

		return $data;
	}

	/**
	 * Build Markdown for a core/gallery block by outputting each image.
	 *
	 * @param array<int,mixed> $innerBlocks Nested gallery blocks (usually core/image).
	 * @param string           $innerHTML   Raw gallery HTML for fallback parsing.
	 * @param array            $block       Original gallery block (used for render/innerContent).
	 *
	 * @return string Markdown for all gallery images.
	 */
	private function gallery_blocks_to_md( $innerBlocks, $innerHTML, array $block = array() ): string {
		$images = array();

		foreach ( (array) $innerBlocks as $child ) {
			if ( ! is_array( $child ) ) {
				continue;
			}

			if ( isset( $child['blockName'] ) && $child['blockName'] === 'core/image' ) {
				$img = $this->extract_image_data_from_block( $child );
				if ( $img['url'] !== '' ) {
					$images[] = $img;
				}
			}
		}

		if ( empty( $images ) ) {
			// HTML candidates: innerHTML, then innerContent, then rendered block.
			$html_candidates = array();

			if ( is_string( $innerHTML ) && trim( $innerHTML ) !== '' ) {
				$html_candidates[] = $innerHTML;
			}

			// If Gutenberg stored real HTML in innerContent, use it.
			if ( empty( $html_candidates ) && isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
				$content_html = array();
				foreach ( $block['innerContent'] as $chunk ) {
					if ( is_string( $chunk ) && trim( $chunk ) !== '' ) {
						$content_html[] = $chunk;
					}
				}
				$merged = trim( implode( '', $content_html ) );
				if ( $merged !== '' ) {
					$html_candidates[] = $merged;
				}
			}

			// Rendering the block can return ready HTML, useful for non-standard setups.
			if ( function_exists( 'render_block' ) && is_array( $block ) && ! empty( $block ) ) {
				$rendered = (string) render_block( $block );
				if ( trim( $rendered ) !== '' ) {
					$html_candidates[] = $rendered;
				}
			}

			foreach ( $html_candidates as $candidate_html ) {
				$images = $this->extract_images_from_gallery_html( (string) $candidate_html );
				if ( ! empty( $images ) ) {
					break;
				}
			}
		}

		$images = array_values( array_filter( $images, function ( $img ) {
			return is_array( $img ) && isset( $img['url'] ) && trim( (string) $img['url'] ) !== '';
		} ) );

		if ( empty( $images ) ) {
			return '';
		}

		// Separate each image with a blank line to keep Markdown valid.
		$chunks = array();
		foreach ( $images as $img ) {
			$chunks[] = $this->build_image_markdown(
				(string) $img['url'],
				isset( $img['alt'] ) ? (string) $img['alt'] : '',
				isset( $img['caption'] ) ? (string) $img['caption'] : ''
			);
		}

		return implode( "\n\n", array_filter( $chunks ) );
	}

	/**
	 * Parse an HTML gallery and return an array of images.
	 *
	 * @param string $html Raw gallery HTML (may contain figure or img).
	 *
	 * @return array<int,array{url:string,alt:string,caption:string}> Image list.
	 */
	private function extract_images_from_gallery_html( string $html ): array {
		$clean_html = trim( $html );
		if ( $clean_html === '' ) {
			return array();
		}

		$images = array();
		$doc    = $this->dom_from_html_fragment( '<div>' . $clean_html . '</div>' );

		if ( $doc instanceof \DOMDocument ) {
			$root = $doc->getElementsByTagName( 'div' )->item( 0 );
			if ( $root ) {
				$figures = $root->getElementsByTagName( 'figure' );
				if ( $figures->length > 0 ) {
					foreach ( $figures as $figure ) {
						if ( ! ( $figure instanceof \DOMElement ) ) {
							continue;
						}
						$images[] = $this->extract_image_data_from_html( $doc->saveHTML( $figure ) );
					}
				} else {
					$imgs = $root->getElementsByTagName( 'img' );
					foreach ( $imgs as $img ) {
						if ( ! ( $img instanceof \DOMElement ) ) {
							continue;
						}
						$images[] = array(
							'url'     => trim( (string) $img->getAttribute( 'src' ) ),
							'alt'     => trim( (string) $img->getAttribute( 'alt' ) ),
							'caption' => '',
						);
					}
				}
			}
		}

		// Simplest fallback without DOM: extract <img> tags from HTML.
		if ( empty( $images ) && preg_match_all( '~<img[^>]+src=[\"\\\']([^\"\\\']+)[\"\\\'][^>]*~i', $clean_html, $m ) ) {
			$srcs = $m[1];
			foreach ( $srcs as $src ) {
				$alt_match = '';
				if ( preg_match( '~<img[^>]+src=[\"\\\']' . preg_quote( $src, '~' ) . '[\"\\\'][^>]*alt=[\"\\\']([^\"\\\']*)[\"\\\']~i', $clean_html, $mm ) ) {
					$alt_match = (string) $mm[1];
				}
				$images[] = array(
					'url'     => trim( (string) $src ),
					'alt'     => trim( $alt_match ),
					'caption' => '',
				);
			}
		}

		return array_values( array_filter( $images, function ( $img ) {
			return is_array( $img ) && isset( $img['url'] ) && trim( (string) $img['url'] ) !== '';
		} ) );
	}

	/**
	 * Convert a DOM list to Markdown (supports nesting).
	 *
	 * @param \DOMElement $list
	 * @param bool $ordered
	 * @param int $depth
	 *
	 * @return string
	 */
	private function dom_list_to_md( $list, $ordered, $depth, int $indent_width = 0 ) {
		if ( ! ( $list instanceof \DOMElement ) ) {
			return '';
		}

		$lines = array();
		$i     = $list->hasAttribute( 'start' ) ? (int) $list->getAttribute( 'start' ) : 1;

		foreach ( $list->childNodes as $child ) {
			if ( ! ( $child instanceof \DOMElement ) ) {
				continue;
			}
			if ( strtolower( $child->tagName ) !== 'li' ) {
				continue;
			}

			$indent = str_repeat( ' ', $indent_width );
			$prefix = $ordered ? ( $i . '. ' ) : '- ';
			$continuation = $indent . str_repeat( ' ', strlen( $prefix ) );
			$buffer = '';
			$first = true;
			$flush = function () use ( &$buffer, &$first, &$lines, $indent, $prefix, $continuation ): void {
				$txt = trim( $this->html_inline_to_md( $buffer ) );
				$buffer = '';
				if ( $txt !== '' ) {
					$lines[] = ( $first ? $indent . $prefix : "\n" . $continuation ) . str_replace( "\n", "\n" . $continuation, $txt );
					$first = false;
				}
			};
			foreach ( $child->childNodes as $li_child ) {
				$t = $li_child instanceof \DOMElement ? strtolower( $li_child->tagName ) : '';
				if ( $t === 'ul' || $t === 'ol' ) {
					$flush();
					if ( $first ) { $lines[] = $indent . $prefix; $first = false; }
					$nested = $this->dom_list_to_md( $li_child, $t === 'ol', (int) $depth + 1, $indent_width + strlen( $prefix ) );
					if ( trim( $nested ) !== '' ) {
						// CommonMark only permits a list starting at 1 to interrupt a paragraph.
						if ( $t === 'ol' && $li_child->hasAttribute( 'start' ) && (int) $li_child->getAttribute( 'start' ) !== 1 ) { $lines[] = ''; }
						$lines[] = $nested;
					}
				} else {
					$buffer .= $child->ownerDocument->saveHTML( $li_child );
				}
			}
			$flush();
			if ( $first ) { $lines[] = $indent . $prefix; }

			$i ++;
		}

		return rtrim( implode( "\n", $lines ) );
	}

	private function has_table_span( string $html ): bool {
		return preg_match( '~\b(?:rowspan|colspan)\s*=\s*["\']?(?:[2-9]|[1-9][0-9]+)~i', $html ) === 1;
	}

	/**
	 * Convert core/table block to a Markdown table.
	 *
	 * @param array<string,mixed> $block
	 *
	 * @return string
	 */
	private function core_table_to_markdown( $block ) {
		$html = '';
		if ( function_exists( 'render_block' ) && ! empty( $block['blockName'] ) ) {
			$html = (string) render_block( $block );
		}
		if ( trim( $html ) === '' && isset( $block['innerHTML'] ) ) {
			$html = (string) $block['innerHTML'];
		}
		if ( trim( $html ) === '' ) {
			return '';
		}

		if ( ! preg_match( '~<table\b[^>]*>.*?</table>~is', $html, $m ) ) {
			return $this->fallback_plain_table( $html );
		}

		$table_html = $m[0];
		if ( $this->enhanced && $this->has_table_span( $table_html ) ) {
			$this->warnings[] = 'complex_table_html';
			$result = wp_kses( $this->resolved_html_references( $table_html ), array(
				'table' => array(), 'caption' => array(), 'thead' => array(), 'tbody' => array(), 'tfoot' => array(), 'tr' => array(),
				'th' => array( 'rowspan' => true, 'colspan' => true, 'scope' => true ), 'td' => array( 'rowspan' => true, 'colspan' => true ),
				'a' => array( 'href' => true ), 'strong' => array(), 'em' => array(), 'code' => array(), 'br' => array(),
			) );
			if ( preg_match( '~<figcaption\b[^>]*>(.*?)</figcaption>~is', $html, $caption ) ) {
				$result .= "\n\n" . $this->html_inline_to_md( $caption[1] );
			}
			return $result;
		}

		$doc = $this->dom_from_html_fragment( $table_html );
		if ( ! ( $doc instanceof \DOMDocument ) ) {
			return $this->fallback_plain_table( $table_html );
		}

		$xpath = new \DOMXPath( $doc );
		$table = $xpath->query( '//table' )->item( 0 );
		if ( ! $table ) {
			return '';
		}

		$rows = array();

		$thead_rows = $xpath->query( './/thead/tr', $table );
		foreach ( $thead_rows as $tr ) {
			$rows[] = $this->dom_tr_to_row( $tr );
		}

		$tbody_rows = $xpath->query( './/tbody/tr', $table );
		if ( $tbody_rows->length > 0 ) {
			foreach ( $tbody_rows as $tr ) {
				$rows[] = $this->dom_tr_to_row( $tr );
			}
		} else {
			$all_rows = $xpath->query( './/tr', $table );
			foreach ( $all_rows as $tr ) {
				if ( $tr->parentNode && $tr->parentNode->nodeName === 'thead' ) {
					continue;
				}
				$rows[] = $this->dom_tr_to_row( $tr );
			}
		}

		$rows = array_values( array_filter( $rows, function ( $r ) {
			if ( ! is_array( $r ) || empty( $r ) ) {
				return false;
			}
			foreach ( $r as $c ) {
				if ( trim( (string) $c ) !== '' ) {
					return true;
				}
			}

			return false;
		} ) );

		if ( count( $rows ) === 0 ) {
			return '';
		}

		$max_cols = 0;
		foreach ( $rows as $r ) {
			$max_cols = max( $max_cols, count( $r ) );
		}
		if ( $max_cols < 1 ) {
			return '';
		}

		foreach ( $rows as &$r ) {
			while ( count( $r ) < $max_cols ) {
				$r[] = '';
			}
		}
		unset( $r );

		$header = $rows[0];
		$body   = array_slice( $rows, 1 );

		$header_line = '| ' . implode( ' | ', array_map( array( $this, 'md_table_cell' ), $header ) ) . ' |';
		$sep_line    = '| ' . implode( ' | ', array_fill( 0, $max_cols, '---' ) ) . ' |';

		$out = array( $header_line, $sep_line );

		foreach ( $body as $r ) {
			$out[] = '| ' . implode( ' | ', array_map( array( $this, 'md_table_cell' ), $r ) ) . ' |';
		}

		$result = implode( "\n", $out );
		if ( $this->enhanced && preg_match( '~<(?:figcaption|caption)\b[^>]*>(.*?)</(?:figcaption|caption)>~is', $html, $caption ) ) {
			$result .= "\n\n" . $this->html_inline_to_md( $caption[1] );
		}
		return $result;
	}

	/**
	 * Fallback table conversion: strip tags to plain text.
	 *
	 * @param string $html
	 *
	 * @return string
	 */
	private function fallback_plain_table( $html ) {
		$text = wp_strip_all_tags( (string) $html, true );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = trim( preg_replace( "/[ \t]+/", " ", $text ) );

		return $text;
	}

	/**
	 * Convert a <tr> into a row array (supports colspan).
	 *
	 * @param \DOMNode $tr
	 *
	 * @return array<int,string>
	 */
	private function dom_tr_to_row( $tr ) {
		$cells = array();
		if ( ! $tr || ! isset( $tr->childNodes ) ) {
			return $cells;
		}

		foreach ( $tr->childNodes as $node ) {
			if ( ! ( $node instanceof \DOMElement ) ) {
				continue;
			}

			$tag = strtolower( $node->tagName );
			if ( $tag !== 'td' && $tag !== 'th' ) {
				continue;
			}

			$text = $this->enhanced ? $this->html_inline_to_md( $this->dom_inner_html( $node ) ) : (string) ( $node->textContent ? $node->textContent : '' );
			$text = $this->enhanced ? $text : html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$text = preg_replace( "/\s+/u", " ", $text );
			$text = trim( $text );

			$colspan = 1;
			if ( $node->hasAttribute( 'colspan' ) ) {
				$cs = (int) $node->getAttribute( 'colspan' );
				if ( $cs > 1 ) {
					$colspan = min( $cs, 20 );
				}
			}

			$cells[] = $text;
			for ( $i = 1; $i < $colspan; $i ++ ) {
				$cells[] = '';
			}
		}

		return $cells;
	}

	/**
	 * Get modified timestamp (GMT).
	 *
	 * @param WP_Post $post
	 *
	 * @return int
	 */
	private function post_modified_timestamp( WP_Post $post ) {
		$ts = strtotime( (string) $post->post_modified_gmt . ' GMT' );

		return $ts ? (int) $ts : time();
	}

	/**
	 * Sanitize a cell for Markdown table.
	 *
	 * @param mixed $s
	 *
	 * @return string
	 */
	public function md_table_cell( $s ) {
		$s = trim( $this->normalize_newlines( (string) $s ) );
		if ( $s === '' ) {
			return '';
		}

		$s = str_replace( '|', '\|', $s );
		$s = str_replace( "\n", ' ', $s );
		$s = preg_replace( "/\s{2,}/u", " ", $s );

		return $s;
	}

}
