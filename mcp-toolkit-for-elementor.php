<?php
/**
 * Plugin Name:       MCP Toolkit for Elementor
 * Plugin URI:        https://www.reactiot.com.au/mcp-toolkit-for-elementor
 * Description:       Exposes 31 abilities for AI agents (Claude, Cursor, Claude Code, etc.) to safely read, validate, edit, and recover Elementor pages on WordPress via the Model Context Protocol. Includes a composite Elementor push (write + cache clear + edit-mode + read-back in one call), pre-write validation that catches common authoring bugs, post snapshots with TTL-based pruning, optimistic concurrency, idempotency keys, an SSH-replacement diagnostic layer (debug log, cache control, wp-config introspection, filesystem probe, cron state, file read, mu-plugins), and an Elementor widget-catalog dump so agents can build well-formed widget JSON without trial and error. Requires WordPress 6.9+ (which ships the Abilities API in core) and an MCP server wrapper such as WordPress/mcp-adapter (recommended, https://github.com/WordPress/mcp-adapter) or Automattic/wordpress-mcp (deprecated, https://github.com/Automattic/wordpress-mcp).
 * Version:           1.9.1
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Requires Plugins:  elementor
 * Author:            React IoT
 * Author URI:        https://www.reactiot.com.au
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mcp-toolkit-for-elementor
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ============================================================
 * MCP server-level definition (instructions + prompts)
 *
 * These are NOT WordPress abilities. They are server-level fields the MCP
 * wrapper exposes to clients on connection (`instructions`) and via
 * `prompts/list` / `prompts/get`. Automattic's wordpress-mcp plugin (and
 * other wrappers built on the WordPress Abilities API) read these via
 * filter hooks. We register against the three most likely filter names so
 * the same payload is picked up regardless of which wrapper is in use.
 *
 * If your MCP wrapper does not consume these filters, expose them yourself:
 *   - $instructions = apply_filters( 'wordpress_mcp_server_instructions', '' );
 *   - $prompts      = apply_filters( 'wordpress_mcp_prompts', array() );
 * ============================================================ */

function riot_mcp_server_instructions() {
	return <<<INSTR
You are connected to a WordPress instance via the MCP Toolkit for Elementor (riot/* abilities). The following rules apply when working with Elementor page data.

When writing _elementor_data via riot/update-post-meta (or riot/update-post-meta-bulk):

1. HTML ATTRIBUTE QUOTES: All HTML attributes inside widget `html` fields MUST use single quotes (class='foo' not class="foo"). Double-quote attributes cause PHP json_decode() failure through the MCP→API→PHP escaping chain. The page renders blank with no visible error. No exceptions.

2. NEWLINES: Strip all newlines from HTML strings before encoding. A literal \\n passed inline is stored as backslash-n and renders as a visible 'n' character in the browser. Use a single-line string or collapse newlines to spaces.

3. OUTER CONTAINER PADDING: Every top-level Elementor container must include padding zeroed out: {"padding": {"unit":"px","top":"0","right":"0","bottom":"0","left":"0","isLinked":true}}. Without this, Elementor's default ~10px padding shows as white gaps between dark sections.

4. OUTER CONTAINER SETTINGS: Top-level containers must have ONLY {"content_width":"full"} plus the padding block above. Do not add flex_direction or align_items to the outer container — this causes blank page rendering.

5. AFTER EVERY _elementor_data WRITE: Always follow up with two additional writes in the same session — meta_key=_elementor_css with empty string (clears CSS cache), and meta_key=_elementor_edit_mode with "builder" (ensures Elementor renders from meta, not post_content). Prefer riot/update-post-meta-bulk to do all three in one round trip, or riot/clear-elementor-cache with ensure_edit_mode=true for the cache+mode pair.

6. VERIFY AFTER WRITING: Always read back with riot/get-post-meta to confirm what was stored before declaring success.
INSTR;
}

function riot_mcp_prompts() {
	return array(
		array(
			'name'        => 'build-elementor-page',
			'description' => 'Scaffold a correct Elementor _elementor_data JSON builder. Returns a Python helper pattern with all required safety rules applied.',
			'arguments'   => array(
				array(
					'name'        => 'post_id',
					'description' => 'The WordPress post ID to target',
					'required'    => true,
				),
				array(
					'name'        => 'page_name',
					'description' => "Human-readable name of the page being built, e.g. 'Consulting Services'",
					'required'    => false,
				),
			),
			'template'    => <<<'TPL'
Build the Elementor _elementor_data JSON for post {{post_id}}{{#page_name}} ({{page_name}}){{/page_name}} using the following Python pattern. Do not deviate from these helpers.

```python
import json, uuid, re

def uid():
    return uuid.uuid4().hex[:7]

def hw(html):
    # Strip ALL newlines — avoids \n rendering as 'n' through MCP chain
    clean = re.sub(r'\s*\n\s*', ' ', html).strip()
    return {"id": uid(), "elType": "widget", "widgetType": "html",
            "settings": {"html": clean}, "elements": []}

ZERO_PAD = {"unit": "px", "top": "0", "right": "0", "bottom": "0", "left": "0", "isLinked": True}

def section(css, *widgets):
    # Outer container: content_width + padding ONLY — no flex settings
    return {
        "id": uid(), "elType": "container",
        "settings": {"content_width": "full", "padding": ZERO_PAD},
        "elements": [{"id": uid(), "elType": "container",
            "settings": {"content_width": "full", "css_classes": css},
            "elements": list(widgets)}]
    }
```

All HTML passed to hw() MUST use single-quote attributes (class='foo' not class="foo"). After building, verify the compact JSON has zero \\n sequences before pushing.
TPL,
		),
		array(
			'name'        => 'push-elementor-page',
			'description' => 'Push Elementor page data to WordPress safely, including cache clear and mode set.',
			'arguments'   => array(
				array(
					'name'        => 'post_id',
					'description' => 'The WordPress post ID to update',
					'required'    => true,
				),
			),
			'template'    => <<<'TPL'
Push Elementor data to post {{post_id}} using this exact sequence (prefer the single-call form):

PREFERRED — one call:
- riot/update-post-meta-bulk with post_id={{post_id}} and meta = {
    "_elementor_data": <array, will be JSON-encoded server-side>,
    "_elementor_css": "",
    "_elementor_edit_mode": "builder"
  }

FALLBACK — three calls (only if bulk is unavailable):
1. riot/update-post-meta with post_id={{post_id}}, meta_key='_elementor_data', meta_value=<compact JSON string>, is_json=true
2. riot/update-post-meta with post_id={{post_id}}, meta_key='_elementor_css', meta_value=''
3. riot/update-post-meta with post_id={{post_id}}, meta_key='_elementor_edit_mode', meta_value='builder'

VERIFY: riot/get-post-meta with post_id={{post_id}}, meta_key='_elementor_data' — confirm the tree round-trips. Do not declare success until verified.
TPL,
		),
		array(
			'name'        => 'fix-blank-elementor-page',
			'description' => 'Diagnose and fix a WordPress page that renders blank or ignores Elementor data.',
			'arguments'   => array(
				array(
					'name'        => 'post_id',
					'description' => 'The WordPress post ID that is rendering incorrectly',
					'required'    => true,
				),
			),
			'template'    => <<<'TPL'
Diagnose the blank/broken Elementor page at post {{post_id}} using this sequence:

1. Read current state in one call: riot/get-post-meta with post_id={{post_id}}, meta_keys=['_elementor_edit_mode','_elementor_css','_elementor_data','_wp_page_template'].

2. Check _elementor_edit_mode: must equal 'builder'. If missing or empty, set it.

3. Check _elementor_css: if non-empty, clear via riot/clear-elementor-cache with post_id={{post_id}}.

4. Validate _elementor_data: confirm it parses as an array. If it contains literal \\n sequences inside html field values, that is the newline rendering bug — rebuild with newlines stripped.

5. Check HTML attribute quotes: scan html field values for double-quoted attributes (class=", href=", style="). If found, that is the json_decode failure bug — rebuild with single-quote attributes.

6. Check outer container settings: top-level containers must not have flex_direction or align_items. If present, remove them.

7. Test with minimal payload: if still blank, write a single-section test (just a breadcrumb widget) via riot/update-post-meta-bulk to confirm the write pipeline is working before rebuilding the full page.
TPL,
		),
	);
}

// Register against multiple plausible filter names so different MCP wrappers
// (Automattic's wordpress-mcp, alternative forks, etc.) can pick them up
// without code changes here.
foreach ( array( 'wordpress_mcp_server_instructions', 'wp_mcp_server_instructions', 'mcp_server_instructions' ) as $instr_filter ) {
	add_filter( $instr_filter, function ( $existing ) {
		$ours = riot_mcp_server_instructions();
		return $existing ? trim( $existing ) . "\n\n" . $ours : $ours;
	}, 10, 1 );
}
foreach ( array( 'wordpress_mcp_prompts', 'wp_mcp_prompts', 'mcp_prompts' ) as $prompts_filter ) {
	add_filter( $prompts_filter, function ( $existing ) {
		$existing = is_array( $existing ) ? $existing : array();
		return array_merge( $existing, riot_mcp_prompts() );
	}, 10, 1 );
}

/**
 * Parse a meta value as JSON when it looks like one, otherwise return as-is.
 *
 * MCP-facing reads should return native types whenever possible so the model
 * doesn't have to remember to re-decode strings. Used by get-post-meta and
 * the get-page meta extension.
 *
 * @param mixed $value
 * @return mixed
 */
function riot_maybe_parse_json( $value ) {
	if ( ! is_string( $value ) || '' === $value ) {
		return $value;
	}
	$first = $value[0];
	if ( '{' !== $first && '[' !== $first && '"' !== $first ) {
		return $value;
	}
	$decoded = json_decode( $value, true );
	return ( JSON_ERROR_NONE === json_last_error() ) ? $decoded : $value;
}

/**
 * Encode a value for storage in post meta in a way Elementor and other
 * raw-JSON consumers expect: JSON-encoded with wp_slash() applied.
 *
 * @param mixed $value
 * @return string
 */
function riot_meta_encode( $value ) {
	return wp_slash( wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
}

/**
 * Fire Elementor's cache-clear side effects when meta that affects rendering
 * has been touched. Safe to call when Elementor is not active.
 *
 * @param int $post_id
 */
function riot_clear_elementor_for_post( $post_id ) {
	delete_post_meta( $post_id, '_elementor_css' );
	if ( class_exists( '\\Elementor\\Plugin' ) ) {
		$elementor = \Elementor\Plugin::$instance;
		if ( isset( $elementor->files_manager ) ) {
			$elementor->files_manager->clear_cache();
		}
	}
	clean_post_cache( $post_id );
}

/* ============================================================
 * Phase 1 (v1.8) helpers — error envelope, version hashing,
 * path validation for file-read. Pure functions only; no side
 * effects beyond WP_Error construction.
 * ============================================================ */

/**
 * Build a WP_Error with an embedded recovery_hint in the error data.
 *
 * The MCP wrapper surfaces error data on the wire, so the hint reaches the
 * agent without changing the WP_Error contract. Existing callers using
 * `return new WP_Error( ... )` continue to work; the new helper just adds
 * the hint field for callers that opt in.
 *
 * @param string $code
 * @param string $message
 * @param string $hint    Concrete next-step suggestion for the agent.
 * @param array  $extra   Additional fields merged into the error data.
 * @return WP_Error
 */
function riot_error( $code, $message, $hint = '', array $extra = array() ) {
	$data = array_merge( array( 'recovery_hint' => $hint ), $extra );
	return new WP_Error( $code, $message, $data );
}

/**
 * Compute a stable version hash for a post + optional meta keys.
 *
 * Phase 1 returns this in reads; Phase 2 will accept it as expected_version
 * on writes for optimistic concurrency.
 *
 * @param int      $post_id
 * @param string[] $meta_keys  Optional. When provided, the hash incorporates
 *                              the current values of those keys, so an
 *                              external mutation that only changes meta
 *                              (e.g., _elementor_data) still invalidates.
 * @return string|null sha1 hex digest, or null if the post does not exist.
 */
function riot_version_hash_post( $post_id, array $meta_keys = array() ) {
	$post = get_post( $post_id );
	if ( ! $post ) {
		return null;
	}
	$parts = array(
		'id'   => (int) $post->ID,
		'mod'  => $post->post_modified_gmt,
		'meta' => array(),
	);
	if ( $meta_keys ) {
		foreach ( $meta_keys as $key ) {
			if ( ! is_string( $key ) || '' === $key ) {
				continue;
			}
			$parts['meta'][ $key ] = get_post_meta( $post_id, $key, true );
		}
		ksort( $parts['meta'] );
	}
	return sha1( wp_json_encode( $parts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
}

/**
 * Validate a caller-supplied file path against a strict whitelist of roots
 * inside ABSPATH. Used by riot/file-read to prevent path traversal.
 *
 * @param string $rel_path
 * @return string|WP_Error Absolute, canonical path on success.
 */
function riot_validate_safe_path( $rel_path ) {
	$rel_path = (string) $rel_path;
	if ( '' === $rel_path ) {
		return riot_error( 'empty_path', 'path is required.', 'Provide a relative path under wp-content/.' );
	}
	if ( false !== strpos( $rel_path, "\0" ) ) {
		return riot_error( 'invalid_path', 'Null byte in path.', 'Strip control characters from the path string.' );
	}
	// Reject absolute paths and parent traversal at the syntactic level.
	if ( 0 === strpos( $rel_path, '/' ) || 0 === strpos( $rel_path, '\\' ) ) {
		return riot_error( 'invalid_path', 'Absolute paths are not allowed.', 'Pass a path relative to ABSPATH, e.g. wp-content/plugins/elementor/elementor.php.' );
	}
	if ( false !== strpos( $rel_path, '..' ) ) {
		return riot_error( 'invalid_path', 'Parent-directory references are not allowed.', 'Remove .. segments from the path.' );
	}

	$abs = ABSPATH . ltrim( $rel_path, '/' );
	$real = realpath( $abs );
	if ( false === $real ) {
		return riot_error( 'not_found', 'File does not exist.', 'Use riot/list-mu-plugins or riot/get-page to confirm the file path.' );
	}

	// Confirm the resolved path is under one of the allowed roots.
	$allowed_roots = array(
		WP_CONTENT_DIR . '/plugins',
		WP_CONTENT_DIR . '/themes',
		WP_CONTENT_DIR . '/mu-plugins',
		WP_CONTENT_DIR . '/uploads',
	);
	$ok = false;
	foreach ( $allowed_roots as $root ) {
		$root_real = realpath( $root );
		if ( $root_real && 0 === strpos( $real, $root_real . DIRECTORY_SEPARATOR ) ) {
			$ok = true;
			break;
		}
	}
	if ( ! $ok ) {
		return riot_error(
			'forbidden_path',
			'Path is outside the allowed roots.',
			'Allowed roots: wp-content/plugins, wp-content/themes, wp-content/mu-plugins, wp-content/uploads.',
			array( 'allowed_roots' => array_map( function ( $p ) { return str_replace( ABSPATH, '', $p ); }, $allowed_roots ) )
		);
	}

	// Symlinks: reject if the realpath differs from the literal path.
	// realpath() already follows symlinks, so we re-check the literal exists too.
	if ( ! file_exists( $abs ) ) {
		return riot_error( 'invalid_path', 'Symlink target outside allowed roots.', 'Use a non-symlinked path.' );
	}

	return $real;
}

/* ============================================================
 * Phase 2 (v1.8) helpers — optimistic concurrency, idempotency,
 * snapshot CPT registration + prune cron, Elementor data validation.
 * ============================================================ */

/**
 * Verify the caller's expected_version matches the current hash. Returns
 * null on match (caller proceeds), WP_Error on mismatch.
 */
function riot_expected_version_check( $post_id, $expected, array $meta_keys = array() ) {
	if ( null === $expected || '' === $expected ) {
		return null;
	}
	$current = riot_version_hash_post( $post_id, $meta_keys );
	if ( $current === $expected ) {
		return null;
	}
	return riot_error(
		'version_conflict',
		'Post was modified since your last read.',
		'Re-read with riot/get-page or riot/get-post-meta, reconcile, and retry with the new version_hash.',
		array( 'current_version_hash' => $current, 'expected_version' => $expected )
	);
}

/**
 * Idempotency wrapper. If $key is non-empty and a prior result exists for
 * the (actor, key) tuple within the TTL window, returns the cached result
 * (with `_idempotency_replay=true` added) instead of running $fn.
 */
function riot_idem_wrap( $key, callable $fn ) {
	$key = (string) $key;
	if ( '' === $key ) {
		return $fn();
	}
	$actor = get_current_user_id();
	$actor_tag = $actor ? 'u' . $actor : 'a' . substr( wp_hash( (string) wp_get_session_token() ), 0, 8 );
	$cache_key = 'riot_idem_' . $actor_tag . '_' . md5( $key );
	$cached = get_transient( $cache_key );
	if ( false !== $cached ) {
		if ( is_array( $cached ) ) {
			$cached['_idempotency_replay'] = true;
		}
		return $cached;
	}
	$result = $fn();
	$ttl = (int) apply_filters( 'riot/idempotency_ttl_seconds', 300 );
	set_transient( $cache_key, $result, max( 1, $ttl ) );
	return $result;
}

/**
 * Validate a proposed _elementor_data tree against known authoring pitfalls.
 *
 * @param mixed $data  Decoded array (preferred) or JSON string.
 * @return array { ok: bool, errors: [...], warnings: [...], stats: {...} }
 */
function riot_validate_elementor_data( $data ) {
	if ( is_string( $data ) ) {
		$decoded = json_decode( $data, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			return array(
				'ok' => false,
				'errors' => array( array( 'code' => 'invalid_json', 'detail' => 'Provided string is not valid JSON.', 'json_error' => json_last_error_msg() ) ),
				'warnings' => array(),
				'stats' => array( 'elements' => 0, 'widgets' => 0, 'containers' => 0 ),
			);
		}
		$data = $decoded;
	}
	if ( ! is_array( $data ) ) {
		return array(
			'ok' => false,
			'errors' => array( array( 'code' => 'invalid_data', 'detail' => 'data must be an array (or a JSON string decoding to an array).' ) ),
			'warnings' => array(),
			'stats' => array( 'elements' => 0, 'widgets' => 0, 'containers' => 0 ),
		);
	}

	$errors = array();
	$warnings = array();
	$stats = array( 'elements' => 0, 'widgets' => 0, 'containers' => 0, 'sections' => 0, 'columns' => 0 );
	$seen_ids = array();
	$registered_widgets = null;
	if ( class_exists( '\\Elementor\\Plugin' ) ) {
		$el = \Elementor\Plugin::$instance;
		if ( isset( $el->widgets_manager ) ) {
			$registered_widgets = array_keys( $el->widgets_manager->get_widget_types() );
		}
	}

	$walk = function ( array $nodes, $depth, $is_root ) use ( &$walk, &$errors, &$warnings, &$stats, &$seen_ids, $registered_widgets ) {
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) continue;
			$stats['elements']++;
			$id = isset( $node['id'] ) ? (string) $node['id'] : '';
			$el_type = isset( $node['elType'] ) ? (string) $node['elType'] : '';
			$widget_type = isset( $node['widgetType'] ) ? (string) $node['widgetType'] : '';

			if ( '' === $id ) {
				$errors[] = array( 'code' => 'missing_element_id', 'detail' => 'Element has no id.', 'el_type' => $el_type, 'widget_type' => $widget_type );
			} elseif ( isset( $seen_ids[ $id ] ) ) {
				$errors[] = array( 'code' => 'duplicate_element_id', 'element_id' => $id, 'detail' => 'Element id appears more than once.' );
			} else {
				$seen_ids[ $id ] = true;
			}

			$key = $el_type . 's';
			if ( isset( $stats[ $key ] ) ) $stats[ $key ]++;

			$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : array();

			if ( 'widget' === $el_type && 'html' === $widget_type && isset( $settings['html'] ) && is_string( $settings['html'] ) ) {
				$html = $settings['html'];
				if ( preg_match( '/\s(class|href|style|id|src|alt|title|target|rel|data-[a-z0-9_-]+)\s*=\s*"/i', $html ) ) {
					$errors[] = array(
						'code' => 'double_quoted_html_attr',
						'element_id' => $id,
						'path' => 'settings.html',
						'detail' => "Found double-quoted attribute in widget html. Use single quotes (class='foo' not class=\"foo\") to survive the MCP→PHP escaping chain.",
					);
				}
				if ( false !== strpos( $html, "\n" ) || false !== strpos( $html, '\\n' ) ) {
					$errors[] = array(
						'code' => 'literal_newline_in_html',
						'element_id' => $id,
						'path' => 'settings.html',
						'detail' => "Literal newline (or \\n) inside widget html. Strip newlines before encoding to avoid 'n' rendering as a character.",
					);
				}
			}

			if ( 'widget' === $el_type && $registered_widgets && '' !== $widget_type && ! in_array( $widget_type, $registered_widgets, true ) ) {
				$warnings[] = array(
					'code' => 'unknown_widget_type',
					'element_id' => $id,
					'widget_type' => $widget_type,
					'detail' => 'widgetType is not registered on this site. Will render as a placeholder.',
				);
			}

			if ( $is_root && 'container' === $el_type ) {
				$padding = isset( $settings['padding'] ) ? $settings['padding'] : null;
				$is_zero_padding = false;
				if ( is_array( $padding ) ) {
					$is_zero_padding = ( '0' === (string) ( $padding['top'] ?? '' )
						&& '0' === (string) ( $padding['right'] ?? '' )
						&& '0' === (string) ( $padding['bottom'] ?? '' )
						&& '0' === (string) ( $padding['left'] ?? '' ) );
				}
				if ( ! $is_zero_padding ) {
					$warnings[] = array(
						'code' => 'outer_container_missing_zero_padding',
						'element_id' => $id,
						'path' => 'settings.padding',
						'detail' => 'Top-level container should set padding to all zeros to avoid Elementor default ~10px showing as white gaps.',
					);
				}
				if ( isset( $settings['flex_direction'] ) || isset( $settings['align_items'] ) ) {
					$warnings[] = array(
						'code' => 'outer_container_has_flex',
						'element_id' => $id,
						'detail' => 'Top-level container should not set flex_direction or align_items — this causes blank page rendering in many configurations.',
					);
				}
			}

			$children = isset( $node['elements'] ) && is_array( $node['elements'] ) ? $node['elements'] : array();
			if ( $children ) {
				$walk( $children, $depth + 1, false );
			}
		}
	};
	$walk( $data, 0, true );

	return array(
		'ok' => empty( $errors ),
		'errors' => $errors,
		'warnings' => $warnings,
		'stats' => $stats,
	);
}

/* ------------------------------------------------------------
 * Snapshot CPT registration + daily prune cron.
 * ------------------------------------------------------------ */

add_action( 'init', function () {
	register_post_type( 'riot_snapshot', array(
		'label'               => 'MCP Snapshots',
		'public'              => false,
		'publicly_queryable'  => false,
		'show_ui'             => false,
		'show_in_menu'        => false,
		'show_in_rest'        => false,
		'exclude_from_search' => true,
		'has_archive'         => false,
		'rewrite'             => false,
		'capability_type'     => 'page',
		'supports'            => array( 'title', 'editor', 'custom-fields', 'author' ),
	) );
}, 5 );

add_action( 'riot_snapshot_prune', function () {
	$q = new WP_Query( array(
		'post_type'      => 'riot_snapshot',
		'post_status'    => 'any',
		'posts_per_page' => 200,
		'meta_query'     => array(
			array(
				'key'     => '_riot_snapshot_expires_at',
				'value'   => gmdate( 'Y-m-d H:i:s' ),
				'compare' => '<',
				'type'    => 'DATETIME',
			),
		),
		'fields'         => 'ids',
		'no_found_rows'  => true,
	) );
	foreach ( $q->posts as $id ) {
		wp_delete_post( (int) $id, true );
	}
} );

register_activation_hook( __FILE__, function () {
	// Migration from v1.8 (Blynd Content Abilities): clear stale blynd_snapshot_prune
	// schedule so it doesn't keep firing after the rename. Safe to call even on
	// fresh installs — wp_clear_scheduled_hook is a no-op when nothing's scheduled.
	wp_clear_scheduled_hook( 'blynd_snapshot_prune' );

	if ( ! wp_next_scheduled( 'riot_snapshot_prune' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'riot_snapshot_prune' );
	}
} );
register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'riot_snapshot_prune' );
	// Also clear the legacy hook in case it's still scheduled.
	wp_clear_scheduled_hook( 'blynd_snapshot_prune' );
} );

