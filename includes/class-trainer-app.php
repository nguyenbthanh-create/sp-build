<?php
/**
 * PWA "Disponibilités" pour les entraîneurs — shortcode [sp_cal_dispo_app].
 *
 * Écran mobile très simplifié pour qu'un entraîneur déclare lui-même ses dispos, sans
 * passer par le tableau de bord wp-admin (jugé "usine à gaz" pour ce public, cf.
 * doleances.md 09/09/2026) et sans identifiants à retaper (lien personnel à token, sur
 * le même principe que SpCalPro_Token pour la fiche adhérent — voir class-token.php).
 *
 * Écrit dans la même table que l'admin (SpCalPro_DB::save_dispo()) : une dispo posée
 * depuis cette app apparaît immédiatement dans le calendrier admin, une seule source
 * de vérité. Toutes les dispos de l'équipe sont visibles (pas seulement les siennes) —
 * un entraîneur ne peut modifier que sa propre ligne, jamais celle d'un collègue, sauf
 * s'il a le rôle « responsable » (25/10/2026) : il peut alors modifier la dispo de tout
 * entraîneur actif et désigner un remplaçant, depuis ce même écran. Chaque modification
 * est inscrite au journal des dispos (SpCalPro_DB::journaliser_dispo()).
 *
 * Annulation d'un cours depuis l'application (04/12/2026, après une annulation de dernière minute
 * sans ordinateur sous la main) : tout entraîneur ou membre du bureau actif, par son lien personnel
 * (jamais par le PIN commun), annule un cours des 7 prochains jours, avec un motif. Même
 * enregistrement que le calendrier admin (événement « annulation ») et même e-mail aux adhérents ;
 * le bureau et les entraîneurs du jour reçoivent un e-mail qui dit qui a annulé. Une annulation
 * faite depuis l'application peut y être rétablie (e-mail « cours maintenu ») ; celles du bureau
 * (vacances, admin) ne se rétablissent que depuis l'ordinateur.
 *
 * @package SP_Build
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class SP_Cal_Trainer_App {

	private static ?self $instance = null;
	private $db;

	public static function get_instance( $db = null ): self {
		if ( self::$instance === null ) self::$instance = new self( $db );
		return self::$instance;
	}

	private function __construct( $db = null ) {
		$this->db = $db;

		add_shortcode( 'sp_cal_dispo_app', [ $this, 'render' ] );
		SP_Cal_Schema::enregistrer( 'Application entraîneur (jetons)', [ __CLASS__, 'maybe_add_token_columns' ] );
		SP_Cal_Schema::enregistrer( 'Journal des disponibilités', [ __CLASS__, 'maybe_create_journal_table' ] );

		add_action( 'wp_ajax_sp_cal_dispo_app_data',        [ $this, 'ajax_get_data' ] );
		add_action( 'wp_ajax_nopriv_sp_cal_dispo_app_data', [ $this, 'ajax_get_data' ] );
		add_action( 'wp_ajax_sp_cal_dispo_app_save',        [ $this, 'ajax_save' ] );
		add_action( 'wp_ajax_nopriv_sp_cal_dispo_app_save', [ $this, 'ajax_save' ] );

		add_action( 'wp_ajax_sp_cal_send_dispo_app_link', [ $this, 'ajax_send_link' ] );

		// 01/10/2026 — le lien personnel des disponibilités ouvre désormais l'application
		// entraîneur complète (Accueil / Mes dispos / Pointage), identifiée par ce même jeton.
		add_action( 'template_redirect', [ $this, 'maybe_redirect_to_app' ] );
		add_action( 'template_redirect', [ $this, 'maybe_serve_embed' ], 1 );
		add_action( 'rest_api_init', [ $this, 'register_rest' ] );
	}

	// ─── Application entraîneur unifiée (lien personnel → /app/) ───────────────

	/** URL de la page de l'application (shortcode [sp_cal_app]), '' si absente. */
	private function url_pwa(): string {
		global $wpdb;
		$page_id = $wpdb->get_var(
			"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type = 'page' AND post_content LIKE '%[sp_cal_app%' LIMIT 1"
		);
		return $page_id ? (string) get_permalink( $page_id ) : '';
	}

	/** Page des disponibilités dans l'onglet « Mes dispos » de l'application (sans habillage du thème). */
	public static function url_embed( string $token ): string {
		return add_query_arg( [ 'sp_dispo_embed' => '1', 'token' => $token ], home_url( '/' ) );
	}

	/**
	 * Lien personnel habituel (page [sp_cal_dispo_app]?token=…) : redirige vers l'application
	 * en mode entraîneur identifié. Le lien et les raccourcis existants restent valables.
	 * Secours : &classique=1 garde l'ancienne page seule ; pas de redirection non plus si
	 * la page de l'application n'existe pas ou si le jeton est invalide.
	 */
	public function maybe_redirect_to_app(): void {
		if ( ! is_singular() || isset( $_GET['classique'] ) ) return;
		$post = get_post();
		if ( ! $post || ! has_shortcode( (string) $post->post_content, 'sp_cal_dispo_app' ) ) return;
		$token = sanitize_text_field( wp_unslash( $_GET['token'] ?? '' ) );
		if ( ! $this->trainer_by_token( $token ) ) return;
		$app = $this->url_pwa();
		if ( $app === '' ) return;
		wp_safe_redirect( add_query_arg( 'entraineur', $token, $app ) );
		exit;
	}

	/** Disponibilités seules, en ambiance sombre, pour l'iframe de l'onglet « Mes dispos ». */
	public function maybe_serve_embed(): void {
		if ( empty( $_GET['sp_dispo_embed'] ) ) return;
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html lang="fr"><head><meta charset="utf-8">'
		   . '<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
		   . '<title>Mes disponibilités</title>'
		   . '<style>html,body{margin:0;padding:0;background:#0d0d0d;}</style></head><body>'
		   . $this->render( [ 'theme' => 'sombre' ] ) // phpcs:ignore WordPress.Security.EscapeOutput -- échappé dans render()
		   . '</body></html>';
		exit;
	}

	public function register_rest(): void {
		register_rest_route( 'spcal/v1', '/entraineur/annulation', [
			'methods'             => 'POST',
			'callback'            => [ $this, 'rest_annulation' ],
			'permission_callback' => '__return_true', // contrôle par le jeton personnel (rest_annulation)
		] );
		register_rest_route( 'spcal/v1', '/entraineur/session', [
			'methods'             => 'POST',
			'callback'            => [ $this, 'rest_session' ],
			'permission_callback' => '__return_true', // contrôle par le jeton personnel ci-dessous
		] );
	}

	/**
	 * Ouverture de l'application par un entraîneur identifié par son jeton personnel : renvoie
	 * son nom, l'adresse de ses disponibilités et le PIN de pointage commun (qu'un entraîneur
	 * connaît déjà) pour que le Pointage s'ouvre sans le ressaisir.
	 */
	public function rest_session( WP_REST_Request $req ) {
		$token = sanitize_text_field( (string) $req->get_param( 'token' ) );
		$me    = $this->trainer_by_token( $token );
		if ( ! $me ) {
			return new WP_REST_Response( [ 'success' => false, 'data' => 'Lien invalide ou expiré.' ], 403 );
		}
		$pin = SP_Cal_Pin_Garde::pin();
		$roles  = array_map( 'trim', explode( ',', (string) ( $me->roles ?? '' ) ) );
		$bureau = in_array( 'bureau', $roles, true );
		return new WP_REST_Response( [
			'success'    => true,
			'nom'        => $me->nom_public ?: $me->nom,
			'pin'        => (string) $pin,
			'dispos_url' => self::url_embed( $token ),
			// Onglet « 💶 Saisie » (membres du bureau seulement) : ouvre la saisie rapide de la
			// trésorerie (extension sp-compta) dans une fenêtre à part — vide = pas d'onglet.
			'saisie_url' => $bureau ? $this->url_saisie_rapide() : '',
		], 200 );
	}

	/**
	 * Page publiée qui porte le shortcode de saisie rapide de la trésorerie, '' si la
	 * trésorerie (sp-compta) n'est pas active ou si aucune page ne l'utilise. Seul lien
	 * avec sp-compta : le nom de son shortcode public, aucune table ni classe partagée.
	 */
	private function url_saisie_rapide(): string {
		if ( ! shortcode_exists( 'sp_compta_saisie_rapide' ) ) return '';
		global $wpdb;
		$page_id = $wpdb->get_var(
			"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type = 'page' AND post_content LIKE '%[sp_compta_saisie_rapide%' LIMIT 1"
		);
		return $page_id ? (string) get_permalink( (int) $page_id ) : '';
	}

	// ─── Schéma : colonnes token sur la table entraîneurs ──────────────────────
	// Colonnes ajoutées directement via ALTER TABLE (pas dbDelta) après vérification
	// SHOW COLUMNS — dbDelta s'est montré peu fiable sur cet hébergement pour ajouter
	// des colonnes à une table existante (cf. doleances.md 08-09/09/2026), donc on
	// évite cette couche intermédiaire pour cette nouvelle fonctionnalité.
	public static function maybe_add_token_columns(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'sp_cal_trainers';

		$existing = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
		if ( empty( $existing ) ) return; // table pas encore créée (activation du plugin pas encore passée)

		if ( ! in_array( 'token', $existing, true ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN token varchar(64) NOT NULL DEFAULT ''" );
		}
		if ( ! in_array( 'token_sent_at', $existing, true ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN token_sent_at datetime DEFAULT NULL" );
		}

		$existing_after = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
		foreach ( [ 'token', 'token_sent_at' ] as $col ) {
			if ( ! in_array( $col, $existing_after, true ) ) {
				error_log( "[SP_Build] Colonne '{$col}' absente de {$table} après tentative d'ajout — vérifier les droits ALTER TABLE de l'utilisateur MySQL sur cet hébergement." );
				// Erreur pour le module central (class-schema.php) : nouvel essai dans 10 minutes.
				throw new \RuntimeException( "colonne {$col} absente de {$table}" );
			}
		}
	}

	// ─── Schéma : journal des modifications de dispos (25/10/2026) ─────────────
	public static function maybe_create_journal_table(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'sp_cal_dispos_journal';
		$wpdb->query( "CREATE TABLE IF NOT EXISTS {$table} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			trainer_id bigint(20) UNSIGNED NOT NULL,
			date date NOT NULL,
			avant tinyint(1) DEFAULT NULL,
			apres tinyint(1) DEFAULT NULL,
			allers_retours tinyint(1) NOT NULL DEFAULT 1,
			note varchar(255) NOT NULL DEFAULT '',
			remplacant_id bigint(20) UNSIGNED DEFAULT NULL,
			source varchar(10) NOT NULL DEFAULT 'admin',
			par_trainer_id bigint(20) UNSIGNED DEFAULT NULL,
			par_nom varchar(100) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY (id),
			KEY date_trainer (date, trainer_id)
		) {$wpdb->get_charset_collate()}" );

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			// Erreur pour le module central (class-schema.php) : nouvel essai dans 10 minutes.
			throw new \RuntimeException( "table {$table} absente après tentative de création" );
		}
	}

	/** Rôle « responsable » (page Entraîneurs & Bureau) : gère les dispos de toute l'équipe. */
	private function est_responsable( object $t ): bool {
		return in_array( 'responsable', array_map( 'trim', explode( ',', (string) ( $t->roles ?? '' ) ) ), true );
	}

	/** Entraîneurs actifs indexés par id. */
	private function entraineurs_actifs(): array {
		$out = [];
		foreach ( $this->db->get_trainers_entraineurs( true ) as $t ) $out[ intval( $t->id ) ] = $t;
		return $out;
	}

	// ─── Annulation d'un cours depuis l'application (04/12/2026) ───────────────

	/** Jours à venir (après aujourd'hui) où un cours peut être annulé depuis l'application. */
	const ANNUL_JOURS = 7;
	/** [ id de l'annulation => [ par, date ] ] : annulations faites depuis l'application, seules rétablissables ici. */
	const OPT_ANNUL_APP = 'sp_cal_annul_app';

	/** Entraîneur ou membre du bureau actif : seuls à pouvoir annuler (choix du 04/12/2026). */
	private static function peut_annuler( object $t ): bool {
		$roles = array_map( 'trim', explode( ',', (string) ( $t->roles ?? '' ) ) );
		return (int) ( $t->actif ?? 0 ) === 1 && ( in_array( 'entraineur', $roles, true ) || in_array( 'bureau', $roles, true ) );
	}

	/** Annulation faite depuis l'application (donc rétablissable depuis l'application) ? */
	public static function annulation_app( $annul_id ): bool {
		$map = (array) get_option( self::OPT_ANNUL_APP, [] );
		return $annul_id && isset( $map[ (int) $annul_id ] );
	}

	/** '' si l'occurrence peut être annulée depuis l'application, sinon la raison. */
	public static function annulable( array $occ ): string {
		if ( ! empty( $occ['annul_id'] ) ) return 'Ce cours est déjà annulé.';
		$auj = current_time( 'Y-m-d' );
		$max = date( 'Y-m-d', strtotime( $auj . ' +' . self::ANNUL_JOURS . ' days' ) );
		if ( $occ['date'] < $auj || $occ['date'] > $max ) return 'Depuis l\'application, on annule seulement les cours des ' . self::ANNUL_JOURS . ' prochains jours.';
		$fin = substr( (string) ( $occ['heure_fin'] ?? '' ), 0, 5 );
		if ( $occ['date'] === $auj && $fin !== '' && $fin <= current_time( 'H:i' ) ) return 'Ce cours est déjà terminé.';
		return '';
	}

	/** Occurrence d'un créneau à une date, null si le créneau n'a pas cours ce jour-là. */
	private function occurrence( int $slot_id, string $date ): ?array {
		if ( ! $slot_id || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! strtotime( $date ) ) return null;
		foreach ( $this->db->get_slot_occurrences( $date, $date ) as $occ ) {
			if ( (int) $occ['slot_id'] === $slot_id && $occ['date'] === $date ) return $occ;
		}
		return null;
	}

	/** Adhérents prévenus par l'e-mail d'annulation (même règle que SpCalPro_Notifications::send_annulation_cours()). */
	private function nb_adherents( array $occ ): int {
		$n = 0;
		foreach ( $this->db->get_eleves_concernes_creneau( $occ ) as $el ) {
			$dest = ! empty( $el->email_parent ) ? $el->email_parent : $el->email;
			if ( $dest && is_email( $dest ) ) $n++;
		}
		return $n;
	}

	/**
	 * Équipe à prévenir : le bureau et les entraîneurs du jour (disponibles ce jour-là, ou remplaçants
	 * désignés), sauf l'auteur. [ email => nom ].
	 */
	private function equipe( string $date, int $sauf ): array {
		$du_jour = [];
		foreach ( $this->db->get_dispos_for_date( $date ) as $tid => $d ) {
			if ( (int) $d['disponible'] === 1 ) $du_jour[ (int) $tid ] = true;
			elseif ( ! empty( $d['remplacant_id'] ) ) $du_jour[ (int) $d['remplacant_id'] ] = true;
		}
		$out = [];
		foreach ( $this->db->get_trainers( true ) as $t ) {
			$roles = array_map( 'trim', explode( ',', (string) ( $t->roles ?? '' ) ) );
			$garde = in_array( 'bureau', $roles, true ) || ( isset( $du_jour[ (int) $t->id ] ) && in_array( 'entraineur', $roles, true ) );
			if ( ! $garde || (int) $t->id === $sauf || empty( $t->email ) || ! is_email( $t->email ) ) continue;
			$out[ strtolower( $t->email ) ] = $t->nom_public ?: $t->nom;
		}
		return $out;
	}

	/** Élément attendu par les e-mails aux adhérents (même forme que l'annulation admin, class-ajax.php). */
	private static function item( array $occ, int $event_id, string $motif ): array {
		return [
			'event_id'             => $event_id,
			'slot_id'              => (int) $occ['slot_id'],
			'date'                 => $occ['date'],
			'titre'                => $occ['titre'] ?: 'Cours',
			'heure_debut'          => $occ['heure_debut'] ?? '',
			'heure_fin'            => $occ['heure_fin'] ?? '',
			'categorie'            => $occ['categorie'] ?? '',
			'cours_discipline'     => $occ['cours_discipline'] ?? '',
			'cours_age_categories' => $occ['cours_age_categories'] ?? '',
			'motif'                => $motif,
		];
	}

	private static function annul_reponse( bool $ok, string $message, array $plus = [], int $status = 200 ): WP_REST_Response {
		return new WP_REST_Response( [ 'success' => $ok, 'message' => $message ] + $plus, $status );
	}

	/**
	 * POST /entraineur/annulation { token, slot_id, date, etape, motif }
	 * etape : apercu (nombre de personnes prévenues), annuler, retablir.
	 */
	public function rest_annulation( WP_REST_Request $req ) {
		$me = $this->trainer_by_token( sanitize_text_field( (string) $req->get_param( 'token' ) ) );
		if ( ! $me || ! self::peut_annuler( $me ) ) return self::annul_reponse( false, 'Lien invalide ou expiré.', [], 403 );
		$etape = sanitize_key( (string) $req->get_param( 'etape' ) );
		$occ   = $this->occurrence( (int) $req->get_param( 'slot_id' ), sanitize_text_field( (string) $req->get_param( 'date' ) ) );
		if ( ! $occ ) return self::annul_reponse( false, 'Cours introuvable.' );
		if ( $etape === 'retablir' ) return $this->retablir( $me, $occ );

		$err = self::annulable( $occ );
		if ( $err !== '' ) return self::annul_reponse( false, $err );
		if ( $etape === 'apercu' ) {
			return self::annul_reponse( true, '', [ 'adherents' => $this->nb_adherents( $occ ), 'equipe' => count( $this->equipe( $occ['date'], (int) $me->id ) ) ] );
		}
		if ( $etape !== 'annuler' ) return self::annul_reponse( false, 'Demande inconnue.' );

		$motif = trim( sanitize_textarea_field( (string) $req->get_param( 'motif' ) ) );
		if ( mb_strlen( $motif ) < 3 ) return self::annul_reponse( false, 'Indiquez le motif : il est envoyé aux adhérents.' );
		$motif = mb_substr( $motif, 0, 500 );

		global $wpdb;
		$te = $this->db->table_events();
		// Deux annulations en même temps (double appui, deux entraîneurs) : une seule compte.
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $te WHERE type='annulation' AND slot_id=%d AND date=%s", $occ['slot_id'], $occ['date'] ) ) ) {
			return self::annul_reponse( false, 'Ce cours est déjà annulé.' );
		}
		$ok = $wpdb->insert( $te, [
			'date'                 => $occ['date'],
			'heure_debut'          => '',
			'heure_fin'            => '',
			'titre'                => 'Annulation',
			'cours_discipline'     => '',
			'cours_age_categories' => '',
			'categorie'            => SpCalPro_DB::categorie_affichage( '', [] ),
			'couleur'              => '#3B82F6',
			'type'                 => 'annulation',
			'niveau'               => 'departemental',
			'description'          => $motif,
			'slot_id'              => (int) $occ['slot_id'],
		] );
		if ( ! $ok ) return self::annul_reponse( false, 'Enregistrement impossible. Réessayez.' );
		$id = (int) $wpdb->insert_id;

		$map = array_filter( (array) get_option( self::OPT_ANNUL_APP, [] ), static function ( $a ) {
			return ( $a['date'] ?? '' ) >= date( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' -30 days' ) );
		} );
		$map[ $id ] = [ 'par' => (int) $me->id, 'date' => $occ['date'] ];
		update_option( self::OPT_ANNUL_APP, $map, false );

		$notif = new SpCalPro_Notifications( $this->db );
		$sent  = $notif->send_annulation_cours( [ self::item( $occ, $id, $motif ) ] );
		$eq    = $this->mail_equipe( true, $me, $occ, $motif, $sent );
		return self::annul_reponse( true, 'Cours annulé. ' . $sent . ' adhérent(s) prévenu(s) par e-mail, ' . $eq . ' personne(s) de l\'équipe.', [ 'adherents' => $sent, 'equipe' => $eq ] );
	}

	private function retablir( object $me, array $occ ): WP_REST_Response {
		$id = (int) ( $occ['annul_id'] ?? 0 );
		if ( ! $id ) return self::annul_reponse( false, 'Ce cours n\'est pas annulé.' );
		if ( ! self::annulation_app( $id ) ) return self::annul_reponse( false, 'Cette annulation a été faite depuis l\'ordinateur : elle se rétablit depuis le calendrier du site.' );
		if ( $occ['date'] < current_time( 'Y-m-d' ) ) return self::annul_reponse( false, 'Ce cours est passé.' );

		global $wpdb;
		$te    = $this->db->table_events();
		$motif = (string) $wpdb->get_var( $wpdb->prepare( "SELECT description FROM $te WHERE id=%d", $id ) );
		if ( ! $wpdb->delete( $te, [ 'id' => $id, 'type' => 'annulation' ] ) ) return self::annul_reponse( false, 'Rétablissement impossible. Réessayez.' );
		$map = (array) get_option( self::OPT_ANNUL_APP, [] );
		unset( $map[ $id ] );
		update_option( self::OPT_ANNUL_APP, $map, false );

		$notif = new SpCalPro_Notifications( $this->db );
		$sent  = $notif->send_retablissement_cours( self::item( $occ, $id, '' ) );
		$eq    = $this->mail_equipe( false, $me, $occ, $motif, $sent );
		return self::annul_reponse( true, 'Cours rétabli. ' . $sent . ' adhérent(s) prévenu(s) par e-mail, ' . $eq . ' personne(s) de l\'équipe.', [ 'adherents' => $sent, 'equipe' => $eq ] );
	}

	/** E-mail au bureau et aux entraîneurs du jour : qui a annulé (ou rétabli) quel cours. Renvoie le nombre d'envois. */
	private function mail_equipe( bool $annule, object $me, array $occ, string $motif, int $adherents ): int {
		$club    = get_option( 'blogname', 'Club' );
		$jour    = date_i18n( 'l j/m/Y', strtotime( $occ['date'] ) );
		$horaire = substr( (string) $occ['heure_debut'], 0, 5 ) . ( ! empty( $occ['heure_fin'] ) ? ' – ' . substr( (string) $occ['heure_fin'], 0, 5 ) : '' );
		$auteur  = $me->nom_public ?: $me->nom;
		$titre   = $occ['titre'] ?: 'Cours';
		$sujet   = '[' . $club . '] ' . ( $annule ? '🚫 Cours annulé' : '✅ Cours rétabli' ) . ' — ' . $titre . ' · ' . $jour;
		$corps   = "Bonjour,\n\n" . $auteur . ( $annule ? ' a annulé' : ' a rétabli' ) . " ce cours depuis l'application :\n\n"
		         . "  Cours : " . $titre . "\n"
		         . "  Date  : " . $jour . ( trim( $horaire ) !== '' ? ', ' . $horaire : '' ) . "\n"
		         . ( $motif !== '' ? "  Motif" . ( $annule ? '' : ' de l\'annulation' ) . " : " . $motif . "\n" : '' )
		         . "\n" . $adherents . ' adhérent(s) prévenu(s) par e-mail' . ( $annule ? '' : ' que le cours est maintenu' ) . ".\n\n"
		         . ( $annule ? "En cas d'erreur, le cours se rétablit depuis l'application (Accueil) ; les adhérents sont alors prévenus.\n\n" : '' )
		         . "-- \n" . $club . " (notification automatique)";
		$n = 0;
		foreach ( array_keys( $this->equipe( $occ['date'], (int) $me->id ) ) as $email ) {
			if ( wp_mail( $email, $sujet, $corps ) ) $n++;
		}
		return $n;
	}

	// ─── Résolution d'un entraîneur depuis son token ───────────────────────────
	private function trainer_by_token( string $token ): ?object {
		if ( $token === '' ) return null;
		global $wpdb;
		$tt = $this->db->table_trainers();
		$el = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tt} WHERE token = %s AND token != ''", $token ) );
		return $el ?: null;
	}

	// ─── Génération + envoi du lien personnel ──────────────────────────────────
	public function generate_and_send( int $trainer_id, bool $force = false ) {
		global $wpdb;
		$tt = $this->db->table_trainers();
		$t  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tt} WHERE id=%d", $trainer_id ) );
		if ( ! $t || empty( $t->email ) ) return false;

		if ( ! $force && $t->token && $t->token_sent_at ) return false;

		$token = $t->token ?: bin2hex( random_bytes( 32 ) );
		$wpdb->update( $tt, [ 'token' => $token, 'token_sent_at' => current_time( 'mysql' ) ], [ 'id' => $trainer_id ] );

		$club    = get_option( 'blogname', 'Club' );
		$app_url = add_query_arg( 'token', $token, trailingslashit( $this->url_app() ) );

		$subject = '[' . $club . '] Vos disponibilités entraîneur';
		$body    = "Bonjour " . ( $t->nom_public ?: $t->nom ) . ",\n\n"
		         . "Voici votre lien personnel pour déclarer vos disponibilités au " . $club . " :\n\n"
		         . $app_url . "\n\n"
		         . "Vous y verrez aussi les disponibilités déjà posées par les autres entraîneurs.\n\n"
		         . "Sur iPhone : bouton Partager puis \"Sur l'écran d'accueil\".\n"
		         . "Sur Android : menu ⋮ de Chrome puis \"Ajouter à l'écran d'accueil\".\n\n"
		         . "Ce lien est personnel — ne pas le partager.\n\n"
		         . "-- \n" . $club;

		return wp_mail( sanitize_email( $t->email ), $subject, $body, [ 'Content-Type: text/plain; charset=UTF-8' ] );
	}

	public function ajax_send_link(): void {
		// Bug signalé le 09/09/2026 : le bouton restait bloqué sur "⏳" sans jamais
		// afficher de succès ni d'erreur, et rien n'apparaissait dans debug.log — signe
		// que la requête échouait avant même d'atteindre wp_send_json_*() (l'ancien JS
		// n'avait pas de gestion d'échec réseau/HTTP, donc l'échec restait invisible des
		// deux côtés). Ajout d'un filet PHP (attrape tout Throwable, log explicite) en
		// plus du filet JS (voir class-admin.php) pour obtenir une vraie cause au
		// prochain essai plutôt que de deviner à nouveau.
		try {
			check_ajax_referer( 'sp_cal_admin_nonce', 'nonce' );
			if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Accès refusé', 403 );

			$trainer_id = intval( $_POST['trainer_id'] ?? 0 );
			if ( ! $trainer_id ) wp_send_json_error( 'ID manquant', 400 );

			$sent = $this->generate_and_send( $trainer_id, true );
			if ( $sent ) {
				wp_send_json_success( 'Lien envoyé.' );
			} else {
				wp_send_json_error( 'Échec de l\'envoi (email manquant ou erreur d\'envoi).' );
			}
		} catch ( \Throwable $e ) {
			error_log( '[SP_Build] ajax_send_link() exception : ' . $e->getMessage() . ' — ' . $e->getFile() . ':' . $e->getLine() );
			wp_send_json_error( 'Erreur interne : ' . $e->getMessage() );
		}
	}

	/** URL de la page publique portant le shortcode [sp_cal_dispo_app]. */
	private function url_app(): string {
		global $wpdb;
		$page_id = $wpdb->get_var(
			"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type = 'page' AND post_content LIKE '%[sp_cal_dispo_app%' LIMIT 1"
		);
		return $page_id ? get_permalink( $page_id ) : home_url( '/dispo-entraineurs/' );
	}

	// ─── AJAX : données du mois ─────────────────────────────────────────────────
	public function ajax_get_data(): void {
		$token = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) );
		$me    = $this->trainer_by_token( $token );
		if ( ! $me ) wp_send_json_error( 'Lien invalide ou expiré.' );

		$year  = intval( $_POST['year']  ?? date( 'Y' ) );
		$month = intval( $_POST['month'] ?? date( 'n' ) );

		$trainers = $this->db->get_trainers_entraineurs( true );
		$trainers_out = [];
		foreach ( $trainers as $t ) {
			$trainers_out[] = [
				'id'         => intval( $t->id ),
				'nom'        => $t->nom,
				'nom_public' => $t->nom_public ?: $t->nom,
			];
		}

		// Jours du mois où il y a cours (créneaux non annulés) : mode « Équipe » du responsable, qui
		// signale en orange un jour de cours sans entraîneur disponible (27/10/2026). Envoyé au seul
		// responsable : les autres entraîneurs n'ont pas ce mode.
		$peut_gerer = $this->est_responsable( $me );
		$cours      = [];
		if ( $peut_gerer ) {
			$debut = sprintf( '%04d-%02d-01', $year, $month );
			foreach ( $this->db->get_slot_occurrences( $debut, gmdate( 'Y-m-t', strtotime( $debut . ' 12:00:00 UTC' ) ) ) as $o ) {
				if ( empty( $o['annul_id'] ) ) $cours[ $o['date'] ] = true;
			}
		}

		wp_send_json_success( [
			'me'       => [ 'id' => intval( $me->id ), 'nom_public' => $me->nom_public ?: $me->nom ],
			'peut_gerer' => $peut_gerer,
			'cours'    => array_keys( $cours ),
			'trainers' => $trainers_out,
			'dispos'   => $this->db->get_dispos_for_month( $year, $month ),
			'journal'  => $this->db->get_journal_dispos_for_month( $year, $month ),
			'year'     => $year,
			'month'    => $month,
			'cloture'  => SP_Cal_IK_Cloture::get_instance( $this->db )->est_cloture( sprintf( '%04d-%02d', $year, $month ) ),
		] );
	}

	// ─── AJAX : enregistrer sa dispo (ou celle d'un collègue pour un responsable) ─
	public function ajax_save(): void {
		$token = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) );
		$me    = $this->trainer_by_token( $token );
		if ( ! $me ) wp_send_json_error( 'Lien invalide ou expiré.' );

		$date       = sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) );
		$dispo_raw  = $_POST['disponible'] ?? '';
		$note       = sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) );

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) wp_send_json_error( 'Date manquante.' );
		// Mois clôturé (IK déjà payées) : seul un admin peut encore corriger (SP_Cal_IK_Cloture),
		// depuis le calendrier admin — responsable compris (décision du 25/10/2026).
		if ( SP_Cal_IK_Cloture::get_instance( $this->db )->est_cloture( $date ) ) {
			wp_send_json_error( 'Ce mois est clôturé (indemnités déjà payées) : pour une correction, adressez-vous au bureau.' );
		}

		// Entraîneur concerné : soi-même par défaut. Un autre seulement pour un responsable,
		// vérifié ici côté serveur (le rôle vient du jeton, jamais du client).
		$me_id      = intval( $me->id );
		$trainer_id = intval( $_POST['trainer_id'] ?? 0 ) ?: $me_id;
		$pour_autre = $trainer_id !== $me_id;
		$responsable = $this->est_responsable( $me );
		$actifs     = $this->entraineurs_actifs();
		if ( $pour_autre ) {
			if ( ! $responsable ) wp_send_json_error( 'Vous ne pouvez modifier que vos propres disponibilités.' );
			if ( ! isset( $actifs[ $trainer_id ] ) ) wp_send_json_error( 'Entraîneur introuvable ou inactif.' );
		}

		$disponible = ( $dispo_raw === '' ) ? null : intval( $dispo_raw );

		// 1 ou 2 allers-retours ; absent = garder la valeur enregistrée (enregistrement de la note)
		$allers_retours = isset( $_POST['allers_retours'] ) && $_POST['allers_retours'] !== '' ? intval( $_POST['allers_retours'] ) : null;
		$ligne_avant = $this->db->get_dispos_for_date( $date )[ $trainer_id ] ?? null;
		$avant       = $ligne_avant['disponible'] ?? null;

		// Remplaçant : seulement pour un entraîneur indisponible, désigné par un responsable.
		// Paramètre absent = garder celui déjà désigné (avant, l'enregistrement depuis
		// l'application l'effaçait). 0 = retirer le remplaçant.
		$remplacant_id = $ligne_avant['remplacant_id'] ?? null;
		if ( $responsable && isset( $_POST['remplacant_id'] ) ) {
			$remplacant_id = intval( $_POST['remplacant_id'] ) ?: null;
			if ( $remplacant_id && ( $remplacant_id === $trainer_id || ! isset( $actifs[ $remplacant_id ] ) ) ) {
				wp_send_json_error( 'Remplaçant invalide.' );
			}
		}
		if ( $disponible !== 0 ) $remplacant_id = null;
		$remplacant_avant = $ligne_avant['remplacant_id'] ?? null;

		$this->db->save_dispo( $trainer_id, $date, $disponible, $note, $remplacant_id, $allers_retours );
		$ar = $this->db->get_dispos_for_date( $date )[ $trainer_id ]['allers_retours'] ?? 1;

		$par_nom = $me->nom_public ?: $me->nom;
		$this->db->journaliser_dispo( $trainer_id, $date, $avant, $disponible, $note, $remplacant_id, $ar, 'appli', $me_id, $par_nom );

		$notif = new SpCalPro_Notifications( $this->db );
		// Bureau prévenu tout de suite si la date est entre J et J+3 (voir notifier_bureau_dispo()).
		$notif->notifier_bureau_dispo( $trainer_id, $date, $avant, $disponible, $note, $pour_autre ? $par_nom : '', $ar, 'appli', $me_id );
		if ( $pour_autre && $avant !== $disponible ) {
			$notif->notifier_entraineur_dispo_modifiee( $trainer_id, $date, $disponible, $note, $ar, $par_nom );
		}
		if ( $remplacant_id && $remplacant_id !== $remplacant_avant && $remplacant_id !== $me_id ) {
			$notif->notifier_remplacant( $remplacant_id, $trainer_id, $date, $par_nom );
		}

		wp_send_json_success( [
			'trainer_id'     => $trainer_id,
			'date'           => $date,
			'disponible'     => $disponible,
			'note'           => $note,
			'allers_retours' => $ar,
			'remplacant_id'  => $remplacant_id,
			'journal'        => [ 'par_id' => $me_id, 'par' => $par_nom, 'source' => 'appli', 'quand' => current_time( 'mysql' ) ],
		] );
	}

	// ─── Rendu de l'app ──────────────────────────────────────────────────────────
	public function render( $atts ): string {
		$token  = sanitize_text_field( wp_unslash( $_GET['token'] ?? '' ) );
		$me     = $this->trainer_by_token( $token );
		$sombre = is_array( $atts ) && ( $atts['theme'] ?? '' ) === 'sombre'; // onglet « Mes dispos » de l'application

		ob_start();

		if ( ! $me ) : ?>
			<div style="max-width:420px;margin:40px auto;padding:24px;text-align:center;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;">
				<p style="font-size:15px;color:#374151;">🔒 Ce lien est invalide ou a expiré.</p>
				<p style="font-size:13px;color:#9ca3af;">Contactez le club pour recevoir un nouveau lien.</p>
			</div>
		<?php
			return ob_get_clean();
		endif;

		$club = esc_html( get_option( 'blogname', 'Club' ) );
		?>
		<div id="sp-dispo-app" class="<?php echo $sombre ? 'sda-sombre' : ''; ?>" data-token="<?php echo esc_attr( $token ); ?>">
			<style>
			#sp-dispo-app { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 480px; margin: 0 auto; color: #111827; }
			#sp-dispo-app * { box-sizing: border-box; }
			.sda-header { background: #1e3a5f; color: #fff; padding: 16px 18px; border-radius: 12px 12px 0 0; }
			.sda-header-club { font-size: 12px; opacity: .7; text-transform: uppercase; letter-spacing: .05em; }
			.sda-header-me { font-size: 17px; font-weight: 700; margin-top: 2px; }
			.sda-nav { display: flex; align-items: center; justify-content: space-between; background: #f8fafc; border: 1px solid #e2e8f0; border-top: none; padding: 10px 14px; }
			.sda-nav button { background: #fff; border: 1px solid #d1d5db; border-radius: 8px; width: 40px; height: 40px; font-size: 18px; cursor: pointer; }
			.sda-nav-title { font-size: 15px; font-weight: 700; text-transform: capitalize; }
			.sda-grid { display: grid; grid-template-columns: repeat(7, 1fr); gap: 4px; padding: 12px; background: #fff; border: 1px solid #e2e8f0; border-top: none; }
			.sda-dow { text-align: center; font-size: 10px; font-weight: 700; color: #94a3b8; text-transform: uppercase; padding-bottom: 4px; }
			.sda-cell { position: relative; aspect-ratio: 1; border-radius: 8px; border: 2px solid transparent; background: #f8fafc; display: flex; flex-direction: column; align-items: center; justify-content: center; cursor: pointer; font-size: 13px; font-weight: 600; }
			.sda-cell.sda-empty { background: transparent; cursor: default; }
			.sda-cell.sda-ok   { background: #dcfce7; color: #166534; }
			.sda-cell.sda-ko   { background: #fee2e2; color: #991b1b; }
			.sda-cell.sda-today { border-color: #1e3a5f; }
			.sda-cell.sda-selected { border-color: #f59e0b; }
			.sda-cell-count { font-size: 8px; font-weight: 400; color: #64748b; margin-top: 1px; }
			.sda-panel { background: #fff; border: 1px solid #e2e8f0; border-top: none; border-radius: 0 0 12px 12px; padding: 16px; }
			@keyframes sda-flash { 0%, 100% { background: transparent; } 30% { background: rgba(245, 158, 11, .35); } }
			.sda-panel-date.sda-flash { animation: sda-flash 1.1s ease-out; border-radius: 6px; }
			.sda-panel-date { font-size: 14px; font-weight: 700; margin-bottom: 10px; text-transform: capitalize; display: flex; align-items: center; justify-content: space-between; gap: 8px; }
			.sda-close { flex-shrink: 0; background: #f1f5f9; border: 1px solid #cbd5e1; border-radius: 20px; font-size: 14px; font-weight: 700; color: #111827; cursor: pointer; padding: 7px 14px; text-transform: none; font-family: inherit; }
			.sda-team-row { display: flex; align-items: center; gap: 8px; padding: 5px 0; font-size: 13px; }
			.sda-team-avatar { width: 22px; height: 22px; border-radius: 50%; background: #e5e7eb; color: #374151; font-size: 10px; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
			.sda-team-status { margin-left: auto; font-size: 12px; }
			.sda-me-label { font-size: 12px; font-weight: 700; color: #6b7280; text-transform: uppercase; letter-spacing: .04em; margin: 14px 0 8px; }
			.sda-btns { display: flex; gap: 8px; }
			.sda-btn { flex: 1; padding: 10px 4px; border-radius: 10px; border: 2px solid #e5e7eb; background: #fff; font-size: 18px; font-weight: 700; cursor: pointer; display: flex; flex-direction: column; align-items: center; gap: 4px; font-family: inherit; color: inherit; }
			.sda-btn span { font-size: 12px; }
			.sda-btn.sda-btn-ok.sda-active   { background: #16a34a; border-color: #16a34a; color: #fff; }
			.sda-btn.sda-btn-ko.sda-active   { background: #dc2626; border-color: #dc2626; color: #fff; }
			.sda-btn.sda-btn-nr.sda-active   { background: #64748b; border-color: #64748b; color: #fff; }
			.sda-nr-hint { font-size: 12px; color: #6b7280; text-align: center; margin: 8px 0 0; min-height: 0; }
			.sda-nr-hint:empty { display: none; }
			.sda-ar { display: flex; align-items: center; gap: 8px; margin-top: 12px; font-size: 13px; font-weight: 600; }
			.sda-ar span { flex: 1; }
			.sda-ar-btn { width: 44px; height: 40px; border-radius: 10px; border: 2px solid #e5e7eb; background: #fff; font-size: 16px; font-weight: 700; cursor: pointer; font-family: inherit; color: inherit; }
			.sda-ar-btn.sda-active { background: #1e3a5f; border-color: #1e3a5f; color: #fff; }
			.sda-note { width: 100%; margin-top: 10px; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 13px; font-family: inherit; }
			.sda-saved { text-align: center; font-size: 11px; color: #16a34a; height: 16px; margin-top: 6px; }
			.sda-hint { text-align: center; font-size: 12px; color: #9ca3af; padding: 14px; }
			/* Responsable (25/10/2026) : lignes de l'équipe touchables, remplaçant, trace */
			.sda-team-click { cursor: pointer; border-radius: 8px; padding: 5px 6px; margin: 0 -6px; }
			.sda-team-click:hover { background: #f1f5f9; }
			.sda-team-row.sda-cible { background: #fef3c7; }
			.sda-remp-tag { font-size: 11px; color: #b45309; }
			.sda-remp { flex: 1.4; min-width: 0; padding: 8px 10px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 13px; font-family: inherit; background: #fff; color: inherit; }
			.sda-back { margin-left: 8px; background: none; border: 1px solid #cbd5e1; border-radius: 14px; font-size: 11px; font-weight: 700; padding: 3px 10px; cursor: pointer; text-transform: none; letter-spacing: 0; color: inherit; font-family: inherit; }
			.sda-trace { font-size: 11px; color: #6b7280; margin: 8px 0 0; text-align: center; }
			/* 27/10/2026 : point « un autre entraîneur est disponible » ; mode « Équipe » du responsable */
			.sda-dot { width: 6px; height: 6px; border-radius: 50%; background: #0f70b7; margin-top: 3px; }
			.sda-cell.sda-alerte { background: #ffedd5; color: #9a3412; }
			.sda-vues { display: flex; gap: 6px; padding: 10px 12px 0; background: #fff; border: 1px solid #e2e8f0; border-top: none; border-bottom: none; }
			.sda-vue { flex: 1; padding: 7px 8px; border-radius: 8px; border: 1px solid #d1d5db; background: #fff; font-size: 12px; font-weight: 700; cursor: pointer; font-family: inherit; color: inherit; }
			.sda-vue.sda-active { background: #1e3a5f; border-color: #1e3a5f; color: #fff; }
			.sda-legende { grid-column: 1 / -1; font-size: 11px; color: #64748b; text-align: center; padding-top: 6px; }
			.sda-legende i { display: inline-block; width: 10px; height: 10px; border-radius: 3px; vertical-align: -1px; margin: 0 4px 0 10px; }

			/* Ambiance sombre de l'application entraîneur (onglet « Mes dispos ») — 01/10/2026.
			   Le nom est déjà dans l'en-tête de l'application : pas de bandeau ici. */
			#sp-dispo-app.sda-sombre { color: #fff; max-width: 560px; padding: 12px 12px 24px; }
			.sda-sombre .sda-header { display: none; }
			.sda-sombre .sda-nav { background: #1a1a1a; border: none; border-radius: 12px 12px 0 0; }
			.sda-sombre .sda-nav button { background: #262626; border: none; color: #fff; }
			.sda-sombre .sda-grid { background: #1a1a1a; border: none; }
			.sda-sombre .sda-dow { color: rgba(255,255,255,.35); }
			.sda-sombre .sda-cell { background: #262626; color: rgba(255,255,255,.85); }
			.sda-sombre .sda-cell.sda-empty { background: transparent; }
			.sda-sombre .sda-cell.sda-ok { background: rgba(22,163,74,.28); color: #86efac; }
			.sda-sombre .sda-cell.sda-ko { background: rgba(220,38,38,.28); color: #fca5a5; }
			.sda-sombre .sda-cell.sda-today { border-color: #0f70b7; }
			.sda-sombre .sda-cell-count { color: rgba(255,255,255,.45); }
			.sda-sombre .sda-panel { background: #1a1a1a; border: none; border-top: 1px solid rgba(255,255,255,.06); }
			.sda-sombre .sda-team-avatar { background: #333; color: #fff; }
			.sda-sombre .sda-me-label { color: rgba(255,255,255,.45); }
			.sda-sombre .sda-btn { background: #262626; border-color: #333; color: #fff; }
			.sda-sombre .sda-ar-btn { background: #262626; border-color: #333; color: #fff; }
			.sda-sombre .sda-ar-btn.sda-active { background: #0f70b7; border-color: #0f70b7; }
			.sda-sombre .sda-note { background: #262626; border-color: #333; color: #fff; }
			.sda-sombre .sda-note::placeholder { color: rgba(255,255,255,.35); }
			.sda-sombre .sda-hint, .sda-sombre .sda-nr-hint { color: rgba(255,255,255,.45); }
			.sda-sombre .sda-close { background: #333; border-color: #4b4b4b; color: #fff; }
			.sda-sombre .sda-team-click:hover { background: #262626; }
			.sda-sombre .sda-team-row.sda-cible { background: rgba(245,158,11,.18); }
			.sda-sombre .sda-remp-tag { color: #fbbf24; }
			.sda-sombre .sda-remp { background: #262626; border-color: #333; color: #fff; }
			.sda-sombre .sda-back { border-color: #4b4b4b; }
			.sda-sombre .sda-trace { color: rgba(255,255,255,.45); }
			.sda-sombre .sda-dot { background: #38bdf8; }
			.sda-sombre .sda-cell.sda-alerte { background: rgba(234,88,12,.32); color: #fdba74; }
			.sda-sombre .sda-vues { background: #1a1a1a; border: none; }
			.sda-sombre .sda-vue { background: #262626; border-color: #333; color: #fff; }
			.sda-sombre .sda-vue.sda-active { background: #0f70b7; border-color: #0f70b7; }
			.sda-sombre .sda-legende { color: rgba(255,255,255,.45); }
			</style>

			<div class="sda-header">
				<div class="sda-header-club"><?php echo $club; ?></div>
				<div class="sda-header-me">👋 <?php echo esc_html( $me->nom_public ?: $me->nom ); ?></div>
			</div>
			<div class="sda-nav">
				<button type="button" id="sda-prev">‹</button>
				<div class="sda-nav-title" id="sda-title">—</div>
				<button type="button" id="sda-next">›</button>
			</div>
			<div class="sda-vues" id="sda-vues" style="display:none">
				<button type="button" class="sda-vue" data-vue="perso" id="sda-vue-perso">👤 Mes dispos</button>
				<button type="button" class="sda-vue" data-vue="equipe">👥 Équipe</button>
			</div>
			<div class="sda-grid" id="sda-grid"></div>
			<div class="sda-panel" id="sda-panel">
				<p class="sda-hint">Touchez un jour pour voir ou déclarer une disponibilité.</p>
			</div>
		</div>

		<script>
		(function(){
			var root  = document.getElementById('sp-dispo-app');
			var token = root.getAttribute('data-token');
			var ajaxUrl = '<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>';

			var state = {
				year: new Date().getFullYear(),
				month: new Date().getMonth() + 1,
				me: null, trainers: [], dispos: {}, cloture: false,
				selected: null,
				peut_gerer: false, journal: {},
				cible: null, // responsable : entraîneur dont on modifie la dispo (null = soi-même)
				vue: 'perso', // responsable : 'perso' (dispos d'un entraîneur) ou 'equipe' (couverture des cours)
				cours: {}     // responsable : jours de cours du mois (AAAA-MM-JJ => true)
			};

			var MOIS = ['Janvier','Février','Mars','Avril','Mai','Juin','Juillet','Août','Septembre','Octobre','Novembre','Décembre'];
			var JOURS = ['Lun','Mar','Mer','Jeu','Ven','Sam','Dim'];

			function pad(n){ return n < 10 ? '0' + n : '' + n; }
			function todayStr(){ var d = new Date(); return d.getFullYear() + '-' + pad(d.getMonth()+1) + '-' + pad(d.getDate()); }

			function post(action, data, cb) {
				var body = new URLSearchParams(Object.assign({ action: action, token: token }, data));
				fetch(ajaxUrl, { method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded'}, body: body.toString() })
					.then(function(r){ return r.json(); })
					.then(function(res){ cb(res); })
					.catch(function(){ cb({ success: false }); });
			}

			function loadMonth() {
				document.getElementById('sda-title').textContent = MOIS[state.month-1] + ' ' + state.year;
				post('sp_cal_dispo_app_data', { year: state.year, month: state.month }, function(res){
					if (!res.success) {
						document.getElementById('sda-grid').innerHTML = '';
						document.getElementById('sda-panel').innerHTML = '<p class="sda-hint">⚠️ ' + (res.data || 'Erreur de chargement') + '</p>';
						return;
					}
					state.me       = res.data.me;
					state.trainers = res.data.trainers;
					state.dispos   = res.data.dispos;
					state.cloture  = !!res.data.cloture; // mois clôturé : IK payées, plus de modification ici
					state.peut_gerer = !!res.data.peut_gerer;
					state.journal  = res.data.journal || {};
					state.cours    = {};
					(res.data.cours || []).forEach(function(c){ state.cours[c] = true; });
					if (!state.peut_gerer || state.cloture) state.cible = null;
					if (!state.peut_gerer) state.vue = 'perso';
					state.selected = null;
					renderVues();
					renderGrid();
					renderPanel();
				});
			}

			/** Boutons « Mes dispos » / « Équipe » : responsable uniquement (27/10/2026). */
			function renderVues() {
				var bar = document.getElementById('sda-vues');
				bar.style.display = state.peut_gerer ? 'flex' : 'none';
				if (!state.peut_gerer) return;
				document.getElementById('sda-vue-perso').textContent = '👤 ' + (state.cible ? nomDe(state.cible) : 'Mes dispos');
				[].forEach.call(bar.querySelectorAll('.sda-vue'), function(b){
					b.classList.toggle('sda-active', b.getAttribute('data-vue') === state.vue);
				});
			}
			[].forEach.call(document.querySelectorAll('#sda-vues .sda-vue'), function(b){
				b.addEventListener('click', function(){
					state.vue = this.getAttribute('data-vue');
					renderVues();
					renderGrid();
					if (!state.selected) renderPanel();
				});
			});

			function renderGrid() {
				var grid = document.getElementById('sda-grid');
				grid.innerHTML = '';
				JOURS.forEach(function(j){
					var el = document.createElement('div');
					el.className = 'sda-dow'; el.textContent = j;
					grid.appendChild(el);
				});

				var first = new Date(state.year, state.month - 1, 1);
				var startOffset = (first.getDay() + 6) % 7; // lundi = 0
				var daysInMonth = new Date(state.year, state.month, 0).getDate();

				for (var i = 0; i < startOffset; i++) {
					var empty = document.createElement('div');
					empty.className = 'sda-cell sda-empty';
					grid.appendChild(empty);
				}

				// Couleurs des cases : ses propres dispos, ou celles de l'entraîneur choisi par le responsable.
				// Mode « Équipe » (responsable, 27/10/2026) : couverture des jours de cours à la place — vert =
				// au moins un entraîneur disponible ou un remplaçant désigné, orange = cours sans personne ;
				// un jour sans cours (ou dont les cours sont annulés, ex. jour férié) reste sans couleur.
				// Point bleu (tous, hors mode Équipe) : un autre entraîneur est disponible ce jour-là.
				var gid = cibleId();
				var equipe = state.peut_gerer && state.vue === 'equipe';
				for (var d = 1; d <= daysInMonth; d++) {
					var ds = state.year + '-' + pad(state.month) + '-' + pad(d);
					var dayDispos = state.dispos[ds] || {};
					var mine = gid && dayDispos[gid] ? dayDispos[gid].disponible : null;

					var couvert = false, autres = false;
					state.trainers.forEach(function(t){
						var x = dayDispos[t.id];
						if (!x) return;
						if (x.disponible === 1) { couvert = true; if (t.id !== gid) autres = true; }
						else if (x.disponible === 0 && x.remplacant_id) couvert = true;
					});
					var coursDuJour = !!state.cours[ds];
					var alerte = equipe && coursDuJour && !couvert;
					var etat = equipe ? (coursDuJour ? (couvert ? ' sda-ok' : ' sda-alerte') : '') : (mine === 1 ? ' sda-ok' : mine === 0 ? ' sda-ko' : '');

					var cell = document.createElement('div');
					cell.className = 'sda-cell' + etat + (ds === todayStr() ? ' sda-today' : '') + (ds === state.selected ? ' sda-selected' : '');
					cell.setAttribute('data-date', ds);
					if (alerte) cell.title = 'Cours sans entraîneur disponible';

					cell.innerHTML = '<span>' + d + '</span>' + (!equipe && autres ? '<span class="sda-dot" title="Un autre entraîneur est disponible"></span>' : '');
					cell.addEventListener('click', function(){
						state.selected = this.getAttribute('data-date');
						renderGrid();
						renderPanel();
						montrerJour();
					});
					grid.appendChild(cell);
				}
				if (equipe) {
					var leg = document.createElement('div');
					leg.className = 'sda-legende';
					leg.innerHTML = '<i style="background:#22c55e"></i>couvert<i style="background:#f97316"></i>cours sans entraîneur';
					grid.appendChild(leg);
				}
			}

			function esc(s) {
				return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
			}
			function nomDe(id) {
				var n = '';
				state.trainers.forEach(function(t){ if (t.id === id) n = t.nom_public || t.nom; });
				return n;
			}
			/** Entraîneur dont la dispo est affichée / modifiée : soi-même, ou celui choisi par le responsable. */
			function cibleId() { return state.cible || (state.me ? state.me.id : null); }
			function maintenant() {
				var n = new Date();
				return todayStr() + ' ' + pad(n.getHours()) + ':' + pad(n.getMinutes()) + ':' + pad(n.getSeconds());
			}

			function statusIcon(dispo) {
				if (!dispo) return '<span style="color:#cbd5e1;">⏳</span>';
				if (dispo.disponible === 1) return '<span style="color:#16a34a;">✅' + (dispo.allers_retours === 2 ? ' ×2' : '') + '</span>';
				if (dispo.disponible === 0) return '<span style="color:#dc2626;">❌</span>'
					+ (dispo.remplacant_id ? ' <span class="sda-remp-tag">→ ' + esc(nomDe(dispo.remplacant_id)) + '</span>' : '');
				return '<span style="color:#cbd5e1;">⏳</span>';
			}

			/** « Modifié par … » : dernière modification faite par quelqu'un d'autre que l'entraîneur lui-même. */
			function trace(ds, tid) {
				var j = (state.journal[ds] || {})[tid];
				if (!j || j.par_id === tid) return '';
				var q = j.quand ? new Date(j.quand.replace(' ', 'T')) : null;
				var quand = q && !isNaN(q) ? ' le ' + q.toLocaleDateString('fr-FR', { day: 'numeric', month: 'numeric' }) + ' à ' + q.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }) : '';
				return '<p class="sda-trace">✎ Modifié par ' + esc(j.par) + (j.source === 'admin' ? ' (calendrier admin)' : '') + quand + '</p>';
			}

			// 04/12/2026 : le détail du jour s'affiche sous le calendrier ; sur téléphone il était hors de l'écran
			// et rien ne semblait se passer. On y descend (le moins possible : « nearest », la page de l'application
			// qui contient ce cadre défile aussi) et la date clignote une fois. Pas de fenêtre par-dessus (iPhone).
			function montrerJour() {
				var panel = document.getElementById('sda-panel');
				if (!panel) return;
				var calme = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
				try { panel.scrollIntoView({ block: 'nearest' }); } catch (e) { panel.scrollIntoView(false); } // instantané : le défilement « fluide » ne part pas toujours (onglet en arrière-plan, anciens téléphones)
				var d = panel.querySelector('.sda-panel-date');
				if (d && !calme) { d.classList.remove('sda-flash'); void d.offsetWidth; d.classList.add('sda-flash'); }
			}

			function renderPanel() {
				var panel = document.getElementById('sda-panel');
				var cid = cibleId();
				var pourAutre = state.me && cid !== state.me.id;
				if (!state.selected) {
					panel.innerHTML = pourAutre
						? '<p class="sda-hint">Calendrier de <strong>' + esc(nomDe(cid)) + '</strong> : touchez un jour pour modifier sa disponibilité.<br><button type="button" class="sda-back" id="sda-back">↩ Revenir à mes dispos</button></p>'
						: '<p class="sda-hint">Touchez un jour pour voir ou déclarer une disponibilité.'
							+ (state.trainers.length > 1 && state.vue !== 'equipe' ? '<br><span class="sda-dot" style="display:inline-block;vertical-align:middle;margin:0 4px 0 0"></span>un autre entraîneur est disponible ce jour-là.' : '') + '</p>';
					var back0 = document.getElementById('sda-back');
					if (back0) back0.addEventListener('click', function(){ state.cible = null; renderVues(); renderGrid(); renderPanel(); });
					return;
				}
				var ds = state.selected;
				var dayDispos = state.dispos[ds] || {};
				var dObj = new Date(ds + 'T00:00:00');
				var dateLabel = dObj.toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' });
				var gerable = state.peut_gerer && !state.cloture; // responsable : touche un entraîneur pour modifier sa dispo

				var html = '<div class="sda-panel-date"><span>' + dateLabel + '</span><button type="button" class="sda-close" id="sda-close">✕ Fermer</button></div>';
				if (gerable) html += '<p class="sda-nr-hint" style="margin:0 0 6px">Touchez un entraîneur pour modifier sa disponibilité.</p>';

				state.trainers.forEach(function(t){
					var d = dayDispos[t.id];
					var isMe = state.me && t.id === state.me.id;
					html += '<div class="sda-team-row' + (gerable ? ' sda-team-click' : '') + (gerable && t.id === cid ? ' sda-cible' : '') + '"' + (gerable ? ' data-tid="' + t.id + '"' : '') + '>'
						+ '<span class="sda-team-avatar">' + esc((t.nom_public||t.nom).charAt(0).toUpperCase()) + '</span>'
						+ '<span>' + esc(t.nom_public||t.nom) + (isMe ? ' (vous)' : '') + '</span>'
						+ '<span class="sda-team-status">' + statusIcon(d) + '</span></div>';
				});

				var mine = dayDispos[cid] || null;
				var val  = mine ? mine.disponible : null; // 1 / 0 / null (neutre = non renseigné, comme ⬜ dans l'admin)
				var ar   = mine && mine.allers_retours === 2 ? 2 : 1;
				if (state.cloture) {
					// Mois clôturé : IK payées, lecture seule (le serveur refuse aussi l'enregistrement).
					html += '<div class="sda-me-label">Votre disponibilité</div>'
						+ '<p class="sda-nr-hint" style="font-size:13px">'
						+ (val === 1 ? '✅ Disponible' + (ar === 2 ? ' · 2 allers-retours' : '') : val === 0 ? '❌ Indisponible' : '⬜ Pas de réponse')
						+ '</p><p class="sda-hint">🔒 Mois clôturé : les indemnités sont déjà payées. Pour une correction, adressez-vous au bureau.</p>';
					panel.innerHTML = html;
					document.getElementById('sda-close').addEventListener('click', function(){
						state.selected = null; renderGrid(); renderPanel();
						if (root.scrollIntoView) root.scrollIntoView({ block: 'start', behavior: 'smooth' });
					});
					return;
				}
				// Remplaçant (responsable, entraîneur indisponible) : les entraîneurs disponibles ce jour d'abord.
				var rempHtml = '';
				if (state.peut_gerer && val === 0) {
					var rang = function(t){ var d = dayDispos[t.id]; return d && d.disponible === 1 ? 0 : (d && d.disponible === 0 ? 2 : 1); };
					var choix = state.trainers.filter(function(t){ return t.id !== cid; }).sort(function(a, b){ return rang(a) - rang(b); });
					rempHtml = '<div class="sda-ar"><span>Remplaçant</span><select class="sda-remp" id="sda-remp"><option value="0">— Aucun —</option>';
					choix.forEach(function(t){
						var r = rang(t);
						rempHtml += '<option value="' + t.id + '"' + (mine && mine.remplacant_id === t.id ? ' selected' : '') + '>'
							+ esc(t.nom_public || t.nom) + (r === 0 ? ' ✅' : r === 2 ? ' ❌' : '') + '</option>';
					});
					rempHtml += '</select></div><p class="sda-nr-hint">✅ = déjà disponible ce jour. Le remplaçant choisi est prévenu par mail.</p>';
				}

				html += '<div class="sda-me-label">' + (pourAutre ? 'Disponibilité de ' + esc(nomDe(cid)) + '<button type="button" class="sda-back" id="sda-back">↩ Moi</button>' : 'Votre disponibilité') + '</div>'
					+ '<div class="sda-btns">'
					+ '<button type="button" class="sda-btn sda-btn-ok' + (val === 1 ? ' sda-active' : '') + '" data-val="1">✅<span>Disponible</span></button>'
					+ '<button type="button" class="sda-btn sda-btn-nr' + (val === null ? ' sda-active' : '') + '" data-val="">⬜<span>Neutre</span></button>'
					+ '<button type="button" class="sda-btn sda-btn-ko' + (val === 0 ? ' sda-active' : '') + '" data-val="0">❌<span>Indisponible</span></button>'
					+ '</div>'
					+ '<p class="sda-nr-hint">' + (val === null ? (pourAutre ? 'Neutre : pas de réponse enregistrée.' : 'Neutre : pas de réponse, mais vous pouvez être sollicité si besoin.') : '') + '</p>'
					// Deux interventions trop éloignées dans la journée → deux allers-retours (comptés en IK).
					+ (val === 1 ? '<div class="sda-ar"><span>Allers-retours dans la journée</span>'
						+ '<button type="button" class="sda-ar-btn' + (ar === 1 ? ' sda-active' : '') + '" data-ar="1">1</button>'
						+ '<button type="button" class="sda-ar-btn' + (ar === 2 ? ' sda-active' : '') + '" data-ar="2">2</button></div>'
						+ '<p class="sda-nr-hint">' + (ar === 2 ? 'Deux trajets aller-retour ce jour-là (interventions trop éloignées) : comptés tous les deux en IK.' : 'Choisissez 2 si vos deux interventions sont trop éloignées pour rester sur place.') + '</p>' : '')
					+ rempHtml
					+ (val === null ? '' : '<textarea class="sda-note" id="sda-note" rows="2" placeholder="Note (facultatif)">' + esc(mine && mine.note ? mine.note : '') + '</textarea>')
					+ trace(ds, cid)
					+ '<div class="sda-saved" id="sda-saved"></div>';

				panel.innerHTML = html;

				// Enregistrement : l'écran est mis à jour tout de suite, et les envois partent l'un
				// après l'autre dans l'ordre des gestes. Avant, quitter la note (enregistrement de
				// l'ancien état) et toucher « Indisponible » partaient en même temps : l'ancien état
				// pouvait arriver en dernier et l'emporter (retour terrain du 01/10/2026).
				// allers : 1 ou 2 ; non précisé = garder la valeur en cours (le serveur fait de même).
				// remp : id du remplaçant (0 = aucun) ; non précisé = garder celui déjà désigné.
				function save(disponible, rerender, allers, remp) {
					var noteEl = document.getElementById('sda-note');
					var actuel = (state.dispos[ds] || {})[cid] || {};
					var note   = disponible === null ? '' : (noteEl ? noteEl.value : actuel.note || '');
					var a      = disponible === 1 ? (allers || (actuel.allers_retours === 2 ? 2 : 1)) : 1;
					var r      = disponible === 0 ? (remp !== undefined ? (remp || null) : (actuel.remplacant_id || null)) : null;
					if (!state.dispos[ds]) state.dispos[ds] = {};
					if (disponible === null) delete state.dispos[ds][cid];
					else state.dispos[ds][cid] = { disponible: disponible, note: note, allers_retours: a, remplacant_id: r };
					if (!state.journal[ds]) state.journal[ds] = {};
					state.journal[ds][cid] = { par_id: state.me.id, par: state.me.nom_public, source: 'appli', quand: maintenant() };
					renderGrid();
					if (rerender) renderPanel();
					queue(ds, cid, disponible, note, allers || '', remp);
				}

				[].forEach.call(panel.querySelectorAll('.sda-team-click'), function(row){
					row.addEventListener('click', function(){
						var tid = parseInt(this.getAttribute('data-tid'), 10);
						state.cible = tid === state.me.id ? null : tid;
						state.vue = 'perso'; // choisir un entraîneur montre son calendrier
						renderVues();
						renderGrid();
						renderPanel();
					});
				});
				var back = document.getElementById('sda-back');
				if (back) back.addEventListener('click', function(){ state.cible = null; renderVues(); renderGrid(); renderPanel(); });
				var rempEl = document.getElementById('sda-remp');
				if (rempEl) rempEl.addEventListener('change', function(){ save(0, true, undefined, parseInt(this.value, 10) || 0); });

				[].forEach.call(panel.querySelectorAll('.sda-btn'), function(b){
					b.addEventListener('click', function(){
						var v = this.getAttribute('data-val');
						save(v === '' ? null : parseInt(v, 10), true);
					});
				});
				[].forEach.call(panel.querySelectorAll('.sda-ar-btn'), function(b){
					b.addEventListener('click', function(){
						save(1, true, parseInt(this.getAttribute('data-ar'), 10));
					});
				});
				// Refermer le jour et revenir au calendrier
				document.getElementById('sda-close').addEventListener('click', function(){
					state.selected = null;
					renderGrid();
					renderPanel();
					if (root.scrollIntoView) root.scrollIntoView({ block: 'start', behavior: 'smooth' });
				});
				var noteEl = document.getElementById('sda-note');
				if (noteEl) noteEl.addEventListener('blur', function(){
					var mine2 = (state.dispos[ds] || {})[cid];
					if (mine2 && this.value !== (mine2.note || '')) save(mine2.disponible, false);
				});
			}

			// File d'envoi : une requête à la fois, dans l'ordre.
			var file = Promise.resolve();
			function queue(ds, tid, disponible, note, allers, remp) {
				var data = { date: ds, trainer_id: tid, disponible: disponible === null ? '' : disponible, note: note, allers_retours: allers || '' };
				if (remp !== undefined) data.remplacant_id = remp;
				file = file.then(function(){
					return new Promise(function(fin){
						post('sp_cal_dispo_app_save', data, function(res){
							var saved = document.getElementById('sda-saved');
							if (saved) {
								saved.textContent = res.success ? '✓ Enregistré' : '⚠️ ' + (typeof res.data === 'string' ? res.data : 'Erreur — réessayez');
								saved.style.color = res.success ? '' : '#dc2626';
								setTimeout(function(){ if (saved) saved.textContent = ''; }, 2000);
							}
							if (!res.success) loadMonth(); // revenir à l'état réellement enregistré
							fin();
						});
					});
				});
			}

			document.getElementById('sda-prev').addEventListener('click', function(){
				state.month--; if (state.month < 1) { state.month = 12; state.year--; }
				loadMonth();
			});
			document.getElementById('sda-next').addEventListener('click', function(){
				state.month++; if (state.month > 12) { state.month = 1; state.year++; }
				loadMonth();
			});

			loadMonth();
		})();
		</script>
		<?php
		return ob_get_clean();
	}
}
