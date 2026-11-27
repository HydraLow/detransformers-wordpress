<?php
/**
 * Thème Les Détransformers – fonctions.
 *
 * Thème « bloc » (Full Site Editing) : la mise en page est dans /templates et /parts,
 * les couleurs et typographies dans theme.json, le style dans style.css.
 *
 * @package detransformers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DT_THEME_VERSION', '1.0.0' );

/**
 * Réglages du thème.
 */
function dt_setup() {
	add_theme_support( 'wp-block-styles' );
	add_theme_support( 'editor-styles' );
	add_theme_support( 'responsive-embeds' );
	add_theme_support( 'post-thumbnails' );
	add_theme_support( 'custom-logo', array( 'height' => 160, 'width' => 320, 'flex-width' => true, 'flex-height' => true ) );

	// Les styles du site sont aussi chargés dans l'éditeur, pour un rendu identique.
	add_editor_style( array( dt_google_fonts_url(), 'style.css' ) );
}
add_action( 'after_setup_theme', 'dt_setup' );

/**
 * Police Nunito (texte courant) via Google Fonts.
 * La police des titres (Freude) est fournie localement dans assets/fonts et déclarée dans theme.json.
 */
function dt_google_fonts_url() {
	return 'https://fonts.googleapis.com/css2?family=Nunito:ital,wght@0,400;0,600;0,700;0,800;1,400&display=swap';
}

/**
 * Feuilles de style du site.
 */
function dt_enqueue_assets() {
	wp_enqueue_style( 'dt-fonts', dt_google_fonts_url(), array(), null );
	wp_enqueue_style( 'dt-style', get_stylesheet_uri(), array(), DT_THEME_VERSION );
}
add_action( 'wp_enqueue_scripts', 'dt_enqueue_assets' );

/**
 * Autorise l'envoi du logo vectoriel (SVG) dans la médiathèque, pour les administrateurs uniquement.
 */
function dt_allow_svg( $mimes ) {
	if ( current_user_can( 'manage_options' ) ) {
		$mimes['svg'] = 'image/svg+xml';
	}
	return $mimes;
}
add_filter( 'upload_mimes', 'dt_allow_svg' );

function dt_fix_svg_filetype( $data, $file, $filename, $mimes ) {
	if ( current_user_can( 'manage_options' ) && 'svg' === strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) ) ) {
		$data['ext']  = 'svg';
		$data['type'] = 'image/svg+xml';
	}
	return $data;
}
add_filter( 'wp_check_filetype_and_ext', 'dt_fix_svg_filetype', 10, 4 );

/**
 * Lien « Lire la suite » des extraits.
 */
function dt_excerpt_more() {
	return '…';
}
add_filter( 'excerpt_more', 'dt_excerpt_more' );

function dt_excerpt_length() {
	return 26;
}
add_filter( 'excerpt_length', 'dt_excerpt_length' );
