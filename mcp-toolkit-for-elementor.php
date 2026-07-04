<?php
/**
 * Plugin Name:       MCP Toolkit for Elementor
 * Plugin URI:        https://www.reactiot.com.au/mcp-toolkit-for-elementor
 * Description:       Exposes 38 abilities for AI agents (Claude, Cursor, Claude Code, etc.) to safely read, validate, edit, and recover Elementor pages on WordPress via the Model Context Protocol. Includes a composite Elementor push (write + cache clear + edit-mode + read-back in one call), pre-write validation that catches common authoring bugs, post snapshots with TTL-based pruning, optimistic concurrency, idempotency keys, an SSH-replacement diagnostic layer (debug log, cache control, wp-config introspection, filesystem probe, cron state, file read, mu-plugins), and an Elementor widget-catalog dump so agents can build well-formed widget JSON without trial and error. Requires WordPress 6.9+ (which ships the Abilities API in core) and an MCP server wrapper such as WordPress/mcp-adapter (recommended, https://github.com/WordPress/mcp-adapter) or Automattic/wordpress-mcp (deprecated, https://github.com/Automattic/wordpress-mcp).
 * Version:           1.9.13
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
 * v1.9.13 §8: walk an _elementor_data tree and return the path of array
 * indices from root to the element with the given id, or null if missing.
 *
 * The returned path is read like: $tree[ $path[0] ]['elements'][ $path[1] ]
 * ['elements'][ $path[2] ] ... — every step except the last addresses a
 * container's `elements` array. The caller uses this path to locate the
 * anchor's containing array and apply the splice.
 *
 * @param array  $tree
 * @param string $target_id
 * @return int[]|null
 */
function riot_find_element_path( array $tree, $target_id ) {
	foreach ( $tree as $i => $el ) {
		if ( ! is_array( $el ) ) continue;
		if ( isset( $el['id'] ) && (string) $el['id'] === (string) $target_id ) {
			return array( $i );
		}
		if ( isset( $el['elements'] ) && is_array( $el['elements'] ) ) {
			$sub = riot_find_element_path( $el['elements'], $target_id );
			if ( null !== $sub ) {
				array_unshift( $sub, $i );
				return $sub;
			}
		}
	}
	return null;
}

/**
 * v1.9.13 §8: ensure every element in a subtree has an `id` field. Elementor
 * IDs are 7-character lowercase hex strings. Pre-existing ids are preserved.
 *
 * Also normalises `elements` to an array (some callers send null/missing).
 *
 * @param array $element
 * @return array
 */
function riot_ensure_element_ids( array $element ) {
	if ( empty( $element['id'] ) || ! is_string( $element['id'] ) ) {
		$element['id'] = substr( md5( uniqid( '', true ) . (string) wp_rand() ), 0, 7 );
	}
	if ( isset( $element['elements'] ) ) {
		if ( ! is_array( $element['elements'] ) ) {
			$element['elements'] = array();
		} else {
			foreach ( $element['elements'] as $i => $child ) {
				if ( is_array( $child ) ) {
					$element['elements'][ $i ] = riot_ensure_element_ids( $child );
				}
			}
		}
	}
	return $element;
}

/**
 * v1.9.12 §7: resolve a post identifier from either `post_id` or `id` in
 * the ability input. Canonical name is post_id; id is accepted as an
 * alias so the historical naming inconsistency between abilities does not
 * waste round trips. Returns 0 when neither is present (caller checks).
 *
 * @param array $input
 * @return int
 */
function riot_resolve_post_id( $input ) {
	if ( isset( $input['post_id'] ) && '' !== $input['post_id'] && null !== $input['post_id'] ) {
		return (int) $input['post_id'];
	}
	if ( isset( $input['id'] ) && '' !== $input['id'] && null !== $input['id'] ) {
		return (int) $input['id'];
	}
	return 0;
}

/**
 * Fire Elementor's cache-clear side effects when meta that affects rendering
 * has been touched. Safe to call when Elementor is not active.
 *
 * @param int $post_id
 */
