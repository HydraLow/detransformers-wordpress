<?php
/**
 * Plugin Name: Détransformers – installation automatique du site
 * Description: Configure WordPress, installe Contact Form 7, importe les médias de l'association, active le thème et crée pages, articles, menu et formulaire. S'exécute une seule fois dans l'administration, puis reste inactif.
 * Version: 1.0.0
 * Author: Loïc PEINY – BUT MMI
 *
 * Fonctionnement : au premier chargement de l'administration par un administrateur,
 * le script exécute 4 étapes, chacune dans sa propre requête (redirection automatique) :
 *   1. Réglages généraux (langue, titre, slogan, fuseau, dates, permaliens, ménage du contenu de démo)
 *   2. Installation et activation de Contact Form 7
 *   3. Import des images et de la police depuis le site de référence de l'association
 *   4. Activation du thème, logo, pages, articles, formulaire, menu, page d'accueil
 * Le compte rendu est visible dans Outils → Installation Détransformers.
 *
 * @package detransformers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const DT_SETUP_SOURCE = 'https://but1.mmi-iutsf.org/S1/2026_S1/groupe_j/';
const DT_SETUP_LAST   = 4;

/* -------------------------------------------------------------------------
 * Journal
 * ---------------------------------------------------------------------- */
function dt_setup_log( $msg ) {
	$log   = get_option( 'dt_setup_log', array() );
	$line  = '[' . current_time( 'H:i:s' ) . '] ' . $msg;
	$log[] = $line;
	update_option( 'dt_setup_log', $log, false );
	$up = wp_upload_dir( null, false );
	if ( ! empty( $up['basedir'] ) ) {
		@file_put_contents( trailingslashit( $up['basedir'] ) . 'dt-setup-log.txt', $line . PHP_EOL, FILE_APPEND );
	}
}

/* -------------------------------------------------------------------------
 * Déclenchement
 * ---------------------------------------------------------------------- */
add_action( 'admin_init', 'dt_setup_maybe_run', 1 );

function dt_setup_maybe_run() {
	// Version 2 : relance de l'installation de Contact Form 7 et des images refusées par le serveur (erreur 429).
	if ( (int) get_option( 'dt_setup_version', 1 ) < 4 && get_option( 'dt_setup_done' ) && current_user_can( 'manage_options' ) ) {
		update_option( 'dt_setup_version', 4 );
		delete_option( 'dt_setup_done' );
		delete_option( 'dt_media_tries' );
		update_option( 'dt_setup_step', 2 );
		dt_setup_log( '— Relance : Contact Form 7 (version compatible PHP) et images manquantes —' );
	}
	if ( get_option( 'dt_setup_done' ) ) {
		return;
	}
	if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}
	if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( get_transient( 'dt_setup_lock' ) ) {
		return;
	}
	set_transient( 'dt_setup_lock', 1, 5 * MINUTE_IN_SECONDS );

	@set_time_limit( 0 );
	add_filter( 'filesystem_method', fn() => 'direct' );

	$step = (int) get_option( 'dt_setup_step', 1 );
	$next = $step + 1;

	try {
		switch ( $step ) {
			case 1:
				dt_setup_step_settings();
				break;
			case 2:
				dt_setup_step_plugins();
				break;
			case 3:
				$finished = dt_setup_step_media();
				if ( ! $finished ) {
					$next = 3; // reprise de l'import au chargement suivant
				}
				break;
			case 4:
				dt_setup_step_content();
				break;
		}
	} catch ( Throwable $e ) {
		dt_setup_log( '❌ Erreur étape ' . $step . ' : ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ')' );
	}

	delete_transient( 'dt_setup_lock' );

	if ( $next > DT_SETUP_LAST ) {
		update_option( 'dt_setup_done', current_time( 'mysql' ) );
		dt_setup_log( '🎉 Installation terminée.' );
		wp_safe_redirect( admin_url( 'tools.php?page=dt-setup' ) );
		exit;
	}

	update_option( 'dt_setup_step', $next );
	wp_safe_redirect( admin_url( 'index.php?dt_setup_step=' . $next ) );
	exit;
}

/* -------------------------------------------------------------------------
 * Étape 1 – réglages généraux
 * ---------------------------------------------------------------------- */