function riot_snapshot_capture( $post_id, $label = '', $include_meta_keys = null, $ttl_days = 7 ) {
	$post = get_post( $post_id );
	if ( ! $post ) {
		return riot_error( 'not_found', 'Post not found.', 'Confirm post_id with riot/resolve-slug or riot/list-pages.' );
	}
	$ttl_days = max( 1, min( 90, (int) $ttl_days ) );
	$all_meta = get_post_meta( $post_id );
	$meta = array();
	if ( null === $include_meta_keys ) {
		foreach ( $all_meta as $k => $vals ) {
			$meta[ $k ] = array_map( 'maybe_unserialize', $vals );
		}
	} else {
		foreach ( (array) $include_meta_keys as $k ) {
			if ( ! is_string( $k ) || '' === $k ) continue;
			if ( isset( $all_meta[ $k ] ) ) {
				$meta[ $k ] = array_map( 'maybe_unserialize', $all_meta[ $k ] );
			}
		}
	}
	$payload = array(
		'post_fields' => array(
			'post_title'   => $post->post_title,
			'post_content' => $post->post_content,
			'post_excerpt' => $post->post_excerpt,
			'post_status'  => $post->post_status,
			'post_name'    => $post->post_name,
			'post_type'    => $post->post_type,
			'post_parent'  => (int) $post->post_parent,
			'menu_order'   => (int) $post->menu_order,
			'post_password'=> $post->post_password,
		),
		'meta' => $meta,
	);
	$payload_json = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	$size = strlen( $payload_json );
	$expires_at = gmdate( 'Y-m-d H:i:s', time() + ( $ttl_days * DAY_IN_SECONDS ) );
	$version_hash = riot_version_hash_post( $post_id, array_keys( $meta ) );

	$snap_post_id = wp_insert_post( array(
		'post_type'    => 'riot_snapshot',
		'post_status'  => 'private',
		'post_title'   => 'Snapshot of #' . $post_id . ( $label ? ' — ' . $label : '' ),
		'post_content' => wp_slash( $payload_json ),
		'post_author'  => get_current_user_id(),
	), true );
	if ( is_wp_error( $snap_post_id ) ) {
		return $snap_post_id;
	}
	update_post_meta( $snap_post_id, '_riot_snapshot_source_post_id', (int) $post_id );
	update_post_meta( $snap_post_id, '_riot_snapshot_label', (string) $label );
	update_post_meta( $snap_post_id, '_riot_snapshot_expires_at', $expires_at );
	update_post_meta( $snap_post_id, '_riot_snapshot_size_bytes', $size );
	update_post_meta( $snap_post_id, '_riot_snapshot_meta_keys_captured', array_keys( $meta ) );
	update_post_meta( $snap_post_id, '_riot_snapshot_version_hash', $version_hash );

	return array(
		'snapshot_id'           => 'snap_' . $snap_post_id,
		'post_id'               => (int) $post_id,
		'label'                 => (string) $label,
		'created_at'            => gmdate( 'c' ),
		'expires_at'            => gmdate( 'c', strtotime( $expires_at . ' UTC' ) ),
		'size_bytes'            => $size,
		'meta_keys_captured'    => count( $meta ),
		'version_hash'          => $version_hash,
		'elementor_version_hash'=> riot_elementor_version_hash( $post_id ),
	);
}

