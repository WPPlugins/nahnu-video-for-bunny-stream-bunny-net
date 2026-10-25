<?php
/**
 * [bunny_video] and [bunny_grid] shortcodes.
 *
 * Deliberately thin: all real rendering logic lives in
 * Nahnu_Video_Render so the Phase 6 block editor's render_callback can
 * reuse the exact same code path. This file's only job is translating
 * shortcode attribute strings (which arrive as untyped strings, e.g.
 * "true"/"1"/"" for booleans) into the typed array Nahnu_Video_Render
 * expects.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nahnu_Video_Shortcodes {

	public static function init() {
		add_shortcode( 'bunny_video', array( __CLASS__, 'render_video_shortcode' ) );
		add_shortcode( 'bunny_grid', array( __CLASS__, 'render_grid_shortcode' ) );
		add_shortcode( 'bunny_playlist', array( __CLASS__, 'render_playlist_shortcode' ) );
	}

	/**
	 * [bunny_video id="..." label="NEW" label_position="top-right"
	 *   note="Updated for 2026" note_position="top-left" autoplay="true"
	 *   preload="true" class="my-class"]
	 *
	 * @param array $atts
	 * @return string
	 */
	public static function render_video_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'id'             => '',
				'label'          => '',
				'label_position' => 'top-right',
				'label_bg'       => '',
				'label_color'    => '',
				'note'           => '',
				'note_position'  => 'top-right',
				'autoplay'       => '',
				'preload'        => '',
				'class'          => '',
				'player'         => '',
			),
			$atts,
			'bunny_video'
		);

		if ( empty( $atts['id'] ) ) {
			return '';
		}

		$render_args = array(
			'id'             => $atts['id'],
			'label'          => sanitize_text_field( $atts['label'] ),
			'label_position' => $atts['label_position'],
			'label_bg'       => sanitize_hex_color( $atts['label_bg'] ),
			'label_color'    => sanitize_hex_color( $atts['label_color'] ),
			'note'           => sanitize_text_field( $atts['note'] ),
			'note_position'  => $atts['note_position'],
			'autoplay'       => self::parse_optional_bool( $atts['autoplay'] ),
			'preload'        => self::parse_optional_bool( $atts['preload'] ),
			'class'          => $atts['class'],
			'player'         => $atts['player'],
		);

		return Nahnu_Video_Render::render_video( $render_args );
	}

	/**
	 * [bunny_grid columns="3" category="tutorials" tag="" count="9"
	 *   orderby="date" order="DESC" class="my-class"]
	 *
	 * @param array $atts
	 * @return string
	 */
	public static function render_grid_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'ids'            => '',
				'columns'        => '',
				'columns_tablet' => '',
				'columns_mobile' => '',
				'category'       => '',
				'tag'            => '',
				'count'          => 9,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'class'          => '',
				'player'         => '',
			),
			$atts,
			'bunny_grid'
		);

		$render_args = array(
			'ids'      => preg_replace( '/[^0-9,]/', '', $atts['ids'] ), // Digits and commas only.
			'category' => sanitize_title( $atts['category'] ),
			'tag'      => sanitize_title( $atts['tag'] ),
			'count'    => (int) $atts['count'],
			'orderby'  => $atts['orderby'],
			'order'    => $atts['order'],
			'class'    => $atts['class'],
			'player'   => $atts['player'],
		);

		// Only pass columns through if explicitly set, leaving them out
		// entirely lets Nahnu_Video_Render fall back to the site-wide
		// default_columns settings rather than a hardcoded value.
		if ( '' !== $atts['columns'] ) {
			$render_args['columns'] = (int) $atts['columns'];
		}
		if ( '' !== $atts['columns_tablet'] ) {
			$render_args['columns_tablet'] = (int) $atts['columns_tablet'];
		}
		if ( '' !== $atts['columns_mobile'] ) {
			$render_args['columns_mobile'] = (int) $atts['columns_mobile'];
		}

		return Nahnu_Video_Render::render_grid( $render_args );
	}

	/**
	 * [bunny_playlist ids="12,45,3" category="tutorials" tag="" count="9"
	 *   orderby="date" order="DESC" columns="4" class="my-class"]
	 *
	 * One live main player on top, a click-to-switch thumbnail grid
	 * below it. Whichever video resolves first (manual "ids" order if
	 * set, otherwise the category/tag query's own order) plays first,
	 * the way the first track in a real playlist does.
	 *
	 * @param array $atts
	 * @return string
	 */
	public static function render_playlist_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'ids'            => '',
				'columns'        => '',
				'columns_tablet' => '',
				'columns_mobile' => '',
				'category'       => '',
				'tag'            => '',
				'count'          => 9,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'class'          => '',
				'player'         => '',
			),
			$atts,
			'bunny_playlist'
		);

		$render_args = array(
			'ids'      => preg_replace( '/[^0-9,]/', '', $atts['ids'] ), // Digits and commas only.
			'category' => sanitize_title( $atts['category'] ),
			'tag'      => sanitize_title( $atts['tag'] ),
			'count'    => (int) $atts['count'],
			'orderby'  => $atts['orderby'],
			'order'    => $atts['order'],
			'class'    => $atts['class'],
			'player'   => $atts['player'],
		);

		if ( '' !== $atts['columns'] ) {
			$render_args['columns'] = (int) $atts['columns'];
		}
		if ( '' !== $atts['columns_tablet'] ) {
			$render_args['columns_tablet'] = (int) $atts['columns_tablet'];
		}
		if ( '' !== $atts['columns_mobile'] ) {
			$render_args['columns_mobile'] = (int) $atts['columns_mobile'];
		}

		return Nahnu_Video_Render::render_playlist( $render_args );
	}

	/**
	 * Shortcode attributes arrive as strings, so a bare presence/absence
	 * check isn't enough to distinguish "not set, use the global default"
	 * from "explicitly set to false." This treats an empty string as
	 * "not set" (returns null) and everything else as an explicit
	 * true/false per WordPress's own truthy-string conventions.
	 *
	 * Public (not private) because the block editor's render_callback
	 * receives the same tri-state string values for autoplay/preload
	 * from its attributes and needs to resolve them identically, one
	 * parsing rule for both entry points.
	 *
	 * @param string $value
	 * @return bool|null
	 */
	public static function parse_optional_bool( $value ) {
		if ( '' === $value ) {
			return null;
		}
		return in_array( strtolower( $value ), array( 'true', '1', 'yes', 'on' ), true );
	}
}