function dt_setup_step_settings() {
	dt_setup_log( 'Étape 1 : réglages généraux.' );

	// Langue française.
	if ( 'fr_FR' !== get_option( 'WPLANG' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/translation-install.php';
		$lang = wp_download_language_pack( 'fr_FR' );
		if ( $lang ) {
			update_option( 'WPLANG', 'fr_FR' );
			dt_setup_log( 'Langue du site : français.' );
		} else {
			dt_setup_log( '⚠️ Impossible de télécharger le pack de langue français.' );
		}
	} else {
		dt_setup_log( 'Langue du site déjà en français.' );
	}

	update_option( 'blogname', 'Les Détransformers' );
	update_option( 'blogdescription', 'Goûte au plaisir sain et malin !' );
	update_option( 'timezone_string', 'Europe/Paris' );
	update_option( 'date_format', 'j F Y' );
	update_option( 'time_format', 'H\hi' );
	update_option( 'start_of_week', 1 );
	update_option( 'default_comment_status', 'closed' );
	update_option( 'default_ping_status', 'closed' );
	update_option( 'posts_per_page', 9 );
	dt_setup_log( 'Titre, slogan, fuseau horaire (Paris) et format de date réglés.' );

	update_option( 'permalink_structure', '/%postname%/' );
	flush_rewrite_rules( false );
	dt_setup_log( 'Permaliens : « Titre de la publication ».' );

	// Contenu de démonstration à la corbeille (récupérable).
	$hello = get_page_by_path( 'bonjour-tout-le-monde', OBJECT, 'post' ) ?: get_page_by_path( 'hello-world', OBJECT, 'post' );
	if ( $hello ) {
		wp_trash_post( $hello->ID );
		dt_setup_log( 'Article de démonstration mis à la corbeille.' );
	}
	$sample = get_page_by_path( 'page-d-exemple', OBJECT, 'page' ) ?: get_page_by_path( 'sample-page', OBJECT, 'page' );
	if ( $sample ) {
		wp_trash_post( $sample->ID );
		dt_setup_log( 'Page de démonstration mise à la corbeille.' );
	}
}

/* -------------------------------------------------------------------------
 * Étape 2 – Contact Form 7
 * ---------------------------------------------------------------------- */
function dt_setup_step_plugins() {
	dt_setup_log( 'Étape 2 : extension de formulaire.' );
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/misc.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	require_once ABSPATH . 'wp-admin/includes/plugin-install.php';

	$main = 'contact-form-7/wp-contact-form-7.php';
	$data = file_exists( WP_PLUGIN_DIR . '/' . $main ) ? get_plugin_data( WP_PLUGIN_DIR . '/' . $main, false, false ) : array();
	if ( empty( $data['Name'] ) || ( ! empty( $data['RequiresPHP'] ) && ! is_php_version_compatible( $data['RequiresPHP'] ) ) ) {
		$api = plugins_api( 'plugin_information', array( 'slug' => 'contact-form-7', 'fields' => array( 'sections' => false, 'versions' => true ) ) );
		if ( is_wp_error( $api ) ) {
			dt_setup_log( '❌ Contact Form 7 introuvable : ' . $api->get_error_message() );
			return;
		}
		// La dernière version peut exiger une version de PHP plus récente que celle du site :
		// on essaie la plus récente, puis les versions précédentes, jusqu'à en trouver une compatible.
		$candidates = array( $api->version => $api->download_link );
		$versions   = array_diff_key( (array) ( $api->versions ?? array() ), array( 'trunk' => 1 ) );
		uksort( $versions, fn( $a, $b ) => version_compare( $b, $a ) );
		foreach ( $versions as $v => $url ) {
			if ( version_compare( $v, $api->version, '<' ) && ! preg_match( '/(alpha|beta|rc)/i', $v ) ) {
				$candidates[ $v ] = $url;
			}
		}
		WP_Filesystem();
		$tries = 0;
		foreach ( $candidates as $v => $url ) {
			if ( ++$tries > 10 ) {
				break;
			}
			$skin     = new Automatic_Upgrader_Skin();
			$upgrader = new Plugin_Upgrader( $skin );
			$result   = $upgrader->install( $url, array( 'overwrite_package' => true ) );
			if ( true === $result && file_exists( WP_PLUGIN_DIR . '/' . $main ) ) {
				dt_setup_log( 'Contact Form 7 ' . $v . ' installé (compatible avec PHP ' . PHP_VERSION . ').' );
				break;
			}
			$msgs = array_map( 'wp_strip_all_tags', (array) $skin->get_upgrade_messages() );
			dt_setup_log( '… Contact Form 7 ' . $v . ' non installable : ' . html_entity_decode( (string) end( $msgs ) ) );
		}
		if ( ! file_exists( WP_PLUGIN_DIR . '/' . $main ) ) {
			dt_setup_log( '❌ Aucune version de Contact Form 7 compatible trouvée.' );
			return;
		}
	}
	$act = activate_plugin( $main );
	if ( is_wp_error( $act ) ) {
		dt_setup_log( '❌ Activation de Contact Form 7 : ' . $act->get_error_message() );
	} else {
		dt_setup_log( 'Contact Form 7 activé.' );
	}

	// Traductions françaises des extensions et thèmes (meilleur effort).
	try {
		wp_clean_update_cache();
		wp_update_plugins();
		wp_update_themes();
		$lp = new Language_Pack_Upgrader( new Automatic_Upgrader_Skin() );
		$lp->bulk_upgrade();
		dt_setup_log( 'Traductions françaises mises à jour.' );
	} catch ( Throwable $e ) {
		dt_setup_log( '⚠️ Traductions : ' . $e->getMessage() );
	}
}

/* -------------------------------------------------------------------------
 * Étape 3 – médias
 * ---------------------------------------------------------------------- */
function dt_setup_media_list() {
	return array(
		'logo'      => array( 'images/logo_final.svg', 'Logo Les Détransformers' ),
		'hero'      => array( 'images/enfant legume.jpg', 'Enfant tenant un saladier rempli de légumes frais' ),
		'article1'  => array( 'images/Article1.jpg', 'Salle de classe d’école primaire' ),
		'article2'  => array( 'images/Article2.jpg', 'Personne signant une pétition sur un porte-documents' ),
		'renzo'     => array( 'images/DSC00402.JPG', 'Portrait de Renzo Serdot-Omer' ),
		'joanna'    => array( 'images/DSC00377.JPG', 'Portrait de Joanna Morim' ),
		'lina'      => array( 'images/DSC00391.JPG', 'Portrait de Lina El Barhdadi' ),
		'andrei'    => array( 'images/DSC00357.JPG', 'Portrait d’Andreï Acquart' ),
		'rayan'     => array( 'images/DSC00381.JPG', 'Portrait de Rayan' ),
		'fraizette' => array( 'images/fraizette.png', 'Fraizette, héroïne fraise des Détransformers' ),
		'myrtillo'  => array( 'images/myrtillo.png', 'Myrtillo, héros myrtille des Détransformers' ),
		'courgetix' => array( 'images/courgetix.png', 'Courgettix, héros courgette des Détransformers' ),
		'malbouffe' => array( 'images/malbouffe.png', 'Le Docteur Mabouffe, le méchant des produits transformés' ),
		'paella1'   => array( 'images/paëlla1.jpg', 'Paella industrielle aux couleurs artificielles' ),
		'paella2'   => array( 'images/paëlla2.jpg', 'Paella maison aux vrais légumes et au safran' ),
	);
}

function dt_setup_source_url( $path ) {
	return DT_SETUP_SOURCE . implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
}

function dt_setup_step_media() {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	// Autorise le logo SVG pendant l'import (administrateur uniquement).
	add_filter( 'upload_mimes', function ( $m ) { $m['svg'] = 'image/svg+xml'; return $m; } );
	add_filter(
		'wp_check_filetype_and_ext',
		function ( $data, $file, $filename ) {
			if ( 'svg' === strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) ) ) {
				$data['ext']  = 'svg';
				$data['type'] = 'image/svg+xml';
			}
			return $data;
		},
		10,
		3
	);

	$start = microtime( true );
	$media = get_option( 'dt_media', array() );
	if ( empty( $media ) ) {
		dt_setup_log( 'Étape 3 : import des médias depuis le site de l’association.' );
	}

	// Police des titres (Freude) dans le thème.
	$font_dest = get_theme_root() . '/detransformers/assets/fonts/Freude.otf';
	if ( ! file_exists( $font_dest ) ) {
		$tmp = download_url( dt_setup_source_url( 'freude/Freude.otf' ), 120 );
		if ( is_wp_error( $tmp ) ) {
			dt_setup_log( '⚠️ Police Freude non téléchargée : ' . $tmp->get_error_message() );
		} else {
			wp_mkdir_p( dirname( $font_dest ) );
			copy( $tmp, $font_dest );
			@unlink( $tmp );
			dt_setup_log( 'Police Freude installée dans le thème.' );
		}
	}

	foreach ( dt_setup_media_list() as $key => $item ) {
		if ( ! empty( $media[ $key ] ) && get_post( $media[ $key ] ) ) {
			continue;
		}
		if ( microtime( true ) - $start > 40 ) {
			update_option( 'dt_media', $media, false );
			return false; // on continue au chargement suivant
		}
		list( $path, $alt ) = $item;
		// Le serveur de l'IUT limite les requêtes rapprochées (erreur 429) : on espace les téléchargements.
		sleep( 3 );
		$tmp = download_url( dt_setup_source_url( $path ), 180 );
		for ( $try = 0; is_wp_error( $tmp ) && $try < 2 && false !== stripos( $tmp->get_error_message(), 'Too Many' ); $try++ ) {
			sleep( 10 );
			$tmp = download_url( dt_setup_source_url( $path ), 180 );
		}
		if ( is_wp_error( $tmp ) ) {
			dt_setup_log( '⚠️ ' . $path . ' : ' . $tmp->get_error_message() );
			$media[ $key ] = 0;
			continue;
		}
		$name = sanitize_file_name( 'detransformers-' . $key . '.' . strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) );
		$id   = media_handle_sideload( array( 'name' => $name, 'tmp_name' => $tmp ), 0, $alt );
		if ( is_wp_error( $id ) ) {
			@unlink( $tmp );
			dt_setup_log( '⚠️ ' . $path . ' : ' . $id->get_error_message() );
			$media[ $key ] = 0;
			continue;
		}
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		$media[ $key ] = $id;
		dt_setup_log( 'Image importée : ' . $name );
	}
	update_option( 'dt_media', $media, false );
	$missing = count( dt_setup_media_list() ) - count( array_filter( $media ) );
	$tries   = (int) get_option( 'dt_media_tries', 0 ) + 1;
	update_option( 'dt_media_tries', $tries, false );
	if ( $missing && $tries < 6 ) {
		dt_setup_log( 'Il manque ' . $missing . ' image(s) : nouvel essai (passage ' . $tries . ').' );
		return false;
	}
	dt_setup_log( 'Médias importés : ' . count( array_filter( $media ) ) . ' / ' . count( dt_setup_media_list() ) . '.' );
	return true;
}

/* -------------------------------------------------------------------------
 * Aides pour écrire les blocs Gutenberg
 * ---------------------------------------------------------------------- */
