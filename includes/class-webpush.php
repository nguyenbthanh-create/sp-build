<?php
/**
 * Notifications sur le téléphone (Web Push) — moteur d'envoi, 21/12/2026.
 *
 * La réception existait déjà (appli /app/, service worker, table sp_cal_push_subs, routes
 * spcal/v1/push/*) mais cette classe, appelée par trait-admin-pwa.php, n'avait jamais été
 * écrite : aucun téléphone ne pouvait s'abonner et rien ne partait.
 *
 * Sans bibliothèque externe, avec OpenSSL :
 *  - clés VAPID P-256 créées une fois (option sp_cal_vapid_keys, sans autoload) ;
 *  - jeton VAPID ES256 (RFC 8292) dans l'en-tête Authorization ;
 *  - message chiffré en aes128gcm (RFC 8291 / RFC 8188), vérifié avec les vecteurs de test
 *    de l'annexe A de la RFC 8291 ;
 *  - abonnements périmés (réponses 404 / 410) effacés.
 *
 * Gratuit, sans prestataire (services push d'Apple, Google, Mozilla), hors quota Brevo.
 * L'e-mail reste envoyé en parallèle : la notification le complète.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class SpCalPro_WebPush {

	const OPTION = 'sp_cal_vapid_keys';
	/**
	 * Mode essai (21/12/2026) : tant que false, la carte « Activer les notifications » ne s'affiche
	 * que sur l'appli ouverte une fois avec ?notif=essai (gardé sur l'appareil et dans l'icône de
	 * l'écran d'accueil). Passer à true pour la proposer à toutes les familles.
	 */
	const OUVERT = false;
	/** En-tête DER d'une clé publique EC P-256 (SubjectPublicKeyInfo) avant le point brut de 65 octets. */
	const DER_PUB = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

	// ── Outils ─────────────────────────────────────────────────────────────

	public static function b64u( string $bin ): string { return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' ); }
	public static function b64u_dec( string $s ): string {
		$s = strtr( trim( $s ), '-_', '+/' );
		return (string) base64_decode( $s . str_repeat( '=', ( 4 - strlen( $s ) % 4 ) % 4 ) );
	}

	/** Clé publique OpenSSL depuis un point brut 04||X||Y (65 octets). */
	private static function cle_publique( string $point ) {
		$pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( hex2bin( self::DER_PUB ) . $point ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
		return openssl_pkey_get_public( $pem );
	}

	/** Clé privée OpenSSL depuis d (32 octets) et le point public (forme SEC1, pour les essais). */
	public static function cle_privee_brute( string $d, string $point ) {
		$der = hex2bin( '30770201010420' ) . $d . hex2bin( 'a00a06082a8648ce3d030107a144034200' ) . $point;
		$pem = "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END EC PRIVATE KEY-----\n";
		return openssl_pkey_get_private( $pem );
	}

	/** Point public brut (65 octets) d'une clé EC OpenSSL. */
	private static function point( $cle ): string {
		$d = openssl_pkey_get_details( $cle );
		return "\x04" . str_pad( $d['ec']['x'], 32, "\0", STR_PAD_LEFT ) . str_pad( $d['ec']['y'], 32, "\0", STR_PAD_LEFT );
	}

	private static function nouvelle_cle() {
		$cfg = [ 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1' ];
		$k   = openssl_pkey_new( $cfg );
		if ( ! $k && getenv( 'OPENSSL_CONF' ) === false && is_file( dirname( PHP_BINARY ) . '/extras/ssl/openssl.cnf' ) ) {
			$k = openssl_pkey_new( $cfg + [ 'config' => dirname( PHP_BINARY ) . '/extras/ssl/openssl.cnf' ] ); // PHP Windows (essais)
		}
		return $k;
	}

	private static function hmac( string $cle, string $data ): string { return hash_hmac( 'sha256', $data, $cle, true ); }

	/** Signature ECDSA DER → r||s (64 octets) pour le JWT ES256. */
	private static function der_vers_brut( string $der ): string {
		$pos = 3; // 30 len 02
		$lr  = ord( $der[ $pos ] ); $r = substr( $der, $pos + 1, $lr ); $pos += 1 + $lr + 1;
		$ls  = ord( $der[ $pos ] ); $s = substr( $der, $pos + 1, $ls );
		$r = str_pad( ltrim( $r, "\0" ), 32, "\0", STR_PAD_LEFT );
		$s = str_pad( ltrim( $s, "\0" ), 32, "\0", STR_PAD_LEFT );
		return $r . $s;
	}

	// ── Clés VAPID ─────────────────────────────────────────────────────────

	/** [ 'private_pem', 'public_b64u' ] — créées au premier appel ; public_b64u vide si OpenSSL indisponible. */
	public static function get_or_create_keys(): array {
		$k = get_option( self::OPTION );
		if ( is_array( $k ) && ! empty( $k['private_pem'] ) && ! empty( $k['public_b64u'] ) ) return $k;
		if ( ! function_exists( 'openssl_pkey_new' ) || ! function_exists( 'openssl_pkey_derive' ) ) return [ 'private_pem' => '', 'public_b64u' => '' ];
		$cle = self::nouvelle_cle();
		if ( ! $cle || ! openssl_pkey_export( $cle, $pem ) ) return [ 'private_pem' => '', 'public_b64u' => '' ];
		$k = [ 'private_pem' => $pem, 'public_b64u' => self::b64u( self::point( $cle ) ) ];
		add_option( self::OPTION, $k, '', false ) || update_option( self::OPTION, $k, false );
		$relu = get_option( self::OPTION ); // deux requêtes simultanées : garder la clé réellement enregistrée
		return is_array( $relu ) && ! empty( $relu['public_b64u'] ) ? $relu : $k;
	}

	/** Jeton VAPID (JWT ES256) pour l'origine du service push. */
	public static function jwt( string $endpoint, string $private_pem, string $sub, int $exp ): string {
		$p   = wp_parse_url( $endpoint );
		$aud = $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		$h   = self::b64u( wp_json_encode( [ 'typ' => 'JWT', 'alg' => 'ES256' ] ) );
		$c   = self::b64u( wp_json_encode( [ 'aud' => $aud, 'exp' => $exp, 'sub' => $sub ], JSON_UNESCAPED_SLASHES ) );
		openssl_sign( $h . '.' . $c, $sig, openssl_pkey_get_private( $private_pem ), OPENSSL_ALGO_SHA256 );
		return $h . '.' . $c . '.' . self::b64u( self::der_vers_brut( $sig ) );
	}

	// ── Chiffrement (RFC 8291, aes128gcm) ──────────────────────────────────

	/**
	 * Corps chiffré. $as_cle / $sel : seulement pour les vecteurs de test (sinon tirés au hasard).
	 * @return string|null null si OpenSSL échoue
	 */
	public static function chiffrer( string $texte, string $ua_public, string $auth, $as_cle = null, ?string $sel = null ): ?string {
		$as_cle = $as_cle ?: self::nouvelle_cle();
		$ua     = self::cle_publique( $ua_public );
		if ( ! $as_cle || ! $ua ) return null;
		$as_public = self::point( $as_cle );
		$ecdh      = openssl_pkey_derive( $ua, $as_cle, 32 );
		if ( $ecdh === false || strlen( $ecdh ) !== 32 ) return null;
		$sel = $sel ?? random_bytes( 16 );

		$prk_key = self::hmac( $auth, $ecdh );
		$ikm     = self::hmac( $prk_key, "WebPush: info\0" . $ua_public . $as_public . "\x01" );
		$prk     = self::hmac( $sel, $ikm );
		$cek     = substr( self::hmac( $prk, "Content-Encoding: aes128gcm\0\x01" ), 0, 16 );
		$nonce   = substr( self::hmac( $prk, "Content-Encoding: nonce\0\x01" ), 0, 12 );

		$chiffre = openssl_encrypt( $texte . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag );
		if ( $chiffre === false ) return null;
		return $sel . pack( 'N', 4096 ) . chr( 65 ) . $as_public . $chiffre . $tag;
	}

	// ── Envoi ──────────────────────────────────────────────────────────────

	/**
	 * Envoie un message à un abonnement. $sub : objet/array { endpoint, p256dh, auth }.
	 * @return int code HTTP (201 = accepté), 0 si erreur locale ou réseau
	 */
	public static function envoyer( $sub, array $message, int $ttl = 86400 ): int {
		$sub  = (object) $sub;
		$keys = self::get_or_create_keys();
		if ( $keys['private_pem'] === '' ) return 0;
		$corps = self::chiffrer( wp_json_encode( $message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), self::b64u_dec( $sub->p256dh ), self::b64u_dec( $sub->auth ) );
		if ( $corps === null ) return 0;
		$jwt = self::jwt( $sub->endpoint, $keys['private_pem'], home_url( '/' ), time() + 12 * HOUR_IN_SECONDS );
		$r   = wp_remote_post( $sub->endpoint, [
			'timeout' => 8,
			'headers' => [
				'TTL'              => (string) $ttl,
				'Urgency'          => 'high',
				'Content-Type'     => 'application/octet-stream',
				'Content-Encoding' => 'aes128gcm',
				'Authorization'    => 'vapid t=' . $jwt . ', k=' . $keys['public_b64u'],
			],
			'body'    => $corps,
		] );
		return is_wp_error( $r ) ? 0 : intval( wp_remote_retrieve_response_code( $r ) );
	}

	private static function table(): string { global $wpdb; return $wpdb->prefix . 'sp_cal_push_subs'; }

	/**
	 * Abonnements à prévenir pour des adhérents : les leurs et ceux de leur famille (même adresse
	 * e-mail de contact : un parent abonné sur la fiche d'un enfant reçoit aussi pour ses frères
	 * et sœurs). Un abonnement = un téléphone ; clé = endpoint.
	 * @return array endpoint => [ 'sub' => row, 'eleves' => [ eleve_id, … ] ]
	 */
	public static function abonnements( array $eleve_ids ): array {
		global $wpdb;
		$eleve_ids = array_values( array_unique( array_filter( array_map( 'intval', $eleve_ids ) ) ) );
		if ( ! $eleve_ids || ! class_exists( 'SpCalPro_DB' ) ) return [];
		$db   = new SpCalPro_DB();
		$te   = $db->table_eleves();
		$rows = $wpdb->get_results( 'SELECT id, email, email_parent FROM ' . $te . ' WHERE id IN (' . implode( ',', $eleve_ids ) . ')' );
		$pour = []; // eleve_id abonné => [ eleves concernés ]
		foreach ( $rows as $el ) {
			$pour[ intval( $el->id ) ][] = intval( $el->id );
			foreach ( $db->get_famille_par_email( SpCalPro_DB::cle_famille( $el ) ) as $m ) {
				if ( intval( $m->id ) !== intval( $el->id ) ) $pour[ intval( $m->id ) ][] = intval( $el->id );
			}
		}
		if ( ! $pour ) return [];
		$subs = $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' WHERE eleve_id IN (' . implode( ',', array_map( 'intval', array_keys( $pour ) ) ) . ')' );
		$out  = [];
		foreach ( $subs as $s ) {
			$k = (string) $s->endpoint;
			if ( ! isset( $out[ $k ] ) ) $out[ $k ] = [ 'sub' => $s, 'eleves' => [] ];
			$out[ $k ]['eleves'] = array_values( array_unique( array_merge( $out[ $k ]['eleves'], $pour[ intval( $s->eleve_id ) ] ) ) );
		}
		return $out;
	}

	/**
	 * Envoie des messages déjà prêts : [ [ 'sub' => row, 'message' => [ title, body, url, tag ] ], … ].
	 * Efface les abonnements périmés. @return array [ 'envoyes' => n, 'echecs' => n, 'perimes' => n ]
	 */
	public static function envoyer_lot( array $lot, int $ttl = 86400 ): array {
		global $wpdb;
		$bilan = [ 'envoyes' => 0, 'echecs' => 0, 'perimes' => 0 ];
		foreach ( $lot as $e ) {
			$code = self::envoyer( $e['sub'], $e['message'], $ttl );
			if ( $code >= 200 && $code < 300 ) { $bilan['envoyes']++; continue; }
			if ( $code === 404 || $code === 410 ) {
				$wpdb->delete( self::table(), [ 'id' => intval( $e['sub']->id ) ] );
				$bilan['perimes']++;
				continue;
			}
			$bilan['echecs']++;
		}
		return $bilan;
	}
}
