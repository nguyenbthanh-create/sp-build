<?php
/**
 * Commandes groupées de matériel (30/12/2026) : protections avant une compétition, à la place du
 * formulaire Google.
 *
 * Déroulement : le bureau crée une commande (articles du catalogue, date limite), choisit les
 * personnes, ouvre les réponses et envoie les liens. Chaque famille répond sur une page personnelle
 * (?sp_commande=CLÉ), déjà remplie avec les mesures de la fiche. Le bureau suit les réponses et
 * sort le bon fournisseur (quantités par référence et taille).
 *
 * - Catalogue réglable (option OPT_CATALOGUE). Une commande garde SA copie des articles : changer un
 *   prix dans le catalogue ne touche une commande que si on enregistre à nouveau ses réglages.
 * - Aucun total stocké : tout est recalculé à partir des choix et des articles de la commande.
 * - Une correction de taille / poids / pointure met à jour la fiche (SP_Cal_Dobok::enregistrer_mesures).
 *   Longueur de main, tour de tête et matériel déjà possédé sont gardés dans t_f() pour la fois suivante.
 * - Taille hors du tableau (moins de 130 cm, pointure 33…) : « à voir avec le club », jamais une
 *   taille choisie d'office.
 * - Paiement et distribution : pas encore gérés ici.
 *
 * @package SP_Build
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class SP_Cal_Commandes {

	private static ?self $instance = null;
	private $db;

	const PAGE           = 'sp-cal-commandes';
	const SCHEMA_VERSION = '1';
	const CAP            = SP_Cal_Roles::CAP_GESTION_ADHESIONS;
	const OPT_CATALOGUE  = 'sp_cmd_catalogue';
	const VOIR           = '__voir'; // taille à voir avec le club
	const SANS           = '__non';  // ne souhaite pas en commander
	const ILLISIBLE      = 'Autre taille ou taille illisible';

	const STATUTS = [
		'preparation' => 'En préparation',
		'ouverte'     => 'Réponses ouvertes',
		'close'       => 'Terminée',
	];

	const ETATS = [
		'ok'      => 'J\'en ai déjà',
		'changer' => 'À changer',
		'absent'  => 'Je n\'en ai pas',
	];

	const MESURES = [
		''         => 'Aucune mesure',
		'pointure' => 'Pointure',
		'taille'   => 'Taille du pratiquant (cm)',
		'main'     => 'Longueur de la main (cm)',
		'tete'     => 'Tour de tête (cm)',
	];

	const COMPETITION = 'Obligatoire en compétition';

	const TEXTE_TARIFS = 'Tarifs indicatifs : les prix pourront être légèrement revus à la baisse ou à la hausse, selon le retour du fournisseur sur les quantités commandées.';
	const TEXTE_PASSEPORT = 'Le passeport sportif (25 €) est obligatoire pour la pratique du taekwondo en compétition. Merci de vous rapprocher d\'Ingrid pour le commander. La somme payée est intégralement reversée à la Ligue de Taekwondo Occitanie.';

	public static function get_instance( $db = null ): self {
		if ( self::$instance === null ) self::$instance = new self( $db );
		return self::$instance;
	}

	private function __construct( $db = null ) {
		$this->db = $db;
		SP_Cal_Schema::enregistrer( 'Commandes groupées', [ $this, 'maybe_create_tables' ] );
		add_action( 'admin_menu', [ $this, 'register_menu' ], 20 );
		add_action( 'admin_post_sp_commande', [ $this, 'handle' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'medias' ] );
		add_action( 'template_redirect', [ $this, 'maybe_render_page' ], 1 );
		add_action( 'sp_cal_fiche_membre_apres_grade', [ $this, 'render_bloc_adherent' ], 6 );
	}

	// ══════════════════════════════════════════════════════════════
	// SCHÉMA
	// ══════════════════════════════════════════════════════════════

	private static function t(): string   { global $wpdb; return $wpdb->prefix . 'sp_cal_cmd'; }
	private static function t_p(): string { global $wpdb; return $wpdb->prefix . 'sp_cal_cmd_personnes'; }
	private static function t_f(): string { global $wpdb; return $wpdb->prefix . 'sp_cal_cmd_fiches'; }

	private function table_eleves(): string {
		global $wpdb;
		return $this->db ? $this->db->table_eleves() : $wpdb->prefix . 'sp_cal_eleves';
	}

	private static function pret(): bool {
		return get_option( 'sp_cmd_schema_version' ) === self::SCHEMA_VERSION;
	}

	public function maybe_create_tables(): void {
		if ( self::pret() ) return;
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( 'CREATE TABLE ' . self::t() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			titre varchar(150) NOT NULL DEFAULT '',
			statut varchar(12) NOT NULL DEFAULT 'preparation',
			limite datetime NOT NULL,
			message text NULL,
			articles longtext NULL,
			passeport tinyint(1) NOT NULL DEFAULT 1,
			passeport_texte text NULL,
			passeport_mails varchar(500) NOT NULL DEFAULT '',
			journal longtext NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id)
		) $charset;" );

		dbDelta( 'CREATE TABLE ' . self::t_p() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			commande_id bigint(20) unsigned NOT NULL,
			eleve_id bigint(20) unsigned NOT NULL,
			cle char(32) NOT NULL,
			choix longtext NULL,
			passeport varchar(5) NOT NULL DEFAULT '',
			invite_le datetime DEFAULT NULL,
			relance_le datetime DEFAULT NULL,
			repondu_le datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY cle (cle),
			UNIQUE KEY personne (commande_id,eleve_id)
		) $charset;" );

		dbDelta( 'CREATE TABLE ' . self::t_f() . " (
			eleve_id bigint(20) unsigned NOT NULL,
			main_cm varchar(10) NOT NULL DEFAULT '',
			tete_cm varchar(10) NOT NULL DEFAULT '',
			materiel longtext NULL,
			maj_le datetime DEFAULT NULL,
			PRIMARY KEY  (eleve_id)
		) $charset;" );

		foreach ( [ self::t(), self::t_p(), self::t_f() ] as $t ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
				throw new \RuntimeException( 'table des commandes groupées non créée' );
			}
		}
		update_option( 'sp_cmd_schema_version', self::SCHEMA_VERSION );
	}

	// ══════════════════════════════════════════════════════════════
	// CATALOGUE ET CALCULS (fonctions pures, testées dans outils/tests/CommandesTest.php)
	// ══════════════════════════════════════════════════════════════

	/** Catalogue de départ : tarifs et guide des tailles du club (30/12/2026). */
	public static function catalogue_defaut(): array {
		$pieds = "XXS : 35\nXS : 36-37\nS : 38\nM : 39-40\nL : 41\nXL : 42-43\nXXL : 44\nXXXL : 45-46\nXXXXL : 47-48";
		$corps = "XS : 130-139\nS : 140-159\nM : 160-169\nL : 170-189\nXL : 190+";
		$l = [
			[ 'pitaines-electroniques', 'Pitaines électroniques', 45, 'EPRO 29039', self::COMPETITION, 'pointure', "XXXS : 34\n" . $pieds, '', [ 'pitaines-electroniques' ] ],
			[ 'pitaines-classiques', 'Pitaines classiques', 21, 'PRO 15944', 'Recommandées pour l\'entraînement', 'pointure', $pieds, '', [ 'pitaines-classiques' ] ],
			[ 'protege-tibias', 'Protège-tibias', 15, 'PR 1571', self::COMPETITION, 'taille', $corps, '', [ 'tibias' ] ],
			[ 'protege-avant-bras', 'Protège-avant-bras', 15, 'PR 1573', self::COMPETITION, 'taille', $corps, '', [ 'avant-bras' ] ],
			[ 'coquille', 'Coquille', 11, '', self::COMPETITION, 'taille', $corps, "Homme : PR 1561\nFemme : PR 2066", [ 'coquille-homme', 'coquille-femme' ] ],
			[ 'mitaines', 'Mitaines', 20, 'PRO 15943', self::COMPETITION, 'main', "XS : 16\nS : 17\nM : 18\nL : 19\nXL : 20\nXXL : 21", '', [ 'mitaines' ] ],
			[ 'casque', 'Casque', 23, 'PR 2055', self::COMPETITION, 'tete', "XS : 51-53\nS : 53-56\nM : 56-58\nL : 58-61\nXL : 61+", '', [ 'casque' ] ],
			[ 'protege-dents', 'Protège-dents', 5, '', self::COMPETITION, '', "Junior\nSenior", '', [ 'protege-dents' ] ],
		];
		$out = [];
		foreach ( $l as [ $cle, $titre, $prix, $ref, $mention, $mesure, $tailles, $modeles, $images ] ) {
			$out[ $cle ] = [
				'titre' => $titre, 'prix' => (float) $prix, 'ref' => $ref, 'mention' => $mention, 'mesure' => $mesure,
				'tailles' => self::lire_tailles( $tailles ), 'modeles' => self::lire_modeles( $modeles ),
				'images' => array_map( static function ( $i ) { return 'assets/commandes/' . $i . '.jpg'; }, $images ),
			];
		}
		return $out;
	}

	/** « XS : 130-139 », « XL : 190+ », « M : 18 », « Junior » (une par ligne) → [ [nom, min, max] ]. */
	public static function lire_tailles( string $texte ): array {
		$out = [];
		foreach ( preg_split( '/\R/', $texte ) as $l ) {
			[ $nom, $bornes ] = array_map( 'trim', explode( ':', $l, 2 ) + [ 1 => '' ] );
			if ( $nom === '' ) continue;
			$min = $max = null;
			if ( preg_match( '/^(\d+(?:[.,]\d+)?)\s*(?:(\+)|[-–à]\s*(\d+(?:[.,]\d+)?))?/u', $bornes, $m ) ) {
				$min = (float) str_replace( ',', '.', $m[1] );
				$max = ! empty( $m[2] ) ? null : (float) str_replace( ',', '.', $m[3] ?? $m[1] );
			}
			$out[ $nom ] = [ $nom, $min, $max ];
		}
		return array_values( $out );
	}

	public static function ecrire_tailles( array $tailles ): string {
		return implode( "\n", array_map( static function ( $t ) { $b = self::bornes( $t, false ); return $t[0] . ( $b !== '' ? ' : ' . $b : '' ); }, $tailles ) );
	}

	/** « 130-139 », « 190+ » (catalogue) ou « 190 et + » (affichage). */
	private static function bornes( array $t, bool $affiche = true ): string {
		if ( $t[1] === null ) return '';
		$n = static function ( $v ) { return str_replace( '.', ',', (string) (float) $v ); };
		if ( $t[2] === null ) return $n( $t[1] ) . ( $affiche ? ' et +' : '+' );
		return $n( $t[1] ) . ( (float) $t[1] === (float) $t[2] ? '' : '-' . $n( $t[2] ) );
	}

	/** « Homme : PR 1561 » (une par ligne) → [ [nom, réf] ]. */
	public static function lire_modeles( string $texte ): array {
		$out = [];
		foreach ( preg_split( '/\R/', $texte ) as $l ) {
			[ $nom, $ref ] = array_map( 'trim', explode( ':', $l, 2 ) + [ 1 => '' ] );
			if ( $nom !== '' ) $out[ $nom ] = [ $nom, $ref ];
		}
		return array_values( $out );
	}

	/**
	 * Taille conseillée : la première qui va jusqu'à la mesure. '' si pas de mesure ou article sans
	 * tableau, VOIR si la mesure sort du tableau. Même règle en JavaScript sur la page famille.
	 */
	public static function conseil( array $tailles, ?float $v ): string {
		if ( $v === null || $v <= 0 || ! $tailles || $tailles[0][1] === null ) return '';
		if ( $v < $tailles[0][1] ) return self::VOIR;
		foreach ( $tailles as $t ) if ( $t[1] !== null && ( $t[2] === null || $v <= $t[2] ) ) return $t[0];
		return self::VOIR;
	}

	/**
	 * Articles rangés par guide des tailles : ceux qui ont la même mesure et le même tableau (ou une
	 * partie, comme les pitaines classiques qui commencent au XXS) partagent le tableau le plus long.
	 *
	 * @return array[] [ [ 'mesure', 'tailles', 'cles' ] ]
	 */
	public static function guides( array $articles ): array {
		$out    = [];
		$inclus = static function ( array $petit, array $grand ): bool {
			foreach ( $petit as $t ) if ( ! in_array( $t, $grand, false ) ) return false;
			return true;
		};
		foreach ( $articles as $cle => $a ) {
			foreach ( $a['mesure'] === '' ? [] : $out as $i => $g ) {
				if ( $g['mesure'] !== $a['mesure'] ) continue;
				if ( $inclus( $g['tailles'], $a['tailles'] ) ) $out[ $i ]['tailles'] = $a['tailles'];
				elseif ( ! $inclus( $a['tailles'], $g['tailles'] ) ) continue;
				$out[ $i ]['cles'][] = $cle;
				continue 2;
			}
			$out[] = [ 'mesure' => $a['mesure'], 'tailles' => $a['tailles'], 'cles' => [ $cle ] ];
		}
		return $out;
	}

	/** Ce qui est commandé dans des choix : [ cle => [taille, modèle, prix] ]. */
	public static function commande_de( array $articles, array $choix ): array {
		$out = [];
		foreach ( $articles as $cle => $a ) {
			$c = $choix[ $cle ] ?? null;
			if ( ! $c || ! in_array( $c['etat'] ?? '', [ 'changer', 'absent' ], true ) ) continue;
			$t = (string) ( $c['taille'] ?? '' );
			if ( $t === '' || $t === self::SANS ) continue;
			$out[ $cle ] = [ $t, (string) ( $c['modele'] ?? '' ), (float) $a['prix'] ];
		}
		return $out;
	}

	public static function total( array $articles, array $choix ): float {
		return (float) array_sum( array_column( self::commande_de( $articles, $choix ), 2 ) );
	}

	/**
	 * Bon fournisseur : une ligne par article, modèle et taille, dans l'ordre du catalogue ; les tailles
	 * à voir en dernier avec les noms.
	 *
	 * @param array[] $reponses [ [ nom, choix ] ]
	 */
	public static function bon( array $articles, array $reponses ): array {
		$lignes = [];
		foreach ( $reponses as [ $nom, $choix ] ) {
			foreach ( self::commande_de( $articles, $choix ) as $cle => [ $t, $mod, $prix ] ) {
				$a   = $articles[ $cle ];
				$ref = $a['ref'];
				foreach ( $a['modeles'] as $m ) if ( $m[0] === $mod ) $ref = $m[1] ?: $ref;
				$rm  = array_search( $mod, array_column( $a['modeles'], 0 ), true );
				$rt  = $t === self::VOIR ? 999 : array_search( $t, array_column( $a['tailles'], 0 ), true );
				$k   = sprintf( '%03d|%02d|%03d|%s', array_search( $cle, array_keys( $articles ), true ), $rm === false ? 0 : $rm, $rt === false ? 998 : $rt, $t );
				$lignes[ $k ] = $lignes[ $k ] ?? [ 'article' => $a['titre'], 'modele' => $mod, 'ref' => $ref, 'taille' => $t, 'nb' => 0, 'prix' => $prix, 'noms' => [] ];
				$lignes[ $k ]['nb']++;
				$lignes[ $k ]['noms'][] = $nom;
			}
		}
		ksort( $lignes );
		return array_values( $lignes );
	}

	/**
	 * Réponse envoyée par la famille → choix nettoyés et erreurs, article par article.
	 *
	 * @return array{0:array,1:array<string,string>}
	 */
	public static function lire_choix( array $articles, array $post ): array {
		$choix = [];
		$err   = [];
		foreach ( $articles as $cle => $a ) {
			$p    = (array) ( $post[ $cle ] ?? [] );
			$etat = (string) ( $p['etat'] ?? '' );
			if ( ! isset( self::ETATS[ $etat ] ) ) {
				$err[ $cle ] = 'Choisissez une réponse.';
				continue;
			}
			$c = [ 'etat' => $etat ];
			if ( $etat !== 'ok' ) {
				$noms = array_column( $a['tailles'], 0 );
				$t    = (string) ( $p['taille'] ?? '' );
				if ( in_array( $t, array_merge( $noms, [ self::VOIR, self::SANS ] ), true ) ) $c['taille'] = $t;
				else $err[ $cle ] = 'Choisissez une taille.';
				if ( $a['modeles'] && $t !== self::SANS ) {
					$m = (string) ( $p['modele'] ?? '' );
					if ( in_array( $m, array_column( $a['modeles'], 0 ), true ) ) $c['modele'] = $m;
					else $err[ $cle ] = 'Choisissez le modèle.';
				}
				if ( $etat === 'changer' ) {
					$act = (string) ( $p['actuelle'] ?? '' );
					if ( in_array( $act, array_merge( $noms, [ self::ILLISIBLE ] ), true ) ) $c['actuelle'] = $act;
					else $err[ $cle ] = 'Indiquez la taille actuelle.';
				}
			}
			$choix[ $cle ] = $c;
		}
		return [ $choix, $err ];
	}

	/** Mesure saisie : '' si vide, null si hors limites, sinon le nombre en texte (38 ou 38.5). */
	public static function nombre( $brut, float $min, float $max ): ?string {
		$v = str_replace( ',', '.', trim( (string) $brut ) );
		if ( $v === '' ) return '';
		if ( ! is_numeric( $v ) || (float) $v < $min || (float) $v > $max ) return null;
		return (string) ( round( (float) $v * 10 ) / 10 );
	}

	private static function euros( float $v ): string {
		return number_format( $v, 2, ',', ' ' ) . ' €';
	}

	private static function nom_taille( string $t ): string {
		return [ self::VOIR => 'Taille à voir avec le club', self::SANS => 'Ne souhaite pas en commander' ][ $t ] ?? $t;
	}

	// ══════════════════════════════════════════════════════════════
	// LECTURE
	// ══════════════════════════════════════════════════════════════

	private static function maintenant(): string { return (string) current_time( 'mysql' ); }

	private static function catalogue(): array {
		$c = get_option( self::OPT_CATALOGUE );
		return is_array( $c ) && $c ? $c : self::catalogue_defaut();
	}

	private static function image( string $i ): string {
		return strpos( $i, 'assets/' ) === 0 ? SP_CAL_PRO_URL . $i : $i;
	}

	private function commande( int $id ) {
		global $wpdb;
		$c = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE id = %d', $id ) );
		if ( $c ) {
			$c->id       = (int) $c->id;
			$c->articles = json_decode( (string) $c->articles, true ) ?: [];
		}
		return $c;
	}

	private static function ouverte( $c ): bool {
		return $c->statut === 'ouverte' && $c->limite > self::maintenant();
	}

	/** @return array<int,object> personnes d'une commande, triées par nom, avec leur fiche */
	private function personnes( int $commande, int $seul = 0 ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t_p() . ' WHERE commande_id = %d' . ( $seul ? ' AND id = ' . $seul : '' ), $commande ) );
		if ( ! $rows ) return [];
		$ids    = implode( ',', array_map( static function ( $r ) { return (int) $r->eleve_id; }, $rows ) );
		$fiches = [];
		$plus   = [];
		foreach ( (array) $wpdb->get_results( "SELECT * FROM {$this->table_eleves()} WHERE id IN ($ids)" ) as $f ) $fiches[ (int) $f->id ] = $f;
		foreach ( (array) $wpdb->get_results( 'SELECT * FROM ' . self::t_f() . " WHERE eleve_id IN ($ids)" ) as $f ) $plus[ (int) $f->eleve_id ] = $f;
		$out = [];
		foreach ( $rows as $r ) {
			$f          = $fiches[ (int) $r->eleve_id ] ?? null;
			$x          = $plus[ (int) $r->eleve_id ] ?? null;
			$r->id      = (int) $r->id;
			$r->fiche   = $f;
			$r->actif   = $f && (int) $f->actif === 1;
			$r->nom     = $f ? mb_strtoupper( (string) $f->nom ) . ' ' . $f->prenom : 'Fiche supprimée';
			$r->prenom  = $f ? (string) $f->prenom : '';
			$r->email   = $f ? (string) SpCalPro_DB::cle_famille( $f ) : '';
			if ( ! is_email( $r->email ) ) $r->email = '';
			$r->choix   = json_decode( (string) $r->choix, true ) ?: [];
			$r->main    = $x ? (string) $x->main_cm : '';
			$r->tete    = $x ? (string) $x->tete_cm : '';
			$r->materiel = $x ? ( json_decode( (string) $x->materiel, true ) ?: [] ) : [];
			$out[ $r->id ] = $r;
		}
		uasort( $out, static function ( $a, $b ) { return strcoll( mb_strtolower( $a->nom ), mb_strtolower( $b->nom ) ); } );
		return $out;
	}

	private static function mesure( object $p, string $quoi ): ?float {
		if ( ! $p->fiche ) return null;
		if ( $quoi === 'taille' ) return SP_Cal_Dobok::parse_cm( $p->fiche->taille_cm ?? '' );
		$v = [ 'pointure' => $p->fiche->pointure ?? '', 'main' => $p->main, 'tete' => $p->tete ][ $quoi ] ?? '';
		return preg_match( '/\d+(?:[.,]\d+)?/', (string) $v, $m ) ? (float) str_replace( ',', '.', $m[0] ) : null;
	}

	/** Passeport déjà connu du club : numéro sur la fiche, ou document déposé. */
	private static function passeport_connu( $f ): bool {
		if ( ! $f ) return false;
		if ( trim( (string) ( $f->num_passeport ?? '' ) ) !== '' ) return true;
		$x = json_decode( (string) ( $f->extra_data ?? '' ), true );
		return ! empty( $x['documents']['passeport_fftda'] );
	}

	private static function lien( object $p ): string {
		return add_query_arg( 'sp_commande', $p->cle, home_url( '/' ) );
	}

	private static function fr( ?string $mysql ): string {
		return $mysql ? mysql2date( 'd/m/Y à H\hi', $mysql ) : '';
	}

	private function journaliser( int $id, string $texte ): void {
		global $wpdb;
		$j   = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT journal FROM ' . self::t() . ' WHERE id = %d', $id ) ), true ) ?: [];
		$j[] = [ self::maintenant(), wp_get_current_user()->display_name, $texte ];
		$wpdb->update( self::t(), [ 'journal' => wp_json_encode( array_slice( $j, -100 ), JSON_UNESCAPED_UNICODE ) ], [ 'id' => $id ] );
	}

	// ══════════════════════════════════════════════════════════════
	// E-MAILS
	// ══════════════════════════════════════════════════════════════

	private static function entetes(): array { return [ 'Content-Type: text/plain; charset=UTF-8' ]; }

	private static function club(): string { return wp_specialchars_decode( get_option( 'blogname', 'Club' ), ENT_QUOTES ); }

	/** Un seul message par adresse, un lien par personne. */
	private static function mails( object $c, array $parts, bool $rappel ): array {
		$par = [];
		foreach ( $parts as $p ) if ( $p->email !== '' ) $par[ $p->email ][] = $p;
		$lot = [];
		foreach ( $par as $email => $liste ) {
			$corps = "Bonjour,\n\n"
				. ( $rappel ? "Rappel : nous n'avons pas encore votre réponse pour la commande « {$c->titre} ».\n" : "Le club prépare une commande groupée de matériel : « {$c->titre} ».\n" )
				. ( trim( (string) $c->message ) !== '' ? "\n" . trim( $c->message ) . "\n" : '' )
				. "\nMerci de répondre avant le " . self::fr( $c->limite ) . ", même si vous n'avez besoin de rien.\n"
				. "La page est déjà remplie avec les mesures connues du club : vérifiez-les, puis indiquez le matériel à commander.\n\n";
			foreach ( $liste as $p ) $corps .= '➜ ' . $p->prenom . ' : ' . self::lien( $p ) . "\n";
			$corps .= "\nCe lien est personnel : ne le partagez pas.\n\n-- \n" . self::club();
			$lot[]  = [ $email, '[' . self::club() . '] ' . ( $rappel ? 'Rappel : ' : '' ) . $c->titre, $corps, self::entetes() ];
		}
		return $lot;
	}

	private static function bilan( array $r ): string {
		return $r['envoyes'] . ' e-mail(s) parti(s)' . ( $r['en_file'] ? ', ' . $r['en_file'] . ' en file d\'envoi' : '' )
			. ( $r['echecs'] ? ', échec pour : ' . implode( ', ', array_keys( $r['echecs'] ) ) : '' ) . '.';
	}

	private static function adresses( string $brut ): array {
		return array_values( array_unique( array_filter( array_map( 'trim', preg_split( '/[,;\s]+/', $brut ) ), 'is_email' ) ) );
	}

	private function alerte_passeport( object $c, object $p ): void {
		$lot = [];
		foreach ( self::adresses( (string) $c->passeport_mails ) as $a ) {
			$lot[] = [ $a, '[' . self::club() . '] Passeport sportif à commander : ' . $p->nom,
				$p->nom . " a indiqué ne pas avoir de passeport sportif (commande « {$c->titre} »).\nLa page lui a affiché la marche à suivre pour le commander.\n", self::entetes() ];
		}
		if ( $lot ) SP_Cal_Mail_Queue::envoyer_lot( $lot, 'Commande groupée : passeport' );
	}

	// ══════════════════════════════════════════════════════════════
	// BUREAU : ACTIONS
	// ══════════════════════════════════════════════════════════════

	public function register_menu(): void {
		add_submenu_page( 'sp-cal-pro', 'Commandes groupées', 'Commandes groupées', self::CAP, self::PAGE, [ $this, 'render_page' ] );
	}

	public function medias(): void {
		if ( ( $_GET['page'] ?? '' ) === self::PAGE && isset( $_GET['catalogue'] ) ) wp_enqueue_media();
	}

	private static function url( int $id = 0, string $plus = '' ): string {
		return add_query_arg( array_filter( [ 'page' => self::PAGE, 'commande' => $id ] ), admin_url( 'admin.php' ) ) . $plus;
	}

	private function retour( int $id, string $msg, bool $ok = true, string $plus = '' ): void {
		set_transient( 'sp_cmd_msg_' . get_current_user_id(), [ $ok, $msg ], 120 );
		wp_safe_redirect( self::url( $id, $plus ) );
		exit;
	}

	private static function texte( string $cle, int $max ): string {
		return mb_substr( sanitize_text_field( wp_unslash( $_POST[ $cle ] ?? '' ) ), 0, $max );
	}

	private static function zone( string $cle, int $max ): string {
		return mb_substr( sanitize_textarea_field( wp_unslash( $_POST[ $cle ] ?? '' ) ), 0, $max );
	}

	public function handle(): void {
		if ( ! current_user_can( self::CAP ) ) wp_die( 'Accès refusé.', 403 );
		$id = (int) ( $_POST['commande'] ?? 0 );
		check_admin_referer( 'sp_commande_' . $id );
		if ( ! self::pret() ) $this->retour( 0, 'Tables pas encore créées : rechargez la page.', false );
		$faire = sanitize_key( $_POST['faire'] ?? '' );
		if ( $faire === 'catalogue' ) $this->act_catalogue();
		if ( $faire === 'enregistrer' ) $this->act_enregistrer( $id );
		$c = $this->commande( $id );
		if ( ! $c ) $this->retour( 0, 'Commande introuvable.', false );
		$tous   = [ 'preparation', 'ouverte', 'close' ];
		$permis = [
			'ajouter'   => [ 'preparation', 'ouverte' ],
			'retirer'   => [ 'preparation', 'ouverte' ],
			'ouvrir'    => [ 'preparation', 'close' ],
			'clore'     => [ 'ouverte' ],
			'inviter'   => [ 'ouverte' ],
			'relancer'  => [ 'ouverte' ],
			'bon'       => $tous,
			'imprimer'  => $tous,
			'detail'    => $tous,
			'supprimer' => $tous,
		];
		if ( ! in_array( $c->statut, $permis[ $faire ] ?? [], true ) ) $this->retour( $id, 'Action impossible à cette étape.', false );
		$this->{ 'act_' . $faire }( $c );
	}

	private function act_catalogue(): void {
		$out = [];
		foreach ( (array) wp_unslash( $_POST['a'] ?? [] ) as $cle => $a ) {
			$titre = mb_substr( sanitize_text_field( $a['titre'] ?? '' ), 0, 80 );
			if ( $titre === '' ) continue; // titre vidé = article retiré
			$cle = preg_match( '/^nouveau/', (string) $cle ) ? sanitize_title( $titre ) : sanitize_key( $cle );
			for ( $base = $cle ?: 'article', $cle = $base, $i = 2; isset( $out[ $cle ] ); $i++ ) $cle = $base . '-' . $i;
			$prix    = self::nombre( str_replace( [ '€', ' ' ], '', (string) ( $a['prix'] ?? '' ) ), 0, 9999 );
			$centime = (float) str_replace( [ ',', '€', ' ' ], [ '.', '', '' ], (string) ( $a['prix'] ?? '' ) );
			if ( $prix === null || $prix === '' ) $this->retour( 0, 'Prix à corriger pour « ' . $titre . ' » : catalogue non enregistré.', false, '&catalogue=1' );
			$tailles = self::lire_tailles( sanitize_textarea_field( $a['tailles'] ?? '' ) );
			if ( ! $tailles ) $this->retour( 0, 'Indiquez au moins une taille pour « ' . $titre . ' » (par exemple « Unique ») : catalogue non enregistré.', false, '&catalogue=1' );
			$images = [];
			foreach ( preg_split( '/\s+/', trim( (string) ( $a['images'] ?? '' ) ) ) as $i ) {
				$i = preg_match( '#^assets/commandes/[a-z0-9-]+\.jpg$#', $i ) ? $i : esc_url_raw( $i );
				if ( $i !== '' ) $images[] = $i;
			}
			$out[ $cle ] = [
				'titre'   => $titre,
				'prix'    => round( $centime, 2 ),
				'ref'     => mb_substr( sanitize_text_field( $a['ref'] ?? '' ), 0, 60 ),
				'mention' => mb_substr( sanitize_text_field( $a['mention'] ?? '' ), 0, 80 ),
				'mesure'  => isset( self::MESURES[ $a['mesure'] ?? '' ] ) ? (string) $a['mesure'] : '',
				'tailles' => $tailles,
				'modeles' => self::lire_modeles( sanitize_textarea_field( $a['modeles'] ?? '' ) ),
				'images'  => array_slice( $images, 0, 3 ),
			];
		}
		if ( ! $out ) $this->retour( 0, 'Le catalogue ne peut pas être vide.', false, '&catalogue=1' );
		update_option( self::OPT_CATALOGUE, $out, false );
		$this->retour( 0, 'Catalogue enregistré (' . count( $out ) . ' articles). Pour l\'appliquer à une commande déjà créée, enregistrez à nouveau ses réglages.', true, '&catalogue=1' );
	}

	private function act_enregistrer( int $id ): void {
		global $wpdb;
		$c = $id ? $this->commande( $id ) : null;
		if ( $id && ( ! $c || $c->statut === 'close' ) ) $this->retour( $id, 'Commande terminée : rouvrez-la pour la modifier.', false );
		$limite = str_replace( 'T', ' ', self::texte( 'limite', 16 ) );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $limite ) ) $this->retour( $id, 'Date limite à saisir.', false, $id ? '' : '&nouvelle=1' );
		$articles = array_intersect_key( self::catalogue(), array_flip( array_map( 'sanitize_key', (array) ( $_POST['articles'] ?? [] ) ) ) );
		if ( ! $articles ) $this->retour( $id, 'Cochez au moins un article.', false, $id ? '' : '&nouvelle=1' );
		$d = [
			'titre'           => self::texte( 'titre', 150 ) ?: 'Commande de protections',
			'limite'          => $limite . ':00',
			'message'         => self::zone( 'message', 1500 ),
			'articles'        => wp_json_encode( $articles, JSON_UNESCAPED_UNICODE ),
			'passeport'       => empty( $_POST['passeport'] ) ? 0 : 1,
			'passeport_texte' => self::zone( 'passeport_texte', 1000 ),
			'passeport_mails' => mb_substr( implode( ', ', self::adresses( self::texte( 'passeport_mails', 500 ) ) ), 0, 500 ),
		];
		if ( $c ) {
			if ( $wpdb->update( self::t(), $d, [ 'id' => $id ] ) === false ) $this->retour( $id, 'Enregistrement impossible.', false );
		} else {
			$wpdb->insert( self::t(), $d + [ 'created_at' => self::maintenant() ] );
			$id = (int) $wpdb->insert_id;
			if ( ! $id ) $this->retour( 0, 'Enregistrement impossible.', false );
			// Mesures gardées d'adhérents dont la fiche a été supprimée depuis.
			$wpdb->query( 'DELETE FROM ' . self::t_f() . " WHERE eleve_id NOT IN ( SELECT id FROM {$this->table_eleves()} )" );
		}
		$this->retour( $id, 'Réglages enregistrés.' );
	}

	private function act_ajouter( object $c ): void {
		global $wpdb;
		$n = 0;
		foreach ( array_unique( array_map( 'intval', (array) ( $_POST['qui'] ?? [] ) ) ) as $e ) {
			if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$this->table_eleves()} WHERE id = %d AND actif = 1", $e ) ) ) continue;
			$n += (int) $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . self::t_p() . ' (commande_id, eleve_id, cle) VALUES (%d, %d, %s)', $c->id, $e, bin2hex( random_bytes( 16 ) ) ) );
		}
		$this->retour( $c->id, $n . ' personne(s) ajoutée(s). Aucun e-mail envoyé.', $n > 0 );
	}

	private function act_retirer( object $c ): void {
		global $wpdb;
		$p = $this->personnes( $c->id )[ (int) ( $_POST['n'] ?? 0 ) ] ?? null;
		if ( ! $p ) $this->retour( $c->id, 'Personne introuvable.', false );
		$wpdb->delete( self::t_p(), [ 'id' => $p->id ] );
		$this->journaliser( $c->id, $p->nom . ' retiré(e) de la liste' );
		$this->retour( $c->id, $p->nom . ' retiré(e) de la liste.' );
	}

	private function act_ouvrir( object $c ): void {
		global $wpdb;
		$wpdb->update( self::t(), [ 'statut' => 'ouverte' ], [ 'id' => $c->id ] );
		$this->journaliser( $c->id, 'Réponses ouvertes' );
		$this->retour( $c->id, 'Réponses ouvertes' . ( $c->limite <= self::maintenant() ? ', mais la date limite est passée : modifiez-la.' : ' : la commande apparaît dans l\'espace des personnes de la liste. Aucun e-mail envoyé.' ) );
	}

	private function act_clore( object $c ): void {
		global $wpdb;
		$wpdb->update( self::t(), [ 'statut' => 'close' ], [ 'id' => $c->id ] );
		$this->journaliser( $c->id, 'Commande terminée' );
		$this->retour( $c->id, 'Commande terminée : les réponses ne sont plus modifiables.' );
	}

	private function act_inviter( object $c ): void { $this->envoyer( $c, false ); }
	private function act_relancer( object $c ): void { $this->envoyer( $c, true ); }

	private function envoyer( object $c, bool $rappel ): void {
		global $wpdb;
		if ( ! self::ouverte( $c ) ) $this->retour( $c->id, 'La date limite est passée.', false );
		$cible = self::cible( $this->personnes( $c->id ), $rappel );
		if ( ! $cible ) $this->retour( $c->id, 'Personne à prévenir.', false );
		$r = SP_Cal_Mail_Queue::envoyer_lot( self::mails( $c, $cible, $rappel ), 'Commande groupée : ' . ( $rappel ? 'rappel' : 'invitations' ) );
		foreach ( $cible as $p ) if ( ! isset( $r['echecs'][ $p->email ] ) ) $wpdb->update( self::t_p(), [ $rappel ? 'relance_le' : 'invite_le' => self::maintenant() ], [ 'id' => $p->id ] );
		$this->journaliser( $c->id, ( $rappel ? 'Rappel envoyé pour ' : 'Lien envoyé pour ' ) . count( $cible ) . ' personne(s)' );
		$this->retour( $c->id, self::bilan( $r ), ! $r['echecs'] );
	}

	/** À inviter : jamais prévenus. À relancer : prévenus, sans réponse. */
	private static function cible( array $parts, bool $rappel ): array {
		return array_filter( $parts, static function ( $p ) use ( $rappel ) {
			return $p->actif && $p->email !== '' && ! $p->repondu_le && (bool) $p->invite_le === $rappel;
		} );
	}

	private function act_supprimer( object $c ): void {
		global $wpdb;
		$wpdb->delete( self::t_p(), [ 'commande_id' => $c->id ] );
		$wpdb->delete( self::t(), [ 'id' => $c->id ] );
		$this->retour( 0, '« ' . $c->titre . ' » supprimée.' );
	}

	private function lignes_bon( object $c ): array {
		$rep = [];
		foreach ( $this->personnes( $c->id ) as $p ) if ( $p->repondu_le ) $rep[] = [ $p->nom, $p->choix ];
		return self::bon( $c->articles, $rep );
	}

	/** Cellule de tableur : pas de formule possible dans une valeur saisie. */
	private static function csv( string $nom, array $lignes ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $nom ) . '.csv"' );
		echo "\xEF\xBB\xBF";
		foreach ( $lignes as $l ) {
			echo implode( ';', array_map( static function ( $v ) {
				$v = (string) $v;
				if ( preg_match( '/^[=+\-@\t\r]/', $v ) ) $v = "'" . $v;
				return '"' . str_replace( '"', '""', $v ) . '"';
			}, $l ) ) . "\r\n"; // phpcs:ignore -- fichier CSV
		}
		exit;
	}

	private function act_bon( object $c ): void {
		$l = [ [ 'Article', 'Modèle', 'Référence', 'Taille', 'Quantité', 'Prix unitaire', 'Total' ] ];
		foreach ( $this->lignes_bon( $c ) as $x ) {
			$l[] = [ $x['article'], $x['modele'], $x['ref'], self::nom_taille( $x['taille'] ), $x['nb'], number_format( $x['prix'], 2, ',', '' ), number_format( $x['nb'] * $x['prix'], 2, ',', '' ) ];
		}
		self::csv( 'bon-' . $c->titre, $l );
	}

	private function act_detail( object $c ): void {
		$l = [ [ 'Nom', 'Article', 'Situation', 'Taille actuelle', 'Modèle', 'Taille demandée', 'Prix', 'Taille (cm)', 'Poids (kg)', 'Pointure', 'Main (cm)', 'Tour de tête (cm)' ] ];
		foreach ( $this->personnes( $c->id ) as $p ) {
			if ( ! $p->repondu_le ) continue;
			$cmd = self::commande_de( $c->articles, $p->choix );
			foreach ( $c->articles as $cle => $a ) {
				$x = $p->choix[ $cle ] ?? null;
				if ( ! $x ) continue;
				$l[] = [ $p->nom, $a['titre'], self::ETATS[ $x['etat'] ] ?? '', $x['actuelle'] ?? '', $x['modele'] ?? '', self::nom_taille( (string) ( $x['taille'] ?? '' ) ), isset( $cmd[ $cle ] ) ? number_format( $a['prix'], 2, ',', '' ) : '',
					$p->fiche->taille_cm ?? '', $p->fiche->poids_kg ?? '', $p->fiche->pointure ?? '', $p->main, $p->tete ];
			}
		}
		self::csv( 'detail-' . $c->titre, $l );
	}

	private function act_imprimer( object $c ): void {
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><title>' . esc_html( $c->titre ) . '</title><style>body{font:14px/1.4 system-ui,sans-serif;margin:24px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #999;padding:6px 8px;text-align:left}.n{text-align:right}</style></head><body onload="window.print()">'
			. '<h1>' . esc_html( self::club() ) . '</h1><h2>' . esc_html( $c->titre ) . '</h2><p>Bon établi le ' . esc_html( self::fr( self::maintenant() ) ) . '</p>'
			. $this->table_bon( $c ) . '</body></html>'; // phpcs:ignore -- échappé dans table_bon()
		exit;
	}

	private function table_bon( object $c ): string {
		$lignes = $this->lignes_bon( $c );
		if ( ! $lignes ) return '<p>Rien à commander pour le moment.</p>';
		$h  = '<table class="widefat striped"><thead><tr><th>Article</th><th>Référence</th><th>Taille</th><th class="n">Quantité</th><th class="n">Prix</th><th class="n">Total</th></tr></thead><tbody>';
		$nb = 0;
		$t  = 0.0;
		foreach ( $lignes as $x ) {
			$nb += $x['nb'];
			$t  += $x['nb'] * $x['prix'];
			$voir = $x['taille'] === self::VOIR;
			$h .= '<tr><td>' . esc_html( $x['article'] . ( $x['modele'] !== '' ? ' ' . $x['modele'] : '' ) ) . '</td><td>' . esc_html( $x['ref'] ) . '</td><td>'
				. ( $voir ? '⚠️ À voir : ' . esc_html( implode( ', ', $x['noms'] ) ) : '<strong>' . esc_html( $x['taille'] ) . '</strong>' )
				. '</td><td class="n"><strong>' . (int) $x['nb'] . '</strong></td><td class="n">' . esc_html( self::euros( $x['prix'] ) ) . '</td><td class="n">' . esc_html( self::euros( $x['nb'] * $x['prix'] ) ) . '</td></tr>';
		}
		return $h . '</tbody><tfoot><tr><th colspan="3">Total</th><th class="n">' . (int) $nb . '</th><th></th><th class="n">' . esc_html( self::euros( $t ) ) . '</th></tr></tfoot></table>';
	}

	// ══════════════════════════════════════════════════════════════
	// BUREAU : ÉCRANS
	// ══════════════════════════════════════════════════════════════

	private static function debut_form( int $id, string $faire, string $attr = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" ' . $attr . '>' // phpcs:ignore -- attributs fixes
			. '<input type="hidden" name="action" value="sp_commande"><input type="hidden" name="commande" value="' . (int) $id . '">'
			. '<input type="hidden" name="faire" value="' . esc_attr( $faire ) . '">';
		wp_nonce_field( 'sp_commande_' . $id );
	}

	private static function bouton( int $id, string $faire, string $libelle, string $classe = 'button', string $confirmer = '', int $n = 0, string $attr = '' ): void {
		self::debut_form( $id, $faire, 'style="display:inline-block;margin:0 6px 4px 0" ' . $attr );
		if ( $n ) echo '<input type="hidden" name="n" value="' . (int) $n . '">';
		echo '<button class="' . esc_attr( $classe ) . '"' . ( $confirmer ? ' onclick="return confirm(' . esc_attr( wp_json_encode( $confirmer ) ) . ')"' : '' ) . '>' . esc_html( $libelle ) . '</button></form>';
	}

	public function render_page(): void {
		if ( ! current_user_can( self::CAP ) ) wp_die( 'Accès refusé.' );
		echo '<div class="wrap sp-cmd"><h1>🛒 Commandes groupées</h1>';
		echo '<style>.sp-cmd .box{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:14px 18px;margin:14px 0;max-width:1100px}.sp-cmd .box h2{margin-top:0}.sp-cmd .etapes span{display:inline-block;padding:3px 10px;border-radius:12px;background:#f0f0f1;margin-right:6px}.sp-cmd .etapes .la{background:#1d5fa8;color:#fff}.sp-cmd .liste{max-height:360px;overflow:auto;border:1px solid #dcdcde}.sp-cmd .barre{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:10px 0}.sp-cmd .liste label{display:block;padding:3px 8px}.sp-cmd .n{text-align:right}.sp-cmd .art{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;border-top:1px solid #dcdcde;padding:14px 0}.sp-cmd .art label{display:block;font-weight:600}.sp-cmd .art input,.sp-cmd .art textarea,.sp-cmd .art select{width:100%}.sp-cmd .vign{height:70px;border-radius:6px;margin-right:4px}.sp-cmd .petit{color:#646970;font-size:12px}</style>';
		$msg = get_transient( 'sp_cmd_msg_' . get_current_user_id() );
		if ( $msg ) {
			delete_transient( 'sp_cmd_msg_' . get_current_user_id() );
			echo '<div class="notice notice-' . ( $msg[0] ? 'success' : 'error' ) . '"><p>' . esc_html( $msg[1] ) . '</p></div>';
		}
		if ( ! self::pret() ) {
			echo '<p>Les tables sont en cours de création, rechargez la page.</p></div>';
			return;
		}
		$id = (int) ( $_GET['commande'] ?? 0 );
		$c  = $id ? $this->commande( $id ) : null;
		if ( $c ) $this->render_commande( $c );
		elseif ( isset( $_GET['catalogue'] ) ) $this->render_catalogue();
		elseif ( isset( $_GET['nouvelle'] ) ) $this->render_reglages( null );
		else $this->render_liste();
		echo '</div>';
	}

	private function render_liste(): void {
		global $wpdb;
		echo '<p><a class="button button-primary" href="' . esc_url( self::url( 0, '&nouvelle=1' ) ) . '">Nouvelle commande</a> <a class="button" href="' . esc_url( self::url( 0, '&catalogue=1' ) ) . '">Catalogue et tarifs</a></p>';
		$rows = $wpdb->get_results( 'SELECT c.*, COUNT(p.id) AS nb, COUNT(p.repondu_le) AS rep FROM ' . self::t() . ' c LEFT JOIN ' . self::t_p() . ' p ON p.commande_id = c.id GROUP BY c.id ORDER BY c.id DESC' );
		if ( ! $rows ) {
			echo '<p>Aucune commande. Vérifiez d\'abord les prix du catalogue, puis créez la commande.</p>';
			return;
		}
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Commande</th><th>Étape</th><th>Date limite</th><th>Réponses</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			printf( '<tr><td><a href="%s"><strong>%s</strong></a></td><td>%s</td><td>%s</td><td>%d sur %d</td></tr>', esc_url( self::url( (int) $r->id ) ), esc_html( $r->titre ), esc_html( self::STATUTS[ $r->statut ] ?? $r->statut ), esc_html( self::fr( $r->limite ) ), (int) $r->rep, (int) $r->nb );
		}
		echo '</tbody></table>';
	}

	private function render_catalogue(): void {
		echo '<p><a href="' . esc_url( self::url() ) . '">← Toutes les commandes</a></p><div class="box"><h2>Catalogue et tarifs</h2>'
			. '<p>Tailles : une par ligne, avec les mesures couvertes, par exemple <code>XS : 130-139</code>, <code>XL : 190+</code> ou simplement <code>Junior</code>. Elles servent à conseiller la bonne taille. Vider le titre retire l\'article.</p>';
		self::debut_form( 0, 'catalogue' );
		$vide = [ 'titre' => '', 'prix' => '', 'ref' => '', 'mention' => '', 'mesure' => '', 'tailles' => [], 'modeles' => [], 'images' => [] ];
		foreach ( self::catalogue() + [ 'nouveau' => $vide ] as $cle => $a ) {
			$n = 'a[' . esc_attr( $cle ) . ']';
			if ( $cle === 'nouveau' ) echo '<h3>Ajouter un article</h3>';
			echo '<div class="art"><div>';
			foreach ( $a['images'] as $i ) echo '<img class="vign" alt="" src="' . esc_url( self::image( $i ) ) . '">';
			echo '<label>Photos (une adresse par ligne)<textarea rows="2" name="' . $n . '[images]">' . esc_textarea( implode( "\n", $a['images'] ) ) . '</textarea></label><button type="button" class="button button-small" data-photo>Choisir une photo</button></div>'; // phpcs:ignore -- $n échappé
			echo '<div><label>Titre<input name="' . $n . '[titre]" value="' . esc_attr( $a['titre'] ) . '"></label><label>Prix (€)<input name="' . $n . '[prix]" inputmode="decimal" value="' . esc_attr( $a['prix'] === '' ? '' : number_format( (float) $a['prix'], 2, ',', '' ) ) . '"></label><label>Référence<input name="' . $n . '[ref]" value="' . esc_attr( $a['ref'] ) . '"></label></div>'; // phpcs:ignore
			echo '<div><label>Mention<input name="' . $n . '[mention]" value="' . esc_attr( $a['mention'] ) . '" placeholder="' . esc_attr( self::COMPETITION ) . '"></label><label>Taille choisie selon<select name="' . $n . '[mesure]">'; // phpcs:ignore
			foreach ( self::MESURES as $k => $lib ) echo '<option value="' . esc_attr( $k ) . '"' . selected( $a['mesure'], $k, false ) . '>' . esc_html( $lib ) . '</option>';
			echo '</select></label><label>Modèles et références (facultatif)<textarea rows="2" name="' . $n . '[modeles]" placeholder="Homme : PR 1561">' . esc_textarea( implode( "\n", array_map( static function ( $m ) { return $m[0] . ( $m[1] !== '' ? ' : ' . $m[1] : '' ); }, $a['modeles'] ) ) ) . '</textarea></label></div>'; // phpcs:ignore
			echo '<div><label>Tailles<textarea rows="8" name="' . $n . '[tailles]">' . esc_textarea( self::ecrire_tailles( $a['tailles'] ) ) . '</textarea></label></div></div>'; // phpcs:ignore
		}
		echo '<button class="button button-primary">Enregistrer le catalogue</button></form></div>';
		?>
		<script>
		document.querySelectorAll('.sp-cmd [data-photo]').forEach(function (b) {
			b.addEventListener('click', function () {
				var f = wp.media({ title: 'Choisir une photo', library: { type: 'image' }, multiple: false }), z = b.parentNode.querySelector('textarea');
				f.on('select', function () { z.value = (z.value.trim() + '\n' + f.state().get('selection').first().toJSON().url).trim(); });
				f.open();
			});
		});
		</script>
		<?php
	}

	private function render_reglages( $c ): void {
		$cat = self::catalogue();
		if ( ! $c ) echo '<p><a href="' . esc_url( self::url() ) . '">← Toutes les commandes</a></p>';
		echo $c && $c->statut === 'ouverte' ? '<details class="box"><summary><strong>1. Réglages</strong></summary>' : '<div class="box"><h2>1. Réglages</h2>';
		self::debut_form( $c ? $c->id : 0, 'enregistrer' );
		$prec = $c ? null : $this->derniere();
		echo '<table class="form-table"><tr><th>Titre</th><td><input class="regular-text" name="titre" required value="' . esc_attr( $c ? $c->titre : 'Commande de protections ' . current_time( 'Y' ) ) . '"></td></tr>';
		echo '<tr><th>Réponses jusqu\'au</th><td><input type="datetime-local" name="limite" required value="' . esc_attr( $c ? str_replace( ' ', 'T', substr( $c->limite, 0, 16 ) ) : '' ) . '"></td></tr><tr><th>Articles</th><td>';
		foreach ( $cat as $cle => $a ) {
			echo '<label style="display:block"><input type="checkbox" name="articles[]" value="' . esc_attr( $cle ) . '"' . checked( ! $c || isset( $c->articles[ $cle ] ), true, false ) . '> ' . esc_html( $a['titre'] . ', ' . self::euros( (float) $a['prix'] ) );
			if ( $c && isset( $c->articles[ $cle ] ) && (float) $c->articles[ $cle ]['prix'] !== (float) $a['prix'] ) echo ' <span class="petit">(dans cette commande : ' . esc_html( self::euros( (float) $c->articles[ $cle ]['prix'] ) ) . ')</span>';
			echo '</label>';
		}
		foreach ( $c ? array_diff_key( $c->articles, $cat ) : [] as $a ) echo '<p class="petit">⚠️ « ' . esc_html( $a['titre'] ) . ' » n\'est plus au catalogue : il sera retiré de la commande au prochain enregistrement.</p>';
		echo '<p class="description">Enregistrer reprend les prix et tailles actuels du <a href="' . esc_url( self::url( 0, '&catalogue=1' ) ) . '">catalogue</a>.</p></td></tr>';
		echo '<tr><th>Message aux familles</th><td><textarea name="message" rows="3" class="large-text">' . esc_textarea( $c ? (string) $c->message : self::TEXTE_TARIFS ) . '</textarea></td></tr>';
		echo '<tr><th>Passeport sportif</th><td><label><input type="checkbox" name="passeport" value="1"' . checked( ! $c || (int) $c->passeport === 1, true, false ) . '> Demander à ceux dont le club n\'a ni numéro ni document</label>'
			. '<p><label>Texte affiché à ceux qui n\'en ont pas<textarea name="passeport_texte" rows="3" class="large-text">' . esc_textarea( $c ? (string) $c->passeport_texte : ( $prec ? (string) $prec->passeport_texte : self::TEXTE_PASSEPORT ) ) . '</textarea></label></p>'
			. '<p><label>Prévenir par e-mail (adresses séparées par une virgule)<input name="passeport_mails" class="large-text" value="' . esc_attr( $c ? $c->passeport_mails : ( $prec ? $prec->passeport_mails : '' ) ) . '"></label></p></td></tr>';
		echo '</table><button class="button button-primary">Enregistrer</button></form>' . ( $c && $c->statut === 'ouverte' ? '</details>' : '</div>' );
	}

	/** Commande précédente : son texte et ses adresses « passeport » sont repris dans la nouvelle. */
	private function derniere() {
		global $wpdb;
		return $wpdb->get_row( 'SELECT passeport_texte, passeport_mails FROM ' . self::t() . ' ORDER BY id DESC LIMIT 1' );
	}

	private function render_commande( object $c ): void {
		$parts = $this->personnes( $c->id );
		$rep   = array_filter( $parts, static function ( $p ) { return (bool) $p->repondu_le; } );
		echo '<p><a href="' . esc_url( self::url() ) . '">← Toutes les commandes</a></p><h2>' . esc_html( $c->titre ) . '</h2><p class="etapes">';
		foreach ( self::STATUTS as $k => $l ) echo '<span class="' . ( $k === $c->statut ? 'la' : '' ) . '">' . esc_html( $l ) . '</span>';
		echo '</p><p>Réponses jusqu\'au <strong>' . esc_html( self::fr( $c->limite ) ) . '</strong>' . ( $c->statut === 'ouverte' && ! self::ouverte( $c ) ? ' ⚠️ date passée, plus de réponse possible' : '' ) . ' · ' . count( $rep ) . ' réponse(s) sur ' . count( $parts ) . '</p>';
		if ( $c->statut !== 'close' ) {
			$this->render_reglages( $c );
			$this->render_choisir( $c, $parts );
		}
		echo '<div class="box"><h2>3. Réponses</h2>';
		if ( $c->statut === 'preparation' ) {
			echo '<p>Tant que les réponses ne sont pas ouvertes, les familles ne voient rien.</p>';
			if ( $parts ) self::bouton( $c->id, 'ouvrir', 'Ouvrir les réponses', 'button button-primary', 'Ouvrir les réponses ? La commande apparaîtra dans l\'espace des ' . count( $parts ) . ' personne(s). Aucun e-mail ne part à cette étape.' );
		} elseif ( $c->statut === 'ouverte' ) {
			if ( self::ouverte( $c ) ) {
				foreach ( [ 'inviter' => [ false, 'Envoyer le lien par e-mail' ], 'relancer' => [ true, 'Relancer ceux qui n\'ont pas répondu' ] ] as $f => [ $rappel, $lib ] ) {
					$n = count( self::cible( $parts, $rappel ) );
					if ( $n ) self::bouton( $c->id, $f, $lib . ' (' . $n . ')', $rappel ? 'button' : 'button button-primary', 'Envoyer un e-mail pour ' . $n . ' personne(s) ?' );
				}
			}
			self::bouton( $c->id, 'clore', 'Terminer la commande', 'button', 'Terminer ? Les familles ne pourront plus modifier leur réponse.' );
		} else {
			self::bouton( $c->id, 'ouvrir', 'Rouvrir les réponses', 'button', 'Rouvrir les réponses ?' );
		}
		$this->render_reponses( $c, $parts );
		echo '</div><div class="box"><h2>4. Bon fournisseur</h2>' . $this->table_bon( $c ) . '<p>'; // phpcs:ignore -- échappé dans table_bon()
		if ( $rep ) {
			self::bouton( $c->id, 'imprimer', 'Imprimer', 'button', '', 0, 'target="_blank"' );
			self::bouton( $c->id, 'bon', 'Télécharger pour Excel' );
			self::bouton( $c->id, 'detail', 'Détail par personne (Excel)' );
		}
		echo '</p></div>';
		$j = json_decode( (string) $c->journal, true ) ?: [];
		if ( $j ) {
			echo '<details class="box"><summary>Journal</summary><ul>';
			foreach ( array_reverse( $j ) as [ $le, $qui, $quoi ] ) echo '<li>' . esc_html( self::fr( $le ) . ' · ' . ( $qui ?: 'automatique' ) . ' · ' . $quoi ) . '</li>';
			echo '</ul></details>';
		}
		self::bouton( $c->id, 'supprimer', 'Supprimer cette commande', 'button button-link-delete', 'Supprimer définitivement cette commande et toutes ses réponses ?' );
	}

	private function render_choisir( object $c, array $parts ): void {
		global $wpdb;
		$deja  = array_flip( array_map( static function ( $p ) { return (int) $p->eleve_id; }, $parts ) );
		$choix = [];
		foreach ( (array) $wpdb->get_results( "SELECT * FROM {$this->table_eleves()} WHERE actif = 1 ORDER BY nom, prenom" ) as $e ) {
			if ( isset( $deja[ (int) $e->id ] ) || ! SP_Cal_Dobok::est_concerne( $e ) ) continue;
			$choix[ (int) $e->id ] = [ mb_strtoupper( (string) $e->nom ) . ' ' . $e->prenom, (string) $e->categorie_age, trim( (string) $e->saison ) ];
		}
		echo '<details class="box"' . ( $parts ? '' : ' open' ) . '><summary><strong>2. Choisir les personnes</strong> (' . count( $parts ) . ' dans la liste)</summary>';
		if ( ! $choix ) {
			echo '<p>Tous les adhérents du taekwondo sont déjà dans la liste.</p></details>';
			return;
		}
		self::debut_form( $c->id, 'ajouter', 'id="sp-cmd-qui"' );
		echo '<div class="barre"><input type="search" placeholder="Chercher un nom">';
		foreach ( [ 1 => 'Toutes les catégories', 2 => 'Toutes les saisons' ] as $k => $lib ) {
			$v = array_filter( array_unique( array_column( $choix, $k ) ) );
			$k === 2 ? rsort( $v ) : sort( $v );
			echo '<select data-f="' . (int) $k . '"><option value="">' . esc_html( $lib ) . '</option>';
			foreach ( $v as $x ) echo '<option>' . esc_html( $x ) . '</option>';
			echo '</select>';
		}
		echo '<label><input type="checkbox" data-tout> Tout cocher (noms affichés)</label><span data-nb></span></div><div class="liste">';
		foreach ( $choix as $id => [ $nom, $cat, $sai ] ) echo '<label data-f1="' . esc_attr( $cat ) . '" data-f2="' . esc_attr( $sai ) . '"><input type="checkbox" name="qui[]" value="' . (int) $id . '"> ' . esc_html( $nom ) . ' <span class="petit">' . esc_html( implode( ' · ', array_filter( [ $cat, $sai ] ) ) ) . '</span></label>';
		echo '</div><p><button class="button">Ajouter à la liste</button> <span class="description">Aucun e-mail ne part à cette étape.</span></p></form></details>';
		?>
		<script>
		(function () {
			var f = document.getElementById('sp-cmd-qui'), l = [].slice.call(f.querySelectorAll('.liste label')), q = f.querySelector('[type=search]');
			function n(s) { return s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[-'\u2019]/g, ' '); }
			function maj() {
				var m = n(q.value).split(/\s+/), v1 = f.querySelector('[data-f="1"]').value, v2 = f.querySelector('[data-f="2"]').value, c = 0, k = 0;
				l.forEach(function (x) {
					var ok = m.every(function (w) { return n(x.textContent).indexOf(w) > -1; }) && (!v1 || x.dataset.f1 === v1) && (!v2 || x.dataset.f2 === v2);
					x.style.display = ok ? '' : 'none';
					if (x.firstChild.checked) { c++; if (!ok) k++; }
				});
				f.querySelector('[data-nb]').textContent = c + ' coché(s)' + (k ? ', dont ' + k + ' non affiché(s)' : '');
			}
			f.addEventListener('input', function (e) {
				if (e.target.hasAttribute('data-tout')) l.forEach(function (x) { if (x.style.display !== 'none') x.firstChild.checked = e.target.checked; });
				maj();
			});
			q.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
			maj();
		})();
		</script>
		<?php
	}

	private function render_reponses( object $c, array $parts ): void {
		if ( ! $parts ) {
			echo '<p>Personne dans la liste.</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>Nom</th><th>Réponse</th><th>Commande</th><th class="n">Total</th><th></th></tr></thead><tbody>';
		$somme = 0.0;
		foreach ( $parts as $p ) {
			echo '<tr><td><strong>' . esc_html( $p->nom ) . '</strong>' . ( $p->actif ? '' : ' <span class="petit">(inactif)</span>' ) . '</td><td>';
			if ( $p->repondu_le ) echo '✅ ' . esc_html( self::fr( $p->repondu_le ) );
			else echo 'En attente<br><span class="petit">' . esc_html( $p->relance_le ? 'relancé le ' . self::fr( $p->relance_le ) : ( $p->invite_le ? 'lien envoyé le ' . self::fr( $p->invite_le ) : ( $p->email === '' ? 'pas d\'adresse e-mail' : 'lien pas envoyé' ) ) ) . '</span>';
			echo '</td><td>';
			$cmd = $p->repondu_le ? self::commande_de( $c->articles, $p->choix ) : [];
			foreach ( $cmd as $cle => [ $t, $mod ] ) {
				$a      = $c->articles[ $cle ];
				$sugg   = self::conseil( $a['tailles'], self::mesure( $p, $a['mesure'] ) );
				echo esc_html( $a['titre'] . ( $mod !== '' ? ' ' . $mod : '' ) . ' : ' ) . '<strong>' . esc_html( self::nom_taille( $t ) ) . '</strong>'
					. ( $sugg !== '' && $sugg !== $t && $t !== self::VOIR ? ' <span class="petit">⚠️ conseillée : ' . esc_html( $sugg === self::VOIR ? 'hors tableau' : $sugg ) . '</span>' : '' ) . '<br>';
			}
			if ( $p->repondu_le && ! $cmd ) echo 'Rien à commander<br>';
			if ( $p->passeport === 'non' ) echo '<span class="petit">🛂 pas de passeport sportif</span>';
			$total  = self::total( $c->articles, $p->repondu_le ? $p->choix : [] );
			$somme += $total;
			echo '</td><td class="n">' . ( $p->repondu_le ? esc_html( self::euros( $total ) ) : '' ) . '</td><td>';
			if ( $c->statut === 'ouverte' && $p->actif ) echo '<a class="button button-small" target="_blank" rel="noreferrer" href="' . esc_url( self::lien( $p ) ) . '">Ouvrir sa page</a> ';
			if ( $c->statut !== 'close' ) self::bouton( $c->id, 'retirer', 'Retirer', 'button button-small', 'Retirer ' . $p->nom . ' de la liste' . ( $p->repondu_le ? ' et effacer sa réponse' : '' ) . ' ?', $p->id );
			echo '</td></tr>';
		}
		echo '</tbody><tfoot><tr><th colspan="3">Total</th><th class="n">' . esc_html( self::euros( $somme ) ) . '</th><th></th></tr></tfoot></table>';
	}

	// ══════════════════════════════════════════════════════════════
	// ESPACE MEMBRE
	// ══════════════════════════════════════════════════════════════

	/** Commandes ouvertes d'un adhérent, pour l'application (eleve/me) et la fiche. */
	public function pour_eleve( int $eleve_id ): array {
		if ( ! self::pret() ) return [];
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT p.*, c.titre, c.limite FROM ' . self::t_p() . ' p INNER JOIN ' . self::t() . " c ON c.id = p.commande_id
			 WHERE p.eleve_id = %d AND c.statut = 'ouverte' AND c.limite > %s ORDER BY c.limite", $eleve_id, self::maintenant()
		) );
		return array_map( static function ( $r ) {
			return [ 'titre' => $r->titre, 'texte' => $r->repondu_le ? 'Réponse enregistrée, modifiable jusqu\'au ' . self::fr( $r->limite ) : 'Répondez avant le ' . self::fr( $r->limite ), 'url' => self::lien( $r ) ];
		}, $rows );
	}

	public function render_bloc_adherent( $el ): void {
		if ( ! is_object( $el ) || ! (int) ( $el->actif ?? 0 ) ) return;
		foreach ( $this->pour_eleve( (int) $el->id ) as $x ) {
			echo '<div class="sp-membre-section"><a href="' . esc_url( $x['url'] ) . '" style="display:block;padding:14px 16px;border-radius:10px;background:#1d5fa8;color:#fff;text-decoration:none">🛒 <strong>' . esc_html( $x['titre'] ) . '</strong><br>' . esc_html( $x['texte'] ) . ' ›</a></div>';
		}
	}

	public function maybe_render_page(): void {
		if ( ! isset( $_GET['sp_commande'] ) ) return;
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) define( 'DONOTCACHEPAGE', true );
		$cle = is_string( $_GET['sp_commande'] ) ? (string) wp_unslash( $_GET['sp_commande'] ) : '';
		global $wpdb;
		$row = self::pret() && preg_match( '/^[a-f0-9]{32}$/', $cle ) ? $wpdb->get_row( $wpdb->prepare( 'SELECT id, commande_id FROM ' . self::t_p() . ' WHERE cle = %s', $cle ) ) : null;
		$c   = $row ? $this->commande( (int) $row->commande_id ) : null;
		$p   = $c ? ( $this->personnes( $c->id, (int) $row->id )[ (int) $row->id ] ?? null ) : null;
		if ( ! $p || ! $p->actif || $c->statut === 'preparation' ) {
			status_header( 404 );
			$this->habillage( 'Commande groupée', '<p>Ce lien n\'est pas valable. Demandez un nouveau lien au club.</p>' );
		}
		if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) === 'POST' && self::ouverte( $c ) ) $this->traiter( $c, $p );
		$this->habillage( $c->titre, self::ouverte( $c ) ? $this->formulaire( $c, $p ) : $this->recap( $c, $p ) . '<p>Les réponses sont closes. Une question ? Contactez le club.</p>' . self::volet_catalogue( $c ) );
	}

	/** Enregistre la réponse, ou réaffiche la page avec les erreurs et ce qui a été saisi. */
	private function traiter( object $c, object $p ): void {
		global $wpdb;
		$post = wp_unslash( $_POST );
		$err  = [];
		$num  = [
			'taille_cm' => self::nombre( $post['taille_cm'] ?? '', 70, 220 ),
			'poids_kg'  => self::nombre( $post['poids_kg'] ?? '', 10, 200 ),
			'pointure'  => self::nombre( $post['pointure'] ?? '', 18, 55 ),
		];
		if ( in_array( '', $num, true ) || in_array( null, $num, true ) ) $err['mesures'] = 'Vérifiez la taille (en cm, entre 70 et 220), le poids et la pointure.';
		$main = self::nombre( $post['main_cm'] ?? '', 8, 30 );
		$tete = self::nombre( $post['tete_cm'] ?? '', 40, 75 );
		if ( $main === null ) $err['main'] = 'Longueur de la main à vérifier (en cm).';
		if ( $tete === null ) $err['tete'] = 'Tour de tête à vérifier (en cm).';
		[ $choix, $e ] = self::lire_choix( $c->articles, (array) ( $post['c'] ?? [] ) );
		$err += $e;
		$pass = '';
		if ( (int) $c->passeport === 1 && ! self::passeport_connu( $p->fiche ) ) {
			$pass = in_array( $post['passeport'] ?? '', [ 'oui', 'non' ], true ) ? $post['passeport'] : '';
			if ( $pass === '' ) $err['passeport'] = 'Répondez à la question du passeport.';
		}
		if ( $err ) $this->habillage( $c->titre, $this->formulaire( $c, $p, $post, $err ) );

		// Mesures : seulement si elles changent (une fiche écrite « 1m45 » reste telle quelle si la valeur est la même).
		SP_Cal_Dobok::get_instance()->enregistrer_mesures( $p->fiche, $num );
		$materiel = $p->materiel;
		foreach ( $choix as $cle => $x ) {
			if ( $x['etat'] === 'ok' ) $materiel[ $cle ] = 'ok';
			else unset( $materiel[ $cle ] );
		}
		$wpdb->replace( self::t_f(), [ 'eleve_id' => (int) $p->eleve_id, 'main_cm' => $main, 'tete_cm' => $tete, 'materiel' => wp_json_encode( $materiel ), 'maj_le' => self::maintenant() ] );
		$ok = $wpdb->update( self::t_p(), [ 'choix' => wp_json_encode( $choix, JSON_UNESCAPED_UNICODE ), 'passeport' => $pass, 'repondu_le' => self::maintenant() ], [ 'id' => $p->id ] );
		if ( $ok === false ) $this->habillage( $c->titre, $this->formulaire( $c, $p, $post, [ 'base' => 'Réponse non enregistrée, réessayez.' ] ) );
		if ( $pass === 'non' && $p->passeport !== 'non' ) $this->alerte_passeport( $c, $p );
		wp_safe_redirect( add_query_arg( 'ok', 1, self::lien( $p ) ) );
		exit;
	}

	/** Volet « catalogue et guide des tailles » de la page famille : articles de cette commande, à ses prix. */
	private static function volet_catalogue( object $c ): string {
		$titres = [ 'pointure' => 'selon la pointure', 'taille' => 'selon la taille du pratiquant (cm)', 'main' => 'selon la longueur de la main (cm)', 'tete' => 'selon le tour de tête (cm)' ];
		$h = '<details class="cata"><summary>📖 Voir le catalogue et le guide des tailles</summary>';
		foreach ( self::guides( $c->articles ) as $g ) {
			$h .= '<section>';
			foreach ( $g['cles'] as $cle ) {
				$a    = $c->articles[ $cle ];
				$refs = array_filter( array_map( static function ( $m ) { return $m[1] !== '' ? $m[0] . ' ' . $m[1] : ''; }, $a['modeles'] ) ) ?: array_filter( [ $a['ref'] ] );
				$h   .= '<div class="haut"><div class="ph">';
				foreach ( $a['images'] as $i ) $h .= '<img alt="" loading="lazy" src="' . esc_url( self::image( $i ) ) . '">';
				$h   .= '</div><div><h3>' . esc_html( $a['titre'] ) . '</h3><b class="prix">' . esc_html( self::euros( (float) $a['prix'] ) ) . '</b>'
					. ( $refs ? '<small>Réf. ' . esc_html( implode( ', ', $refs ) ) . '</small>' : '' )
					. ( $a['mention'] !== '' ? '<span class="men' . ( $a['mention'] === self::COMPETITION ? ' obl' : '' ) . '">' . esc_html( $a['mention'] ) . '</span>' : '' )
					. ( count( $a['tailles'] ) < count( $g['tailles'] ) ? '<small>Tailles : ' . esc_html( implode( ', ', array_column( $a['tailles'], 0 ) ) ) . '</small>' : '' ) . '</div></div>';
			}
			$h .= '<p class="guide">Tailles' . ( isset( $titres[ $g['mesure'] ] ) ? ' ' . $titres[ $g['mesure'] ] : '' ) . '</p><ul class="tailles">';
			foreach ( $g['tailles'] as $t ) {
				$b  = self::bornes( $t );
				$h .= '<li><b>' . esc_html( $t[0] ) . '</b>' . ( $b !== '' ? '<span>' . esc_html( $b ) . '</span>' : '' ) . '</li>';
			}
			$h .= '</ul></section>';
		}
		return $h . '</details>';
	}

	private function recap( object $c, object $p ): string {
		if ( ! $p->repondu_le ) return '<p>Aucune réponse n\'a été enregistrée pour ' . esc_html( $p->prenom ) . '.</p>';
		$h = '<section class="recap"><h2>Commande de ' . esc_html( $p->prenom ) . '</h2>';
		$l = self::commande_de( $c->articles, $p->choix );
		if ( ! $l ) $h .= '<p>Rien à commander.</p>';
		else {
			$h .= '<ul>';
			foreach ( $l as $cle => [ $t, $mod, $prix ] ) $h .= '<li><span>' . esc_html( $c->articles[ $cle ]['titre'] . ( $mod !== '' ? ' ' . $mod : '' ) ) . '<br><small>' . esc_html( $t === self::VOIR ? self::nom_taille( $t ) : 'Taille ' . $t ) . '</small></span><b>' . esc_html( self::euros( $prix ) ) . '</b></li>';
			$h .= '</ul><p class="tot"><span>Total indicatif</span><b>' . esc_html( self::euros( self::total( $c->articles, $p->choix ) ) ) . '</b></p>';
		}
		if ( $p->passeport === 'non' && trim( (string) $c->passeport_texte ) !== '' ) $h .= '<p class="info">🛂 ' . nl2br( esc_html( $c->passeport_texte ) ) . '</p>';
		return $h . '</section>';
	}

	/** @param array|null $post saisie à réafficher après une erreur */
	private function formulaire( object $c, object $p, ?array $post = null, array $err = [] ): string {
		$prenom = esc_html( $p->prenom );
		$h      = '';
		if ( $err ) $h .= '<p class="msg err" role="alert">⚠️ Réponse NON enregistrée : ' . esc_html( $err['base'] ?? 'corrigez les points en rouge ci-dessous.' ) . '</p>';
		elseif ( isset( $_GET['ok'] ) && $p->repondu_le ) $h .= '<p class="msg" role="status">✅ Réponse enregistrée. Vous pouvez la modifier jusqu\'au ' . esc_html( self::fr( $c->limite ) ) . '.</p>';
		if ( $p->repondu_le && ! $err ) $h .= $this->recap( $c, $p ) . '<h2 class="sep">Modifier ma réponse</h2>';
		else $h .= '<p>Bonjour ! Cette page concerne <strong>' . $prenom . '</strong>. Répondez avant le <strong>' . esc_html( self::fr( $c->limite ) ) . '</strong>, même si vous n\'avez besoin de rien.</p>';
		if ( trim( (string) $c->message ) !== '' ) $h .= '<p class="info">' . nl2br( esc_html( $c->message ) ) . '</p>';

		$h .= self::volet_catalogue( $c );

		$val = static function ( string $k, string $defaut ) use ( $post ) { return esc_attr( $post !== null ? ( is_scalar( $post[ $k ] ?? '' ) ? (string) ( $post[ $k ] ?? '' ) : '' ) : $defaut ); };
		$cm  = self::mesure( $p, 'taille' );
		$pt  = self::mesure( $p, 'pointure' );
		$kg  = preg_match( '/\d+(?:[.,]\d+)?/', (string) ( $p->fiche->poids_kg ?? '' ), $m ) ? $m[0] : '';
		$h  .= '<form method="post" novalidate><section><h2>1. Mesures de ' . $prenom . '</h2><p class="petit">' . ( $cm ? 'Voici ce que le club connaît. Corrigez si besoin : la fiche de ' . $prenom . ' sera mise à jour.' : 'À compléter : elles seront gardées sur sa fiche.' ) . '</p>'
			. ( isset( $err['mesures'] ) ? '<p class="faute">' . esc_html( $err['mesures'] ) . '</p>' : '' )
			. '<div class="mes"><label>Taille<span><input name="taille_cm" data-m="taille" inputmode="decimal" value="' . $val( 'taille_cm', $cm ? (string) $cm : '' ) . '"> cm</span></label>'
			. '<label>Poids<span><input name="poids_kg" inputmode="decimal" value="' . $val( 'poids_kg', $kg ) . '"> kg</span></label>'
			. '<label>Pointure<span><input name="pointure" data-m="pointure" inputmode="decimal" value="' . $val( 'pointure', $pt ? (string) $pt : '' ) . '"></span></label></div></section>'
			. '<h2 class="sep">2. Matériel de ' . $prenom . '</h2>';

		$fem = strtoupper( substr( trim( (string) ( json_decode( (string) ( $p->fiche->extra_data ?? '' ), true )['sexe'] ?? $p->fiche->sexe ?? '' ) ), 0, 1 ) );
		$js  = [];
		foreach ( $c->articles as $cle => $a ) {
			$x    = $post !== null ? (array) ( $post['c'][ $cle ] ?? [] ) : ( $p->choix[ $cle ] ?? ( isset( $p->materiel[ $cle ] ) ? [ 'etat' => 'ok' ] : [] ) );
			$n    = 'c[' . esc_attr( $cle ) . ']';
			$js[ $cle ] = [ 'prix' => (float) $a['prix'], 'mesure' => $a['mesure'], 'tailles' => $a['tailles'] ];
			$h   .= '<section class="art" data-a="' . esc_attr( $cle ) . '"><div class="haut"><div class="ph">';
			foreach ( $a['images'] as $i ) $h .= '<img alt="" loading="lazy" src="' . esc_url( self::image( $i ) ) . '">';
			$h   .= '</div><div><h3>' . esc_html( $a['titre'] ) . '</h3><b class="prix">' . esc_html( self::euros( (float) $a['prix'] ) ) . '</b>'
				. ( $a['mention'] !== '' ? '<span class="men' . ( $a['mention'] === self::COMPETITION ? ' obl' : '' ) . '">' . esc_html( $a['mention'] ) . '</span>' : '' ) . '</div></div>';
			if ( isset( $err[ $cle ] ) ) $h .= '<p class="faute">' . esc_html( $err[ $cle ] ) . '</p>';
			$h   .= '<div class="etats" role="radiogroup" aria-label="' . esc_attr( $a['titre'] ) . '">';
			foreach ( self::ETATS as $k => $lib ) $h .= '<label><input type="radio" name="' . $n . '[etat]" value="' . esc_attr( $k ) . '"' . checked( $x['etat'] ?? '', $k, false ) . '><span>' . esc_html( $lib ) . '</span></label>';
			$h   .= '</div><div class="suite">';
			$h   .= '<label class="act">Taille actuelle (sur l\'étiquette)' . self::liste( $n . '[actuelle]', array_combine( $k2 = array_merge( array_column( $a['tailles'], 0 ), [ self::ILLISIBLE ] ), $k2 ), (string) ( $x['actuelle'] ?? '' ) ) . '</label>';
			if ( in_array( $a['mesure'], [ 'main', 'tete' ], true ) ) {
				$ch = $a['mesure'];
				$h .= isset( $err[ $ch ] ) ? '<p class="faute">' . esc_html( $err[ $ch ] ) . '</p>' : '';
				$h .= '<label>' . ( $ch === 'main' ? 'Longueur de la main' : 'Tour de tête, juste au-dessus des sourcils' ) . '<span class="cm"><input name="' . $ch . '_cm" data-m="' . $ch . '" inputmode="decimal" value="' . $val( $ch . '_cm', $p->$ch ) . '"> cm</span></label>';
			}
			if ( $a['modeles'] ) {
				$mod = (string) ( $x['modele'] ?? '' );
				if ( $mod === '' && $post === null ) foreach ( $a['modeles'] as $o ) if ( $fem !== '' && ( ( $fem === 'F' && $o[0] === 'Femme' ) || ( in_array( $fem, [ 'M', 'H' ], true ) && $o[0] === 'Homme' ) ) ) $mod = $o[0];
				$h .= '<label>Modèle' . self::liste( $n . '[modele]', array_combine( array_column( $a['modeles'], 0 ), array_column( $a['modeles'], 0 ) ), $mod ) . '</label>';
			}
			$opts = [];
			foreach ( $a['tailles'] as $t ) {
				$b = self::bornes( $t );
				$opts[ $t[0] ] = $t[0] . ( $b !== '' ? ' (' . ( $a['mesure'] === 'pointure' ? 'pointure ' . $b : $b . ' cm' ) . ')' : '' );
			}
			$opts += [ self::VOIR => 'Taille à voir avec le club', self::SANS => 'Je ne souhaite pas en commander' ];
			$h .= '<label>Taille souhaitée' . self::liste( $n . '[taille]', $opts, (string) ( $x['taille'] ?? '' ), 'data-t' ) . '</label><p class="conseil" aria-live="polite"></p></div></section>';
		}

		if ( (int) $c->passeport === 1 && ! self::passeport_connu( $p->fiche ) ) {
			$v  = $post !== null ? ( $post['passeport'] ?? '' ) : $p->passeport;
			$h .= '<section id="pass"><h3>🛂 Passeport sportif</h3>' . ( isset( $err['passeport'] ) ? '<p class="faute">' . esc_html( $err['passeport'] ) . '</p>' : '' )
				. '<p>' . $prenom . ' a déjà un passeport sportif ?</p><div class="etats deux">';
			foreach ( [ 'oui' => 'Oui', 'non' => 'Non' ] as $k => $lib ) $h .= '<label><input type="radio" name="passeport" value="' . $k . '"' . checked( $v, $k, false ) . '><span>' . $lib . '</span></label>';
			$h .= '</div><p class="info" data-pass>' . nl2br( esc_html( $c->passeport_texte ) ) . '</p></section>';
		}
		return $h . '<div class="pied"><div>Total indicatif<b id="total"></b></div><button>' . ( $p->repondu_le ? 'Enregistrer les changements' : 'Envoyer ma réponse' ) . '</button></div></form>'
			. '<script>var SP_CMD=' . wp_json_encode( $js, JSON_HEX_TAG | JSON_HEX_AMP ) . ';</script>';
	}

	private static function liste( string $nom, array $opts, string $sel, string $attr = '' ): string {
		$h = '<select name="' . $nom . '" ' . $attr . '><option value="">Choisir…</option>';
		foreach ( $opts as $k => $l ) $h .= '<option value="' . esc_attr( (string) $k ) . '"' . selected( $sel, (string) $k, false ) . '>' . esc_html( $l ) . '</option>';
		return $h . '</select>';
	}

	private function habillage( string $titre, string $html ): void {
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><meta name="theme-color" content="#1d5fa8"><title><?php echo esc_html( $titre ); ?></title>
<style>
*{box-sizing:border-box}body{margin:0;font:16px/1.5 system-ui,sans-serif;background:#eef2f7;color:#1f2937}
header{background:#1d5fa8;border-bottom:5px solid #fbbf24;color:#fff;padding:20px 16px}header div,main{max-width:640px;margin:0 auto}header small{color:#fde68a;font-weight:600}h1{margin:0;font-size:24px;line-height:1.25}
main{padding:16px 16px 40px}h2{font-size:18px;color:#1d5fa8;margin:0 0 6px}h2.sep{margin:24px 0 10px}h3{margin:0;font-size:17px}
section{background:#fff;border-radius:14px;padding:16px;margin:0 0 12px;box-shadow:0 1px 3px rgba(0,0,0,.08)}.petit{font-size:14px;color:#4b5563;margin:0 0 10px}
.info{background:#fef3c7;border-radius:10px;padding:10px 14px;font-size:14px}.msg{background:#dcfce7;color:#166534;border-radius:10px;padding:12px 14px;font-weight:600}.msg.err{background:#fee2e2;color:#991b1b}.faute{color:#b91c1c;font-weight:600;font-size:14px;margin:8px 0}
label{font-weight:600;font-size:14px}.mes{display:grid;grid-template-columns:repeat(3,1fr);gap:10px}.mes span,.cm{display:flex;align-items:center;gap:6px;font-weight:400}
input:not([type=radio]),select{width:100%;min-width:0;font:inherit;font-weight:400;padding:10px;border:1px solid #9ca3af;border-radius:8px;background:#fff;margin-top:3px}.cm input{max-width:120px}
.haut{display:flex;gap:14px;align-items:center}.ph{display:flex;gap:4px;flex:none}.ph img{height:84px;border-radius:8px;background:#d4d8dd}.prix{color:#c02626;font-size:20px;display:block}.men{font-size:13px;font-weight:600;color:#4b5563}.men.obl{color:#1d5fa8}
.etats{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-top:12px}.etats.deux{grid-template-columns:1fr 1fr}.etats input{position:absolute;opacity:0}.etats span{display:flex;align-items:center;justify-content:center;text-align:center;height:100%;min-height:46px;padding:6px;border:2px solid #cbd5e1;border-radius:10px;cursor:pointer;line-height:1.2}
.etats input:checked+span{border-color:#1d5fa8;background:#e6effa;color:#1d5fa8}.etats input:focus-visible+span{outline:3px solid #fbbf24}
.suite{margin-top:12px;display:grid;gap:10px}.conseil{margin:0;font-size:14px;color:#1d5fa8}.conseil:empty{display:none}[hidden]{display:none!important}
.recap ul{list-style:none;margin:0;padding:0}.recap li,.tot{display:flex;justify-content:space-between;gap:10px;padding:8px 0;border-bottom:1px solid #e5e7eb;margin:0}.recap b{white-space:nowrap}.tot{border:0;font-size:18px}
.pied{position:sticky;bottom:0;background:#fff;border-radius:14px;padding:12px 16px;box-shadow:0 -2px 12px rgba(0,0,0,.15);display:flex;gap:14px;align-items:center;justify-content:space-between;font-size:13px}.pied b{display:block;font-size:20px;white-space:nowrap}
button{padding:13px 18px;border:0;border-radius:10px;background:#1d5fa8;color:#fff;font:inherit;font-weight:700;cursor:pointer}
.cata{margin:0 0 14px}.cata>summary{background:#fff;border:2px solid #1d5fa8;color:#1d5fa8;border-radius:10px;padding:12px 14px;font-weight:700;cursor:pointer}.cata[open]>summary{margin-bottom:12px}.cata .haut{margin-bottom:12px}.cata small{display:block;color:#4b5563}
.guide{margin:0 0 6px;font-weight:600;font-size:14px}.tailles{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(76px,1fr));gap:4px}.tailles li{text-align:center;border-radius:6px;overflow:hidden;background:#eef2f7;font-size:14px}.tailles b{display:block;background:#1d5fa8;color:#fff;padding:3px}.tailles span{display:block;padding:4px 2px}
@media(max-width:420px){.ph img{height:66px}.haut{gap:10px}}
</style></head><body><header><div><small><?php echo esc_html( self::club() ); ?></small><h1><?php echo esc_html( $titre ); ?></h1></div></header><main><?php echo $html; // phpcs:ignore -- échappé à la construction ?></main>
<script>
(function () {
	if (!window.SP_CMD) return;
	var f = document.querySelector('form'), VOIR = '__voir', SANS = '__non';
	function nb(q) { var i = f.querySelector('[data-m="' + q + '"]'); return i ? parseFloat(i.value.replace(',', '.')) || 0 : 0; }
	// Même règle que conseil() en PHP.
	function conseil(t, v) {
		if (!v || !t.length || t[0][1] === null) return '';
		if (v < t[0][1]) return VOIR;
		for (var i = 0; i < t.length; i++) if (t[i][1] !== null && (t[i][2] === null || v <= t[i][2])) return t[i][0];
		return VOIR;
	}
	function maj() {
		var total = 0;
		f.querySelectorAll('.art').forEach(function (s) {
			var a = SP_CMD[s.dataset.a], r = s.querySelector('[type=radio]:checked'), e = r ? r.value : '', sel = s.querySelector('[data-t]');
			s.querySelector('.suite').hidden = e !== 'changer' && e !== 'absent';
			s.querySelector('.act').hidden = e !== 'changer';
			if (e !== 'changer' && e !== 'absent') return;
			var c = conseil(a.tailles, nb(a.mesure));
			// Taille conseillée choisie d'office, tant que la famille n'a pas choisi elle-même.
			if (!sel.dataset.main && c && (!sel.value || sel.dataset.auto)) { sel.value = c; sel.dataset.auto = '1'; }
			s.querySelector('.conseil').textContent = !c ? '' : c === VOIR ? '📏 Mesure hors du guide des tailles : le club vous aidera à choisir.' : '📏 Taille conseillée : ' + c;
			if (sel.value && sel.value !== SANS) total += a.prix;
		});
		var pi = f.querySelector('[data-pass]'), pn = f.querySelector('[name=passeport]:checked');
		if (pi) pi.hidden = !pn || pn.value !== 'non' || !pi.textContent;
		document.getElementById('total').textContent = total.toLocaleString('fr-FR', { style: 'currency', currency: 'EUR' });
	}
	f.addEventListener('change', function (e) { if (e.target.hasAttribute('data-t')) e.target.dataset.main = '1'; maj(); });
	f.addEventListener('input', maj);
	f.addEventListener('submit', function () { var b = f.querySelector('button'); setTimeout(function () { b.disabled = true; }, 0); });
	window.addEventListener('pageshow', function () { f.querySelector('button').disabled = false; maj(); });
	var x = document.querySelector('.faute'); if (x) x.scrollIntoView({ block: 'center' });
	maj();
})();
</script>
</body></html>
		<?php
		exit;
	}
}