/* ============================================================
 * Phase 3 (v1.8) helpers — canonical Elementor version hash,
 * response field projection, widget catalog cache.
 * ============================================================ */

/**
 * Canonical Elementor version hash. Always computed over the same three
 * meta keys (_elementor_data, _elementor_css, _elementor_edit_mode)
 * regardless of which keys the caller requested in their read. This is
 * the hash agents should use as expected_version on Elementor-touching
 * writes — it transfers cleanly between get-page, get-post-meta,
 * elementor-push, snapshot-post, and restore-post-snapshot.
 *
 * Beta exposed only a context-coupled version_hash; this is the fix
 * found in real-world testing of v1.8.0-beta.
 *
 * @param int $post_id
 * @return string|null
 */
function riot_elementor_version_hash( $post_id ) {
	return riot_version_hash_post( $post_id, array( '_elementor_data', '_elementor_css', '_elementor_edit_mode' ) );
}

/**
 * Field projection helper for response shaping.
 *
 * - If $include is non-empty: return only the listed keys.
 * - Else if $exclude is non-empty: return all keys except the excluded.
 * - Else: return unchanged.
 *
 * Unknown keys in $include/$exclude are silently ignored.
 *
 * @param array $response
 * @param array|null $include
 * @param array|null $exclude
 * @return array
 */
function riot_project_fields( array $response, $include = null, $exclude = null ) {
	if ( is_array( $include ) && $include ) {
		$keep = array_flip( array_values( array_filter( $include, 'is_string' ) ) );
		return array_intersect_key( $response, $keep );
	}
	if ( is_array( $exclude ) && $exclude ) {
		$drop = array_flip( array_values( array_filter( $exclude, 'is_string' ) ) );
		return array_diff_key( $response, $drop );
	}
	return $response;
}

function riot_snapshot_load( $snapshot_id ) {
	if ( ! preg_match( '/^snap_(\d+)$/', (string) $snapshot_id, $m ) ) {
		return riot_error( 'invalid_snapshot_id', 'snapshot_id must look like snap_<number>.', 'Use the snapshot_id returned by riot/snapshot-post.' );
	}
	$snap_post_id = (int) $m[1];
	$snap = get_post( $snap_post_id );
	if ( ! $snap || 'riot_snapshot' !== $snap->post_type ) {
		return riot_error( 'not_found', 'Snapshot not found.', 'It may have been auto-pruned past its TTL.' );
	}
	$payload = json_decode( $snap->post_content, true );
	if ( ! is_array( $payload ) ) {
		return riot_error( 'snapshot_corrupt', 'Snapshot payload could not be decoded.', '' );
	}
	return array(
		'snap_post_id'        => $snap_post_id,
		'source_post_id'      => (int) get_post_meta( $snap_post_id, '_riot_snapshot_source_post_id', true ),
		'label'               => (string) get_post_meta( $snap_post_id, '_riot_snapshot_label', true ),
		'meta_keys_captured'  => (array) get_post_meta( $snap_post_id, '_riot_snapshot_meta_keys_captured', true ),
		'version_hash'        => (string) get_post_meta( $snap_post_id, '_riot_snapshot_version_hash', true ),
		'payload'             => $payload,
	);
}

add_action(
	'wp_abilities_api_categories_init',
	function () {
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category(
				'riot-data',
				array(
					'label'       => 'MCP Toolkit for Elementor',
					'description' => 'Read, validate, edit, snapshot, and diagnose WordPress + Elementor content from MCP-aware AI agents.',
				)
			);
		}
	}
);

