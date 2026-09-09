<?php
/**
 * Inline category/tag management, add, remove, and search terms
 * directly from the Video Control list table, without opening the
 * post editor or WordPress's own Quick Edit panel.
 *
 * Every handler whitelists the taxonomy against the two this plugin
 * actually owns (never an arbitrary taxonomy name from the request),
 * since these endpoints ultimately call term-creation functions that
 * would otherwise let a request touch taxonomies far outside this
 * plugin's scope.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Term_Manager {

	const NONCE_ACTION = 'nahnu_video_manage_terms';

	public static function init() {
		add_action( 'wp_ajax_nahnu_video_add_term', array( __CLASS__, 'ajax_add_term' ) );
		add_action( 'wp_ajax_nahnu_video_remove_term', array( __CLASS__, 'ajax_remove_term' ) );
		add_action( 'wp_ajax_nahnu_video_search_terms', array( __CLASS__, 'ajax_search_terms' ) );
	}

	/**
	 * Confirms the requested taxonomy is one this plugin actually
	 * manages, returning the validated slug or false. Every handler
	 * below calls this before touching the taxonomy at all.
	 *
	 * @param string $taxonomy
	 * @return string|false
	 */
	private static function validate_taxonomy( $taxonomy ) {
		$allowed = array( Nahnu_Video_Post_Type::TAX_CATEGORY, Nahnu_Video_Post_Type::TAX_TAG );
		return in_array( $taxonomy, $allowed, true ) ? $taxonomy : false;
	}

	/**
	 * Adds a term to a video, either an existing term (passed by ID)
	 * or a brand-new one (passed by name, created on the fly). Existing
	 * terms only require edit_post on that video (matches WordPress's
	 * own default assign_terms capability); creating a new term also
	 * requires manage_categories, same as WordPress requires anywhere
	 * else a new category/tag gets created. This endpoint doesn't
	 * loosen that. It just makes using it faster.
	 */
	public static function ajax_add_term() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		$post_id  = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		$taxonomy = self::validate_taxonomy( sanitize_key( $_POST['taxonomy'] ?? '' ) );
		$raw_term = isset( $_POST['term'] ) ? sanitize_text_field( wp_unslash( $_POST['term'] ) ) : '';

		if ( ! $post_id || ! $taxonomy || '' === trim( $raw_term ) ) {
			wp_send_json_error( array( 'message' => __( 'Missing required data.', 'nahnu-video-for-bunny-stream-bunny-net' ) ) );
		}

		if ( ! self::can_edit_terms( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to edit this video.', 'nahnu-video-for-bunny-stream-bunny-net' ) ), 403 );
		}

		$term_id = self::resolve_or_create_term( $raw_term, $taxonomy );

		if ( is_wp_error( $term_id ) ) {
			wp_send_json_error( array( 'message' => $term_id->get_error_message() ) );
		}

		$result = wp_set_post_terms( $post_id, array( $term_id ), $taxonomy, true ); // true = append, never replace.

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		$term = get_term( $term_id, $taxonomy );

		/**
		 * Fires after a category/tag is attached to a video via the
		 * inline chip editor (Video Control's edit modal).
		 *
		 * @param int    $post_id
		 * @param string $taxonomy nahnu_video_category or nahnu_video_tag.
		 * @param int    $term_id
		 */
		do_action( 'nahnu_video_term_added', $post_id, $taxonomy, $term_id );

		wp_send_json_success(
			array(
				'term' => array(
					'id'   => $term->term_id,
					'name' => $term->name,
					'slug' => $term->slug,
				),
			)
		);
	}

	/**
	 * Whether the current user may add/remove terms on a video,
	 * filterable so a site owner can loosen or tighten this (e.g. allow
	 * a non-editor role that only has custom capabilities) without
	 * forking this class.
	 *
	 * @param int $post_id
	 * @return bool
	 */
	private static function can_edit_terms( $post_id ) {
		/**
		 * @param bool $can_edit
		 * @param int  $post_id
		 * @param int  $user_id
		 */
		return (bool) apply_filters( 'nahnu_video_can_edit_terms', current_user_can( 'edit_post', $post_id ), $post_id, get_current_user_id() );
	}

	/**
	 * @param string $raw_term Either a numeric existing term ID or a term name.
	 * @param string $taxonomy Already validated by the caller.
	 * @return int|WP_Error
	 */
	private static function resolve_or_create_term( $raw_term, $taxonomy ) {
		// Numeric input matching a real term ID in this taxonomy, the
		// case when a suggestion from the autocomplete dropdown was clicked.
		if ( ctype_digit( $raw_term ) ) {
			$existing = get_term( (int) $raw_term, $taxonomy );
			if ( $existing && ! is_wp_error( $existing ) ) {
				return $existing->term_id;
			}
		}

		// Otherwise treat it as a name. Reuse an existing term with that
		// exact name if one exists, so typing a term that already exists
		// attaches it rather than creating a duplicate.
		$existing = get_term_by( 'name', $raw_term, $taxonomy );
		if ( $existing ) {
			return $existing->term_id;
		}

		// Genuinely new term, requires the same capability WordPress
		// itself requires to create a category/tag anywhere else.
		if ( ! current_user_can( 'manage_categories' ) ) {
			return new WP_Error(
				'nahnu_video_cannot_create_term',
				__( 'That doesn\'t exist yet, and you don\'t have permission to create new categories/tags. Ask an admin to add it first.', 'nahnu-video-for-bunny-stream-bunny-net' )
			);
		}

		$created = wp_insert_term( $raw_term, $taxonomy );
		if ( is_wp_error( $created ) ) {
			return $created;
		}

		return (int) $created['term_id'];
	}

	/**
	 * Detaches a single term from a video. Never deletes the term
	 * itself, only the association with this one post, so removing a
	 * tag from a video can't accidentally wipe it off every other video
	 * using it.
	 */
	public static function ajax_remove_term() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		$post_id  = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		$taxonomy = self::validate_taxonomy( sanitize_key( $_POST['taxonomy'] ?? '' ) );
		$term_id  = isset( $_POST['term_id'] ) ? (int) $_POST['term_id'] : 0;

		if ( ! $post_id || ! $taxonomy || ! $term_id ) {
			wp_send_json_error( array( 'message' => __( 'Missing required data.', 'nahnu-video-for-bunny-stream-bunny-net' ) ) );
		}

		if ( ! self::can_edit_terms( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to edit this video.', 'nahnu-video-for-bunny-stream-bunny-net' ) ), 403 );
		}

		$result = wp_remove_object_terms( $post_id, $term_id, $taxonomy );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		/**
		 * Fires after a category/tag is detached from a video.
		 *
		 * @param int    $post_id
		 * @param string $taxonomy
		 * @param int    $term_id
		 */
		do_action( 'nahnu_video_term_removed', $post_id, $taxonomy, $term_id );

		wp_send_json_success();
	}

	/**
	 * Backs the autocomplete dropdown shown while typing in the "+ add"
	 * input, existing terms matching the search string, so someone
	 * reusing "Tutorials" gets it suggested instead of accidentally
	 * creating "tutorials" as a near-duplicate.
	 */
	public static function ajax_search_terms() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'nahnu-video-for-bunny-stream-bunny-net' ) ), 403 );
		}

		$taxonomy = self::validate_taxonomy( sanitize_key( $_POST['taxonomy'] ?? '' ) );
		$search   = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';

		if ( ! $taxonomy ) {
			wp_send_json_error( array( 'message' => __( 'Invalid taxonomy.', 'nahnu-video-for-bunny-stream-bunny-net' ) ) );
		}

		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'search'     => $search,
				'number'     => 10,
			)
		);

		$results = array();
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$results[] = array( 'id' => $term->term_id, 'name' => $term->name, 'slug' => $term->slug );
			}
		}

		wp_send_json_success( array( 'terms' => $results ) );
	}
}