function dtb_attrs( $attrs ) {
	$attrs = array_filter( $attrs, fn( $v ) => null !== $v && '' !== $v && array() !== $v );
	return $attrs ? ' ' . wp_json_encode( $attrs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '';
}
function dtb_join( ...$blocks ) {
	return implode( "\n\n", array_filter( $blocks ) );
}
function dtb_cls( ...$c ) {
	return trim( implode( ' ', array_filter( $c ) ) );
}
function dtb_mark( $text, $color = 'jaune' ) {
	return '<mark style="background-color:rgba(0, 0, 0, 0)" class="has-inline-color has-' . $color . '-color">' . $text . '</mark>';
}
function dtb_p( $html, $class = '' ) {
	$a = dtb_attrs( array( 'className' => $class ) );
	$c = $class ? ' class="' . $class . '"' : '';
	return "<!-- wp:paragraph$a -->\n<p$c>$html</p>\n<!-- /wp:paragraph -->";
}
function dtb_h( $html, $level = 2, $class = '', $anchor = '' ) {
	$a  = dtb_attrs( array( 'level' => 2 === $level ? null : $level, 'className' => $class, 'anchor' => $anchor ) );
	$id = $anchor ? ' id="' . $anchor . '"' : '';
	return "<!-- wp:heading$a -->\n<h$level class=\"" . dtb_cls( 'wp-block-heading', $class ) . "\"$id>$html</h$level>\n<!-- /wp:heading -->";
}
/**
 * Groupe. $o : tag, align, layout (constrained|default|flex), justify, anchor.
 */
function dtb_group( $inner, $class = '', $o = array() ) {
	$tag    = $o['tag'] ?? 'div';
	$align  = $o['align'] ?? '';
	$layout = $o['layout'] ?? 'default';
	$l      = array( 'type' => $layout );
	if ( 'flex' === $layout ) {
		$l['flexWrap'] = 'wrap';
		if ( ! empty( $o['justify'] ) ) {
			$l['justifyContent'] = $o['justify'];
		}
	}
	$a  = dtb_attrs(
		array(
			'tagName'   => 'div' === $tag ? null : $tag,
			'align'     => $align,
			'anchor'    => $o['anchor'] ?? '',
			'className' => $class,
			'layout'    => $l,
		)
	);
	$id = ! empty( $o['anchor'] ) ? ' id="' . $o['anchor'] . '"' : '';
	$cl = dtb_cls( 'wp-block-group', $align ? 'align' . $align : '', $class );
	return "<!-- wp:group$a -->\n<$tag$id class=\"$cl\">$inner</$tag>\n<!-- /wp:group -->";
}
function dtb_section( $inner, $class = '', $anchor = '' ) {
	return dtb_group( $inner, dtb_cls( 'dt-section', $class ), array( 'tag' => 'section', 'align' => 'full', 'layout' => 'constrained', 'anchor' => $anchor ) );
}
function dtb_grid( $items, $n = 3, $extra = '' ) {
	return dtb_group( dtb_join( ...$items ), dtb_cls( 'dt-grid', 'dt-grid--' . $n, $extra ), array( 'align' => 'wide' ) );
}
function dtb_card( $inner, $variant = '' ) {
	return dtb_group( $inner, dtb_cls( 'dt-card', $variant ) );
}
function dtb_columns( $cols, $class = '', $valign = 'center', $align = 'wide' ) {
	$a  = dtb_attrs( array( 'verticalAlignment' => $valign, 'align' => $align, 'className' => $class ) );
	$cl = dtb_cls( 'wp-block-columns', $align ? 'align' . $align : '', $valign ? 'are-vertically-aligned-' . $valign : '', $class );
	return "<!-- wp:columns$a -->\n<div class=\"$cl\">" . implode( "\n\n", $cols ) . "</div>\n<!-- /wp:columns -->";
}
function dtb_column( $inner, $width = '', $valign = 'center', $class = '' ) {
	$a  = dtb_attrs( array( 'verticalAlignment' => $valign, 'width' => $width, 'className' => $class ) );
	$cl = dtb_cls( 'wp-block-column', $valign ? 'is-vertically-aligned-' . $valign : '', $class );
	$st = $width ? ' style="flex-basis:' . $width . '"' : '';
	return "<!-- wp:column$a -->\n<div class=\"$cl\"$st>$inner</div>\n<!-- /wp:column -->";
}
function dtb_button( $label, $url, $class = '' ) {
	$a = dtb_attrs( array( 'className' => $class ) );
	return "<!-- wp:button$a -->\n<div class=\"" . dtb_cls( 'wp-block-button', $class ) . "\"><a class=\"wp-block-button__link wp-element-button\" href=\"$url\">$label</a></div>\n<!-- /wp:button -->";
}
function dtb_buttons( $buttons, $justify = '' ) {
	$a = dtb_attrs( array( 'layout' => $justify ? array( 'type' => 'flex', 'justifyContent' => $justify ) : null ) );
	return "<!-- wp:buttons$a -->\n<div class=\"wp-block-buttons\">" . implode( "\n\n", $buttons ) . "</div>\n<!-- /wp:buttons -->";
}
function dtb_img( $key, $class = '', $size = 'large' ) {
	$media = get_option( 'dt_media', array() );
	$id    = (int) ( $media[ $key ] ?? 0 );
	if ( ! $id ) {
		return '';
	}
	$url = wp_get_attachment_image_url( $id, $size ) ?: wp_get_attachment_url( $id );
	$alt = esc_attr( get_post_meta( $id, '_wp_attachment_image_alt', true ) );
	$a   = dtb_attrs( array( 'id' => $id, 'sizeSlug' => $size, 'linkDestination' => 'none', 'className' => $class ) );
	return "<!-- wp:image$a -->\n<figure class=\"" . dtb_cls( 'wp-block-image', 'size-' . $size, $class ) . "\"><img src=\"$url\" alt=\"$alt\" class=\"wp-image-$id\"/></figure>\n<!-- /wp:image -->";
}
function dtb_list( $items ) {
	$li = array_map( fn( $i ) => "<!-- wp:list-item -->\n<li>$i</li>\n<!-- /wp:list-item -->", $items );
	return "<!-- wp:list -->\n<ul class=\"wp-block-list\">" . implode( "\n\n", $li ) . "</ul>\n<!-- /wp:list -->";
}
function dtb_youtube( $url, $class = '' ) {
	$a = dtb_attrs(
		array(
			'url'              => $url,
			'type'             => 'video',
			'providerNameSlug' => 'youtube',
			'responsive'       => true,
			'className'        => dtb_cls( 'wp-embed-aspect-16-9 wp-has-aspect-ratio', $class ),
		)
	);
	$cl = dtb_cls( 'wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube wp-embed-aspect-16-9 wp-has-aspect-ratio', $class );
	return "<!-- wp:embed$a -->\n<figure class=\"$cl\"><div class=\"wp-block-embed__wrapper\">\n$url\n</div></figure>\n<!-- /wp:embed -->";
}
function dtb_latest_posts( $n = 2, $cols = 2 ) {
	$q = array(
		'queryId' => 7,
		'query'   => array(
			'perPage'  => $n,
			'pages'    => 0,
			'offset'   => 0,
			'postType' => 'post',
			'order'    => 'desc',
			'orderBy'  => 'date',
			'author'   => '',
			'search'   => '',
			'exclude'  => array(),
			'sticky'   => '',
			'inherit'  => false,
		),
		'align'     => 'wide',
		'className' => 'dt-news',
	);
	$t = array( 'layout' => array( 'type' => 'grid', 'columnCount' => $cols ) );
	return '<!-- wp:query ' . wp_json_encode( $q, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . " -->\n"
		. '<div class="wp-block-query alignwide dt-news"><!-- wp:post-template ' . wp_json_encode( $t ) . " -->\n"
		. "<!-- wp:post-featured-image {\"isLink\":true,\"aspectRatio\":\"4/3\"} /-->\n\n"
		. "<!-- wp:post-date /-->\n\n"
		. "<!-- wp:post-title {\"level\":3,\"isLink\":true} /-->\n\n"
		. "<!-- wp:post-excerpt {\"moreText\":\"Lire l’article →\",\"excerptLength\":24} /-->\n"
		. "<!-- /wp:post-template --></div>\n<!-- /wp:query -->";
}
function dtb_social() {
	return "<!-- wp:social-links {\"className\":\"is-style-default\",\"layout\":{\"type\":\"flex\",\"justifyContent\":\"left\"}} -->\n"
		. "<ul class=\"wp-block-social-links is-style-default\"><!-- wp:social-link {\"url\":\"https://www.instagram.com/\",\"service\":\"instagram\",\"label\":\"Instagram\"} /-->\n\n"
		. "<!-- wp:social-link {\"url\":\"https://www.facebook.com/\",\"service\":\"facebook\",\"label\":\"Facebook\"} /-->\n\n"
		. "<!-- wp:social-link {\"url\":\"https://youtu.be/gFKZfGhJDM0\",\"service\":\"youtube\",\"label\":\"YouTube\"} /--></ul>\n<!-- /wp:social-links -->";
}
function dtb_page_hero( $kicker, $title, $lead ) {
	return dtb_group(
		dtb_join( dtb_p( $kicker, 'dt-kicker' ), dtb_h( $title, 1 ), dtb_p( $lead, 'dt-lead' ) ),
		'dt-page-hero dt-blob',
		array( 'tag' => 'section', 'align' => 'full', 'layout' => 'constrained' )
	);
}
function dtb_mini_card( $icon, $title, $text, $variant = '', $extra = '' ) {
	return dtb_card( dtb_join( dtb_p( $icon, 'dt-card__icon' ), dtb_h( $title, 3 ), dtb_p( $text ), $extra ), $variant );
}

/* -------------------------------------------------------------------------
 * Contenus des pages
 * ---------------------------------------------------------------------- */
function dt_content_home() {
	$hero = dtb_section(
		dtb_columns(
			array(
				dtb_column(
					dtb_join(
						dtb_p( 'Association d’éducation alimentaire', 'dt-kicker' ),
						dtb_h( 'Deviens un ' . dtb_mark( 'Détransformer' ) . ' !', 1 ),
						dtb_p( 'Goûte au plaisir sain et malin : apprends à mieux manger, découvre les super-pouvoirs des fruits et légumes et protège la planète avec nos héros.', 'dt-hero__text' ),
						dtb_buttons(
							array(
								dtb_button( 'Découvre les héros', '/a-propos/#heros' ),
								dtb_button( 'Nos activités', '/nos-activites/', 'dt-btn--outline' ),
							)
						),
						dtb_group(
							dtb_join( dtb_p( '🥕 Apprendre' ), dtb_p( '🎮 Jouer' ), dtb_p( '🌍 Protéger' ) ),
							'dt-hero__badges',
							array( 'layout' => 'flex' )
						)
					),
					'52%'
				),
				dtb_column( dtb_img( 'hero', 'dt-hero__img' ), '48%' ),
			)
		),
		'dt-hero dt-blob'
	);

	$mission = dtb_section(
		dtb_columns(
			array(
				dtb_column(
					dtb_join(
						dtb_p( 'Notre mission', 'dt-kicker' ),
						dtb_h( 'Manger sain, c’est aussi ' . dtb_mark( 'marrant' ) . ' que sauver le monde !' ),
						dtb_p( 'Les Détransformers agissent pour une alimentation respectueuse de l’humain et de la nature. Dans un monde envahi par les produits ultra-transformés, nos héros montrent aux enfants qu’on peut bien manger… et adorer ça !' ),
						dtb_p( 'Grâce à des personnages, des missions et des jeux, les messages sur l’alimentation deviennent simples à comprendre et faciles à retenir.' ),
						dtb_buttons( array( dtb_button( 'Qui sommes-nous ?', '/a-propos/', 'dt-btn--outline' ) ) )
					),
					'45%'
				),
				dtb_column( dtb_youtube( 'https://youtu.be/gFKZfGhJDM0', 'dt-video' ), '55%' ),
			)
		),
		'dt-section--alt'
	);

	$piliers = dtb_section(
		dtb_join(
			dtb_p( 'Nos 3 piliers', 'dt-kicker dt-title-center' ),
			dtb_h( 'Apprendre, jouer, ' . dtb_mark( 'protéger' ), 2, 'dt-title-center' ),
			dtb_p( 'Trois façons de devenir un héros de l’alimentation.', 'dt-lead' ),
			dtb_grid(
				array(
					dtb_mini_card( '🥕', 'Apprendre', 'Découvre les super-pouvoirs des fruits et légumes et apprends à comprendre ce qu’il y a dans ton assiette.' ),
					dtb_mini_card( '🎮', 'Jouer', 'Des missions amusantes, des quiz et des jeux pour devenir un véritable héros de l’alimentation.', 'dt-card--orange' ),
					dtb_mini_card( '🌍', 'Protéger', 'Adopte une alimentation saine et de saison : c’est bon pour toi… et pour la planète !', 'dt-card--yellow' ),
				),
				3
			)
		)
	);

	$heros_cards = array(
		dtb_card( dtb_join( dtb_img( 'fraizette', '', 'medium' ), dtb_h( 'Fraizette', 3 ), dtb_p( 'La Reine de l’Énergie Naturelle', 'dt-hero-card__role' ), dtb_p( '« Rien ne vaut le vrai goût de la nature ! »', 'dt-hero-card__quote' ) ), 'dt-hero-card dt-card--orange' ),
		dtb_card( dtb_join( dtb_img( 'myrtillo', '', 'medium' ), dtb_h( 'Myrtillo', 3 ), dtb_p( 'Le Stratège du Goût', 'dt-hero-card__role' ), dtb_p( '« Le vrai pouvoir, c’est de savoir ce qu’on mange ! »', 'dt-hero-card__quote' ) ), 'dt-hero-card dt-card--yellow' ),
		dtb_card( dtb_join( dtb_img( 'courgetix', '', 'medium' ), dtb_h( 'Courgettix', 3 ), dtb_p( 'Le Ninja du Potager', 'dt-hero-card__role' ), dtb_p( '« Silence, ça pousse… »', 'dt-hero-card__quote' ) ), 'dt-hero-card' ),
		dtb_card( dtb_join( dtb_img( 'malbouffe', '', 'medium' ), dtb_h( 'Docteur Mabouffe', 3 ), dtb_p( 'Le Tyran des Produits Transformés', 'dt-hero-card__role' ), dtb_p( '« Si ce n’est pas transformé, ce n’est pas marrant ! »', 'dt-hero-card__quote' ) ), 'dt-hero-card dt-card--dark' ),
	);
	$heros = dtb_section(
		dtb_join(
			dtb_p( 'Nos héros', 'dt-kicker dt-title-center' ),
			dtb_h( 'Rencontre les ' . dtb_mark( 'Détransformers' ), 2, 'dt-title-center' ),
			dtb_p( 'Ils défendent le vrai goût, la santé et la planète… contre le terrible Docteur Mabouffe !', 'dt-lead' ),
			dtb_grid( $heros_cards, 4 ),
			dtb_buttons( array( dtb_button( 'Découvrir leur histoire', '/a-propos/#heros' ) ), 'center' )
		),
		'dt-section--alt dt-blob'
	);

	$actions = dtb_section(
		dtb_join(
			dtb_p( 'Sur le terrain', 'dt-kicker dt-title-center' ),
			dtb_h( 'Nos ' . dtb_mark( 'actions' ), 2, 'dt-title-center' ),
			dtb_p( 'Dans les écoles, sur nos supports et dans la vie citoyenne : voici comment nous agissons.', 'dt-lead' ),
			dtb_grid(
				array(
					dtb_mini_card( '🏫', 'Ateliers dans les écoles', 'Des interventions clé en main pour les classes du CE1 au CM2 : 2 heures pour découvrir l’alimentation saine en s’amusant.', '', dtb_p( '<a href="/nos-activites/#ateliers">Voir les ateliers →</a>' ) ),
					dtb_mini_card( '📄', 'Fiches de mission', 'Fruits et légumes de saison, aliments ultra-transformés, recettes de héros : des fiches gratuites, prêtes à imprimer.', 'dt-card--orange', dtb_p( '<a href="/nos-activites/#fiches">Voir les fiches →</a>' ) ),
					dtb_mini_card( '✊', 'Engagement citoyen', 'Pétition pour réduire les additifs, soutien aux agriculteurs : nous agissons aussi pour changer ce qu’il y a dans nos assiettes.', 'dt-card--yellow', dtb_p( '<a href="/nos-activites/#engagement">Notre engagement →</a>' ) ),
				),
				3
			),
			dtb_buttons( array( dtb_button( 'Toutes nos activités', '/nos-activites/', 'dt-btn--orange' ) ), 'center' )
		)
	);

	$news = dtb_section(
		dtb_join(
			dtb_p( 'Actualités', 'dt-kicker dt-title-center' ),
			dtb_h( 'Les dernières ' . dtb_mark( 'nouvelles', 'orange-fonce' ), 2, 'dt-title-center' ),
			dtb_p( 'Interventions, nouvelles missions et actions citoyennes : suis les aventures de nos héros.', 'dt-lead' ),
			dtb_latest_posts( 2, 2 ),
			dtb_buttons( array( dtb_button( 'Toutes les actualités', '/actualites/', 'dt-btn--green' ) ), 'center' )
		),
		'dt-section--light'
	);

	$cta = dtb_section(
		dtb_group(
			dtb_join(
				dtb_h( 'Rejoins l’aventure !' ),
				dtb_p( 'Il y a mille façons de devenir un Détransformer.', 'dt-lead' ),
				dtb_grid(
					array(
						dtb_mini_card( '🙋', 'Participer', 'Inscris ta classe ou ton centre de loisirs à une mission.', '', dtb_p( '<a href="/contact/">Demander une mission →</a>' ) ),
						dtb_mini_card( '📚', 'Découvrir', 'Fiches, jeux et vidéos : nos ressources sont gratuites.', 'dt-card--orange', dtb_p( '<a href="/nos-activites/#fiches">Les ressources →</a>' ) ),
						dtb_mini_card( '🤝', 'Rejoindre', 'Deviens bénévole et mets tes talents au service des héros.', 'dt-card--yellow', dtb_p( '<a href="/contact/">Devenir bénévole →</a>' ) ),
						dtb_mini_card( '💛', 'Soutenir', 'Fais un don ou relaie nos actions autour de toi.', '', dtb_p( '<a href="/contact/">Nous soutenir →</a>' ) ),
					),
					4
				)
			),
			'dt-cta',
			array( 'align' => 'wide' )
		)
	);

	return dtb_join( $hero, $mission, $piliers, $heros, $actions, $news, $cta );
}

function dt_hero_profile( $img, $name, $role, $civil, $powers, $lesson, $quote, $variant ) {
	return dtb_card(
		dtb_join(
			dtb_img( $img, '', 'medium' ),
			dtb_h( $name, 3 ),
			dtb_p( $role, 'dt-hero-card__role' ),
			dtb_p( $civil, 'dt-card__meta' ),
			dtb_p( '<strong>Pouvoirs :</strong> ' . $powers, 'dt-powers' ),
			dtb_p( $lesson ),
			dtb_p( $quote, 'dt-hero-card__quote' )
		),
		'dt-hero-card ' . $variant
	);
}

function dt_member( $img, $name, $role, $text, $variant = '' ) {
	return dtb_card( dtb_join( dtb_img( $img, '', 'medium_large' ), dtb_h( $name, 3 ), dtb_p( $role, 'dt-member__role' ), dtb_p( $text ) ), dtb_cls( 'dt-member', $variant ) );
}

function dt_content_about() {
	$hero = dtb_page_hero( 'À propos', 'Qui sont les ' . dtb_mark( 'Détransformers' ) . ' ?', 'Une association qui apprend aux enfants à mieux manger… en s’amusant.' );

	$asso = dtb_section(
		dtb_columns(
			array(
				dtb_column(
					dtb_join(
						dtb_p( 'Notre association', 'dt-kicker' ),
						dtb_h( 'Une alimentation saine, ' . dtb_mark( 'ludique' ) . ' et engagée' ),
						dtb_p( 'Les Détransformers sensibilisent à une alimentation plus saine, plus responsable et plus respectueuse de l’humain et de la nature.' ),
						dtb_p( 'Notre approche est ludique, colorée et positive : plutôt que de faire la morale, nous racontons des histoires de héros, nous proposons des missions et des jeux, et nous donnons aux enfants les clés pour faire leurs propres choix.' )
					),
					'55%'
				),
				dtb_column( dtb_img( 'article1', 'dt-rounded' ), '45%' ),
			)
		),
		'dt-section--alt'
	);

	$histoire = dtb_section(
		dtb_columns(
			array(
				dtb_column(
					dtb_join(
						dtb_h( 'Notre histoire', 3 ),
						dtb_p( 'Les Détransformers sont nés d’une idée simple : face aux produits ultra-transformés, chaque enfant mérite de connaître le vrai goût des aliments. Une équipe de jeunes passionnés de création, de communication et d’audiovisuel a imaginé un univers de super-héros pour parler d’alimentation autrement.' ),
						dtb_p( '« Chaque enfant mérite de connaître le vrai goût des aliments et de comprendre l’impact de son alimentation sur sa santé et notre planète. »', 'dt-quote' )
					),
					'',
					'top'
				),
				dtb_column(
					dtb_join(
						dtb_h( 'Notre mission et nos objectifs', 3 ),
						dtb_p( 'Montrer que manger sain, c’est aussi marrant que sauver le monde. Concrètement, nous voulons :' ),
						dtb_list(
							array(
								'faire découvrir les fruits, les légumes et les produits de saison ;',
								'apprendre à reconnaître les produits ultra-transformés et à lire une étiquette ;',
								'rendre nos ressources gratuites et accessibles à toutes les familles et écoles ;',
								'défendre une alimentation qui respecte la santé, les producteurs et la planète.',
							)
						)
					),
					'',
					'top'
				),
			),
			'',
			'top'
		)
	);

	$valeurs = dtb_section(
		dtb_join(
			dtb_p( 'Ce qui nous anime', 'dt-kicker dt-title-center' ),
			dtb_h( 'Nos ' . dtb_mark( 'valeurs', 'orange-fonce' ), 2, 'dt-title-center' ),
			dtb_grid(
				array(
					dtb_mini_card( '🎮', 'Éducation ludique', 'Transformer l’apprentissage de la nutrition en aventure grâce à des personnages attachants et des missions qui marquent les esprits.' ),
					dtb_mini_card( '🌱', 'Impact durable', 'Former une génération consciente de l’importance d’une alimentation saine, pour sa santé et pour la planète.', 'dt-card--orange' ),
					dtb_mini_card( '🌍', 'Accessibilité pour tous', 'Des ressources gratuites pour toutes les familles, écoles et communautés, sans distinction.', 'dt-card--yellow' ),
					dtb_mini_card( '💡', 'Innovation constante', 'De nouveaux outils, jeux et contenus qui s’adaptent aux besoins des enfants et des familles.', 'dt-card--yellow' ),
					dtb_mini_card( '🤝', 'Partenariats éducatifs', 'Collaborer avec les écoles, les institutions et les professionnels de santé.' ),
					dtb_mini_card( '❤️', 'Passion partagée', 'Rassembler parents, éducateurs et bénévoles autour du bien-être des enfants et de l’environnement.', 'dt-card--orange' ),
				),
				3
			)
		),
		'dt-section--light'
	);

	$heros = dtb_section(
		dtb_join(
			dtb_p( 'Nos héros', 'dt-kicker dt-title-center' ),
			dtb_h( 'Les Détransformers et leurs ' . dtb_mark( 'pouvoirs naturels' ), 2, 'dt-title-center' ),
			dtb_p( 'Dans un monde envahi par les produits ultra-transformés, une équipe de jeunes héros se lève pour défendre le vrai goût, la santé et la planète.', 'dt-lead' ),
			dtb_grid(
				array(
					dt_hero_profile( 'fraizette', '🍓 Fraizette', 'La Reine de l’Énergie Naturelle', 'Nom civil : Zoé Vitamine · 10 ans', 'Jet de Fraîcheur, Super Saut Vitaminé, Bouclier Anti-Additif.', 'Elle nous apprend que l’énergie durable vient des fruits frais et des aliments naturels, pas des sucres artificiels.', '« Rien ne vaut le vrai goût de la nature ! »', 'dt-card--orange' ),
					dt_hero_profile( 'myrtillo', '🫐 Myrtillo', 'Le Stratège du Goût', 'Nom civil : Max Bleuvert · 11 ans', 'Vision Nutritionnelle, Vortex de Myrtilles, Onde Bleu Vitalité.', 'Il nous apprend à lire les étiquettes et à comprendre ce que l’on mange pour faire de meilleurs choix.', '« Le vrai pouvoir, c’est de savoir ce qu’on mange ! »', 'dt-card--yellow' ),
					dt_hero_profile( 'courgetix', '🥒 Courgettix', 'Le Ninja du Potager', 'Nom civil : Léo Verticool · 10 ans', 'Camouflage Chlorophylle, Fouet de Tige, Souffle Vert.', 'Il nous apprend à respecter les légumes, les saisons et l’environnement : la nature pousse lentement mais sûrement.', '« Silence, ça pousse… »', '' ),
					dt_hero_profile( 'malbouffe', '🍔 Docteur Mabouffe', 'Le Tyran des Produits Transformés', 'Nom civil : Dr Maurice Bouffard · Base : la Zone Grasse', 'Spray d’Additifs 3000, Transformo-Ray, Nuage de Sucre Raffiné.', 'Ce qu’il faut éviter : les produits ultra-transformés peuvent sembler amusants, mais leur excès nuit à la santé et à la planète.', '« Si ce n’est pas transformé, ce n’est pas marrant ! »', 'dt-card--dark' ),
				),
				4
			),
			dtb_group(
				dtb_join(
					dtb_h( 'Pourquoi des super-héros alimentaires ?', 3, 'dt-title-center' ),
					dtb_p( 'Les personnages permettent de sensibiliser les enfants de façon ludique : les héros rendent les messages plus faciles à comprendre et à mémoriser, et donnent envie de relever leurs missions.', 'dt-lead' )
				),
				'',
				array( 'layout' => 'constrained' )
			)
		),
		'dt-section--alt dt-blob',
		'heros'
	);

	$equipe = dtb_section(
		dtb_join(
			dtb_p( 'L’équipe', 'dt-kicker dt-title-center' ),
			dtb_h( 'Nos ' . dtb_mark( 'super-héros' ) . ' en vrai', 2, 'dt-title-center' ),
			dtb_p( 'Les personnes qui se battent chaque jour pour une alimentation plus saine.', 'dt-lead' ),
			dtb_grid(
				array(
					dt_member( 'joanna', 'Joanna Morim', 'Fondatrice · Cheffe de projet', 'Polyvalente, elle coordonne les différentes tâches et veille au bon fonctionnement de l’association.' ),
					dt_member( 'renzo', 'Renzo Serdot-Omer', 'Co-fondateur · Création', 'Il s’occupe de la partie créative : création des mascottes et de l’univers graphique.', 'dt-card--orange' ),
					dt_member( 'lina', 'Lina El Barhdadi', 'Co-fondatrice · Communication', 'Elle gère la communication de l’association en créant des contenus attractifs pour tous.', 'dt-card--yellow' ),
					dt_member( 'andrei', 'Andreï Acquart', 'Fondateur · Audiovisuel', 'L’audiovisuel, c’est son domaine : c’est lui qui produit les vidéos des Détransformers.' ),
					dt_member( 'rayan', 'Rayan', 'Stagiaire digital', 'Il apporte de super idées pour l’association et pour ses réseaux sociaux.', 'dt-card--orange' ),
				),
				5
			)
		)
	);

	$fonctionnement = dtb_section(
		dtb_join(
			dtb_p( 'Notre fonctionnement', 'dt-kicker dt-title-center' ),
			dtb_h( 'Comment agit l’' . dtb_mark( 'association', 'orange-fonce' ) . ' ?', 2, 'dt-title-center' ),
			dtb_grid(
				array(
					dtb_mini_card( '🧩', 'Une équipe complémentaire', 'Coordination, création, communication, audiovisuel et réseaux sociaux : chacun apporte son super-pouvoir.' ),
					dtb_mini_card( '🏫', 'Des interventions sur demande', 'Enseignants et partenaires nous contactent pour organiser un atelier en classe, un projet annuel ou une formation.', 'dt-card--orange' ),
					dtb_mini_card( '🎁', 'Des ressources gratuites', 'Fiches de mission, jeux et vidéos sont accessibles gratuitement à toutes les familles et écoles.', 'dt-card--yellow' ),
				),
				3
			),
			dtb_buttons(
				array(
					dtb_button( 'Découvrir nos activités', '/nos-activites/', 'dt-btn--green' ),
					dtb_button( 'Nous rejoindre', '/contact/', 'dt-btn--outline' ),
				),
				'center'
			)
		),
		'dt-section--light'
	);

	return dtb_join( $hero, $asso, $histoire, $valeurs, $heros, $equipe, $fonctionnement );
}

function dt_content_activities() {
	$hero = dtb_page_hero( 'Nos activités', 'Des missions pour ' . dtb_mark( 'mieux manger' ), 'Ateliers, fiches, jeux et actions citoyennes : découvre tout ce que font les Détransformers.' );

	$ateliers = dtb_section(
		dtb_join(
			dtb_p( 'Pour les enseignants et partenaires', 'dt-kicker dt-title-center' ),
			dtb_h( 'Les ateliers ' . dtb_mark( 'scolaires' ), 2, 'dt-title-center' ),
			dtb_p( 'Des interventions clé en main pour sensibiliser les enfants à l’alimentation saine, de manière ludique et pédagogique.', 'dt-lead' ),
			dtb_grid(
				array(
					dtb_mini_card( '🏫', 'Atelier en classe', 'Un programme clé en main pour une intervention dans votre classe.', '', dtb_join( dtb_p( '⏱ 2 heures · 🎯 du CE1 au CM2', 'dt-card__meta' ), dtb_p( '<strong>Objectif :</strong> découvrir les aliments naturels et repérer les produits ultra-transformés.' ) ) ),
					dtb_mini_card( '📆', 'Projet annuel', 'Un accompagnement sur toute l’année scolaire, avec des missions mensuelles.', 'dt-card--orange', dtb_join( dtb_p( '📆 Année scolaire · 🎯 Tous niveaux', 'dt-card__meta' ), dtb_p( '<strong>Objectif :</strong> installer de bonnes habitudes alimentaires dans la durée.' ) ) ),
					dtb_mini_card( '🎓', 'Formation enseignants', 'Une formation pour intégrer l’éducation nutritionnelle dans ses cours.', 'dt-card--yellow', dtb_join( dtb_p( '⏱ 1 journée · 🎓 Enseignants', 'dt-card__meta' ), dtb_p( '<strong>Objectif :</strong> donner aux enseignants des outils simples et ludiques.' ) ) ),
				),
				3
			),
			dtb_buttons( array( dtb_button( 'Demander une intervention', '/contact/', 'dt-btn--orange' ) ), 'center' )
		),
		'dt-section--alt',
		'ateliers'
	);

	$fiches = dtb_section(
		dtb_join(
			dtb_p( 'Ressources gratuites', 'dt-kicker dt-title-center' ),
			dtb_h( 'Les fiches de ' . dtb_mark( 'mission' ), 2, 'dt-title-center' ),
			dtb_p( 'Toutes nos fiches sont gratuites et prêtes à imprimer, pour la classe comme pour la maison.', 'dt-lead' ),
			dtb_grid(
				array(
					dtb_mini_card( '🍎', 'Les fruits et légumes de saison', 'Découvre quels aliments manger selon les mois de l’année.', '', dtb_p( '📄 1 page', 'dt-card__meta' ) ),
					dtb_mini_card( '🔍', 'Reconnaître les aliments ultra-transformés', 'Apprends à déjouer les pièges du rayon supermarché.', 'dt-card--orange', dtb_p( '📄 6 pages', 'dt-card__meta' ) ),
					dtb_mini_card( '👩‍🍳', 'Recettes de héros faciles', '10 recettes simples pour cuisiner comme un pro.', 'dt-card--yellow', dtb_p( '📄 6 pages', 'dt-card__meta' ) ),
					dtb_mini_card( '🎬', 'L’univers de tes super-héros', 'Regarde les aventures de nos héros pour mieux comprendre leur mission.', '', dtb_p( '<a href="https://youtu.be/gFKZfGhJDM0">▶ Voir la vidéo</a>', 'dt-card__meta' ) ),
				),
				4
			),
			dtb_p( 'Pour recevoir une fiche, écris-nous depuis la <a href="/contact/">page Contact</a>.', 'dt-lead' )
		),
		'',
		'fiches'
	);

	$jeux = dtb_section(
		dtb_join(
			dtb_p( 'Apprendre en jouant', 'dt-kicker dt-title-center' ),
			dtb_h( 'Les jeux ' . dtb_mark( 'éducatifs', 'orange-fonce' ), 2, 'dt-title-center' ),
			dtb_p( 'Transforme ton assiette ! Des jeux pour s’amuser avec ses super-héros préférés.', 'dt-lead' ),
			dtb_grid(
				array(
					dtb_mini_card( '🏆', 'Quiz des super-héros', 'Réponds aux questions avec Fraizette et Courgettix : pourquoi les carottes donnent-elles des super-pouvoirs ?' ),
					dtb_mini_card( '🧠', 'Mémoire des aliments', 'Retrouve les paires de fruits et légumes pour gagner la partie !', 'dt-card--orange' ),
					dtb_mini_card( '🥘', 'Le jeu des apparences', 'Deux paellas, un seul vrai plat de héros : sauras-tu choisir la meilleure ?', 'dt-card--yellow' ),
				),
				3
			),
			dtb_grid(
				array(
					dtb_card( dtb_join( dtb_img( 'paella1', 'dt-rounded' ), dtb_h( '⚠️ La paella « Cache-Cache »', 3 ), dtb_p( 'Version industrielle : colorants et beaucoup trop de sel pour briller artificiellement.' ) ), 'dt-card--orange' ),
					dtb_card( dtb_join( dtb_img( 'paella2', 'dt-rounded' ), dtb_h( '✅ La paella des héros', 3 ), dtb_p( 'Fait maison : ses couleurs viennent de vrais légumes et d’épices naturelles comme le safran.' ) ) ),
				),
				2
			),
			dtb_p( '<strong>Le conseil de Fraizette :</strong> le fait-maison est le seul vrai carburant des champions ! 💪', 'dt-lead' )
		),
		'dt-section--light',
		'jeux'
	);

	$engagement = dtb_section(
		dtb_join(
			dtb_p( 'Engagement citoyen', 'dt-kicker dt-title-center' ),
			dtb_h( 'Nous agissons aussi ' . dtb_mark( 'hors de l’école' ), 2, 'dt-title-center' ),
			dtb_grid(
				array(
					dtb_mini_card( '✊', 'Une pétition contre les additifs', 'Nous avons lancé une pétition citoyenne pour réduire les additifs dans les aliments transformés.', 'dt-card--orange', dtb_p( '<a href="/lancement-dune-petition-citoyenne/">Lire l’actualité →</a>' ) ),
					dtb_mini_card( '🚜', 'Aux côtés des agriculteurs', 'Pas de produits sains sans une agriculture respectée et une terre protégée : nous soutenons ceux qui nous nourrissent et une alimentation qui rémunère justement les producteurs.', 'dt-card--yellow' ),
				),
				2
			)
		),
		'',
		'engagement'
	);

	$cta = dtb_section(
		dtb_group(
			dtb_join(
				dtb_h( 'Envie d’organiser une mission ?' ),
				dtb_p( 'Écris-nous pour une intervention dans ton école, ton centre de loisirs ou ton association.', 'dt-lead' ),
				dtb_buttons( array( dtb_button( 'Nous contacter', '/contact/', 'dt-btn--green' ) ), 'center' )
			),
			'dt-cta',
			array( 'align' => 'wide' )
		),
		'dt-section--alt'
	);

	return dtb_join( $hero, $ateliers, $fiches, $jeux, $engagement, $cta );
}

function dt_content_contact( $shortcode ) {
	$hero = dtb_page_hero( 'Contact', 'Envoie un message aux ' . dtb_mark( 'héros' ) . ' !', 'Une question, une demande d’intervention, l’envie de devenir bénévole ou de nous soutenir ? Écris-nous, on te répond vite.' );

	$form = $shortcode
		? "<!-- wp:shortcode -->\n$shortcode\n<!-- /wp:shortcode -->"
		: dtb_p( 'Le formulaire sera affiché ici dès que Contact Form 7 sera actif.' );

	$main = dtb_section(
		dtb_columns(
			array(
				dtb_column( dtb_group( dtb_join( dtb_h( 'Écris-nous' ), dtb_p( 'Tous les champs sont obligatoires.' ), $form ), 'dt-form-card' ), '60%', 'top' ),
				dtb_column(
					dtb_join(
						dtb_h( 'Nos coordonnées', 3 ),
						dtb_group(
							dtb_join(
								dtb_p( '<strong>📍 Adresse</strong><br>12 rue des Transformations<br>75010 Paris, France' ),
								dtb_p( '<strong>📞 Téléphone</strong><br><a href="tel:+33145678910">+33 1 45 67 89 10</a>' ),
								dtb_p( '<strong>✉️ E-mail</strong><br><a href="mailto:contact@lesdetransformers.fr">contact@lesdetransformers.fr</a>' )
							),
							'dt-contact-info'
						),
						dtb_p( 'Coordonnées fictives : Les Détransformers est un projet étudiant (BUT MMI).', 'dt-note' ),
						dtb_h( 'Suis nos aventures', 3 ),
						dtb_social(),
						dtb_card( dtb_join( dtb_h( '🏫 Demander une intervention', 4 ), dtb_p( 'Indique « Intervention » dans l’objet, puis précise le niveau de la classe, le nombre d’élèves et la période souhaitée.' ) ), 'dt-card--yellow' )
					),
					'40%',
					'top'
				),
			),
			'',
			'top'
		)
	);

	return dtb_join( $hero, $main );
}

function dt_content_post_school() {
	return dtb_join(
		dtb_p( 'Cette semaine, les Détransformers étaient en intervention dans une école pour une aventure gourmande ! Au programme : découvrir les super-pouvoirs des fruits et légumes et apprendre, dès maintenant, à devenir le héros de sa propre santé.' ),
		dtb_h( 'Une mission Détransformation en classe' ),
		dtb_p( 'Pendant l’atelier, les élèves ont fait équipe avec Fraizette, Myrtillo et Courgettix pour déjouer les pièges du Docteur Mabouffe. Chaque étape de la mission était l’occasion d’apprendre en jouant :' ),
		dtb_list(
			array(
				'🍓 comprendre pourquoi l’énergie durable vient des fruits frais et des aliments naturels ;',
				'🫐 lire une étiquette avec Myrtillo pour savoir ce que l’on mange vraiment ;',
				'🥘 comparer une paella industrielle et une paella maison grâce au jeu des apparences ;',
				'🥒 parler des saisons et du respect des légumes avec Courgettix.',
			)
		),
		dtb_img( 'paella2', '' ),
		dtb_h( 'Bravo aux nouveaux petits Détransformers !' ),
		dtb_p( 'Les enfants ont adoré découvrir nos missions et apprendre à mieux manger. Chacun est reparti avec l’envie de goûter au plaisir sain et malin… et de partager ses nouveaux super-pouvoirs à la maison.' ),
		dtb_h( 'Et dans votre école ?' ),
		dtb_p( 'Nos ateliers en classe durent 2 heures et s’adressent aux élèves du CE1 au CM2. Envie d’une intervention dans votre école ?' ),
		dtb_buttons( array( dtb_button( 'Demander une intervention', '/contact/', 'dt-btn--orange' ) ) )
	);
}

function dt_content_post_petition() {
	return dtb_join(
		dtb_p( 'Savez-vous vraiment ce qu’il y a dans votre assiette ? Entre additifs cachés et produits ultra-transformés, il est parfois difficile de s’y retrouver. Chez les Détransformers, on a décidé de changer la donne : nous lançons une pétition citoyenne pour réduire les additifs dans les aliments transformés.' ),
		dtb_h( 'Pourquoi cette pétition ?' ),
		dtb_p( 'Les produits ultra-transformés peuvent sembler pratiques et amusants, mais leur excès nuit à la santé et à la planète. Colorants, sucres raffinés, exhausteurs de goût : le Docteur Mabouffe adore en mettre partout ! Notre objectif est simple : que chacun puisse savoir ce qu’il mange et choisir des aliments plus naturels.' ),
		dtb_h( 'Ce que nous demandons' ),
		dtb_list(
			array(
				'réduire les additifs dans les aliments transformés, à commencer par ceux destinés aux enfants ;',
				'mieux informer les familles sur la composition des produits, avec des étiquettes faciles à comprendre.',
			)
		),
		dtb_h( 'Comment participer ?' ),
		dtb_p( 'Signe la pétition, parles-en autour de toi et partage notre fiche « Reconnaître les aliments ultra-transformés ». Pour recevoir le lien de la pétition ou relayer l’action dans ton école, contacte-nous !' ),
		dtb_buttons( array( dtb_button( 'Nous contacter', '/contact/', 'dt-btn--orange' ) ) )
	);
}

/* -------------------------------------------------------------------------
 * Étape 4 – thème, formulaire, pages, articles, menu
 * ---------------------------------------------------------------------- */
function dt_setup_upsert( $type, $slug, $title, $content, $extra = array() ) {
	$existing = get_page_by_path( $slug, OBJECT, $type );
	$data     = array_merge(
		array(
			'post_type'    => $type,
			'post_name'    => $slug,
			'post_title'   => $title,
			'post_content' => $content,
			'post_status'  => 'publish',
		),
		$extra
	);
	$template = $data['page_template'] ?? '';
	unset( $data['page_template'] );
	if ( $existing ) {
		$data['ID'] = $existing->ID;
		$id         = wp_update_post( wp_slash( $data ), true );
	} else {
		$id = wp_insert_post( wp_slash( $data ), true );
	}
	if ( is_wp_error( $id ) ) {
		dt_setup_log( '❌ ' . $title . ' : ' . $id->get_error_message() );
		return 0;
	}
	if ( $template ) {
		update_post_meta( $id, '_wp_page_template', $template );
	}
	return (int) $id;
}

function dt_setup_contact_form() {
	if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
		dt_setup_log( '⚠️ Contact Form 7 n’est pas chargé : formulaire non créé.' );
		return '';
	}
	$existing = get_posts( array( 'post_type' => 'wpcf7_contact_form', 'title' => 'Formulaire de contact – Les Détransformers', 'numberposts' => 1 ) );
	if ( $existing ) {
		$cf = WPCF7_ContactForm::get_instance( $existing[0]->ID );
	} else {
		$cf = WPCF7_ContactForm::get_template( array( 'title' => 'Formulaire de contact – Les Détransformers', 'locale' => 'fr_FR' ) );
	}
	// Le formulaire d'exemple créé par Contact Form 7 à l'activation est mis à la corbeille.
	foreach ( get_posts( array( 'post_type' => 'wpcf7_contact_form', 'numberposts' => 5 ) ) as $demo ) {
		if ( in_array( $demo->post_title, array( 'Formulaire de contact 1', 'Contact form 1' ), true ) ) {
			wp_trash_post( $demo->ID );
		}
	}
	$props         = $cf->get_properties();
	$props['form'] = '<label> Nom et prénom
    [text* your-name autocomplete:name placeholder "Ex. : Zoé Vitamine"] </label>

<label> Adresse e-mail
    [email* your-email autocomplete:email placeholder "prenom.nom@exemple.fr"] </label>

<label> Objet du message
    [text* your-subject placeholder "Ex. : Intervention dans ma classe de CE2"] </label>

<label> Message
    [textarea* your-message placeholder "Ton message pour les héros…"] </label>

[submit "Envoyer"]';
	$props['mail']['subject']            = '[_site_title] – [your-subject]';
	$props['mail']['sender']             = '[_site_title] <wordpress@' . wp_parse_url( home_url(), PHP_URL_HOST ) . '>';
	$props['mail']['recipient']          = '[_site_admin_email]';
	$props['mail']['body']               = "De : [your-name] <[your-email]>\nObjet : [your-subject]\n\nMessage :\n[your-message]\n\n-- \nCet e-mail a été envoyé depuis le formulaire de contact du site [_site_title] ([_site_url]).";
	$props['mail']['additional_headers'] = 'Reply-To: [your-email]';
	$props['messages']                   = array_merge(
		(array) ( $props['messages'] ?? array() ),
		array(
			'mail_sent_ok'     => 'Merci ! Ton message a bien été envoyé aux héros.',
			'mail_sent_ng'     => 'Une erreur est survenue lors de l’envoi. Réessaie plus tard.',
			'validation_error' => 'Un ou plusieurs champs contiennent une erreur. Vérifie-les et réessaie.',
			'spam'             => 'Une erreur est survenue lors de l’envoi. Réessaie plus tard.',
			'invalid_required' => 'Ce champ est obligatoire.',
			'invalid_email'    => 'Cette adresse e-mail n’est pas valide.',
			'invalid_too_long' => 'Ce texte est trop long.',
			'invalid_too_short' => 'Ce texte est trop court.',
		)
	);
	$cf->set_properties( $props );
	$cf->save();
	$sc = method_exists( $cf, 'shortcode' ) ? $cf->shortcode() : '[contact-form-7 id="' . $cf->id() . '" title="' . $cf->title() . '"]';
	dt_setup_log( 'Formulaire Contact Form 7 créé (nom, e-mail, objet, message, bouton Envoyer).' );
	return $sc;
}

function dt_setup_step_content() {
	dt_setup_log( 'Étape 4 : thème, pages, articles, formulaire et menu.' );
	$media = get_option( 'dt_media', array() );

	// Thème.
	$theme = wp_get_theme( 'detransformers' );
	if ( $theme->exists() ) {
		switch_theme( 'detransformers' );
		dt_setup_log( 'Thème « Les Détransformers » activé.' );
	} else {
		dt_setup_log( '❌ Thème detransformers introuvable dans wp-content/themes.' );
	}

	// Logo.
	if ( ! empty( $media['logo'] ) ) {
		update_option( 'site_logo', (int) $media['logo'] );
		set_theme_mod( 'custom_logo', (int) $media['logo'] );
		dt_setup_log( 'Logo du site défini.' );
	}
	if ( ! empty( $media['fraizette'] ) ) {
		update_option( 'site_icon', (int) $media['fraizette'] );
	}

	// Formulaire.
	$shortcode = dt_setup_contact_form();

	// Pages.
	$tpl     = array( 'page_template' => 'page-vitrine' );
	$home    = dt_setup_upsert( 'page', 'accueil', 'Accueil', dt_content_home(), $tpl + array( 'menu_order' => 1 ) );
	$about   = dt_setup_upsert( 'page', 'a-propos', 'À propos', dt_content_about(), $tpl + array( 'menu_order' => 2, 'post_excerpt' => 'Qui sont les Détransformers : histoire, mission, valeurs, héros et équipe.' ) );
	$acts    = dt_setup_upsert( 'page', 'nos-activites', 'Nos activités', dt_content_activities(), $tpl + array( 'menu_order' => 3 ) );
	$news    = dt_setup_upsert( 'page', 'actualites', 'Actualités', '', array( 'menu_order' => 4 ) );
	$contact = dt_setup_upsert( 'page', 'contact', 'Contact', dt_content_contact( $shortcode ), $tpl + array( 'menu_order' => 5 ) );
	dt_setup_log( 'Pages créées : Accueil, À propos, Nos activités, Actualités, Contact.' );

	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $home );
	update_option( 'page_for_posts', $news );
	dt_setup_log( 'Page d’accueil statique = Accueil ; page des articles = Actualités.' );

	// Catégorie.
	$cat = term_exists( 'Nos actions', 'category' );
	if ( ! $cat ) {
		$cat = wp_insert_term( 'Nos actions', 'category', array( 'slug' => 'nos-actions' ) );
	}
	$cat_id = is_array( $cat ) ? (int) $cat['term_id'] : 0;
	if ( $cat_id ) {
		wp_update_term( 1, 'category', array( 'name' => 'Vie de l’association', 'slug' => 'vie-association' ) );
	}

	// Articles.
	$p1 = dt_setup_upsert(
		'post',
		'notre-passage-dans-les-ecoles',
		'Notre passage dans les écoles',
		dt_content_post_school(),
		array(
			'post_excerpt'  => 'Les enfants ont adoré découvrir nos missions et apprendre à mieux manger ! Retour sur une intervention gourmande en classe.',
			'post_date'     => '2026-11-18 10:00:00',
			'post_category' => array_filter( array( $cat_id ) ),
		)
	);
	$p2 = dt_setup_upsert(
		'post',
		'lancement-dune-petition-citoyenne',
		'Lancement d’une pétition citoyenne',
		dt_content_post_petition(),
		array(
			'post_excerpt'  => 'Nous lançons une pétition pour réduire les additifs dans les aliments transformés. On t’explique pourquoi et comment participer.',
			'post_date'     => '2026-11-25 10:00:00',
			'post_category' => array_filter( array( $cat_id ) ),
		)
	);
	if ( $p1 && ! empty( $media['article1'] ) ) {
		set_post_thumbnail( $p1, (int) $media['article1'] );
	}
	if ( $p2 && ! empty( $media['article2'] ) ) {
		set_post_thumbnail( $p2, (int) $media['article2'] );
	}
	dt_setup_log( 'Articles publiés avec image de couverture : « Notre passage dans les écoles », « Lancement d’une pétition citoyenne ».' );

	// Menu de navigation (bloc Navigation).
	$items = array();
	foreach ( array( $home => '', $about => '', $acts => '', $news => '', $contact => 'dt-nav-cta' ) as $pid => $class ) {
		if ( ! $pid ) {
			continue;
		}
		$attrs   = array(
			'label'          => get_the_title( $pid ),
			'type'           => 'page',
			'id'             => $pid,
			'url'            => get_permalink( $pid ),
			'kind'           => 'post-type',
			'isTopLevelLink' => true,
		);
		if ( $class ) {
			$attrs['className'] = $class;
		}
		$items[] = '<!-- wp:navigation-link ' . wp_json_encode( $attrs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . ' /-->';
	}
	$nav_existing = get_posts( array( 'post_type' => 'wp_navigation', 'title' => 'Menu principal', 'numberposts' => 1, 'post_status' => 'publish' ) );
	$nav_id       = dt_setup_upsert( 'wp_navigation', $nav_existing ? $nav_existing[0]->post_name : 'menu-principal', 'Menu principal', implode( "\n", $items ) );
	if ( $nav_id ) {
		$header_file = get_theme_root() . '/detransformers/parts/header.html';
		$header      = '<!-- wp:group {"layout":{"type":"constrained"}} -->' . "\n"
			. '<div class="wp-block-group"><!-- wp:group {"align":"wide","className":"dt-header__inner","layout":{"type":"flex","flexWrap":"nowrap","justifyContent":"space-between"}} -->' . "\n"
			. '<div class="wp-block-group alignwide dt-header__inner"><!-- wp:site-logo {"width":150} /-->' . "\n\n"
			. '<!-- wp:navigation {"ref":' . $nav_id . ',"overlayMenu":"mobile","className":"dt-nav","layout":{"type":"flex","justifyContent":"right"}} /--></div>' . "\n"
			. '<!-- /wp:group --></div>' . "\n" . '<!-- /wp:group -->' . "\n";
		if ( false !== @file_put_contents( $header_file, $header ) ) {
			dt_setup_log( 'Menu « Menu principal » créé et relié à l’en-tête (Accueil, À propos, Nos activités, Actualités, Contact).' );
		} else {
			dt_setup_log( '⚠️ Menu créé, mais l’en-tête n’a pas pu être mis à jour.' );
		}
	}

	flush_rewrite_rules( false );
}

/* -------------------------------------------------------------------------
 * Page de compte rendu : Outils → Installation Détransformers
 * ---------------------------------------------------------------------- */
add_action(
	'admin_menu',
	function () {
		add_management_page( 'Installation Détransformers', 'Installation Détransformers', 'manage_options', 'dt-setup', 'dt_setup_report_page' );
	}
);

function dt_setup_report_page() {
	$log  = get_option( 'dt_setup_log', array() );
	$done = get_option( 'dt_setup_done' );
	echo '<div class="wrap"><h1>Installation du site Les Détransformers</h1>';
	echo $done
		? '<div class="notice notice-success"><p><strong>Installation terminée</strong> (' . esc_html( $done ) . '). <a href="' . esc_url( home_url( '/' ) ) . '" target="_blank">Voir le site →</a></p></div>'
		: '<div class="notice notice-warning"><p>Installation en cours ou non démarrée (étape ' . (int) get_option( 'dt_setup_step', 1 ) . ').</p></div>';
	echo '<ol style="font-size:14px;line-height:1.8">';
	foreach ( $log as $line ) {
		echo '<li>' . esc_html( $line ) . '</li>';
	}
	echo '</ol></div>';
}