function riot_clear_elementor_for_post( $post_id ) {
	$post_id = (int) $post_id;

	// 1. Per-post compiled CSS meta row.
	delete_post_meta( $post_id, '_elementor_css' );

	// 2. v1.9.4 §6: per-post HTML element cache. Without clearing this,
	// the rendered HTML for the page is cached at the element level — a
	// successful data write does not surface to visitors until this row is
	// removed. The handoff calls this out as the #1 cause of "stale data
	// still showing" reports after a write succeeds.
	delete_post_meta( $post_id, '_elementor_element_cache' );

	// 3. v1.9.4 §6: per-post CSS file on disk. Elementor's
	// files_manager->clear_cache() (below) sweeps the whole css/ folder,
	// but targeting the single post file is faster and works even when
	// the Elementor plugin object is unavailable (e.g. during an early-boot
	// CLI write or when Elementor is deactivated mid-edit).
	if ( $post_id > 0 ) {
		$upload_dir = wp_get_upload_dir();
		if ( empty( $upload_dir['error'] ) && ! empty( $upload_dir['basedir'] ) ) {
			$css_path = trailingslashit( $upload_dir['basedir'] ) . 'elementor/css/post-' . $post_id . '.css';
			if ( is_file( $css_path ) ) {
				@unlink( $css_path );
			}
		}
	}

	// 4. v1.9.4 §6: global element-cache buster option. Forces all element
	// caches site-wide to regenerate on next render. Single-option DELETE,
	// cheap to clear, and closes the last of the four cache layers.
	delete_option( 'elementor_element_cache_unique_id' );

	// 5. Elementor's own files manager (handles global kit CSS and any
	// site-wide CSS not covered by step 3).
	if ( class_exists( '\\Elementor\\Plugin' ) ) {
		$elementor = \Elementor\Plugin::$instance;
		if ( isset( $elementor->files_manager ) ) {
			$elementor->files_manager->clear_cache();
		}
	}

	// 6. WP's own post object cache.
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
			'description' => 'Returns the full content of a page — raw editor content, rendered HTML, featured image, template, and excerpt. Pass meta_keys to also include post meta values (JSON values are parsed). Use include/exclude to project the response (exclude=["content_rendered"] alone cuts ~10× the payload on Elementor pages). The elementor_version_hash field is the canonical hash to pass as expected_version on Elementor writes — it transfers cleanly across abilities, unlike the context-coupled version_hash. v1.9.12 §7: accepts either id or post_id.',
			'category' => 'riot-data',
			'input_schema' => array(
				'type' => 'object',
				// v1.9.12 §7: neither id nor post_id is strictly required at
				// the schema level. execute_callback enforces "at least one".
				'properties' => array(
					'id'      => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside post_id (alias).' ),
					'post_id' => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside id (alias).' ),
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
				$id = riot_resolve_post_id( $input );
				if ( $id <= 0 ) {
					return riot_error( 'missing_post_id', 'id (or post_id) is required.', 'Pass id (canonical) or post_id (alias).' );
				}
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

		/* ------------------ v1.9.7: MEDIA UPLOAD ------------------ */

		// v1.9.7: upload an image (or other allowed media) into the WP media
		// library from either a URL or a base64-encoded blob. Routes through
		// media_handle_sideload() so WP's standard pipeline runs — mime
		// validation, thumbnail generation, attachment post creation, the
		// works. Permission gate matches the WP admin Media → Add New screen
		// (upload_files), so this surface adds no new authorization risk.
		wp_register_ability( 'riot/upload-media', array(
			'label'       => 'Upload media',
			'description' => 'Upload an image (or other allowed media file) into the WP media library. Source can be a URL (fetched via download_url) or a base64-encoded blob. Optionally sets alt_text, caption, title, description, attaches the resulting attachment to a post, and/or sets it as the post\'s featured image. Image MIME types are allowed by default; pass allow_non_image=true to accept other registered upload types (PDF, video, etc.). Returns the attachment id, public URL, mime, filesize, and the standard thumbnail sizes WP generated.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'source' ),
				'properties' => array(
					'source'          => array( 'type' => 'string', 'description' => '"url" or "base64".' ),
					'url'             => array( 'type' => 'string', 'description' => 'Absolute http(s) URL. Required when source=url.' ),
					'data'            => array( 'type' => 'string', 'description' => 'Base64-encoded file bytes. Required when source=base64.' ),
					'filename'        => array( 'type' => 'string', 'description' => 'Override the filename used in /uploads. If absent, derived from URL or content-type. Recommended for base64 source so the MIME sniffer has a hint.' ),
					'mime_type'       => array( 'type' => 'string', 'description' => 'Override the detected MIME type. WP still re-validates against its allow-list.' ),
					'alt_text'        => array( 'type' => 'string', 'description' => 'Stored as _wp_attachment_image_alt postmeta. Important for accessibility and SEO.' ),
					'caption'         => array( 'type' => 'string', 'description' => 'Attachment post_excerpt.' ),
					'title'           => array( 'type' => 'string', 'description' => 'Attachment post_title (visible in Media library).' ),
					'description'     => array( 'type' => 'string', 'description' => 'Attachment post_content.' ),
					'attach_to_post'  => array( 'type' => 'integer', 'description' => 'Set the attachment\'s parent post.' ),
					'set_as_featured' => array( 'type' => 'boolean', 'default' => false, 'description' => 'When true (and attach_to_post given), sets _thumbnail_id on that post.' ),
					'allow_non_image' => array( 'type' => 'boolean', 'default' => false, 'description' => 'Permit non-image MIME types from WP\'s allowed-upload list (PDF, video, audio, etc.). Default: image/* only.' ),
					'max_bytes'       => array( 'type' => 'integer', 'default' => 33554432, 'description' => 'Per-call size cap. Default 32MB; hard cap 128MB.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => function () { return current_user_can( 'upload_files' ); },
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				if ( ! function_exists( 'download_url' ) || ! function_exists( 'wp_handle_sideload' ) || ! function_exists( 'media_handle_sideload' ) ) {
					require_once ABSPATH . 'wp-admin/includes/file.php';
					require_once ABSPATH . 'wp-admin/includes/media.php';
					require_once ABSPATH . 'wp-admin/includes/image.php';
				}

				$source    = isset( $input['source'] ) ? (string) $input['source'] : '';
				$max_bytes = isset( $input['max_bytes'] ) ? max( 1, min( 134217728, (int) $input['max_bytes'] ) ) : 33554432;
				$allow_non_image = ! empty( $input['allow_non_image'] );

				// ---- Fetch / decode the source bytes to a temp file ----
				$tmp_file = null;
				$filename = isset( $input['filename'] ) ? (string) $input['filename'] : '';
				$claimed_mime = isset( $input['mime_type'] ) ? (string) $input['mime_type'] : '';

				if ( 'url' === $source ) {
					if ( empty( $input['url'] ) ) {
						return riot_error( 'missing_url', 'source=url requires url.', '' );
					}
					$url = (string) $input['url'];
					if ( ! preg_match( '#^https?://#i', $url ) ) {
						return riot_error( 'invalid_url', 'url must be an absolute http(s) URL.', '' );
					}
					$tmp_file = download_url( $url, 60 );
					if ( is_wp_error( $tmp_file ) ) return $tmp_file;
					if ( filesize( $tmp_file ) > $max_bytes ) {
						@unlink( $tmp_file );
						return riot_error( 'too_large', sprintf( 'Downloaded file is %d bytes; limit is %d.', filesize( $tmp_file ), $max_bytes ), 'Raise max_bytes (capped at 128MB) or pick a smaller file.' );
					}
					if ( '' === $filename ) {
						$path_part = wp_parse_url( $url, PHP_URL_PATH );
						$filename = is_string( $path_part ) ? basename( $path_part ) : '';
					}
				} elseif ( 'base64' === $source ) {
					if ( empty( $input['data'] ) || ! is_string( $input['data'] ) ) {
						return riot_error( 'missing_data', 'source=base64 requires data (base64-encoded string).', '' );
					}
					// strip a leading data: URI prefix if present
					$b64 = preg_replace( '#^data:[^;]+;base64,#i', '', (string) $input['data'] );
					$decoded = base64_decode( (string) $b64, true );
					if ( false === $decoded ) {
						return riot_error( 'invalid_base64', 'data is not valid base64.', '' );
					}
					if ( strlen( $decoded ) > $max_bytes ) {
						return riot_error( 'too_large', sprintf( 'Decoded payload is %d bytes; limit is %d.', strlen( $decoded ), $max_bytes ), 'Raise max_bytes (capped at 128MB) or pick a smaller file.' );
					}
					$tmp_file = wp_tempnam( $filename !== '' ? $filename : 'upload' );
					if ( ! $tmp_file ) {
						return riot_error( 'tmpfile_failed', 'wp_tempnam returned empty.', '' );
					}
					if ( false === file_put_contents( $tmp_file, $decoded ) ) {
						@unlink( $tmp_file );
						return riot_error( 'tmpfile_write_failed', 'Could not write decoded bytes to temp file.', '' );
					}
				} else {
					return riot_error( 'invalid_source', 'source must be "url" or "base64".', '' );
				}

				if ( '' === $filename ) {
					// Last resort: derive from sniffed mime.
					$sniff = wp_check_filetype_and_ext( $tmp_file, basename( $tmp_file ) );
					$ext   = isset( $sniff['ext'] ) ? $sniff['ext'] : 'bin';
					$filename = 'upload-' . wp_generate_uuid4() . '.' . $ext;
				}

				// ---- MIME sniff + image-only gate ----
				$check = wp_check_filetype_and_ext( $tmp_file, $filename );
				$mime  = ! empty( $check['type'] ) ? $check['type'] : ( $claimed_mime ?: '' );
				if ( '' === $mime ) {
					@unlink( $tmp_file );
					return riot_error( 'mime_unknown', 'Could not determine the file MIME type.', 'Pass an explicit mime_type, or rename the file with a recognized extension.' );
				}
				if ( ! $allow_non_image && 0 !== strpos( $mime , 'image/' ) ) {
					@unlink( $tmp_file );
					return riot_error( 'non_image_blocked', 'Detected MIME "' . $mime . '" is not an image. Pass allow_non_image=true to upload PDFs, video, etc.', '' );
				}

				// ---- Hand off to WP's media pipeline ----
				$file_array = array(
					'name'     => isset( $check['proper_filename'] ) && $check['proper_filename'] ? $check['proper_filename'] : $filename,
					'type'     => $mime,
					'tmp_name' => $tmp_file,
					'error'    => 0,
					'size'     => filesize( $tmp_file ),
				);
				$post_id_for_attachment = isset( $input['attach_to_post'] ) ? (int) $input['attach_to_post'] : 0;
				$post_data = array_filter( array(
					'post_title'   => isset( $input['title'] )       ? (string) $input['title']       : '',
					'post_excerpt' => isset( $input['caption'] )     ? (string) $input['caption']     : '',
					'post_content' => isset( $input['description'] ) ? (string) $input['description'] : '',
				), function ( $v ) { return $v !== ''; } );
				$desc = isset( $input['description'] ) ? (string) $input['description'] : '';

				$attachment_id = media_handle_sideload( $file_array, $post_id_for_attachment, $desc, $post_data );
				// media_handle_sideload moves the file even on error in some paths; clean up if still present.
				if ( file_exists( $tmp_file ) ) @unlink( $tmp_file );
				if ( is_wp_error( $attachment_id ) ) return $attachment_id;

				if ( ! empty( $input['alt_text'] ) ) {
					update_post_meta( $attachment_id, '_wp_attachment_image_alt', (string) $input['alt_text'] );
				}

				$set_featured = ! empty( $input['set_as_featured'] ) && $post_id_for_attachment > 0;
				if ( $set_featured ) {
					update_post_meta( $post_id_for_attachment, '_thumbnail_id', (int) $attachment_id );
				}

				$attachment   = get_post( $attachment_id );
				$attached_url = wp_get_attachment_url( $attachment_id );
				$meta         = wp_get_attachment_metadata( $attachment_id );
				$sizes_out    = array();
				if ( is_array( $meta ) && ! empty( $meta['sizes'] ) ) {
					foreach ( $meta['sizes'] as $name => $s ) {
						$sizes_out[ $name ] = array(
							'file'   => isset( $s['file'] )      ? $s['file']      : null,
							'width'  => isset( $s['width'] )     ? (int) $s['width']  : null,
							'height' => isset( $s['height'] )    ? (int) $s['height'] : null,
							'mime'   => isset( $s['mime-type'] ) ? $s['mime-type'] : null,
						);
					}
				}

				return array(
					'attachment_id'  => (int) $attachment_id,
					'url'            => $attached_url,
					'mime_type'      => $attachment ? $attachment->post_mime_type : $mime,
					'filename'       => isset( $meta['file'] ) ? basename( $meta['file'] ) : $file_array['name'],
					'filesize_bytes' => $file_array['size'],
					'width'          => isset( $meta['width'] )  ? (int) $meta['width']  : null,
					'height'         => isset( $meta['height'] ) ? (int) $meta['height'] : null,
					'sizes'          => $sizes_out,
					'attached_to'    => $post_id_for_attachment > 0 ? $post_id_for_attachment : null,
					'set_as_featured'=> $set_featured,
					'alt_text'       => isset( $input['alt_text'] ) ? (string) $input['alt_text'] : null,
				);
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
			'description' => 'Rename a page\'s URL slug. v1.9.12 §7: accepts either id or post_id.',
			'category' => 'riot-data',
			'input_schema' => array(
				'type' => 'object',
				'required' => array( 'slug' ),
				'properties' => array(
					'id'      => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside post_id (alias).' ),
					'post_id' => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside id (alias).' ),
					'slug' => array( 'type' => 'string' ),
					'expected_version' => array( 'type' => 'string', 'description' => 'Optional sha1 from a prior get-page read; rejected with version_conflict if stale.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_write,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$id = riot_resolve_post_id( $input );
				if ( $id <= 0 ) return riot_error( 'missing_post_id', 'id (or post_id) is required.', '' );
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
			'description' => 'Case-sensitive find/replace on a single post (any post type by ID). v1.9.12 §7: accepts either id or post_id.',
			'category' => 'riot-data',
			'input_schema' => array(
				'type' => 'object',
				'required' => array( 'search', 'replace' ),
				'properties' => array(
					'id'      => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside post_id (alias).' ),
					'post_id' => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside id (alias).' ),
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
				$id = riot_resolve_post_id( $input );
				if ( $id <= 0 ) return riot_error( 'missing_post_id', 'id (or post_id) is required.', '' );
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
				// v1.9.2 §2: validate _elementor_data JSON BEFORE any write.
				// str_replace can produce a value that breaks the JSON envelope
				// (e.g. an unescaped " inside a widget html field's onclick=).
				// Catch it here instead of letting Elementor render a critical
				// error on the next page load.
				if ( $counts['_elementor_data'] > 0 && is_string( $elementor_data ) ) {
					json_decode( $new_elementor_data );
					if ( JSON_ERROR_NONE !== json_last_error() ) {
						$err_pos = function_exists( 'json_last_error_pos' ) ? (int) json_last_error_pos() : 0;
						return riot_error(
							'replace_would_break_json',
							'Replacement would produce invalid JSON in _elementor_data and was not applied. No changes were written.',
							'Common cause: replacement contains unescaped double-quote HTML attributes inside a widget html field. Use single-quote attributes (class=\'foo\') and HTML-entity-encode (&#39;) any inner apostrophes. See the riot/blynd server instructions for the full quoting/newline rules.',
							array(
								'json_error'         => json_last_error_msg(),
								'json_error_pos'     => $err_pos > 0 ? $err_pos : null,
								'excerpt'            => $err_pos > 0 ? substr( $new_elementor_data, max( 0, $err_pos - 80 ), 160 ) : null,
								'replacement_length' => strlen( $new_elementor_data ),
							)
						);
					}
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
			'description' => 'Generic post-field updater. Works on any post type by ID. Allowed fields: post_title, post_content, post_status, post_parent, post_excerpt, menu_order, post_password. Slug uses update-page-slug instead. v1.9.12 §7: accepts either id or post_id.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'properties' => array(
					'id'               => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside post_id (alias).' ),
					'post_id'          => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside id (alias).' ),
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
				$id = riot_resolve_post_id( $input );
				if ( $id <= 0 ) return riot_error( 'missing_post_id', 'id (or post_id) is required.', '' );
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
			'description' => 'Read post meta value(s) by ID. Pass meta_key for one value or meta_keys for many in a single call. JSON-shaped values are parsed automatically (so _elementor_data returns as an array, not an encoded string). Pass raw=true to disable parsing. v1.9.12 §7: accepts either post_id or id.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'properties' => array(
					'post_id'   => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside id (alias).' ),
					'id'        => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside post_id (alias).' ),
					'meta_key'  => array( 'type' => 'string', 'description' => 'Single meta key. Mutually exclusive with meta_keys.' ),
					'meta_keys' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Multiple meta keys. Returns a meta object map keyed by name.' ),
					'raw'       => array( 'type' => 'boolean', 'default' => false, 'description' => 'If true, return values exactly as stored without JSON parsing.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_read,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$post_id = riot_resolve_post_id( $input );
				if ( $post_id <= 0 ) return riot_error( 'missing_post_id', 'post_id (or id) is required.', '' );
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
			'description' => 'Set or delete a post meta value on any post by ID. Set value=null to delete the key. Covers Elementor data, page templates, ACF fields, anything custom. For multiple keys in one call use update-post-meta-bulk. v1.9.12 §7: accepts either post_id or id.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'meta_key' ),
				'properties' => array(
					'post_id'    => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside id (alias).' ),
					'id'         => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside post_id (alias).' ),
					'meta_key'   => array( 'type' => 'string' ),
					'meta_value' => array(
						'description' => "The value to store. Behaviour varies by meta_key:\n\n- _elementor_data: Must be a compact JSON string (no pretty-printing). HTML inside widget `html` fields must use single-quote attributes only. No literal newlines inside HTML strings. Outer containers must have padding zeroed and must not include flex_direction or align_items.\n\n- _elementor_css: Pass empty string \"\" to invalidate Elementor's CSS cache. Required after every _elementor_data write (or use riot/clear-elementor-cache).\n\n- _elementor_edit_mode: Pass \"builder\" to ensure Elementor renders from _elementor_data. If missing or empty, WordPress serves post_content instead.\n\n- _wp_page_template: Use \"default\" for standard theme + Elementor, \"elementor_canvas\" for Elementor-only (no header/footer).\n\n- Other keys: string, number, boolean, or null to delete the key. Arrays/objects are serialized.",
					),
					'is_json'    => array( 'type' => 'boolean', 'description' => 'If true, meta_value is treated as a JSON string and the raw JSON is stored as-is (useful for _elementor_data). For native array/object writes prefer riot/update-post-meta-bulk.', 'default' => false ),
					'raw'        => array( 'type' => 'boolean', 'description' => 'v1.9.5 §4: bytes-exact escape hatch. When true, meta_value (must be a string) is written DIRECTLY to wp_postmeta with no wp_slash and no maybe_serialize. Use for recovery paths where you have already prepared the exact storage representation (e.g. fixing a previously corrupted JSON value). Rejects meta_key starting with "_wp_" to avoid corrupting WordPress-managed keys. Ignored when meta_value is null (delete path is unaffected).', 'default' => false ),
					'expected_version' => array( 'type' => 'string', 'description' => 'Optional sha1 from a prior get-post-meta read; rejected with version_conflict if stale.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_write,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$post_id = riot_resolve_post_id( $input );
				if ( $post_id <= 0 ) return riot_error( 'missing_post_id', 'post_id (or id) is required.', '' );
				$key      = sanitize_text_field( $input['meta_key'] );
				$is_json  = ! empty( $input['is_json'] );
				$raw_mode = ! empty( $input['raw'] );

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

				// v1.9.5 §4: bytes-exact write path. Bypasses wp_slash and
				// maybe_serialize so callers in recovery scenarios can write
				// the exact bytes they prepared. Guard against the WP-managed
				// key namespace; require a string value.
				if ( $raw_mode ) {
					if ( 0 === strpos( $key, '_wp_' ) ) {
						return riot_error(
							'protected_key',
							'raw mode is not allowed for meta_keys starting with "_wp_".',
							'WordPress manages these keys; use update-post-meta without raw=true so WP handles slashing and serialization correctly.'
						);
					}
					if ( ! is_string( $value ) ) {
						return riot_error(
							'raw_requires_string',
							'raw=true requires meta_value to be a string (the exact bytes to store).',
							'Convert your value to its on-disk representation (e.g. wp_json_encode() for JSON keys; serialize() for PHP arrays) and pass that string. Omit raw=true to let WP serialize arrays/objects normally.'
						);
					}
					global $wpdb;
					$row = $wpdb->get_row( $wpdb->prepare(
						"SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1",
						$post_id,
						$key
					) );
					if ( $row ) {
						$wpdb->update(
							$wpdb->postmeta,
							array( 'meta_value' => $value ),
							array( 'meta_id' => (int) $row->meta_id ),
							array( '%s' ),
							array( '%d' )
						);
					} else {
						$wpdb->insert(
							$wpdb->postmeta,
							array( 'post_id' => $post_id, 'meta_key' => $key, 'meta_value' => $value ),
							array( '%d', '%s', '%s' )
						);
					}
					wp_cache_delete( $post_id, 'post_meta' );
					if ( $key === '_elementor_data' ) {
						riot_clear_elementor_for_post( $post_id );
					} else {
						clean_post_cache( $post_id );
					}
					$stored = get_post_meta( $post_id, $key, true );
					return array(
						'post_id'       => $post_id,
						'meta_key'      => $key,
						'action'        => 'update',
						'raw'           => true,
						'bytes_written' => strlen( $value ),
						'stored_value'  => $stored,
						'version_hash'  => riot_version_hash_post( $post_id, array( $key ) ),
					);
				}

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
			'description' => 'Set or delete multiple post meta values in a single call. Pass null to delete a key. Array/object values are JSON-encoded with wp_slash (correct for _elementor_data). Per-key failures are reported in "failed" without aborting the rest. Use this to write _elementor_data + _elementor_css + _elementor_edit_mode atomically. v1.9.12 §7: accepts either post_id or id.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'meta' ),
				'properties' => array(
					'post_id'          => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside id (alias).' ),
					'id'               => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside post_id (alias).' ),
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
					$post_id = riot_resolve_post_id( $input );
					if ( $post_id <= 0 ) return riot_error( 'missing_post_id', 'post_id (or id) is required.', '' );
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

					// v1.9.4 §6: route through the shared helper so the manual
					// cache-clear ability runs all four layers (CSS meta,
					// element_cache meta, on-disk CSS file, element_cache_unique_id
					// option) — not just _elementor_css as in v1.9.2 and earlier.
					riot_clear_elementor_for_post( $post_id );
					$cleared[]       = '_elementor_css';
					$cleared[]       = '_elementor_element_cache';
					$cleared[]       = 'css_file:post-' . $post_id . '.css';
					$cleared[]       = 'option:elementor_element_cache_unique_id';
					$touched_posts[] = $post_id;

					if ( $ensure_edit_mode ) {
						update_post_meta( $post_id, '_elementor_edit_mode', 'builder' );
						$cleared[] = '_elementor_edit_mode:builder';
					}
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

		// v1.9.12 §9: when the WP debug log is empty or missing, errors may
		// be going somewhere else. This helper probes the common PHP error
		// destinations so the response tells the agent where to look next.
		$riot_debug_log_diagnostic = function ( $log_path_expected ) {
			$php_error_log = (string) @ini_get( 'error_log' );
			$candidates = array_filter( array(
				$php_error_log,
				'/tmp/php_errors.log',
				'/tmp/php-error.log',
				'/var/log/php-fpm/error.log',
				'/var/log/php-fpm/www-error.log',
				'/var/log/php_errors.log',
				'/var/log/httpd/error_log',
				'/var/log/apache2/error.log',
				'/var/log/nginx/error.log',
			) );
			$candidates = array_values( array_unique( $candidates ) );
			$found = array();
			foreach ( $candidates as $cand ) {
				if ( '' !== $cand && $cand !== $log_path_expected && @is_file( $cand ) && @is_readable( $cand ) ) {
					$found[] = array(
						'path'       => $cand,
						'size_bytes' => @filesize( $cand ) ?: 0,
						'mtime'      => @filemtime( $cand ) ? gmdate( 'c', @filemtime( $cand ) ) : null,
					);
				}
			}
			return array(
				'wp_debug'                => defined( 'WP_DEBUG' ) && WP_DEBUG,
				'wp_debug_log'            => defined( 'WP_DEBUG_LOG' ) ? ( is_string( WP_DEBUG_LOG ) ? WP_DEBUG_LOG : (bool) WP_DEBUG_LOG ) : false,
				'wp_debug_display'        => defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY,
				'php_error_log'           => '' !== $php_error_log ? $php_error_log : null,
				'alternative_logs_found'  => $found,
				'recovery_hint'           => empty( $found )
					? 'WP_DEBUG_LOG is on but the log file is empty. Errors may be suppressed entirely, or PHP-FPM may be writing them to a path this user cannot read. Check your hosting panel for an error log viewer.'
					: 'WP_DEBUG_LOG is on but the log file is empty. Errors are likely being captured by PHP\'s own error_log() destination instead. Inspect alternative_logs_found for non-zero sizes.',
			);
		};

		wp_register_ability( 'riot/read-debug-log', array(
			'label'       => 'Read debug log',
			'description' => 'Read the tail of wp-content/debug.log with safety caps and filters. Returns whether logging is enabled and the log file path so the agent can diagnose silent failures without SSH. Pass since_timestamp to read only new entries. v1.9.12 §9: when the log is missing or empty, also surfaces log_diagnostic with the PHP error_log path and any alternative logs found, so an agent that hits an empty default log knows immediately where else to look.',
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
			'execute_callback' => function ( $input ) use ( $riot_debug_log_diagnostic ) {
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
						array(
							'log_path_expected' => $log_path,
							'log_diagnostic'    => $riot_debug_log_diagnostic( $log_path ),
						)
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
						'log_diagnostic' => $riot_debug_log_diagnostic( $log_path ),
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

				$out = array(
					'log_enabled'    => true,
					'log_path'       => $log_path,
					'log_writable'   => $writable,
					'log_size_bytes' => (int) $size,
					'lines_returned' => count( $entries ),
					'lines_truncated'=> strlen( $buf ) >= $max_bytes,
					'entries'        => $entries,
				);
				// v1.9.12 §9: surface log_diagnostic whenever the log appears
				// uninformative (zero bytes, or no entries after filtering).
				// Cheap to compute and crucial when the agent hits a dead
				// default log but errors clearly exist elsewhere.
				if ( 0 === (int) $size || 0 === count( $entries ) ) {
					$out['log_diagnostic'] = $riot_debug_log_diagnostic( $log_path );
				}
				return $out;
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

		/* ------------------ v1.9.4: RENDER PROBE ------------------ */

		// v1.9.4 §3: replaces the "load the page in a separate browser tool to
		// verify the write didn't break the page" loop with a single round
		// trip. Hits the post's permalink via wp_remote_get against the
		// internal loopback URL, parses the response, and reports the four
		// things a post-write verifier actually needs: did the request
		// succeed, did Elementor render, did WP throw a critical error, and
		// (when WP_DEBUG_DISPLAY is on) a short excerpt of any fatal trace.
		wp_register_ability( 'riot/render-probe', array(
			'label'       => 'Render probe',
			'description' => 'Fetch a page over HTTP loopback and report whether it renders correctly. Pass post_id (preferred — resolves the permalink automatically) or url (any URL on this site). Returns http_status, body_length, elementor_rendered (was an .elementor container present?), critical_error_detected (was the WP "There has been a critical error" template served?), title, first_h1, fatal_excerpt (first 300 chars of any visible fatal trace when WP_DEBUG_DISPLAY is on), and duration_ms. Use after any Elementor write to close the loop in one call instead of switching to a browser tool.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'post_id' => array( 'type' => 'integer', 'description' => 'Resolve permalink via get_permalink(). One of post_id or url is required.' ),
					'url'     => array( 'type' => 'string', 'description' => 'Absolute URL on this site. Mutually exclusive with post_id.' ),
					'wait_ms' => array( 'type' => 'integer', 'default' => 0, 'description' => 'Sleep this many ms before probing. Useful right after a write where on-disk caches need a moment to invalidate. Cap 5000.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_read,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
				$url     = isset( $input['url'] ) ? (string) $input['url'] : '';
				$wait_ms = isset( $input['wait_ms'] ) ? max( 0, min( 5000, (int) $input['wait_ms'] ) ) : 0;

				if ( $post_id <= 0 && '' === $url ) {
					return riot_error( 'missing_target', 'Provide post_id or url.', 'Pass post_id (preferred) so the plugin resolves the canonical permalink; otherwise pass an absolute URL on this site.' );
				}

				if ( $post_id > 0 ) {
					$post = get_post( $post_id );
					if ( ! $post ) {
						return riot_error( 'not_found', 'Post not found.', 'Confirm post_id with riot/resolve-slug or riot/list-pages.' );
					}
					$url = get_permalink( $post_id );
					if ( ! $url ) {
						return riot_error( 'no_permalink', 'Could not resolve a permalink for the post.', 'The post may be in a status (draft/trash) that does not expose a public URL. Probe by url= instead.' );
					}
				}

				// Constrain to same-host probes. Loopback only — prevents
				// using the plugin as an SSRF stepping stone.
				$home_host    = wp_parse_url( home_url(), PHP_URL_HOST );
				$target_host  = wp_parse_url( $url, PHP_URL_HOST );
				if ( ! $target_host || strtolower( (string) $target_host ) !== strtolower( (string) $home_host ) ) {
					return riot_error( 'cross_host_probe_rejected', 'render-probe only fetches URLs on this site\'s own host.', 'Pass post_id or a URL whose host matches home_url(). Cross-host fetching is intentionally disabled.' );
				}

				if ( $wait_ms > 0 ) {
					usleep( $wait_ms * 1000 );
				}

				$start = microtime( true );
				$resp  = wp_remote_get( $url, array(
					'timeout'     => 10,
					'redirection' => 3,
					'sslverify'   => false, // loopback often uses a cert the host itself doesn't trust
					'user-agent'  => 'riot/render-probe (mcp-toolkit-for-elementor/1.9.4)',
					'headers'     => array(
						'Accept'          => 'text/html,application/xhtml+xml',
						'Accept-Language' => 'en',
						'Cache-Control'   => 'no-cache',
					),
				) );
				$duration_ms = (int) round( ( microtime( true ) - $start ) * 1000 );

				if ( is_wp_error( $resp ) ) {
					return array(
						'url'                     => $url,
						'http_status'             => null,
						'body_length'             => 0,
						'elementor_rendered'      => false,
						'critical_error_detected' => false,
						'title'                   => null,
						'first_h1'                => null,
						'fatal_excerpt'           => null,
						'duration_ms'             => $duration_ms,
						'transport_error'         => $resp->get_error_message(),
					);
				}

				$status = (int) wp_remote_retrieve_response_code( $resp );
				$body   = (string) wp_remote_retrieve_body( $resp );
				$len    = strlen( $body );

				// Critical-error template detection. WP outputs a
				// <div class="wp-die-message"> wrapper on fatal_handler
				// rendering, plus the visible header text used since 5.2.
				$critical = ( false !== strpos( $body, 'wp-die-message' ) )
					|| ( false !== strpos( $body, 'There has been a critical error on this website' ) );

				// Elementor render detection. Modern Elementor emits at
				// least one element with class="elementor" plus a
				// data-elementor-type attribute on the document container.
				// Either signal is sufficient — both is the typical case.
				$elementor_rendered = ( false !== strpos( $body, 'class="elementor' ) )
					|| ( false !== strpos( $body, 'data-elementor-type=' ) );

				$title = null;
				if ( preg_match( '#<title[^>]*>(.*?)</title>#is', $body, $m ) ) {
					$title = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
					if ( '' === $title ) $title = null;
				}

				$first_h1 = null;
				if ( preg_match( '#<h1[^>]*>(.*?)</h1>#is', $body, $m ) ) {
					$first_h1 = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
					if ( '' === $first_h1 ) $first_h1 = null;
				}

				// Fatal-trace extraction. Only meaningful when
				// WP_DEBUG_DISPLAY is on; otherwise the body has no trace.
				// Look for the classic "Fatal error:" / "Uncaught" markers
				// and snip ~300 chars from the first occurrence.
				$fatal_excerpt = null;
				if ( $critical || $status >= 500 ) {
					foreach ( array( 'Fatal error:', 'Uncaught ', 'PHP Parse error', 'TypeError' ) as $needle ) {
						$pos = strpos( $body, $needle );
						if ( false !== $pos ) {
							$fatal_excerpt = trim( wp_strip_all_tags( substr( $body, $pos, 300 ) ) );
							break;
						}
					}
				}

				return array(
					'url'                     => $url,
					'http_status'             => $status,
					'body_length'             => $len,
					'elementor_rendered'      => (bool) $elementor_rendered,
					'critical_error_detected' => (bool) $critical,
					'title'                   => $title,
					'first_h1'                => $first_h1,
					'fatal_excerpt'           => $fatal_excerpt,
					'duration_ms'             => $duration_ms,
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

		/* ------------------ v1.9.6: PLUGIN MANAGEMENT ------------------ */

		// v1.9.6: list/install/update for regular (non-MU) plugins. The
		// permission gates (install_plugins / update_plugins) are exactly the
		// caps the WP admin Plugins screen uses, so this surface adds no new
		// authorization risk — it just exposes existing admin functionality
		// over MCP. The self-install/self-update guards exist because the
		// active PHP file cannot be safely replaced mid-request.

		wp_register_ability( 'riot/list-installed-plugins', array(
			'label'       => 'List installed plugins',
			'description' => 'Returns every installed (non-MU) plugin with file, name, version, active state, and whether an update is available. Use riot/list-mu-plugins for must-use plugins and drop-ins.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'refresh_updates' => array( 'type' => 'boolean', 'default' => false, 'description' => 'When true, force wp_update_plugins() to refresh the update-available transient before reading. Adds a wp.org round trip; off by default for speed.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => function () { return current_user_can( 'install_plugins' ); },
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				if ( ! function_exists( 'get_plugins' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				if ( ! empty( $input['refresh_updates'] ) ) {
					wp_clean_plugins_cache( true );
					if ( function_exists( 'wp_update_plugins' ) ) {
						wp_update_plugins();
					}
				}
				$plugins = get_plugins();
				$active  = (array) get_option( 'active_plugins', array() );
				$net_active = is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', array() ) : array();
				$update_data = get_site_transient( 'update_plugins' );
				$updates = isset( $update_data->response ) && is_array( $update_data->response ) ? $update_data->response : array();
				$out = array();
				foreach ( $plugins as $file => $data ) {
					$update_obj = isset( $updates[ $file ] ) ? $updates[ $file ] : null;
					$out[] = array(
						'file'             => $file,
						'name'             => isset( $data['Name'] ) ? $data['Name'] : $file,
						'version'          => isset( $data['Version'] ) ? $data['Version'] : null,
						'description'      => isset( $data['Description'] ) ? wp_strip_all_tags( $data['Description'] ) : '',
						'author'           => isset( $data['Author'] ) ? wp_strip_all_tags( $data['Author'] ) : '',
						'active'           => in_array( $file, $active, true ),
						'network_active'   => isset( $net_active[ $file ] ),
						'update_available' => null !== $update_obj,
						'latest_version'   => $update_obj ? ( isset( $update_obj->new_version ) ? $update_obj->new_version : null ) : null,
						'update_package'   => $update_obj ? ( isset( $update_obj->package ) ? $update_obj->package : null ) : null,
					);
				}
				return array(
					'plugins'             => $out,
					'count'               => count( $out ),
					'self_plugin_file'    => plugin_basename( __FILE__ ),
					'file_mods_disabled'  => defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS,
					'filesystem_method'   => function_exists( 'get_filesystem_method' ) ? get_filesystem_method() : 'unknown',
				);
			},
		) );

		// Shared helper for install + update: peek into a downloaded zip and
		// return its top-level folder name, so we can refuse to clobber the
		// running plugin's own directory before any deploy happens.
		//
		// v1.9.9: tries ZipArchive (PHP zip extension) first, then falls
		// back to PclZip (pure-PHP, ships with WP core in
		// wp-admin/includes/class-pclzip.php). This mirrors WordPress's own
		// unzip_file() behavior — many managed hosts ship without the zip
		// extension, and WP itself uses PclZip in that case.
		$riot_zip_top_folder = function ( $local_zip_path ) {
			// Preferred path: ZipArchive (faster, lower memory).
			if ( class_exists( 'ZipArchive' ) ) {
				$zip = new ZipArchive();
				if ( true === $zip->open( $local_zip_path ) ) {
					$first = $zip->getNameIndex( 0 );
					$zip->close();
					if ( ! is_string( $first ) || '' === $first ) {
						return new WP_Error( 'zip_empty', 'Plugin zip appears to be empty.', array( 'reader' => 'ZipArchive' ) );
					}
					$parts = explode( '/', $first );
					return $parts[0];
				}
				// fall through to PclZip on open failure
			}
			// Fallback: PclZip (ships with WordPress core).
			if ( ! class_exists( 'PclZip' ) ) {
				require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
			}
			if ( ! class_exists( 'PclZip' ) ) {
				return new WP_Error( 'no_zip_reader', 'Neither ZipArchive nor PclZip is available to read the plugin zip.', array( 'recovery_hint' => 'WordPress core ships PclZip at wp-admin/includes/class-pclzip.php — this should never be missing. Reinstall WordPress core.' ) );
			}
			$archive = new \PclZip( $local_zip_path );
			$list = $archive->listContent();
			if ( ! is_array( $list ) || empty( $list ) ) {
				$err = method_exists( $archive, 'errorInfo' ) ? (string) $archive->errorInfo( true ) : '';
				return new WP_Error( 'zip_open_failed', 'Could not read plugin zip via PclZip.', array( 'recovery_hint' => 'Confirm the file is a valid zip.', 'pclzip_error' => $err ) );
			}
			$first_entry = isset( $list[0]['filename'] ) ? (string) $list[0]['filename'] : '';
			if ( '' === $first_entry ) {
				return new WP_Error( 'zip_empty', 'Plugin zip appears to be empty.', array( 'reader' => 'PclZip' ) );
			}
			$parts = explode( '/', $first_entry );
			return $parts[0];
		};

		// Shared pre-flight: capability already checked by permission_callback;
		// here we check site-level constants and filesystem mode.
		$riot_plugin_writes_allowed = function () {
			if ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
				return riot_error(
					'file_mods_disabled',
					'DISALLOW_FILE_MODS is enabled on this site.',
					'Remove the DISALLOW_FILE_MODS constant from wp-config.php to enable plugin install/update via MCP. This is the same gate that disables the WP admin Plugins UI.'
				);
			}
			if ( ! function_exists( 'get_filesystem_method' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			$method = get_filesystem_method();
			if ( 'direct' !== $method ) {
				return riot_error(
					'non_direct_filesystem',
					'WP filesystem method is "' . $method . '", not "direct".',
					'Plugin install via MCP requires FS_METHOD=direct so PHP can write to wp-content/plugins without an FTP/SSH credentials prompt. Set FS_METHOD in wp-config.php, fix the wp-content/plugins directory permissions so the PHP user can write to it, or use the WP admin Upload Plugin UI instead.'
				);
			}
			return true;
		};

		// v1.9.8: resolve a plugin zip from either a URL or a base64-encoded
		// blob to a local temp path. Caller is responsible for @unlink on the
		// returned path. Returns string path on success, WP_Error on failure.
		// `source` is inferred when absent: url present → "url"; data present
		// → "base64"; otherwise an error is returned.
		$riot_resolve_plugin_zip = function ( $input, $max_bytes = 67108864 ) {
			$source = isset( $input['source'] ) ? (string) $input['source'] : '';
			if ( '' === $source ) {
				if ( ! empty( $input['url'] ) ) {
					$source = 'url';
				} elseif ( ! empty( $input['data'] ) ) {
					$source = 'base64';
				}
			}
			if ( ! function_exists( 'download_url' ) || ! function_exists( 'wp_tempnam' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}

			if ( 'url' === $source ) {
				if ( empty( $input['url'] ) ) {
					return riot_error( 'missing_url', 'source=url requires url.', '' );
				}
				$url = (string) $input['url'];
				if ( ! preg_match( '#^https?://#i', $url ) ) {
					return riot_error( 'invalid_url', 'url must be an absolute http(s) URL.', '' );
				}
				$tmp = download_url( $url, 60 );
				if ( is_wp_error( $tmp ) ) return $tmp;
				if ( filesize( $tmp ) > $max_bytes ) {
					$size = filesize( $tmp );
					@unlink( $tmp );
					return riot_error( 'too_large', sprintf( 'Downloaded zip is %d bytes; limit is %d.', $size, $max_bytes ), 'Raise max_bytes or pick a smaller zip.' );
				}
				return $tmp;
			}

			if ( 'base64' === $source ) {
				if ( empty( $input['data'] ) || ! is_string( $input['data'] ) ) {
					return riot_error( 'missing_data', 'source=base64 requires data (base64-encoded plugin zip).', '' );
				}
				$b64 = preg_replace( '#^data:[^;]+;base64,#i', '', (string) $input['data'] );
				$decoded = base64_decode( (string) $b64, true );
				if ( false === $decoded ) {
					return riot_error( 'invalid_base64', 'data is not valid base64.', '' );
				}
				if ( strlen( $decoded ) > $max_bytes ) {
					return riot_error( 'too_large', sprintf( 'Decoded payload is %d bytes; limit is %d.', strlen( $decoded ), $max_bytes ), 'Raise max_bytes or pick a smaller zip.' );
				}
				$tmp = wp_tempnam( 'plugin-' . wp_generate_uuid4() . '.zip' );
				if ( ! $tmp ) {
					return riot_error( 'tmpfile_failed', 'wp_tempnam returned empty.', '' );
				}
				if ( false === file_put_contents( $tmp, $decoded ) ) {
					@unlink( $tmp );
					return riot_error( 'tmpfile_write_failed', 'Could not write decoded bytes to temp file.', '' );
				}
				return $tmp;
			}

			return riot_error( 'missing_source', 'Provide source ("url" or "base64") together with url or data.', 'Pass source="url" + url=..., or source="base64" + data=<base64-encoded-zip>.' );
		};

		wp_register_ability( 'riot/install-plugin', array(
			'label'       => 'Install plugin',
			'description' => 'Install a plugin from either a zip URL (source=url) or a base64-encoded zip blob (source=base64, v1.9.8). WP unpacks into wp-content/plugins and returns the resulting plugin file path (the WP-internal identifier used by activate-plugin / update-plugin). Pass overwrite=true to re-install over an existing plugin (e.g. to deploy a new build of your own plugin from CI). Installing or overwriting THIS plugin (mcp-toolkit-for-elementor) is refused by default; pass allow_self_update=true (v1.9.11) to opt in. WP itself supports self-updates via Plugins → Update Now — the same flow is safe here, but the flag exists so a stray call cannot accidentally redeploy this plugin.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				// v1.9.8: neither url nor data is strictly required at the
				// schema level. The resolver enforces "source + payload" and
				// infers source when only url or data is given.
				'properties' => array(
					'source'            => array( 'type' => 'string', 'description' => '"url" or "base64". Optional — inferred from url/data when omitted.' ),
					'url'               => array( 'type' => 'string', 'description' => 'Absolute HTTP(S) URL of the plugin .zip. Required when source=url.' ),
					'data'              => array( 'type' => 'string', 'description' => 'Base64-encoded plugin zip. Required when source=base64. v1.9.8 — use this to deploy a local zip without an external URL.' ),
					'activate'          => array( 'type' => 'boolean', 'default' => false, 'description' => 'Activate the plugin after install. Skipped if install fails.' ),
					'overwrite'         => array( 'type' => 'boolean', 'default' => false, 'description' => 'Replace an existing plugin folder if it already exists. Required when re-deploying an already-installed plugin via this ability.' ),
					'allow_self_update' => array( 'type' => 'boolean', 'default' => false, 'description' => 'v1.9.11: opt in to allow this call to overwrite THIS plugin (mcp-toolkit-for-elementor) on disk. Default rejects to prevent stray calls from redeploying the toolkit. The actual mechanics are the same as WP admin\'s Plugins → Update Now on the active plugin.' ),
					'max_bytes'         => array( 'type' => 'integer', 'default' => 67108864, 'description' => 'Per-call size cap on the (decoded) zip. Default 64MB. Reject larger payloads before any disk write.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => function () { return current_user_can( 'install_plugins' ); },
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) use ( $riot_zip_top_folder, $riot_plugin_writes_allowed, $riot_resolve_plugin_zip ) {
				$pre = $riot_plugin_writes_allowed();
				if ( is_wp_error( $pre ) ) return $pre;

				$activate  = ! empty( $input['activate'] );
				$overwrite = ! empty( $input['overwrite'] );
				$allow_self = ! empty( $input['allow_self_update'] );
				$max_bytes = isset( $input['max_bytes'] ) ? max( 1, (int) $input['max_bytes'] ) : 67108864;

				if ( ! function_exists( 'get_plugins' ) )          require_once ABSPATH . 'wp-admin/includes/plugin.php';
				if ( ! class_exists( 'Plugin_Upgrader' ) )         require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
				if ( ! class_exists( 'WP_Ajax_Upgrader_Skin' ) )   require_once ABSPATH . 'wp-admin/includes/class-wp-ajax-upgrader-skin.php';

				$tmp = $riot_resolve_plugin_zip( $input, $max_bytes );
				if ( is_wp_error( $tmp ) ) return $tmp;

				$top = $riot_zip_top_folder( $tmp );
				if ( is_wp_error( $top ) ) { @unlink( $tmp ); return $top; }

				$self_folder = dirname( plugin_basename( __FILE__ ) );
				if ( $self_folder === $top && ! $allow_self ) {
					@unlink( $tmp );
					return riot_error(
						'self_install_prohibited',
						'Installing or overwriting THIS plugin (' . $self_folder . ') via MCP is refused by default.',
						'Pass allow_self_update=true (v1.9.11) to opt in. This is the same mechanic WP admin Plugins → Update Now uses on the active plugin; it works in practice because PHP loads the active file into memory at request start.'
					);
				}

				$skin     = new \WP_Ajax_Upgrader_Skin();
				$upgrader = new \Plugin_Upgrader( $skin );
				$result   = $upgrader->install( $tmp, array(
					'overwrite_package' => $overwrite,
					'clear_destination' => $overwrite,
				) );
				@unlink( $tmp );

				if ( is_wp_error( $result ) )                  return $result;
				if ( is_wp_error( $skin->result ) )            return $skin->result;
				if ( false === $result || $skin->get_errors()->has_errors() ) {
					return riot_error(
						'install_failed',
						'Plugin install failed.',
						'WP messages: ' . implode( '; ', (array) $skin->get_error_messages() )
					);
				}

				$installed_file = $upgrader->plugin_info();
				if ( ! $installed_file ) {
					return riot_error( 'install_unknown', 'Install completed but the resulting plugin file could not be determined.', 'Call riot/list-installed-plugins to find the new entry.' );
				}

				$activated = false;
				$activation_error = null;
				if ( $activate ) {
					$act = activate_plugin( $installed_file );
					if ( is_wp_error( $act ) ) {
						$activation_error = $act->get_error_message();
					} else {
						$activated = true;
					}
				}

				$plugins = get_plugins();
				$meta    = isset( $plugins[ $installed_file ] ) ? $plugins[ $installed_file ] : array();

				return array(
					'installed'        => true,
					'plugin_file'      => $installed_file,
					'name'             => isset( $meta['Name'] ) ? $meta['Name'] : null,
					'version'          => isset( $meta['Version'] ) ? $meta['Version'] : null,
					'overwrite_used'   => $overwrite,
					'activated'        => $activated,
					'activation_error' => $activation_error,
				);
			},
		) );

		wp_register_ability( 'riot/update-plugin', array(
			'label'       => 'Update plugin',
			'description' => 'Update an installed plugin. Three modes: (1) wp.org — pass plugin only and the latest version from wp.org is fetched via Plugin_Upgrader::upgrade(); (2) zip url — pass plugin and url (or source="url" + url) and the provided zip is installed with overwrite=true; (3) base64 — pass plugin and source="base64" + data=<base64-encoded-zip> (v1.9.8) to deploy a local zip without external hosting. Self-update of THIS plugin (mcp-toolkit-for-elementor) is refused by default; pass allow_self_update=true (v1.9.11) to opt in.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'plugin' ),
				'properties' => array(
					'plugin'            => array( 'type' => 'string', 'description' => 'Plugin file path as reported by riot/list-installed-plugins, e.g. "elementor/elementor.php".' ),
					'source'            => array( 'type' => 'string', 'description' => '"url" or "base64". Optional — inferred from url/data when omitted. Absent: wp.org upgrade.' ),
					'url'               => array( 'type' => 'string', 'description' => 'Plugin zip URL. Triggers overwrite-install instead of the wp.org path.' ),
					'data'              => array( 'type' => 'string', 'description' => 'Base64-encoded plugin zip (v1.9.8). Triggers overwrite-install. Use to deploy a local build without external hosting.' ),
					'allow_self_update' => array( 'type' => 'boolean', 'default' => false, 'description' => 'v1.9.11: opt in to allow this call to update THIS plugin (mcp-toolkit-for-elementor) in place. Default rejects so stray calls cannot accidentally redeploy the toolkit. The mechanics are the same as WP admin\'s Plugins → Update Now on the active plugin.' ),
					'max_bytes'         => array( 'type' => 'integer', 'default' => 67108864, 'description' => 'Per-call size cap on the (decoded) zip. Default 64MB.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => function () { return current_user_can( 'update_plugins' ); },
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) use ( $riot_zip_top_folder, $riot_plugin_writes_allowed, $riot_resolve_plugin_zip ) {
				$pre = $riot_plugin_writes_allowed();
				if ( is_wp_error( $pre ) ) return $pre;

				$plugin_file = (string) $input['plugin'];
				$max_bytes   = isset( $input['max_bytes'] ) ? max( 1, (int) $input['max_bytes'] ) : 67108864;
				$allow_self  = ! empty( $input['allow_self_update'] );

				if ( '' === $plugin_file ) {
					return riot_error( 'missing_plugin', 'plugin (the plugin file path) is required.', 'List installed plugins via riot/list-installed-plugins to find the file path.' );
				}
				if ( plugin_basename( __FILE__ ) === $plugin_file && ! $allow_self ) {
					return riot_error(
						'self_update_prohibited',
						'Updating THIS plugin (' . $plugin_file . ') via MCP is refused by default.',
						'Pass allow_self_update=true (v1.9.11) to opt in. The mechanics are the same as WP admin Plugins → Update Now on the active plugin: PHP has the current file content in memory for this request, the upgrader replaces files on disk, and the next request picks up the new code.'
					);
				}

				if ( ! function_exists( 'get_plugins' ) )        require_once ABSPATH . 'wp-admin/includes/plugin.php';
				if ( ! function_exists( 'download_url' ) )       require_once ABSPATH . 'wp-admin/includes/file.php';
				if ( ! class_exists( 'Plugin_Upgrader' ) )       require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
				if ( ! class_exists( 'WP_Ajax_Upgrader_Skin' ) ) require_once ABSPATH . 'wp-admin/includes/class-wp-ajax-upgrader-skin.php';

				$plugins = get_plugins();
				if ( ! isset( $plugins[ $plugin_file ] ) ) {
					return riot_error( 'not_installed', 'No plugin matches "' . $plugin_file . '".', 'Confirm the file path with riot/list-installed-plugins.' );
				}
				$previous_version = isset( $plugins[ $plugin_file ]['Version'] ) ? $plugins[ $plugin_file ]['Version'] : null;

				$skin     = new \WP_Ajax_Upgrader_Skin();
				$upgrader = new \Plugin_Upgrader( $skin );

				// Explicit-zip mode: any of source / url / data → resolve to a
				// local path and overwrite-install. v1.9.8 added base64 support.
				$explicit_zip = ! empty( $input['source'] ) || ! empty( $input['url'] ) || ! empty( $input['data'] );

				if ( $explicit_zip ) {
					$tmp = $riot_resolve_plugin_zip( $input, $max_bytes );
					if ( is_wp_error( $tmp ) ) return $tmp;
					$top = $riot_zip_top_folder( $tmp );
					if ( is_wp_error( $top ) ) { @unlink( $tmp ); return $top; }
					$self_folder = dirname( plugin_basename( __FILE__ ) );
					if ( $self_folder === $top && ! $allow_self ) {
						@unlink( $tmp );
						return riot_error(
							'self_update_prohibited',
							'The zip\'s top folder (' . $top . ') matches THIS plugin. Self-update via MCP is refused by default.',
							'Pass allow_self_update=true (v1.9.11) to opt in.'
						);
					}
					$result = $upgrader->install( $tmp, array(
						'overwrite_package' => true,
						'clear_destination' => true,
					) );
					@unlink( $tmp );
				} else {
					// wp.org mode — refresh transient then upgrade.
					wp_clean_plugins_cache( true );
					if ( function_exists( 'wp_update_plugins' ) ) wp_update_plugins();
					$update_data = get_site_transient( 'update_plugins' );
					if ( ! isset( $update_data->response[ $plugin_file ] ) ) {
						return riot_error(
							'no_update_available',
							'wp.org reports no update available for ' . $plugin_file . '.',
							'Pass url= to force-install a specific zip (e.g. for non-wp.org plugins or to deploy a custom build).'
						);
					}
					$result = $upgrader->upgrade( $plugin_file );
				}

				if ( is_wp_error( $result ) )       return $result;
				if ( is_wp_error( $skin->result ) ) return $skin->result;
				if ( false === $result || $skin->get_errors()->has_errors() ) {
					return riot_error(
						'update_failed',
						'Plugin update failed.',
						'WP messages: ' . implode( '; ', (array) $skin->get_error_messages() )
					);
				}

				wp_clean_plugins_cache( true );
				$plugins_after = get_plugins();
				$new_version   = isset( $plugins_after[ $plugin_file ]['Version'] ) ? $plugins_after[ $plugin_file ]['Version'] : null;

				return array(
					'updated'          => true,
					'plugin_file'      => $plugin_file,
					'previous_version' => $previous_version,
					'new_version'      => $new_version,
					'source'           => $explicit_zip ? ( ! empty( $input['data'] ) || ( isset( $input['source'] ) && 'base64' === $input['source'] ) ? 'base64' : 'url' ) : 'wp_org',
				);
			},
		) );

		// v1.9.10: delete an installed plugin. Closes the
		// install/update/delete loop so test plugins, abandoned dependencies,
		// and CI scratch installs can all be cleaned up through MCP. Permission
		// is delete_plugins — exactly the cap the WP admin Delete link uses.
		// Refuses to delete THIS plugin (would terminate the MCP server while
		// it's running).
		wp_register_ability( 'riot/delete-plugin', array(
			'label'       => 'Delete plugin',
			'description' => 'Uninstall an installed plugin. Auto-deactivates first if the plugin is active. Requires confirm=true to fire (safety latch — a typo on plugin path should not silently delete something). Refuses to delete THIS plugin (mcp-toolkit-for-elementor); use the WP admin Plugins screen for that. Plugins that register an uninstall hook will run it; their data may or may not be removed depending on the plugin\'s implementation.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'plugin', 'confirm' ),
				'properties' => array(
					'plugin'  => array( 'type' => 'string', 'description' => 'Plugin file path as reported by riot/list-installed-plugins, e.g. "akismet/akismet.php".' ),
					'confirm' => array( 'type' => 'boolean', 'description' => 'Must be true. Safety latch against accidental deletion.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => function () { return current_user_can( 'delete_plugins' ); },
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) use ( $riot_plugin_writes_allowed ) {
				$pre = $riot_plugin_writes_allowed();
				if ( is_wp_error( $pre ) ) return $pre;

				$plugin_file = isset( $input['plugin'] ) ? (string) $input['plugin'] : '';
				if ( '' === $plugin_file ) {
					return riot_error( 'missing_plugin', 'plugin (the plugin file path) is required.', 'List installed plugins via riot/list-installed-plugins to find the file path.' );
				}
				if ( empty( $input['confirm'] ) ) {
					return riot_error( 'confirm_required', 'confirm=true is required to delete a plugin.', 'This is a safety latch — re-run with confirm=true if you are sure.' );
				}
				if ( plugin_basename( __FILE__ ) === $plugin_file ) {
					return riot_error(
						'self_delete_prohibited',
						'Deleting THIS plugin (' . $plugin_file . ') via MCP is not allowed.',
						'It would terminate the MCP server while this request is still running. Use the WP admin Plugins screen → Delete for self-deletion.'
					);
				}

				if ( ! function_exists( 'get_plugins' ) )       require_once ABSPATH . 'wp-admin/includes/plugin.php';
				if ( ! function_exists( 'delete_plugins' ) )    require_once ABSPATH . 'wp-admin/includes/plugin.php';
				if ( ! function_exists( 'request_filesystem_credentials' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';

				$plugins = get_plugins();
				if ( ! isset( $plugins[ $plugin_file ] ) ) {
					return riot_error( 'not_installed', 'No plugin matches "' . $plugin_file . '".', 'Confirm the file path with riot/list-installed-plugins.' );
				}
				$meta             = $plugins[ $plugin_file ];
				$previous_version = isset( $meta['Version'] ) ? $meta['Version'] : null;
				$name             = isset( $meta['Name'] ) ? $meta['Name'] : $plugin_file;

				// Deactivate first if active. delete_plugins() does not do this
				// itself; calling it on an active plugin can leave the site in
				// a partial state.
				$was_active = is_plugin_active( $plugin_file );
				if ( $was_active ) {
					deactivate_plugins( array( $plugin_file ), /* silent */ true );
				}

				$result = delete_plugins( array( $plugin_file ) );
				if ( is_wp_error( $result ) ) return $result;
				if ( false === $result ) {
					// Re-activate if we deactivated but couldn't delete, to
					// leave the site in the state we found it.
					if ( $was_active ) {
						activate_plugin( $plugin_file );
					}
					return riot_error(
						'delete_failed',
						'delete_plugins() returned false for ' . $plugin_file . '.',
						'Common causes: filesystem permissions on wp-content/plugins, or the plugin\'s uninstall hook failed. Check the debug log via riot/read-debug-log.'
					);
				}

				return array(
					'deleted'          => true,
					'plugin_file'      => $plugin_file,
					'name'             => $name,
					'previous_version' => $previous_version,
					'was_active'       => $was_active,
				);
			},
		) );

		/* ------------------ v1.8 PHASE 2: SAFETY + COMPOSITE WORKFLOW ------------------ */

		wp_register_ability( 'riot/snapshot-post', array(
			'label'       => 'Snapshot post',
			'description' => 'Capture a post + all (or selected) meta into a recoverable snapshot before a risky write. Returns snapshot_id usable with riot/restore-post-snapshot. Snapshots auto-prune after ttl_days (default 7, cap 90). Pair with riot/elementor-push (snapshot_before=true) for an inline snapshot+write flow. v1.9.12 §7: accepts either post_id or id.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'properties' => array(
					'post_id'           => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside id (alias).' ),
					'id'                => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside post_id (alias).' ),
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
					$post_id = riot_resolve_post_id( $input );
					if ( $post_id <= 0 ) return riot_error( 'missing_post_id', 'post_id (or id) is required.', '' );
					return riot_snapshot_capture(
						$post_id,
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
						// v1.9.2 §1: _elementor_data is the ONE Elementor meta
						// key stored as a JSON STRING in postmeta (matching the
						// elementor-push and update-post-meta write convention).
						// wp_slash compensates for WP's wp_unslash inside
						// update_metadata() so Unicode escapes (<) and
						// quote escapes survive the round-trip.
						//
						// Every other meta key — _elementor_page_settings,
						// __elementor_forms_snapshot, _elementor_controls_usage,
						// etc. — is stored as a PHP SERIALIZED ARRAY by
						// WordPress. update_post_meta() handles maybe_serialize()
						// internally; pass arrays through unchanged.
						//
						// Pre-1.9.2 this branch JSON-encoded ALL arrays/objects,
						// which stored _elementor_page_settings as a literal JSON
						// string. Elementor then threw TypeError: Cannot access
						// offset of type string on string at
						// settings/page/manager.php:255 — the symptom that
						// motivated this patch.
						if ( '_elementor_data' === $k ) {
							if ( is_array( $v ) || is_object( $v ) ) {
								$v = wp_json_encode( $v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
							}
							update_post_meta( $post_id, $k, wp_slash( (string) $v ) );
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
			'description' => 'Pre-write linter for _elementor_data. Catches double-quoted HTML attributes, literal newlines in widget html, top-level containers missing zero padding or carrying flex settings, unknown widget types, and duplicate/missing element ids. Pass data inline (decoded array or JSON string), or post_id to validate the page\'s currently-stored _elementor_data without round-tripping the full tree. Use before riot/elementor-push to avoid blank-page failures, or as a defensive check immediately after a write.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'       => 'object',
				// v1.9.5 §5: neither field is strictly required at the schema
				// level. execute_callback enforces "at least one of data /
				// post_id supplied" so the wrapper doesn't pre-reject a valid
				// post_id-only call as missing "data".
				'properties' => array(
					'data'    => array( 'description' => 'Decoded array (preferred) or raw JSON string. Optional when post_id is provided.' ),
					'post_id' => array( 'type' => 'integer', 'description' => 'v1.9.5 §5: validate the _elementor_data stored on this post. Cheaper than fetching the tree to your context first. data wins if both are passed.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_read,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				if ( array_key_exists( 'data', $input ) && null !== $input['data'] ) {
					return riot_validate_elementor_data( $input['data'] );
				}
				$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
				if ( $post_id <= 0 ) {
					return riot_error(
						'missing_target',
						'Provide data or post_id.',
						'Pass data (array or JSON string) to validate an inline payload, or post_id to validate the post\'s stored _elementor_data.'
					);
				}
				if ( ! get_post( $post_id ) ) {
					return riot_error( 'not_found', 'Post not found.', 'Confirm post_id with riot/resolve-slug or riot/list-pages.' );
				}
				$stored = get_post_meta( $post_id, '_elementor_data', true );
				if ( '' === $stored || null === $stored ) {
					return riot_error(
						'no_elementor_data',
						'Post has no _elementor_data stored.',
						'This page may not be built with Elementor, or _elementor_data was deleted. Check with riot/get-post-meta { post_id, meta_key: "_elementor_data" }.'
					);
				}
				return riot_validate_elementor_data( $stored );
			},
		) );

		wp_register_ability( 'riot/elementor-push', array(
			'label'       => 'Push Elementor page (composite)',
			'description' => 'Single-call composite that writes _elementor_data, clears the CSS cache, sets _elementor_edit_mode=builder, optionally validates first, optionally snapshots first, and reads back the stored tree with a new version_hash. Replaces the canonical 4-call write sequence with one round trip. Supports optimistic concurrency (expected_version) and idempotency (idempotency_key). v1.9.12 §7: accepts either post_id or id.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'data' ),
				'properties' => array(
					'post_id'           => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside id (alias).' ),
					'id'                => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside post_id (alias).' ),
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
					$post_id = riot_resolve_post_id( $input );
					if ( $post_id <= 0 ) return riot_error( 'missing_post_id', 'post_id (or id) is required.', '' );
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

		/* ------------------ v1.9.13 §8: ELEMENTOR INSERT WIDGET ------------------ */

		// v1.9.13: structural insert into _elementor_data. The pre-v1.9.13
		// workflow for "add a widget next to an existing one" was either
		// (a) replace-in-page on an anchor string in the JSON (fragile, breaks
		// if anyone edits the page in the Elementor UI) or (b) elementor-push
		// the entire tree with the new widget spliced in (heavy, requires
		// holding the whole tree in context). This ability finds the anchor
		// by Elementor's own element id and splices the new widget in by
		// position, then validates the resulting tree, then writes back.
		wp_register_ability( 'riot/elementor-insert-widget', array(
			'label'       => 'Insert widget into Elementor page',
			'description' => 'Insert (or replace) a widget/container in an existing Elementor page by anchor element id. Five positions: before (sibling before anchor), after (sibling after anchor), prepend_to_children (first child of anchor container), append_to_children (last child of anchor container), replace (overwrite anchor entirely). Element ids are auto-generated for the inserted widget and any of its children that lack an id. The modified tree is validated via riot/validate-elementor-data before any write; validation failure aborts with the same payload structure. Returns the new widget id, the parent path, and the post\'s new version_hash.',
			'category'    => 'riot-data',
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'anchor_id', 'position', 'widget' ),
				'properties' => array(
					'post_id'         => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside id (alias).' ),
					'id'              => array( 'type' => 'integer', 'description' => 'Post identifier. Accepted alongside post_id (alias).' ),
					'anchor_id'       => array( 'type' => 'string', 'description' => 'The Elementor element id (data-id attribute / "id" field in _elementor_data) to insert relative to. Find via riot/get-post-meta { meta_key: "_elementor_data" } and look for "id" keys, or via the rendered HTML\'s data-id attributes.' ),
					'position'        => array( 'type' => 'string', 'description' => 'One of: before | after | prepend_to_children | append_to_children | replace. The two _to_children variants require the anchor to be a container (have an "elements" array).' ),
					'widget'          => array( 'type' => 'object', 'description' => 'The element to insert. Must have elType (e.g. "widget", "container", "section", "column"). Widgets also need widgetType (e.g. "html", "heading"). Settings go under "settings". Children go under "elements". An id is auto-generated if absent; nested elements without ids are also filled in.' ),
					'snapshot_before' => array( 'type' => 'boolean', 'default' => false, 'description' => 'When true, capture a snapshot before the write. Recommended for higher-risk inserts.' ),
					'snapshot_label'  => array( 'type' => 'string', 'description' => 'Label for the snapshot when snapshot_before=true.' ),
					'validate'        => array( 'type' => 'boolean', 'default' => true, 'description' => 'Run validate-elementor-data on the modified tree before writing. Strongly recommended.' ),
					'expected_version'=> array( 'type' => 'string', 'description' => 'sha1 from a prior read. Rejected with version_conflict if stale.' ),
					'idempotency_key' => array( 'type' => 'string', 'description' => 'Replay protection within 5 min.' ),
					'return_state'    => array( 'type' => 'boolean', 'default' => false, 'description' => 'When true, include the full stored_data tree in the response. Off by default to keep responses small.' ),
				),
			),
			'output_schema' => array( 'type' => 'object' ),
			'permission_callback' => $can_write,
			'meta' => $mcp_public,
			'execute_callback' => function ( $input ) {
				$idem = isset( $input['idempotency_key'] ) ? (string) $input['idempotency_key'] : '';
				return riot_idem_wrap( $idem, function () use ( $input ) {
					$post_id = riot_resolve_post_id( $input );
					if ( $post_id <= 0 ) return riot_error( 'missing_post_id', 'post_id (or id) is required.', '' );
					if ( ! get_post( $post_id ) ) return riot_error( 'not_found', 'Post not found.', 'Confirm post_id with riot/resolve-slug or riot/list-pages.' );

					$anchor_id = isset( $input['anchor_id'] ) ? (string) $input['anchor_id'] : '';
					$position  = isset( $input['position'] )  ? (string) $input['position']  : '';
					$widget    = isset( $input['widget'] )    && is_array( $input['widget'] ) ? $input['widget'] : null;

					if ( '' === $anchor_id ) return riot_error( 'missing_anchor', 'anchor_id is required.', '' );
					if ( null === $widget )  return riot_error( 'missing_widget', 'widget must be an object describing the element to insert.', '' );

					$valid_positions = array( 'before', 'after', 'prepend_to_children', 'append_to_children', 'replace' );
					if ( ! in_array( $position, $valid_positions, true ) ) {
						return riot_error( 'invalid_position', 'position must be one of: ' . implode( ', ', $valid_positions ) . '.', '' );
					}

					$meta_keys_for_hash = array( '_elementor_data', '_elementor_css', '_elementor_edit_mode' );
					$ver_check = riot_expected_version_check( $post_id, isset( $input['expected_version'] ) ? $input['expected_version'] : null, $meta_keys_for_hash );
					if ( is_wp_error( $ver_check ) ) return $ver_check;

					$raw = get_post_meta( $post_id, '_elementor_data', true );
					if ( ! is_string( $raw ) || '' === $raw ) {
						return riot_error( 'no_elementor_data', 'Post has no _elementor_data stored.', 'Build the initial tree via riot/elementor-push first.' );
					}
					$tree = json_decode( $raw, true );
					if ( ! is_array( $tree ) ) {
						return riot_error( 'corrupt_elementor_data', 'Stored _elementor_data is not valid JSON.', 'Run riot/validate-elementor-data { post_id } for details. Restore from snapshot if needed.', array( 'json_error' => json_last_error_msg() ) );
					}

					// Auto-generate ids on the new widget subtree where missing.
					$widget = riot_ensure_element_ids( $widget );
					$new_id = isset( $widget['id'] ) ? (string) $widget['id'] : '';

					// Locate the anchor in the tree. Returns a path of array indices
					// from root down to the anchor's position, or null if not found.
					$path = riot_find_element_path( $tree, $anchor_id );
					if ( null === $path ) {
						return riot_error( 'anchor_not_found', 'No element with id "' . $anchor_id . '" exists in this page\'s _elementor_data.', 'Inspect the tree via riot/get-post-meta { post_id, meta_key: "_elementor_data" } and pick an existing id, or check the rendered HTML\'s data-id attributes.' );
					}

					// Walk the path to get a reference to the anchor's containing array
					// and the anchor element itself.
					$parent_ref  = &$tree;
					$anchor_idx  = $path[ count( $path ) - 1 ];
					for ( $i = 0; $i < count( $path ) - 1; $i++ ) {
						$step = $path[ $i ];
						$parent_ref = &$parent_ref[ $step ];
						if ( isset( $parent_ref['elements'] ) && is_array( $parent_ref['elements'] ) ) {
							$parent_ref = &$parent_ref['elements'];
						}
					}

					// Apply the insert/replace by position.
					switch ( $position ) {
						case 'before':
							array_splice( $parent_ref, $anchor_idx, 0, array( $widget ) );
							break;
						case 'after':
							array_splice( $parent_ref, $anchor_idx + 1, 0, array( $widget ) );
							break;
						case 'replace':
							$parent_ref[ $anchor_idx ] = $widget;
							break;
						case 'prepend_to_children':
							if ( ! isset( $parent_ref[ $anchor_idx ]['elements'] ) || ! is_array( $parent_ref[ $anchor_idx ]['elements'] ) ) {
								$parent_ref[ $anchor_idx ]['elements'] = array();
							}
							array_unshift( $parent_ref[ $anchor_idx ]['elements'], $widget );
							break;
						case 'append_to_children':
							if ( ! isset( $parent_ref[ $anchor_idx ]['elements'] ) || ! is_array( $parent_ref[ $anchor_idx ]['elements'] ) ) {
								$parent_ref[ $anchor_idx ]['elements'] = array();
							}
							$parent_ref[ $anchor_idx ]['elements'][] = $widget;
							break;
					}
					unset( $parent_ref );

					// Validate before writing (default on).
					$validate   = ! array_key_exists( 'validate', $input ) || ! empty( $input['validate'] );
					$validation = array( 'ok' => true, 'errors' => array(), 'warnings' => array(), 'stats' => array() );
					if ( $validate ) {
						$validation = riot_validate_elementor_data( $tree );
						if ( empty( $validation['ok'] ) ) {
							return riot_error(
								'validation_failed',
								'Inserting the widget would break the Elementor data tree. The page was not modified.',
								'See validation.errors. Adjust the widget and retry, or pass validate=false to override (not recommended).',
								array( 'validation' => $validation )
							);
						}
					}

					// Optional snapshot first.
					$snapshot_id = null;
					if ( ! empty( $input['snapshot_before'] ) ) {
						$snap = riot_snapshot_capture( $post_id, isset( $input['snapshot_label'] ) ? (string) $input['snapshot_label'] : 'pre-insert-widget' );
						if ( is_wp_error( $snap ) ) return $snap;
						$snapshot_id = $snap['snapshot_id'];
					}

					$encoded = wp_json_encode( $tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
					if ( ! is_string( $encoded ) ) {
						return riot_error( 'encode_failed', 'Could not JSON-encode the modified Elementor tree.', '', array( 'json_error' => json_last_error_msg() ) );
					}
					update_post_meta( $post_id, '_elementor_data', wp_slash( $encoded ) );
					update_post_meta( $post_id, '_elementor_edit_mode', 'builder' );
					riot_clear_elementor_for_post( $post_id );

					$response = array(
						'executed'             => true,
						'post_id'              => $post_id,
						'inserted_id'          => $new_id,
						'anchor_id'            => $anchor_id,
						'position'             => $position,
						'depth'                => count( $path ),
						'snapshot_id'          => $snapshot_id,
						'validation'           => $validation,
						'version_hash'         => riot_version_hash_post( $post_id, $meta_keys_for_hash ),
						'elementor_version_hash'=> riot_elementor_version_hash( $post_id ),
					);

					if ( ! empty( $input['return_state'] ) ) {
						$response['stored_data'] = $tree;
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
