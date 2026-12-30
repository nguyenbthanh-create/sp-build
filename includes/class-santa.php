<?php
/**
 * Santa secret (02/12/2026).
 *
 * Déroulement : le bureau invite (cases à cocher), chacun s'inscrit jusqu'à la date limite, puis le
 * bureau range les inscrits dans des groupes, pose les interdictions, lance le tirage et l'envoie.
 *
 * - Groupes libres, sans lien avec la catégorie d'entraînement ; un tirage par groupe.
 * - Interdictions : « bloc » (personne n'y tire personne, dans les deux sens) ou « sens unique ».
 *   Les adhérents ayant la même adresse e-mail sont proposés comme bloc, jamais imposés.
 * - Le tirage n'est jamais affiché au bureau (il joue aussi). Accès de secours, personne par
 *   personne, noté dans le journal du Santa.
 * - Chaque participant a une page personnelle (?sp_santa=CLÉ) : inscription, idées de cadeau, carte
 *   à retourner. L'e-mail ne porte que ce lien, jamais le nom tiré (la file d'envoi garde les
 *   messages). Un adhérent retrouve la page depuis l'application et sa fiche ; un entraîneur ou un
 *   membre du bureau non adhérent n'a que le lien reçu.
 * - Réglage « espace » : le bouton d'inscription apparaît dans l'espace de l'adhérent dès son ajout à la
 *   liste, sans attendre l'e-mail d'invitation.
 * - Désistement après l'envoi : on change le moins de tirages possible (une personne, au pire deux).
 * - Inscription après l'envoi (06/12/2026) : la personne entre dans un groupe, un seul tirage change.
 * - Inscription tardive ou désistement (07/12/2026) : le tirage changé est pris d'abord chez quelqu'un
 *   qui n'a pas encore ouvert sa carte (pas d'e-mail, rien ne se voit) ; sinon chez n'importe qui.
 * - Les tirages, idées de cadeau et accords s'effacent PURGE_JOURS jours après l'échange.
 *
 * @package SP_Build
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class SP_Cal_Santa {

	private static ?self $instance = null;
	private $db;

	const PAGE           = 'sp-cal-santa';
	const SCHEMA_VERSION = '2'; // 2 : colonne espace
	const CAP            = SP_Cal_Roles::CAP_GESTION_ADHESIONS;
	const CAP_SECOURS    = 'manage_options';
	const HOOK_PURGE     = 'sp_cal_santa_purge';
	const PURGE_JOURS    = 30;
	const MIN_GROUPE     = 3;
	const MAX_ENVIES     = 500;

	const STATUTS = [
		'ouvert' => 'En préparation / inscriptions',
		'tire'   => 'Tirage fait, pas envoyé',
		'envoye' => 'Tirage envoyé',
		'clos'   => 'Terminé (tirages effacés)',
	];

	const REPONSES = [
		'invite' => 'Pas de réponse',
		'oui'    => 'Participe',
		'non'    => 'Ne participe pas',
	];

	public static function get_instance( $db = null ): self {
		if ( self::$instance === null ) self::$instance = new self( $db );
		return self::$instance;
	}

	private function __construct( $db = null ) {
		$this->db = $db;
		SP_Cal_Schema::enregistrer( 'Santa secret', [ $this, 'maybe_create_tables' ] );
		add_action( 'admin_menu', [ $this, 'register_menu' ], 20 );
		add_action( 'admin_post_sp_santa', [ $this, 'handle' ] );
		add_action( 'template_redirect', [ $this, 'maybe_render_page' ], 1 );
		add_action( 'sp_cal_fiche_membre_apres_grade', [ $this, 'render_bloc_adherent' ], 5 );
		add_action( 'init', [ $this, 'programmer_purge' ] );
		add_action( self::HOOK_PURGE, [ $this, 'purger' ] );
	}

	// ══════════════════════════════════════════════════════════════
	// SCHÉMA
	// ══════════════════════════════════════════════════════════════

	private static function t(): string   { global $wpdb; return $wpdb->prefix . 'sp_cal_santa'; }
	private static function t_p(): string { global $wpdb; return $wpdb->prefix . 'sp_cal_santa_participants'; }

	private function table_eleves(): string {
		global $wpdb;
		return $this->db ? $this->db->table_eleves() : $wpdb->prefix . 'sp_cal_eleves';
	}

	private function table_trainers(): string {
		global $wpdb;
		return $this->db ? $this->db->table_trainers() : $wpdb->prefix . 'sp_cal_trainers';
	}

	private static function pret(): bool {
		return get_option( 'sp_santa_schema_version' ) === self::SCHEMA_VERSION;
	}

	public function maybe_create_tables(): void {
		if ( self::pret() ) return;
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( 'CREATE TABLE ' . self::t() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			titre varchar(150) NOT NULL DEFAULT '',
			statut varchar(10) NOT NULL DEFAULT 'ouvert',
			public varchar(10) NOT NULL DEFAULT 'adherents',
			espace tinyint(1) NOT NULL DEFAULT 0,
			limite datetime NOT NULL,
			echange_le date DEFAULT NULL,
			lieu varchar(150) NOT NULL DEFAULT '',
			budget varchar(60) NOT NULL DEFAULT '',
			message text NULL,
			regles longtext NULL,
			journal longtext NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id)
		) $charset;" );

		dbDelta( 'CREATE TABLE ' . self::t_p() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			santa_id bigint(20) unsigned NOT NULL,
			type varchar(10) NOT NULL DEFAULT 'eleve',
			ref_id bigint(20) unsigned NOT NULL DEFAULT 0,
			cle char(32) NOT NULL,
			reponse varchar(10) NOT NULL DEFAULT 'invite',
			groupe varchar(60) NOT NULL DEFAULT '',
			accord varchar(120) NOT NULL DEFAULT '',
			accord_le datetime DEFAULT NULL,
			envies text NULL,
			tire_id bigint(20) unsigned DEFAULT NULL,
			invite_le datetime DEFAULT NULL,
			relance_le datetime DEFAULT NULL,
			repondu_le datetime DEFAULT NULL,
			envoye_le datetime DEFAULT NULL,
			vu_le datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY cle (cle),
			UNIQUE KEY personne (santa_id,type,ref_id)
		) $charset;" );

		foreach ( [ self::t(), self::t_p() ] as $t ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
				throw new \RuntimeException( 'table du Santa secret non créée' );
			}
		}
		update_option( 'sp_santa_schema_version', self::SCHEMA_VERSION );
	}

	// ══════════════════════════════════════════════════════════════
	// TIRAGE (fonctions pures, testées dans outils/tests/SantaTest.php)
	// ══════════════════════════════════════════════════════════════

	/**
	 * Interdictions : [ donneur => [ destinataire => true ] ].
	 *
	 * @param array[] $regles [ 't' => 'bloc', 'p' => [ids] ] ou [ 't' => 'sens', 'de' => id, 'vers' => [ids] ]
	 */
	public static function interdits( array $regles ): array {
		$out = [];
		foreach ( $regles as $r ) {
			if ( ( $r['t'] ?? '' ) === 'bloc' ) {
				$p = array_map( 'intval', (array) ( $r['p'] ?? [] ) );
				foreach ( $p as $a ) foreach ( $p as $b ) if ( $a !== $b ) $out[ $a ][ $b ] = true;
			} elseif ( ( $r['t'] ?? '' ) === 'sens' ) {
				$de = (int) ( $r['de'] ?? 0 );
				foreach ( (array) ( $r['vers'] ?? [] ) as $b ) if ( (int) $b !== $de ) $out[ $de ][ (int) $b ] = true;
			}
		}
		return $out;
	}

	/** Destinataires possibles de chacun : [ id => [ids] ]. */
	public static function possibles( array $ids, array $interdits ): array {
		$out = [];
		foreach ( $ids as $a ) {
			$out[ $a ] = [];
			foreach ( $ids as $b ) if ( $a !== $b && empty( $interdits[ $a ][ $b ] ) ) $out[ $a ][] = $b;
		}
		return $out;
	}

	/**
	 * Tire au sort : chacun donne à un autre et reçoit d'un autre, sans interdit. Trouve toujours un
	 * tirage s'il en existe un (couplage parfait sur un ordre mélangé) ; parmi plusieurs essais, garde
	 * celui qui a le moins de paires croisées (A offre à B et B à A).
	 *
	 * @return array<int,int>|null [ donneur => destinataire ], null si les interdictions l'empêchent
	 */
	public static function tirer( array $ids, array $interdits, int $essais = 60 ): ?array {
		if ( count( $ids ) < 2 ) return null;
		$possibles = self::possibles( $ids, $interdits );
		$meilleur  = null;
		$croises   = PHP_INT_MAX;
		for ( $n = 0; $n < $essais; $n++ ) {
			$ordre = self::melanger( $ids );
			$liste = array_map( [ __CLASS__, 'melanger' ], $possibles );
			$recu  = []; // destinataire => donneur
			foreach ( $ordre as $a ) {
				$vus = [];
				if ( ! self::placer( $a, $liste, $recu, $vus ) ) return null;
			}
			$tirage = array_flip( $recu );
			$c      = self::nb_croises( $tirage );
			if ( $c < $croises ) {
				$meilleur = $tirage;
				$croises  = $c;
			}
			if ( $croises === 0 ) break;
		}
		return $meilleur;
	}

	private static function placer( int $a, array $liste, array &$recu, array &$vus ): bool {
		foreach ( $liste[ $a ] as $b ) {
			if ( isset( $vus[ $b ] ) ) continue;
			$vus[ $b ] = true;
			if ( ! isset( $recu[ $b ] ) || self::placer( $recu[ $b ], $liste, $recu, $vus ) ) {
				$recu[ $b ] = $a;
				return true;
			}
		}
		return false;
	}

	/** Mélange au hasard (générateur sûr : le tirage ne doit pas être prévisible). */
	private static function melanger( array $l ): array {
		$l = array_values( $l );
		for ( $i = count( $l ) - 1; $i > 0; $i-- ) {
			$j = random_int( 0, $i );
			[ $l[ $i ], $l[ $j ] ] = [ $l[ $j ], $l[ $i ] ];
		}
		return $l;
	}

	public static function nb_croises( array $tirage ): int {
		$n = 0;
		foreach ( $tirage as $a => $b ) if ( $a < $b && ( $tirage[ $b ] ?? 0 ) === $a ) $n++;
		return $n;
	}

	/**
	 * Désistement de $x après le tirage : celui qui devait lui offrir reprend son destinataire ; si
	 * c'est interdit (ou si c'est lui-même), un échange avec une seule autre personne.
	 *
	 * L'autre personne de l'échange est prise d'abord parmi celles qui n'ont pas encore ouvert leur
	 * carte (le changement ne se voit pas), puis, si c'est bloquant, parmi toutes.
	 *
	 * @param array<int,int>  $tirage [ donneur => destinataire ] du groupe, $x compris
	 * @param array<int,bool> $vus    [ id => true ] participants ayant déjà ouvert leur carte
	 * @return array<int,int>|null tirages à changer, null si aucun arrangement simple
	 */
	public static function remplacer( array $tirage, int $x, array $interdits, array $vus = [] ): ?array {
		if ( ! isset( $tirage[ $x ] ) ) return null;
		$r = $tirage[ $x ];
		$g = array_search( $x, $tirage, true );
		if ( $g === false ) return null;
		if ( $g !== $r && empty( $interdits[ $g ][ $r ] ) ) return [ $g => $r ];
		$autres = array_diff_key( $tirage, [ $x => 0, $g => 0 ] );
		foreach ( self::pas_vus_d_abord( array_keys( $autres ), $vus ) as $a ) {
			$b = $autres[ $a ];
			if ( $b !== $g && $a !== $r && empty( $interdits[ $g ][ $b ] ) && empty( $interdits[ $a ][ $r ] ) ) {
				return [ $g => $b, $a => $r ];
			}
		}
		return null;
	}

	/**
	 * Inscription de $x après l'envoi : une personne A du groupe lui offre désormais, et $x offre à
	 * l'ancien destinataire de A. Un seul tirage déjà envoyé change (celui de A). A est pris d'abord
	 * parmi ceux qui n'ont pas encore ouvert leur carte, puis, si c'est bloquant, parmi tous.
	 *
	 * @param array<int,int>  $tirage [ donneur => destinataire ] du groupe, sans $x
	 * @param array<int,bool> $vus    [ id => true ] participants ayant déjà ouvert leur carte
	 * @return array<int,int>|null [ A => $x, $x => ancien destinataire de A ], null si aucun A possible
	 */
	public static function inserer( array $tirage, int $x, array $interdits, array $vus = [] ): ?array {
		if ( isset( $tirage[ $x ] ) || in_array( $x, $tirage, true ) || count( $tirage ) < 2 ) return null;
		foreach ( self::pas_vus_d_abord( array_keys( $tirage ), $vus ) as $a ) {
			$b = $tirage[ $a ];
			if ( empty( $interdits[ $a ][ $x ] ) && empty( $interdits[ $x ][ $b ] ) ) return [ $a => $x, $x => $b ];
		}
		return null;
	}

	/** Les ids mélangés, ceux qui n'ont pas encore ouvert leur carte en premier. */
	public static function pas_vus_d_abord( array $ids, array $vus ): array {
		$pas_vus = array_values( array_filter( $ids, static function ( $i ) use ( $vus ) { return empty( $vus[ $i ] ); } ) );
		return array_merge( self::melanger( $pas_vus ), self::melanger( array_values( array_diff( $ids, $pas_vus ) ) ) );
	}

	/** Chacun des $ids donne une fois et reçoit une fois, dans la même liste. */
	public static function tirage_coherent( array $tirage, array $ids ): bool {
		$d = array_keys( $tirage );
		$r = array_values( $tirage );
		sort( $d );
		sort( $r );
		sort( $ids );
		foreach ( $tirage as $a => $b ) if ( $a === $b ) return false;
		return $d === $ids && $r === $ids;
	}

	/** Groupes d'au moins deux personnes ayant la même adresse : [ [ids], … ]. */
	public static function familles( array $emails ): array {
		$par = [];
		foreach ( $emails as $id => $e ) if ( $e !== '' ) $par[ $e ][] = $id;
		return array_values( array_filter( $par, static function ( $l ) { return count( $l ) > 1; } ) );
	}

	/** Âge à une date (même lecture que SP_Cal_Passages::age_a()), null si l'année manque. */
	public static function age( $el, string $date ): ?int {
		$an = intval( $el->annee_naissance ?? 0 );
		$dn = (string) ( $el->date_naissance ?? '' );
		if ( ! $an && preg_match( '#^\d{1,2}/\d{1,2}/(\d{4})$#', $dn, $m ) ) $an = intval( $m[1] );
		if ( ! $an ) return null;
		$age = intval( substr( $date, 0, 4 ) ) - $an;
		if ( preg_match( '#^(\d{1,2})/(\d{1,2})#', $dn, $m ) && sprintf( '%02d%02d', $m[2], $m[1] ) > str_replace( '-', '', substr( $date, 5, 5 ) ) ) $age--;
		return $age >= 0 ? $age : null;
	}

	// ══════════════════════════════════════════════════════════════
	// DONNÉES
	// ══════════════════════════════════════════════════════════════

	private static function maintenant(): string { return (string) current_time( 'mysql' ); }

	private function santa( int $id ) {
		global $wpdb;
		$s = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE id = %d', $id ) );
		if ( $s ) {
			$s->id     = (int) $s->id;
			$s->regles = json_decode( (string) $s->regles, true ) ?: [];
		}
		return $s;
	}

	private static function inscriptions_ouvertes( $s ): bool {
		return $s->statut === 'ouvert' && $s->limite > self::maintenant();
	}

	/**
	 * Participants d'un Santa, avec leur identité lue sur la fiche : nom, email, mineur, actif.
	 * Un entraîneur est un adulte. Sans année de naissance, un adhérent est traité comme mineur.
	 *
	 * @return array<int,object> par id de participant, triés par nom
	 */
	private function participants( int $santa_id, int $seul = 0 ): array {
		global $wpdb;
		$sql  = 'SELECT * FROM ' . self::t_p() . ' WHERE santa_id = %d' . ( $seul ? ' AND id = ' . $seul : '' );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, $santa_id ) );
		$refs = [ 'eleve' => [], 'trainer' => [] ];
		foreach ( $rows as $r ) $refs[ $r->type ][] = (int) $r->ref_id;
		$fiches = [ 'eleve' => [], 'trainer' => [] ];
		foreach ( [ 'eleve' => $this->table_eleves(), 'trainer' => $this->table_trainers() ] as $type => $table ) {
			if ( ! $refs[ $type ] ) continue;
			foreach ( (array) $wpdb->get_results( "SELECT * FROM $table WHERE id IN (" . implode( ',', $refs[ $type ] ) . ')' ) as $f ) {
				$fiches[ $type ][ (int) $f->id ] = $f;
			}
		}
		$out = [];
		foreach ( $rows as $r ) {
			$f          = $fiches[ $r->type ][ (int) $r->ref_id ] ?? null;
			$r->id      = (int) $r->id;
			$r->tire_id = (int) $r->tire_id;
			$r->fiche   = $f;
			$r->actif   = $f && (int) ( $f->actif ?? 0 ) === 1;
			self::identite( $r, $f );
			$out[ $r->id ] = $r;
		}
		uasort( $out, static function ( $a, $b ) { return strcoll( mb_strtolower( $a->tri ), mb_strtolower( $b->tri ) ); } );
		return $out;
	}

	private static function identite( object $r, $f ): void {
		if ( ! $f ) {
			$r->nom    = 'Fiche supprimée';
			$r->prenom = '';
			$r->tri    = 'zzz';
			$r->email  = '';
			$r->mineur = false;
			$r->sans_age = false;
			return;
		}
		if ( $r->type === 'trainer' ) {
			$r->nom    = (string) ( ( $f->nom_public ?? '' ) ?: $f->nom );
			$r->prenom = $r->nom;
			$r->tri    = $r->nom;
			$r->email  = strtolower( trim( (string) ( $f->email ?? '' ) ) );
			$r->mineur = false;
			$r->sans_age = false;
		} else {
			$r->nom    = trim( $f->prenom . ' ' . mb_strtoupper( (string) $f->nom ) );
			$r->prenom = (string) $f->prenom;
			$r->tri    = $f->nom . ' ' . $f->prenom;
			$r->email  = SpCalPro_DB::cle_famille( $f );
			$age        = self::age( $f, (string) current_time( 'Y-m-d' ) );
			$r->mineur  = $age === null || $age < 18;
			$r->sans_age = $age === null;
		}
		if ( ! is_email( $r->email ) ) $r->email = '';
	}

	/** Ids des participants inscrits, par groupe : [ groupe => [ids] ]. */
	private static function par_groupe( array $parts ): array {
		$out = [];
		foreach ( $parts as $p ) if ( $p->reponse === 'oui' ) $out[ $p->groupe ][] = $p->id;
		ksort( $out );
		return $out;
	}

	private static function nom_groupe( string $g ): string {
		return $g === '' ? 'Sans groupe' : $g;
	}

	/** @return array{0:string[],1:string[]} ce qui bloque le tirage, ce qui est à savoir */
	private static function controle( object $s, array $parts ): array {
		$bloque  = [];
		$alertes = [];
		$groupes = self::par_groupe( $parts );
		if ( ! $groupes ) $bloque[] = 'Personne ne participe pour le moment.';
		if ( $s->limite > self::maintenant() ) $bloque[] = 'Les inscriptions sont encore ouvertes.';
		$interdits = self::interdits( $s->regles );
		foreach ( $parts as $p ) {
			if ( $p->reponse !== 'oui' ) continue;
			if ( ! $p->actif ) $bloque[] = $p->nom . ' n\'a plus de fiche active : indiquez « Ne participe pas ».';
			if ( $p->email === '' ) $alertes[] = $p->nom . ' n\'a pas d\'adresse e-mail valide : ' . ( $p->type === 'eleve' ? 'sa carte restera dans son espace, sans e-mail.' : 'il faudra lui transmettre son lien.' );
		}
		foreach ( $groupes as $g => $ids ) {
			$nom = self::nom_groupe( (string) $g );
			if ( count( $ids ) < self::MIN_GROUPE ) {
				$bloque[] = "« $nom » : " . count( $ids ) . ' participant(s), il en faut au moins ' . self::MIN_GROUPE . '.';
				continue;
			}
			if ( self::tirer( $ids, $interdits, 1 ) === null ) {
				$bloque[] = "« $nom » : aucun tirage possible avec ces interdictions.";
				continue;
			}
			$seuls = count( array_filter( self::possibles( $ids, $interdits ), static function ( $l ) { return count( $l ) === 1; } ) );
			if ( $seuls ) $alertes[] = "« $nom » : $seuls participant(s) n'ont qu'une seule personne possible, leur tirage se devine.";
		}
		if ( count( $groupes ) > 1 && isset( $groupes[''] ) ) $alertes[] = count( $groupes[''] ) . ' participant(s) sans groupe seront tirés ensemble.';
		return [ $bloque, $alertes ];
	}

	/** @return array<int,bool> [ id => true ] participants ayant déjà ouvert leur carte */
	private static function vus( array $parts ): array {
		$v = [];
		foreach ( $parts as $p ) if ( $p->vu_le ) $v[ (int) $p->id ] = true;
		return $v;
	}

	private static function discrets( int $n ): string {
		return $n ? ', dont ' . $n . ' carte(s) pas encore ouverte(s) : sans e-mail' : '';
	}

	/** Adresse de la page personnelle. */
	private static function lien( object $p ): string {
		return add_query_arg( 'sp_santa', $p->cle, home_url( '/' ) );
	}

	private static function fr( ?string $mysql, bool $heure = true ): string {
		return $mysql ? mysql2date( $heure ? 'd/m/Y à H\hi' : 'd/m/Y', $mysql ) : '';
	}

	private function journaliser( int $id, string $texte ): void {
		global $wpdb;
		$j   = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT journal FROM ' . self::t() . ' WHERE id = %d', $id ) ), true ) ?: [];
		$j[] = [ self::maintenant(), wp_get_current_user()->display_name, $texte ];
		$wpdb->update( self::t(), [ 'journal' => wp_json_encode( array_slice( $j, -100 ), JSON_UNESCAPED_UNICODE ) ], [ 'id' => $id ] );
	}

	/** Un changement après le tirage (pas encore envoyé) l'annule. @return bool tirage annulé */
	private function annuler_tirage( object $s ): bool {
		global $wpdb;
		if ( $s->statut !== 'tire' ) return false;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t_p() . ' SET tire_id = NULL WHERE santa_id = %d', $s->id ) );
		$wpdb->update( self::t(), [ 'statut' => 'ouvert' ], [ 'id' => $s->id ] );
		$s->statut = 'ouvert';
		$this->journaliser( $s->id, 'Tirage annulé (modification ou nouveau tirage)' );
		return true;
	}

	// ══════════════════════════════════════════════════════════════
	// EFFACEMENT APRÈS NOËL
	// ══════════════════════════════════════════════════════════════

	public function programmer_purge(): void {
		if ( ! wp_next_scheduled( self::HOOK_PURGE ) ) wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK_PURGE );
	}

	public function purger(): void {
		if ( ! self::pret() ) return;
		global $wpdb;
		$avant = gmdate( 'Y-m-d', current_time( 'timestamp' ) - self::PURGE_JOURS * DAY_IN_SECONDS );
		$ids   = $wpdb->get_col( $wpdb->prepare(
			'SELECT id FROM ' . self::t() . " WHERE statut <> 'clos' AND COALESCE( echange_le, DATE( limite ) ) < %s", $avant
		) );
		foreach ( $ids as $id ) $this->clore( (int) $id );
	}

	private function clore( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t_p() . " SET tire_id = NULL, envies = NULL, accord = '' WHERE santa_id = %d", $id ) );
		$wpdb->update( self::t(), [ 'statut' => 'clos', 'regles' => null ], [ 'id' => $id ] );
		$this->journaliser( $id, 'Tirages, idées de cadeau, accords et interdictions effacés' );
	}

	// ══════════════════════════════════════════════════════════════
	// E-MAILS (jamais le nom tiré)
	// ══════════════════════════════════════════════════════════════

	private static function entetes(): array { return [ 'Content-Type: text/plain; charset=UTF-8' ]; }

	/** Invitation ou rappel : un seul message par adresse, un lien par personne. @return array[] lot */
	private static function mails_invitation( object $s, array $parts, bool $rappel ): array {
		$par = [];
		foreach ( $parts as $p ) if ( $p->email !== '' ) $par[ $p->email ][] = $p;
		$club = wp_specialchars_decode( get_option( 'blogname', 'Club' ), ENT_QUOTES );
		$lot  = [];
		foreach ( $par as $email => $liste ) {
			$corps = "Bonjour,\n\n"
				. ( $rappel ? "Rappel : il reste peu de temps pour répondre au " : 'Vous êtes invité(e) au ' ) . $s->titre . " du club.\n"
				. ( trim( (string) $s->message ) !== '' ? "\n" . trim( $s->message ) . "\n" : '' )
				. "\nRéponse avant le " . self::fr( $s->limite ) . ".\n"
				. ( $s->budget !== '' ? 'Budget : ' . $s->budget . "\n" : '' )
				. ( $s->echange_le ? 'Échange des cadeaux : ' . self::fr( $s->echange_le, false ) . ( $s->lieu !== '' ? ', ' . $s->lieu : '' ) . "\n" : '' )
				. "\n";
			foreach ( $liste as $p ) $corps .= '➜ ' . $p->prenom . ' : ' . self::lien( $p ) . "\n";
			$corps .= "\nPour un mineur, l'accord d'un parent est demandé sur la page.\nCe lien est personnel : ne le partagez pas.\n\n-- \n" . $club;
			$lot[]  = [ $email, '[' . $club . '] 🎅 ' . ( $rappel ? 'Rappel : ' : '' ) . $s->titre, $corps, self::entetes() ];
		}
		return $lot;
	}

	/** Résultat : un message par participant, avec le lien vers sa carte. @return array|null */
	private static function mail_resultat( object $s, object $p, bool $change = false, string $raison = 'd\'un désistement' ): ?array {
		if ( $p->email === '' ) return null;
		$club  = wp_specialchars_decode( get_option( 'blogname', 'Club' ), ENT_QUOTES );
		$corps = "Bonjour,\n\n"
			. ( $change
				? "À la suite {$raison}, le tirage de {$p->prenom} pour le {$s->titre} a changé. L'ancien ne compte plus.\n"
				: "Le tirage de {$p->prenom} pour le {$s->titre} est prêt !\n" )
			. "Ouvrez la carte, à l'abri des regards :\n\n➜ " . self::lien( $p ) . "\n\n"
			. ( $s->budget !== '' ? 'Budget : ' . $s->budget . "\n" : '' )
			. ( $s->echange_le ? 'Échange des cadeaux : ' . self::fr( $s->echange_le, false ) . ( $s->lieu !== '' ? ', ' . $s->lieu : '' ) . "\n" : '' )
			. "\nCe lien est personnel : ne le partagez pas.\n\n-- \n" . $club;
		return [ $p->email, '[' . $club . '] 🎁 ' . $s->titre . ' : ' . ( $change ? 'nouveau tirage' : 'le tirage' ) . ' de ' . $p->prenom, $corps, self::entetes() ];
	}

	/** « 42 e-mails, 180 restent possibles aujourd'hui ». */
	private static function prevision( int $n ): string {
		$reste = max( 0, SP_Cal_Mail_Queue::quota_jour() - SP_Cal_Mail_Queue::envoyes_aujourdhui() - SP_Cal_Mail_Queue::nb_en_attente() );
		return $n . ' e-mail' . ( $n > 1 ? 's' : '' ) . ', ' . $reste . ' encore possibles aujourd\'hui'
			. ( $n > $reste ? ' : le reste partira demain' : '' );
	}

	private static function bilan( array $r ): string {
		return $r['envoyes'] . ' e-mail(s) parti(s)' . ( $r['en_file'] ? ', ' . $r['en_file'] . ' en file d\'envoi' : '' )
			. ( $r['echecs'] ? ', échec pour : ' . implode( ', ', array_keys( $r['echecs'] ) ) : '' ) . '.';
	}

	// ══════════════════════════════════════════════════════════════
	// BUREAU : ACTIONS
	// ══════════════════════════════════════════════════════════════

	public function register_menu(): void {
		add_submenu_page( 'sp-cal-pro', 'Santa secret', 'Santa secret', self::CAP, self::PAGE, [ $this, 'render_page' ] );
	}

	private static function url( int $id = 0 ): string {
		return add_query_arg( array_filter( [ 'page' => self::PAGE, 'santa' => $id ] ), admin_url( 'admin.php' ) );
	}

	private function retour( int $id, string $msg, bool $ok = true ): void {
		set_transient( 'sp_santa_msg_' . get_current_user_id(), [ $ok, $msg ], 120 );
		wp_safe_redirect( self::url( $id ) );
		exit;
	}

	public function handle(): void {
		if ( ! current_user_can( self::CAP ) ) wp_die( 'Accès refusé.', 403 );
		$id = (int) ( $_POST['santa'] ?? 0 );
		check_admin_referer( 'sp_santa_' . $id );
		if ( ! self::pret() ) $this->retour( 0, 'Tables pas encore créées : rechargez la page.', false );
		$faire = sanitize_key( $_POST['faire'] ?? '' );
		if ( $faire === 'enregistrer' ) $this->act_enregistrer( $id );
		$s = $this->santa( $id );
		if ( ! $s ) $this->retour( 0, 'Santa introuvable.', false );
		$permis = [
			'inviter'   => [ 'ouvert', 'tire' ],
			'invits'    => [ 'ouvert' ],
			'relancer'  => [ 'ouvert' ],
			'cloturer'  => [ 'ouvert' ],
			'lot'       => [ 'ouvert', 'tire' ],
			'famille'   => [ 'ouvert', 'tire' ],
			'regle'     => [ 'ouvert', 'tire' ],
			'tirer'     => [ 'ouvert', 'tire' ],
			'envoyer'   => [ 'tire' ],
			'desister'  => [ 'envoye' ],
			'ajouter'   => [ 'envoye' ],
			'renvoyer'  => [ 'envoye' ],
			'secours'   => [ 'envoye' ],
			'offrant'   => [ 'envoye' ],
			'clore'     => [ 'envoye' ],
			'supprimer' => [ 'ouvert', 'tire', 'envoye', 'clos' ],
		];
		if ( ! in_array( $s->statut, $permis[ $faire ] ?? [], true ) ) $this->retour( $id, 'Action impossible à cette étape.', false );
		$this->{ 'act_' . $faire }( $s );
	}

	private static function texte( string $cle, int $max ): string {
		return mb_substr( sanitize_text_field( wp_unslash( $_POST[ $cle ] ?? '' ) ), 0, $max );
	}

	private function act_enregistrer( int $id ): void {
		global $wpdb;
		$s      = $id ? $this->santa( $id ) : null;
		if ( $id && ( ! $s || $s->statut === 'clos' ) ) $this->retour( 0, 'Modification impossible.', false );
		$limite = str_replace( 'T', ' ', self::texte( 'limite', 16 ) );
		$date   = self::texte( 'echange_le', 10 );
		$d      = [
			'titre'      => self::texte( 'titre', 150 ) ?: 'Santa secret',
			'echange_le' => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : null,
			'lieu'       => self::texte( 'lieu', 150 ),
			'budget'     => self::texte( 'budget', 60 ),
			'message'    => mb_substr( sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) ), 0, 1500 ),
		];
		$annule = false;
		if ( ! $s || $s->statut !== 'envoye' ) {
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $limite ) ) $this->retour( $id, 'Date limite à saisir.', false );
			$d['limite'] = $limite . ':00';
			$d['public'] = ( $_POST['public'] ?? '' ) === 'tous' ? 'tous' : 'adherents';
			$d['espace'] = empty( $_POST['espace'] ) ? '0' : '1';
			if ( $s && $d['limite'] > self::maintenant() ) $annule = $this->annuler_tirage( $s );
		}
		// Formats explicites : wpdb force en nombre toute colonne nommée « public » (wp_blogs), « tous » devenait 0.
		if ( $s ) {
			if ( $wpdb->update( self::t(), $d, [ 'id' => $id ], array_fill( 0, count( $d ), '%s' ), [ '%d' ] ) === false ) $this->retour( $id, 'Enregistrement impossible.', false );
		} else {
			$d['created_at'] = self::maintenant();
			$wpdb->insert( self::t(), $d, array_fill( 0, count( $d ), '%s' ) );
			$id = (int) $wpdb->insert_id;
			if ( ! $id ) $this->retour( 0, 'Enregistrement impossible.', false );
		}
		$this->retour( $id, 'Réglages enregistrés.' . ( $annule ? ' Inscriptions rouvertes : le tirage a été annulé.' : '' ) );
	}

	private function act_inviter( object $s ): void {
		global $wpdb;
		$n = 0;
		foreach ( (array) wp_unslash( $_POST['qui'] ?? [] ) as $v ) {
			if ( ! preg_match( '/^(eleve|trainer):(\d+)$/', (string) $v, $m ) ) continue;
			if ( $m[1] === 'trainer' && $s->public !== 'tous' ) continue;
			$t = $m[1] === 'eleve' ? $this->table_eleves() : $this->table_trainers();
			if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE id = %d AND actif = 1", (int) $m[2] ) ) ) continue;
			$n += (int) $wpdb->query( $wpdb->prepare(
				'INSERT IGNORE INTO ' . self::t_p() . ' (santa_id, type, ref_id, cle) VALUES (%d, %s, %d, %s)',
				$s->id, $m[1], (int) $m[2], bin2hex( random_bytes( 16 ) )
			) );
		}
		$this->retour( $s->id, $n . ' personne(s) ajoutée(s). Aucun e-mail envoyé.', $n > 0 );
	}

	private function act_invits( object $s ): void {
		global $wpdb;
		if ( ! self::inscriptions_ouvertes( $s ) ) $this->retour( $s->id, 'La date limite est passée : modifiez-la d\'abord.', false );
		$cible = array_filter( $this->participants( $s->id ), static function ( $p ) { return ! $p->invite_le && $p->actif && $p->reponse === 'invite'; } );
		$r     = SP_Cal_Mail_Queue::envoyer_lot( self::mails_invitation( $s, $cible, false ), 'Santa secret : invitations' );
		foreach ( $cible as $p ) if ( ! isset( $r['echecs'][ $p->email ] ) ) $wpdb->update( self::t_p(), [ 'invite_le' => self::maintenant() ], [ 'id' => $p->id ] );
		$this->journaliser( $s->id, 'Invitations envoyées à ' . count( $cible ) . ' personne(s)' );
		$this->retour( $s->id, 'Invitations : ' . self::bilan( $r ), ! $r['echecs'] );
	}

	private function act_relancer( object $s ): void {
		global $wpdb;
		if ( ! self::inscriptions_ouvertes( $s ) ) $this->retour( $s->id, 'La date limite est passée.', false );
		$cible = array_filter( $this->participants( $s->id ), static function ( $p ) { return $p->invite_le && $p->actif && $p->reponse === 'invite'; } );
		$r     = SP_Cal_Mail_Queue::envoyer_lot( self::mails_invitation( $s, $cible, true ), 'Santa secret : rappel' );
		foreach ( $cible as $p ) if ( ! isset( $r['echecs'][ $p->email ] ) ) $wpdb->update( self::t_p(), [ 'relance_le' => self::maintenant() ], [ 'id' => $p->id ] );
		$this->journaliser( $s->id, 'Rappel envoyé à ' . count( $cible ) . ' personne(s)' );
		$this->retour( $s->id, 'Rappel : ' . self::bilan( $r ), ! $r['echecs'] );
	}

	private function act_cloturer( object $s ): void {
		global $wpdb;
		$wpdb->update( self::t(), [ 'limite' => self::maintenant() ], [ 'id' => $s->id ] );
		$this->journaliser( $s->id, 'Inscriptions clôturées' );
		$this->retour( $s->id, 'Inscriptions clôturées.' );
	}

	/** Action sur les personnes cochées : réponse, groupe, interdiction, retrait. */
	private function act_lot( object $s ): void {
		global $wpdb;
		$parts = $this->participants( $s->id );
		$ids   = array_values( array_intersect( array_unique( array_map( 'intval', (array) ( $_POST['p'] ?? [] ) ) ), array_keys( $parts ) ) );
		$quoi  = sanitize_key( $_POST['quoi'] ?? '' );
		if ( ! $ids ) $this->retour( $s->id, 'Cochez au moins une personne.', false );
		$msg = '';
		switch ( $quoi ) {
			case 'groupe':
				$g = self::texte( 'groupe', 60 );
				foreach ( $ids as $i ) $wpdb->update( self::t_p(), [ 'groupe' => $g ], [ 'id' => $i ] );
				$msg = count( $ids ) . ' personne(s) rangée(s) dans « ' . self::nom_groupe( $g ) . ' ».';
				break;
			case 'oui':
				$accord = ! empty( $_POST['accord'] );
				$sautes = [];
				foreach ( $ids as $i ) {
					if ( $parts[ $i ]->mineur && $parts[ $i ]->accord === '' && ! $accord ) {
						$sautes[] = $parts[ $i ]->nom;
						continue;
					}
					$d = [ 'reponse' => 'oui', 'repondu_le' => self::maintenant() ];
					if ( $parts[ $i ]->mineur && $parts[ $i ]->accord === '' ) $d += [ 'accord' => 'Reçu par le bureau', 'accord_le' => self::maintenant() ];
					$wpdb->update( self::t_p(), $d, [ 'id' => $i ] );
				}
				$msg = ( count( $ids ) - count( $sautes ) ) . ' inscription(s).' . ( $sautes ? ' Accord d\'un parent manquant : ' . implode( ', ', $sautes ) . '.' : '' );
				break;
			case 'non':
				foreach ( $ids as $i ) $wpdb->update( self::t_p(), [ 'reponse' => 'non', 'repondu_le' => self::maintenant() ], [ 'id' => $i ] );
				$msg = count( $ids ) . ' personne(s) ne participe(nt) pas.';
				break;
			case 'retirer':
				foreach ( $ids as $i ) $wpdb->delete( self::t_p(), [ 'id' => $i ] );
				$s->regles = self::sans_personnes( $s->regles, $ids );
				$this->ecrire_regles( $s );
				$msg = count( $ids ) . ' personne(s) retirée(s).';
				break;
			case 'bloc':
				if ( count( $ids ) < 2 ) $this->retour( $s->id, 'Cochez au moins deux personnes.', false );
				$s->regles[] = [ 't' => 'bloc', 'p' => $ids ];
				$this->ecrire_regles( $s );
				$msg = 'Interdiction ajoutée : ces personnes ne se tirent pas entre elles.';
				break;
			case 'sens':
				$de   = (int) ( $_POST['de'] ?? 0 );
				$vers = array_values( array_diff( $ids, [ $de ] ) );
				if ( ! isset( $parts[ $de ] ) || ! $vers ) $this->retour( $s->id, 'Choisissez la personne qui tire et cochez celles qu\'elle ne doit pas tirer.', false );
				$s->regles[] = [ 't' => 'sens', 'de' => $de, 'vers' => $vers ];
				$this->ecrire_regles( $s );
				$msg = 'Interdiction ajoutée, dans un seul sens.';
				break;
			default:
				$this->retour( $s->id, 'Action à choisir.', false );
		}
		$this->retour( $s->id, $msg . ( $this->annuler_tirage( $s ) ? ' Le tirage a été annulé, relancez-le.' : '' ) );
	}

	private static function sans_personnes( array $regles, array $ids ): array {
		$out = [];
		foreach ( $regles as $r ) {
			if ( $r['t'] === 'bloc' ) {
				$r['p'] = array_values( array_diff( $r['p'], $ids ) );
				if ( count( $r['p'] ) > 1 ) $out[] = $r;
			} else {
				$r['vers'] = array_values( array_diff( $r['vers'], $ids ) );
				if ( $r['vers'] && ! in_array( $r['de'], $ids, true ) ) $out[] = $r;
			}
		}
		return $out;
	}

	private function ecrire_regles( object $s ): void {
		global $wpdb;
		$wpdb->update( self::t(), [ 'regles' => wp_json_encode( array_values( $s->regles ) ) ], [ 'id' => $s->id ] );
	}

	/** Familles (même adresse) pas encore couvertes par les interdictions. @return int[][] */
	private static function familles_a_proposer( object $s, array $parts ): array {
		$emails = [];
		foreach ( $parts as $p ) if ( $p->reponse !== 'non' ) $emails[ $p->id ] = $p->email;
		$int = self::interdits( $s->regles );
		return array_values( array_filter( self::familles( $emails ), static function ( $ids ) use ( $int ) {
			foreach ( $ids as $a ) foreach ( $ids as $b ) if ( $a !== $b && empty( $int[ $a ][ $b ] ) ) return true;
			return false;
		} ) );
	}

	private function act_famille( object $s ): void {
		$n = 0;
		foreach ( self::familles_a_proposer( $s, $this->participants( $s->id ) ) as $ids ) {
			if ( ! in_array( implode( '-', $ids ), (array) wp_unslash( $_POST['f'] ?? [] ), true ) ) continue;
			$s->regles[] = [ 't' => 'bloc', 'p' => $ids ];
			$n++;
		}
		if ( ! $n ) $this->retour( $s->id, 'Aucune famille cochée.', false );
		$this->ecrire_regles( $s );
		$this->retour( $s->id, $n . ' famille(s) ajoutée(s) aux interdictions.' . ( $this->annuler_tirage( $s ) ? ' Le tirage a été annulé, relancez-le.' : '' ) );
	}

	private function act_regle( object $s ): void {
		$i = (int) ( $_POST['n'] ?? -1 );
		if ( ! isset( $s->regles[ $i ] ) ) $this->retour( $s->id, 'Interdiction introuvable.', false );
		unset( $s->regles[ $i ] );
		$this->ecrire_regles( $s );
		$this->retour( $s->id, 'Interdiction supprimée.' . ( $this->annuler_tirage( $s ) ? ' Le tirage a été annulé, relancez-le.' : '' ) );
	}

	private function act_tirer( object $s ): void {
		global $wpdb;
		$parts = $this->participants( $s->id );
		[ $bloque ] = self::controle( $s, $parts );
		if ( $bloque ) $this->retour( $s->id, 'Tirage impossible. ' . implode( ' ', $bloque ), false );
		$this->annuler_tirage( $s );
		$interdits = self::interdits( $s->regles );
		$tirage    = [];
		foreach ( self::par_groupe( $parts ) as $g => $ids ) {
			$t = self::tirer( $ids, $interdits );
			if ( $t === null ) $this->retour( $s->id, 'Aucun tirage possible pour « ' . self::nom_groupe( (string) $g ) . ' ».', false );
			$tirage += $t;
		}
		foreach ( $tirage as $a => $b ) $wpdb->update( self::t_p(), [ 'tire_id' => $b, 'vu_le' => null ], [ 'id' => $a ] );
		$wpdb->update( self::t(), [ 'statut' => 'tire' ], [ 'id' => $s->id ] );
		$this->journaliser( $s->id, 'Tirage fait pour ' . count( $tirage ) . ' participant(s)' );
		$this->retour( $s->id, 'Tirage fait pour ' . count( $tirage ) . ' participants. Rien n\'est envoyé : vérifiez puis cliquez sur « Envoyer ».' );
	}

	private function act_envoyer( object $s ): void {
		global $wpdb;
		$parts = $this->participants( $s->id );
		$int   = self::interdits( $s->regles );
		foreach ( self::par_groupe( $parts ) as $ids ) {
			$t = [];
			foreach ( $ids as $i ) $t[ $i ] = $parts[ $i ]->tire_id;
			$ok = self::tirage_coherent( $t, $ids );
			foreach ( $t as $a => $b ) if ( ! empty( $int[ $a ][ $b ] ) ) $ok = false;
			if ( ! $ok ) {
				$this->annuler_tirage( $s );
				$this->retour( $s->id, 'Le tirage ne correspond plus aux participants ou aux règles : il a été annulé, relancez-le.', false );
			}
		}
		// Une seule fois, même en cas de double clic.
		if ( ! $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t() . " SET statut = 'envoye' WHERE id = %d AND statut = 'tire'", $s->id ) ) ) {
			$this->retour( $s->id, 'Tirage déjà envoyé.', false );
		}
		$lot = [];
		foreach ( $parts as $p ) {
			if ( $p->reponse !== 'oui' ) continue;
			$wpdb->update( self::t_p(), [ 'envoye_le' => self::maintenant() ], [ 'id' => $p->id ] );
			if ( $m = self::mail_resultat( $s, $p ) ) $lot[] = $m;
		}
		$r = SP_Cal_Mail_Queue::envoyer_lot( $lot, 'Santa secret : tirage' );
		$this->journaliser( $s->id, 'Tirage envoyé' );
		$this->retour( $s->id, 'Tirage envoyé. ' . self::bilan( $r ), ! $r['echecs'] );
	}

	private function participant_poste( object $s, array $parts ): object {
		$p = $parts[ (int) ( $_POST['n'] ?? 0 ) ] ?? null;
		if ( ! $p || $p->reponse !== 'oui' ) $this->retour( $s->id, 'Participant introuvable.', false );
		return $p;
	}

	private function act_desister( object $s ): void {
		global $wpdb;
		$parts  = $this->participants( $s->id );
		$x      = $this->participant_poste( $s, $parts );
		$tirage = [];
		foreach ( $parts as $p ) if ( $p->reponse === 'oui' && $p->groupe === $x->groupe ) $tirage[ $p->id ] = $p->tire_id;
		$change = self::remplacer( $tirage, $x->id, self::interdits( $s->regles ), self::vus( $parts ) );
		if ( $change === null ) $this->retour( $s->id, 'Aucun remplacement ne respecte les interdictions : supprimez-en une, ou prévenez la personne à la main.', false );
		$lot      = [];
		$discrets = 0;
		foreach ( $change as $a => $b ) {
			$wpdb->update( self::t_p(), [ 'tire_id' => $b, 'vu_le' => null ], [ 'id' => $a ] );
			// Carte pas encore ouverte : la première qu'elle ouvrira sera la bonne, inutile de l'alerter.
			if ( ! $parts[ $a ]->vu_le ) { $discrets++; continue; }
			if ( $m = self::mail_resultat( $s, $parts[ $a ], true ) ) $lot[] = $m;
		}
		$wpdb->update( self::t_p(), [ 'reponse' => 'non', 'tire_id' => null, 'repondu_le' => self::maintenant() ], [ 'id' => $x->id ] );
		$r = SP_Cal_Mail_Queue::envoyer_lot( $lot, 'Santa secret : désistement' );
		$this->journaliser( $s->id, 'Désistement de ' . $x->nom . ' (' . count( $change ) . ' tirage(s) changé(s)' . self::discrets( $discrets ) . ')' );
		$this->retour( $s->id, 'Désistement enregistré, ' . count( $change ) . ' tirage(s) changé(s)' . self::discrets( $discrets ) . '. ' . self::bilan( $r ), ! $r['echecs'] );
	}

	/**
	 * Inscription après l'envoi (oubli, accord parental manquant…) : la personne entre dans un groupe
	 * en ne changeant qu'un tirage. Sa famille (même adresse) n'est jamais tirée dans un sens ou l'autre.
	 */
	private function act_ajouter( object $s ): void {
		global $wpdb;
		$parts = $this->participants( $s->id );
		$x     = $parts[ (int) ( $_POST['n'] ?? 0 ) ] ?? null;
		if ( ! $x || $x->reponse === 'oui' || ! $x->actif ) $this->retour( $s->id, 'Choisissez une personne de la liste, non inscrite et active.', false );
		if ( $x->mineur && $x->accord === '' && empty( $_POST['accord'] ) ) $this->retour( $s->id, $x->nom . ' est mineur(e) (ou sans date de naissance) : cochez « J\'ai l\'accord d\'un parent ».', false );
		$groupe = self::texte( 'groupe', 60 );
		$tirage = [];
		foreach ( $parts as $p ) if ( $p->reponse === 'oui' && $p->groupe === $groupe ) $tirage[ $p->id ] = $p->tire_id;
		if ( count( $tirage ) < 2 ) $this->retour( $s->id, 'Groupe introuvable.', false );
		$int = self::interdits( $s->regles );
		if ( $x->email !== '' ) {
			foreach ( $tirage as $i => $t ) {
				if ( $parts[ $i ]->email === $x->email ) $int[ $x->id ][ $i ] = $int[ $i ][ $x->id ] = true;
			}
		}
		$change = self::inserer( $tirage, $x->id, $int );
		if ( $change === null ) $this->retour( $s->id, 'Aucune place possible dans « ' . self::nom_groupe( $groupe ) . ' » avec les interdictions.', false );
		$d = [ 'reponse' => 'oui', 'groupe' => $groupe, 'repondu_le' => self::maintenant(), 'envoye_le' => self::maintenant() ];
		if ( $x->mineur && $x->accord === '' ) $d += [ 'accord' => 'Reçu par le bureau', 'accord_le' => self::maintenant() ];
		$wpdb->update( self::t_p(), $d, [ 'id' => $x->id ] );
		$lot      = [];
		$discrets = 0;
		foreach ( $change as $a => $b ) {
			$wpdb->update( self::t_p(), [ 'tire_id' => $b, 'vu_le' => null ], [ 'id' => $a ] );
			if ( $a === $x->id ) {
				$m = self::mail_resultat( $s, $x );
			} elseif ( ! $parts[ $a ]->vu_le ) {
				// Carte pas encore ouverte : la première qu'elle ouvrira sera la bonne, inutile de l'alerter.
				$discrets++;
				continue;
			} else {
				$m = self::mail_resultat( $s, $parts[ $a ], true, 'd\'une nouvelle inscription' );
			}
			if ( $m ) $lot[] = $m;
		}
		$r = SP_Cal_Mail_Queue::envoyer_lot( $lot, 'Santa secret : inscription tardive' );
		$this->journaliser( $s->id, 'Inscription après l\'envoi de ' . $x->nom . ' dans « ' . self::nom_groupe( $groupe ) . ' » (1 tirage changé' . self::discrets( $discrets ) . ')' );
		$this->retour( $s->id, $x->nom . ' est inscrit(e) ; '
			. ( $discrets
				? 'le tirage d\'une personne qui n\'avait pas encore ouvert sa carte a changé, sans e-mail (le changement ne se voit pas). '
				: 'personne du groupe n\'était possible parmi les cartes pas encore ouvertes : une personne qui avait déjà vu sa carte a un nouveau tirage, envoyé par e-mail. ' )
			. self::bilan( $r )
			. ( $x->email === '' ? ' Pas d\'adresse e-mail : sa carte est dans son espace.' : '' ), ! $r['echecs'] );
	}

	private function act_renvoyer( object $s ): void {
		$p = $this->participant_poste( $s, $this->participants( $s->id ) );
		$m = self::mail_resultat( $s, $p );
		if ( ! $m ) $this->retour( $s->id, 'Pas d\'adresse e-mail valide pour ' . $p->nom . '.', false );
		$r = SP_Cal_Mail_Queue::envoyer_lot( [ $m ], 'Santa secret : renvoi' );
		$this->retour( $s->id, $p->nom . ' : ' . self::bilan( $r ), ! $r['echecs'] );
	}

	/** Accès de secours : montre le tirage et le lien d'une seule personne ; noté dans le journal. */
	private function act_secours( object $s ): void {
		if ( ! current_user_can( self::CAP_SECOURS ) ) wp_die( 'Accès refusé.', 403 );
		$parts = $this->participants( $s->id );
		$p     = $this->participant_poste( $s, $parts );
		$this->journaliser( $s->id, 'Accès de secours : tirage de ' . $p->nom . ' consulté' );
		$this->retour( $s->id, $p->nom . ' offre à ' . ( $parts[ $p->tire_id ]->nom ?? '?' ) . '. Son lien : ' . self::lien( $p ) );
	}

	/** Accès de secours dans l'autre sens (30/12/2026) : qui devait offrir à cette personne (cadeau non reçu). */
	private function act_offrant( object $s ): void {
		if ( ! current_user_can( self::CAP_SECOURS ) ) wp_die( 'Accès refusé.', 403 );
		$parts = $this->participants( $s->id );
		$p     = $this->participant_poste( $s, $parts );
		$noms  = [];
		foreach ( $parts as $d ) if ( $d->reponse === 'oui' && (int) $d->tire_id === (int) $p->id ) $noms[] = $d->nom;
		$this->journaliser( $s->id, 'Accès de secours : qui offre à ' . $p->nom . ' consulté' );
		if ( ! $noms ) $this->retour( $s->id, 'Personne n\'a tiré ' . $p->nom . '.', false );
		$this->retour( $s->id, 'Le Santa de ' . $p->nom . ' est ' . implode( ', ', $noms ) . '.' );
	}

	private function act_clore( object $s ): void {
		$this->clore( $s->id );
		$this->retour( $s->id, 'Santa terminé : tirages et idées de cadeau effacés.' );
	}

	private function act_supprimer( object $s ): void {
		global $wpdb;
		$wpdb->delete( self::t_p(), [ 'santa_id' => $s->id ] );
		$wpdb->delete( self::t(), [ 'id' => $s->id ] );
		$this->retour( 0, '« ' . $s->titre . ' » supprimé.' );
	}

	// ══════════════════════════════════════════════════════════════
	// BUREAU : ÉCRANS
	// ══════════════════════════════════════════════════════════════

	private static function debut_form( int $id, string $faire, string $attr = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" ' . $attr . '>' // phpcs:ignore -- attributs fixes
			. '<input type="hidden" name="action" value="sp_santa"><input type="hidden" name="santa" value="' . (int) $id . '">'
			. '<input type="hidden" name="faire" value="' . esc_attr( $faire ) . '">';
		wp_nonce_field( 'sp_santa_' . $id );
	}

	private static function bouton( int $id, string $faire, string $libelle, string $classe = 'button', string $confirmer = '', int $n = 0 ): void {
		self::debut_form( $id, $faire, 'style="display:inline-block;margin:0 6px 4px 0"' );
		if ( $n ) echo '<input type="hidden" name="n" value="' . (int) $n . '">';
		echo '<button class="' . esc_attr( $classe ) . '"' . ( $confirmer ? ' onclick="return confirm(' . esc_attr( wp_json_encode( $confirmer ) ) . ')"' : '' ) . '>' . esc_html( $libelle ) . '</button></form>';
	}

	public function render_page(): void {
		if ( ! current_user_can( self::CAP ) ) wp_die( 'Accès refusé.' );
		echo '<div class="wrap sp-santa"><h1>🎅 Santa secret</h1>';
		echo '<style>.sp-santa .box{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:14px 18px;margin:14px 0;max-width:1100px}.sp-santa .box h2{margin-top:0}.sp-santa .etapes span{display:inline-block;padding:3px 10px;border-radius:12px;background:#f0f0f1;margin-right:6px}.sp-santa .etapes .la{background:#b91c1c;color:#fff}.sp-santa .liste{max-height:420px;overflow:auto;border:1px solid #dcdcde}.sp-santa .barre{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:10px 0}.sp-santa .choix label{display:block;padding:3px 8px}.sp-santa ul.puces{list-style:disc;margin-left:20px}</style>';
		$msg = get_transient( 'sp_santa_msg_' . get_current_user_id() );
		if ( $msg ) {
			delete_transient( 'sp_santa_msg_' . get_current_user_id() );
			echo '<div class="notice notice-' . ( $msg[0] ? 'success' : 'error' ) . '"><p>' . esc_html( $msg[1] ) . '</p></div>';
		}
		if ( ! self::pret() ) {
			echo '<p>Les tables sont en cours de création, rechargez la page.</p></div>';
			return;
		}
		$id = (int) ( $_GET['santa'] ?? 0 );
		$s  = $id ? $this->santa( $id ) : null;
		if ( $s ) $this->render_santa( $s );
		elseif ( isset( $_GET['nouveau'] ) ) $this->render_reglages( null );
		else $this->render_liste();
		echo '</div>';
	}

	private function render_liste(): void {
		global $wpdb;
		echo '<p><a class="button button-primary" href="' . esc_url( self::url() . '&nouveau=1' ) . '">Nouveau Santa secret</a></p>';
		$rows = $wpdb->get_results( 'SELECT s.*, ( SELECT COUNT(*) FROM ' . self::t_p() . " p WHERE p.santa_id = s.id AND p.reponse = 'oui' ) AS nb FROM " . self::t() . ' s ORDER BY s.id DESC' );
		if ( ! $rows ) {
			echo '<p>Aucun Santa secret.</p>';
			return;
		}
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Titre</th><th>Étape</th><th>Date limite</th><th>Participants</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			printf( '<tr><td><a href="%s"><strong>%s</strong></a></td><td>%s</td><td>%s</td><td>%d</td></tr>', esc_url( self::url( (int) $r->id ) ), esc_html( $r->titre ), esc_html( self::STATUTS[ $r->statut ] ?? $r->statut ), esc_html( self::fr( $r->limite ) ), (int) $r->nb );
		}
		echo '</tbody></table>';
	}

	private function render_reglages( $s ): void {
		$envoye = $s && $s->statut === 'envoye';
		echo '<div class="box"><h2>1. Réglages</h2>';
		self::debut_form( $s ? $s->id : 0, 'enregistrer' );
		$v = static function ( string $c ) use ( $s ) { return esc_attr( $s ? (string) $s->$c : '' ); };
		echo '<table class="form-table">';
		echo '<tr><th>Titre</th><td><input class="regular-text" name="titre" required value="' . ( $s ? $v( 'titre' ) : esc_attr( 'Santa secret ' . current_time( 'Y' ) ) ) . '"></td></tr>';
		if ( ! $envoye ) {
			echo '<tr><th>Date limite pour participer</th><td><input type="datetime-local" name="limite" required value="' . esc_attr( $s ? str_replace( ' ', 'T', substr( $s->limite, 0, 16 ) ) : '' ) . '"></td></tr>';
			echo '<tr><th>Participants</th><td><select name="public"><option value="adherents">Adhérents seulement</option><option value="tous"' . selected( $s ? $s->public : '', 'tous', false ) . '>Adhérents, entraîneurs et bureau</option></select><p class="description">Un entraîneur ou membre du bureau non adhérent reçoit un lien personnel par e-mail.</p></td></tr>';
			echo '<tr><th>Espace de l\'adhérent</th><td><label><input type="checkbox" name="espace" value="1"' . checked( $s && (int) $s->espace === 1, true, false ) . '> Inscription possible dans l\'espace (application et lien personnel) dès l\'ajout à la liste</label><p class="description">Sans cette case, le bouton n\'y apparaît qu\'après l\'envoi de l\'invitation par e-mail.</p></td></tr>';
		}
		echo '<tr><th>Échange des cadeaux</th><td><input type="date" name="echange_le" value="' . $v( 'echange_le' ) . '"> <input name="lieu" placeholder="Lieu" value="' . $v( 'lieu' ) . '"></td></tr>'; // phpcs:ignore -- échappé par $v
		echo '<tr><th>Budget</th><td><input name="budget" placeholder="10 € maximum" value="' . $v( 'budget' ) . '"></td></tr>'; // phpcs:ignore -- échappé par $v
		echo '<tr><th>Message</th><td><textarea name="message" rows="3" class="large-text">' . esc_textarea( $s ? (string) $s->message : '' ) . '</textarea><p class="description">Ajouté à l\'invitation et à la page de chacun. Les tirages et idées de cadeau s\'effacent ' . (int) self::PURGE_JOURS . ' jours après l\'échange.</p></td></tr>';
		echo '</table><button class="button button-primary">Enregistrer</button></form></div>';
	}

	private function render_santa( object $s ): void {
		$parts = $this->participants( $s->id );
		$oui   = array_filter( $parts, static function ( $p ) { return $p->reponse === 'oui'; } );
		echo '<p><a href="' . esc_url( self::url() ) . '">← Tous les Santa</a></p><h2>' . esc_html( $s->titre ) . '</h2>';
		$ouvert = self::inscriptions_ouvertes( $s );
		$etape  = [ 'ouvert' => $ouvert ? 0 : 1, 'tire' => 2, 'envoye' => 3, 'clos' => 4 ][ $s->statut ] ?? 0;
		echo '<p class="etapes">';
		foreach ( [ 'Inscriptions', 'Groupes et règles', 'Tirage fait', 'Envoyé', 'Terminé' ] as $i => $l ) echo '<span class="' . ( $i === $etape ? 'la' : '' ) . '">' . esc_html( $l ) . '</span>';
		echo '</p><p>Date limite : <strong>' . esc_html( self::fr( $s->limite ) ) . '</strong> · ' . count( $oui ) . ' participant(s) sur ' . count( $parts ) . ' invité(s)</p>';
		if ( $s->statut !== 'clos' ) $this->render_reglages( $s );
		if ( in_array( $s->statut, [ 'ouvert', 'tire' ], true ) ) {
			$this->render_inviter( $s, $parts );
			if ( $s->statut === 'ouvert' ) $this->render_invitations( $s, $parts, $ouvert );
			$this->render_participants( $s, $parts );
			$this->render_regles( $s, $parts );
			$this->render_tirage( $s, $parts );
			$this->script();
		} elseif ( $s->statut === 'envoye' ) {
			$this->render_suivi( $s, $oui );
			$this->render_ajouter( $s, $parts, $oui );
		}
		$this->render_journal( $s );
		self::bouton( $s->id, 'supprimer', 'Supprimer ce Santa', 'button button-link-delete', 'Supprimer définitivement ce Santa, ses participants et ses tirages ?' );
	}

	private function render_inviter( object $s, array $parts ): void {
		global $wpdb;
		$deja = [];
		foreach ( $parts as $p ) $deja[ $p->type . ':' . $p->ref_id ] = true;
		$choix = [];
		$noms  = [];
		foreach ( (array) $wpdb->get_results( "SELECT * FROM {$this->table_eleves()} WHERE actif = 1 ORDER BY nom, prenom" ) as $e ) {
			$noms[ self::cle_nom( $e->prenom . ' ' . $e->nom ) ] = true;
			if ( isset( $deja[ 'eleve:' . $e->id ] ) ) continue;
			$choix[ 'eleve:' . $e->id ] = [ mb_strtoupper( (string) $e->nom ) . ' ' . $e->prenom, (string) $e->categorie_age, trim( (string) ( $e->saison ?? '' ) ) ];
		}
		if ( $s->public === 'tous' ) {
			foreach ( (array) $wpdb->get_results( "SELECT * FROM {$this->table_trainers()} WHERE actif = 1 ORDER BY nom" ) as $t ) {
				// Déjà proposé comme adhérent : une seule invitation.
				if ( isset( $deja[ 'trainer:' . $t->id ] ) || isset( $noms[ self::cle_nom( (string) $t->nom ) ] ) ) continue;
				$choix[ 'trainer:' . $t->id ] = [ ( $t->nom_public ?? '' ) ?: $t->nom, '', 'Encadrement / bureau' ];
			}
		}
		echo '<div class="box"><h2>2. Choisir les invités</h2>';
		if ( ! $choix ) {
			echo '<p>Tout le monde est déjà dans la liste.</p></div>';
			return;
		}
		self::debut_form( $s->id, 'inviter' );
		echo '<div class="barre"><input type="search" placeholder="Chercher un nom" data-cherche="#sp-santa-choix label"><label><input type="checkbox" data-tout="#sp-santa-choix"> Tout cocher (noms affichés)</label>';
		$saisons = array_unique( array_column( $choix, 2 ) );
		usort( $saisons, static function ( $a, $b ) { return [ $a === '', ! ctype_digit( substr( $a, 0, 1 ) ), $b ] <=> [ $b === '', ! ctype_digit( substr( $b, 0, 1 ) ), $a ]; } );
		self::filtre( '#sp-santa-choix > label', 'Toutes les saisons', 'Trier par saison', $saisons, 'Saison non renseignée' );
		echo '<span data-compte="#sp-santa-choix"></span></div><div class="liste choix" id="sp-santa-choix">';
		foreach ( $choix as $v => [ $nom, $cat, $sai ] ) echo '<label data-cle="' . esc_attr( $sai ) . '"><input type="checkbox" name="qui[]" value="' . esc_attr( $v ) . '"> ' . esc_html( $nom ) . ' <small style="color:#646970">' . esc_html( implode( ' · ', array_filter( [ $cat, $sai ] ) ) ) . '</small></label>';
		echo '</div><p><button class="button">Ajouter à la liste</button> <span class="description">Aucun e-mail ne part à cette étape.</span></p></form></div>';
	}

	/** Liste « filtrer / trier » : les lignes $cible portent leur valeur dans data-cle (voir script()). */
	private static function filtre( string $cible, string $tous, string $tri, array $valeurs, string $vide ): void {
		echo '<select data-filtre="' . esc_attr( $cible ) . '"><option value="">' . esc_html( $tous ) . '</option><option value="tri">' . esc_html( $tri ) . '</option>';
		foreach ( $valeurs as $v ) echo '<option value="=' . esc_attr( $v ) . '">' . esc_html( $v === '' ? $vide : $v ) . '</option>';
		echo '</select>';
	}

	/** Nom sans accents ni ordre (« NOM Prénom » = « Prénom Nom ») : repère un entraîneur aussi adhérent. */
	private static function cle_nom( string $n ): string {
		$mots = preg_split( '/[\s-]+/', strtolower( remove_accents( trim( $n ) ) ) );
		sort( $mots );
		return implode( ' ', $mots );
	}

	private function script(): void {
		?>
		<script>
		(function () {
			// Recherche et filtre (saison, groupe) d'une même liste s'ajoutent ; « trier » range sans rien masquer.
			function spN(s){return String(s||'').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'').replace(/[-'\u2019]/g,' ');}function spTrouve(t,q){var m=spN(q).split(/\s+/),x=spN(t);for(var i=0;i<m.length;i++){if(m[i]&&x.indexOf(m[i])===-1)return false;}return true;}
			function appliquer(form) {
				var i = form.querySelector('[data-cherche]'), f = form.querySelector('[data-filtre]');
				if (!i || !f) return;
				var q = i.value, v = f.value, rang = {};
				[].forEach.call(f.options, function (o, n) { if (o.value.charAt(0) === '=') rang[o.value] = n; });
				var l = [].slice.call(form.querySelectorAll(f.dataset.filtre));
				l.forEach(function (x, n) {
					if (x.dataset.n === undefined) x.dataset.n = n;
					x.style.display = !spTrouve(x.textContent, q) || (v.charAt(0) === '=' && v !== '=' + x.dataset.cle) ? 'none' : '';
				});
				l.sort(function (a, b) { return (v === 'tri' ? rang['=' + a.dataset.cle] - rang['=' + b.dataset.cle] : 0) || a.dataset.n - b.dataset.n; });
				l.forEach(function (x) { x.parentNode.appendChild(x); });
				compter(form);
			}
			function compter(form) {
				var c = form.querySelector('[data-compte]');
				if (!c) return;
				var l = [].slice.call(form.querySelectorAll(c.dataset.compte + ' input[type=checkbox]:checked'));
				var m = l.filter(function (x) { return x.offsetParent === null; }).length;
				c.textContent = l.length + ' coché(s)' + (m ? ', dont ' + m + ' non affiché(s)' : '');
			}
			document.querySelectorAll('[data-filtre]').forEach(function (f) {
				f.addEventListener('change', function () { appliquer(f.form); });
				f.form.addEventListener('change', function () { compter(f.form); });
				compter(f.form);
			});
			document.querySelectorAll('[data-cherche]').forEach(function (i) {
				i.addEventListener('input', function () { appliquer(i.form); });
				i.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
			});
			document.querySelectorAll('[data-tout]').forEach(function (c) {
				c.addEventListener('change', function () {
					document.querySelectorAll(c.dataset.tout + ' input[type=checkbox]').forEach(function (x) { if (x.offsetParent !== null) x.checked = c.checked; });
				});
			});
		})();
		</script>
		<?php
	}

	private function render_invitations( object $s, array $parts, bool $ouvert ): void {
		$a_inviter  = array_filter( $parts, static function ( $p ) { return ! $p->invite_le && $p->actif && $p->reponse === 'invite'; } );
		$a_relancer = array_filter( $parts, static function ( $p ) { return $p->invite_le && $p->actif && $p->reponse === 'invite'; } );
		echo '<div class="box"><h2>3. Inviter</h2>';
		if ( ! $ouvert ) {
			echo '<p>Les inscriptions sont closes. Pour les rouvrir, repoussez la date limite dans les réglages.</p></div>';
			return;
		}
		$n1 = count( self::mails_invitation( $s, $a_inviter, false ) );
		$n2 = count( self::mails_invitation( $s, $a_relancer, true ) );
		echo '<p>' . count( $a_inviter ) . ' personne(s) à inviter (' . esc_html( self::prevision( $n1 ) ) . ', un seul par adresse). ' . count( $a_relancer ) . ' sans réponse.</p>';
		if ( $a_inviter ) self::bouton( $s->id, 'invits', "Envoyer les invitations ($n1 e-mail(s))", 'button button-primary', "Envoyer $n1 e-mail(s) d'invitation ?" );
		if ( $n2 ) self::bouton( $s->id, 'relancer', "Relancer ceux qui n'ont pas répondu ($n2 e-mail(s))", 'button', "Envoyer $n2 rappel(s) ?" );
		self::bouton( $s->id, 'cloturer', 'Clôturer les inscriptions maintenant', 'button', 'Clôturer les inscriptions ?' );
		echo '</div>';
	}

	private function render_participants( object $s, array $parts ): void {
		echo '<div class="box"><h2>4. Participants, groupes et interdictions</h2>';
		if ( ! $parts ) {
			echo '<p>Choisissez d\'abord les invités.</p></div>';
			return;
		}
		$groupes = array_unique( array_filter( array_map( static function ( $p ) { return $p->groupe; }, $parts ) ) );
		sort( $groupes );
		$filtre = in_array( '', array_column( $parts, 'groupe' ), true ) ? array_merge( $groupes, [ '' ] ) : $groupes;
		self::debut_form( $s->id, 'lot' );
		echo '<div class="barre"><input type="search" placeholder="Chercher un nom, un groupe…" data-cherche="#sp-santa-parts tbody tr"><label><input type="checkbox" data-tout="#sp-santa-parts"> Tout cocher (lignes affichées)</label>';
		self::filtre( '#sp-santa-parts tbody tr', 'Tous les groupes', 'Trier par groupe', $filtre, 'Sans groupe' );
		echo '<span data-compte="#sp-santa-parts"></span></div>';
		echo '<div class="liste"><table class="widefat striped" id="sp-santa-parts"><thead><tr><th></th><th>Nom</th><th>Réponse</th><th>Groupe</th><th>Accord parent</th><th>E-mail</th></tr></thead><tbody>';
		foreach ( $parts as $p ) {
			echo '<tr data-cle="' . esc_attr( $p->groupe ) . '"><td><input type="checkbox" name="p[]" value="' . (int) $p->id . '"></td><td>' . esc_html( $p->nom ) . ( $p->actif ? '' : ' <em>(inactif)</em>' ) . ( $p->type === 'trainer' ? ' <small>encadrement</small>' : '' ) . '</td>'
				. '<td>' . esc_html( self::REPONSES[ $p->reponse ] ?? '' ) . '</td><td>' . esc_html( $p->groupe ) . '</td>'
				. '<td>' . ( $p->mineur ? ( $p->accord !== '' ? '✅ ' . esc_html( $p->accord ) : '—' ) . ( $p->sans_age ? ' <small style="color:#92400e">(pas de date de naissance)</small>' : '' ) : 'adulte' ) . '</td>'
				. '<td>' . ( $p->email === '' ? 'manquant' : ( $p->invite_le ? 'invité le ' . esc_html( self::fr( $p->invite_le, false ) ) : 'pas encore invité' ) ) . '</td></tr>';
		}
		echo '</tbody></table></div><p><strong>Avec les personnes cochées :</strong></p>';
		echo '<div class="barre"><input name="groupe" list="sp-santa-groupes" placeholder="Nom du groupe" maxlength="60"><datalist id="sp-santa-groupes">';
		foreach ( $groupes as $g ) echo '<option value="' . esc_attr( $g ) . '">';
		echo '</datalist><button class="button" name="quoi" value="groupe">Ranger dans ce groupe</button></div>';
		echo '<div class="barre"><button class="button" name="quoi" value="bloc">Interdire de se tirer entre elles (deux sens)</button></div>';
		echo '<div class="barre"><select name="de"><option value="0">Personne qui tire…</option>';
		foreach ( $parts as $p ) if ( $p->reponse !== 'non' ) echo '<option value="' . (int) $p->id . '">' . esc_html( $p->nom ) . '</option>';
		echo '</select><button class="button" name="quoi" value="sens">ne doit pas tirer les cochées (un seul sens)</button></div>';
		echo '<div class="barre"><button class="button" name="quoi" value="oui">Inscrire</button><label><input type="checkbox" name="accord" value="1"> J\'ai l\'accord d\'un parent pour les mineurs cochés</label><button class="button" name="quoi" value="non">Ne participe pas</button><button class="button button-link-delete" name="quoi" value="retirer" onclick="return confirm(\'Retirer ces personnes de la liste ?\')">Retirer de la liste</button></div></form></div>';
	}

	private function render_regles( object $s, array $parts ): void {
		$nom = static function ( $i ) use ( $parts ) { return isset( $parts[ $i ] ) ? $parts[ $i ]->nom : '?'; };
		$fam = self::familles_a_proposer( $s, $parts );
		echo '<div class="box"><h2>5. Interdictions</h2>';
		if ( $fam ) {
			echo '<p>Même adresse e-mail, donc sans doute la même famille :</p>';
			self::debut_form( $s->id, 'famille' );
			foreach ( $fam as $ids ) echo '<label style="display:block"><input type="checkbox" name="f[]" checked value="' . esc_attr( implode( '-', $ids ) ) . '"> ' . esc_html( implode( ', ', array_map( $nom, $ids ) ) ) . '</label>';
			echo '<p><button class="button">Interdire les familles cochées</button></p></form>';
		}
		if ( ! $s->regles ) echo '<p>Aucune interdiction.</p>';
		foreach ( $s->regles as $i => $r ) {
			$txt = $r['t'] === 'bloc' ? implode( ', ', array_map( $nom, $r['p'] ) ) . ' : pas entre eux' : $nom( $r['de'] ) . ' ne tire pas ' . implode( ', ', array_map( $nom, $r['vers'] ) );
			self::debut_form( $s->id, 'regle', 'style="margin:4px 0"' );
			echo '<input type="hidden" name="n" value="' . (int) $i . '">🚫 ' . esc_html( $txt ) . ' <button class="button-link-delete">supprimer</button></form>';
		}
		echo '</div>';
	}

	private function render_tirage( object $s, array $parts ): void {
		[ $bloque, $alertes ] = self::controle( $s, $parts );
		echo '<div class="box"><h2>6. Tirage</h2><ul class="puces">';
		foreach ( self::par_groupe( $parts ) as $g => $ids ) echo '<li>' . esc_html( self::nom_groupe( (string) $g ) ) . ' : ' . count( $ids ) . ' participant(s)</li>';
		foreach ( $bloque as $b ) echo '<li style="color:#b91c1c">❌ ' . esc_html( $b ) . '</li>';
		foreach ( $alertes as $a ) echo '<li style="color:#92400e">⚠️ ' . esc_html( $a ) . '</li>';
		if ( ! $bloque ) echo '<li style="color:#166534">✅ Le tirage est possible.</li>';
		echo '</ul>';
		if ( $s->statut === 'tire' ) {
			$n = count( array_filter( $parts, static function ( $p ) { return $p->reponse === 'oui' && $p->email !== ''; } ) );
			echo '<p><strong>Le tirage est fait et reste caché.</strong> Rien n\'est envoyé (' . esc_html( self::prevision( $n ) ) . ').</p>';
			self::bouton( $s->id, 'envoyer', "Envoyer le tirage ($n e-mail(s))", 'button button-primary', "Envoyer le tirage à tous ? Il ne pourra plus être relancé." );
			self::bouton( $s->id, 'tirer', 'Refaire le tirage', 'button', 'Refaire le tirage ? Le précédent est perdu.' );
		} elseif ( ! $bloque ) {
			self::bouton( $s->id, 'tirer', 'Lancer le tirage (sans envoyer)', 'button button-primary' );
		}
		echo '</div>';
	}

	private function render_suivi( object $s, array $oui ): void {
		$vus = count( array_filter( $oui, static function ( $p ) { return (bool) $p->vu_le; } ) );
		echo '<div class="box"><h2>Suivi</h2><p>' . (int) $vus . ' carte(s) retournée(s) sur ' . count( $oui ) . '. Les tirages restent cachés.</p>';
		echo '<table class="widefat striped"><thead><tr><th>Nom</th><th>Groupe</th><th>Carte</th><th></th></tr></thead><tbody>';
		foreach ( $oui as $p ) {
			echo '<tr><td>' . esc_html( $p->nom ) . '</td><td>' . esc_html( $p->groupe ) . '</td><td>' . ( $p->vu_le ? '✅ vue' : 'pas encore vue' ) . '</td><td>';
			if ( $p->email !== '' ) self::bouton( $s->id, 'renvoyer', 'Renvoyer le lien', 'button button-small', '', $p->id );
			self::bouton( $s->id, 'desister', 'Désistement', 'button button-small', 'Enregistrer le désistement de ' . $p->nom . ' ? Les personnes concernées seront prévenues.', $p->id );
			if ( current_user_can( self::CAP_SECOURS ) ) self::bouton( $s->id, 'secours', 'Secours', 'button button-small', 'Afficher qui ' . $p->nom . ' a tiré ? La consultation sera notée dans le journal.', $p->id );
			if ( current_user_can( self::CAP_SECOURS ) ) self::bouton( $s->id, 'offrant', 'Qui lui offre ?', 'button button-small', 'Afficher qui devait offrir un cadeau à ' . $p->nom . ' ? La consultation sera notée dans le journal.', $p->id );
			echo '</td></tr>';
		}
		echo '</tbody></table><p>';
		self::bouton( $s->id, 'clore', 'Terminer et effacer les tirages', 'button', 'Effacer tous les tirages et idées de cadeau ?' );
		echo '</p></div>';
	}

	/** Inscription après l'envoi : une personne de la liste, non inscrite, dans un groupe existant. */
	private function render_ajouter( object $s, array $parts, array $oui ): void {
		$qui     = array_filter( $parts, static function ( $p ) { return $p->reponse !== 'oui' && $p->actif; } );
		$groupes = array_count_values( array_map( static function ( $p ) { return $p->groupe; }, $oui ) );
		ksort( $groupes );
		echo '<div class="box"><h2>Inscrire après l\'envoi</h2>';
		if ( ! $qui ) {
			echo '<p>Toutes les personnes de la liste sont inscrites.</p></div>';
			return;
		}
		echo '<p>Pour une personne qui voulait participer mais dont l\'inscription n\'a pas été enregistrée. Elle prend place dans le groupe choisi : <strong>une seule personne de ce groupe change de tirage</strong> et reçoit un e-mail « nouveau tirage » (si elle a déjà acheté son cadeau, il faudra s\'arranger avec elle). Sa famille (même adresse) n\'est jamais tirée.</p>';
		self::debut_form( $s->id, 'ajouter' );
		echo '<div class="barre"><select name="n" required><option value="">Personne…</option>';
		foreach ( $qui as $p ) {
			echo '<option value="' . (int) $p->id . '">' . esc_html( $p->nom . ' (' . ( self::REPONSES[ $p->reponse ] ?? '' ) . ( $p->mineur ? ', mineur' . ( $p->sans_age ? ' ou sans date de naissance' : '' ) : '' ) . ')' ) . '</option>';
		}
		echo '</select><select name="groupe">';
		foreach ( $groupes as $g => $n ) echo '<option value="' . esc_attr( (string) $g ) . '">' . esc_html( self::nom_groupe( (string) $g ) . ' (' . $n . ')' ) . '</option>';
		echo '</select><label><input type="checkbox" name="accord" value="1"> J\'ai l\'accord d\'un parent (mineur)</label>';
		echo '<button class="button button-primary" onclick="return confirm(' . esc_attr( wp_json_encode( 'Inscrire cette personne ? Une personne du groupe recevra un nouveau tirage par e-mail.' ) ) . ')">Inscrire et tirer</button></div></form></div>';
	}

	private function render_journal( object $s ): void {
		$j = json_decode( (string) $s->journal, true ) ?: [];
		if ( ! $j ) return;
		echo '<details class="box"><summary>Journal</summary><ul class="puces">';
		foreach ( array_reverse( $j ) as [ $le, $qui, $quoi ] ) echo '<li>' . esc_html( self::fr( $le ) . ' · ' . ( $qui ?: 'automatique' ) . ' · ' . $quoi ) . '</li>';
		echo '</ul></details>';
	}

	// ══════════════════════════════════════════════════════════════
	// ESPACE MEMBRE
	// ══════════════════════════════════════════════════════════════

	/** Santa en cours d'un adhérent, pour l'application et la fiche. @return array[] titre, texte, url */
	public function pour_eleve( int $eleve_id ): array {
		if ( ! self::pret() ) return [];
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT p.*, s.titre, s.statut, s.limite FROM ' . self::t_p() . ' p INNER JOIN ' . self::t() . " s ON s.id = p.santa_id
			 WHERE p.type = 'eleve' AND p.ref_id = %d AND ( p.invite_le IS NOT NULL OR s.espace = 1 OR p.reponse = 'oui' ) AND s.statut <> 'clos' ORDER BY s.id DESC", $eleve_id
		) );
		$out = [];
		foreach ( $rows as $r ) {
			$ouvert = self::inscriptions_ouvertes( $r );
			if ( $r->statut === 'envoye' && $r->reponse === 'oui' ) $texte = $r->vu_le ? 'Revoir ma carte' : 'Ta carte t\'attend !';
			elseif ( $ouvert ) $texte = [ 'oui' => 'Tu participes', 'non' => 'Tu ne participes pas' ][ $r->reponse ] ?? 'Réponds avant le ' . self::fr( $r->limite );
			elseif ( $r->reponse === 'oui' ) $texte = 'Tirage bientôt';
			else continue;
			$out[] = [ 'titre' => $r->titre, 'texte' => $texte, 'url' => self::lien( $r ) ];
		}
		return $out;
	}

	public function render_bloc_adherent( $el ): void {
		if ( ! is_object( $el ) || ! (int) ( $el->actif ?? 0 ) ) return;
		foreach ( $this->pour_eleve( (int) $el->id ) as $x ) {
			echo '<div class="sp-membre-section"><a href="' . esc_url( $x['url'] ) . '" style="display:block;padding:14px 16px;border-radius:10px;background:#b91c1c;color:#fff;text-decoration:none">🎅 <strong>' . esc_html( $x['titre'] ) . '</strong><br>' . esc_html( $x['texte'] ) . ' ›</a></div>';
		}
	}

	public function maybe_render_page(): void {
		if ( ! isset( $_GET['sp_santa'] ) ) return;
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) define( 'DONOTCACHEPAGE', true );
		$cle = (string) wp_unslash( $_GET['sp_santa'] );
		global $wpdb;
		$row = self::pret() && preg_match( '/^[a-f0-9]{32}$/', $cle ) ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t_p() . ' WHERE cle = %s', $cle ) ) : null;
		$s   = $row ? $this->santa( (int) $row->santa_id ) : null;
		$p   = $s ? ( $this->participants( $s->id, (int) $row->id )[ (int) $row->id ] ?? null ) : null;
		if ( ! $p || ! $p->actif ) {
			status_header( 404 );
			$this->habillage( 'Santa secret', '<p>Ce lien n\'est pas valable. Demande un nouveau lien au bureau.</p>' );
		}
		if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) === 'POST' ) $this->traiter_page( $s, $p );
		$this->habillage( $s->titre, $this->contenu_page( $s, $p ), $p );
	}

	private function traiter_page( object $s, object $p ): void {
		global $wpdb;
		$faire = sanitize_key( $_POST['faire'] ?? '' );
		if ( $faire === 'voir' ) {
			if ( $s->statut !== 'envoye' || $p->reponse !== 'oui' ) wp_send_json( [ 'ok' => false ] );
			$x = $this->participants( $s->id, $p->tire_id )[ $p->tire_id ] ?? null;
			if ( ! $x ) wp_send_json( [ 'ok' => false ] );
			if ( ! $p->vu_le ) $wpdb->update( self::t_p(), [ 'vu_le' => self::maintenant() ], [ 'id' => $p->id ] );
			wp_send_json( [ 'ok' => true, 'nom' => $x->nom, 'envies' => (string) $x->envies ] );
		}
		$msg    = 'ferme';
		$envies = mb_substr( sanitize_textarea_field( wp_unslash( $_POST['envies'] ?? '' ) ), 0, self::MAX_ENVIES );
		if ( in_array( $faire, [ 'oui', 'non' ], true ) && self::inscriptions_ouvertes( $s ) ) {
			$d = [ 'reponse' => $faire, 'repondu_le' => self::maintenant() ];
			if ( $faire === 'oui' ) {
				$d['envies'] = $envies;
				if ( $p->mineur ) {
					$nom = self::texte( 'accord_nom', 100 );
					if ( empty( $_POST['accord'] ) || $nom === '' ) $this->vers( $p, 'accord' );
					$d += [ 'accord' => $nom, 'accord_le' => self::maintenant() ];
				}
			}
			$wpdb->update( self::t_p(), $d, [ 'id' => $p->id ] );
			$msg = $faire;
		} elseif ( $faire === 'envies' && $p->reponse === 'oui' && $s->statut !== 'clos' ) {
			$wpdb->update( self::t_p(), [ 'envies' => $envies ], [ 'id' => $p->id ] );
			$msg = 'envies';
		}
		$this->vers( $p, $msg );
	}

	private function vers( object $p, string $msg ): void {
		wp_safe_redirect( add_query_arg( 'santa_msg', $msg, self::lien( $p ) ) );
		exit;
	}

	private function contenu_page( object $s, object $p ): string {
		$msgs = [
			'oui'    => 'C\'est noté, tu participes !',
			'non'    => 'C\'est noté, tu ne participes pas.',
			'envies' => 'Tes idées de cadeau sont enregistrées.',
			'accord' => '⚠️ Inscription NON enregistrée : il manque l\'accord d\'un parent (case à cocher ET nom du parent).',
			'ferme'  => '⚠️ Ce n\'est plus possible pour le moment.',
		];
		$cle  = sanitize_key( $_GET['santa_msg'] ?? '' );
		$m    = $msgs[ $cle ] ?? '';
		$html = $m !== '' ? '<p class="msg' . ( in_array( $cle, [ 'accord', 'ferme' ], true ) ? ' err' : '' ) . '">' . esc_html( $m ) . '</p>' : '';
		$html .= '<p class="bonjour">Bonjour <strong>' . esc_html( $p->prenom ) . '</strong> !</p>';
		if ( trim( (string) $s->message ) !== '' ) $html .= '<p>' . nl2br( esc_html( $s->message ) ) . '</p>';
		$infos = [];
		if ( $s->budget !== '' ) $infos[] = '💶 ' . esc_html( $s->budget );
		if ( $s->echange_le ) $infos[] = '🎁 ' . esc_html( self::fr( $s->echange_le, false ) . ( $s->lieu !== '' ? ', ' . $s->lieu : '' ) );
		if ( $infos ) $html .= '<p class="infos">' . implode( '<br>', $infos ) . '</p>';

		if ( $s->statut === 'clos' ) return $html . '<p>Ce Santa secret est terminé. Merci d\'avoir joué !</p>';

		$envies = '<label>Mes idées de cadeau (facultatif, lues par la personne qui m\'a tiré)<textarea name="envies" rows="3" maxlength="' . self::MAX_ENVIES . '" placeholder="Trois idées au plus">' . esc_textarea( (string) $p->envies ) . '</textarea></label>';

		if ( self::inscriptions_ouvertes( $s ) ) {
			$limite = esc_html( self::fr( $s->limite ) );
			if ( $p->reponse === 'oui' ) {
				$html .= '<p class="statut ok">✅ <strong>Tu participes !</strong> Rien d\'autre à faire : le tirage arrivera après le ' . $limite . '.</p>'
					. '<p class="petit">Tu peux encore modifier tes idées de cadeau ou te désinscrire avant cette date.</p>';
			} elseif ( $p->reponse === 'non' ) {
				$html .= '<p class="statut">Tu as répondu que tu ne participes pas. Tu peux changer d\'avis jusqu\'au ' . $limite . '.</p>';
			} else {
				$html .= '<p class="statut attente">⏳ <strong>Pas encore inscrit(e).</strong> Réponds avant le ' . $limite . '.</p>';
			}
			$html .= '<form method="post">' . $envies;
			if ( $p->mineur ) {
				// Champs obligatoires dans le navigateur ; « Je ne participe pas » passe sans eux (formnovalidate).
				$html .= '<div class="accord"><strong>Accord d\'un parent obligatoire</strong>'
					. ( ! empty( $p->sans_age ) ? '<br><small>Pas de date de naissance sur la fiche : l\'accord est demandé par précaution.</small>' : '' )
					. '<label class="case"><input type="checkbox" name="accord" value="1" required' . checked( $p->accord !== '', true, false ) . '> Je suis le parent ou responsable légal de ' . esc_html( $p->prenom ) . ' et j\'accepte sa participation.</label>'
					. '<label>Nom et prénom du parent<input name="accord_nom" maxlength="100" required value="' . esc_attr( $p->accord ) . '"></label></div>';
			}
			return $html . '<button name="faire" value="oui">' . ( $p->reponse === 'oui' ? 'Enregistrer' : '🎅 Je participe' ) . '</button>'
				. ( $p->reponse !== 'non' ? '<button class="non" name="faire" value="non" formnovalidate>' . ( $p->reponse === 'oui' ? 'Me désinscrire' : 'Je ne participe pas' ) . '</button>' : '' ) . '</form>';
		}
		if ( $p->reponse !== 'oui' ) return $html . '<p>Les inscriptions sont closes et tu ne participes pas cette fois-ci.</p>';
		if ( $s->statut === 'envoye' ) {
			$html .= '<p>À l\'abri des regards, touche la carte :</p><div class="carte" id="carte" role="button" tabindex="0"><div class="int"><div class="dos">🎁<small>Touche pour découvrir</small></div><div class="face"><small>Tu offres un cadeau à</small><strong id="nom"></strong><p id="idees"></p></div></div></div>'
				. '<p class="aide">Garde le secret ! Touche encore la carte pour la cacher.</p>';
		} else {
			$html .= '<p>Les inscriptions sont closes, <strong>tu participes</strong>. Le tirage arrive bientôt.</p>';
		}
		return $html . '<form method="post">' . $envies . '<button name="faire" value="envies">Enregistrer mes idées</button></form>';
	}

	private function habillage( string $titre, string $html, $p = null ): void {
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><meta name="theme-color" content="#7f1d1d"><title><?php echo esc_html( $titre ); ?></title>
<style>
*{box-sizing:border-box}body{margin:0;min-height:100vh;font:16px/1.5 system-ui,sans-serif;background:linear-gradient(#7f1d1d,#14532d);color:#1f2937}
main{max-width:520px;margin:0 auto;padding:24px 16px 48px}h1{color:#fff;text-align:center;font-size:26px}
.boite{background:#fff;border-radius:16px;padding:20px;box-shadow:0 8px 30px rgba(0,0,0,.3)}.bonjour{font-size:18px;margin-top:0}
.infos{background:#fef2f2;border-radius:10px;padding:10px 14px}.msg{background:#dcfce7;border-radius:10px;padding:10px 14px;font-weight:600}
.msg.err{background:#fee2e2;color:#991b1b;border:2px solid #dc2626}.statut{background:#f3f4f6;border-radius:10px;padding:12px 14px}.statut.ok{background:#dcfce7;color:#166534;font-size:17px}.statut.attente{background:#fef3c7;color:#92400e}
.petit{font-size:14px;color:#4b5563}.accord{border:2px solid #f59e0b;background:#fffbeb;border-radius:10px;padding:10px 14px;margin:14px 0}.accord label{margin:10px 0 0}
label{display:block;margin:14px 0;font-weight:600;font-size:14px}textarea,input:not([type=checkbox]){width:100%;font:inherit;font-weight:400;padding:10px;border:1px solid #9ca3af;border-radius:8px;margin-top:4px}
.case{font-weight:400}.case input{margin-right:6px}button{width:100%;padding:14px;border:0;border-radius:10px;background:#b91c1c;color:#fff;font:inherit;font-weight:700;margin-top:8px;cursor:pointer}button.non{background:#e5e7eb;color:#374151}
.carte{perspective:1000px;height:260px;margin:16px 0;cursor:pointer}.int{position:relative;height:100%;transition:transform .8s;transform-style:preserve-3d}.carte.vue .int{transform:rotateY(180deg)}
.dos,.face{position:absolute;inset:0;border-radius:16px;backface-visibility:hidden;-webkit-backface-visibility:hidden;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:16px;overflow:auto}
.dos{background:repeating-linear-gradient(45deg,#b91c1c 0 18px,#991b1b 18px 36px);color:#fff;font-size:72px}.dos small{font-size:16px}.face{background:#f0fdf4;border:3px solid #166534;transform:rotateY(180deg)}.face strong{font-size:28px;color:#166534}.face p{white-space:pre-line;font-size:14px;margin:8px 0 0}
.aide{font-size:13px;color:#6b7280;text-align:center}
</style></head><body><main><h1>🎄 <?php echo esc_html( $titre ); ?></h1><div class="boite"><?php echo $html; // phpcs:ignore -- échappé à la construction ?></div></main>
<?php if ( $p ) : ?>
<script>
(function () {
	var c = document.getElementById('carte'); if (!c) return;
	var occupe = false;
	function cacher() { c.classList.remove('vue'); setTimeout(function () { document.getElementById('nom').textContent = ''; document.getElementById('idees').textContent = ''; }, 800); }
	function tourner() {
		if (occupe) return;
		if (c.classList.contains('vue')) { cacher(); return; }
		occupe = true;
		fetch(location.href, { method: 'POST', body: new URLSearchParams({ faire: 'voir' }), credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (d) {
				occupe = false;
				if (!d.ok) { alert('Carte indisponible : demande au bureau.'); return; }
				document.getElementById('nom').textContent = d.nom;
				document.getElementById('idees').textContent = d.envies ? 'Ses idées :\n' + d.envies : '';
				c.classList.add('vue');
			})
			.catch(function () { occupe = false; alert('Connexion impossible, réessaie.'); });
	}
	c.addEventListener('click', tourner);
	c.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); tourner(); } });
})();
</script>
<?php endif; ?>
</body></html>
		<?php
		exit;
	}
}