add_action(
	'wp_abilities_api_init',
	function () {

		$can_read = function () {
			return current_user_can( 'edit_posts' );
		};
		$can_write = function () {
			return current_user_can( 'edit_pages' ) && current_user_can( 'edit_others_pages' );
		};
		$can_publish = function () {
			return current_user_can( 'publish_pages' );
		};

		$mcp_public = array( 'mcp' => array( 'public' => true ) );

		/* ------------------ READ ABILITIES ------------------ */

		wp_register_ability( 'riot/site-info', array(
			'label' => 'Site info',
			'description' => 'Returns the site name, tagline, URLs, active theme, and WordPress version.',
			'category' => 'riot-data',
			'input_schema'  => array( 'type' => 'object', 'properties' => new stdClass() ),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_read,
			'meta' => $mcp_public,
			'execute_callback' => function () {
				$theme = wp_get_theme();
				return array(
					'name'       => get_bloginfo( 'name' ),
					'tagline'    => get_bloginfo( 'description' ),
					'url'        => home_url(),
					'admin_url'  => admin_url(),
					'theme'      => trim( $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) ),
					'wp_version' => get_bloginfo( 'version' ),
				);
			},
		) );

		wp_register_ability( 'riot/list-pages', array(
			'label' => 'List pages',
			'description' => 'Returns published pages with id, title, slug, link, and parent.',
			'category' => 'riot-data',
			'input_schema' => array(
				'type' => 'object',
				'properties' => array(
					'per_page' => array( 'type' => 'integer', 'default' => 50 ),
				),
			),
			'output_schema' => array( 'type' => 'array' ),
			'permission_callback' => $can_read,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$per_page = isset( $input['per_page'] ) ? min( 200, max( 1, (int) $input['per_page'] ) ) : 50;
				$pages = get_pages( array(
					'number' => $per_page,
					'post_status' => 'publish',
					'sort_column' => 'menu_order,post_title',
				) );
				return array_map( function ( $p ) {
					return array(
						'id'     => (int) $p->ID,
						'title'  => $p->post_title,
						'slug'   => $p->post_name,
						'link'   => get_permalink( $p->ID ),
						'parent' => (int) $p->post_parent,
					);
				}, $pages ?: array() );
			},
		) );

		wp_register_ability( 'riot/get-page', array(
			'label' => 'Get page',
			'description' => 'Returns the full content of a page — raw editor content, rendered HTML, featured image, template, and excerpt. Pass meta_keys to also include post meta values (JSON values are parsed). Use include/exclude to project the response (exclude=["content_rendered"] alone cuts ~10× the payload on Elementor pages). The elementor_version_hash field is the canonical hash to pass as expected_version on Elementor writes — it transfers cleanly across abilities, unlike the context-coupled version_hash.',
			'category' => 'riot-data',
			'input_schema' => array(
				'type' => 'object',
				'required' => array( 'id' ),
				'properties' => array(
					'id' => array( 'type' => 'integer' ),
					'meta_keys' => array(
						'type' => 'array',
						'items' => array( 'type' => 'string' ),
						'description' => 'Optional. Post meta keys to include under "meta" in the response. JSON-shaped values are parsed.',
					),
					'include' => array(
						'type' => 'array',
						'items' => array( 'type' => 'string' ),
						'description' => 'Return only these top-level response keys. Mutually exclusive with exclude.',
					),
					'exclude' => array(
						'type' => 'array',
						'items' => array( 'type' => 'string' ),
						'description' => 'Omit these top-level response keys. content_rendered is the heaviest field on Elementor pages.',
					),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_read,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$id = (int) $input['id'];
				$post = get_post( $id );
				if ( ! $post ) {
					return new WP_Error( 'not_found', 'Page not found.', array( 'status' => 404 ) );
				}
				$include = isset( $input['include'] ) && is_array( $input['include'] ) ? $input['include'] : null;
				$exclude = isset( $input['exclude'] ) && is_array( $input['exclude'] ) ? $input['exclude'] : null;

				// Compute content_rendered lazily (it's expensive and often unwanted).
				$want_rendered = true;
				if ( $include ) {
					$want_rendered = in_array( 'content_rendered', $include, true );
				} elseif ( $exclude ) {
					$want_rendered = ! in_array( 'content_rendered', $exclude, true );
				}

				$featured = has_post_thumbnail( $post ) ? get_the_post_thumbnail_url( $post, 'large' ) : '';
				$response = array(
					'id'                    => (int) $post->ID,
					'title'                 => $post->post_title,
					'slug'                  => $post->post_name,
					'link'                  => get_permalink( $post->ID ),
					'excerpt'               => $post->post_excerpt,
					'content_raw'           => $post->post_content,
					'content_rendered'      => $want_rendered ? apply_filters( 'the_content', $post->post_content ) : null,
					'template'              => get_page_template_slug( $post->ID ),
					'featured_image'        => $featured,
				);
				$hash_keys = array();
				if ( ! empty( $input['meta_keys'] ) && is_array( $input['meta_keys'] ) ) {
					$meta = array();
					foreach ( $input['meta_keys'] as $key ) {
						if ( ! is_string( $key ) || '' === $key ) {
							continue;
						}
						$raw = get_post_meta( $id, $key, true );
						$meta[ $key ] = riot_maybe_parse_json( $raw );
						$hash_keys[]  = $key;
					}
					$response['meta'] = $meta;
				}
				$response['version_hash']           = riot_version_hash_post( $id, $hash_keys );
				$response['elementor_version_hash'] = riot_elementor_version_hash( $id );

				return riot_project_fields( $response, $include, $exclude );
			},
		) );

		wp_register_ability( 'riot/list-posts', array(
			'label' => 'List posts',
			'description' => 'Returns published posts with id, title, slug, date, and link.',
			'category' => 'riot-data',
			'input_schema' => array(
				'type' => 'object',
				'properties' => array(
					'per_page' => array( 'type' => 'integer', 'default' => 20 ),
				),
			),
			'output_schema' => array( 'type' => 'array' ),
			'permission_callback' => $can_read,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$per_page = isset( $input['per_page'] ) ? min( 100, max( 1, (int) $input['per_page'] ) ) : 20;
				$posts = get_posts( array( 'numberposts' => $per_page, 'post_status' => 'publish' ) );
				return array_map( function ( $p ) {
					return array(
						'id' => (int) $p->ID,
						'title' => $p->post_title,
						'slug' => $p->post_name,
						'date' => $p->post_date,
						'link' => get_permalink( $p->ID ),
					);
				}, $posts ?: array() );
			},
		) );

		wp_register_ability( 'riot/get-menu', array(
			'label' => 'Get navigation menu',
			'description' => 'Returns navigation menu items.',
			'category' => 'riot-data',
			'input_schema' => array(
				'type' => 'object',
				'properties' => array( 'location' => array( 'type' => 'string' ) ),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_read,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$locations = get_nav_menu_locations();
				$results = array();
				$collect = function ( $menu_id ) {
					$items = wp_get_nav_menu_items( $menu_id );
					return array_map( function ( $i ) {
						return array(
							'id' => (int) $i->ID,
							'parent' => (int) $i->menu_item_parent,
							'title' => $i->title,
							'url' => $i->url,
							'order' => (int) $i->menu_order,
						);
					}, $items ?: array() );
				};
				if ( ! empty( $input['location'] ) && isset( $locations[ $input['location'] ] ) ) {
					$results[ $input['location'] ] = $collect( $locations[ $input['location'] ] );
				} else {
					foreach ( $locations as $loc => $menu_id ) {
						$results[ $loc ] = $collect( $menu_id );
					}
				}
				return $results;
			},
		) );

		wp_register_ability( 'riot/list-media', array(
			'label' => 'List media items',
			'description' => 'Returns media library items.',
			'category' => 'riot-data',
			'input_schema' => array(
				'type' => 'object',
				'properties' => array( 'per_page' => array( 'type' => 'integer', 'default' => 50 ) ),
			),
			'output_schema' => array( 'type' => 'array' ),
			'permission_callback' => $can_read,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$per_page = isset( $input['per_page'] ) ? min( 200, max( 1, (int) $input['per_page'] ) ) : 50;
				$atts = get_posts( array(
					'post_type' => 'attachment',
					'posts_per_page' => $per_page,
					'post_status' => 'inherit',
				) );
				return array_map( function ( $a ) {
					return array(
						'id' => (int) $a->ID,
						'title' => $a->post_title,
						'alt' => get_post_meta( $a->ID, '_wp_attachment_image_alt', true ),
						'url' => wp_get_attachment_url( $a->ID ),
						'mime_type' => $a->post_mime_type,
					);
				}, $atts ?: array() );
			},
		) );

		wp_register_ability( 'riot/list-posts-by-type', array(
			'label' => 'List posts by type',
			'description' => 'List posts of any post type.',
			'category' => 'riot-data',
			'input_schema' => array(
				'type' => 'object',
				'required' => array( 'post_type' ),
				'properties' => array(
					'post_type' => array( 'type' => 'string' ),
					'per_page' => array( 'type' => 'integer', 'default' => 50 ),
					'post_status' => array( 'type' => 'string', 'default' => 'publish,draft,private' ),
				),
			),
			'output_schema' => array( 'type' => 'array' ),
			'permission_callback' => $can_read,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$per_page = isset( $input['per_page'] ) ? min( 200, max( 1, (int) $input['per_page'] ) ) : 50;
				$post_type = sanitize_key( $input['post_type'] );
				$post_status = isset( $input['post_status'] )
					? array_map( 'trim', explode( ',', $input['post_status'] ) )
					: array( 'publish', 'draft', 'private' );
				$posts = get_posts( array(
					'post_type' => $post_type,
					'posts_per_page' => $per_page,
					'post_status' => $post_status,
				) );
				return array_map( function ( $p ) {
					return array(
						'id' => (int) $p->ID,
						'title' => $p->post_title,
						'slug' => $p->post_name,
						'post_type' => $p->post_type,
						'post_status' => $p->post_status,
						'date' => $p->post_date,
						'elementor_type' => get_post_meta( $p->ID, '_elementor_template_type', true ) ?: '',
					);
				}, $posts ?: array() );
			},
		) );

		wp_register_ability( 'riot/search-all-posts', array(
			'label' => 'Search all posts',
			'description' => 'Search across post_content, _elementor_data, and menu URLs. Case-sensitive by default; pass ignore_case=true to match regardless of case.',
			'category' => 'riot-data',
			'input_schema' => array(
				'type' => 'object',
				'required' => array( 'search' ),
				'properties' => array(
					'search'      => array( 'type' => 'string' ),
					'post_types'  => array( 'type' => 'string' ),
					'ignore_case' => array( 'type' => 'boolean', 'default' => false, 'description' => 'Match case-insensitively. Default false preserves v1.7 behavior.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_read,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				global $wpdb;
				$search = (string) $input['search'];
				if ( '' === $search ) return new WP_Error( 'empty_search', 'Search string cannot be empty.' );
				$ignore_case = ! empty( $input['ignore_case'] );
				// MySQL LIKE is case-insensitive by default for *_ci collations and case-sensitive for *_bin/_cs.
				// To force case-insensitive regardless of column collation, wrap with LOWER() on both sides
				// and lowercase the needle. To force case-sensitive, prefix with BINARY.
				$cmp = $ignore_case ? 'LIKE' : 'LIKE BINARY';
				$post_types = isset( $input['post_types'] )
					? array_map( 'sanitize_key', array_map( 'trim', explode( ',', $input['post_types'] ) ) )
					: array( 'page', 'post', 'elementor_library', 'wp_block', 'nav_menu_item' );
				$placeholders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
				$content_matches = $wpdb->get_results( $wpdb->prepare(
					"SELECT ID, post_type, post_title, post_status FROM {$wpdb->posts}
					 WHERE post_type IN ($placeholders)
					   AND post_status NOT IN ('trash','auto-draft','inherit')
					   AND post_content {$cmp} %s",
					array_merge( $post_types, array( '%' . $wpdb->esc_like( $search ) . '%' ) )
				) );
				$escaped = str_replace( '/', '\\/', $search );
				$meta_matches = $wpdb->get_results( $wpdb->prepare(
					"SELECT p.ID, p.post_type, p.post_title, p.post_status FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
					 WHERE p.post_type IN ($placeholders)
					   AND p.post_status NOT IN ('trash','auto-draft','inherit')
					   AND m.meta_key = '_elementor_data'
					   AND (m.meta_value {$cmp} %s OR m.meta_value {$cmp} %s)",
					array_merge( $post_types, array( '%' . $wpdb->esc_like( $search ) . '%', '%' . $wpdb->esc_like( $escaped ) . '%' ) )
				) );
				$menu_matches = $wpdb->get_results( $wpdb->prepare(
					"SELECT p.ID, p.post_type, p.post_title, p.post_status, m.meta_value AS url FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
					 WHERE p.post_type = 'nav_menu_item'
					   AND p.post_status NOT IN ('trash','auto-draft')
					   AND m.meta_key = '_menu_item_url'
					   AND m.meta_value {$cmp} %s",
					'%' . $wpdb->esc_like( $search ) . '%'
				) );
				$results = array();
				foreach ( $content_matches as $row ) {
					$id = (int) $row->ID;
					if ( ! isset( $results[ $id ] ) ) $results[ $id ] = array( 'id' => $id, 'post_type' => $row->post_type, 'post_title' => $row->post_title, 'post_status' => $row->post_status, 'fields' => array() );
					$results[ $id ]['fields'][] = 'post_content';
				}
				foreach ( $meta_matches as $row ) {
					$id = (int) $row->ID;
					if ( ! isset( $results[ $id ] ) ) $results[ $id ] = array( 'id' => $id, 'post_type' => $row->post_type, 'post_title' => $row->post_title, 'post_status' => $row->post_status, 'fields' => array() );
					$results[ $id ]['fields'][] = '_elementor_data';
				}
				foreach ( $menu_matches as $row ) {
					$id = (int) $row->ID;
					if ( ! isset( $results[ $id ] ) ) $results[ $id ] = array( 'id' => $id, 'post_type' => $row->post_type, 'post_title' => $row->post_title, 'post_status' => $row->post_status, 'fields' => array(), 'menu_url' => $row->url );
					else $results[ $id ]['menu_url'] = $row->url;
					$results[ $id ]['fields'][] = '_menu_item_url';
				}
				$out = array();
				foreach ( $results as $entry ) {
					$entry['fields'] = array_values( array_unique( $entry['fields'] ) );
					$out[] = $entry;
				}
				return array( 'search' => $search, 'post_types' => $post_types, 'total_posts' => count( $out ), 'results' => $out );
			},
		) );

		/* ------------------ v1.7: SLUG RESOLUTION ------------------ */

		wp_register_ability( 'riot/resolve-slug', array(
			'label'       => 'Resolve slug to post',
			'description' => 'Map a URL slug or full path to a post ID. Works across all public post types (or a custom list). Returns matched=false rather than erroring when nothing is found, so callers can branch cleanly. Use this when starting a fresh session and you only know the URL, not the post ID.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'slug'       => array( 'type' => 'string', 'description' => 'Single slug to match (no path components, no slashes).' ),
					'path'       => array( 'type' => 'string', 'description' => 'Full URL path. Leading/trailing slashes are stripped. Hierarchical pages (parent/child) are resolved.' ),
					'post_types' => array( 'type' => 'string', 'description' => 'Comma-separated list of post types to search. Defaults to all public post types.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_read,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$slug = isset( $input['slug'] ) ? sanitize_title( $input['slug'] ) : '';
				$path = isset( $input['path'] ) ? trim( (string) $input['path'], '/' ) : '';
				if ( '' === $slug && '' === $path ) {
					return new WP_Error( 'missing_input', 'Provide slug or path.' );
				}
				$post_types = ! empty( $input['post_types'] )
					? array_values( array_filter( array_map( 'sanitize_key', array_map( 'trim', explode( ',', $input['post_types'] ) ) ) ) )
					: array_values( get_post_types( array( 'public' => true ) ) );

				$found = null;

				if ( '' !== $path ) {
					// Hierarchical match first — handles /parent/child/.
					$maybe = get_page_by_path( $path, OBJECT, $post_types );
					if ( $maybe instanceof WP_Post ) {
						$found = $maybe;
					} elseif ( '' === $slug ) {
						// Fall back to terminal-slug match.
						$slug = sanitize_title( basename( $path ) );
					}
				}

				if ( ! $found && '' !== $slug ) {
					$q = new WP_Query( array(
						'name'                   => $slug,
						'post_type'              => $post_types,
						'post_status'            => array( 'publish', 'draft', 'private', 'pending', 'future' ),
						'posts_per_page'         => 1,
						'no_found_rows'          => true,
						'update_post_term_cache' => false,
						'update_post_meta_cache' => false,
					) );
					if ( $q->have_posts() ) {
						$found = $q->posts[0];
					}
					wp_reset_postdata();
				}

				if ( ! $found ) {
					return array(
						'matched'    => false,
						'post_id'    => null,
						'query'      => array(
							'slug'       => $slug,
							'path'       => $path,
							'post_types' => $post_types,
						),
					);
				}

				return array(
					'matched'   => true,
					'post_id'   => (int) $found->ID,
					'post_type' => $found->post_type,
					'title'     => $found->post_title,
					'slug'      => $found->post_name,
					'link'      => get_permalink( $found->ID ),
					'status'    => $found->post_status,
				);
			},
		) );

		/* ------------------ WRITE ABILITIES ------------------ */

		wp_register_ability( 'riot/update-page-slug', array(
			'label' => 'Update page slug',
			'description' => 'Rename a page\'s URL slug.',
			'category' => 'riot-data',
			'input_schema' => array(
				'type' => 'object',
				'required' => array( 'id', 'slug' ),
				'properties' => array(
					'id' => array( 'type' => 'integer' ),
					'slug' => array( 'type' => 'string' ),
					'expected_version' => array( 'type' => 'string', 'description' => 'Optional sha1 from a prior get-page read; rejected with version_conflict if stale.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_write,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$id = (int) $input['id'];
				$post = get_post( $id );
				if ( ! $post || 'page' !== $post->post_type ) return new WP_Error( 'not_found', 'Page not found.', array( 'status' => 404 ) );
				$ver = riot_expected_version_check( $id, isset( $input['expected_version'] ) ? $input['expected_version'] : null );
				if ( is_wp_error( $ver ) ) return $ver;
				$old_slug = $post->post_name;
				$old_link = get_permalink( $id );
				$new_slug = sanitize_title( $input['slug'] );
				if ( empty( $new_slug ) ) return new WP_Error( 'invalid_slug', 'Slug sanitized to empty value.' );
				$result = wp_update_post( array( 'ID' => $id, 'post_name' => $new_slug ), true );
				if ( is_wp_error( $result ) ) return $result;
				if ( function_exists( 'flush_rewrite_rules' ) ) flush_rewrite_rules( false );
				return array(
					'id'           => $id,
					'old_slug'     => $old_slug,
					'old_link'     => $old_link,
					'new_slug'     => get_post( $id )->post_name,
					'new_link'     => get_permalink( $id ),
					'version_hash' => riot_version_hash_post( $id ),
				);
			},
		) );

		wp_register_ability( 'riot/replace-in-page', array(
			'label' => 'Replace string in page',
			'description' => 'Case-sensitive find/replace on a single post (any post type by ID).',
			'category' => 'riot-data',
			'input_schema' => array(
				'type' => 'object',
				'required' => array( 'id', 'search', 'replace' ),
				'properties' => array(
					'id' => array( 'type' => 'integer' ),
					'search' => array( 'type' => 'string' ),
					'replace' => array( 'type' => 'string' ),
					'dry_run' => array( 'type' => 'boolean', 'default' => false ),
					'expected_version' => array( 'type' => 'string', 'description' => 'Optional sha1 from a prior get-page (with _elementor_data in meta_keys); rejected with version_conflict if stale.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_write,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$id = (int) $input['id'];
				$search = (string) $input['search'];
				$replace = (string) $input['replace'];
				$dry_run = ! empty( $input['dry_run'] );
				if ( '' === $search ) return new WP_Error( 'empty_search', 'Search string cannot be empty.' );
				$post = get_post( $id );
				if ( ! $post ) return new WP_Error( 'not_found', 'Post not found.', array( 'status' => 404 ) );
				if ( ! $dry_run ) {
					$ver = riot_expected_version_check( $id, isset( $input['expected_version'] ) ? $input['expected_version'] : null, array( '_elementor_data' ) );
					if ( is_wp_error( $ver ) ) return $ver;
				}
				$counts = array( 'post_title' => 0, 'post_content' => 0, 'post_excerpt' => 0, '_elementor_data' => 0 );
				$new_title = str_replace( $search, $replace, $post->post_title, $counts['post_title'] );
				$new_content = str_replace( $search, $replace, $post->post_content, $counts['post_content'] );
				$new_excerpt = str_replace( $search, $replace, $post->post_excerpt, $counts['post_excerpt'] );
				$elementor_data = get_post_meta( $id, '_elementor_data', true );
				$new_elementor_data = is_string( $elementor_data ) ? str_replace( $search, $replace, $elementor_data, $counts['_elementor_data'] ) : $elementor_data;
				$total = array_sum( $counts );
				if ( $dry_run || 0 === $total ) {
					return array( 'id' => $id, 'dry_run' => $dry_run, 'total_matches' => $total, 'counts' => $counts, 'written' => false );
				}
				if ( $counts['post_title'] + $counts['post_content'] + $counts['post_excerpt'] > 0 ) {
					$update = array( 'ID' => $id );
					if ( $counts['post_title'] > 0 )   $update['post_title']   = $new_title;
					if ( $counts['post_content'] > 0 ) $update['post_content'] = $new_content;
					if ( $counts['post_excerpt'] > 0 ) $update['post_excerpt'] = $new_excerpt;
					$r = wp_update_post( $update, true );
					if ( is_wp_error( $r ) ) return $r;
				}
				if ( $counts['_elementor_data'] > 0 && is_string( $elementor_data ) ) {
					update_post_meta( $id, '_elementor_data', wp_slash( $new_elementor_data ) );
					riot_clear_elementor_for_post( $id );
				}
				return array( 'id' => $id, 'dry_run' => false, 'total_matches' => $total, 'counts' => $counts, 'written' => true );
			},
		) );

		/* ------------------ v1.6: GENERIC PRIMITIVES ------------------ */

		// Whitelist of options that update-option is allowed to change.
		// Site-wide settings only; nothing destructive or security-sensitive.
		$allowed_options = array(
			'blogname',
			'blogdescription',
			'page_on_front',
			'show_on_front',
			'page_for_posts',
			'default_category',
			'date_format',
			'time_format',
			'start_of_week',
			'timezone_string',
		);

		wp_register_ability( 'riot/update-post', array(
			'label'       => 'Update post',
			'description' => 'Generic post-field updater. Works on any post type by ID. Allowed fields: post_title, post_content, post_status, post_parent, post_excerpt, menu_order, post_password. Slug uses update-page-slug instead.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'id' ),
				'properties' => array(
					'id'               => array( 'type' => 'integer' ),
					'post_title'       => array( 'type' => 'string' ),
					'post_content'     => array( 'type' => 'string' ),
					'post_status'      => array( 'type' => 'string', 'description' => 'publish | draft | private | pending | trash' ),
					'post_parent'      => array( 'type' => 'integer' ),
					'post_excerpt'     => array( 'type' => 'string' ),
					'menu_order'       => array( 'type' => 'integer' ),
					'post_password'    => array( 'type' => 'string' ),
					'expected_version' => array( 'type' => 'string', 'description' => 'Optional sha1 from a prior get-page read; rejected with version_conflict if stale.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_write,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$id   = (int) $input['id'];
				$post = get_post( $id );
				if ( ! $post ) {
					return new WP_Error( 'not_found', 'Post not found.', array( 'status' => 404 ) );
				}

				$ver = riot_expected_version_check( $id, isset( $input['expected_version'] ) ? $input['expected_version'] : null );
				if ( is_wp_error( $ver ) ) return $ver;

				$allowed_fields = array( 'post_title', 'post_content', 'post_status', 'post_parent', 'post_excerpt', 'menu_order', 'post_password' );
				$update = array( 'ID' => $id );
				$changed = array();
				foreach ( $allowed_fields as $f ) {
					if ( array_key_exists( $f, $input ) ) {
						$update[ $f ] = $input[ $f ];
						$changed[]    = $f;
					}
				}

				if ( count( $changed ) === 0 ) {
					return new WP_Error( 'no_fields', 'No allowed fields supplied to update.' );
				}

				if ( isset( $update['post_status'] ) ) {
					$valid = array( 'publish', 'draft', 'private', 'pending', 'trash', 'future' );
					if ( ! in_array( $update['post_status'], $valid, true ) ) {
						return new WP_Error( 'invalid_status', 'Invalid post_status.' );
					}
				}

				// Bypass kses for content updates if present.
				$bypass = isset( $update['post_content'] );
				if ( $bypass ) kses_remove_filters();

				$r = wp_update_post( $update, true );

				if ( $bypass ) kses_init_filters();

				if ( is_wp_error( $r ) ) return $r;

				$post = get_post( $id );
				return array(
					'id'           => $id,
					'changed'      => $changed,
					'title'        => $post->post_title,
					'status'       => $post->post_status,
					'link'         => get_permalink( $id ),
					'version_hash' => riot_version_hash_post( $id ),
				);
			},
		) );

		/* ------------------ v1.7: META READS ------------------ */

		wp_register_ability( 'riot/get-post-meta', array(
			'label'       => 'Get post meta',
			'description' => 'Read post meta value(s) by ID. Pass meta_key for one value or meta_keys for many in a single call. JSON-shaped values are parsed automatically (so _elementor_data returns as an array, not an encoded string). Pass raw=true to disable parsing.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'post_id' ),
				'properties' => array(
					'post_id'   => array( 'type' => 'integer' ),
					'meta_key'  => array( 'type' => 'string', 'description' => 'Single meta key. Mutually exclusive with meta_keys.' ),
					'meta_keys' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Multiple meta keys. Returns a meta object map keyed by name.' ),
					'raw'       => array( 'type' => 'boolean', 'default' => false, 'description' => 'If true, return values exactly as stored without JSON parsing.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_read,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$post_id = (int) $input['post_id'];
				$post    = get_post( $post_id );
				if ( ! $post ) {
					return new WP_Error( 'not_found', 'Post not found.' );
				}
				$raw_mode = ! empty( $input['raw'] );

				// Bulk path.
				if ( ! empty( $input['meta_keys'] ) && is_array( $input['meta_keys'] ) ) {
					$out       = array();
					$hash_keys = array();
					foreach ( $input['meta_keys'] as $key ) {
						if ( ! is_string( $key ) || '' === $key ) {
							continue;
						}
						$raw_val      = get_post_meta( $post_id, $key, true );
						$out[ $key ] = $raw_mode ? $raw_val : riot_maybe_parse_json( $raw_val );
						$hash_keys[] = $key;
					}
					return array(
						'post_id'               => $post_id,
						'meta'                  => $out,
						'version_hash'          => riot_version_hash_post( $post_id, $hash_keys ),
						'elementor_version_hash'=> riot_elementor_version_hash( $post_id ),
					);
				}

				// Single-key path.
				$key = isset( $input['meta_key'] ) ? sanitize_text_field( $input['meta_key'] ) : '';
				if ( '' === $key ) {
					return riot_error( 'empty_key', 'Provide meta_key or meta_keys.', 'Pass meta_key for one value or meta_keys (array) for many in a single call.' );
				}
				$raw_val = get_post_meta( $post_id, $key, true );
				$value   = $raw_mode ? $raw_val : riot_maybe_parse_json( $raw_val );
				$is_json = ! $raw_mode && is_string( $raw_val ) && $value !== $raw_val;
				return array(
					'post_id'               => $post_id,
					'meta_key'              => $key,
					'meta_value'            => $value,
					'is_json'               => $is_json,
					'exists'                => '' !== $raw_val && null !== $raw_val,
					'version_hash'          => riot_version_hash_post( $post_id, array( $key ) ),
					'elementor_version_hash'=> riot_elementor_version_hash( $post_id ),
				);
			},
		) );

		/* ------------------ META WRITES ------------------ */

		wp_register_ability( 'riot/update-post-meta', array(
			'label'       => 'Update post meta',
			'description' => 'Set or delete a post meta value on any post by ID. Set value=null to delete the key. Covers Elementor data, page templates, ACF fields, anything custom. For multiple keys in one call use update-post-meta-bulk.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'post_id', 'meta_key' ),
				'properties' => array(
					'post_id'    => array( 'type' => 'integer' ),
					'meta_key'   => array( 'type' => 'string' ),
					'meta_value' => array(
						'description' => "The value to store. Behaviour varies by meta_key:\n\n- _elementor_data: Must be a compact JSON string (no pretty-printing). HTML inside widget `html` fields must use single-quote attributes only. No literal newlines inside HTML strings. Outer containers must have padding zeroed and must not include flex_direction or align_items.\n\n- _elementor_css: Pass empty string \"\" to invalidate Elementor's CSS cache. Required after every _elementor_data write (or use riot/clear-elementor-cache).\n\n- _elementor_edit_mode: Pass \"builder\" to ensure Elementor renders from _elementor_data. If missing or empty, WordPress serves post_content instead.\n\n- _wp_page_template: Use \"default\" for standard theme + Elementor, \"elementor_canvas\" for Elementor-only (no header/footer).\n\n- Other keys: string, number, boolean, or null to delete the key. Arrays/objects are serialized.",
					),
					'is_json'    => array( 'type' => 'boolean', 'description' => 'If true, meta_value is treated as a JSON string and the raw JSON is stored as-is (useful for _elementor_data). For native array/object writes prefer riot/update-post-meta-bulk.', 'default' => false ),
					'expected_version' => array( 'type' => 'string', 'description' => 'Optional sha1 from a prior get-post-meta read; rejected with version_conflict if stale.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_write,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$post_id  = (int) $input['post_id'];
				$key      = sanitize_text_field( $input['meta_key'] );
				$is_json  = ! empty( $input['is_json'] );

				if ( $key === '' ) return new WP_Error( 'empty_key', 'meta_key cannot be empty.' );

				$post = get_post( $post_id );
				if ( ! $post ) return new WP_Error( 'not_found', 'Post not found.' );

				$ver = riot_expected_version_check( $post_id, isset( $input['expected_version'] ) ? $input['expected_version'] : null, array( $key ) );
				if ( is_wp_error( $ver ) ) return $ver;

				$old = get_post_meta( $post_id, $key, true );

				if ( ! array_key_exists( 'meta_value', $input ) || $input['meta_value'] === null ) {
					$deleted = delete_post_meta( $post_id, $key );
					return array(
						'post_id'             => $post_id,
						'meta_key'            => $key,
						'action'              => 'delete',
						'deleted'             => (bool) $deleted,
						'previous_value_type' => gettype( $old ),
						'version_hash'        => riot_version_hash_post( $post_id, array( $key ) ),
					);
				}

				$value = $input['meta_value'];
				if ( $is_json && is_string( $value ) ) {
					// Store raw JSON string with WordPress slashing.
					update_post_meta( $post_id, $key, wp_slash( $value ) );
				} else {
					update_post_meta( $post_id, $key, $value );
				}

				// Clear Elementor cache if this is Elementor data.
				if ( $key === '_elementor_data' ) {
					riot_clear_elementor_for_post( $post_id );
				} else {
					clean_post_cache( $post_id );
				}

				$stored = get_post_meta( $post_id, $key, true );
				return array(
					'post_id'      => $post_id,
					'meta_key'     => $key,
					'action'       => 'update',
					'is_json'      => $is_json,
					'stored_value' => $is_json ? $stored : ( is_string( $stored ) ? riot_maybe_parse_json( $stored ) : $stored ),
					'version_hash' => riot_version_hash_post( $post_id, array( $key ) ),
				);
			},
		) );

		wp_register_ability( 'riot/update-post-meta-bulk', array(
			'label'       => 'Update post meta (bulk)',
			'description' => 'Set or delete multiple post meta values in a single call. Pass null to delete a key. Array/object values are JSON-encoded with wp_slash (correct for _elementor_data). Per-key failures are reported in "failed" without aborting the rest. Use this to write _elementor_data + _elementor_css + _elementor_edit_mode atomically.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'post_id', 'meta' ),
				'properties' => array(
					'post_id'          => array( 'type' => 'integer' ),
					'meta'             => array( 'type' => 'object', 'description' => 'Object of { meta_key: value }. value=null deletes the key. Arrays/objects are JSON-encoded server-side; strings/scalars are stored as-is.' ),
					'expected_version' => array( 'type' => 'string', 'description' => 'Optional sha1 from a prior get-post-meta read covering the same keys; rejected with version_conflict if stale.' ),
					'idempotency_key'  => array( 'type' => 'string', 'description' => 'Replay protection within 5 min.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_write,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$idem = isset( $input['idempotency_key'] ) ? (string) $input['idempotency_key'] : '';
				return riot_idem_wrap( $idem, function () use ( $input ) {
					$post_id = (int) $input['post_id'];
					$post    = get_post( $post_id );
					if ( ! $post ) return new WP_Error( 'not_found', 'Post not found.' );
					if ( empty( $input['meta'] ) || ! is_array( $input['meta'] ) ) {
						return new WP_Error( 'no_meta', 'meta must be a non-empty object.' );
					}

					$ver = riot_expected_version_check( $post_id, isset( $input['expected_version'] ) ? $input['expected_version'] : null, array_keys( (array) $input['meta'] ) );
					if ( is_wp_error( $ver ) ) return $ver;

				$updated           = array();
				$deleted           = array();
				$failed            = array();
				$touched_elementor = false;

				foreach ( $input['meta'] as $key => $value ) {
					if ( ! is_string( $key ) || '' === $key ) {
						$failed[] = array( 'key' => (string) $key, 'reason' => 'invalid_key' );
						continue;
					}
					try {
						if ( null === $value ) {
							delete_post_meta( $post_id, $key );
							$deleted[] = $key;
						} elseif ( is_array( $value ) || is_object( $value ) ) {
							update_post_meta( $post_id, $key, riot_meta_encode( $value ) );
							$updated[] = $key;
						} else {
							update_post_meta( $post_id, $key, $value );
							$updated[] = $key;
						}
						if ( in_array( $key, array( '_elementor_data', '_elementor_css', '_elementor_edit_mode' ), true ) ) {
							$touched_elementor = true;
						}
					} catch ( Throwable $e ) {
						$failed[] = array( 'key' => $key, 'reason' => $e->getMessage() );
					}
				}

				if ( $touched_elementor ) {
					riot_clear_elementor_for_post( $post_id );
				} else {
					clean_post_cache( $post_id );
				}

					return array(
						'post_id'      => $post_id,
						'updated'      => $updated,
						'deleted'      => $deleted,
						'failed'       => $failed,
						'version_hash' => riot_version_hash_post( $post_id, array_keys( (array) $input['meta'] ) ),
					);
				} );
			},
		) );

		/* ------------------ v1.7: ELEMENTOR CACHE ------------------ */

		wp_register_ability( 'riot/clear-elementor-cache', array(
			'label'       => 'Clear Elementor cache',
			'description' => 'Clear Elementor\'s generated CSS cache for a single post or site-wide. Pass scope="post" with a post_id, scope="all" to flush every post, or scope="global" to also clear the global kit CSS via Elementor\'s files manager. Optionally re-asserts _elementor_edit_mode="builder" so the page renders from _elementor_data, not post_content.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'post_id'          => array( 'type' => 'integer', 'description' => 'Target a single post. Required when scope=post; ignored otherwise.' ),
					'scope'            => array( 'type' => 'string', 'description' => '"post" (per-post), "all" (every post), or "global" (also flush Elementor\'s files manager). Defaults to "post" when post_id is given, else "all".' ),
					'ensure_edit_mode' => array( 'type' => 'boolean', 'default' => false, 'description' => 'When scope=post: also set _elementor_edit_mode="builder". Useful when a page is rendering from post_content instead of _elementor_data.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_write,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$post_id          = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
				$scope            = isset( $input['scope'] ) && '' !== $input['scope'] ? sanitize_key( $input['scope'] ) : ( $post_id ? 'post' : 'all' );
				$ensure_edit_mode = ! empty( $input['ensure_edit_mode'] );

				$cleared       = array();
				$touched_posts = array();

				if ( 'post' === $scope ) {
					if ( ! $post_id ) return new WP_Error( 'missing_post_id', 'scope=post requires post_id.' );
					$post = get_post( $post_id );
					if ( ! $post ) return new WP_Error( 'not_found', 'Post not found.' );

					delete_post_meta( $post_id, '_elementor_css' );
					$cleared[]       = '_elementor_css';
					$touched_posts[] = $post_id;

					if ( $ensure_edit_mode ) {
						update_post_meta( $post_id, '_elementor_edit_mode', 'builder' );
						$cleared[] = '_elementor_edit_mode:builder';
					}

					clean_post_cache( $post_id );
				} elseif ( 'all' === $scope || 'global' === $scope ) {
					global $wpdb;
					$rows_affected = $wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_elementor_css' ) );
					$cleared[] = '_elementor_css:all_posts (' . (int) $rows_affected . ' rows)';

					delete_transient( 'elementor_css' );
					$cleared[] = 'transient:elementor_css';

					if ( 'global' === $scope && class_exists( '\\Elementor\\Plugin' ) ) {
						$elementor = \Elementor\Plugin::$instance;
						if ( isset( $elementor->files_manager ) ) {
							$elementor->files_manager->clear_cache();
							$cleared[] = 'files_manager:cleared';
						}
					}
				} else {
					return new WP_Error( 'invalid_scope', 'scope must be one of: post, all, global.' );
				}

				return array(
					'scope'         => $scope,
					'post_id'       => $post_id ?: null,
					'cleared'       => $cleared,
					'touched_posts' => $touched_posts,
				);
			},
		) );

		/* ------------------ v1.8 PHASE 1: SSH-REPLACEMENT LAYER ------------------ */

		$can_admin = function () {
			return current_user_can( 'manage_options' );
		};

		wp_register_ability( 'riot/read-debug-log', array(
			'label'       => 'Read debug log',
			'description' => 'Read the tail of wp-content/debug.log with safety caps and filters. Returns whether logging is enabled and the log file path so the agent can diagnose silent failures without SSH. Pass since_timestamp to read only new entries.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'lines'           => array( 'type' => 'integer', 'default' => 200, 'description' => 'Last N lines (cap 5000).' ),
					'since_timestamp' => array( 'type' => 'string', 'description' => 'ISO 8601. Only entries after this time.' ),
					'level'           => array( 'type' => 'string', 'description' => 'error | warning | notice | deprecated | strict | all (default all).' ),
					'match'           => array( 'type' => 'string', 'description' => 'Case-insensitive substring filter.' ),
					'max_bytes'       => array( 'type' => 'integer', 'default' => 524288, 'description' => 'Hard response payload cap (default 512KB).' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_admin,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$log_enabled = defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG;
				if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) ) {
					$log_path = WP_DEBUG_LOG;
				} else {
					$log_path = WP_CONTENT_DIR . '/debug.log';
				}
				$exists   = file_exists( $log_path );
				$size     = $exists ? filesize( $log_path ) : 0;
				$writable = $exists ? is_writable( $log_path ) : is_writable( dirname( $log_path ) );

				if ( ! $log_enabled ) {
					return riot_error(
						'debug_log_disabled',
						'WP_DEBUG_LOG is not enabled.',
						"Set define('WP_DEBUG_LOG', true); in wp-config.php (and define('WP_DEBUG', true);) to capture logs.",
						array( 'log_path_expected' => $log_path )
					);
				}
				if ( ! $exists ) {
					return array(
						'log_enabled'    => true,
						'log_path'       => $log_path,
						'log_writable'   => $writable,
						'log_size_bytes' => 0,
						'lines_returned' => 0,
						'lines_truncated'=> false,
						'entries'        => array(),
					);
				}

				$lines     = isset( $input['lines'] ) ? min( 5000, max( 1, (int) $input['lines'] ) ) : 200;
				$max_bytes = isset( $input['max_bytes'] ) ? max( 1024, (int) $input['max_bytes'] ) : 524288;
				$level     = isset( $input['level'] ) ? strtolower( (string) $input['level'] ) : 'all';
				$match     = isset( $input['match'] ) ? strtolower( (string) $input['match'] ) : '';
				$since     = isset( $input['since_timestamp'] ) ? strtotime( (string) $input['since_timestamp'] ) : 0;

				// Read tail efficiently: open in binary, seek from end, fall back to file() for small logs.
				$buf = '';
				$fh  = @fopen( $log_path, 'rb' );
				if ( ! $fh ) {
					return riot_error( 'log_unreadable', 'debug.log exists but is not readable.', 'Check filesystem permissions on wp-content/debug.log.' );
				}
				fseek( $fh, 0, SEEK_END );
				$pos = ftell( $fh );
				$chunk = 8192;
				$lines_found = 0;
				while ( $pos > 0 && $lines_found <= $lines && strlen( $buf ) < $max_bytes ) {
					$read = min( $chunk, $pos );
					$pos -= $read;
					fseek( $fh, $pos );
					$buf = fread( $fh, $read ) . $buf;
					$lines_found = substr_count( $buf, "\n" );
				}
				fclose( $fh );

				$all_lines = preg_split( "/\r?\n/", trim( $buf ) );
				$all_lines = array_slice( $all_lines, -$lines );

				$entries = array();
				foreach ( $all_lines as $line ) {
					if ( '' === $line ) continue;
					// Parse: [25-May-2026 14:02:11 UTC] PHP Notice: ... | freeform otherwise.
					$ts = null; $lvl = ''; $msg = $line;
					if ( preg_match( '/^\[([^\]]+)\]\s*(PHP\s+(?:Notice|Warning|Fatal\s+error|Parse\s+error|Deprecated|Strict|Recoverable\s+fatal\s+error)?)?:?\s*(.*)$/i', $line, $m ) ) {
						$ts  = strtotime( $m[1] ) ?: null;
						$lvl = trim( $m[2] );
						$msg = $m[3];
					}
					if ( $since && $ts && $ts < $since ) continue;
					if ( 'all' !== $level && '' !== $lvl && false === stripos( $lvl, $level ) ) continue;
					if ( '' !== $match && false === stripos( $msg, $match ) ) continue;
					$entries[] = array(
						'timestamp' => $ts ? gmdate( 'c', $ts ) : null,
						'level'     => $lvl,
						'message'   => $msg,
					);
				}

				return array(
					'log_enabled'    => true,
					'log_path'       => $log_path,
					'log_writable'   => $writable,
					'log_size_bytes' => (int) $size,
					'lines_returned' => count( $entries ),
					'lines_truncated'=> strlen( $buf ) >= $max_bytes,
					'entries'        => $entries,
				);
			},
		) );

		wp_register_ability( 'riot/clear-cache', array(
			'label'       => 'Clear caches',
			'description' => 'Invalidate one or more cache layers in a single call. Layers: object, transients (with optional prefix), opcache (PHP bytecode), elementor (CSS files + global kit), theme, rewrite_rules. Pass ["all"] for everything. Use after plugin installs or schema changes to ensure new code is picked up.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'layers'          => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'object | transients | opcache | elementor | theme | rewrite_rules | all.' ),
					'transient_prefix'=> array( 'type' => 'string', 'description' => 'When transients is in layers, only flush transients whose name starts with this prefix.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_admin,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$requested = isset( $input['layers'] ) && is_array( $input['layers'] ) ? $input['layers'] : array( 'object', 'transients', 'elementor' );
				if ( in_array( 'all', $requested, true ) ) {
					$requested = array( 'object', 'transients', 'opcache', 'elementor', 'theme', 'rewrite_rules' );
				}
				$prefix  = isset( $input['transient_prefix'] ) ? (string) $input['transient_prefix'] : '';
				$cleared = array();
				$skipped = array();

				foreach ( array_unique( $requested ) as $layer ) {
					switch ( $layer ) {
						case 'object':
							wp_cache_flush();
							$cleared[] = array( 'layer' => 'object', 'ok' => true );
							break;
						case 'transients':
							global $wpdb;
							if ( '' !== $prefix ) {
								$like = $wpdb->esc_like( '_transient_' . $prefix ) . '%';
								$site_like = $wpdb->esc_like( '_site_transient_' . $prefix ) . '%';
								$n1 = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
								$n2 = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $site_like ) );
								$cleared[] = array( 'layer' => 'transients', 'ok' => true, 'count' => (int) $n1 + (int) $n2, 'prefix' => $prefix );
							} else {
								$n1 = $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_transient\\_timeout\\_%'" );
								$n2 = $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_site\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_timeout\\_%'" );
								$cleared[] = array( 'layer' => 'transients', 'ok' => true, 'count' => (int) $n1 + (int) $n2 );
							}
							break;
						case 'opcache':
							if ( function_exists( 'opcache_reset' ) && function_exists( 'opcache_get_status' ) ) {
								$status = @opcache_get_status( false );
								$before = is_array( $status ) && isset( $status['opcache_statistics']['num_cached_scripts'] ) ? (int) $status['opcache_statistics']['num_cached_scripts'] : null;
								$ok = @opcache_reset();
								$cleared[] = array( 'layer' => 'opcache', 'ok' => (bool) $ok, 'files_invalidated' => $before );
							} else {
								$skipped[] = array( 'layer' => 'opcache', 'reason' => 'opcache_not_available' );
							}
							break;
						case 'elementor':
							if ( class_exists( '\\Elementor\\Plugin' ) ) {
								$el = \Elementor\Plugin::$instance;
								if ( isset( $el->files_manager ) ) {
									$el->files_manager->clear_cache();
									$cleared[] = array( 'layer' => 'elementor', 'ok' => true );
								} else {
									$skipped[] = array( 'layer' => 'elementor', 'reason' => 'files_manager_unavailable' );
								}
							} else {
								$skipped[] = array( 'layer' => 'elementor', 'reason' => 'elementor_not_active' );
							}
							break;
						case 'theme':
							if ( function_exists( 'wp_clean_themes_cache' ) ) {
								wp_clean_themes_cache( true );
								$cleared[] = array( 'layer' => 'theme', 'ok' => true );
							} else {
								$skipped[] = array( 'layer' => 'theme', 'reason' => 'not_available' );
							}
							break;
						case 'rewrite_rules':
							flush_rewrite_rules( false );
							$cleared[] = array( 'layer' => 'rewrite_rules', 'ok' => true );
							break;
						default:
							$skipped[] = array( 'layer' => $layer, 'reason' => 'unknown_layer' );
					}
				}

				return array( 'cleared' => $cleared, 'skipped' => $skipped );
			},
		) );

		wp_register_ability( 'riot/get-wp-config-state', array(
			'label'       => 'Get WP / PHP config state',
			'description' => 'Return whitelisted constants and runtime state: PHP version + memory + extensions, WP version + URLs, debug/cache/cron/filesystem constants, opcache stats. Never exposes DB credentials, auth keys, salts, or API keys. Use to diagnose why an ability is failing without being able to inspect wp-config.php directly.',
			'category'    => 'riot-data',
			'input_schema' => array( 'type' => 'object', 'properties' => new stdClass() ),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_admin,
			'meta' => $mcp_public,
			'execute_callback' => function () {
				$exts = array();
				foreach ( array( 'zip', 'imagick', 'gd', 'curl', 'mbstring', 'mysqli', 'pdo_mysql', 'intl', 'simplexml' ) as $ext ) {
					$exts[ $ext ] = extension_loaded( $ext );
				}
				// opcache is a Zend extension, not a regular PHP extension —
				// extension_loaded('opcache') returns false even when it's active.
				// Detect via the function instead.
				$exts['opcache'] = function_exists( 'opcache_get_status' );
				$opcache = array( 'enabled' => false );
				if ( function_exists( 'opcache_get_status' ) ) {
					$s = @opcache_get_status( false );
					if ( is_array( $s ) ) {
						$opcache['enabled']           = ! empty( $s['opcache_enabled'] );
						$opcache['memory_usage_pct']  = isset( $s['memory_usage']['used_memory'], $s['memory_usage']['free_memory'] )
							? round( $s['memory_usage']['used_memory'] / max( 1, $s['memory_usage']['used_memory'] + $s['memory_usage']['free_memory'] ) * 100, 2 )
							: null;
						$opcache['hit_rate_pct']      = isset( $s['opcache_statistics']['opcache_hit_rate'] ) ? round( (float) $s['opcache_statistics']['opcache_hit_rate'], 2 ) : null;
						$opcache['cached_scripts']    = isset( $s['opcache_statistics']['num_cached_scripts'] ) ? (int) $s['opcache_statistics']['num_cached_scripts'] : null;
					}
				}

				$constants = array();
				foreach ( array(
					'WP_DEBUG', 'WP_DEBUG_LOG', 'WP_DEBUG_DISPLAY', 'WP_CACHE',
					'DISABLE_WP_CRON', 'FS_METHOD', 'WP_AUTO_UPDATE_CORE',
					'WP_MEMORY_LIMIT', 'WP_MAX_MEMORY_LIMIT',
					'DISALLOW_FILE_MODS', 'DISALLOW_FILE_EDIT',
				) as $c ) {
					$constants[ $c ] = defined( $c ) ? constant( $c ) : null;
				}

				return array(
					'php' => array(
						'version'              => PHP_VERSION,
						'memory_limit'         => ini_get( 'memory_limit' ),
						'max_execution_time'   => (int) ini_get( 'max_execution_time' ),
						'post_max_size'        => ini_get( 'post_max_size' ),
						'upload_max_filesize'  => ini_get( 'upload_max_filesize' ),
						'extensions'           => $exts,
					),
					'wp' => array(
						'version'      => get_bloginfo( 'version' ),
						'is_multisite' => is_multisite(),
						'site_url'     => site_url(),
						'home_url'     => home_url(),
					),
					'constants' => $constants,
					'opcache'   => $opcache,
				);
			},
		) );

		wp_register_ability( 'riot/filesystem-probe', array(
			'label'       => 'Filesystem probe',
			'description' => 'Check writability and free space of common WP paths up front, so the agent knows whether destructive operations will work before attempting them. Reports the resolved FS_METHOD and whether request_filesystem_credentials() would prompt.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'paths' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Path labels: uploads | plugins | themes | mu-plugins | content. Defaults to all five.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_admin,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				$labels = isset( $input['paths'] ) && is_array( $input['paths'] ) && $input['paths']
					? $input['paths']
					: array( 'uploads', 'plugins', 'themes', 'mu-plugins', 'content' );

				$resolve = function ( $label ) {
					switch ( $label ) {
						case 'uploads':    $u = wp_upload_dir(); return $u['basedir'] ?? null;
						case 'plugins':    return defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : null;
						case 'themes':     return get_theme_root();
						case 'mu-plugins': return defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : null;
						case 'content':    return WP_CONTENT_DIR;
					}
					return null;
				};

				$paths = array();
				foreach ( $labels as $label ) {
					$abs = $resolve( $label );
					if ( ! $abs ) {
						$paths[] = array( 'label' => $label, 'abs' => null, 'exists' => false, 'writable' => false, 'free_bytes' => null );
						continue;
					}
					$exists = file_exists( $abs );
					$paths[] = array(
						'label'      => $label,
						'abs'        => $abs,
						'exists'     => $exists,
						'writable'   => $exists && is_writable( $abs ),
						'free_bytes' => $exists ? (int) @disk_free_space( $abs ) : null,
					);
				}

				ob_start();
				$creds = request_filesystem_credentials( '', '', false, false, null );
				ob_end_clean();

				return array(
					'fs_method_resolved'         => defined( 'FS_METHOD' ) ? FS_METHOD : 'direct',
					'credentials_prompt_required'=> true !== $creds,
					'paths'                      => $paths,
				);
			},
		) );

		wp_register_ability( 'riot/cron-state', array(
			'label'       => 'WP-Cron state',
			'description' => 'Inspect WP-Cron: list scheduled events, get next-run time, check if cron is disabled, or run a specific event now. Use to diagnose silent scheduled work that never happens.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'action' => array( 'type' => 'string', 'description' => 'list | run | status (default list).' ),
					'hook'   => array( 'type' => 'string', 'description' => 'Filter to a specific event hook; required when action=run.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_admin,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$action = isset( $input['action'] ) ? sanitize_key( $input['action'] ) : 'list';
				$hook   = isset( $input['hook'] ) ? (string) $input['hook'] : '';
				$disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
				$cron = _get_cron_array();
				if ( ! is_array( $cron ) ) $cron = array();
				$now = time();

				if ( 'run' === $action ) {
					if ( '' === $hook ) {
						return riot_error( 'missing_hook', 'action=run requires hook.', 'Pass the hook name from riot/cron-state with action=list.' );
					}
					$ran = 0;
					foreach ( $cron as $ts => $events ) {
						if ( ! isset( $events[ $hook ] ) ) continue;
						foreach ( $events[ $hook ] as $key => $event ) {
							do_action_ref_array( $hook, $event['args'] );
							$ran++;
						}
					}
					return array( 'action' => 'run', 'hook' => $hook, 'events_run' => $ran );
				}

				$events = array();
				$next = null;
				foreach ( $cron as $ts => $hooks ) {
					if ( null === $next || $ts < $next ) $next = $ts;
					foreach ( $hooks as $h => $occurrences ) {
						if ( '' !== $hook && $h !== $hook ) continue;
						foreach ( $occurrences as $sig => $event ) {
							$events[] = array(
								'hook'         => $h,
								'next_run'     => gmdate( 'c', $ts ),
								'next_run_in_seconds' => $ts - $now,
								'schedule'     => $event['schedule'] ?: 'oneoff',
								'args_hash'    => $sig,
								'interval'     => isset( $event['interval'] ) ? (int) $event['interval'] : null,
							);
						}
					}
				}
				return array(
					'cron_disabled'        => $disabled,
					'next_due_in_seconds'  => null !== $next ? max( 0, $next - $now ) : null,
					'event_count'          => count( $events ),
					'events'               => $events,
				);
			},
		) );

		wp_register_ability( 'riot/file-read', array(
			'label'       => 'Read file',
			'description' => 'Read contents of a file under wp-content/plugins, /themes, /mu-plugins, or /uploads. Strict path validation rejects symlink escape, parent traversal, and absolute paths. Pass encoding=base64 for binary files. Capped at 256KB by default. Requires manage_options.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'       => 'object',
				'required'   => array( 'path' ),
				'properties' => array(
					'path'      => array( 'type' => 'string', 'description' => 'Relative to ABSPATH, e.g. wp-content/plugins/elementor/elementor.php.' ),
					'max_bytes' => array( 'type' => 'integer', 'default' => 262144 ),
					'encoding'  => array( 'type' => 'string', 'description' => 'utf-8 (default) or base64.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_admin,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$abs = riot_validate_safe_path( isset( $input['path'] ) ? $input['path'] : '' );
				if ( is_wp_error( $abs ) ) return $abs;

				$max     = isset( $input['max_bytes'] ) ? max( 1024, (int) $input['max_bytes'] ) : 262144;
				$enc     = isset( $input['encoding'] ) ? strtolower( (string) $input['encoding'] ) : 'utf-8';
				$size    = filesize( $abs );
				$read    = min( $max, $size );
				$content = $read > 0 ? file_get_contents( $abs, false, null, 0, $read ) : '';
				if ( false === $content ) {
					return riot_error( 'read_failed', 'Could not read file contents.', 'Check filesystem permissions and that the file is not locked.' );
				}
				if ( 'base64' === $enc ) {
					$content = base64_encode( $content );
				}
				return array(
					'path'       => str_replace( ABSPATH, '', $abs ),
					'size_bytes' => (int) $size,
					'truncated'  => $size > $read,
					'encoding'   => $enc,
					'content'    => $content,
				);
			},
		) );

		wp_register_ability( 'riot/list-mu-plugins', array(
			'label'       => 'List must-use plugins',
			'description' => 'List must-use plugins and active drop-ins (object-cache.php, advanced-cache.php, etc.). MU plugins are invisible from the standard plugins list and frequently override behavior on managed hosts. Inspect when something behaves unexpectedly.',
			'category'    => 'riot-data',
			'input_schema' => array( 'type' => 'object', 'properties' => new stdClass() ),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => function () { return current_user_can( 'activate_plugins' ); },
			'meta' => $mcp_public,
			'execute_callback' => function () {
				if ( ! function_exists( 'get_mu_plugins' ) || ! function_exists( 'get_dropins' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				$mu_dir = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : ( WP_CONTENT_DIR . '/mu-plugins' );
				$mu_list = array();
				foreach ( get_mu_plugins() as $file => $data ) {
					$mu_list[] = array(
						'file'        => $file,
						'name'        => isset( $data['Name'] ) ? $data['Name'] : $file,
						'version'     => isset( $data['Version'] ) ? $data['Version'] : null,
						'description' => isset( $data['Description'] ) ? wp_strip_all_tags( $data['Description'] ) : '',
						'author'      => isset( $data['Author'] ) ? wp_strip_all_tags( $data['Author'] ) : '',
					);
				}
				$drop_list = array();
				foreach ( get_dropins() as $file => $data ) {
					$drop_list[] = array(
						'file'        => $file,
						'name'        => isset( $data['Name'] ) ? $data['Name'] : $file,
						'version'     => isset( $data['Version'] ) ? $data['Version'] : null,
					);
				}
				return array(
					'mu_plugin_dir' => $mu_dir,
					'plugins'       => $mu_list,
					'drop_ins'      => $drop_list,
				);
			},
		) );

		/* ------------------ v1.8 PHASE 2: SAFETY + COMPOSITE WORKFLOW ------------------ */

		wp_register_ability( 'riot/snapshot-post', array(
			'label'       => 'Snapshot post',
			'description' => 'Capture a post + all (or selected) meta into a recoverable snapshot before a risky write. Returns snapshot_id usable with riot/restore-post-snapshot. Snapshots auto-prune after ttl_days (default 7, cap 90). Pair with riot/elementor-push (snapshot_before=true) for an inline snapshot+write flow.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'post_id' ),
				'properties' => array(
					'post_id'           => array( 'type' => 'integer' ),
					'label'             => array( 'type' => 'string', 'description' => 'Human-readable note for later identification.' ),
					'include_meta_keys' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Null/omit = all meta; array = restrict to these keys.' ),
					'ttl_days'          => array( 'type' => 'integer', 'default' => 7, 'description' => 'Auto-prune horizon (cap 90).' ),
					'idempotency_key'   => array( 'type' => 'string', 'description' => 'Caller-generated. If the same (actor, key) is replayed within 5 min, returns the cached result.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_write,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$idem = isset( $input['idempotency_key'] ) ? (string) $input['idempotency_key'] : '';
				return riot_idem_wrap( $idem, function () use ( $input ) {
					return riot_snapshot_capture(
						(int) $input['post_id'],
						isset( $input['label'] ) ? (string) $input['label'] : '',
						isset( $input['include_meta_keys'] ) ? $input['include_meta_keys'] : null,
						isset( $input['ttl_days'] ) ? (int) $input['ttl_days'] : 7
					);
				} );
			},
		) );

		wp_register_ability( 'riot/restore-post-snapshot', array(
			'label'       => 'Restore post from snapshot',
			'description' => 'Atomically restore a post (post fields + meta) from a snapshot. Clears Elementor cache and re-asserts _elementor_edit_mode=builder if it was set in the snapshot. Supports dry_run to preview without writing.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'snapshot_id' ),
				'properties' => array(
					'snapshot_id' => array( 'type' => 'string', 'description' => 'snap_<id> returned by riot/snapshot-post.' ),
					'dry_run'     => array( 'type' => 'boolean', 'default' => false ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_write,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$loaded = riot_snapshot_load( (string) $input['snapshot_id'] );
				if ( is_wp_error( $loaded ) ) return $loaded;

				$post_id = (int) $loaded['source_post_id'];
				$dry_run = ! empty( $input['dry_run'] );
				$version_before = riot_version_hash_post( $post_id, (array) $loaded['meta_keys_captured'] );

				if ( $dry_run ) {
					return array(
						'executed'             => false,
						'snapshot_id'          => (string) $input['snapshot_id'],
						'post_id'              => $post_id,
						'would_restore_fields' => array_keys( $loaded['payload']['post_fields'] ?? array() ),
						'would_restore_meta'   => array_keys( $loaded['payload']['meta'] ?? array() ),
						'version_hash_before'  => $version_before,
						'snapshot_version_hash'=> (string) $loaded['version_hash'],
					);
				}

				$fields = $loaded['payload']['post_fields'] ?? array();
				$meta   = $loaded['payload']['meta'] ?? array();

				kses_remove_filters();
				$r = wp_update_post( array_merge( array( 'ID' => $post_id ), $fields ), true );
				kses_init_filters();
				if ( is_wp_error( $r ) ) return $r;

				$restored_meta_keys = 0;
				foreach ( $meta as $k => $vals ) {
					delete_post_meta( $post_id, $k );
					foreach ( (array) $vals as $v ) {
						if ( is_array( $v ) || is_object( $v ) ) {
							update_post_meta( $post_id, $k, wp_slash( wp_json_encode( $v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
						} else {
							update_post_meta( $post_id, $k, $v );
						}
					}
					$restored_meta_keys++;
				}

				$cleared = false;
				if ( isset( $meta['_elementor_data'] ) || isset( $meta['_elementor_edit_mode'] ) ) {
					riot_clear_elementor_for_post( $post_id );
					$cleared = true;
				} else {
					clean_post_cache( $post_id );
				}

				return array(
					'executed'                  => true,
					'snapshot_id'               => (string) $input['snapshot_id'],
					'post_id'                   => $post_id,
					'restored_meta_keys'        => $restored_meta_keys,
					'version_hash_before'       => $version_before,
					'version_hash_after'        => riot_version_hash_post( $post_id, array_keys( $meta ) ),
					'elementor_version_hash'    => riot_elementor_version_hash( $post_id ),
					'elementor_cache_cleared'   => $cleared,
				);
			},
		) );

		wp_register_ability( 'riot/validate-elementor-data', array(
			'label'       => 'Validate Elementor data',
			'description' => 'Pre-write linter for _elementor_data. Catches double-quoted HTML attributes, literal newlines in widget html, top-level containers missing zero padding or carrying flex settings, unknown widget types, and duplicate/missing element ids. Use before riot/elementor-push to avoid blank-page failures.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'data' ),
				'properties' => array(
					'data' => array( 'description' => 'Decoded array (preferred) or raw JSON string.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_read,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				return riot_validate_elementor_data( $input['data'] );
			},
		) );

		wp_register_ability( 'riot/elementor-push', array(
			'label'       => 'Push Elementor page (composite)',
			'description' => 'Single-call composite that writes _elementor_data, clears the CSS cache, sets _elementor_edit_mode=builder, optionally validates first, optionally snapshots first, and reads back the stored tree with a new version_hash. Replaces the canonical 4-call write sequence with one round trip. Supports optimistic concurrency (expected_version) and idempotency (idempotency_key).',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'post_id', 'data' ),
				'properties' => array(
					'post_id'           => array( 'type' => 'integer' ),
					'data'              => array( 'description' => 'The _elementor_data tree. Pass a native array (preferred) or a JSON string with data_format=raw_json.' ),
					'data_format'       => array( 'type' => 'string', 'description' => 'array (default) or raw_json.' ),
					'ensure_edit_mode'  => array( 'type' => 'boolean', 'default' => true ),
					'clear_css_cache'   => array( 'type' => 'boolean', 'default' => true ),
					'snapshot_before'   => array( 'type' => 'boolean', 'default' => false ),
					'snapshot_label'    => array( 'type' => 'string' ),
					'expected_version'  => array( 'type' => 'string', 'description' => 'sha1 from a prior get-page/get-post-meta read. Rejected with version_conflict if stale.' ),
					'idempotency_key'   => array( 'type' => 'string', 'description' => 'Replay protection within 5 min.' ),
					'validate'          => array( 'type' => 'boolean', 'default' => true, 'description' => 'Run validate-elementor-data first; reject on errors (warnings pass).' ),
					'return_state'      => array( 'type' => 'boolean', 'default' => true, 'description' => 'Include the round-tripped stored_data in the response.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_write,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$idem = isset( $input['idempotency_key'] ) ? (string) $input['idempotency_key'] : '';
				return riot_idem_wrap( $idem, function () use ( $input ) {
					$post_id = (int) $input['post_id'];
					$post = get_post( $post_id );
					if ( ! $post ) {
						return riot_error( 'not_found', 'Post not found.', 'Confirm post_id with riot/resolve-slug.' );
					}

					$meta_keys_for_hash = array( '_elementor_data', '_elementor_css', '_elementor_edit_mode' );
					$ver_check = riot_expected_version_check( $post_id, isset( $input['expected_version'] ) ? $input['expected_version'] : null, $meta_keys_for_hash );
					if ( is_wp_error( $ver_check ) ) return $ver_check;

					$data_format = isset( $input['data_format'] ) ? (string) $input['data_format'] : 'array';
					$data = $input['data'];

					$validation = array( 'ok' => true, 'errors' => array(), 'warnings' => array(), 'stats' => array() );
					if ( ! empty( $input['validate'] ) || ! array_key_exists( 'validate', $input ) ) {
						$validation = riot_validate_elementor_data( $data );
						if ( ! $validation['ok'] ) {
							return riot_error(
								'validation_failed',
								'Elementor data did not pass validation. Fix the errors and retry.',
								'See validation.errors for details. Pass validate=false to override (not recommended).',
								array( 'validation' => $validation )
							);
						}
					}

					$snapshot_id = null;
					if ( ! empty( $input['snapshot_before'] ) ) {
						$snap = riot_snapshot_capture( $post_id, isset( $input['snapshot_label'] ) ? (string) $input['snapshot_label'] : 'pre-elementor-push' );
						if ( is_wp_error( $snap ) ) return $snap;
						$snapshot_id = $snap['snapshot_id'];
					}

					// Encode.
					if ( 'raw_json' === $data_format && is_string( $data ) ) {
						$encoded = $data;
					} elseif ( is_array( $data ) ) {
						$encoded = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
					} else {
						return riot_error( 'validation_error', 'data must be an array (or a JSON string with data_format=raw_json).', 'Pass the tree as an array; the plugin handles encoding correctly.' );
					}

					update_post_meta( $post_id, '_elementor_data', wp_slash( $encoded ) );

					$ensure_mode = ! array_key_exists( 'ensure_edit_mode', $input ) || ! empty( $input['ensure_edit_mode'] );
					if ( $ensure_mode ) {
						update_post_meta( $post_id, '_elementor_edit_mode', 'builder' );
					}

					$clear_cache = ! array_key_exists( 'clear_css_cache', $input ) || ! empty( $input['clear_css_cache'] );
					if ( $clear_cache ) {
						riot_clear_elementor_for_post( $post_id );
					} else {
						clean_post_cache( $post_id );
					}

					$response = array(
						'executed'              => true,
						'post_id'               => $post_id,
						'snapshot_id'           => $snapshot_id,
						'validation'            => $validation,
						'elementor_edit_mode'   => $ensure_mode ? 'builder' : get_post_meta( $post_id, '_elementor_edit_mode', true ),
						'elementor_css_cleared' => $clear_cache,
						'version_hash'          => riot_version_hash_post( $post_id, $meta_keys_for_hash ),
						'elementor_version_hash'=> riot_elementor_version_hash( $post_id ),
					);

					$return_state = ! array_key_exists( 'return_state', $input ) || ! empty( $input['return_state'] );
					if ( $return_state ) {
						$stored_raw = get_post_meta( $post_id, '_elementor_data', true );
						$response['stored_data'] = is_string( $stored_raw ) ? json_decode( $stored_raw, true ) : $stored_raw;
					}

					return $response;
				} );
			},
		) );

		wp_register_ability( 'riot/elementor-widget-catalog', array(
			'label'       => 'Elementor widget catalog',
			'description' => 'Dump the Elementor widget registry. Returns each registered widget type with title, category, icon, and (optionally) its settings schema. Use this to build well-formed widget JSON without trial-and-error or pattern-matching from existing pages. Results cached for 30 minutes; pass refresh=true to bust the cache.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type' => 'object',
				'properties' => array(
					'include_settings_schema' => array( 'type' => 'boolean', 'default' => false, 'description' => 'Include each widget\'s declared settings_schema (large payload).' ),
					'categories'              => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Restrict to widgets in these category slugs (e.g. basic, general, pro).' ),
					'refresh'                 => array( 'type' => 'boolean', 'default' => false, 'description' => 'Bypass the 30-min cache and rebuild.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_read,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				if ( ! class_exists( '\\Elementor\\Plugin' ) ) {
					return riot_error( 'elementor_not_active', 'Elementor is not active on this site.', 'Activate Elementor (via WP admin or riot/plugin-activate if exposed) before calling this.' );
				}
				$include_schema = ! empty( $input['include_settings_schema'] );
				$categories     = isset( $input['categories'] ) && is_array( $input['categories'] ) ? $input['categories'] : array();
				$refresh        = ! empty( $input['refresh'] );

				$cache_key = 'riot_widget_catalog_' . md5( wp_json_encode( array( $include_schema, $categories ) ) );
				if ( ! $refresh ) {
					$cached = get_transient( $cache_key );
					if ( false !== $cached && is_array( $cached ) ) {
						$cached['from_cache'] = true;
						return $cached;
					}
				}

				$manager = \Elementor\Plugin::$instance->widgets_manager;
				if ( ! $manager ) {
					return riot_error( 'widgets_manager_unavailable', 'Elementor widgets_manager not available.', 'Elementor may be initializing; retry in a moment.' );
				}

				$widgets = array();
				foreach ( $manager->get_widget_types() as $name => $widget ) {
					$cat = method_exists( $widget, 'get_categories' ) ? (array) $widget->get_categories() : array();
					if ( $categories && ! array_intersect( $categories, $cat ) ) {
						continue;
					}
					$entry = array(
						'name'     => $name,
						'title'    => method_exists( $widget, 'get_title' ) ? $widget->get_title() : $name,
						'icon'     => method_exists( $widget, 'get_icon' ) ? $widget->get_icon() : null,
						'category' => $cat,
					);
					if ( $include_schema && method_exists( $widget, 'get_controls' ) ) {
						$controls = $widget->get_controls();
						$schema = array();
						if ( is_array( $controls ) ) {
							foreach ( $controls as $ctrl_name => $ctrl ) {
								$schema[] = array(
									'name'    => $ctrl_name,
									'type'    => isset( $ctrl['type'] ) ? $ctrl['type'] : null,
									'label'   => isset( $ctrl['label'] ) ? wp_strip_all_tags( (string) $ctrl['label'] ) : null,
									'default' => isset( $ctrl['default'] ) ? $ctrl['default'] : null,
								);
							}
						}
						$entry['settings_schema'] = $schema;
					}
					$widgets[] = $entry;
				}

				$result = array(
					'widget_count' => count( $widgets ),
					'widgets'      => $widgets,
					'from_cache'   => false,
					'elementor_version' => defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : null,
				);
				set_transient( $cache_key, $result, 30 * MINUTE_IN_SECONDS );
				return $result;
			},
		) );

		/* ------------------ DUPLICATION & OPTIONS ------------------ */

		wp_register_ability( 'riot/duplicate-post', array(
			'label'       => 'Duplicate post',
			'description' => 'Clone any post (page, Elementor template, or other post type) into a new post. Copies post_content, post_excerpt, post_type, and ALL post meta (including _elementor_data, _wp_page_template, featured image). The clone defaults to status=draft so it does not go live by accident.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'source_id' ),
				'properties' => array(
					'source_id'       => array( 'type' => 'integer', 'description' => 'ID of the post to clone.' ),
					'new_title'       => array( 'type' => 'string', 'description' => 'Optional. Defaults to source title + " (Copy)".' ),
					'new_slug'        => array( 'type' => 'string', 'description' => 'Optional. Auto-generated if omitted.' ),
					'new_status'      => array( 'type' => 'string', 'description' => 'publish | draft | private. Defaults to draft.', 'default' => 'draft' ),
					'idempotency_key' => array( 'type' => 'string', 'description' => 'Replay protection within 5 min. Without it, retries create duplicate copies.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_publish,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$idem = isset( $input['idempotency_key'] ) ? (string) $input['idempotency_key'] : '';
				return riot_idem_wrap( $idem, function () use ( $input ) {
				$source_id = (int) $input['source_id'];
				$source    = get_post( $source_id );
				if ( ! $source ) return new WP_Error( 'not_found', 'Source post not found.' );

				$new_title  = ! empty( $input['new_title'] )  ? sanitize_text_field( $input['new_title'] )  : $source->post_title . ' (Copy)';
				$new_slug   = ! empty( $input['new_slug'] )   ? sanitize_title( $input['new_slug'] )         : '';
				$new_status = ! empty( $input['new_status'] ) ? sanitize_key( $input['new_status'] )         : 'draft';

				if ( ! in_array( $new_status, array( 'publish', 'draft', 'private', 'pending' ), true ) ) {
					return new WP_Error( 'invalid_status', 'new_status must be publish, draft, private, or pending.' );
				}

				kses_remove_filters();

				$new_post = array(
					'post_title'   => $new_title,
					'post_content' => $source->post_content,
					'post_excerpt' => $source->post_excerpt,
					'post_status'  => $new_status,
					'post_type'    => $source->post_type,
					'post_author'  => get_current_user_id(),
					'menu_order'   => $source->menu_order,
				);
				if ( $new_slug !== '' ) $new_post['post_name'] = $new_slug;

				$new_id = wp_insert_post( $new_post, true );

				kses_init_filters();

				if ( is_wp_error( $new_id ) ) return $new_id;

				// Copy all post meta from source to new.
				$meta = get_post_meta( $source_id );
				if ( is_array( $meta ) ) {
					foreach ( $meta as $mk => $mvals ) {
						// Don't copy meta that's keyed to the source post specifically.
						if ( in_array( $mk, array( '_edit_lock', '_edit_last' ), true ) ) continue;
						foreach ( $mvals as $mval ) {
							// Elementor stores _elementor_data as already-serialized JSON, preserve via wp_slash.
							update_post_meta( $new_id, $mk, wp_slash( maybe_unserialize( $mval ) ) );
						}
					}
				}

				riot_clear_elementor_for_post( $new_id );

				$new = get_post( $new_id );
				return array(
					'source_id'    => $source_id,
					'new_id'       => (int) $new_id,
					'title'        => $new->post_title,
					'slug'         => $new->post_name,
					'status'       => $new->post_status,
					'post_type'    => $new->post_type,
					'link'         => get_permalink( $new_id ),
					'edit_link'    => admin_url( 'post.php?post=' . $new_id . '&action=edit' ),
					'version_hash' => riot_version_hash_post( (int) $new_id ),
				);
				} );
			},
		) );

		wp_register_ability( 'riot/update-option', array(
			'label'       => 'Update site option',
			'description' => 'Set a WordPress site option. Restricted to a whitelist of safe options (site name, tagline, homepage settings, date/time format). Requires manage_options capability — App Password must be on an Administrator user.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'option', 'value' ),
				'properties' => array(
					'option' => array( 'type' => 'string' ),
					'value'  => array( 'description' => 'New value. Type depends on the option.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => function () { return current_user_can( 'manage_options' ); },
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) use ( $allowed_options ) {
				$option = sanitize_key( $input['option'] );
				if ( ! in_array( $option, $allowed_options, true ) ) {
					return new WP_Error( 'forbidden_option', 'Option "' . $option . '" is not in the allowed list. Allowed: ' . implode( ', ', $allowed_options ) );
				}
				$old = get_option( $option );
				$updated = update_option( $option, $input['value'] );
				return array(
					'option'    => $option,
					'old_value' => $old,
					'new_value' => get_option( $option ),
					'updated'   => (bool) $updated,
				);
			},
		) );

		/* ------------------ v1.5: CREATE PAGE ------------------ */

		wp_register_ability( 'riot/create-page', array(
			'label' => 'Create page',
			'description' => 'Create a new WordPress page with the given title, slug, and content. Optionally sets the page template (e.g. "elementor_canvas.php" for a chrome-free preview). Bypasses kses filtering so <style> blocks are preserved.',
			'category' => 'riot-data',
			'input_schema' => array(
				'type' => 'object',
				'required' => array( 'title', 'content' ),
				'properties' => array(
					'title'           => array( 'type' => 'string' ),
					'slug'            => array( 'type' => 'string', 'description' => 'Optional. If omitted, derived from title by sanitize_title.' ),
					'content'         => array( 'type' => 'string', 'description' => 'Page body HTML. Inline <style> is preserved.' ),
					'post_status'     => array( 'type' => 'string', 'default' => 'publish', 'description' => 'publish | draft | private' ),
					'template'        => array( 'type' => 'string', 'description' => 'Optional. Page template slug (e.g. "elementor_canvas.php", "elementor_header_footer.php"). Stored as _wp_page_template meta.' ),
					'idempotency_key' => array( 'type' => 'string', 'description' => 'Replay protection within 5 min. Without it, retries create duplicate pages.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_publish,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$idem = isset( $input['idempotency_key'] ) ? (string) $input['idempotency_key'] : '';
				return riot_idem_wrap( $idem, function () use ( $input ) {
				$title    = sanitize_text_field( $input['title'] );
				$content  = (string) $input['content'];
				$slug     = ! empty( $input['slug'] ) ? sanitize_title( $input['slug'] ) : '';
				$status   = ! empty( $input['post_status'] ) ? sanitize_key( $input['post_status'] ) : 'publish';
				$template = ! empty( $input['template'] ) ? sanitize_text_field( $input['template'] ) : '';

				if ( ! in_array( $status, array( 'publish', 'draft', 'private', 'pending' ), true ) ) {
					return new WP_Error( 'invalid_status', 'post_status must be publish, draft, private, or pending.' );
				}

				// Bypass kses filters so inline <style> and other markup is preserved.
				kses_remove_filters();

				$post_arr = array(
					'post_title'   => $title,
					'post_content' => $content,
					'post_status'  => $status,
					'post_type'    => 'page',
					'post_author'  => get_current_user_id(),
				);
				if ( $slug !== '' ) {
					$post_arr['post_name'] = $slug;
				}

				$post_id = wp_insert_post( $post_arr, true );

				// Re-enable kses filters before returning.
				kses_init_filters();

				if ( is_wp_error( $post_id ) ) {
					return $post_id;
				}

				if ( $template !== '' ) {
					update_post_meta( $post_id, '_wp_page_template', $template );
				}

				// Ensure Elementor doesn't try to overlay its editor on this page.
				update_post_meta( $post_id, '_elementor_edit_mode', '' );

				$post = get_post( $post_id );
				return array(
					'id'           => (int) $post_id,
					'title'        => $post->post_title,
					'slug'         => $post->post_name,
					'link'         => get_permalink( $post_id ),
					'status'       => $post->post_status,
					'template'     => $template,
					'edit_link'    => admin_url( 'post.php?post=' . $post_id . '&action=edit' ),
					'version_hash' => riot_version_hash_post( (int) $post_id ),
				);
				} );
			},
		) );
	}
);
