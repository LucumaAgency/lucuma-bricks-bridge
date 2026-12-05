<?php
/**
 * Plugin Name: Lucuma Bricks Bridge
 * Description: Endpoint REST para leer y escribir el contenido Bricks de una página (y el header/footer de las plantillas) desde fuera (importa JSON en formato bricksCopiedElements). Con respaldo automático y restauración. Desde 1.1.0: tipo y condiciones de plantillas, crear plantillas, clases globales, noindex por página y vista previa privada de borradores. Desde 1.2.0: mapa de enlaces para navegar la vista previa. Desde 1.3.0: reemplazar el archivo de una imagen (mismo ID)  guardando el original. Desde 1.7.0: ajustes de WP Rocket por API (lista cerrada de claves, con copia y restore) y purga de caché. Desde 1.4.0: diagnóstico de correo (envío de prueba con registro) y lectura de los ajustes que usa la acción Email de los formularios Bricks.
 * Version: 1.7.2
 * Author: Lucuma Agency
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Lucuma_Bricks_Bridge {

	const NS            = 'lucuma-bricks/v1';
	const META_CONTENT  = '_bricks_page_content_2';
	/** Clave antigua: algunas plantillas (p. ej. footers creados con Bricks viejo) siguen ahí. */
	const META_CONTENT_LEGACY = '_bricks_page_content';
	/** Áreas de plantilla (header y footer de Bricks guardan sus elementos aparte). */
	const META_AREAS    = [ 'header' => '_bricks_page_header_2', 'footer' => '_bricks_page_footer_2' ];
	const META_MODE     = '_bricks_editor_mode';
	const META_BACKUPS  = '_lucuma_bricks_backups';
	const OPT_CLASSES   = 'bricks_global_classes';
	const MAX_BACKUPS   = 5;
	const VERSION       = '1.7.2';
	/** Plantillas: tipo y ajustes (condiciones) tal como los guarda Bricks. */
	const META_TPL_TYPE     = '_bricks_template_type';
	const META_TPL_SETTINGS = '_bricks_template_settings';
	const META_TPL_BACKUPS  = '_lucuma_tpl_backups';
	const OPT_CLASS_BACKUPS = 'lucuma_bricks_classes_backups';
	const META_NOINDEX      = '_lucuma_noindex';
	const OPT_PREVIEW       = 'lucuma_bricks_preview';
	const PREVIEW_ARG       = 'lucuma_preview';
	const OPT_PREVIEW_MAP   = 'lucuma_bricks_preview_map';
	const META_MEDIA_ORIG   = '_lucuma_original_file';

	public static function init() {
		add_action( 'rest_api_init', [ __CLASS__, 'routes' ] );
		add_filter( 'wp_robots', [ __CLASS__, 'robots' ] );
		// Vista previa privada: solo actúa si la URL trae un token válido.
		add_filter( 'posts_results', [ __CLASS__, 'preview_posts' ], 10, 2 );
		add_filter( 'bricks/active_templates', [ __CLASS__, 'preview_templates' ], 999, 3 );
		add_action( 'template_redirect', [ __CLASS__, 'preview_headers' ], 0 );
		add_action( 'wp_footer', [ __CLASS__, 'preview_links_script' ], 999 );
	}

	public static function routes() {
		$perm = function ( $req ) {
			$id = (int) $req->get_param( 'id' );
			return $id ? current_user_can( 'edit_post', $id ) : current_user_can( 'edit_pages' );
		};
		register_rest_route( self::NS, '/health', [
			'methods' => 'GET', 'permission_callback' => '__return_true',
			'callback' => function () {
				return [ 'ok' => true, 'bricks' => defined( 'BRICKS_VERSION' ) ? BRICKS_VERSION : null, 'plugin' => self::VERSION ];
			},
		] );
		register_rest_route( self::NS, '/pages/(?P<id>\d+)', [
			'methods' => 'GET', 'permission_callback' => $perm, 'callback' => [ __CLASS__, 'get_page' ],
		] );
		register_rest_route( self::NS, '/pages/(?P<id>\d+)/content', [
			'methods' => 'POST', 'permission_callback' => $perm, 'callback' => [ __CLASS__, 'set_content' ],
		] );
		register_rest_route( self::NS, '/pages/(?P<id>\d+)/restore', [
			'methods' => 'POST', 'permission_callback' => $perm, 'callback' => [ __CLASS__, 'restore' ],
		] );
		register_rest_route( self::NS, '/pages/(?P<id>\d+)/css', [
			'methods' => 'POST', 'permission_callback' => $perm,
			'callback' => function ( $req ) {
				$id   = (int) $req['id'];
				$area = self::area( $req );
				if ( is_wp_error( $area ) ) return $area;
				$c  = get_post_meta( $id, self::key_for( $id, $area ), true );
				if ( ! is_array( $c ) ) return new WP_Error( 'not_found', 'Sin contenido Bricks', [ 'status' => 404 ] );
				return [ 'ok' => true, 'id' => $id, 'area' => $area, 'css' => self::regenerate_css( $id, $c, $area ) ];
			},
		] );
		register_rest_route( self::NS, '/pages', [
			'methods' => 'POST', 'permission_callback' => $perm, 'callback' => [ __CLASS__, 'create_page' ],
		] );
		register_rest_route( self::NS, '/templates', [
			[ 'methods' => 'GET', 'permission_callback' => $perm, 'callback' => [ __CLASS__, 'list_templates' ] ],
			[ 'methods' => 'POST', 'permission_callback' => $perm, 'callback' => [ __CLASS__, 'create_template' ] ],
		] );
		register_rest_route( self::NS, '/templates/(?P<id>\d+)/settings', [
			[ 'methods' => 'GET', 'permission_callback' => $perm, 'callback' => [ __CLASS__, 'get_template_settings' ] ],
			[ 'methods' => 'POST', 'permission_callback' => $perm, 'callback' => [ __CLASS__, 'set_template_settings' ] ],
		] );
		register_rest_route( self::NS, '/templates/(?P<id>\d+)/settings/restore', [
			'methods' => 'POST', 'permission_callback' => $perm, 'callback' => [ __CLASS__, 'restore_template_settings' ],
		] );
		$admin = function () { return current_user_can( 'manage_options' ); };
		register_rest_route( self::NS, '/classes', [
			[ 'methods' => 'GET', 'permission_callback' => $perm, 'callback' => function () { return get_option( self::OPT_CLASSES, [] ); } ],
			[ 'methods' => 'POST', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'upsert_classes' ] ],
		] );
		register_rest_route( self::NS, '/pages/(?P<id>\d+)/noindex', [
			'methods' => 'POST', 'permission_callback' => $perm, 'callback' => [ __CLASS__, 'set_noindex' ],
		] );
		register_rest_route( self::NS, '/preview', [
			[ 'methods' => 'POST', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'create_preview' ] ],
			[ 'methods' => 'DELETE', 'permission_callback' => $admin, 'callback' => function () {
				delete_option( self::OPT_PREVIEW ); return [ 'ok' => true, 'revoked' => true ];
			} ],
		] );
		register_rest_route( self::NS, '/preview/map', [
			[ 'methods' => 'GET', 'permission_callback' => $admin, 'callback' => function () {
				return [ 'ok' => true, 'rules' => get_option( self::OPT_PREVIEW_MAP, [] ) ];
			} ],
			[ 'methods' => 'POST', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'set_preview_map' ] ],
		] );
		$media = function () { return current_user_can( 'upload_files' ) && current_user_can( 'manage_options' ); };
		register_rest_route( self::NS, '/media/(?P<id>\d+)/replace', [
			'methods' => 'POST', 'permission_callback' => $media, 'callback' => [ __CLASS__, 'media_replace' ],
		] );
		register_rest_route( self::NS, '/media/(?P<id>\d+)/restore', [
			'methods' => 'POST', 'permission_callback' => $media, 'callback' => [ __CLASS__, 'media_restore' ],
		] );
		// 1.4.0: diagnóstico de correo, solo administradores.
		$admin = function () { return current_user_can( 'manage_options' ); };
		register_rest_route( self::NS, '/setup', [
			[ 'methods' => 'GET', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'setup_estado' ] ],
			[ 'methods' => 'POST', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'setup_aplicar' ] ],
		] );
		register_rest_route( self::NS, '/style', [
			[ 'methods' => 'GET', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'style_get' ] ],
			[ 'methods' => 'POST', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'style_set' ] ],
		] );
		register_rest_route( self::NS, '/setup/bricks-diag', [
			'methods' => 'GET', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'bricks_diag' ],
		] );
		register_rest_route( self::NS, '/mail/config', [
			'methods' => 'GET', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'mail_config' ],
		] );
		register_rest_route( self::NS, '/mail/test', [
			'methods' => 'POST', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'mail_test' ],
		] );
		register_rest_route( self::NS, '/mail/log', [
			'methods' => 'GET', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'mail_log' ],
		] );
		register_rest_route( self::NS, '/forms/email-source', [
			'methods' => 'GET', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'form_email_source' ],
		] );
		register_rest_route( self::NS, '/rocket', [
			[ 'methods' => 'GET', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'rocket_get' ] ],
			[ 'methods' => 'POST', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'rocket_set' ] ],
		] );
		register_rest_route( self::NS, '/rocket/restore', [
			'methods' => 'POST', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'rocket_restore' ],
		] );
		register_rest_route( self::NS, '/rocket/purge', [
			'methods' => 'POST', 'permission_callback' => $admin, 'callback' => [ __CLASS__, 'rocket_purge' ],
		] );
	}

	/* ---------- Medios: reemplazar el archivo de una imagen sin cambiar su ID ---------- */

	/**
	 * POST /media/{id}/replace (multipart, campo "file"). Mismo formato que el original.
	 * El original se guarda junto al archivo como <nombre>-original.<ext> (una sola vez) y se regeneran
	 * los tamaños. Pensado para imágenes subidas enormes a las que WordPress no pudo generar tamaños.
	 */
	public static function media_replace( $req ) {
		$id   = (int) $req['id'];
		$path = get_attached_file( $id );
		if ( ! $path || ! file_exists( $path ) || ! wp_attachment_is_image( $id ) ) {
			return new WP_Error( 'no_image', 'No existe la imagen', [ 'status' => 404 ] );
		}
		$files = $req->get_file_params();
		if ( empty( $files['file']['tmp_name'] ) || ! is_uploaded_file( $files['file']['tmp_name'] ) ) {
			return new WP_Error( 'no_file', 'Falta el archivo (campo file)', [ 'status' => 400 ] );
		}
		$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$chk = wp_check_filetype_and_ext( $files['file']['tmp_name'], 'x.' . $ext );
		$new = @getimagesize( $files['file']['tmp_name'] );
		if ( ! $new || empty( $chk['type'] ) || $new['mime'] !== $chk['type'] ) {
			return new WP_Error( 'bad_type', 'El archivo debe ser una imagen .' . $ext, [ 'status' => 400 ] );
		}
		$orig = get_post_meta( $id, self::META_MEDIA_ORIG, true );
		if ( ! $orig ) {
			$orig = preg_replace( '/\.' . preg_quote( $ext, '/' ) . '$/i', '-original.' . $ext, $path );
			if ( ! copy( $path, $orig ) ) return new WP_Error( 'backup', 'No se pudo guardar el original', [ 'status' => 500 ] );
			update_post_meta( $id, self::META_MEDIA_ORIG, $orig );
		}
		self::media_delete_sizes( $id, $path );
		if ( ! move_uploaded_file( $files['file']['tmp_name'], $path ) ) {
			return new WP_Error( 'move', 'No se pudo escribir el archivo', [ 'status' => 500 ] );
		}
		return self::media_regenerate( $id, $path, $orig );
	}

	/** POST /media/{id}/restore: vuelve a poner el original guardado por /replace. */
	public static function media_restore( $req ) {
		$id   = (int) $req['id'];
		$path = get_attached_file( $id );
		$orig = get_post_meta( $id, self::META_MEDIA_ORIG, true );
		if ( ! $orig || ! file_exists( $orig ) ) return new WP_Error( 'no_backup', 'No hay original guardado', [ 'status' => 404 ] );
		self::media_delete_sizes( $id, $path );
		if ( ! copy( $orig, $path ) ) return new WP_Error( 'copy', 'No se pudo restaurar', [ 'status' => 500 ] );
		return self::media_regenerate( $id, $path, $orig );
	}

	private static function media_delete_sizes( $id, $path ) {
		$meta = wp_get_attachment_metadata( $id );
		if ( empty( $meta['sizes'] ) ) return;
		$dir = dirname( $path );
		foreach ( $meta['sizes'] as $s ) {
			if ( ! empty( $s['file'] ) && file_exists( $dir . '/' . $s['file'] ) ) @unlink( $dir . '/' . $s['file'] );
		}
	}

	private static function media_regenerate( $id, $path, $orig ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		clearstatcache();
		$meta = wp_generate_attachment_metadata( $id, $path );
		wp_update_attachment_metadata( $id, $meta );
		clean_post_cache( $id );
		return [ 'ok' => true, 'id' => $id, 'width' => $meta['width'] ?? null, 'height' => $meta['height'] ?? null,
			'filesize' => $meta['filesize'] ?? filesize( $path ), 'sizes' => array_keys( $meta['sizes'] ?? [] ),
			'original' => basename( $orig ) ];
	}

	/* ---------- Plantillas: crear, tipo y condiciones ---------- */

	/** POST /templates {title, type, status} crea una plantilla vacía de Bricks. */
	public static function create_template( $req ) {
		$b = $req->get_json_params();
		$title = sanitize_text_field( $b['title'] ?? '' );
		$type  = sanitize_key( $b['type'] ?? '' );
		if ( ! $title || ! $type ) return new WP_Error( 'bad_args', 'Faltan "title" y "type"', [ 'status' => 400 ] );
		$id = wp_insert_post( [ 'post_type' => 'bricks_template', 'post_title' => $title,
			'post_status' => in_array( $b['status'] ?? 'publish', [ 'publish', 'draft' ], true ) ? ( $b['status'] ?? 'publish' ) : 'publish' ], true );
		if ( is_wp_error( $id ) ) return $id;
		update_post_meta( $id, self::META_TPL_TYPE, $type );
		update_post_meta( $id, self::META_MODE, 'bricks' );
		return [ 'ok' => true, 'id' => $id, 'title' => $title, 'type' => $type ];
	}

	public static function get_template_settings( $req ) {
		$id = (int) $req['id'];
		$p  = get_post( $id );
		if ( ! $p || $p->post_type !== 'bricks_template' ) return new WP_Error( 'not_found', 'Plantilla no encontrada', [ 'status' => 404 ] );
		$s = get_post_meta( $id, self::META_TPL_SETTINGS, true );
		$bk = get_post_meta( $id, self::META_TPL_BACKUPS, true );
		return [ 'id' => $id, 'title' => $p->post_title, 'type' => get_post_meta( $id, self::META_TPL_TYPE, true ),
			'settings' => is_array( $s ) ? $s : new stdClass(),
			'backups' => is_array( $bk ) ? array_map( function ( $x ) { return [ 'key' => $x['key'], 'date' => $x['date'], 'nota' => $x['nota'] ]; }, $bk ) : [] ];
	}

	/**
	 * POST /templates/{id}/settings
	 * {type?, conditions?: [...] (reemplaza templateConditions; [] las quita), settings?: {...} (reemplaza todo), nota?}
	 * Guarda un respaldo del tipo y los ajustes anteriores.
	 */
	public static function set_template_settings( $req ) {
		$id = (int) $req['id'];
		$p  = get_post( $id );
		if ( ! $p || $p->post_type !== 'bricks_template' ) return new WP_Error( 'not_found', 'Plantilla no encontrada', [ 'status' => 404 ] );
		$b = $req->get_json_params();
		if ( ! is_array( $b ) ) return new WP_Error( 'bad_json', 'El body debe ser JSON', [ 'status' => 400 ] );
		$old_type = get_post_meta( $id, self::META_TPL_TYPE, true );
		$old      = get_post_meta( $id, self::META_TPL_SETTINGS, true );
		$old      = is_array( $old ) ? $old : [];
		$new      = $old;
		if ( isset( $b['settings'] ) ) {
			if ( ! is_array( $b['settings'] ) ) return new WP_Error( 'bad_settings', '"settings" debe ser un objeto', [ 'status' => 400 ] );
			$new = $b['settings'];
		}
		if ( array_key_exists( 'conditions', $b ) ) {
			if ( ! is_array( $b['conditions'] ) ) return new WP_Error( 'bad_conditions', '"conditions" debe ser una lista', [ 'status' => 400 ] );
			if ( $b['conditions'] ) $new['templateConditions'] = array_values( $b['conditions'] );
			else unset( $new['templateConditions'] );
		}
		$key = self::tpl_backup( $id, $old_type, $old, sanitize_text_field( $b['nota'] ?? 'antes de cambiar ajustes' ) );
		if ( isset( $b['type'] ) ) update_post_meta( $id, self::META_TPL_TYPE, sanitize_key( $b['type'] ) );
		if ( $new ) update_post_meta( $id, self::META_TPL_SETTINGS, wp_slash( $new ) );
		else delete_post_meta( $id, self::META_TPL_SETTINGS );
		wp_update_post( [ 'ID' => $id ] );
		self::flush_bricks_caches();
		return [ 'ok' => true, 'id' => $id, 'type' => get_post_meta( $id, self::META_TPL_TYPE, true ),
			'settings' => $new ?: new stdClass(), 'backup' => $key ];
	}

	public static function restore_template_settings( $req ) {
		$id = (int) $req['id'];
		$bk = get_post_meta( $id, self::META_TPL_BACKUPS, true );
		if ( ! is_array( $bk ) || ! $bk ) return new WP_Error( 'no_backups', 'Sin respaldos', [ 'status' => 404 ] );
		$b = $req->get_json_params();
		$want = is_array( $b ) && ! empty( $b['backup'] ) ? $b['backup'] : end( $bk )['key'];
		$found = null;
		foreach ( $bk as $x ) if ( $x['key'] === $want ) $found = $x;
		if ( ! $found ) return new WP_Error( 'bad_key', 'Respaldo no encontrado', [ 'status' => 404 ] );
		$cur = get_post_meta( $id, self::META_TPL_SETTINGS, true );
		self::tpl_backup( $id, get_post_meta( $id, self::META_TPL_TYPE, true ), is_array( $cur ) ? $cur : [], 'antes de restaurar ' . $want );
		if ( $found['type'] !== '' ) update_post_meta( $id, self::META_TPL_TYPE, $found['type'] );
		if ( $found['settings'] ) update_post_meta( $id, self::META_TPL_SETTINGS, wp_slash( $found['settings'] ) );
		else delete_post_meta( $id, self::META_TPL_SETTINGS );
		wp_update_post( [ 'ID' => $id ] );
		self::flush_bricks_caches();
		return [ 'ok' => true, 'restored' => $want ];
	}

	private static function tpl_backup( $id, $type, $settings, $nota ) {
		$bk = get_post_meta( $id, self::META_TPL_BACKUPS, true );
		if ( ! is_array( $bk ) ) $bk = [];
		$key = gmdate( 'Ymd-His' ) . '-' . substr( md5( wp_rand() ), 0, 4 );
		$bk[] = [ 'key' => $key, 'date' => current_time( 'mysql' ), 'nota' => $nota, 'type' => (string) $type, 'settings' => $settings ];
		update_post_meta( $id, self::META_TPL_BACKUPS, wp_slash( array_slice( $bk, -10 ) ) );
		return $key;
	}

	/** Bricks guarda en caché qué plantillas aplican; se limpia tras cambiar condiciones. */
	private static function flush_bricks_caches() {
		delete_transient( 'bricks_template_conditions' );
		if ( function_exists( 'wp_cache_flush' ) ) wp_cache_flush();
	}

	/* ---------- Clases globales (actualizar, no solo añadir) ---------- */

	/** POST /classes {classes:[{id,name,settings}], nota?} reemplaza por id las existentes y añade las nuevas. */
	public static function upsert_classes( $req ) {
		$b = $req->get_json_params();
		$in = is_array( $b ) && isset( $b['classes'] ) && is_array( $b['classes'] ) ? $b['classes'] : null;
		if ( $in === null ) return new WP_Error( 'no_classes', 'Falta "classes"', [ 'status' => 400 ] );
		$opt = get_option( self::OPT_CLASSES, [] );
		if ( ! is_array( $opt ) ) $opt = [];
		$bk = get_option( self::OPT_CLASS_BACKUPS, [] );
		if ( ! is_array( $bk ) ) $bk = [];
		$bk[] = [ 'date' => current_time( 'mysql' ), 'nota' => sanitize_text_field( $b['nota'] ?? '' ), 'classes' => $opt ];
		update_option( self::OPT_CLASS_BACKUPS, array_slice( $bk, -5 ), false );
		$pos = [];
		foreach ( $opt as $i => $c ) if ( isset( $c['id'] ) ) $pos[ $c['id'] ] = $i;
		$added = 0; $updated = 0;
		foreach ( $in as $c ) {
			if ( empty( $c['id'] ) || empty( $c['name'] ) ) continue;
			if ( isset( $pos[ $c['id'] ] ) ) { $opt[ $pos[ $c['id'] ] ] = $c; $updated++; }
			else { $opt[] = $c; $pos[ $c['id'] ] = count( $opt ) - 1; $added++; }
		}
		update_option( self::OPT_CLASSES, $opt );
		return [ 'ok' => true, 'added' => $added, 'updated' => $updated, 'total' => count( $opt ) ];
	}

	/* ---------- Noindex por página ---------- */

	public static function set_noindex( $req ) {
		$id = (int) $req['id'];
		if ( ! get_post( $id ) ) return new WP_Error( 'not_found', 'Página no encontrada', [ 'status' => 404 ] );
		$b = $req->get_json_params();
		$on = ! is_array( $b ) || ! array_key_exists( 'noindex', $b ) || (bool) $b['noindex'];
		if ( $on ) update_post_meta( $id, self::META_NOINDEX, 1 ); else delete_post_meta( $id, self::META_NOINDEX );
		return [ 'ok' => true, 'id' => $id, 'noindex' => $on ];
	}

	public static function robots( $robots ) {
		$id = is_singular() ? get_queried_object_id() : 0;
		if ( ( $id && get_post_meta( $id, self::META_NOINDEX, true ) ) || self::preview_valid() ) {
			$robots['noindex'] = true; $robots['nofollow'] = true;
			unset( $robots['index'], $robots['follow'], $robots['max-image-preview'] );
		}
		return $robots;
	}

	/* ---------- Vista previa privada de borradores ---------- */

	/**
	 * POST /preview {hours?: 24} crea un token (se guarda solo su hash) válido por N horas (máx. 168).
	 * Con ?lucuma_preview=TOKEN se ve cualquier borrador (por ?page_id= o ?p=) y se pueden forzar
	 * plantillas de Bricks: &lb_header=ID &lb_footer=ID &lb_content=ID (o cualquier clave lb_<área>).
	 * La respuesta siempre lleva noindex y no se guarda en caché. DELETE /preview lo revoca.
	 */
	public static function create_preview( $req ) {
		$b = $req->get_json_params();
		$h = max( 1, min( 168, (int) ( is_array( $b ) && isset( $b['hours'] ) ? $b['hours'] : 24 ) ) );
		$token = wp_generate_password( 32, false, false );
		$exp = time() + $h * HOUR_IN_SECONDS;
		update_option( self::OPT_PREVIEW, [ 'hash' => hash( 'sha256', $token ), 'expires' => $exp ], false );
		return [ 'ok' => true, 'token' => $token, 'expires' => gmdate( 'c', $exp ), 'arg' => self::PREVIEW_ARG ];
	}

	private static function preview_valid() {
		static $valid = null;
		if ( $valid !== null ) return $valid;
		$valid = false;
		if ( empty( $_GET[ self::PREVIEW_ARG ] ) ) return $valid;
		$o = get_option( self::OPT_PREVIEW );
		if ( ! is_array( $o ) || empty( $o['hash'] ) || time() > (int) $o['expires'] ) return $valid;
		$t = sanitize_text_field( wp_unslash( $_GET[ self::PREVIEW_ARG ] ) );
		$valid = hash_equals( $o['hash'], hash( 'sha256', $t ) );
		return $valid;
	}

	/** Deja ver el borrador pedido en la consulta principal (como hace "Public Post Preview"). */
	public static function preview_posts( $posts, $query ) {
		if ( is_admin() || ! $query->is_main_query() || count( $posts ) !== 1 || ! self::preview_valid() ) return $posts;
		if ( in_array( $posts[0]->post_status, [ 'draft', 'pending', 'future', 'private' ], true ) ) $posts[0]->post_status = 'publish';
		return $posts;
	}

	/** Con token válido, ?lb_header=ID, ?lb_footer=ID, ?lb_content=ID… sustituyen las plantillas activas. */
	public static function preview_templates( $active, $post_id = 0, $content_type = '' ) {
		if ( ! is_array( $active ) || ! self::preview_valid() ) return $active;
		foreach ( $_GET as $k => $v ) {
			if ( strpos( $k, 'lb_' ) !== 0 ) continue;
			$area = sanitize_key( substr( $k, 3 ) );
			$tid  = (int) $v;
			if ( $area && $tid && get_post_type( $tid ) === 'bricks_template' ) $active[ $area ] = $tid;
		}
		return $active;
	}

	/**
	 * POST /preview/map {rules:[...]} guarda cómo se reescriben los enlaces internos durante la vista previa.
	 * Cada regla: {path:"/nosotros/"} (exacta) o {prefix:"/proyecto/"}; y opcionalmente to:"/?page_id=1228"
	 * (nueva ruta, puede llevar query) y add:{lb_header:1221,…} (parámetros extra). Con [] se borra.
	 */
	public static function set_preview_map( $req ) {
		$b = $req->get_json_params();
		$rules = [];
		foreach ( ( is_array( $b ) && isset( $b['rules'] ) && is_array( $b['rules'] ) ) ? $b['rules'] : [] as $r ) {
			if ( ! is_array( $r ) ) continue;
			$o = [];
			if ( ! empty( $r['path'] ) ) $o['path'] = '/' . trim( sanitize_text_field( $r['path'] ), '/' );
			elseif ( ! empty( $r['prefix'] ) ) $o['prefix'] = '/' . ltrim( sanitize_text_field( $r['prefix'] ), '/' );
			else continue;
			if ( ! empty( $r['to'] ) ) $o['to'] = sanitize_text_field( $r['to'] );
			if ( ! empty( $r['add'] ) && is_array( $r['add'] ) ) {
				foreach ( $r['add'] as $k => $v ) $o['add'][ sanitize_key( $k ) ] = sanitize_text_field( (string) $v );
			}
			$rules[] = $o;
		}
		update_option( self::OPT_PREVIEW_MAP, $rules, false );
		return [ 'ok' => true, 'rules' => $rules ];
	}

	/**
	 * Solo con token válido: reescribe los enlaces internos de la página para que la navegación siga
	 * dentro de la vista previa (aplica el mapa y añade el token). Sin token no imprime nada.
	 */
	public static function preview_links_script() {
		if ( ! self::preview_valid() ) return;
		$cfg = [
			'arg'   => self::PREVIEW_ARG,
			'token' => sanitize_text_field( wp_unslash( $_GET[ self::PREVIEW_ARG ] ) ),
			'host'  => wp_parse_url( home_url(), PHP_URL_HOST ),
			'rules' => array_values( (array) get_option( self::OPT_PREVIEW_MAP, [] ) ),
		];
		?>
<script id="lucuma-preview-links">(function(c){
var norm=function(p){p=p.replace(/\/+$/,'');return p||'/';};
function fix(a){
 if(a.dataset.lbDone)return; var h=a.getAttribute('href'); if(!h||h.charAt(0)==='#'||/^(mailto|tel|javascript|data):/i.test(h))return;
 var u; try{u=new URL(h,location.href);}catch(e){return;} if(u.hostname!==c.host||/\/wp-(admin|login|json)|\.(pdf|jpe?g|png|webp|zip)$/i.test(u.pathname))return;
 var p=norm(u.pathname);
 for(var i=0;i<c.rules.length;i++){var r=c.rules[i];
  if(r.path?p===norm(r.path):(r.prefix&&u.pathname.indexOf(r.prefix)===0&&u.pathname.length>r.prefix.length)){
   if(r.to){var t=new URL(r.to,location.origin);u.pathname=t.pathname;t.searchParams.forEach(function(v,k){u.searchParams.set(k,v);});}
   if(r.add)for(var k in r.add)u.searchParams.set(k,r.add[k]); break;}}
 u.searchParams.set(c.arg,c.token); a.setAttribute('href',u.toString()); a.dataset.lbDone='1';}
function all(){document.querySelectorAll('a[href]').forEach(fix);}
all(); new MutationObserver(all).observe(document.body,{childList:true,subtree:true});
})(<?php echo wp_json_encode( $cfg ); ?>);</script>
		<?php
	}

	public static function preview_headers() {
		if ( ! self::preview_valid() ) return;
		if ( ! defined( 'DONOTCACHEPAGE' ) ) define( 'DONOTCACHEPAGE', true );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow', true );
	}

	/** Clave donde vive el contenido Bricks de este post (la nueva si hay algo, si no la antigua). */
	private static function content_key( $id ) {
		$c = get_post_meta( $id, self::META_CONTENT, true );
		if ( is_array( $c ) && $c ) return self::META_CONTENT;
		$l = get_post_meta( $id, self::META_CONTENT_LEGACY, true );
		if ( is_array( $l ) && $l ) return self::META_CONTENT_LEGACY;
		return self::META_CONTENT;
	}

	/** 'content' (por defecto), 'header' o 'footer'. Devuelve WP_Error si es otra cosa. */
	private static function area( $req ) {
		$a = $req->get_param( 'area' );
		if ( $a === null ) { $b = $req->get_json_params(); $a = is_array( $b ) && isset( $b['area'] ) ? $b['area'] : 'content'; }
		if ( $a !== 'content' && ! isset( self::META_AREAS[ $a ] ) ) return new WP_Error( 'bad_area', 'area debe ser content, header o footer', [ 'status' => 400 ] );
		return $a;
	}

	private static function key_for( $id, $area ) {
		return $area === 'content' ? self::content_key( $id ) : self::META_AREAS[ $area ];
	}

	/* ---------- GET /templates ---------- */
	public static function list_templates() {
		$q = get_posts( [ 'post_type' => 'bricks_template', 'post_status' => 'any', 'numberposts' => 200 ] );
		return array_map( function ( $p ) {
			$n = [];
			foreach ( array_merge( [ 'content' => self::content_key( $p->ID ) ], self::META_AREAS ) as $a => $k ) {
				$c = get_post_meta( $p->ID, $k, true ); $n[ $a ] = is_array( $c ) ? count( $c ) : 0;
			}
			return [ 'id' => $p->ID, 'title' => $p->post_title, 'status' => $p->post_status,
				'type' => get_post_meta( $p->ID, '_bricks_template_type', true ), 'elements' => $n ];
		}, $q );
	}

	/* ---------- GET /pages/{id} ---------- */
	public static function get_page( $req ) {
		$id   = (int) $req['id'];
		$post = get_post( $id );
		if ( ! $post ) return new WP_Error( 'not_found', 'Página no encontrada', [ 'status' => 404 ] );
		$area = self::area( $req );
		if ( is_wp_error( $area ) ) return $area;
		$key     = self::key_for( $id, $area );
		$content = get_post_meta( $id, $key, true );
		$backups = get_post_meta( $id, self::META_BACKUPS, true );
		return [
			'id'       => $id,
			'title'    => $post->post_title,
			'slug'     => $post->post_name,
			'status'   => $post->post_status,
			'link'     => get_permalink( $id ),
			'mode'     => get_post_meta( $id, self::META_MODE, true ),
			'post_type' => $post->post_type,
			'area'     => $area,
			'elements' => is_array( $content ) ? count( $content ) : 0,
			'content'  => is_array( $content ) ? $content : [],
			'backups'  => is_array( $backups ) ? array_map( function ( $b ) { return [ 'key' => $b['key'], 'date' => $b['date'], 'elements' => count( $b['content'] ), 'nota' => $b['nota'], 'area' => $b['area'] ?? 'content' ]; }, $backups ) : [],
		];
	}

	/* ---------- POST /pages/{id}/content ---------- */
	public static function set_content( $req ) {
		$id   = (int) $req['id'];
		$post = get_post( $id );
		if ( ! $post ) return new WP_Error( 'not_found', 'Página no encontrada', [ 'status' => 404 ] );

		$body = $req->get_json_params();
		if ( ! is_array( $body ) ) return new WP_Error( 'bad_json', 'El body debe ser JSON', [ 'status' => 400 ] );

		// Acepta el JSON de "copiar elementos" de Bricks tal cual, o {content:[...]}.
		$elements = isset( $body['content'] ) && is_array( $body['content'] ) ? $body['content'] : null;
		if ( $elements === null ) return new WP_Error( 'no_content', 'Falta "content" (array de elementos)', [ 'status' => 400 ] );

		$mode    = isset( $body['mode'] ) && $body['mode'] === 'append' ? 'append' : 'replace';
		$regen   = ! isset( $body['regenerate_ids'] ) || (bool) $body['regenerate_ids'];
		$nota    = isset( $body['nota'] ) ? sanitize_text_field( $body['nota'] ) : '';
		$classes = isset( $body['globalClasses'] ) && is_array( $body['globalClasses'] ) ? $body['globalClasses'] : [];

		$check = self::validate( $elements );
		if ( is_wp_error( $check ) ) return $check;

		$area = self::area( $req );
		if ( is_wp_error( $area ) ) return $area;
		$key     = self::key_for( $id, $area );
		$current = get_post_meta( $id, $key, true );
		$current = is_array( $current ) ? $current : [];

		if ( $regen ) $elements = self::regenerate_ids( $elements, $current );
		$classes_added = self::merge_global_classes( $classes );

		$new = $mode === 'append' ? array_merge( $current, $elements ) : $elements;

		$backup_key = self::backup( $id, $current, $nota ?: 'antes de ' . $mode, $area );

		update_post_meta( $id, $key, wp_slash( $new ) );
		if ( $area === 'content' ) update_post_meta( $id, self::META_MODE, 'bricks' );
		wp_update_post( [ 'ID' => $id ] ); // toca modified y limpia cachés de objeto (los hooks de Bricks pueden vaciar el CSS: por eso se regenera DESPUÉS)
		$css = self::regenerate_css( $id, $new, $area );

		return [
			'ok'            => true,
			'id'            => $id,
			'link'          => get_permalink( $id ),
			'mode'          => $mode,
			'area'          => $area,
			'elements'      => count( $new ),
			'roots'         => count( array_filter( $new, function ( $e ) { return ( $e['parent'] ?? 0 ) === 0 || $e['parent'] === '0'; } ) ),
			'ids_regenerated' => $regen,
			'classes_added' => $classes_added,
			'backup'        => $backup_key,
			'css'           => $css,
		];
	}

	/* ---------- POST /pages/{id}/restore ---------- */
	public static function restore( $req ) {
		$id      = (int) $req['id'];
		$body    = $req->get_json_params();
		$backups = get_post_meta( $id, self::META_BACKUPS, true );
		if ( ! is_array( $backups ) || ! $backups ) return new WP_Error( 'no_backups', 'Sin respaldos', [ 'status' => 404 ] );
		$key  = $body['backup'] ?? end( $backups )['key'];
		$found = null;
		foreach ( $backups as $b ) if ( $b['key'] === $key ) $found = $b;
		if ( ! $found ) return new WP_Error( 'bad_key', 'Respaldo no encontrado', [ 'status' => 404 ] );
		$area    = $found['area'] ?? 'content';
		$ckey    = self::key_for( $id, $area );
		$current = get_post_meta( $id, $ckey, true );
		self::backup( $id, is_array( $current ) ? $current : [], 'antes de restaurar ' . $key, $area );
		update_post_meta( $id, $ckey, wp_slash( $found['content'] ) );
		wp_update_post( [ 'ID' => $id ] );
		self::regenerate_css( $id, $found['content'], $area );
		return [ 'ok' => true, 'restored' => $key, 'area' => $area, 'elements' => count( $found['content'] ) ];
	}

	/* ---------- POST /pages ---------- */
	public static function create_page( $req ) {
		$body = $req->get_json_params();
		$title = sanitize_text_field( $body['title'] ?? '' );
		if ( ! $title ) return new WP_Error( 'no_title', 'Falta "title"', [ 'status' => 400 ] );
		$id = wp_insert_post( [
			'post_type'   => 'page',
			'post_title'  => $title,
			'post_name'   => sanitize_title( $body['slug'] ?? $title ),
			'post_status' => in_array( $body['status'] ?? 'draft', [ 'draft', 'publish', 'private' ], true ) ? $body['status'] : 'draft',
			'post_parent' => (int) ( $body['parent'] ?? 0 ),
		], true );
		if ( is_wp_error( $id ) ) return $id;
		update_post_meta( $id, self::META_MODE, 'bricks' );
		if ( ! empty( $body['content'] ) ) {
			$req2 = new WP_REST_Request( 'POST', '/' . self::NS . "/pages/$id/content" );
			$req2->set_param( 'id', $id );
			$req2->set_body( wp_json_encode( $body ) );
			$req2->set_header( 'Content-Type', 'application/json' );
			$r = self::set_content( $req2 );
			if ( is_wp_error( $r ) ) return $r;
			$r['created'] = true;
			return $r;
		}
		return [ 'ok' => true, 'id' => $id, 'created' => true, 'link' => get_permalink( $id ) ];
	}

	/* ---------- helpers ---------- */

	private static function validate( $elements ) {
		$ids = [];
		foreach ( $elements as $i => $e ) {
			if ( ! is_array( $e ) || empty( $e['id'] ) || empty( $e['name'] ) )
				return new WP_Error( 'bad_element', "Elemento #$i sin id o name", [ 'status' => 400 ] );
			if ( isset( $ids[ $e['id'] ] ) ) return new WP_Error( 'dup_id', "ID duplicado: {$e['id']}", [ 'status' => 400 ] );
			$ids[ $e['id'] ] = true;
		}
		foreach ( $elements as $e ) {
			$p = $e['parent'] ?? 0;
			if ( $p !== 0 && $p !== '0' && ! isset( $ids[ $p ] ) )
				return new WP_Error( 'orphan', "Elemento {$e['id']} apunta a un padre inexistente ($p)", [ 'status' => 400 ] );
			foreach ( $e['children'] ?? [] as $c )
				if ( ! isset( $ids[ $c ] ) ) return new WP_Error( 'bad_child', "Elemento {$e['id']} lista un hijo inexistente ($c)", [ 'status' => 400 ] );
		}
		return true;
	}

	/** IDs nuevos de 6 caracteres, como los genera Bricks, sin chocar con los existentes. */
	private static function regenerate_ids( $elements, $existing ) {
		$taken = [];
		foreach ( $existing as $e ) $taken[ $e['id'] ] = true;
		$map = [];
		foreach ( $elements as $e ) {
			do { $new = substr( str_shuffle( 'abcdefghijklmnopqrstuvwxyz0123456789' ), 0, 6 ); } while ( isset( $taken[ $new ] ) );
			$taken[ $new ] = true;
			$map[ $e['id'] ] = $new;
		}
		foreach ( $elements as &$e ) {
			$e['id'] = $map[ $e['id'] ];
			if ( isset( $e['parent'] ) && $e['parent'] !== 0 && $e['parent'] !== '0' ) $e['parent'] = $map[ $e['parent'] ] ?? $e['parent'];
			if ( ! empty( $e['children'] ) ) $e['children'] = array_map( function ( $c ) use ( $map ) { return $map[ $c ] ?? $c; }, $e['children'] );
		}
		return $elements;
	}

	/** Añade a bricks_global_classes las clases que no existan (por id). */
	private static function merge_global_classes( $classes ) {
		if ( ! $classes ) return 0;
		$opt = get_option( self::OPT_CLASSES, [] );
		if ( ! is_array( $opt ) ) $opt = [];
		$have = [];
		foreach ( $opt as $c ) if ( isset( $c['id'] ) ) $have[ $c['id'] ] = true;
		$added = 0;
		foreach ( $classes as $c ) {
			if ( empty( $c['id'] ) || isset( $have[ $c['id'] ] ) ) continue;
			$opt[] = $c; $added++;
		}
		if ( $added ) update_option( self::OPT_CLASSES, $opt );
		return $added;
	}

	private static function backup( $id, $content, $nota, $area = 'content' ) {
		$backups = get_post_meta( $id, self::META_BACKUPS, true );
		if ( ! is_array( $backups ) ) $backups = [];
		$key = gmdate( 'Ymd-His' );
		$backups[] = [ 'key' => $key, 'date' => current_time( 'mysql' ), 'nota' => $nota, 'area' => $area, 'content' => $content ];
		$backups = array_slice( $backups, - self::MAX_BACKUPS );
		update_post_meta( $id, self::META_BACKUPS, wp_slash( $backups ) );
		return $key;
	}

	/**
	 * Si Bricks sirve el CSS como archivos externos, regenera el de esta página.
	 * En contexto REST Bricks no tiene cargados sus elementos y puede generar un CSS
	 * vacío (lo que borra el archivo y deja la página sin estilos). Por eso: se cargan
	 * los elementos antes, se verifica el resultado y, si queda vacío, se restaura el
	 * archivo anterior. Devuelve un pequeño informe.
	 */
	private static function regenerate_css( $id, $elements, $area = 'content' ) {
		$info = [ 'mode' => 'inline', 'status' => 'skipped' ];
		if ( ! class_exists( '\Bricks\Assets_Files' ) || ! method_exists( '\Bricks\Assets_Files', 'generate_post_css_file' ) ) return $info;

		$dir  = trailingslashit( wp_upload_dir()['basedir'] ) . 'bricks/css/';
		$file = $dir . 'post-' . $id . '.min.css';
		$prev = file_exists( $file ) ? (string) file_get_contents( $file ) : null;
		$info = [ 'mode' => 'file', 'file' => basename( $file ), 'before' => $prev === null ? null : strlen( $prev ) ];

		// Elementos que llevan estilos propios (ajustes "_..."): su CSS debe aparecer en el archivo.
		$styled = 0;
		foreach ( $elements as $e ) {
			$st = isset( $e['settings'] ) && is_array( $e['settings'] ) ? $e['settings'] : [];
			foreach ( $st as $k => $v ) if ( is_string( $k ) && $k !== '' && $k[0] === '_' ) { $styled++; break; }
		}
		$info['styled_elements'] = $styled;

		// Cargar elementos de Bricks (fuera del builder/frontend no están registrados).
		try {
			if ( class_exists( '\Bricks\Elements' ) ) {
				if ( method_exists( '\Bricks\Elements', 'init_elements' ) ) \Bricks\Elements::init_elements();
				elseif ( method_exists( '\Bricks\Elements', 'register_elements' ) ) \Bricks\Elements::register_elements();
			}
		} catch ( \Throwable $t ) { $info['init_error'] = $t->getMessage(); }

		try { \Bricks\Assets_Files::generate_post_css_file( $id, $area, $elements ); }
		catch ( \Throwable $t ) { $info['gen_error'] = $t->getMessage(); }

		clearstatcache();
		$new = file_exists( $file ) ? (string) file_get_contents( $file ) : null;
		$info['after'] = $new === null ? null : strlen( $new );
		$rules = $new === null ? 0 : preg_match_all( '/\.brxe-[a-z0-9]{6}\b/', $new );
		$info['rules'] = $rules;

		$empty = $styled > 0 && $rules === 0;
		if ( $empty && $prev !== null && $prev !== '' ) {
			if ( ! is_dir( $dir ) ) wp_mkdir_p( $dir );
			file_put_contents( $file, $prev );
			$info['status'] = 'empty_restored_previous';
		} elseif ( $empty ) {
			$info['status'] = 'empty_no_previous';
		} else {
			$info['status'] = 'ok';
		}
		if ( function_exists( 'wp_cache_flush' ) ) wp_cache_flush();
		return $info;
	}

	/* ===================== 1.4.0 · Diagnóstico de correo ===================== */

	/** Quita contraseñas, tokens y claves de un arreglo de opciones. */
	private static function scrub( $v ) {
		if ( ! is_array( $v ) ) return $v;
		$out = [];
		foreach ( $v as $k => $x ) {
			if ( preg_match( '/pass|token|secret|key|auth_code|refresh/i', (string) $k ) ) {
				$out[ $k ] = ( $x === '' || $x === null ) ? '' : '(oculto, ' . strlen( is_scalar( $x ) ? (string) $x : wp_json_encode( $x ) ) . ' caracteres)';
			} else {
				$out[ $k ] = is_array( $x ) ? self::scrub( $x ) : $x;
			}
		}
		return $out;
	}

	/** Qué función wp_mail está activa y la configuración de Post SMTP (sin contraseñas). */
	/**
	 * Solo lectura (v1.4.2): ajustes globales de Bricks tal como están guardados y las líneas de los
	 * archivos de administración de Bricks que nombran opciones (para conocer sus claves reales
	 * antes de activarlas por API). Parámetro ?q=texto1,texto2 (por defecto submission,smooth).
	 */
	/** Opciones de estilo global de Bricks (variables, categorías de variables, paleta, theme styles). */
	const STYLE_OPTIONS = [
		'variables'  => 'bricks_global_variables',
		'categories' => 'bricks_global_variables_categories',
		'palette'    => 'bricks_color_palette',
		'themes'     => 'bricks_theme_styles',
	];

	private static function bid() {
		return strtolower( substr( str_replace( [ '-', '_' ], '', wp_generate_password( 12, false ) ), 0, 6 ) );
	}

	/** GET /style (v1.6.0): las opciones tal como las guarda Bricks, para leer su formato antes de escribir. */
	public static function style_get() {
		$out = [];
		foreach ( self::STYLE_OPTIONS as $k => $opt ) $out[ $k ] = get_option( $opt, null );
		$out['backup'] = (bool) get_option( 'lucuma_bricks_style_backup' );
		return $out;
	}

	/**
	 * POST /style (v1.6.0). Copia previa en lucuma_bricks_style_backup.
	 *   variables: [{name, value, category?}]   upsert por nombre (sin "--"); category = nombre (se crea si falta)
	 *   palette:   {name, colors: [{name, hex}]} upsert de la paleta por nombre (reemplaza sus colores)
	 *   theme:     {id?, label, settings}        crea o fusiona (array_replace_recursive) un theme style
	 *   restore:   true                          vuelve a la copia previa
	 */
	public static function style_set( WP_REST_Request $req ) {
		$b = (array) $req->get_json_params();
		if ( ! empty( $b['restore'] ) ) {
			$bk = get_option( 'lucuma_bricks_style_backup' );
			if ( ! is_array( $bk ) ) return new WP_Error( 'no_backup', 'No hay copia previa', [ 'status' => 404 ] );
			foreach ( self::STYLE_OPTIONS as $k => $opt ) {
				if ( $bk[ $k ] === null ) delete_option( $opt ); else update_option( $opt, $bk[ $k ] );
			}
			return [ 'restored' => true ] + self::style_get();
		}
		$prev = [];
		foreach ( self::STYLE_OPTIONS as $k => $opt ) $prev[ $k ] = get_option( $opt, null );
		update_option( 'lucuma_bricks_style_backup', $prev, false );
		$done = [];

		if ( ! empty( $b['variables'] ) && is_array( $b['variables'] ) ) {
			$vars = is_array( $prev['variables'] ) ? $prev['variables'] : [];
			$cats = is_array( $prev['categories'] ) ? $prev['categories'] : [];
			foreach ( $b['variables'] as $v ) {
				$name = ltrim( sanitize_text_field( (string) ( $v['name'] ?? '' ) ), '-' );
				if ( $name === '' || ! preg_match( '/^[a-zA-Z0-9_-]+$/', $name ) ) continue;
				$value = trim( wp_strip_all_tags( (string) ( $v['value'] ?? '' ) ) );
				$cat_id = '';
				if ( ! empty( $v['category'] ) ) {
					foreach ( $cats as $c ) if ( ( $c['name'] ?? '' ) === $v['category'] ) $cat_id = $c['id'];
					if ( ! $cat_id ) { $cat_id = self::bid(); $cats[] = [ 'id' => $cat_id, 'name' => sanitize_text_field( $v['category'] ) ]; }
				}
				$found = false;
				foreach ( $vars as &$x ) {
					if ( ( $x['name'] ?? '' ) === $name ) { $x['value'] = $value; if ( $cat_id ) $x['category'] = $cat_id; $found = true; }
				}
				unset( $x );
				if ( ! $found ) $vars[] = array_filter( [ 'id' => self::bid(), 'name' => $name, 'value' => $value, 'category' => $cat_id ] );
				$done[] = "--$name";
			}
			update_option( 'bricks_global_variables', $vars );
			update_option( 'bricks_global_variables_categories', $cats );
		}

		if ( ! empty( $b['palette']['name'] ) && is_array( $b['palette']['colors'] ?? null ) ) {
			$pals = is_array( $prev['palette'] ) ? $prev['palette'] : [];
			$colors = [];
			foreach ( $b['palette']['colors'] as $c ) {
				$hex = sanitize_hex_color( (string) ( $c['hex'] ?? '' ) );
				if ( $hex ) $colors[] = [ 'id' => self::bid(), 'hex' => $hex, 'name' => sanitize_text_field( (string) ( $c['name'] ?? '' ) ) ];
			}
			$idx = null;
			foreach ( $pals as $i => $p ) if ( ( $p['name'] ?? '' ) === $b['palette']['name'] ) $idx = $i;
			if ( $idx === null ) $pals[] = [ 'id' => self::bid(), 'name' => sanitize_text_field( $b['palette']['name'] ), 'colors' => $colors ];
			else $pals[ $idx ]['colors'] = $colors;
			update_option( 'bricks_color_palette', array_values( $pals ) );
			$done[] = 'palette ' . $b['palette']['name'];
		}

		if ( ! empty( $b['theme']['settings'] ) && is_array( $b['theme']['settings'] ) ) {
			$themes = is_array( $prev['themes'] ) ? $prev['themes'] : [];
			$id = sanitize_key( (string) ( $b['theme']['id'] ?? '' ) ) ?: self::bid();
			$cur = $themes[ $id ] ?? [ 'label' => '', 'settings' => [] ];
			if ( ! empty( $b['theme']['label'] ) ) $cur['label'] = sanitize_text_field( $b['theme']['label'] );
			$cur['settings'] = array_replace_recursive( (array) ( $cur['settings'] ?? [] ), $b['theme']['settings'] );
			$themes[ $id ] = $cur;
			update_option( 'bricks_theme_styles', $themes );
			$done[] = "theme $id";
		}

		// Bricks regenera sus archivos de estilo global al guardar desde el editor; aquí se limpia la caché.
		if ( function_exists( 'wp_cache_flush' ) ) wp_cache_flush();
		return [ 'hecho' => $done ] + self::style_get();
	}

	/** Ajustes de Bricks que el setup inicial puede tocar (claves reales de Bricks 2.3, ver bricks-diag). */
	const SETUP_BRICKS = [ 'smoothScroll', 'saveFormSubmissions' ];

	private static function tabla_formularios() {
		global $wpdb;
		$tabla = $wpdb->prefix . 'bricks_form_submissions';
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tabla ) ) === $tabla;
	}

	/** Estado del setup inicial de Lucuma: enlaces permanentes y ajustes de Bricks. */
	public static function setup_estado() {
		$ajustes = (array) get_option( 'bricks_global_settings', [] );
		$bricks  = [];
		foreach ( self::SETUP_BRICKS as $k ) $bricks[ $k ] = isset( $ajustes[ $k ] );
		return [
			'permalinks'      => get_option( 'permalink_structure' ),
			'bricks'          => $bricks,
			'tablaFormularios' => self::tabla_formularios(),
		];
	}

	/**
	 * Setup inicial de Lucuma (v1.5.0): { "permalinks": true, "bricks": { "smoothScroll": true,
	 * "saveFormSubmissions": true } }. Solo las claves de SETUP_BRICKS; copia de los ajustes
	 * anteriores en la opción lucuma_bricks_setup_backup. Si se activa guardar formularios, crea la
	 * tabla con la clase de Bricks (como hace su pantalla de ajustes).
	 */
	public static function setup_aplicar( WP_REST_Request $req ) {
		$b = (array) $req->get_json_params();
		$hecho = [];
		if ( ! empty( $b['permalinks'] ) ) {
			update_option( 'permalink_structure', '/%postname%/' );
			flush_rewrite_rules( true );
			$hecho[] = 'permalinks';
		}
		if ( ! empty( $b['bricks'] ) && is_array( $b['bricks'] ) ) {
			$ajustes = (array) get_option( 'bricks_global_settings', [] );
			update_option( 'lucuma_bricks_setup_backup', [ 'fecha' => current_time( 'mysql' ), 'ajustes' => $ajustes ], false );
			foreach ( $b['bricks'] as $k => $v ) {
				if ( ! in_array( $k, self::SETUP_BRICKS, true ) ) {
					return new WP_Error( 'clave_no_permitida', "Ajuste no permitido: $k", [ 'status' => 400 ] );
				}
				if ( $v ) $ajustes[ $k ] = 'on'; else unset( $ajustes[ $k ] );
				$hecho[] = "bricks.$k=" . ( $v ? 'on' : 'off' );
			}
			update_option( 'bricks_global_settings', $ajustes );
			if ( class_exists( '\Bricks\Database' ) ) \Bricks\Database::$global_settings = $ajustes;
			if ( ! empty( $b['bricks']['saveFormSubmissions'] ) && ! self::tabla_formularios() ) {
				$clase = '\Bricks\Integrations\Form\Submission_Database';
				foreach ( [ 'maybe_create_table', 'create_table' ] as $m ) {
					if ( class_exists( $clase ) && method_exists( $clase, $m ) && ( new ReflectionMethod( $clase, $m ) )->isStatic() ) {
						call_user_func( [ $clase, $m ] );
						$hecho[] = "tabla via $m";
						break;
					}
				}
			}
		}
		return [ 'hecho' => $hecho ] + self::setup_estado();
	}

	public static function bricks_diag( WP_REST_Request $req ) {
		$ajustes = get_option( 'bricks_global_settings', [] );
		$resumen = [];
		foreach ( (array) $ajustes as $k => $v ) {
			$resumen[ $k ] = is_scalar( $v ) ? mb_substr( (string) $v, 0, 80 ) : '(' . gettype( $v ) . ')';
		}
		$q = array_filter( array_map( 'trim', explode( ',', (string) ( $req->get_param( 'q' ) ?: 'submission,smooth' ) ) ) );
		$tema = get_theme_root() . '/bricks';
		$lineas = [];
		if ( is_dir( $tema ) && $q ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $tema . '/includes', FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( count( $lineas ) >= 80 ) break;
				if ( substr( $f->getFilename(), -4 ) !== '.php' ) continue;
				foreach ( file( $f->getPathname() ) as $n => $l ) {
					foreach ( $q as $palabra ) {
						if ( stripos( $l, $palabra ) !== false && preg_match( "/['\"][a-zA-Z_]*" . preg_quote( $palabra, '/' ) . "[a-zA-Z_]*['\"]/i", $l ) ) {
							$lineas[] = str_replace( $tema, '', $f->getPathname() ) . ':' . ( $n + 1 ) . '  ' . mb_substr( trim( $l ), 0, 220 );
							break;
						}
					}
					if ( count( $lineas ) >= 80 ) break;
				}
			}
		}
		return [ 'bricks' => defined( 'BRICKS_VERSION' ) ? BRICKS_VERSION : null, 'ajustes' => $resumen, 'lineas' => $lineas ];
	}

	public static function mail_config() {
		$where = null;
		if ( function_exists( 'wp_mail' ) ) {
			$r = new ReflectionFunction( 'wp_mail' );
			$where = str_replace( ABSPATH, '', $r->getFileName() ) . ':' . $r->getStartLine();
		}
		return [
			'wp_mail_defined_in' => $where,
			'admin_email'        => get_option( 'admin_email' ),
			'postman_options'    => self::scrub( get_option( 'postman_options', null ) ),
			'bricks_version'     => defined( 'BRICKS_VERSION' ) ? BRICKS_VERSION : null,
		];
	}

	/** Últimas filas del registro de Post SMTP (tabla de 3.x/4.x o entradas antiguas). */
	private static function postsmtp_rows( $limit = 5 ) {
		global $wpdb;
		$limit = max( 1, min( 50, (int) $limit ) );
		foreach ( [ $wpdb->prefix . 'post_smtp_logs', $wpdb->prefix . 'postman_logs' ] as $t ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t ) {
				$rows = $wpdb->get_results( "SELECT * FROM `$t` ORDER BY id DESC LIMIT $limit", ARRAY_A );
				foreach ( $rows as &$r ) {
					unset( $r['original_message'] );
					// La conversación SMTP incluye usuario y contraseña en base64 tras AUTH: se ocultan.
					if ( ! empty( $r['session_transcript'] ) ) {
						$r['session_transcript'] = preg_replace(
							[ '/(334 VXNlcm5hbWU6\s*\R)\S+/', '/(334 UGFzc3dvcmQ6\s*\R)\S+/', '/(AUTH PLAIN )\S+/' ],
							'$1(oculto)', $r['session_transcript'] );
					}
				}
				return [ 'table' => $t, 'rows' => $rows ];
			}
		}
		$posts = get_posts( [ 'post_type' => 'postman_sent_mail', 'numberposts' => $limit, 'post_status' => 'any' ] );
		$rows = [];
		foreach ( $posts as $p ) {
			$m = get_post_meta( $p->ID );
			$rows[] = [ 'id' => $p->ID, 'date' => $p->post_date, 'subject' => $p->post_title,
				'meta' => array_map( function ( $x ) { return is_array( $x ) ? $x[0] : $x; }, $m ) ];
		}
		return [ 'table' => 'postman_sent_mail', 'rows' => $rows ];
	}

	public static function mail_log( $req ) {
		return self::postsmtp_rows( $req->get_param( 'limit' ) ?: 5 );
	}

	/**
	 * Envía un correo de prueba por wp_mail (el mismo camino que los formularios) y devuelve
	 * el resultado, el error de wp_mail_failed y la conversación SMTP si PHPMailer la expone.
	 * Body: {to, subject?, from?, reply_to?}
	 */
	public static function mail_test( $req ) {
		$to = sanitize_email( (string) $req->get_param( 'to' ) );
		if ( ! $to ) return new WP_Error( 'bad_to', 'Falta un destinatario válido (to).', [ 'status' => 400 ] );
		$subject = (string) ( $req->get_param( 'subject' ) ?: 'Prueba Lucuma Bricks Bridge ' . current_time( 'Y-m-d H:i:s' ) );
		$headers = [];
		if ( $f = sanitize_email( (string) $req->get_param( 'from' ) ) ) $headers[] = 'From: Proba <' . $f . '>';
		if ( $r = sanitize_email( (string) $req->get_param( 'reply_to' ) ) ) $headers[] = 'Reply-To: ' . $r;

		$debug = [];
		$error = null;
		$init = function ( $phpmailer ) use ( &$debug ) {
			$phpmailer->SMTPDebug   = 3;
			$phpmailer->Debugoutput = function ( $str ) use ( &$debug ) { $debug[] = rtrim( $str ); };
		};
		$fail = function ( $e ) use ( &$error ) { $error = [ 'message' => $e->get_error_message(), 'data' => $e->get_error_data() ]; };
		add_action( 'phpmailer_init', $init, 9999 );
		add_action( 'wp_mail_failed', $fail );
		$ok = wp_mail( $to, $subject, "Correo de prueba enviado por Lucuma Bricks Bridge (diagnóstico).\nSitio: " . home_url() . "\nHora: " . current_time( 'mysql' ), $headers );
		remove_action( 'phpmailer_init', $init, 9999 );
		remove_action( 'wp_mail_failed', $fail );

		// Sin la contraseña en la conversación (AUTH en base64).
		$debug = array_map( function ( $l ) {
			return preg_replace( '/^(CLIENT -> SERVER: )(?!EHLO|STARTTLS|MAIL|RCPT|DATA|QUIT|AUTH LOGIN\s*$)([A-Za-z0-9+\/=]{8,})\s*$/', '$1(oculto)', preg_replace( '/(AUTH PLAIN )\S+/', '$1(oculto)', $l ) );
		}, $debug );
		return [ 'sent' => (bool) $ok, 'to' => $to, 'subject' => $subject, 'wp_mail_failed' => $error,
			'smtp_debug' => $debug, 'postsmtp_last' => self::postsmtp_rows( 1 ) ];
	}

	/** Busca en el código de Bricks qué ajustes lee la acción Email (incluida la de confirmación). */
	public static function form_email_source() {
		$base = get_template_directory();
		if ( ! defined( 'BRICKS_VERSION' ) ) return new WP_Error( 'no_bricks', 'Bricks no está activo.', [ 'status' => 400 ] );
		$files = [];
		foreach ( [ 'includes/integrations/form/actions/email.php', 'includes/integrations/form/init.php',
		            'includes/integrations/form/base.php' ] as $rel ) {
			$f = $base . '/' . $rel;
			if ( ! is_readable( $f ) ) continue;
			$lines = file( $f );
			$keys = [];
			$hits = [];
			foreach ( $lines as $i => $l ) {
				if ( preg_match_all( '/\$(?:form_)?settings\[\s*[\'"]([A-Za-z0-9_]+)[\'"]\s*\]/', $l, $m ) ) {
					foreach ( $m[1] as $k ) $keys[ $k ] = true;
				}
				if ( stripos( $l, 'confirmation' ) !== false || stripos( $l, 'wp_mail' ) !== false ) {
					$hits[] = ( $i + 1 ) . ': ' . trim( $l );
				}
			}
			$files[ $rel ] = [ 'settings_keys' => array_keys( $keys ), 'lines' => array_slice( $hits, 0, 150 ) ];
		}
		return [ 'bricks' => BRICKS_VERSION, 'files' => $files ];
	}

	/* ---------- WP Rocket: ajustes por API (1.7.0) ---------- */

	const ROCKET_OPT    = 'wp_rocket_settings';
	const ROCKET_BACKUP = 'lucuma_bridge_rocket_backup';
	/** Claves que se pueden leer y cambiar. Fuera: licencia, claves de API, Cloudflare, Sucuri, CDN propio. */
	const ROCKET_KEYS = [
		'cache_mobile', 'do_caching_mobile_files', 'cache_logged_user', 'cache_ssl', 'cache_webp', 'emoji',
		'cache_reject_uri', 'cache_reject_cookies', 'cache_reject_ua', 'cache_query_strings', 'cache_purge_pages',
		'purge_cron_interval', 'purge_cron_unit',
		'minify_css', 'minify_js', 'minify_concatenate_js', 'minify_google_fonts', 'exclude_css', 'exclude_js', 'exclude_inline_js',
		'defer_all_js', 'exclude_defer_js', 'async_css', 'remove_unused_css', 'remove_unused_css_safelist',
		'delay_js', 'delay_js_exclusions', 'delay_js_execution_safe_mode',
		'lazyload', 'lazyload_iframes', 'lazyload_youtube', 'exclude_lazyload', 'image_dimensions',
		'manual_preload', 'preload_links', 'preload_excluded_uri', 'preload_fonts', 'dns_prefetch', 'host_fonts_locally', 'auto_preload_fonts',
		'cdn', 'control_heartbeat', 'heartbeat_site_behavior', 'heartbeat_admin_behavior', 'heartbeat_editor_behavior',
		'database_revisions', 'database_auto_drafts', 'database_trashed_posts', 'database_spam_comments', 'database_trashed_comments',
		'database_all_transients', 'database_optimize_tables', 'schedule_automatic_cleanup', 'automatic_cleanup_frequency',
	];

	private static function rocket_active() { return defined( 'WP_ROCKET_VERSION' ); }

	/** GET /rocket: valores actuales de las claves permitidas y fecha de la copia. */
	public static function rocket_get() {
		if ( ! self::rocket_active() ) return new WP_Error( 'no_rocket', 'WP Rocket no está activo', [ 'status' => 404 ] );
		$o = (array) get_option( self::ROCKET_OPT, [] );
		$out = [];
		foreach ( self::ROCKET_KEYS as $k ) if ( array_key_exists( $k, $o ) ) $out[ $k ] = $o[ $k ];
		$bk = get_option( self::ROCKET_BACKUP );
		return [ 'version' => WP_ROCKET_VERSION, 'settings' => $out, 'backup' => is_array( $bk ) ? $bk['date'] : null, 'config' => self::rocket_config_info() ];
	}

	/**
	 * POST /rocket {"settings": {clave: valor}, "purge": true}. Solo claves de ROCKET_KEYS que ya existan;
	 * el tipo sigue al valor actual (lista → lista de textos, número → entero, texto → texto). Una clave
	 * inválida rechaza todo. Guarda la opción completa anterior en ROCKET_BACKUP (una copia, la última).
	 */
	public static function rocket_set( WP_REST_Request $req ) {
		if ( ! self::rocket_active() ) return new WP_Error( 'no_rocket', 'WP Rocket no está activo', [ 'status' => 404 ] );
		$b = (array) $req->get_json_params();
		$in = isset( $b['settings'] ) && is_array( $b['settings'] ) ? $b['settings'] : [];
		if ( ! $in ) return new WP_Error( 'empty', 'Falta "settings"', [ 'status' => 400 ] );
		$o = (array) get_option( self::ROCKET_OPT, [] );
		$bad = [];
		$new = $o;
		foreach ( $in as $k => $v ) {
			if ( ! in_array( $k, self::ROCKET_KEYS, true ) || ! array_key_exists( $k, $o ) ) { $bad[] = $k; continue; }
			if ( is_array( $o[ $k ] ) ) {
				if ( ! is_array( $v ) ) { $bad[] = $k; continue; }
				$new[ $k ] = array_values( array_filter( array_map( function ( $x ) { return trim( sanitize_text_field( (string) $x ) ); }, $v ), 'strlen' ) );
			} elseif ( is_int( $o[ $k ] ) || is_bool( $o[ $k ] ) || is_numeric( $o[ $k ] ) ) {
				if ( ! is_numeric( $v ) && ! is_bool( $v ) ) { $bad[] = $k; continue; }
				$new[ $k ] = (int) $v;
			} else {
				if ( ! is_scalar( $v ) ) { $bad[] = $k; continue; }
				$new[ $k ] = sanitize_text_field( (string) $v );
			}
		}
		if ( $bad ) return new WP_Error( 'bad_keys', 'Claves no permitidas o con tipo inválido: ' . implode( ', ', $bad ), [ 'status' => 400 ] );
		update_option( self::ROCKET_BACKUP, [ 'date' => current_time( 'mysql' ), 'settings' => $o ], false );
		update_option( self::ROCKET_OPT, $new );
		$regen = self::rocket_regen();
		$changed = [];
		foreach ( $in as $k => $v ) if ( $o[ $k ] !== $new[ $k ] ) $changed[] = $k;
		$res = [ 'changed' => $changed, 'regen' => $regen ];
		if ( ! empty( $b['purge'] ) ) $res['purged'] = self::rocket_do_purge();
		return $res + self::rocket_get();
	}

	/** POST /rocket/restore: vuelve a la opción completa guardada antes del último POST /rocket. */
	public static function rocket_restore() {
		if ( ! self::rocket_active() ) return new WP_Error( 'no_rocket', 'WP Rocket no está activo', [ 'status' => 404 ] );
		$bk = get_option( self::ROCKET_BACKUP );
		if ( ! is_array( $bk ) || empty( $bk['settings'] ) ) return new WP_Error( 'no_backup', 'No hay copia previa', [ 'status' => 404 ] );
		update_option( self::ROCKET_OPT, $bk['settings'] );
		self::rocket_regen();
		return [ 'restored' => $bk['date'], 'purged' => self::rocket_do_purge() ] + self::rocket_get();
	}

	/** POST /rocket/purge: vacía la caché de páginas y los archivos minificados (WP Rocket vuelve a precargar). */
	public static function rocket_purge() {
		if ( ! self::rocket_active() ) return new WP_Error( 'no_rocket', 'WP Rocket no está activo', [ 'status' => 404 ] );
		return [ 'purged' => self::rocket_do_purge() ];
	}

	/**
	 * WP Rocket solo regenera su archivo de configuración (exclusiones de URI, cookies, query strings)
	 * con el hook de guardado que carga en wp-admin; por REST no corre. Se llama a mano.
	 */
	private static function rocket_regen() {
		$done = [];
		if ( ! function_exists( 'rocket_generate_config_file' ) && defined( 'WP_ROCKET_FUNCTIONS_PATH' ) && is_readable( WP_ROCKET_FUNCTIONS_PATH . 'files.php' ) ) {
			require_once WP_ROCKET_FUNCTIONS_PATH . 'files.php';
		}
		if ( function_exists( 'rocket_generate_config_file' ) ) { rocket_generate_config_file(); $done[] = 'config'; }
		if ( function_exists( 'flush_rocket_htaccess' ) ) { flush_rocket_htaccess(); $done[] = 'htaccess'; }
		return $done;
	}

	/** Lo que el archivo de configuración de WP Rocket tiene de verdad (lo que lee la caché al servir). */
	private static function rocket_config_info() {
		if ( ! defined( 'WP_ROCKET_CONFIG_PATH' ) ) return null;
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$f = WP_ROCKET_CONFIG_PATH . $host . '.php';
		if ( ! is_readable( $f ) ) return [ 'file' => basename( $f ), 'exists' => false ];
		$src = (string) file_get_contents( $f );
		preg_match( '/\$rocket_cache_reject_uri\s*=\s*([^;]*);/', $src, $m );
		return [ 'file' => basename( $f ), 'exists' => true, 'mtime' => gmdate( 'c', filemtime( $f ) ), 'reject_uri' => $m[1] ?? null,
			'fn_generate' => function_exists( 'rocket_generate_config_file' ) ];
	}

	private static function rocket_do_purge() {
		$done = [];
		if ( function_exists( 'rocket_clean_domain' ) ) { rocket_clean_domain(); $done[] = 'pages'; }
		if ( function_exists( 'rocket_clean_minify' ) ) { rocket_clean_minify(); $done[] = 'minify'; }
		return $done;
	}

}
Lucuma_Bricks_Bridge::init();
