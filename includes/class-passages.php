<?php
/**
 * Passages de grade — module de notation (spécification validée le 03/10/2026, EVOLUTION.md).
 *
 * Principe : le programme de TKD Parcours EST la grille d'examen (poomsae, technique de bras,
 * technique de jambes), complété par des épreuves transverses libres. Depuis le 20/12/2026, c'est
 * la fiche du grade ACTUEL (celui qui précède le grade visé) : une fiche contient ce qu'on apprend
 * en portant le grade pour passer le suivant (règle de l'utilisateur du 04/12/2026, comme les
 * cartes de révision). Avant, la fiche du grade visé donnait un poomsae d'avance.
 * Trois moments au lieu des 7 étapes de l'ancien module Jury :
 *   1. Préparer (wp-admin, un seul écran) : date, candidats (alerte d'âge, jamais bloquante),
 *      juges (entraîneurs + adhérents Poom/Dan), président, réglages Poom.
 *   2. Noter (page mobile du juge, lien personnel / QR, sans compte WordPress, hors ligne) :
 *      keup → Acquis / À revoir / Non acquis ; Poom → note sur 10.
 *   3. Valider (président ou admin) : verdicts proposés, égalités tranchées, « Valider les
 *      grades » écrit le grade sur les fiches (même écriture que l'ancien module :
 *      exam_passages + eleves.grade + note sur la présence à l'examen).
 *
 * Les Dan ne sont jamais un grade visé (examen hors club). Le verdict est calculé dans une
 * seule fonction (resultat_candidat()), seule source de vérité ; la page du juge n'en
 * recalcule aucun.
 *
 * Tables propres au module (garde de version OPT_SCHEMA, sur le modèle de
 * SP_Front_Adhesion::maybe_create_table()) :
 *   sp_cal_passages             un passage = une date (+ son événement « examen » du calendrier)
 *   sp_cal_passage_candidats    élève × passage, grade visé, grille figée (criteres, JSON)
 *   sp_cal_passage_juges        juge × passage, jeton personnel, président
 *   sp_cal_passage_epreuves     épreuves transverses (globales, réutilisées d'un passage à l'autre)
 *   sp_cal_passage_evaluations  une ligne par candidat × juge × critère (mise à jour sur place)
 *
 * @package SP_Build
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class SP_Cal_Passages {

	private static ?self $instance = null;
	private $db;

	const PAGE       = 'sp-cal-passages';
	const CAP        = 'manage_options';
	const SCHEMA     = '1';
	const OPT_SCHEMA = 'sp_cal_passages_schema';

	// Niveaux d'un critère keup
	const NON    = 0;
	const REVOIR = 1;
	const ACQUIS = 2;

	const STATUTS = [ 'preparation' => 'En préparation', 'ouvert' => 'Notation ouverte', 'valide' => 'Validé' ];

	public static function get_instance( $db = null ): self {
		if ( self::$instance === null ) self::$instance = new self( $db );
		return self::$instance;
	}

	private function __construct( $db = null ) {
		$this->db = $db;

		SP_Cal_Schema::enregistrer( 'Passages de grade', [ __CLASS__, 'maybe_create_tables' ] );
		add_action( 'admin_menu', [ $this, 'register_menu' ], 20 );

		foreach ( [ 'creer', 'preparer', 'statut', 'supprimer', 'epreuve', 'epreuve_suppr', 'imprimer', 'remarques', 'juge_suppr', 'juge_ajout', 'kibon', 'poomtire' ] as $a ) {
			add_action( 'admin_post_sp_passage_' . $a, [ $this, 'handle_' . $a ] );
		}

		// Page du juge / écran de validation (hors thème)
		add_action( 'template_redirect', [ $this, 'maybe_render_app' ], 1 );

		// Appels de la page du juge : jeton personnel (juges sans compte) ou admin connecté.
		foreach ( [ 'data', 'noter', 'resultats', 'arbitrer', 'decider', 'valider', 'combats', 'prevenir', 'remarque' ] as $a ) {
			add_action( 'wp_ajax_sp_passage_' . $a,        [ $this, 'ajax_' . $a ] );
			add_action( 'wp_ajax_nopriv_sp_passage_' . $a, [ $this, 'ajax_' . $a ] );
		}
	}

	// ══════════════════════════════════════════════════════════════════════
	// SCHÉMA
	// ══════════════════════════════════════════════════════════════════════

	private static function t( string $nom ): string {
		global $wpdb;
		return $wpdb->prefix . 'sp_cal_' . $nom;
	}

	public static function maybe_create_tables(): void {
		if ( get_option( self::OPT_SCHEMA ) === self::SCHEMA ) return;
		global $wpdb;
		$c = $wpdb->get_charset_collate();

		$wpdb->query( "CREATE TABLE IF NOT EXISTS " . self::t( 'passages' ) . " (
			id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_id      INT UNSIGNED NOT NULL DEFAULT 0,
			date          DATE         NOT NULL,
			titre         VARCHAR(200) NOT NULL DEFAULT '',
			statut        VARCHAR(20)  NOT NULL DEFAULT 'preparation',
			poom_seuil    DECIMAL(4,2) NOT NULL DEFAULT 5.00,
			poom_plancher DECIMAL(4,2) NOT NULL DEFAULT 4.00,
			created_at    DATETIME     NOT NULL,
			valide_at     DATETIME     DEFAULT NULL,
			valide_par    VARCHAR(150) NOT NULL DEFAULT '',
			PRIMARY KEY (id),
			KEY idx_date (date)
		) $c" );

		$wpdb->query( "CREATE TABLE IF NOT EXISTS " . self::t( 'passage_candidats' ) . " (
			id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
			passage_id   INT UNSIGNED NOT NULL,
			eleve_id     INT UNSIGNED NOT NULL,
			categorie    VARCHAR(20)  NOT NULL DEFAULT '',
			grade_actuel VARCHAR(100) NOT NULL DEFAULT '',
			grade_vise   VARCHAR(100) NOT NULL DEFAULT '',
			mode         VARCHAR(10)  NOT NULL DEFAULT 'keup',
			alerte_age   TINYINT UNSIGNED NOT NULL DEFAULT 0,
			criteres     LONGTEXT,
			arbitrages   LONGTEXT,
			decision     VARCHAR(10)  NOT NULL DEFAULT '',
			grade_obtenu VARCHAR(100) NOT NULL DEFAULT '',
			PRIMARY KEY (id),
			UNIQUE KEY passage_eleve (passage_id, eleve_id),
			KEY idx_eleve (eleve_id)
		) $c" );

		$wpdb->query( "CREATE TABLE IF NOT EXISTS " . self::t( 'passage_juges' ) . " (
			id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
			passage_id INT UNSIGNED NOT NULL,
			origine    VARCHAR(12)  NOT NULL DEFAULT 'entraineur',
			ref_id     INT UNSIGNED NOT NULL DEFAULT 0,
			nom        VARCHAR(150) NOT NULL DEFAULT '',
			president  TINYINT(1)   NOT NULL DEFAULT 0,
			token      VARCHAR(40)  NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY token (token),
			UNIQUE KEY passage_juge (passage_id, origine, ref_id)
		) $c" );

		$wpdb->query( "CREATE TABLE IF NOT EXISTS " . self::t( 'passage_epreuves' ) . " (
			id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
			nom           VARCHAR(150) NOT NULL DEFAULT '',
			portee        VARCHAR(12)  NOT NULL DEFAULT 'tous',
			portee_valeur TEXT,
			type          VARCHAR(10)  NOT NULL DEFAULT 'niveaux',
			seuil_acquis  DECIMAL(8,2) DEFAULT NULL,
			seuil_revoir  DECIMAL(8,2) DEFAULT NULL,
			unite         VARCHAR(30)  NOT NULL DEFAULT '',
			ordre         INT          NOT NULL DEFAULT 0,
			actif         TINYINT(1)   NOT NULL DEFAULT 1,
			PRIMARY KEY (id)
		) $c" );

		$wpdb->query( "CREATE TABLE IF NOT EXISTS " . self::t( 'passage_evaluations' ) . " (
			id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
			candidat_id INT UNSIGNED NOT NULL,
			juge_id     INT UNSIGNED NOT NULL,
			critere     VARCHAR(40)  NOT NULL,
			niveau      TINYINT      DEFAULT NULL,
			valeur      DECIMAL(8,2) DEFAULT NULL,
			remarque    TEXT,
			updated_at  DATETIME     NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY cand_juge_crit (candidat_id, juge_id, critere),
			KEY idx_juge (juge_id)
		) $c" );

		// Ne marquer le schéma à jour que si toutes les tables existent (droits SQL limités
		// chez l'hébergeur : on retentera au prochain chargement plutôt que de croire que c'est fait).
		foreach ( [ 'passages', 'passage_candidats', 'passage_juges', 'passage_epreuves', 'passage_evaluations' ] as $n ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::t( $n ) ) ) !== self::t( $n ) ) {
				throw new \RuntimeException( 'table ' . self::t( $n ) . ' non créée' ); // module central : nouvel essai dans 10 min
			}
		}
		update_option( self::OPT_SCHEMA, self::SCHEMA );
	}

	// ══════════════════════════════════════════════════════════════════════
	// LECTURES
	// ══════════════════════════════════════════════════════════════════════

	private function get_passage( int $id ) {
		global $wpdb;
		return $id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'passages' ) . ' WHERE id = %d', $id ) ) : null;
	}

	/** @return object[] candidats du passage, avec nom / prénom de l'élève, triés par catégorie puis nom */
	private function get_candidats( int $passage_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT c.*, e.nom, e.prenom FROM ' . self::t( 'passage_candidats' ) . ' c
			 LEFT JOIN ' . $this->db->table_eleves() . ' e ON e.id = c.eleve_id
			 WHERE c.passage_id = %d', $passage_id
		) );
		$ordre_cat = [ 'Baby' => 0, 'Enfant' => 1, 'Ado/adulte' => 2 ];
		usort( $rows, static function ( $a, $b ) use ( $ordre_cat ) {
			$ca = $ordre_cat[ $a->categorie ] ?? 9;
			$cb = $ordre_cat[ $b->categorie ] ?? 9;
			return $ca <=> $cb ?: strcasecmp( $a->nom . ' ' . $a->prenom, $b->nom . ' ' . $b->prenom );
		} );
		foreach ( $rows as $r ) {
			$r->criteres   = json_decode( (string) $r->criteres, true ) ?: [];
			$r->arbitrages = json_decode( (string) $r->arbitrages, true ) ?: [];
		}
		return $rows;
	}

	private function get_juges( int $passage_id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::t( 'passage_juges' ) . ' WHERE passage_id = %d ORDER BY president DESC, nom ASC', $passage_id
		) );
	}

	private function get_epreuves( bool $actives_seulement = false ): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . self::t( 'passage_epreuves' )
			. ( $actives_seulement ? ' WHERE actif = 1' : '' ) . ' ORDER BY ordre ASC, nom ASC' );
	}

	/** Élèves concernés par les grades : actifs, hors renforcement musculaire. */
	private function get_eleves_tkd(): array {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . $this->db->table_eleves() . ' WHERE actif = 1 ORDER BY nom ASC, prenom ASC' );
		return array_values( array_filter( $rows, static function ( $el ) {
			return ! preg_match( '/renfo|renforcement/i', (string) ( $el->categorie_saisie ?? '' ) );
		} ) );
	}

	// ══════════════════════════════════════════════════════════════════════
	// PARCOURS : catégorie, grade visé, âge, grille
	// ══════════════════════════════════════════════════════════════════════

	/** Catégorie sp-build → chaîne de TKD Parcours (Baby / Enfant / Ado/adulte), '' si aucune. */
	private static function cat_parcours( string $categorie_age ): string {
		$c = mb_strtolower( $categorie_age );
		if ( strpos( $c, 'baby' ) !== false )   return 'Baby';
		if ( strpos( $c, 'enfant' ) !== false ) return 'Enfant';
		if ( strpos( $c, 'ado' ) !== false || strpos( $c, 'adulte' ) !== false ) return 'Ado/adulte';
		return '';
	}

	/** Clé de comparaison d'un grade : minuscules, sans espaces, « 1er » = « 1e », « ° » = « e ». */
	private static function cle_grade( string $g ): string {
		return SpCalPro_DB::cle_grade( $g );
	}

	public static function est_dan( string $g ): bool  { return (bool) preg_match( '/\bdan\b/iu', $g ); }
	public static function est_poom( string $g ): bool { return (bool) preg_match( '/\bpoom\b/iu', $g ); }

	/** Chaîne du Parcours pour une catégorie : [ [ 'grade', 'min_age', 'poomsae', … ], … ] */
	private function chaine( string $cat ): array {
		$p = $this->db->get_parcours_claira();
		return $p[ $cat ] ?? [];
	}

	/** Position d'un grade dans la chaîne, -1 si absent. */
	private static function position( array $chaine, string $grade ): int {
		$cle = self::cle_grade( $grade );
		if ( $cle === '' ) return -1;
		foreach ( $chaine as $i => $g ) {
			if ( self::cle_grade( $g['grade'] ) === $cle ) return $i;
		}
		return -1;
	}

	private function entree_grade( string $cat, string $grade ): ?array {
		$ch = $this->chaine( $cat );
		$i  = self::position( $ch, $grade );
		return $i >= 0 ? $ch[ $i ] : null;
	}

	/**
	 * Fiche dont on lit le programme de l'examen d'un grade visé : celle du grade qui le précède
	 * dans la chaîne (le grade actuel), null si le grade visé est absent ou le premier.
	 */
	private function fiche_examen( string $cat, string $grade_vise ): ?array {
		$ch = $this->chaine( $cat );
		$i  = self::position( $ch, $grade_vise );
		return $i > 0 ? $ch[ $i - 1 ] : null;
	}

	/**
	 * Grade visé par défaut : le grade suivant dans le Parcours ; un élève sans grade vise le
	 * deuxième de la chaîne (le premier est la ceinture de départ). '' si inconnu ou si le
	 * suivant est un Dan (examen hors club).
	 */
	private function grade_vise_defaut( $el ): string {
		$ch = $this->chaine( self::cat_parcours( (string) $el->categorie_age ) );
		if ( ! $ch ) return '';
		$i = trim( (string) $el->grade ) === '' ? 0 : self::position( $ch, (string) $el->grade );
		if ( $i < 0 || ! isset( $ch[ $i + 1 ] ) ) return '';
		$suivant = $ch[ $i + 1 ]['grade'];
		return self::est_dan( $suivant ) ? '' : $suivant;
	}

	/**
	 * Âge à une date (Y-m-d). annee_naissance porte l'année ; date_naissance « JJ/MM » (ou
	 * « JJ/MM/AAAA » sur d'anciennes fiches) sert à savoir si l'anniversaire est passé.
	 */
	private static function age_a( $el, string $date ): ?int {
		$an = intval( $el->annee_naissance ?? 0 );
		$dn = (string) ( $el->date_naissance ?? '' );
		if ( ! $an && preg_match( '#^\d{1,2}/\d{1,2}/(\d{4})$#', $dn, $m ) ) $an = intval( $m[1] );
		if ( ! $an ) return null;
		$ts  = strtotime( $date ) ?: current_time( 'timestamp' );
		$age = intval( gmdate( 'Y', $ts ) ) - $an;
		if ( preg_match( '#^(\d{1,2})/(\d{1,2})#', $dn, $m ) && sprintf( '%02d%02d', $m[2], $m[1] ) > gmdate( 'md', $ts ) ) $age--;
		return $age >= 0 ? $age : null;
	}

	/** Nombre d'années manquantes par rapport à l'âge minimum conseillé du grade visé (0 = pas d'alerte). */
	private function alerte_age( $el, string $cat, string $grade_vise, string $date ): int {
		$g   = $this->entree_grade( $cat, $grade_vise );
		$age = self::age_a( $el, $date );
		if ( ! $g || $g['min_age'] === null || $age === null ) return 0;
		return max( 0, $g['min_age'] - $age );
	}

	/**
	 * Grille d'un candidat : programme du grade visé (Parcours) + épreuves transverses qui le
	 * concernent. Figée sur le candidat (colonne criteres) pour qu'une modification du Parcours
	 * pendant l'examen ne change pas ce que les juges sont en train de noter.
	 * Baby (02/12/2026) : pas de programme technique à noter, seulement leurs épreuves ; le
	 * programme ne revient que si aucune épreuve active ne les concerne (grille jamais vide).
	 */
	private function grille( string $cat, string $grade_vise ): array {
		$programme = [];
		$g         = $this->fiche_examen( $cat, $grade_vise );
		foreach ( $g ? self::programme( $g ) : [] as $p ) {
			$programme[] = $p + [ 'type' => 'niveaux', 'seuil_acquis' => null, 'seuil_revoir' => null, 'unite' => '' ];
		}
		$epreuves = [];
		$cle_vise = self::cle_grade( $grade_vise );
		foreach ( $this->get_epreuves( true ) as $ep ) {
			if ( $ep->portee === 'categorie' && ! in_array( $cat, self::cats_portee( $ep ), true ) ) continue;
			if ( $ep->portee === 'grades' ) {
				$liste = array_map( [ __CLASS__, 'cle_grade' ], (array) ( json_decode( (string) $ep->portee_valeur, true ) ?: [] ) );
				if ( ! in_array( $cle_vise, $liste, true ) ) continue;
			}
			$epreuves[] = [
				'cle'          => 'e:' . intval( $ep->id ),
				'libelle'      => $ep->nom,
				'detail'       => '',
				'type'         => $ep->type,
				'seuil_acquis' => $ep->seuil_acquis !== null ? floatval( $ep->seuil_acquis ) : null,
				'seuil_revoir' => $ep->seuil_revoir !== null ? floatval( $ep->seuil_revoir ) : null,
				'unite'        => $ep->unite,
			];
		}
		if ( $cat === 'Baby' && $epreuves ) return $epreuves;
		return self::ordonner( $programme, $epreuves );
	}

	/**
	 * Ordre de la fiche du juge (retour du passage du 19/12/2026) :
	 *  - une épreuve « Kibon » réunit bras et jambes : quand elle s'applique au candidat, les
	 *    lignes Bras et Jambes du Parcours ne sont plus notées (elles restent dans le programme
	 *    affiché à l'élève) ;
	 *  - une épreuve dont le nom contient « poomsae » (poomsae tiré) se place juste sous le
	 *    poomsae du grade ; les autres épreuves suivent dans leur ordre.
	 */
	private static function ordonner( array $programme, array $epreuves ): array {
		$kibon = false;
		foreach ( $epreuves as $e ) if ( preg_match( '/kibon/iu', (string) $e['libelle'] ) ) $kibon = true;
		if ( $kibon ) {
			$programme = array_values( array_filter( $programme, static function ( $p ) {
				return ! in_array( $p['cle'], [ 'p:tech_bras', 'p:tech_jambes' ], true );
			} ) );
		}
		$poom = []; $autres = [];
		foreach ( $epreuves as $e ) {
			if ( preg_match( '/poomsae/iu', (string) $e['libelle'] ) ) $poom[] = $e; else $autres[] = $e;
		}
		$out = []; $place = false;
		foreach ( $programme as $p ) {
			$out[] = $p;
			if ( $p['cle'] === 'p:poomsae' ) { $out = array_merge( $out, $poom ); $place = true; }
		}
		if ( ! $place ) $out = array_merge( $poom, $out );
		return array_merge( $out, $autres );
	}

	/**
	 * Compléments d'affichage des candidats pour l'écran du juge et du président :
	 * rang de la ceinture actuelle dans la chaîne du Parcours (tri par couleur) et petite photo
	 * de la fiche adhérent (usage interne au jury : pas de diffusion, le droit à l'image n'entre
	 * pas en jeu), avec son recadrage.
	 */
	private function enrichir( array $cands, string $date = '' ): array {
		global $wpdb;
		if ( ! $cands ) return $cands;
		$date = $date ?: current_time( 'Y-m-d' );
		$ids  = implode( ',', array_unique( array_map( 'intval', array_column( $cands, 'eleve_id' ) ) ) );
		$els  = [];
		foreach ( $wpdb->get_results( 'SELECT * FROM ' . $this->db->table_eleves() . " WHERE id IN ($ids)" ) as $el ) $els[ intval( $el->id ) ] = $el;
		$chaines = [];
		foreach ( $cands as $c ) {
			$cat = (string) $c->categorie;
			if ( ! isset( $chaines[ $cat ] ) ) $chaines[ $cat ] = $this->chaine( $cat );
			$c->rang        = trim( (string) $c->grade_actuel ) === '' ? -1 : self::position( $chaines[ $cat ], (string) $c->grade_actuel );
			$c->photo       = '';
			$c->photo_style = '';
			$el = $els[ intval( $c->eleve_id ) ] ?? null;
			$c->age = $el ? self::age_a( $el, $date ) : null; // âge le jour du passage (21/12/2026)
			if ( $el && ! empty( $el->photo_url ) ) {
				$aid = attachment_url_to_postid( $el->photo_url );
				$url = $aid ? wp_get_attachment_image_url( $aid, 'medium' ) : '';
				$c->photo = esc_url_raw( $url ?: $el->photo_url );
				if ( class_exists( 'SP_Cal_Carte' ) ) $c->photo_style = SP_Cal_Carte::style_photo( $el );
			}
		}
		return $cands;
	}

	/** Programme d'un grade du Parcours : [ [ 'cle', 'libelle', 'detail' ], … ] (champs vides ignorés). */
	private static function programme( array $g ): array {
		$out = [];
		foreach ( [ 'poomsae' => 'Poomsae', 'tech_bras' => 'Bras', 'tech_jambes' => 'Jambes' ] as $champ => $libelle ) {
			$txt = trim( preg_replace( '/\s*[\r\n]+\s*/', ' / ', (string) $g[ $champ ] ) );
			if ( $txt !== '' ) $out[] = [ 'cle' => 'p:' . $champ, 'libelle' => $libelle, 'detail' => $txt ];
		}
		return $out;
	}

	private function maj_grille_candidat( $cand ): void {
		global $wpdb;
		$wpdb->update( self::t( 'passage_candidats' ),
			[ 'criteres' => wp_json_encode( $this->grille( $cand->categorie, $cand->grade_vise ) ) ],
			[ 'id' => intval( $cand->id ) ] );
	}

	// ══════════════════════════════════════════════════════════════════════
	// CALCUL DU VERDICT — seule source de vérité
	// ══════════════════════════════════════════════════════════════════════

	/** Niveau keup d'une évaluation : direct (niveaux) ou converti par les seuils (note, mesure). */
	private static function niveau_eval( array $crit, $ev ): ?int {
		if ( $crit['type'] === 'niveaux' ) return $ev->niveau !== null ? intval( $ev->niveau ) : null;
		if ( $ev->valeur === null ) return null;
		$v = floatval( $ev->valeur );
		$a = $crit['seuil_acquis'] ?? ( $crit['type'] === 'note' ? 5 : null );
		$r = $crit['seuil_revoir'] ?? ( $crit['type'] === 'note' ? 4 : null );
		if ( $a === null ) return null;
		if ( $v >= $a ) return self::ACQUIS;
		if ( $r !== null && $v >= $r ) return self::REVOIR;
		return self::NON;
	}

	/** Note sur 10 (Poom) : saisie directe, ou mesure ramenée sur 10 (seuil « acquis » = 10/10). */
	private static function note_eval( array $crit, $ev ): ?float {
		if ( $ev->valeur === null ) return null;
		$v = floatval( $ev->valeur );
		if ( $crit['type'] !== 'mesure' ) return max( 0, min( 10, $v ) );
		$a = $crit['seuil_acquis'] ?? null;
		return $a ? round( max( 0, min( 10, $v / $a * 10 ) ), 2 ) : null;
	}

	/**
	 * Résultat d'un candidat à partir des évaluations de tous les juges.
	 *   keup : par critère, l'avis majoritaire ; égalité → tranchée par le président (arbitrages),
	 *          sinon le critère reste « égalité ». Admis si aucun « Non acquis » et au plus un
	 *          « À revoir ».
	 *   Poom : par critère, moyenne des juges ; admis si moyenne générale ≥ seuil et aucune
	 *          épreuve sous le plancher.
	 * Un critère sans évaluation ou une égalité non tranchée → proposition « incomplet ».
	 *
	 * @param object   $cand   candidat (criteres et arbitrages décodés)
	 * @param object[] $evals  évaluations du candidat (tous juges)
	 * @param array    $noms   juge_id => nom
	 */
	private function resultat_candidat( $cand, array $evals, $passage, array $noms ): array {
		$par_crit  = [];
		$remarques = [];
		foreach ( $evals as $ev ) {
			if ( $ev->critere === '_remarque' ) {
				if ( trim( (string) $ev->remarque ) !== '' ) $remarques[] = [ 'juge' => $noms[ $ev->juge_id ] ?? 'Juge', 'juge_id' => intval( $ev->juge_id ), 'texte' => $ev->remarque ];
				continue;
			}
			$par_crit[ $ev->critere ][] = $ev;
		}

		$lignes  = [];
		$complet = true;
		$poom    = $cand->mode === 'poom';
		$nb_non  = 0; $nb_revoir = 0; $moyennes = [];

		foreach ( $cand->criteres as $crit ) {
			$ligne = [ 'cle' => $crit['cle'], 'libelle' => $crit['libelle'], 'detail' => $crit['detail'] ?? '', 'votes' => [], 'statut' => 'ok' ];
			foreach ( $par_crit[ $crit['cle'] ] ?? [] as $ev ) {
				$val = $poom ? self::note_eval( $crit, $ev ) : self::niveau_eval( $crit, $ev );
				if ( $val === null ) continue;
				$ligne['votes'][] = [ 'juge' => $noms[ $ev->juge_id ] ?? 'Juge', 'juge_id' => $ev->juge_id, 'valeur' => $val, 'brut' => $ev->valeur !== null ? floatval( $ev->valeur ) : null ];
			}
			$vals = array_column( $ligne['votes'], 'valeur' );

			if ( ! $vals ) {
				$ligne['statut'] = 'manquant';
				$complet = false;
			} elseif ( $poom ) {
				$ligne['moyenne'] = round( array_sum( $vals ) / count( $vals ), 2 );
				$moyennes[]       = $ligne['moyenne'];
				$ligne['desaccord'] = ( max( $vals ) - min( $vals ) ) >= 2;
			} else {
				$compte = array_count_values( array_map( 'intval', $vals ) );
				$max    = max( $compte );
				$tetes  = array_keys( array_filter( $compte, static fn( $n ) => $n === $max ) );
				$ligne['desaccord'] = count( $compte ) > 1;
				if ( count( $tetes ) === 1 ) {
					$ligne['niveau'] = intval( $tetes[0] );
				} elseif ( isset( $cand->arbitrages[ $crit['cle'] ] ) ) {
					$ligne['niveau']  = intval( $cand->arbitrages[ $crit['cle'] ] );
					$ligne['arbitre'] = true;
				} else {
					$ligne['statut'] = 'egalite';
					$ligne['candidats_egalite'] = array_map( 'intval', $tetes );
					$complet = false;
				}
				if ( isset( $ligne['niveau'] ) ) {
					if ( $ligne['niveau'] === self::NON )    $nb_non++;
					if ( $ligne['niveau'] === self::REVOIR ) $nb_revoir++;
				}
			}
			$lignes[] = $ligne;
		}

		$res = [ 'criteres' => $lignes, 'remarques' => $remarques, 'proposition' => 'incomplet' ];
		if ( ! $cand->criteres ) {
			$res['raison'] = 'Aucun critère : grade visé absent du Parcours et aucune épreuve transverse.';
			return $res;
		}
		if ( ! $complet ) return $res;

		if ( $poom ) {
			$seuil    = floatval( $passage->poom_seuil );
			$plancher = floatval( $passage->poom_plancher );
			$moy      = round( array_sum( $moyennes ) / count( $moyennes ), 2 );
			$res['moyenne'] = $moy;
			$res['proposition'] = ( $moy >= $seuil && min( $moyennes ) >= $plancher ) ? 'admis' : 'ajourne';
			$res['raison'] = $res['proposition'] === 'admis'
				? sprintf( 'Moyenne %s/10 ≥ %s, aucune épreuve sous %s.', self::nb( $moy ), self::nb( $seuil ), self::nb( $plancher ) )
				: ( $moy < $seuil ? sprintf( 'Moyenne %s/10 < %s.', self::nb( $moy ), self::nb( $seuil ) )
				                  : sprintf( 'Une épreuve sous le plancher (%s/10).', self::nb( $plancher ) ) );
		} else {
			$res['proposition'] = ( $nb_non === 0 && $nb_revoir <= 1 ) ? 'admis' : 'ajourne';
			$res['raison'] = sprintf( '%d non acquis, %d à revoir.', $nb_non, $nb_revoir );
		}
		return $res;
	}

	private static function nb( $v ): string {
		return rtrim( rtrim( number_format( (float) $v, 2, ',', '' ), '0' ), ',' );
	}

	/** Résultats de tous les candidats d'un passage (écran de validation). */
	private function resultats( $passage ): array {
		global $wpdb;
		$cands = $this->enrichir( $this->get_candidats( intval( $passage->id ) ), (string) $passage->date );
		$noms  = [];
		foreach ( $this->get_juges( intval( $passage->id ) ) as $j ) $noms[ intval( $j->id ) ] = $j->nom;

		$evals_par_cand = [];
		if ( $cands ) {
			$ids  = implode( ',', array_map( 'intval', array_column( $cands, 'id' ) ) );
			foreach ( $wpdb->get_results( 'SELECT * FROM ' . self::t( 'passage_evaluations' ) . " WHERE candidat_id IN ($ids)" ) as $ev ) {
				$ev->juge_id = intval( $ev->juge_id );
				$evals_par_cand[ intval( $ev->candidat_id ) ][] = $ev;
			}
		}
		$out = [];
		foreach ( $cands as $c ) {
			$out[] = array_merge( self::candidat_public( $c ), [
				'resultat'     => $this->resultat_candidat( $c, $evals_par_cand[ intval( $c->id ) ] ?? [], $passage, $noms ),
				'decision'     => $c->decision,
				'grade_obtenu' => $c->grade_obtenu,
			] );
		}
		return $out;
	}

	// ══════════════════════════════════════════════════════════════════════
	// APPLICATION ADHÉRENT — carte « Mon prochain grade » (phase 2)
	// ══════════════════════════════════════════════════════════════════════

	/** Durée pendant laquelle le retour du dernier passage reste affiché dans l'application. */
	const JOURS_RETOUR = 183;
	const JOURS_NOUVEAU = 7;

	/**
	 * Messages génériques lus dans l'appli quand aucun juge n'a laissé de remarque (23/12/2026,
	 * demande de l'utilisateur). Signés « L'équipe des entraîneurs ». Modifiables ici seulement :
	 * l'écran des résultats les reçoit pour l'aperçu.
	 */
	const MESSAGES_AUTO = [
		'admis'   => 'Nous te félicitons pour l\'obtention de ton grade : {grade}. Continue comme ça !',
		'ajourne' => 'Ce n\'est que partie remise : continue à t\'entraîner, tes entraîneurs sont là pour t\'aider à préparer le prochain passage.',
	];

	private static function message_auto( string $decision, string $grade ): string {
		return str_replace( '{grade}', $grade, self::MESSAGES_AUTO[ $decision ] ?? '' );
	}

	/**
	 * Données de la carte « Mon prochain grade » (route /eleve/me de l'application) :
	 *   prochain : grade suivant dans le Parcours, son programme et sa vidéo (dan = true si le
	 *              suivant est un Dan : examen hors club, pas de programme affiché ; ni programme
	 *              ni vidéo pour les Baby, qui ne sont pas notés sur leur cahier) ;
	 *   prevu    : passage à venir où l'élève est déjà candidat ;
	 *   retour   : dernier passage validé (moins de JOURS_RETOUR jours) — décision, chaque
	 *              critère, points à revoir, remarques des juges (sans leur nom).
	 * Le retour reprend resultat_candidat(), le même calcul que l'écran du président.
	 *
	 * @param object $el ligne de sp_cal_eleves
	 * @return array|null null si rien à montrer (pas de Parcours ni de passage)
	 */
	public function donnees_eleve( $el ): ?array {
		global $wpdb;
		$eid = intval( $el->id );
		$out = [ 'prochain' => null, 'prevu' => null, 'retour' => null ];

		// ── Prochain grade
		$cat  = self::cat_parcours( (string) $el->categorie_age );
		$baby = $cat === 'Baby';
		$ch   = $this->chaine( $cat );
		if ( $ch ) {
			$i = trim( (string) $el->grade ) === '' ? 0 : self::position( $ch, (string) $el->grade );
			if ( $i >= 0 && isset( $ch[ $i + 1 ] ) ) {
				$g = $ch[ $i + 1 ];
				$f = $ch[ $i ]; // fiche du grade actuel : programme à présenter pour passer $g (20/12/2026)
				if ( self::est_dan( $g['grade'] ) ) {
					$out['prochain'] = [ 'grade' => $g['grade'], 'dan' => true ];
				} else {
					$age = self::age_a( $el, current_time( 'Y-m-d' ) );
					$out['prochain'] = [
						'grade'      => $g['grade'],
						'dan'        => false,
						'programme'  => $baby ? [] : array_map( static fn( $p ) => [ 'libelle' => $p['libelle'], 'detail' => $p['detail'] ], self::programme( $f ) ),
						'video_url'  => $baby ? '' : esc_url_raw( $f['video_url'] ),
						'min_age'    => $g['min_age'],
						// Écart d'âge positif = encore trop jeune (information, jamais bloquant).
						'ans_avant'  => ( $g['min_age'] !== null && $age !== null ) ? max( 0, $g['min_age'] - $age ) : 0,
					];
				}
			}
		}

		$tp = self::t( 'passages' );
		$tc = self::t( 'passage_candidats' );

		// ── Passage à venir
		$prevu = $wpdb->get_row( $wpdb->prepare(
			"SELECT p.date, c.grade_vise FROM $tc c INNER JOIN $tp p ON p.id = c.passage_id
			 WHERE c.eleve_id = %d AND p.statut IN ('preparation','ouvert') AND p.date >= %s ORDER BY p.date ASC LIMIT 1",
			$eid, current_time( 'Y-m-d' )
		) );
		if ( $prevu ) $out['prevu'] = [ 'date_fr' => self::date_fr( $prevu->date ), 'grade_vise' => $prevu->grade_vise ];

		// ── Retour du dernier passage validé
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT c.id AS cid FROM $tc c INNER JOIN $tp p ON p.id = c.passage_id
			 WHERE c.eleve_id = %d AND p.statut = 'valide' AND c.decision <> '' AND p.date >= %s ORDER BY p.date DESC, p.id DESC LIMIT 1",
			$eid, gmdate( 'Y-m-d', current_time( 'timestamp' ) - self::JOURS_RETOUR * DAY_IN_SECONDS )
		) );
		if ( $row ) {
			$cand = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $tc WHERE id = %d", intval( $row->cid ) ) );
			$p    = $this->get_passage( intval( $cand->passage_id ) );
			$cand->criteres   = json_decode( (string) $cand->criteres, true ) ?: [];
			$cand->arbitrages = json_decode( (string) $cand->arbitrages, true ) ?: [];
			$evals = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'passage_evaluations' ) . ' WHERE candidat_id = %d', intval( $cand->id ) ) );
			foreach ( $evals as $ev ) $ev->juge_id = intval( $ev->juge_id );
			$res   = $this->resultat_candidat( $cand, $evals, $p, [] );
			$poom  = $cand->mode === 'poom';
			$crits = [];
			$revoir = [];
			foreach ( $res['criteres'] as $l ) {
				$c = [ 'libelle' => $l['libelle'], 'detail' => $l['detail'] ];
				if ( $poom && isset( $l['moyenne'] ) ) {
					$c['note'] = $l['moyenne'];
					if ( $l['moyenne'] < floatval( $p->poom_seuil ) ) $revoir[] = $l['libelle'];
				} elseif ( isset( $l['niveau'] ) ) {
					$c['niveau'] = $l['niveau'];
					if ( $l['niveau'] !== self::ACQUIS ) $revoir[] = $l['libelle'];
				}
				$crits[] = $c;
			}
			$g_vise = $this->fiche_examen( (string) $cand->categorie, (string) $cand->grade_vise );
			$out['retour'] = [
				'date_fr'      => self::date_fr( $p->date ),
				'grade_vise'   => $cand->grade_vise,
				'decision'     => $cand->decision,
				'grade_obtenu' => $cand->grade_obtenu,
				'mode'         => $cand->mode,
				'moyenne'      => $res['moyenne'] ?? null,
				'criteres'     => $crits,
				'a_revoir'     => $revoir,
				'remarques'    => array_values( array_map( static fn( $r ) => $r['texte'], $res['remarques'] ) ),
				// Aucune remarque de juge : message générique, calculé à l'affichage, jamais enregistré.
				'message_auto' => $res['remarques'] ? '' : self::message_auto( (string) $cand->decision, (string) ( $cand->grade_obtenu ?: $cand->grade_vise ) ),
				'video_url'    => $g_vise && $cand->categorie !== 'Baby' ? esc_url_raw( $g_vise['video_url'] ) : '',
				// Badge « Nouveau résultat » dans l'appli pendant JOURS_NOUVEAU après la validation (21/12/2026).
				'nouveau'      => $p->valide_at && strtotime( $p->valide_at ) >= current_time( 'timestamp' ) - self::JOURS_NOUVEAU * DAY_IN_SECONDS,
			];
		}

		return ( $out['prochain'] || $out['prevu'] || $out['retour'] ) ? $out : null;
	}

	private static function candidat_public( $c ): array {
		return [
			'id'           => intval( $c->id ),
			'nom'          => (string) $c->nom,
			'prenom'       => (string) $c->prenom,
			'categorie'    => $c->categorie,
			'grade_actuel' => $c->grade_actuel,
			'grade_vise'   => $c->grade_vise,
			'mode'         => $c->mode,
			'alerte_age'   => intval( $c->alerte_age ),
			'criteres'     => $c->criteres,
			'rang'         => isset( $c->rang ) ? intval( $c->rang ) : -1,
			'photo'        => (string) ( $c->photo ?? '' ),
			'photo_style'  => (string) ( $c->photo_style ?? '' ),
			'age'          => isset( $c->age ) ? $c->age : null,
		];
	}

	// ══════════════════════════════════════════════════════════════════════
	// ADMIN — MENU ET PAGES
	// ══════════════════════════════════════════════════════════════════════

	public function register_menu(): void {
		add_submenu_page( 'sp-cal-pro', 'Passages de grade', '🥋 Passages de grade', self::CAP, self::PAGE, [ $this, 'render_page' ] );
	}

	private static function url( array $args = [] ): string {
		return add_query_arg( array_merge( [ 'page' => self::PAGE ], $args ), admin_url( 'admin.php' ) );
	}

	public static function url_juge( string $token ): string {
		return add_query_arg( 'sp_passage', $token, home_url( '/' ) );
	}

	private static function url_validation( int $passage_id ): string {
		return add_query_arg( 'sp_passage_admin', $passage_id, home_url( '/' ) );
	}

	public function render_page(): void {
		if ( ! current_user_can( self::CAP ) ) wp_die( 'Accès refusé.' );
		$this->notice();
		echo '<div class="wrap sp-cal-wrap sp-pg">';
		$this->styles_admin();
		$pid = intval( $_GET['passage'] ?? 0 );
		$tab = sanitize_key( $_GET['tab'] ?? '' );
		if ( $pid && ( $p = $this->get_passage( $pid ) ) ) {
			$this->page_passage( $p );
		} else {
			echo '<h1>🥋 Passages de grade</h1>';
			SP_Cal_Menu::onglets_grades( $tab === 'epreuves' ? 'epreuves' : 'passages' );
			$tab === 'epreuves' ? $this->page_epreuves() : $this->page_liste();
		}
		echo '</div>';
	}

	private function notice(): void {
		$msgs = [
			'cree'      => [ 'success', 'Passage créé (événement « examen » ajouté au calendrier). Choisissez les candidats et les juges.' ],
			'enreg'     => [ 'success', 'Préparation enregistrée.' ],
			'ouvert'    => [ 'success', 'Notation ouverte : les juges peuvent noter avec leur lien ou leur QR code.' ],
			'prep'      => [ 'success', 'Passage repassé en préparation : les juges ne peuvent plus noter (leurs notes sont conservées).' ],
			'rouvert'   => [ 'warning', 'Passage rouvert. Les grades déjà écrits sur les fiches ne sont pas annulés ; une nouvelle validation les réécrira.' ],
			'suppr'     => [ 'success', 'Passage supprimé.' ],
			'ep_ok'     => [ 'success', 'Épreuve enregistrée. Elle s\'applique aux candidats ajoutés ensuite et à l\'ouverture des passages.' ],
			'ep_suppr'  => [ 'success', 'Épreuve supprimée.' ],
			'incomplet' => [ 'error', 'Pour ouvrir la notation, il faut au moins un candidat, un juge et un président de jury.' ],
			'enreg_incomplet' => [ 'warning', 'Préparation enregistrée, mais la notation n\'est pas ouverte : il faut au moins un candidat, un juge et un président de jury.' ],
			'valide'    => [ 'error', 'Ce passage est validé : rouvrez-le d\'abord pour le modifier.' ],
			'juge_suppr' => [ 'success', 'Juge retiré du passage. Son lien ne fonctionne plus.' ],
			'juge_ajout' => [ 'success', 'Juge ajouté au passage : son lien et son QR code sont dans « Liens des juges ». Aucune autre donnée n\'a été modifiée.' ],
			'kibon_ok'  => [ 'success', 'Bras et Jambes regroupés dans Kibon : %s.' ],
			'poomtire_ok' => [ 'success', 'Poomsae tiré retiré : %s.' ],
			'rem_ok'    => [ 'success', 'Remarques enregistrées. Elles apparaissent sur l\'écran du président, les feuilles remplies et l\'appli du candidat.' ],
		];
		$k = sanitize_key( $_GET['msg'] ?? '' );
		if ( isset( $msgs[ $k ] ) ) {
			$txt = in_array( $k, [ 'kibon_ok', 'poomtire_ok' ], true ) ? sprintf( $msgs[ $k ][1], sanitize_text_field( wp_unslash( $_GET['detail'] ?? '' ) ) ) : $msgs[ $k ][1];
			echo '<div class="notice notice-' . esc_attr( $msgs[ $k ][0] ) . ' is-dismissible"><p>' . esc_html( $txt ) . '</p></div>';
		}
	}

	private function styles_admin(): void {
		?>
		<style>
		.sp-pg .sp-pg-box{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px 20px;margin:16px 0;max-width:1100px;}
		.sp-pg .sp-pg-box h2{margin:0 0 4px;font-size:16px;}
		.sp-pg .sp-pg-box .description{margin:0 0 12px;}
		.sp-pg .sp-pg-badge{display:inline-block;padding:2px 10px;border-radius:12px;font-size:12px;font-weight:600;}
		.sp-pg .st-preparation{background:#f0f0f1;color:#50575e;}
		.sp-pg .st-ouvert{background:#dbeafe;color:#1d4ed8;}
		.sp-pg .st-valide{background:#dcfce7;color:#15803d;}
		.sp-pg .st-ajourne{background:#fee2e2;color:#b91c1c;}
		.sp-pg tr.sp-pg-rem-ligne td{padding-top:0;border-bottom:1px solid #dcdcde;}
		.sp-pg .sp-pg-res-outils{margin:0 0 10px;}
		.sp-pg .sp-pg-rem summary{cursor:pointer;color:#2271b1;font-size:12px;}
		.sp-pg .sp-pg-rem form{margin:8px 0;max-width:700px;}
		.sp-pg .sp-pg-rem label{display:block;margin:0 0 8px;}
		.sp-pg .sp-pg-rem textarea{display:block;width:100%;margin-top:3px;}
		.sp-pg table.sp-pg-table{border-collapse:collapse;width:100%;}
		.sp-pg .sp-pg-table th,.sp-pg .sp-pg-table td{padding:6px 8px;border-bottom:1px solid #f0f0f1;text-align:left;vertical-align:middle;}
		.sp-pg .sp-pg-table tr.sel{background:#f0f6fc;}
		.sp-pg .sp-pg-table tr.cat td{background:#f6f7f7;font-weight:700;padding-top:12px;}
		.sp-pg .sp-pg-table tr.cat .sp-pg-catnb{font-weight:400;}
		.sp-pg .sp-pg-ep-actions{white-space:nowrap;}
		.sp-pg .sp-pg-ep-actions form{display:inline;margin-left:12px;}
		.sp-pg .sp-pg-alerte{color:#b45309;font-weight:600;}
		.sp-pg .sp-pg-muted{color:#787c82;}
		.sp-pg .sp-pg-tools{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:10px;}
		.sp-pg .sp-pg-juges{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:6px 16px;}
		.sp-pg .sp-pg-juge{display:flex;align-items:center;gap:8px;padding:6px 8px;border:1px solid #f0f0f1;border-radius:6px;}
		.sp-pg .sp-pg-juge .pres{margin-left:auto;font-size:12px;}
		.sp-pg .sp-pg-liens{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:12px;}
		.sp-pg .sp-pg-lien{border:1px solid #dcdcde;border-radius:8px;padding:10px;text-align:center;}
		.sp-pg .sp-pg-lien .qr{display:flex;justify-content:center;margin:8px 0;}
		.sp-pg .sp-pg-lien input{width:100%;font-size:11px;}
		.sp-pg .sp-pg-actions{display:flex;gap:8px;flex-wrap:wrap;align-items:center;}
		@media (max-width:782px){.sp-pg .sp-pg-table .hide-sm{display:none;}}
		</style>
		<?php
	}

	// ─── Liste des passages + création ───────────────────────────────────

	private function page_liste(): void {
		global $wpdb;
		$tp    = self::t( 'passages' );
		$tc    = self::t( 'passage_candidats' );
		$tj    = self::t( 'passage_juges' );
		$rows  = $wpdb->get_results( "SELECT p.*, (SELECT COUNT(*) FROM $tc c WHERE c.passage_id = p.id) AS nb_cand,
			(SELECT COUNT(*) FROM $tj j WHERE j.passage_id = p.id) AS nb_juges FROM $tp p ORDER BY p.date DESC, p.id DESC LIMIT 100" );
		?>
		<div class="sp-pg-box">
			<h2>Nouveau passage</h2>
			<p class="description">Un passage crée lui-même son événement « examen » dans le calendrier.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sp-pg-actions">
				<?php wp_nonce_field( 'sp_passage_creer' ); ?>
				<input type="hidden" name="action" value="sp_passage_creer">
				<label>Date <input type="date" name="date" required value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>"></label>
				<label>Intitulé <input type="text" name="titre" value="Passage de grade" class="regular-text"></label>
				<button class="button button-primary">Créer le passage</button>
			</form>
		</div>
		<div class="sp-pg-box">
			<h2>Passages</h2>
			<?php if ( ! $rows ) : ?>
				<p class="sp-pg-muted">Aucun passage pour l'instant.</p>
			<?php else : ?>
				<table class="sp-pg-table">
					<thead><tr><th>Date</th><th>Intitulé</th><th>Statut</th><th>Candidats</th><th class="hide-sm">Juges</th><th></th></tr></thead>
					<tbody>
					<?php foreach ( $rows as $r ) : ?>
						<tr>
							<td><a href="<?php echo esc_url( self::url( [ 'passage' => $r->id ] ) ); ?>"><strong><?php echo esc_html( self::date_fr( $r->date ) ); ?></strong></a></td>
							<td><?php echo esc_html( $r->titre ); ?></td>
							<td><span class="sp-pg-badge st-<?php echo esc_attr( $r->statut ); ?>"><?php echo esc_html( self::STATUTS[ $r->statut ] ?? $r->statut ); ?></span></td>
							<td><?php echo intval( $r->nb_cand ); ?></td>
							<td class="hide-sm"><?php echo intval( $r->nb_juges ); ?></td>
							<td class="sp-pg-ep-actions"><?php // Suppression rapide (18/12/2026, demande de l'utilisateur) : comme le lien de la fiche, seulement en préparation.
								if ( $r->statut === 'preparation' ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( 'Supprimer le passage « ' . $r->titre . ' » du ' . self::date_fr( $r->date ) . ', ses ' . intval( $r->nb_cand ) . ' candidat(s), ses juges et leurs notes ?' ) ); ?>);">
									<?php wp_nonce_field( 'sp_passage_supprimer_' . intval( $r->id ) ); ?>
									<input type="hidden" name="action" value="sp_passage_supprimer">
									<input type="hidden" name="passage_id" value="<?php echo intval( $r->id ); ?>">
									<button class="button-link button-link-delete">Supprimer</button>
								</form>
								<?php endif; ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
		if ( ! $this->db->get_parcours_claira() ) {
			echo '<div class="notice notice-warning inline"><p>⚠️ TKD Parcours est inactif ou ne contient aucun grade : les grades visés et les programmes ne peuvent pas être proposés. Seules les épreuves transverses seront notées.</p></div>';
		}
	}

	private static function date_fr( string $ymd ): string {
		$jours = [ 'dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi' ];
		$ts    = strtotime( $ymd );
		return $ts ? ucfirst( $jours[ intval( gmdate( 'w', $ts ) ) ] ) . ' ' . gmdate( 'd/m/Y', $ts ) : $ymd;
	}

	// ─── Écran d'un passage : préparer, ouvrir, liens ────────────────────

	private function page_passage( $p ): void {
		$pid      = intval( $p->id );
		$valide   = $p->statut === 'valide';
		$cands    = [];
		foreach ( $this->get_candidats( $pid ) as $c ) $cands[ intval( $c->eleve_id ) ] = $c;
		$juges    = $this->get_juges( $pid );
		$juges_k  = [];
		foreach ( $juges as $j ) $juges_k[ $j->origine . ':' . intval( $j->ref_id ) ] = $j;
		$post_url = esc_url( admin_url( 'admin-post.php' ) );
		?>
		<h1>🥋 <?php echo esc_html( $p->titre ); ?> — <?php echo esc_html( self::date_fr( $p->date ) ); ?>
			<span class="sp-pg-badge st-<?php echo esc_attr( $p->statut ); ?>"><?php echo esc_html( self::STATUTS[ $p->statut ] ?? $p->statut ); ?></span></h1>
		<p><a href="<?php echo esc_url( self::url() ); ?>">← Tous les passages</a></p>

		<?php $this->bloc_statut( $p, $juges ); ?>
		<?php $this->bloc_kibon( $p ); ?>
		<?php $this->bloc_poomtire( $p ); ?>
		<?php $this->bloc_resultats( $p ); ?>
		<?php $this->bloc_impression( $p, $juges, count( $cands ) ); ?>

		<form method="post" action="<?php echo $post_url; // phpcs:ignore -- esc_url ci-dessus ?>" id="sp-pg-prep">
			<?php wp_nonce_field( 'sp_passage_preparer_' . $pid ); ?>
			<input type="hidden" name="action" value="sp_passage_preparer">
			<input type="hidden" name="passage_id" value="<?php echo $pid; // phpcs:ignore ?>">
			<fieldset <?php disabled( $valide ); ?>>
			<?php
			$this->bloc_candidats( $p, $cands );
			$this->bloc_juges( $p, $juges_k );
			?>
			<div class="sp-pg-box">
				<h2>Règle d'admission Poom</h2>
				<p class="description">Notes sur 10, moyenne des juges par épreuve. Admis si la moyenne générale atteint le seuil et qu'aucune épreuve n'est sous le plancher. (Keup : admis s'il n'y a aucun « Non acquis » et au plus un « À revoir ».)</p>
				<label>Seuil <input type="number" name="poom_seuil" min="0" max="10" step="0.5" value="<?php echo esc_attr( self::nb( $p->poom_seuil ) ); ?>" style="width:80px"> /10</label>
				&nbsp; <label>Plancher <input type="number" name="poom_plancher" min="0" max="10" step="0.5" value="<?php echo esc_attr( self::nb( $p->poom_plancher ) ); ?>" style="width:80px"> /10</label>
			</div>
			<p class="sp-pg-actions">
				<?php if ( $p->statut === 'preparation' ) : ?>
					<?php // « Enregistrer seulement » en premier : c'est le bouton déclenché par la touche Entrée. ?>
					<button class="button button-hero">Enregistrer seulement</button>
					<button class="button button-primary button-hero" name="ouvrir" value="1">🟢 Enregistrer et ouvrir la notation</button>
				<?php else : ?>
					<button class="button button-primary button-hero">Enregistrer la préparation</button>
				<?php endif; ?>
			</p>
			</fieldset>
		</form>

		<?php if ( $p->statut === 'preparation' ) : ?>
			<form method="post" action="<?php echo $post_url; // phpcs:ignore ?>" onsubmit="return confirm('Supprimer ce passage, ses candidats, ses juges et leurs notes ?');">
				<?php wp_nonce_field( 'sp_passage_supprimer_' . $pid ); ?>
				<input type="hidden" name="action" value="sp_passage_supprimer">
				<input type="hidden" name="passage_id" value="<?php echo $pid; // phpcs:ignore ?>">
				<button class="button-link button-link-delete">Supprimer ce passage</button>
			</form>
		<?php endif;
	}

	private function form_statut( int $pid, string $vers, string $libelle, string $classe = 'button', string $confirm = '' ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline"'
			. ( $confirm ? ' onsubmit="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');"' : '' ) . '>'
			. wp_nonce_field( 'sp_passage_statut_' . $pid, '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="sp_passage_statut">'
			. '<input type="hidden" name="passage_id" value="' . $pid . '">'
			. '<input type="hidden" name="vers" value="' . esc_attr( $vers ) . '">'
			. '<button class="' . esc_attr( $classe ) . '">' . esc_html( $libelle ) . '</button></form>';
	}

	private function bloc_statut( $p, array $juges ): void {
		$pid = intval( $p->id );
		echo '<div class="sp-pg-box">';
		if ( $p->statut === 'preparation' ) {
			echo '<h2>Ouvrir la notation</h2><p class="description">Choisissez les candidats et les juges ci-dessous, puis cliquez sur « Enregistrer et ouvrir la notation » en bas de page (ou sur ce bouton si tout est déjà enregistré) : chaque juge reçoit un lien et un QR code. La grille de chaque candidat est figée à l\'ouverture (programme du grade visé + épreuves transverses).</p>';
			echo '<div class="sp-pg-actions">' . $this->form_statut( $pid, 'ouvert', '🟢 Ouvrir la notation', 'button button-primary' ) . '</div>'; // phpcs:ignore
		} elseif ( $p->statut === 'ouvert' ) {
			echo '<h2>Notation ouverte</h2><p class="description">Chaque juge note avec son lien personnel (pas de compte nécessaire, fonctionne hors connexion). Le président voit en plus l\'onglet Résultats pour trancher et valider.</p>';
			echo '<div class="sp-pg-actions"><a class="button button-primary" target="_blank" href="' . esc_url( self::url_validation( $pid ) ) . '">📋 Écran des résultats et de la validation</a>'
				. $this->form_statut( $pid, 'preparation', 'Repasser en préparation' ) . '</div>'; // phpcs:ignore
			$this->bloc_liens( $juges );
			$this->form_juge_ajout( $p, $juges );
		} else {
			echo '<h2>Passage validé</h2><p class="description">Validé le ' . esc_html( mysql2date( 'd/m/Y à H:i', $p->valide_at ) ) . ( $p->valide_par ? ' par ' . esc_html( $p->valide_par ) : '' ) . '. Les grades des admis sont écrits sur leur fiche.</p>';
			echo '<div class="sp-pg-actions"><a class="button" target="_blank" href="' . esc_url( self::url_validation( $pid ) ) . '">📋 Voir les résultats</a>'
				. $this->form_statut( $pid, 'ouvert', 'Rouvrir le passage', 'button', 'Rouvrir ce passage ? Les grades déjà écrits sur les fiches ne seront pas annulés.' ) . '</div>'; // phpcs:ignore
		}
		echo '</div>';
	}

	/**
	 * Tableau des résultats dans la page du passage (notation ouverte ou passage validé) : même
	 * calcul que l'écran du président (resultats()), en lecture seule. La validation reste sur
	 * l'écran du président.
	 */
	private function bloc_resultats( $p ): void {
		if ( $p->statut === 'preparation' ) return;
		$liste = $this->resultats( $p );
		if ( ! $liste ) return;
		usort( $liste, static function ( $a, $b ) {
			return strcasecmp( $a['nom'] . ' ' . $a['prenom'], $b['nom'] . ' ' . $b['prenom'] );
		} );
		$valide = $p->statut === 'valide';
		$juges  = $this->get_juges( intval( $p->id ) );
		$nb     = [ 'admis' => 0, 'ajourne' => 0, 'autre' => 0 ];
		foreach ( $liste as $c ) {
			$k = $valide ? $c['decision'] : $c['resultat']['proposition'];
			$nb[ isset( $nb[ $k ] ) ? $k : 'autre' ]++;
		}
		echo '<div class="sp-pg-box" id="sp-pg-resultats"><h2>📊 Résultats</h2><p class="description">'
			. ( $valide
				? sprintf( '%d admis, %d ajourné(s)%s. Décisions validées par le jury.', $nb['admis'], $nb['ajourne'], $nb['autre'] ? ', ' . $nb['autre'] . ' sans décision' : '' )
				: sprintf( 'Calcul en cours, d\'après les notes déjà saisies : %d admis, %d ajourné(s), %d incomplet(s). Décisions enregistrées par le président : %d sur %d (écrites sur les fiches à la clôture).', $nb['admis'], $nb['ajourne'], $nb['autre'], count( array_filter( $liste, static fn( $c ) => $c['decision'] !== '' ) ), count( $liste ) ) )
			. '</p>';
		// Tri et actualisation (24/12/2026) : faits dans la page (script après le bloc), sans recharger.
		echo '<p class="sp-pg-res-outils"><label>Trier par <select class="sp-pg-tri"><option value="nom">Nom</option><option value="cat">Catégorie</option><option value="dec">Décision</option></select></label>'
			. ( $valide ? '' : ' <span class="sp-pg-maj sp-pg-muted">Actualisation automatique toutes les 20 s.</span>' ) . '</p>';
		echo '<table class="sp-pg-table"><thead><tr><th>Candidat</th><th class="hide-sm">Catégorie</th><th>Grade visé</th><th>Calcul</th>'
			. '<th>Décision' . ( $valide ? '' : ' (enregistrée, écrite à la clôture)' ) . '</th><th class="hide-sm">Points à retravailler</th></tr></thead><tbody>';
		foreach ( $liste as $c ) {
			$r    = $c['resultat'];
			$poom = $c['mode'] === 'poom';
			$prop = $r['proposition'];
			$calc = $prop === 'admis' ? 'Admis' : ( $prop === 'ajourne' ? 'Ajourné' : 'Incomplet' );
			if ( $poom && isset( $r['moyenne'] ) ) $calc .= ' · ' . self::nb( $r['moyenne'] ) . '/10';
			$a_revoir = [];
			$manque   = [];
			foreach ( $r['criteres'] as $l ) {
				if ( $l['statut'] === 'manquant' ) { $manque[] = $l['libelle']; continue; }
				if ( $l['statut'] === 'egalite' ) { $manque[] = $l['libelle'] . ' (égalité à trancher)'; continue; }
				if ( $poom ) {
					if ( isset( $l['moyenne'] ) && $l['moyenne'] < floatval( $p->poom_plancher ) ) $a_revoir[] = $l['libelle'] . ' (' . self::nb( $l['moyenne'] ) . ')';
				} elseif ( isset( $l['niveau'] ) && $l['niveau'] !== self::ACQUIS ) {
					$a_revoir[] = $l['libelle'] . ( $l['niveau'] === self::NON ? ' (non acquis)' : '' );
				}
			}
			$sans_note = $prop === 'incomplet' && $manque ? 'Sans note : ' . implode( ', ', $manque ) : '';
			$cls = $prop === 'admis' ? 'st-valide' : ( $prop === 'ajourne' ? 'st-ajourne' : 'st-preparation' );
			$ordre_dec = [ 'admis' => 0, 'ajourne' => 1 ];
			echo '<tr class="sp-pg-res-ligne" data-cid="' . intval( $c['id'] ) . '" data-nom="' . esc_attr( strtolower( remove_accents( $c['nom'] . ' ' . $c['prenom'] ) ) ) . '"'
				. ' data-cat="' . intval( [ 'Baby' => 0, 'Enfant' => 1, 'Ado/adulte' => 2 ][ $c['categorie'] ] ?? 9 ) . '" data-dec="' . intval( $ordre_dec[ $c['decision'] ] ?? 2 ) . '">'
				. '<td><strong>' . esc_html( $c['nom'] ) . '</strong> ' . esc_html( $c['prenom'] ) . '</td>'
				. '<td class="hide-sm">' . esc_html( (string) $c['categorie'] ) . '</td>'
				. '<td>' . esc_html( (string) $c['grade_vise'] ) . '</td>'
				. '<td><span class="sp-pg-badge ' . $cls . '">' . esc_html( $calc ) . '</span>'
				. ( $sans_note ? '<br><small class="sp-pg-alerte">' . esc_html( $sans_note ) . '</small>' : '' ) . '</td>';
			{
				$dec = $c['decision'] === 'admis'
					? '<span class="sp-pg-badge st-valide">Admis — ' . esc_html( (string) $c['grade_obtenu'] ) . '</span>'
					: ( $c['decision'] === 'ajourne' ? '<span class="sp-pg-badge st-ajourne">Ajourné</span>' : '<span class="sp-pg-muted">—</span>' );
				echo '<td>' . $dec . '</td>'; // phpcs:ignore -- échappé ci-dessus
			}
			echo '<td class="hide-sm">' . ( $a_revoir ? esc_html( implode( ', ', $a_revoir ) ) : '<span class="sp-pg-muted">—</span>' ) . '</td></tr>';
			echo '<tr class="sp-pg-rem-ligne" id="pg-c' . intval( $c['id'] ) . '"><td colspan="6">' . $this->form_remarques( $p, $c, $juges ) . '</td></tr>'; // phpcs:ignore -- échappé dans form_remarques()
		}
		echo '</tbody></table></div>';
		$this->script_resultats( ! $valide );
	}

	/**
	 * Tri du tableau des résultats (nom, catégorie puis nom, décision puis nom ; choix gardé dans
	 * le navigateur) et, notation ouverte, actualisation toutes les 20 s depuis la page elle-même
	 * (24/12/2026) : décisions et remarques faites sur l'écran du président apparaissent sans
	 * recharger. Pas d'actualisation pendant qu'une remarque est en cours de saisie ici.
	 */
	private function script_resultats( bool $auto ): void {
		?>
		<script>
		(function () {
			var CLE = 'spPgTriResultats', AUTO = <?php echo $auto ? 'true' : 'false'; ?>;
			function boite() { return document.getElementById('sp-pg-resultats'); }
			function trier() {
				var b = boite(); if (!b) return;
				var sel = b.querySelector('.sp-pg-tri'), mode = localStorage.getItem(CLE) || 'nom';
				if (sel) sel.value = mode;
				var tb = b.querySelector('tbody'), lignes = [].slice.call(tb.querySelectorAll('tr.sp-pg-res-ligne'));
				lignes.sort(function (x, y) {
					var d = 0;
					if (mode === 'cat') d = x.dataset.cat - y.dataset.cat;
					if (mode === 'dec') d = x.dataset.dec - y.dataset.dec;
					return d || x.dataset.nom.localeCompare(y.dataset.nom);
				});
				lignes.forEach(function (tr) { var rem = tr.nextElementSibling; tb.appendChild(tr); if (rem && rem.classList.contains('sp-pg-rem-ligne')) tb.appendChild(rem); });
			}
			document.addEventListener('change', function (e) {
				if (e.target.classList && e.target.classList.contains('sp-pg-tri')) { localStorage.setItem(CLE, e.target.value); trier(); }
			});
			function enCours(b) {
				if (b.contains(document.activeElement) && /TEXTAREA|SELECT|INPUT/.test(document.activeElement.tagName) && !document.activeElement.classList.contains('sp-pg-tri')) return true;
				return [].some.call(b.querySelectorAll('textarea, .sp-pg-rem select'), function (el) {
					return el.tagName === 'TEXTAREA' ? el.value !== el.defaultValue : el.selectedIndex > 0;
				});
			}
			function actualiser() {
				var b = boite(); if (!b || document.hidden || enCours(b)) return;
				fetch(location.href, { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.ok ? r.text() : null; }).then(function (h) {
					var b2 = boite(); if (!h || !b2 || enCours(b2)) return;
					var neuf = new DOMParser().parseFromString(h, 'text/html').getElementById('sp-pg-resultats');
					if (!neuf) return;
					var ouverts = [].map.call(b2.querySelectorAll('tr.sp-pg-rem-ligne details[open]'), function (d) { return d.closest('tr').id; });
					b2.replaceWith(neuf);
					ouverts.forEach(function (id) { var d = document.querySelector('#' + id + ' details'); if (d) d.open = true; });
					trier();
					var m = neuf.querySelector('.sp-pg-maj');
					if (m) m.textContent = 'Actualisé à ' + new Date().toLocaleTimeString('fr-FR') + ' (automatique toutes les 20 s).';
				}).catch(function () {});
			}
			trier();
			if (AUTO) setInterval(actualiser, 20000);
		})();
		</script>
		<?php
	}

	/**
	 * Remarques des juges d'un candidat, modifiables depuis l'admin (21/12/2026) : une zone par
	 * juge qui a écrit, plus une remarque à ajouter au nom d'un autre juge (notes prises sur
	 * papier). Vider une zone supprime la remarque. Le juge peut encore la changer avec son lien
	 * tant que la notation est ouverte : la dernière version enregistrée l'emporte.
	 */
	private function form_remarques( $p, array $c, array $juges ): string {
		$pid  = intval( $p->id );
		$rems = $c['resultat']['remarques'];
		$deja = array_column( $rems, 'juge_id' );
		$h  = '<details class="sp-pg-rem"><summary>💬 ' . ( $rems ? count( $rems ) . ' remarque(s)' : 'Aucune remarque' ) . ' — voir / modifier</summary>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. wp_nonce_field( 'sp_passage_remarques_' . $pid, '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="sp_passage_remarques">'
			. '<input type="hidden" name="passage_id" value="' . $pid . '">'
			. '<input type="hidden" name="candidat_id" value="' . intval( $c['id'] ) . '">';
		foreach ( $rems as $m ) {
			$h .= '<label><strong>' . esc_html( $m['juge'] ) . '</strong>'
				. '<textarea name="rem[' . intval( $m['juge_id'] ) . ']" rows="2">' . esc_textarea( $m['texte'] ) . '</textarea></label>';
		}
		$autres = array_filter( $juges, static fn( $j ) => ! in_array( intval( $j->id ), $deja, true ) );
		if ( $autres ) {
			$h .= '<label>Ajouter une remarque au nom de <select name="nouveau_juge"><option value="">— juge —</option>';
			foreach ( $autres as $j ) $h .= '<option value="' . intval( $j->id ) . '">' . esc_html( $j->nom ) . '</option>';
			$h .= '</select><textarea name="nouvelle" rows="2" placeholder="Points forts, points à travailler…"></textarea></label>';
		}
		return $h . '<p class="description">Vider une zone supprime la remarque. Elle est visible par le candidat dans l\'appli (sans le nom du juge).</p>'
			. '<button class="button">Enregistrer les remarques</button></form></details>';
	}

	public function handle_remarques(): void {
		$pid = intval( $_POST['passage_id'] ?? 0 );
		$this->exiger( 'sp_passage_remarques_' . $pid );
		$p = $this->get_passage( $pid );
		if ( ! $p || $p->statut === 'preparation' ) self::retour( [ 'passage' => $pid ] );
		global $wpdb;
		$cid = intval( $_POST['candidat_id'] ?? 0 );
		$ok  = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::t( 'passage_candidats' ) . ' WHERE id = %d AND passage_id = %d', $cid, $pid ) );
		if ( ! $ok ) self::retour( [ 'passage' => $pid ] );
		$juges = array_map( 'intval', array_column( $this->get_juges( $pid ), 'id' ) );
		$a_ecrire = [];
		foreach ( (array) ( $_POST['rem'] ?? [] ) as $jid => $txt ) $a_ecrire[ intval( $jid ) ] = $txt;
		$nj = intval( $_POST['nouveau_juge'] ?? 0 );
		if ( $nj && trim( (string) ( $_POST['nouvelle'] ?? '' ) ) !== '' && ! isset( $a_ecrire[ $nj ] ) ) $a_ecrire[ $nj ] = $_POST['nouvelle'];
		$te = self::t( 'passage_evaluations' );
		foreach ( $a_ecrire as $jid => $txt ) {
			if ( ! in_array( $jid, $juges, true ) ) continue;
			$txt = sanitize_textarea_field( wp_unslash( (string) $txt ) );
			$cle = [ 'candidat_id' => $cid, 'juge_id' => $jid, 'critere' => '_remarque' ];
			if ( $txt === '' ) { $wpdb->delete( $te, $cle ); continue; }
			$wpdb->query( $wpdb->prepare(
				"INSERT INTO $te (candidat_id, juge_id, critere, niveau, valeur, remarque, updated_at) VALUES (%d, %d, '_remarque', NULL, NULL, %s, %s)
				 ON DUPLICATE KEY UPDATE remarque = VALUES(remarque), updated_at = VALUES(updated_at)",
				$cid, $jid, $txt, current_time( 'mysql' )
			) );
		}
		wp_safe_redirect( self::url( [ 'passage' => $pid, 'msg' => 'rem_ok' ] ) . '#pg-c' . $cid );
		exit;
	}

	/**
	 * Retirer un seul juge pendant la notation (juge inscrit en double, absent…) sans passer par
	 * « Enregistrer la préparation », qui recalcule aussi tous les candidats. Ses notes et
	 * remarques partent avec lui (le nombre est rappelé dans la confirmation). Le président ne
	 * se retire pas ici.
	 */
	private function form_juge_suppr( $j, int $n ): string {
		$msg = $n
			? sprintf( 'Retirer %s du passage ? Ses %d note(s) et remarque(s) seront supprimées et son lien ne fonctionnera plus.', $j->nom, $n )
			: sprintf( 'Retirer %s du passage ? Son lien ne fonctionnera plus.', $j->nom );
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:6px" onsubmit="return confirm(' . esc_attr( wp_json_encode( $msg ) ) . ');">'
			. wp_nonce_field( 'sp_passage_juge_suppr_' . intval( $j->id ), '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="sp_passage_juge_suppr">'
			. '<input type="hidden" name="juge_id" value="' . intval( $j->id ) . '">'
			. '<button class="button-link button-link-delete">Retirer ce juge</button></form>';
	}

	/**
	 * Ajouter un juge pendant la notation (22/12/2026, demande de l'utilisateur : se mettre juge
	 * du passage du 19/12 pour écrire des remarques). « Enregistrer la préparation » sert aussi à
	 * ajouter un juge, mais il réenregistre tout le formulaire : un juge déjà inscrit qui n'y est
	 * plus listé (entraîneur désactivé, adhérent qui n'est plus Poom / ceinture noire) serait
	 * retiré avec ses notes. Ici, on ajoute ce seul juge, rien d'autre n'est touché.
	 */
	private function form_juge_ajout( $p, array $juges ): void {
		$deja = [];
		foreach ( $juges as $j ) $deja[ $j->origine . ':' . intval( $j->ref_id ) ] = true;
		$choix = [];
		foreach ( $this->db->get_trainers_entraineurs( true ) as $t ) {
			$k = 'entraineur:' . intval( $t->id );
			if ( ! isset( $deja[ $k ] ) ) $choix[ $k ] = 'Entraîneur — ' . (string) ( $t->nom_public ?: $t->nom );
		}
		foreach ( $this->get_eleves_tkd() as $el ) {
			if ( ! preg_match( '/\b(poom|dan|noire)\b/iu', (string) $el->grade ) ) continue;
			$k = 'adherent:' . intval( $el->id );
			if ( ! isset( $deja[ $k ] ) ) $choix[ $k ] = 'Adhérent — ' . trim( $el->prenom . ' ' . $el->nom ) . ' (' . $el->grade . ')';
		}
		if ( ! $choix ) return;
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:14px">'
			. wp_nonce_field( 'sp_passage_juge_ajout_' . intval( $p->id ), '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="sp_passage_juge_ajout">'
			. '<input type="hidden" name="passage_id" value="' . intval( $p->id ) . '">'
			. '<label><strong>➕ Ajouter un juge</strong> <select name="juge" required><option value="">— choisir —</option>';
		foreach ( $choix as $k => $lib ) echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $lib ) . '</option>';
		echo '</select></label> <button class="button">Ajouter ce juge</button>'
			. '<p class="description">N\'ajoute que ce juge (lien et QR code) ; les candidats, les autres juges et leurs notes ne sont pas touchés.</p></form>';
	}

	public function handle_juge_ajout(): void {
		$pid = intval( $_POST['passage_id'] ?? 0 );
		$this->exiger( 'sp_passage_juge_ajout_' . $pid );
		$p = $this->get_passage( $pid );
		if ( ! $p || $p->statut !== 'ouvert' ) self::retour( [ 'passage' => $pid ] );
		$k = sanitize_text_field( wp_unslash( $_POST['juge'] ?? '' ) );
		if ( ! preg_match( '/^(entraineur|adherent):(\d+)$/', $k, $m ) ) self::retour( [ 'passage' => $pid ] );
		$nom = $this->nom_juge( $m[1], intval( $m[2] ) );
		if ( $nom === '' ) self::retour( [ 'passage' => $pid ] );
		global $wpdb;
		$tj   = self::t( 'passage_juges' );
		$deja = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $tj WHERE passage_id = %d AND origine = %s AND ref_id = %d", $pid, $m[1], intval( $m[2] ) ) );
		if ( ! $deja ) {
			$wpdb->insert( $tj, [
				'passage_id' => $pid, 'origine' => $m[1], 'ref_id' => intval( $m[2] ), 'nom' => $nom,
				'president' => 0, 'token' => wp_generate_password( 32, false, false ),
			] );
		}
		self::retour( [ 'passage' => $pid, 'msg' => 'juge_ajout' ] );
	}

	public function handle_juge_suppr(): void {
		$jid = intval( $_POST['juge_id'] ?? 0 );
		$this->exiger( 'sp_passage_juge_suppr_' . $jid );
		global $wpdb;
		$tj = self::t( 'passage_juges' );
		$j  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $tj WHERE id = %d", $jid ) );
		if ( ! $j ) self::retour( [] );
		$pid = intval( $j->passage_id );
		$p   = $this->get_passage( $pid );
		if ( ! $p || $p->statut === 'valide' ) self::retour( [ 'passage' => $pid, 'msg' => 'valide' ] );
		if ( (int) $j->president === 1 ) self::retour( [ 'passage' => $pid ] );
		$wpdb->delete( self::t( 'passage_evaluations' ), [ 'juge_id' => $jid ] );
		$wpdb->delete( $tj, [ 'id' => $jid ] );
		self::retour( [ 'passage' => $pid, 'msg' => 'juge_suppr' ] );
	}

	/**
	 * Regrouper Bras + Jambes dans Kibon (demande de l'utilisateur du 21/12/2026, passage du 19/12) :
	 * une grille figée avant la règle « Kibon remplace Bras et Jambes » (ordonner()) porte les trois
	 * lignes, et les juges ont noté tantôt l'une, tantôt les autres. Pour chaque candidat concerné :
	 * chaque juge qui a noté Bras et/ou Jambes sans noter Kibon reçoit sur Kibon le PLUS HAUT de ses
	 * deux niveaux (choix de l'utilisateur) ; un Kibon déjà noté par le juge est gardé tel quel ;
	 * puis Bras et Jambes sortent de la grille. Les notes Bras / Jambes restent en base (non
	 * affichées) : rien n'est effacé. Passage en notation ouverte seulement.
	 *
	 * @return array{0: array, 1: object|null} [ candidats concernés (objets), épreuve Kibon ]
	 */
	private function kibon_a_regrouper( $p ): array {
		$kibon = null;
		foreach ( $this->get_epreuves() as $ep ) if ( preg_match( '/kibon/iu', (string) $ep->nom ) ) { $kibon = $ep; break; }
		if ( ! $kibon ) return [ [], null ];
		$cle = 'e:' . intval( $kibon->id );
		$out = [];
		foreach ( $this->get_candidats( intval( $p->id ) ) as $c ) {
			$cles = array_column( (array) $c->criteres, 'cle' );
			if ( in_array( $cle, $cles, true ) && array_intersect( [ 'p:tech_bras', 'p:tech_jambes' ], $cles ) ) $out[] = $c;
		}
		return [ $out, $kibon ];
	}

	private function bloc_kibon( $p ): void {
		if ( $p->statut !== 'ouvert' ) return;
		[ $cands, $kibon ] = $this->kibon_a_regrouper( $p );
		if ( ! $cands ) return;
		$pid = intval( $p->id );
		$msg = sprintf( 'Regrouper Bras et Jambes dans « %s » pour %d candidat(s) ? Chaque juge qui a noté Bras ou Jambes sans noter Kibon reçoit sur Kibon le plus haut de ses deux niveaux ; un Kibon déjà noté est gardé. Bras et Jambes disparaissent de la grille.', $kibon->nom, count( $cands ) );
		echo '<div class="sp-pg-box"><h2>🧩 Bras + Jambes → Kibon</h2><p class="description">'
			. sprintf( '%d candidat(s) ont dans leur grille à la fois Bras, Jambes et « %s » (grille figée avant le regroupement). Les juges ont noté tantôt l\'un, tantôt les autres.', count( $cands ), esc_html( $kibon->nom ) )
			. '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(' . esc_attr( wp_json_encode( $msg ) ) . ');">'
			. wp_nonce_field( 'sp_passage_kibon_' . $pid, '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="sp_passage_kibon"><input type="hidden" name="passage_id" value="' . $pid . '">'
			. '<button class="button button-primary">Regrouper Bras + Jambes dans Kibon</button></form></div>'; // phpcs:ignore -- échappé ci-dessus
	}

	public function handle_kibon(): void {
		$pid = intval( $_POST['passage_id'] ?? 0 );
		$this->exiger( 'sp_passage_kibon_' . $pid );
		$p = $this->get_passage( $pid );
		if ( ! $p || $p->statut !== 'ouvert' ) self::retour( [ 'passage' => $pid ] );
		[ $cands, $kibon ] = $this->kibon_a_regrouper( $p );
		if ( ! $cands ) self::retour( [ 'passage' => $pid ] );
		global $wpdb;
		$te  = self::t( 'passage_evaluations' );
		$tc  = self::t( 'passage_candidats' );
		$cle = 'e:' . intval( $kibon->id );
		$nb_c = 0; $nb_n = 0;
		foreach ( $cands as $c ) {
			$crits = [];
			foreach ( (array) $c->criteres as $cr ) $crits[ $cr['cle'] ] = $cr;
			$par_juge = [];
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $te WHERE candidat_id = %d", intval( $c->id ) ) ) as $ev ) {
				$par_juge[ intval( $ev->juge_id ) ][ $ev->critere ] = $ev;
			}
			foreach ( $par_juge as $jid => $evs ) {
				if ( isset( $evs[ $cle ] ) ) continue; // Kibon déjà noté par ce juge : gardé
				$niv = null;
				foreach ( [ 'p:tech_bras', 'p:tech_jambes' ] as $k ) {
					if ( ! isset( $evs[ $k ], $crits[ $k ] ) ) continue;
					$v = self::niveau_eval( $crits[ $k ], $evs[ $k ] );
					if ( $v !== null && ( $niv === null || $v > $niv ) ) $niv = $v; // le plus haut (choix de l'utilisateur)
				}
				if ( $niv === null ) continue;
				// Kibon en « Acquis / À revoir / Non acquis » : le niveau s'écrit tel quel ; sinon, note équivalente sur 10.
				$niveau = $kibon->type === 'niveaux' ? intval( $niv ) : null;
				$valeur = $kibon->type === 'niveaux' ? null : [ self::NON => 2, self::REVOIR => 5, self::ACQUIS => 8 ][ $niv ];
				$wpdb->query( $wpdb->prepare(
					"INSERT INTO $te (candidat_id, juge_id, critere, niveau, valeur, remarque, updated_at) VALUES (%d, %d, %s, "
					. ( $niveau === null ? 'NULL' : intval( $niveau ) ) . ', ' . ( $valeur === null ? 'NULL' : number_format( $valeur, 2, '.', '' ) ) . ", '', %s)",
					intval( $c->id ), $jid, $cle, current_time( 'mysql' )
				) );
				$nb_n++;
			}
			$garde = [];
			foreach ( (array) $c->criteres as $cr ) {
				if ( in_array( $cr['cle'], [ 'p:tech_bras', 'p:tech_jambes' ], true ) ) continue;
				if ( $cr['cle'] === $cle ) $cr['libelle'] = $kibon->nom; // nom actuel de l'épreuve
				$garde[] = $cr;
			}
			$arb = is_array( $c->arbitrages ) ? $c->arbitrages : [];
			unset( $arb['p:tech_bras'], $arb['p:tech_jambes'] );
			$wpdb->update( $tc, [ 'criteres' => wp_json_encode( $garde ), 'arbitrages' => $arb ? wp_json_encode( $arb ) : null ], [ 'id' => intval( $c->id ) ] );
			$nb_c++;
		}
		wp_safe_redirect( self::url( [ 'passage' => $pid, 'msg' => 'kibon_ok', 'detail' => sprintf( '%d candidat(s), %d note(s) reportées sur Kibon', $nb_c, $nb_n ) ] ) );
		exit;
	}

	/**
	 * Retirer « Poomsae tiré » des candidats qu'elle ne vise plus (demande de l'utilisateur du
	 * 21/12/2026 : Enfants = poomsae imposé seul ; passage du 19/12 à grille figée). Pour chaque
	 * juge : le MEILLEUR de ses deux niveaux (Poomsae du grade, Poomsae tiré) devient sa note de
	 * Poomsae (choix de l'utilisateur) ; puis « Poomsae tiré » sort de la grille. Candidats Keup
	 * seulement (un candidat Poom est noté sur 10 : laissé tel quel). Les notes « Poomsae tiré »
	 * restent en base, non affichées. Notation ouverte seulement.
	 *
	 * @return array{0: array, 1: object|null} [ candidats concernés, épreuve Poomsae tiré ]
	 */
	private function poomtire_a_retirer( $p ): array {
		$ep = null;
		foreach ( $this->get_epreuves() as $e ) if ( preg_match( '/poomsae/iu', (string) $e->nom ) && $e->portee === 'categorie' ) { $ep = $e; break; }
		if ( ! $ep ) return [ [], null ];
		$cle  = 'e:' . intval( $ep->id );
		$cats = self::cats_portee( $ep );
		$out  = [];
		foreach ( $this->get_candidats( intval( $p->id ) ) as $c ) {
			if ( $c->mode !== 'keup' || in_array( (string) $c->categorie, $cats, true ) ) continue;
			$cles = array_column( (array) $c->criteres, 'cle' );
			if ( in_array( $cle, $cles, true ) && in_array( 'p:poomsae', $cles, true ) ) $out[] = $c;
		}
		return [ $out, $ep ];
	}

	private function bloc_poomtire( $p ): void {
		if ( $p->statut !== 'ouvert' ) return;
		[ $cands, $ep ] = $this->poomtire_a_retirer( $p );
		if ( ! $cands ) return;
		$pid  = intval( $p->id );
		$cats = implode( ', ', array_unique( array_map( static fn( $c ) => (string) $c->categorie, $cands ) ) );
		$msg  = sprintf( 'Retirer « %s » de %d candidat(s) (%s) ? Pour chaque juge, le meilleur de ses deux niveaux (Poomsae, %s) devient sa note de Poomsae.', $ep->nom, count( $cands ), $cats, $ep->nom );
		echo '<div class="sp-pg-box"><h2>🧩 ' . esc_html( $ep->nom ) . ' → Poomsae</h2><p class="description">'
			. sprintf( '%d candidat(s) (%s) ont encore « %s » dans leur grille alors que l\'épreuve ne les vise plus (grille figée à l\'ouverture).', count( $cands ), esc_html( $cats ), esc_html( $ep->nom ) )
			. '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(' . esc_attr( wp_json_encode( $msg ) ) . ');">'
			. wp_nonce_field( 'sp_passage_poomtire_' . $pid, '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="sp_passage_poomtire"><input type="hidden" name="passage_id" value="' . $pid . '">'
			. '<button class="button button-primary">Retirer ' . esc_html( $ep->nom ) . ' (meilleur des deux sur Poomsae)</button></form></div>'; // phpcs:ignore -- échappé ci-dessus
	}

	public function handle_poomtire(): void {
		$pid = intval( $_POST['passage_id'] ?? 0 );
		$this->exiger( 'sp_passage_poomtire_' . $pid );
		$p = $this->get_passage( $pid );
		if ( ! $p || $p->statut !== 'ouvert' ) self::retour( [ 'passage' => $pid ] );
		[ $cands, $ep ] = $this->poomtire_a_retirer( $p );
		if ( ! $cands ) self::retour( [ 'passage' => $pid ] );
		global $wpdb;
		$te  = self::t( 'passage_evaluations' );
		$tc  = self::t( 'passage_candidats' );
		$cle = 'e:' . intval( $ep->id );
		$nb_c = 0; $nb_n = 0;
		foreach ( $cands as $c ) {
			$crits = [];
			foreach ( (array) $c->criteres as $cr ) $crits[ $cr['cle'] ] = $cr;
			$par_juge = [];
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $te WHERE candidat_id = %d", intval( $c->id ) ) ) as $ev ) {
				$par_juge[ intval( $ev->juge_id ) ][ $ev->critere ] = $ev;
			}
			foreach ( $par_juge as $jid => $evs ) {
				if ( ! isset( $evs[ $cle ] ) ) continue; // pas de Poomsae tiré : sa note de Poomsae ne bouge pas
				$tire = self::niveau_eval( $crits[ $cle ], $evs[ $cle ] );
				$poom = isset( $evs['p:poomsae'] ) ? self::niveau_eval( $crits['p:poomsae'], $evs['p:poomsae'] ) : null;
				if ( $tire === null || ( $poom !== null && $poom >= $tire ) ) continue; // Poomsae déjà le meilleur
				$wpdb->query( $wpdb->prepare(
					"INSERT INTO $te (candidat_id, juge_id, critere, niveau, valeur, remarque, updated_at) VALUES (%d, %d, 'p:poomsae', " . intval( $tire ) . ", NULL, '', %s)
					 ON DUPLICATE KEY UPDATE niveau = VALUES(niveau), valeur = NULL, updated_at = VALUES(updated_at)",
					intval( $c->id ), $jid, current_time( 'mysql' )
				) );
				$nb_n++;
			}
			$garde = array_values( array_filter( (array) $c->criteres, static fn( $cr ) => $cr['cle'] !== $cle ) );
			$arb   = is_array( $c->arbitrages ) ? $c->arbitrages : [];
			unset( $arb[ $cle ] );
			$wpdb->update( $tc, [ 'criteres' => wp_json_encode( $garde ), 'arbitrages' => $arb ? wp_json_encode( $arb ) : null ], [ 'id' => intval( $c->id ) ] );
			$nb_c++;
		}
		wp_safe_redirect( self::url( [ 'passage' => $pid, 'msg' => 'poomtire_ok', 'detail' => sprintf( '%d candidat(s), %d note(s) de Poomsae relevées', $nb_c, $nb_n ) ] ) );
		exit;
	}

	private function bloc_liens( array $juges ): void {
		if ( ! $juges ) return;
		global $wpdb;
		$ids = implode( ',', array_map( 'intval', array_column( $juges, 'id' ) ) );
		$nb_notes = [];
		foreach ( $wpdb->get_results( 'SELECT juge_id, COUNT(*) n FROM ' . self::t( 'passage_evaluations' ) . " WHERE juge_id IN ($ids) GROUP BY juge_id" ) as $r ) $nb_notes[ intval( $r->juge_id ) ] = intval( $r->n );
		echo '<h3>Liens des juges</h3><div class="sp-pg-liens">';
		foreach ( $juges as $j ) {
			$url = self::url_juge( $j->token );
			$n   = $nb_notes[ intval( $j->id ) ] ?? 0;
			echo '<div class="sp-pg-lien"><strong>' . esc_html( $j->nom ) . '</strong>' . ( $j->president ? ' <span class="sp-pg-badge st-ouvert">Président</span>' : '' )
				. '<div class="sp-pg-muted" style="font-size:12px">' . ( $n ? $n . ' note(s) ou remarque(s)' : 'Aucune note' ) . '</div>'
				. '<div class="qr" data-qr="' . esc_attr( $url ) . '"></div>'
				. '<input type="text" readonly value="' . esc_attr( $url ) . '" onclick="this.select()">'
				. ( $j->president ? '' : $this->form_juge_suppr( $j, $n ) ) . '</div>'; // phpcs:ignore -- échappé dans form_juge_suppr()
		}
		echo '</div>';
		?>
		<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
		<script>
		(function init(){
			if (typeof QRCode === 'undefined') { setTimeout(init, 100); return; }
			document.querySelectorAll('.sp-pg-lien .qr').forEach(function(el){
				new QRCode(el, { text: el.getAttribute('data-qr'), width: 140, height: 140, correctLevel: QRCode.CorrectLevel.M });
			});
		})();
		</script>
		<?php
	}

	/**
	 * Feuilles de notation A5. Vierges : secours papier si la notation au téléphone est
	 * impossible, une feuille par candidat et par juge (même grille que l'écran du juge).
	 * Remplies : archive du club, une feuille par candidat, une fois le passage validé.
	 */
	private function bloc_impression( $p, array $juges, int $nb_cands ): void {
		if ( ! $nb_cands ) return;
		$pid    = intval( $p->id );
		$action = esc_url( admin_url( 'admin-post.php' ) );
		$caches = '<input type="hidden" name="action" value="sp_passage_imprimer">'
			. '<input type="hidden" name="passage_id" value="' . $pid . '">'
			. '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'sp_passage_imprimer_' . $pid ) ) . '">';
		echo '<div class="sp-pg-box"><h2>🖨️ Feuilles de notation (A5)</h2>'
			. '<p class="description"><strong>Vierges</strong> : secours papier si un téléphone ou le réseau fait défaut — une feuille par candidat et par juge, avec la même grille qu\'à l\'écran. Les notes se recopient ensuite avec le lien du juge tant que la notation est ouverte. '
			. '<strong>Remplies</strong> : archive du club, une feuille par candidat avec les notes de chaque juge, la décision et les remarques.</p>';
		echo '<form method="get" action="' . $action . '" target="_blank" class="sp-pg-actions">' . $caches // phpcs:ignore -- échappé ci-dessus
			. '<input type="hidden" name="mode" value="vierge"><label>Juge <select name="juge">';
		if ( $juges ) echo '<option value="0">Tous les juges (' . count( $juges ) . ')</option>';
		foreach ( $juges as $j ) echo '<option value="' . intval( $j->id ) . '">' . esc_html( $j->nom ) . '</option>';
		echo '<option value="-1">Sans nom (juge à compléter à la main)</option></select></label>'
			. '<button class="button">🖨️ Feuilles vierges</button></form>';
		if ( $p->statut === 'valide' ) {
			echo '<form method="get" action="' . $action . '" target="_blank" class="sp-pg-actions" style="margin-top:10px">' . $caches // phpcs:ignore
				. '<input type="hidden" name="mode" value="rempli"><button class="button button-primary">🖨️ Feuilles remplies (archive)</button></form>';
		} else {
			echo '<p class="sp-pg-muted" style="margin:10px 0 0">Les feuilles remplies seront disponibles après « Valider les grades ».</p>';
		}
		echo '</div>';
	}

	private function bloc_candidats( $p, array $cands ): void {
		$parcours = $this->db->get_parcours_claira();
		$eleves   = $this->get_eleves_tkd();
		$par_cat  = [ 'Baby' => [], 'Enfant' => [], 'Ado/adulte' => [], '' => [] ];
		foreach ( $eleves as $el ) $par_cat[ self::cat_parcours( (string) $el->categorie_age ) ][] = $el;
		// Élèves déjà candidats mais devenus inactifs : rester visibles pour pouvoir les retirer.
		$vus = array_map( 'intval', array_column( $eleves, 'id' ) );
		?>
		<div class="sp-pg-box">
			<h2>Candidats <span class="sp-pg-muted" id="sp-pg-nbsel"></span></h2>
			<p class="description">Pour choisir une catégorie entière, cochez la case de son titre (Enfant, Ado/adulte…), puis décochez ou cochez les élèves un par un. La liste peut n'afficher qu'une catégorie.</p>
			<?php if ( $p->statut !== 'preparation' ) : ?>
				<p class="description" style="color:#b45309"><strong>🔒 Notation ouverte : le grade visé des candidats ne se modifie plus ici</strong> (le changer effaçait toutes leurs notes et remarques). Pour forcer un grade, un saut par exemple : écran du président, onglet Résultats, bouton <strong>Admis</strong> puis liste <strong>Grade obtenu</strong>. Attention : décocher un candidat le retire du passage avec ses notes.</p>
			<?php endif; ?>
			<p class="description">Grade visé proposé : le grade suivant dans TKD Parcours (modifiable pour un saut). L'âge conseillé du Parcours n'est jamais bloquant : une alerte s'affiche si l'élève est trop jeune. Les Dan ne se passent pas au club.</p>
			<div class="sp-pg-tools">
				<select id="sp-pg-catfiltre" aria-label="Catégorie affichée">
					<option value="*">Toutes les catégories</option>
					<?php foreach ( $par_cat as $cat => $liste ) : if ( ! $liste ) continue; ?>
						<option value="<?php echo esc_attr( $cat ); ?>"><?php echo esc_html( $cat !== '' ? $cat : 'Catégorie hors Parcours' ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="search" id="sp-pg-filtre" placeholder="Rechercher un élève…" class="regular-text">
				<label><input type="checkbox" id="sp-pg-sel-only"> Seulement les candidats cochés</label>
			</div>
			<table class="sp-pg-table" id="sp-pg-cands">
				<thead><tr><th style="width:28px"></th><th>Élève</th><th class="hide-sm">Âge</th><th>Grade actuel</th><th>Grade visé</th><th></th></tr></thead>
				<tbody>
				<?php foreach ( $par_cat as $cat => $liste ) :
					if ( ! $liste ) continue;
					$chaine = $parcours[ $cat ] ?? [];
					?>
					<tr class="cat" data-cat="<?php echo esc_attr( $cat ); ?>"><td><input type="checkbox" class="sp-pg-catall" aria-label="Cocher toute la catégorie <?php echo esc_attr( $cat !== '' ? $cat : 'hors Parcours' ); ?>" title="Cocher ou décocher toute la catégorie"></td><td colspan="5"><?php echo esc_html( $cat !== '' ? $cat : 'Catégorie hors Parcours' ); ?> <span class="sp-pg-muted sp-pg-catnb"></span></td></tr>
					<?php foreach ( $liste as $el ) :
						$eid    = intval( $el->id );
						$cand   = $cands[ $eid ] ?? null;
						$vise   = $cand ? $cand->grade_vise : $this->grade_vise_defaut( $el );
						$age    = self::age_a( $el, $p->date );
						$connu  = trim( (string) $el->grade ) === '' || self::est_dan( (string) $el->grade ) || self::position( $chaine, (string) $el->grade ) >= 0;
						?>
						<tr class="cand<?php echo $cand ? ' sel' : ''; ?>" data-cat="<?php echo esc_attr( $cat ); ?>" data-age="<?php echo $age === null ? '' : intval( $age ); ?>" data-nom="<?php echo esc_attr( mb_strtolower( $el->nom . ' ' . $el->prenom ) ); ?>">
							<td><input type="checkbox" name="sel[]" value="<?php echo $eid; // phpcs:ignore ?>" <?php checked( (bool) $cand ); ?>></td>
							<td><?php echo esc_html( mb_strtoupper( $el->nom ) . ' ' . $el->prenom ); ?></td>
							<td class="hide-sm"><?php echo $age === null ? '<span class="sp-pg-muted">?</span>' : intval( $age ) . ' ans'; ?></td>
							<td><?php echo esc_html( $el->grade ?: '—' ); ?><?php if ( ! $connu ) echo ' <span class="sp-pg-alerte" title="Grade absent de TKD Parcours : harmonisez-le depuis la page Adhérents, ou choisissez le grade visé à la main.">⚠</span>'; ?></td>
							<td>
								<?php if ( $cand && $p->statut !== 'preparation' ) : // grade visé verrouillé pendant la notation (22/12/2026) ?>
									<span title="Verrouillé pendant la notation : le changer effacerait les notes de l'élève. Pour donner un autre grade : écran du président, Admis puis « Grade obtenu »."><?php echo esc_html( $vise ?: '—' ); ?> 🔒</span>
									<input type="hidden" name="vise[<?php echo $eid; // phpcs:ignore ?>]" value="<?php echo esc_attr( $vise ); ?>">
								<?php elseif ( $chaine ) : ?>
									<select name="vise[<?php echo $eid; // phpcs:ignore ?>]">
										<option value="">— choisir —</option>
										<?php foreach ( $chaine as $g ) :
											if ( self::est_dan( $g['grade'] ) ) continue; ?>
											<option value="<?php echo esc_attr( $g['grade'] ); ?>" data-min="<?php echo $g['min_age'] === null ? '' : intval( $g['min_age'] ); ?>" <?php selected( self::cle_grade( $vise ), self::cle_grade( $g['grade'] ) ); ?>><?php echo esc_html( $g['grade'] ); ?></option>
										<?php endforeach; ?>
									</select>
								<?php else : ?>
									<input type="text" name="vise[<?php echo $eid; // phpcs:ignore ?>]" value="<?php echo esc_attr( $vise ); ?>" placeholder="Grade visé" style="width:140px">
								<?php endif; ?>
							</td>
							<td class="alerte sp-pg-alerte"></td>
						</tr>
					<?php endforeach;
				endforeach;
				foreach ( $cands as $eid => $c ) :
					if ( in_array( $eid, $vus, true ) ) continue; ?>
					<tr class="cand sel" data-cat="*inactif" data-age="" data-nom="<?php echo esc_attr( mb_strtolower( $c->nom . ' ' . $c->prenom ) ); ?>">
						<td><input type="checkbox" name="sel[]" value="<?php echo intval( $eid ); ?>" checked></td>
						<td><?php echo esc_html( mb_strtoupper( (string) $c->nom ) . ' ' . $c->prenom ); ?> <span class="sp-pg-muted">(inactif)</span></td>
						<td class="hide-sm"></td><td><?php echo esc_html( $c->grade_actuel ); ?></td>
						<td><input type="text" name="vise[<?php echo intval( $eid ); ?>]" value="<?php echo esc_attr( $c->grade_vise ); ?>" style="width:140px"></td><td></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<script>
		(function(){
			var table = document.getElementById('sp-pg-cands'), filtre = document.getElementById('sp-pg-filtre'),
			    selOnly = document.getElementById('sp-pg-sel-only'), nb = document.getElementById('sp-pg-nbsel'),
			    catFiltre = document.getElementById('sp-pg-catfiltre');
			function alerte(tr) {
				var sel = tr.querySelector('select'), cell = tr.querySelector('.alerte');
				if (!sel || !cell) return;
				var opt = sel.options[sel.selectedIndex], min = opt ? opt.getAttribute('data-min') : '', age = tr.getAttribute('data-age');
				var ecart = (min !== '' && min !== null && age !== '') ? parseInt(min, 10) - parseInt(age, 10) : 0;
				cell.textContent = ecart > 0 ? '⚠ Trop jeune de ' + ecart + ' an' + (ecart > 1 ? 's' : '') + ' (âge conseillé : ' + min + ' ans)' : '';
			}
			function spN(s){return String(s||'').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'').replace(/[-'\u2019]/g,' ');}function spTrouve(t,q){var m=spN(q).split(/\s+/),x=spN(t);for(var i=0;i<m.length;i++){if(m[i]&&x.indexOf(m[i])===-1)return false;}return true;}
			function maj() {
				var q = (filtre.value || '').trim(), n = 0, c = catFiltre.value, parCat = {};
				table.querySelectorAll('tr.cand').forEach(function(tr){
					var coche = tr.querySelector('input[type=checkbox]').checked, k = tr.getAttribute('data-cat');
					if (coche) n++;
					parCat[k] = parCat[k] || [0, 0]; parCat[k][1]++; if (coche) parCat[k][0]++;
					tr.classList.toggle('sel', coche);
					var bonneCat = c === '*' || k === c || k === '*inactif';
					tr.style.display = (bonneCat && (!q || spTrouve(tr.getAttribute('data-nom'), q)) && (!selOnly.checked || coche)) ? '' : 'none';
				});
				// Titres de catégorie : case « toute la catégorie » (cochée, partielle ou vide) et nombre de cochés
				table.querySelectorAll('tr.cat').forEach(function(tr){
					var k = tr.getAttribute('data-cat'), v = parCat[k] || [0, 0], box = tr.querySelector('.sp-pg-catall');
					box.checked = v[1] > 0 && v[0] === v[1];
					box.indeterminate = v[0] > 0 && v[0] < v[1];
					tr.querySelector('.sp-pg-catnb').textContent = '(' + v[0] + ' / ' + v[1] + ' coché' + (v[0] > 1 ? 's' : '') + ')';
					tr.style.display = (c === '*' || k === c) ? '' : 'none';
				});
				nb.textContent = '(' + n + ' coché' + (n > 1 ? 's' : '') + ')';
			}
			table.addEventListener('change', function(e){
				if (e.target.classList.contains('sp-pg-catall')) {
					// Toute la catégorie d'un coup ; on affine ensuite élève par élève.
					var k = e.target.closest('tr.cat').getAttribute('data-cat'), oui = e.target.checked;
					table.querySelectorAll('tr.cand').forEach(function(l){ if (l.getAttribute('data-cat') === k) l.querySelector('input[type=checkbox]').checked = oui; });
					maj(); return;
				}
				var tr = e.target.closest('tr.cand'); if (!tr) return;
				if (e.target.tagName === 'SELECT') { alerte(tr); tr.querySelector('input[type=checkbox]').checked = true; }
				maj();
			});
			filtre.addEventListener('input', maj); selOnly.addEventListener('change', maj); catFiltre.addEventListener('change', maj);
			table.querySelectorAll('tr.cand').forEach(alerte); maj();
		})();
		</script>
		<?php
	}

	private function bloc_juges( $p, array $juges_k ): void {
		global $wpdb;
		$dispos   = $this->db->get_dispos_for_date( $p->date );
		$trainers = $this->db->get_trainers_entraineurs( true );
		usort( $trainers, static function ( $a, $b ) use ( $dispos ) {
			$rang = static fn( $t ) => isset( $dispos[ intval( $t->id ) ] ) ? ( $dispos[ intval( $t->id ) ]['disponible'] ? 0 : 2 ) : 1;
			return $rang( $a ) <=> $rang( $b ) ?: strcasecmp( (string) ( $a->nom_public ?: $a->nom ), (string) ( $b->nom_public ?: $b->nom ) );
		} );
		$noirs = array_filter( $this->get_eleves_tkd(), static function ( $el ) {
			return (bool) preg_match( '/\b(poom|dan|noire)\b/iu', (string) $el->grade );
		} );
		$president = '';
		foreach ( $juges_k as $k => $j ) if ( $j->president ) $president = $k;
		?>
		<div class="sp-pg-box">
			<h2>Juges</h2>
			<p class="description">Entraîneurs (ceux qui ont mis ✅ sur cette date dans « Mes dispos » en tête) et adhérents Poom / ceinture noire. Cochez les juges, puis désignez le président de jury. Retirer un juge supprime ses notes.</p>
			<h3 style="margin:8px 0">Entraîneurs</h3>
			<div class="sp-pg-juges">
			<?php foreach ( $trainers as $t ) :
				$k  = 'entraineur:' . intval( $t->id );
				$d  = $dispos[ intval( $t->id ) ] ?? null;
				$ic = $d ? ( $d['disponible'] ? '✅' : '❌' ) : '<span class="sp-pg-muted">—</span>';
				$this->ligne_juge( $k, (string) ( $t->nom_public ?: $t->nom ), $ic, isset( $juges_k[ $k ] ), $president === $k );
			endforeach; ?>
			</div>
			<h3 style="margin:14px 0 8px">Adhérents Poom / ceinture noire</h3>
			<?php if ( ! $noirs ) : ?>
				<p class="sp-pg-muted">Aucun adhérent actif Poom ou ceinture noire.</p>
			<?php else : ?>
				<div class="sp-pg-juges">
				<?php foreach ( $noirs as $el ) :
					$k = 'adherent:' . intval( $el->id );
					$this->ligne_juge( $k, trim( $el->prenom . ' ' . $el->nom ), '<span class="sp-pg-muted">' . esc_html( $el->grade ) . '</span>', isset( $juges_k[ $k ] ), $president === $k );
				endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	private function ligne_juge( string $k, string $nom, string $info_html, bool $coche, bool $pres ): void {
		echo '<label class="sp-pg-juge"><input type="checkbox" name="juges[]" value="' . esc_attr( $k ) . '"' . checked( $coche, true, false ) . '> '
			. esc_html( $nom ) . ' ' . $info_html // phpcs:ignore -- $info_html construit et échappé par l'appelant
			. '<span class="pres"><input type="radio" name="president" value="' . esc_attr( $k ) . '"' . checked( $pres, true, false ) . ' title="Président de jury"> Président</span></label>';
	}

	// ─── Épreuves transverses ────────────────────────────────────────────

	private function page_epreuves(): void {
		$eps   = $this->get_epreuves();
		$edit  = null;
		$eid   = intval( $_GET['epreuve'] ?? 0 );
		foreach ( $eps as $e ) if ( intval( $e->id ) === $eid ) $edit = $e;
		$types = [ 'niveaux' => 'Acquis / À revoir / Non acquis', 'note' => 'Note sur 10', 'mesure' => 'Mesure (chiffre relevé)' ];
		$grades_tous = [];
		foreach ( $this->db->get_parcours_claira() as $cat => $ch ) foreach ( $ch as $g ) if ( ! self::est_dan( $g['grade'] ) ) $grades_tous[ $cat ][] = $g['grade'];
		$sel_grades = $edit && $edit->portee === 'grades' ? array_map( [ __CLASS__, 'cle_grade' ], (array) json_decode( (string) $edit->portee_valeur, true ) ) : [];
		?>
		<div class="sp-pg-box">
			<h2>Épreuves transverses</h2>
			<p class="description">Elles s'ajoutent au programme du grade visé (poomsae, bras, jambes, lus dans TKD Parcours) : attitude, condition physique, nombre de coups… Pour un candidat Poom, chaque épreuve est notée sur 10 (une mesure est ramenée sur 10 : seuil « acquis » = 10/10).</p>
			<?php if ( ! $eps ) : ?>
				<p class="sp-pg-muted">Aucune épreuve transverse.</p>
			<?php else : ?>
				<table class="sp-pg-table">
					<thead><tr><th>Épreuve</th><th>Pour</th><th>Type</th><th class="hide-sm">Seuils</th><th></th></tr></thead>
					<tbody>
					<?php foreach ( $eps as $e ) : ?>
						<tr<?php echo $e->actif ? '' : ' style="opacity:.5"'; ?>>
							<td><strong><?php echo esc_html( $e->nom ); ?></strong><?php echo $e->actif ? '' : ' (inactive)'; ?></td>
							<td><?php echo esc_html( self::libelle_portee( $e ) ); ?></td>
							<td><?php echo esc_html( $types[ $e->type ] ?? $e->type ); ?></td>
							<td class="hide-sm"><?php echo $e->type === 'niveaux' ? '—' : esc_html( 'acquis ≥ ' . self::nb( $e->seuil_acquis ) . ( $e->seuil_revoir !== null ? ', à revoir ≥ ' . self::nb( $e->seuil_revoir ) : '' ) . ( $e->unite ? ' ' . $e->unite : '' ) ); ?></td>
							<td class="sp-pg-ep-actions"><a href="<?php echo esc_url( self::url( [ 'tab' => 'epreuves', 'epreuve' => $e->id ] ) ); ?>">Modifier</a>
								<?php // Suppression rapide (18/12/2026, demande de l'utilisateur) : même action que le bouton de la fiche, avec confirmation. ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( 'Supprimer l\'épreuve « ' . $e->nom . ' » ? Les passages déjà ouverts gardent leur grille.' ) ); ?>);">
									<?php wp_nonce_field( 'sp_passage_epreuve_suppr' ); ?>
									<input type="hidden" name="action" value="sp_passage_epreuve_suppr">
									<input type="hidden" name="id" value="<?php echo intval( $e->id ); ?>">
									<button class="button-link button-link-delete">Supprimer</button>
								</form></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>

		<div class="sp-pg-box">
			<h2><?php echo $edit ? 'Modifier « ' . esc_html( $edit->nom ) . ' »' : 'Nouvelle épreuve'; ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="sp-pg-ep">
				<?php wp_nonce_field( 'sp_passage_epreuve' ); ?>
				<input type="hidden" name="action" value="sp_passage_epreuve">
				<input type="hidden" name="id" value="<?php echo $edit ? intval( $edit->id ) : 0; ?>">
				<table class="form-table" role="presentation">
					<tr><th>Nom</th><td><input type="text" name="nom" required class="regular-text" value="<?php echo esc_attr( $edit->nom ?? '' ); ?>" placeholder="ex. Attitude / salut"></td></tr>
					<tr><th>Pour qui</th><td>
						<select name="portee" id="sp-pg-portee">
							<option value="tous" <?php selected( $edit->portee ?? 'tous', 'tous' ); ?>>Tous les candidats</option>
							<option value="categorie" <?php selected( $edit->portee ?? '', 'categorie' ); ?>>Une ou deux catégories</option>
							<option value="grades" <?php selected( $edit->portee ?? '', 'grades' ); ?>>Certains grades visés</option>
						</select>
						<span class="portee-categorie">
							<?php // 18/12/2026 (demande de l'utilisateur) : jusqu'à 2 catégories, enregistrées « Enfant|Ado/adulte ».
							$cats_sel = ( $edit && $edit->portee === 'categorie' ) ? self::cats_portee( $edit ) : [];
							foreach ( self::CATS_EPREUVE as $c ) echo ' <label style="margin-left:10px"><input type="checkbox" name="portee_categorie[]" value="' . esc_attr( $c ) . '"' . checked( in_array( $c, $cats_sel, true ), true, false ) . '> ' . esc_html( $c ) . '</label>'; ?>
							<span class="sp-pg-muted" style="margin-left:8px">(2 au maximum)</span>
						</span>
						<div class="portee-grades" style="margin-top:8px">
							<?php foreach ( $grades_tous as $cat => $liste ) : ?>
								<p style="margin:6px 0 2px"><strong><?php echo esc_html( $cat ); ?></strong></p>
								<?php foreach ( $liste as $g ) : ?>
									<label style="display:inline-block;margin-right:12px"><input type="checkbox" name="portee_grades[]" value="<?php echo esc_attr( $g ); ?>" <?php checked( in_array( self::cle_grade( $g ), $sel_grades, true ) ); ?>> <?php echo esc_html( $g ); ?></label>
								<?php endforeach;
							endforeach; ?>
						</div>
					</td></tr>
					<tr><th>Type</th><td>
						<select name="type" id="sp-pg-type">
							<?php foreach ( $types as $k => $l ) echo '<option value="' . esc_attr( $k ) . '"' . selected( $edit->type ?? 'niveaux', $k, false ) . '>' . esc_html( $l ) . '</option>'; ?>
						</select>
					</td></tr>
					<tr class="seuils"><th>Seuils (candidats keup)</th><td>
						Acquis à partir de <input type="number" step="0.5" name="seuil_acquis" value="<?php echo esc_attr( isset( $edit->seuil_acquis ) ? self::nb( $edit->seuil_acquis ) : '' ); ?>" style="width:90px">
						&nbsp; À revoir à partir de <input type="number" step="0.5" name="seuil_revoir" value="<?php echo esc_attr( isset( $edit->seuil_revoir ) ? self::nb( $edit->seuil_revoir ) : '' ); ?>" style="width:90px">
						<span class="unite"> &nbsp; Unité <input type="text" name="unite" value="<?php echo esc_attr( $edit->unite ?? '' ); ?>" placeholder="coups" style="width:90px"></span>
						<p class="description">En dessous du seuil « à revoir » : non acquis. Note sur 10 sans seuil : acquis ≥ 5, à revoir ≥ 4.</p>
					</td></tr>
					<tr><th>Ordre</th><td><input type="number" name="ordre" value="<?php echo intval( $edit->ordre ?? 0 ); ?>" style="width:80px">
						&nbsp; <label><input type="checkbox" name="actif" value="1" <?php checked( $edit ? (bool) $edit->actif : true ); ?>> Active</label></td></tr>
				</table>
				<p><button class="button button-primary"><?php echo $edit ? 'Enregistrer' : 'Ajouter l\'épreuve'; ?></button>
				<?php if ( $edit ) : ?> <a class="button" href="<?php echo esc_url( self::url( [ 'tab' => 'epreuves' ] ) ); ?>">Annuler</a><?php endif; ?></p>
			</form>
			<?php if ( $edit ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Supprimer cette épreuve ? Les passages déjà ouverts gardent leur grille.');">
					<?php wp_nonce_field( 'sp_passage_epreuve_suppr' ); ?>
					<input type="hidden" name="action" value="sp_passage_epreuve_suppr">
					<input type="hidden" name="id" value="<?php echo intval( $edit->id ); ?>">
					<button class="button-link button-link-delete">Supprimer l'épreuve</button>
				</form>
			<?php endif; ?>
		</div>
		<script>
		(function(){
			var portee = document.getElementById('sp-pg-portee'), type = document.getElementById('sp-pg-type'), f = document.getElementById('sp-pg-ep');
			function maj(){
				f.querySelector('.portee-categorie').style.display = portee.value === 'categorie' ? '' : 'none';
				f.querySelector('.portee-grades').style.display    = portee.value === 'grades' ? '' : 'none';
				f.querySelector('tr.seuils').style.display          = type.value === 'niveaux' ? 'none' : '';
				f.querySelector('.unite').style.display             = type.value === 'mesure' ? '' : 'none';
			}
			// Catégories : 2 au maximum (les autres cases se grisent), au moins une à l'enregistrement.
			var cats = f.querySelectorAll('input[name="portee_categorie[]"]');
			function limite(){
				var n = 0; cats.forEach(function(c){ if (c.checked) n++; });
				cats.forEach(function(c){ c.disabled = !c.checked && n >= 2; });
			}
			cats.forEach(function(c){ c.addEventListener('change', limite); }); limite();
			f.addEventListener('submit', function(e){
				if (portee.value !== 'categorie') return;
				var n = 0; cats.forEach(function(c){ if (c.checked) n++; });
				if (!n) { e.preventDefault(); alert('Cochez au moins une catégorie.'); }
			});
			portee.addEventListener('change', maj); type.addEventListener('change', maj); maj();
		})();
		</script>
		<?php
	}

	const CATS_EPREUVE = [ 'Baby', 'Enfant', 'Ado/adulte' ];

	/** Catégories d'une épreuve « par catégorie » : une ou deux, séparées par « | » (ancien format : une seule). */
	private static function cats_portee( $e ): array {
		return array_values( array_filter( array_map( 'trim', explode( '|', (string) $e->portee_valeur ) ), 'strlen' ) );
	}

	private static function libelle_portee( $e ): string {
		if ( $e->portee === 'categorie' ) return implode( ' + ', self::cats_portee( $e ) );
		if ( $e->portee === 'grades' ) {
			$l = (array) json_decode( (string) $e->portee_valeur, true );
			return count( $l ) <= 3 ? implode( ', ', $l ) : count( $l ) . ' grades';
		}
		return 'Tous';
	}

	// ══════════════════════════════════════════════════════════════════════
	// ADMIN — ACTIONS (admin-post)
	// ══════════════════════════════════════════════════════════════════════

	private function exiger( string $nonce ): void {
		if ( ! current_user_can( self::CAP ) ) wp_die( 'Accès refusé.' );
		check_admin_referer( $nonce );
	}

	private static function retour( array $args ): void {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	public function handle_creer(): void {
		$this->exiger( 'sp_passage_creer' );
		global $wpdb;
		$date  = sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) $date = current_time( 'Y-m-d' );
		$titre = sanitize_text_field( wp_unslash( $_POST['titre'] ?? '' ) ) ?: 'Passage de grade';

		$wpdb->insert( $this->db->table_events(), [
			'date' => $date, 'titre' => $titre, 'type' => 'examen', 'categorie' => 'Général', 'couleur' => '#7C3AED',
		] );
		$wpdb->insert( self::t( 'passages' ), [
			'event_id' => intval( $wpdb->insert_id ), 'date' => $date, 'titre' => $titre,
			'statut' => 'preparation', 'created_at' => current_time( 'mysql' ),
		] );
		self::retour( [ 'passage' => intval( $wpdb->insert_id ), 'msg' => 'cree' ] );
	}

	public function handle_preparer(): void {
		$pid = intval( $_POST['passage_id'] ?? 0 );
		$this->exiger( 'sp_passage_preparer_' . $pid );
		$p = $this->get_passage( $pid );
		if ( ! $p ) self::retour( [] );
		if ( $p->statut === 'valide' ) self::retour( [ 'passage' => $pid, 'msg' => 'valide' ] );
		global $wpdb;
		$tc = self::t( 'passage_candidats' );
		$tj = self::t( 'passage_juges' );
		$te = self::t( 'passage_evaluations' );

		// ── Réglages Poom
		$seuil    = max( 0, min( 10, floatval( $_POST['poom_seuil'] ?? 5 ) ) );
		$plancher = max( 0, min( 10, floatval( $_POST['poom_plancher'] ?? 4 ) ) );
		$wpdb->update( self::t( 'passages' ), [ 'poom_seuil' => $seuil, 'poom_plancher' => $plancher ], [ 'id' => $pid ] );

		// ── Candidats
		$sel  = array_map( 'intval', (array) ( $_POST['sel'] ?? [] ) );
		$vise = array_map( static fn( $v ) => sanitize_text_field( wp_unslash( $v ) ), (array) ( $_POST['vise'] ?? [] ) );
		$existants = [];
		foreach ( $this->get_candidats( $pid ) as $c ) $existants[ intval( $c->eleve_id ) ] = $c;

		foreach ( $existants as $eid => $c ) {
			if ( in_array( $eid, $sel, true ) ) continue;
			$wpdb->delete( $te, [ 'candidat_id' => intval( $c->id ) ] );
			$wpdb->delete( $tc, [ 'id' => intval( $c->id ) ] );
		}
		foreach ( $sel as $eid ) {
			$el = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $this->db->table_eleves() . ' WHERE id = %d', $eid ) );
			if ( ! $el ) continue;
			$g = trim( (string) ( $vise[ $eid ] ?? '' ) );
			if ( self::est_dan( $g ) ) $g = ''; // examen Dan hors club
			$cat = self::cat_parcours( (string) $el->categorie_age );
			$row = [
				'categorie'  => $cat,
				'grade_vise' => $g,
				'mode'       => self::est_poom( $g ) ? 'poom' : 'keup',
				'alerte_age' => $this->alerte_age( $el, $cat, $g, $p->date ),
			];
			$c = $existants[ $eid ] ?? null;
			// Notation ouverte (22/12/2026) : le grade visé et la catégorie d'un candidat ne changent
			// plus ici, car un changement efface toutes ses notes. Pour donner un autre grade, le
			// président choisit « Admis » puis le grade obtenu dans son écran des résultats.
			if ( $c && $p->statut !== 'preparation' ) continue;
			if ( $c ) {
				$change = $c->grade_vise !== $g || $c->categorie !== $cat;
				$wpdb->update( $tc, $row, [ 'id' => intval( $c->id ) ] );
				if ( $change ) {
					// Nouvelle grille : les notes de l'ancienne ne correspondent plus.
					$wpdb->delete( $te, [ 'candidat_id' => intval( $c->id ) ] );
					$wpdb->update( $tc, [ 'arbitrages' => null ], [ 'id' => intval( $c->id ) ] );
					$c->categorie = $cat; $c->grade_vise = $g;
					$this->maj_grille_candidat( $c );
				}
			} else {
				$wpdb->insert( $tc, array_merge( $row, [
					'passage_id' => $pid, 'eleve_id' => $eid, 'grade_actuel' => (string) $el->grade,
				] ) );
				$this->maj_grille_candidat( (object) [ 'id' => $wpdb->insert_id, 'categorie' => $cat, 'grade_vise' => $g ] );
			}
		}

		// ── Juges
		$choisis   = array_map( static fn( $v ) => sanitize_text_field( wp_unslash( $v ) ), (array) ( $_POST['juges'] ?? [] ) );
		$president = sanitize_text_field( wp_unslash( $_POST['president'] ?? '' ) );
		$actuels   = [];
		foreach ( $this->get_juges( $pid ) as $j ) $actuels[ $j->origine . ':' . intval( $j->ref_id ) ] = $j;

		foreach ( $actuels as $k => $j ) {
			if ( in_array( $k, $choisis, true ) ) continue;
			$wpdb->delete( $te, [ 'juge_id' => intval( $j->id ) ] );
			$wpdb->delete( $tj, [ 'id' => intval( $j->id ) ] );
		}
		foreach ( $choisis as $k ) {
			if ( ! preg_match( '/^(entraineur|adherent):(\d+)$/', $k, $m ) ) continue;
			$nom = $this->nom_juge( $m[1], intval( $m[2] ) );
			if ( $nom === '' ) continue;
			$pres = $k === $president ? 1 : 0;
			if ( isset( $actuels[ $k ] ) ) {
				$wpdb->update( $tj, [ 'nom' => $nom, 'president' => $pres ], [ 'id' => intval( $actuels[ $k ]->id ) ] );
			} else {
				$wpdb->insert( $tj, [
					'passage_id' => $pid, 'origine' => $m[1], 'ref_id' => intval( $m[2] ), 'nom' => $nom,
					'president' => $pres, 'token' => wp_generate_password( 32, false, false ),
				] );
			}
		}
		// « Enregistrer et ouvrir la notation » : enchaîne l'ouverture sans remonter en haut de page.
		if ( ! empty( $_POST['ouvrir'] ) && $p->statut === 'preparation' ) {
			$res = $this->ouvrir_notation( $pid );
			self::retour( [ 'passage' => $pid, 'msg' => $res === 'ouvert' ? 'ouvert' : 'enreg_incomplet' ] );
		}
		self::retour( [ 'passage' => $pid, 'msg' => 'enreg' ] );
	}

	private function nom_juge( string $origine, int $id ): string {
		global $wpdb;
		if ( $origine === 'entraineur' ) {
			$t = $wpdb->get_row( $wpdb->prepare( 'SELECT nom, nom_public FROM ' . $this->db->table_trainers() . ' WHERE id = %d', $id ) );
			return $t ? (string) ( $t->nom_public ?: $t->nom ) : '';
		}
		$el = $wpdb->get_row( $wpdb->prepare( 'SELECT nom, prenom FROM ' . $this->db->table_eleves() . ' WHERE id = %d', $id ) );
		return $el ? trim( $el->prenom . ' ' . $el->nom ) : '';
	}

	/**
	 * Ouvre la notation d'un passage en préparation : il faut au moins un candidat, un juge et
	 * un président. La grille de chaque candidat est figée à ce moment (programme du Parcours +
	 * épreuves transverses actives). Utilisé par « 🟢 Ouvrir la notation » et par « Enregistrer
	 * et ouvrir la notation ».
	 *
	 * @return string code du message affiché : 'ouvert' ou 'incomplet'
	 */
	private function ouvrir_notation( int $pid ): string {
		global $wpdb;
		$juges = $this->get_juges( $pid );
		$cands = $this->get_candidats( $pid );
		if ( ! $juges || ! $cands || ! array_filter( $juges, static fn( $j ) => (int) $j->president === 1 ) ) return 'incomplet';
		foreach ( $cands as $c ) $this->maj_grille_candidat( $c );
		$wpdb->update( self::t( 'passages' ), [ 'statut' => 'ouvert' ], [ 'id' => $pid ] );
		return 'ouvert';
	}

	public function handle_statut(): void {
		$pid = intval( $_POST['passage_id'] ?? 0 );
		$this->exiger( 'sp_passage_statut_' . $pid );
		$p    = $this->get_passage( $pid );
		$vers = sanitize_key( $_POST['vers'] ?? '' );
		if ( ! $p || ! isset( self::STATUTS[ $vers ] ) || $vers === 'valide' ) self::retour( [] );
		global $wpdb;

		if ( $vers === 'ouvert' && $p->statut === 'preparation' ) {
			self::retour( [ 'passage' => $pid, 'msg' => $this->ouvrir_notation( $pid ) ] );
		} elseif ( $vers === 'ouvert' && $p->statut === 'valide' ) {
			$msg = 'rouvert';
		} elseif ( $vers === 'preparation' && $p->statut === 'ouvert' ) {
			$msg = 'prep';
		} else {
			self::retour( [ 'passage' => $pid ] );
		}
		$wpdb->update( self::t( 'passages' ), [ 'statut' => $vers ], [ 'id' => $pid ] );
		self::retour( [ 'passage' => $pid, 'msg' => $msg ] );
	}

	public function handle_supprimer(): void {
		$pid = intval( $_POST['passage_id'] ?? 0 );
		$this->exiger( 'sp_passage_supprimer_' . $pid );
		$p = $this->get_passage( $pid );
		if ( ! $p || $p->statut !== 'preparation' ) self::retour( [ 'passage' => $pid ] );
		global $wpdb;
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::t( 'passage_candidats' ) . ' WHERE passage_id = %d', $pid ) ) );
		if ( $ids ) $wpdb->query( 'DELETE FROM ' . self::t( 'passage_evaluations' ) . ' WHERE candidat_id IN (' . implode( ',', $ids ) . ')' );
		$wpdb->delete( self::t( 'passage_candidats' ), [ 'passage_id' => $pid ] );
		$wpdb->delete( self::t( 'passage_juges' ), [ 'passage_id' => $pid ] );
		$wpdb->delete( self::t( 'passages' ), [ 'id' => $pid ] );
		for ( $tb = 1; $tb <= self::TABLES_MAX; $tb++ ) delete_option( self::cle_combats( $pid, $tb ) );
		delete_option( self::cle_prevenus( $pid ) );
		// L'événement « examen » a été créé par le passage : il part avec lui (sauf s'il porte déjà des présences).
		if ( $p->event_id && ! $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $this->db->table_presences_eleves() . ' WHERE event_id = %d', $p->event_id ) ) ) {
			$wpdb->delete( $this->db->table_events(), [ 'id' => intval( $p->event_id ), 'type' => 'examen' ] );
		}
		self::retour( [ 'msg' => 'suppr' ] );
	}

	public function handle_epreuve(): void {
		$this->exiger( 'sp_passage_epreuve' );
		global $wpdb;
		$id     = intval( $_POST['id'] ?? 0 );
		$portee = sanitize_key( $_POST['portee'] ?? 'tous' );
		if ( ! in_array( $portee, [ 'tous', 'categorie', 'grades' ], true ) ) $portee = 'tous';
		$type   = sanitize_key( $_POST['type'] ?? 'niveaux' );
		if ( ! in_array( $type, [ 'niveaux', 'note', 'mesure' ], true ) ) $type = 'niveaux';
		$val    = '';
		if ( $portee === 'categorie' ) {
			$choix = array_map( static fn( $c ) => sanitize_text_field( wp_unslash( $c ) ), (array) ( $_POST['portee_categorie'] ?? [] ) );
			$choix = array_slice( array_values( array_intersect( self::CATS_EPREUVE, $choix ) ), 0, 2 );
			if ( $choix ) $val = implode( '|', $choix ); else $portee = 'tous';
		}
		if ( $portee === 'grades' ) $val = wp_json_encode( array_values( array_map( static fn( $g ) => sanitize_text_field( wp_unslash( $g ) ), (array) ( $_POST['portee_grades'] ?? [] ) ) ) );
		$num    = static function ( $k ) {
			$v = trim( (string) wp_unslash( $_POST[ $k ] ?? '' ) );
			return $v === '' ? null : floatval( str_replace( ',', '.', $v ) );
		};
		$row = [
			'nom'           => sanitize_text_field( wp_unslash( $_POST['nom'] ?? '' ) ),
			'portee'        => $portee,
			'portee_valeur' => $val,
			'type'          => $type,
			'seuil_acquis'  => $type === 'niveaux' ? null : $num( 'seuil_acquis' ),
			'seuil_revoir'  => $type === 'niveaux' ? null : $num( 'seuil_revoir' ),
			'unite'         => $type === 'mesure' ? sanitize_text_field( wp_unslash( $_POST['unite'] ?? '' ) ) : '',
			'ordre'         => intval( $_POST['ordre'] ?? 0 ),
			'actif'         => empty( $_POST['actif'] ) ? 0 : 1,
		];
		if ( $row['nom'] === '' ) self::retour( [ 'tab' => 'epreuves' ] );
		if ( $id ) $wpdb->update( self::t( 'passage_epreuves' ), $row, [ 'id' => $id ] );
		else       $wpdb->insert( self::t( 'passage_epreuves' ), $row );
		self::retour( [ 'tab' => 'epreuves', 'msg' => 'ep_ok' ] );
	}

	public function handle_epreuve_suppr(): void {
		$this->exiger( 'sp_passage_epreuve_suppr' );
		global $wpdb;
		$wpdb->delete( self::t( 'passage_epreuves' ), [ 'id' => intval( $_POST['id'] ?? 0 ) ] );
		self::retour( [ 'tab' => 'epreuves', 'msg' => 'ep_suppr' ] );
	}

	// ══════════════════════════════════════════════════════════════════════
	// IMPRESSION — feuilles de notation A5 (vierges / remplies)
	// ══════════════════════════════════════════════════════════════════════

	const NIV_LIB = [ self::ACQUIS => 'Acquis', self::REVOIR => 'À revoir', self::NON => 'Non acquis' ];

	/**
	 * Page d'impression (nouvel onglet). mode=vierge : juge=ID (un juge), 0 (tous, une série par
	 * juge) ou -1 (nom à compléter). mode=rempli : passage validé uniquement ; les notes et le
	 * verdict viennent de resultats(), le même calcul que l'écran du président.
	 */
	public function handle_imprimer(): void {
		$pid = intval( $_GET['passage_id'] ?? 0 );
		$this->exiger( 'sp_passage_imprimer_' . $pid );
		$p = $this->get_passage( $pid );
		if ( ! $p ) wp_die( 'Passage introuvable.' );
		$rempli = sanitize_key( $_GET['mode'] ?? '' ) === 'rempli';
		$juges  = $this->get_juges( $pid );
		$html   = '';
		$nb     = 0;

		if ( $rempli ) {
			if ( $p->statut !== 'valide' ) wp_die( 'Les feuilles remplies sont disponibles une fois le passage validé.' );
			foreach ( $this->resultats( $p ) as $c ) { $html .= $this->feuille_remplie( $p, (object) $c, $juges ); $nb++; }
		} else {
			$jid  = intval( $_GET['juge'] ?? 0 );
			$noms = [];
			foreach ( $juges as $j ) {
				if ( $jid === 0 || $jid === intval( $j->id ) ) $noms[] = $j->nom;
			}
			if ( $jid < 0 || ! $noms ) $noms = [ '' ];
			$cands = $this->get_candidats( $pid );
			foreach ( $noms as $nom ) {
				foreach ( $cands as $c ) { $html .= $this->feuille_vierge( $p, $c, $nom ); $nb++; }
			}
		}

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		$titre = ( $rempli ? 'Feuilles remplies' : 'Feuilles vierges' ) . ' — ' . $p->titre . ' ' . self::date_fr( $p->date );
		echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="robots" content="noindex">'
			. '<title>' . esc_html( $titre ) . '</title><style>' . self::css_feuilles() . '</style></head><body>'
			. '<div class="barre"><button onclick="window.print()">🖨️ Imprimer</button><span>' . intval( $nb ) . ' feuille' . ( $nb > 1 ? 's' : '' ) . ' A5'
			. ' · sur une imprimante A4, choisir « 2 pages par feuille » dans la fenêtre d\'impression.</span></div>'
			. $html // phpcs:ignore -- construit et échappé par feuille_vierge() / feuille_remplie()
			. '</body></html>';
		exit;
	}

	private static function css_feuilles(): string {
		return '@page{size:A5 portrait;margin:8mm}'
			. '*{box-sizing:border-box}'
			. 'body{margin:0;font:9pt/1.35 Arial,Helvetica,sans-serif;color:#111;background:#e5e7eb;-webkit-print-color-adjust:exact;print-color-adjust:exact}'
			. '.barre{position:sticky;top:0;display:flex;gap:12px;align-items:center;padding:10px 16px;background:#1e3a5f;color:#fff;font-size:13px}'
			. '.barre button{font:600 14px Arial;padding:8px 16px;border:0;border-radius:6px;background:#fff;color:#1e3a5f;cursor:pointer}'
			. '.f{width:148mm;min-height:210mm;margin:8mm auto;padding:8mm;background:#fff;box-shadow:0 1px 4px rgba(0,0,0,.2);break-after:page;page-break-after:always}'
			. '.f-tete{display:flex;justify-content:space-between;align-items:flex-end;gap:8px;border-bottom:2px solid #1e3a5f;padding-bottom:4px;margin-bottom:6px}'
			. '.f-club{font-weight:700;font-size:10pt;color:#1e3a5f}.f-pass{font-size:8.5pt;color:#555}'
			. '.f-type{font-weight:700;font-size:8pt;text-transform:uppercase;letter-spacing:.04em;color:#1e3a5f;text-align:right}'
			. '.f-nom{font-size:13pt;font-weight:700;margin-top:2px}.f-grades{margin:2px 0 4px}'
			. '.f-alerte{color:#b45309;font-weight:600;font-size:8pt}'
			. '.f-juge{margin:6px 0;font-size:10pt}.f-ligne{display:inline-block;width:60mm;border-bottom:1px solid #111;height:4mm;vertical-align:bottom}'
			. 'table{width:100%;border-collapse:collapse;margin:6px 0}'
			. 'th,td{border:1px solid #9ca3af;padding:3px 4px;text-align:left;vertical-align:top}'
			. 'th{background:#eef2f7;font-size:8pt}'
			. 'td small{display:block;color:#555;font-size:7.5pt}'
			. 'td.c,th.c{text-align:center;vertical-align:middle;font-size:8pt}'
			. 'td.saisie{width:52mm;vertical-align:middle;white-space:nowrap}'
			. '.box{display:inline-block;width:3.4mm;height:3.4mm;border:1px solid #111;vertical-align:-0.6mm;margin:0 1.2mm 0 2mm}'
			. '.case{display:inline-block;width:16mm;height:6mm;border:1px solid #111;vertical-align:middle;margin-right:1.5mm}'
			. '.ok{color:#15803d}.rev{color:#b45309}.non{color:#b91c1c}.muted{color:#666}'
			. '.rem{margin-top:6px}.rem .l{border-bottom:1px solid #9ca3af;height:6mm}'
			. '.rem p{margin:2px 0}'
			. '.dec{margin-top:6px;padding:5px 8px;border:2px solid #111;border-radius:4px;font-size:11pt;font-weight:700}'
			. '.dec.ok{border-color:#15803d}.dec.non{border-color:#b91c1c}'
			. '.dec small{display:block;font-weight:400;font-size:8pt;color:#333}'
			. '.pied{margin-top:8px;display:flex;justify-content:space-between;gap:8px;font-size:8pt}'
			. '.sign{flex:0 0 55mm;border-bottom:1px solid #111;height:12mm}'
			. '.regle{font-size:7.5pt;color:#555;margin-top:6px}'
			. '@media print{body{background:#fff}.barre{display:none}.f{width:auto;min-height:0;margin:0;padding:0;box-shadow:none}.f:last-child{break-after:auto;page-break-after:auto}}';
	}

	/** En-tête commun : club, passage, candidat, grades, alerte d'âge. */
	private function entete_feuille( $p, $c, string $type ): string {
		$alerte = intval( $c->alerte_age );
		return '<div class="f-tete"><div><div class="f-club">' . esc_html( get_bloginfo( 'name' ) ) . '</div>'
			. '<div class="f-pass">' . esc_html( $p->titre ) . ' — ' . esc_html( self::date_fr( $p->date ) ) . '</div></div>'
			. '<div class="f-type">' . esc_html( $type ) . '</div></div>'
			. '<div class="f-nom">' . esc_html( mb_strtoupper( (string) $c->nom ) . ' ' . $c->prenom ) . '</div>'
			. '<div class="f-grades">' . ( $c->categorie ? esc_html( $c->categorie ) . ' · ' : '' )
			. 'Grade actuel : <b>' . esc_html( $c->grade_actuel ?: '—' ) . '</b> → grade visé : <b>' . esc_html( $c->grade_vise ?: '—' ) . '</b>'
			. ( $c->mode === 'poom' ? ' · notes sur 10' : '' ) . '</div>'
			. ( $alerte ? '<div class="f-alerte">⚠ Trop jeune de ' . $alerte . ' an' . ( $alerte > 1 ? 's' : '' ) . ' pour ce grade (âge conseillé du Parcours).</div>' : '' );
	}

	private static function libelle_critere( array $k ): string {
		return '<b>' . esc_html( $k['libelle'] ) . '</b>' . ( ( $k['detail'] ?? '' ) !== '' ? '<small>' . esc_html( $k['detail'] ) . '</small>' : '' );
	}

	private function regle_admission( $p, bool $poom ): string {
		return $poom
			? 'Admis si la moyenne générale des juges atteint ' . self::nb( $p->poom_seuil ) . '/10 et qu\'aucune épreuve n\'est sous ' . self::nb( $p->poom_plancher ) . '/10.'
			: 'Avis majoritaire des juges par critère. Admis s\'il n\'y a aucun « Non acquis » et au plus un « À revoir ».';
	}

	/** Feuille vierge d'un juge pour un candidat : même grille que l'écran du juge, à cocher. */
	private function feuille_vierge( $p, $c, string $juge ): string {
		$poom = $c->mode === 'poom';
		$h    = '<section class="f">' . $this->entete_feuille( $p, $c, 'Feuille de notation' )
			. '<div class="f-juge">Juge : ' . ( $juge !== '' ? '<b>' . esc_html( $juge ) . '</b>' : '<span class="f-ligne"></span>' ) . '</div>';
		if ( ! $c->criteres ) {
			$h .= '<p class="muted">Aucun critère : le grade visé n\'est pas dans TKD Parcours et aucune épreuve transverse ne s\'applique.</p>';
		} else {
			$h .= '<table><tbody>';
			foreach ( $c->criteres as $k ) {
				$h .= '<tr><td>' . self::libelle_critere( $k ) . '</td><td class="saisie">';
				if ( $k['type'] === 'mesure' ) {
					$aide = '';
					if ( $k['seuil_acquis'] !== null ) {
						$aide = $poom ? self::nb( $k['seuil_acquis'] ) . ' = 10/10'
							: 'Acquis ≥ ' . self::nb( $k['seuil_acquis'] ) . ( $k['seuil_revoir'] !== null ? ' · à revoir ≥ ' . self::nb( $k['seuil_revoir'] ) : '' );
					}
					$h .= '<span class="case"></span>' . esc_html( $k['unite'] ) . ( $aide !== '' ? '<small>' . esc_html( $aide ) . '</small>' : '' );
				} elseif ( $poom || $k['type'] !== 'niveaux' ) {
					$h .= '<span class="case"></span>/ 10';
				} else {
					foreach ( self::NIV_LIB as $lib ) $h .= '<span class="box"></span>' . esc_html( $lib );
				}
				$h .= '</td></tr>';
			}
			$h .= '</tbody></table>';
		}
		$h .= '<div class="rem"><b>Remarque</b> <span class="muted">(facultatif, transmise à l\'élève)</span>'
			. '<div class="l"></div><div class="l"></div><div class="l"></div></div>'
			. '<p class="regle">' . esc_html( $this->regle_admission( $p, $poom ) ) . '</p>'
			. '<div class="pied"><span>Signature du juge</span><span class="sign"></span></div>';
		return $h . '</section>';
	}

	/** Feuille remplie (archive) : notes de chaque juge, avis retenu, décision, remarques. */
	private function feuille_remplie( $p, $c, array $juges ): string {
		$poom = $c->mode === 'poom';
		$r    = $c->resultat;
		$h    = '<section class="f">' . $this->entete_feuille( $p, $c, 'Résultat — archive' );

		if ( $r['criteres'] ) {
			$h .= '<table><thead><tr><th>Critère</th>';
			foreach ( $juges as $j ) $h .= '<th class="c">' . esc_html( $j->nom ) . ( $j->president ? '<br><small>président</small>' : '' ) . '</th>';
			$h .= '<th class="c">Retenu</th></tr></thead><tbody>';
			foreach ( $r['criteres'] as $l ) {
				$h .= '<tr><td>' . self::libelle_critere( $l ) . '</td>';
				foreach ( $juges as $j ) {
					$v = null;
					foreach ( $l['votes'] as $vote ) if ( ( $vote['juge_id'] ?? 0 ) === intval( $j->id ) ) $v = $vote;
					if ( ! $v ) { $h .= '<td class="c muted">—</td>'; continue; }
					$brut = ( ! $poom && $v['brut'] !== null && strpos( $l['cle'], 'e:' ) === 0 ) ? '<small>(' . esc_html( self::nb( $v['brut'] ) ) . ')</small>' : '';
					$h .= $poom ? '<td class="c">' . esc_html( self::nb( $v['valeur'] ) ) . '</td>'
						: '<td class="c ' . self::classe_niveau( intval( $v['valeur'] ) ) . '">' . esc_html( self::NIV_LIB[ intval( $v['valeur'] ) ] ) . $brut . '</td>';
				}
				if ( $l['statut'] === 'manquant' )    $ret = '<span class="muted">non noté</span>';
				elseif ( $l['statut'] === 'egalite' ) $ret = '<span class="rev">égalité</span>';
				elseif ( $poom )                      $ret = '<b>' . esc_html( self::nb( $l['moyenne'] ) ) . '/10</b>';
				else $ret = '<b class="' . self::classe_niveau( $l['niveau'] ) . '">' . esc_html( self::NIV_LIB[ $l['niveau'] ] ) . '</b>' . ( ! empty( $l['arbitre'] ) ? '<small>tranché par le président</small>' : '' );
				$h .= '<td class="c">' . $ret . '</td></tr>';
			}
			$h .= '</tbody></table>';
		}

		$admis = $c->decision === 'admis';
		$prop  = $r['proposition'];
		$h .= '<div class="dec ' . ( $admis ? 'ok' : 'non' ) . '">'
			. ( $admis ? 'ADMIS — ' . esc_html( $c->grade_obtenu ) : ( $c->decision === 'ajourne' ? 'AJOURNÉ' : 'Sans décision' ) )
			. ( isset( $r['moyenne'] ) ? ' · moyenne ' . esc_html( self::nb( $r['moyenne'] ) ) . '/10' : '' )
			. ( ! empty( $r['raison'] ) ? '<small>Calcul : ' . esc_html( $r['raison'] ) . '</small>' : '' )
			. ( in_array( $prop, [ 'admis', 'ajourne' ], true ) && $prop !== $c->decision ? '<small>Décision du jury différente de la proposition du calcul (' . ( $prop === 'admis' ? 'admis' : 'ajourné' ) . ').</small>' : '' )
			. ( $admis && $c->grade_obtenu !== $c->grade_vise ? '<small>Grade obtenu différent du grade visé (' . esc_html( $c->grade_vise ) . ').</small>' : '' )
			. '</div>';

		if ( $r['remarques'] ) {
			$h .= '<div class="rem"><b>Remarques des juges</b>';
			foreach ( $r['remarques'] as $m ) $h .= '<p><b>' . esc_html( $m['juge'] ) . ' :</b> ' . nl2br( esc_html( $m['texte'] ) ) . '</p>';
			$h .= '</div>';
		}

		$pres = '';
		foreach ( $juges as $j ) if ( $j->president ) $pres = $j->nom;
		$h .= '<p class="regle">' . esc_html( $this->regle_admission( $p, $poom ) ) . '<br>Validé le ' . esc_html( mysql2date( 'd/m/Y à H:i', $p->valide_at ) )
			. ( $p->valide_par ? ' par ' . esc_html( $p->valide_par ) : '' ) . '.</p>'
			. '<div class="pied"><span>Signature du président de jury' . ( $pres !== '' ? '<br><b>' . esc_html( $pres ) . '</b>' : '' ) . '</span><span class="sign"></span></div>';
		return $h . '</section>';
	}

	private static function classe_niveau( int $n ): string {
		return [ self::ACQUIS => 'ok', self::REVOIR => 'rev', self::NON => 'non' ][ $n ] ?? '';
	}

	// ══════════════════════════════════════════════════════════════════════
	// PAGE DU JUGE / ÉCRAN DE VALIDATION (hors thème)
	// ══════════════════════════════════════════════════════════════════════

	public function maybe_render_app(): void {
		$token = isset( $_GET['sp_passage'] ) ? sanitize_text_field( wp_unslash( $_GET['sp_passage'] ) ) : '';
		$admin = intval( $_GET['sp_passage_admin'] ?? 0 );
		if ( $token === '' && ! $admin ) return;

		$cfg = [ 'ajax' => admin_url( 'admin-ajax.php' ) ];
		if ( $token !== '' ) {
			if ( ! $this->juge_par_token( $token ) ) {
				status_header( 403 );
				nocache_headers();
				echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><p style="font-family:sans-serif;padding:24px">Lien de juge invalide. Demandez un nouveau lien à l\'organisateur du passage.</p>';
				exit;
			}
			$cfg['token'] = $token;
		} else {
			if ( ! is_user_logged_in() ) auth_redirect();
			if ( ! current_user_can( self::CAP ) ) wp_die( 'Accès refusé.', 'Passage de grade', [ 'response' => 403 ] );
			$cfg['passage'] = $admin;
			$cfg['nonce']   = wp_create_nonce( 'sp_passage_admin_' . $admin );
		}

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		$css = SP_CAL_PRO_URL . 'assets/css/passages-juge.css?ver=' . rawurlencode( sp_cal_asset_ver( 'assets/css/passages-juge.css' ) );
		$js  = SP_CAL_PRO_URL . 'assets/js/passages-juge.js?ver=' . rawurlencode( sp_cal_asset_ver( 'assets/js/passages-juge.js' ) );
		echo '<!doctype html><html lang="fr"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
			. '<meta name="theme-color" content="#0d0d0d"><meta name="robots" content="noindex">'
			. '<title>Passage de grade</title>'
			. '<link rel="stylesheet" href="' . esc_url( $css ) . '"></head><body>'
			. '<div id="pg-app"><p class="pg-chargement">Chargement…</p></div>'
			. '<script>window.SP_PASSAGE = ' . wp_json_encode( $cfg ) . ';</script>'
			. '<script src="' . esc_url( $js ) . '"></script>'
			. '</body></html>';
		exit;
	}

	private function juge_par_token( string $token ) {
		global $wpdb;
		if ( strlen( $token ) < 20 ) return null;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'passage_juges' ) . ' WHERE token = %s', $token ) );
	}

	// ══════════════════════════════════════════════════════════════════════
	// AJAX
	// ══════════════════════════════════════════════════════════════════════

	/**
	 * Qui appelle : un juge (jeton personnel) ou un administrateur connecté (écran de validation).
	 * @return array [ passage, juge|null, peut_valider ]
	 */
	private function contexte(): array {
		$token = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) );
		if ( $token !== '' ) {
			$juge = $this->juge_par_token( $token );
			$p    = $juge ? $this->get_passage( intval( $juge->passage_id ) ) : null;
			if ( ! $p ) wp_send_json_error( 'Lien de juge invalide.', 403 );
			return [ $p, $juge, (int) $juge->president === 1 ];
		}
		$pid = intval( $_POST['passage'] ?? 0 );
		if ( ! current_user_can( self::CAP ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ), 'sp_passage_admin_' . $pid ) ) {
			wp_send_json_error( 'Session expirée : rechargez la page.', 403 );
		}
		$p = $this->get_passage( $pid );
		if ( ! $p ) wp_send_json_error( 'Passage introuvable.', 404 );
		return [ $p, null, true ];
	}

	private static function passage_public( $p ): array {
		return [
			'id' => intval( $p->id ), 'titre' => $p->titre, 'date' => $p->date, 'date_fr' => self::date_fr( $p->date ),
			'statut' => $p->statut, 'poom_seuil' => floatval( $p->poom_seuil ), 'poom_plancher' => floatval( $p->poom_plancher ),
		];
	}

	public function ajax_data(): void {
		[ $p, $juge, $peut_valider ] = $this->contexte();
		global $wpdb;
		$cands = $this->enrichir( $this->get_candidats( intval( $p->id ) ), (string) $p->date );
		$mes   = [];
		if ( $juge && $cands ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'passage_evaluations' ) . ' WHERE juge_id = %d', intval( $juge->id ) ) );
			foreach ( $rows as $r ) {
				$mes[ intval( $r->candidat_id ) ][ $r->critere ] = $r->critere === '_remarque'
					? [ 'remarque' => (string) $r->remarque ]
					: [ 'niveau' => $r->niveau !== null ? intval( $r->niveau ) : null, 'valeur' => $r->valeur !== null ? floatval( $r->valeur ) : null ];
			}
		}
		wp_send_json_success( [
			'passage'      => self::passage_public( $p ),
			'moi'          => $juge ? [ 'id' => intval( $juge->id ), 'nom' => $juge->nom, 'president' => (int) $juge->president === 1 ] : null,
			'peut_valider' => $peut_valider,
			'candidats'    => array_map( [ __CLASS__, 'candidat_public' ], $cands ),
			'mes_evals'    => (object) $mes,
		] );
	}

	/**
	 * Enregistrement d'une évaluation (juge uniquement, passage ouvert). Une ligne par
	 * candidat × juge × critère, mise à jour sur place : renvoyer deux fois le même geste
	 * (file d'envoi hors ligne) ne change rien. Valeur vide → la ligne est effacée.
	 */
	public function ajax_noter(): void {
		[ $p, $juge ] = $this->contexte();
		if ( ! $juge ) wp_send_json_error( 'Seuls les juges notent.', 403 );
		if ( $p->statut !== 'ouvert' ) wp_send_json_error( 'La notation est fermée.', 409 );
		global $wpdb;
		$cid  = intval( $_POST['candidat'] ?? 0 );
		$crit = sanitize_text_field( wp_unslash( $_POST['critere'] ?? '' ) );
		$cand = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'passage_candidats' ) . ' WHERE id = %d AND passage_id = %d', $cid, intval( $p->id ) ) );
		if ( ! $cand ) wp_send_json_error( 'Candidat retiré du passage.', 404 );
		$te  = self::t( 'passage_evaluations' );
		$cle = [ 'candidat_id' => $cid, 'juge_id' => intval( $juge->id ), 'critere' => $crit ];

		if ( $crit === '_remarque' ) {
			$txt = sanitize_textarea_field( wp_unslash( $_POST['remarque'] ?? '' ) );
			if ( $txt === '' ) { $wpdb->delete( $te, $cle ); wp_send_json_success(); }
			$niveau = null; $valeur = null;
		} else {
			$def = null;
			foreach ( (array) json_decode( (string) $cand->criteres, true ) as $c ) if ( $c['cle'] === $crit ) $def = $c;
			if ( ! $def ) wp_send_json_error( 'Critère inconnu pour ce candidat.', 400 );
			$brut = trim( (string) wp_unslash( $_POST['valeur'] ?? '' ) );
			if ( $brut === '' ) { $wpdb->delete( $te, $cle ); wp_send_json_success(); }
			$saisie_note = $cand->mode === 'poom' || $def['type'] !== 'niveaux';
			$niveau = null; $valeur = null; $txt = null;
			if ( $saisie_note ) {
				$valeur = floatval( str_replace( ',', '.', $brut ) );
				if ( $def['type'] !== 'mesure' && ( $valeur < 0 || $valeur > 10 ) ) wp_send_json_error( 'Note entre 0 et 10.', 400 );
				if ( $valeur < 0 || $valeur > 999999 ) wp_send_json_error( 'Valeur invalide.', 400 );
			} else {
				$niveau = intval( $brut );
				if ( ! in_array( $niveau, [ self::NON, self::REVOIR, self::ACQUIS ], true ) ) wp_send_json_error( 'Niveau invalide.', 400 );
			}
		}
		// prepare() changerait null en '' (refusé par MySQL strict sur une colonne numérique) :
		// niveau et valeur sont écrits en clair, déjà convertis en nombres ci-dessus.
		$niv_sql = $niveau === null ? 'NULL' : (string) intval( $niveau );
		$val_sql = $valeur === null ? 'NULL' : number_format( (float) $valeur, 2, '.', '' );
		$ok = $wpdb->query( $wpdb->prepare(
			"INSERT INTO $te (candidat_id, juge_id, critere, niveau, valeur, remarque, updated_at) VALUES (%d, %d, %s, $niv_sql, $val_sql, %s, %s)
			 ON DUPLICATE KEY UPDATE niveau = VALUES(niveau), valeur = VALUES(valeur), remarque = VALUES(remarque), updated_at = VALUES(updated_at)",
			$cid, intval( $juge->id ), $crit, (string) $txt, current_time( 'mysql' )
		) );
		if ( $ok === false ) wp_send_json_error( 'Erreur d\'enregistrement, réessayez.', 500 );
		wp_send_json_success();
	}

	public function ajax_resultats(): void {
		[ $p, $juge, $peut_valider ] = $this->contexte();
		if ( ! $peut_valider ) wp_send_json_error( 'Réservé au président de jury.', 403 );
		wp_send_json_success( [
			'passage'   => self::passage_public( $p ),
			'candidats' => $this->resultats( $p ),
			'grades'    => $this->grades_possibles(),
			// Message lu par le candidat quand aucun juge n'a écrit ({grade} = grade obtenu).
			'messages'  => self::MESSAGES_AUTO,
			// Juge proposé pour une nouvelle remarque : celui qui ouvre l'écran (22/12/2026).
			'president_id' => $this->id_auteur( $p, $juge ),
			'juges'     => array_map( static fn( $j ) => [ 'id' => intval( $j->id ), 'nom' => $j->nom, 'president' => (int) $j->president === 1 ], $this->get_juges( intval( $p->id ) ) ),
		] );
	}

	/**
	 * Grades que le président peut donner, par catégorie du Parcours (22/12/2026) : la liste
	 * « Grade obtenu » de l'écran des résultats, pour forcer un grade sans faute d'écriture.
	 * Les Dan sont exclus (examen hors club).
	 */
	private function grades_possibles(): array {
		$out = [];
		foreach ( $this->db->get_parcours_claira() as $cat => $chaine ) {
			$out[ $cat ] = array_values( array_filter( array_map( static fn( $g ) => (string) $g['grade'], $chaine ), static fn( $g ) => ! self::est_dan( $g ) ) );
		}
		return $out;
	}

	/**
	 * Juge proposé comme auteur d'une nouvelle remarque dans l'écran des résultats (22/12/2026) :
	 * avec un lien de juge, ce juge ; ouvert depuis l'admin, le juge du passage dont l'adresse
	 * e-mail (fiche entraîneur ou adhérent) est celle du compte connecté ; sinon le président.
	 * L'écran laisse choisir un autre juge du passage.
	 */
	private function id_auteur( $p, $juge ): int {
		if ( $juge ) return intval( $juge->id );
		global $wpdb;
		$juges = $this->get_juges( intval( $p->id ) );
		$mail  = strtolower( trim( (string) wp_get_current_user()->user_email ) );
		if ( $mail !== '' ) {
			foreach ( $juges as $j ) {
				$table = $j->origine === 'entraineur' ? $this->db->table_trainers() : $this->db->table_eleves();
				$m = $wpdb->get_var( $wpdb->prepare( "SELECT email FROM $table WHERE id = %d", intval( $j->ref_id ) ) );
				if ( strtolower( trim( (string) $m ) ) === $mail ) return intval( $j->id );
			}
		}
		foreach ( $juges as $j ) if ( (int) $j->president === 1 ) return intval( $j->id );
		return 0;
	}

	/**
	 * Remarque d'un juge modifiée depuis l'écran du président (22/12/2026, demande de
	 * l'utilisateur : ajouter une explication lors d'un saut de grade). Même effet que le
	 * formulaire de l'admin (handle_remarques) : texte vide = remarque supprimée. Notation
	 * ouverte ou passage validé : les remarques sont lues par le candidat dans l'application.
	 */
	public function ajax_remarque(): void {
		[ $p, , $peut_valider ] = $this->contexte();
		if ( ! $peut_valider ) wp_send_json_error( 'Réservé au président de jury.', 403 );
		if ( $p->statut === 'preparation' ) wp_send_json_error( 'La notation n\'est pas ouverte.', 409 );
		global $wpdb;
		$pid = intval( $p->id );
		$cid = intval( $_POST['candidat'] ?? 0 );
		$jid = intval( $_POST['juge'] ?? 0 );
		$ok  = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::t( 'passage_candidats' ) . ' WHERE id = %d AND passage_id = %d', $cid, $pid ) );
		if ( ! $ok ) wp_send_json_error( 'Candidat introuvable.', 404 );
		if ( ! in_array( $jid, array_map( 'intval', array_column( $this->get_juges( $pid ), 'id' ) ), true ) ) wp_send_json_error( 'Juge introuvable.', 404 );
		$txt = sanitize_textarea_field( wp_unslash( (string) ( $_POST['texte'] ?? '' ) ) );
		$te  = self::t( 'passage_evaluations' );
		$cle = [ 'candidat_id' => $cid, 'juge_id' => $jid, 'critere' => '_remarque' ];
		if ( $txt === '' ) {
			$wpdb->delete( $te, $cle );
		} else {
			$wpdb->query( $wpdb->prepare(
				"INSERT INTO $te (candidat_id, juge_id, critere, niveau, valeur, remarque, updated_at) VALUES (%d, %d, '_remarque', NULL, NULL, %s, %s)
				 ON DUPLICATE KEY UPDATE remarque = VALUES(remarque), updated_at = VALUES(updated_at)",
				$cid, $jid, $txt, current_time( 'mysql' )
			) );
		}
		wp_send_json_success( [ 'texte' => $txt ] );
	}

	/** Le président tranche une égalité sur un critère keup (valeur vide = annuler). */
	// ══════════════════════════════════════════════════════════════════════
	// TIRAGE DES COMBATS (19/12/2026)
	// ══════════════════════════════════════════════════════════════════════
	// Décisions de l'utilisateur : chaque candidat fait 2 combats contre des grades proches
	// (assaut sans touche : ni poids, ni taille, ni âge) ; un appareil tire pour sa table, le
	// tirage est enregistré ici et lu par les autres tablettes qui ont choisi le même numéro de
	// table ; candidats = ceux cochés par le juge qui tire ; « refaire » garde les combats faits ;
	// une seule note par candidat (épreuve combat), mise après ses combats.
	// Rangement : une option par passage et par table (pas d'autoload), effacée avec le passage.

	const TABLES_MAX = 12;

	private static function cle_combats( int $pid, int $table ): string {
		return 'sp_pg_combats_' . $pid . '_' . $table;
	}

	/**
	 * Tire les combats des candidats donnés (objets avec id et rang), en tenant compte des
	 * combats déjà faits (chacun en a besoin de 2 au total).
	 *  - classement par rang de ceinture, hasard entre ceintures égales ;
	 *  - ceux qui n'ont encore rien fait : « échelle » 1-2, 1-3, 2-4, …, (n-2)-n, (n-1)-n :
	 *    2 combats chacun, jamais plus de 2 places d'écart ;
	 *  - les autres besoins (refaire après un absent) : adversaire le plus proche encore en
	 *    besoin, sinon le plus proche tout court (combat « en plus » pour lui) ;
	 *  - ordre de passage : on évite qu'un candidat enchaîne deux combats.
	 * @return array [ [ 'a' => id, 'b' => id, 'fait' => false, 'bonus' => bool ], … ]
	 */
	private static function tirage( array $cands, array $faits ): array {
		$besoin = [];
		foreach ( $cands as $c ) $besoin[ intval( $c->id ) ] = 2;
		$vu = [];
		$cle = static function ( int $a, int $b ): string { return min( $a, $b ) . '-' . max( $a, $b ); };
		foreach ( $faits as $f ) {
			foreach ( [ intval( $f['a'] ), intval( $f['b'] ) ] as $x ) if ( isset( $besoin[ $x ] ) ) $besoin[ $x ] = max( 0, $besoin[ $x ] - 1 );
			$vu[ $cle( intval( $f['a'] ), intval( $f['b'] ) ) ] = true;
		}
		$liste = array_values( $cands );
		shuffle( $liste );
		usort( $liste, static function ( $a, $b ) { return intval( $a->rang ) <=> intval( $b->rang ); } ); // tri stable : le hasard reste entre égaux
		$ids = array_map( static function ( $c ) { return intval( $c->id ); }, $liste );
		$pos = array_flip( $ids );
		$paires = [];
		$ajouter = static function ( int $a, int $b, bool $bonus ) use ( &$paires, &$besoin, &$vu, $cle ) {
			$paires[] = [ 'a' => $a, 'b' => $b, 'fait' => false, 'bonus' => $bonus ];
			$besoin[ $a ] = max( 0, $besoin[ $a ] - 1 );
			if ( ! $bonus ) $besoin[ $b ] = max( 0, $besoin[ $b ] - 1 );
			$vu[ $cle( $a, $b ) ] = true;
		};

		// Échelle sur ceux qui n'ont encore fait aucun combat.
		$g = array_values( array_filter( $ids, static function ( $id ) use ( $besoin ) { return $besoin[ $id ] === 2; } ) );
		$n = count( $g );
		if ( $n === 2 ) {
			$ajouter( $g[0], $g[1], false );
			$ajouter( $g[0], $g[1], false );
		} elseif ( $n >= 3 ) {
			$ajouter( $g[0], $g[1], false );
			for ( $i = 0; $i + 2 < $n; $i++ ) $ajouter( $g[ $i ], $g[ $i + 2 ], false );
			$ajouter( $g[ $n - 2 ], $g[ $n - 1 ], false );
		}

		// Besoins restants.
		$garde = 0;
		while ( $garde++ < 200 ) {
			$a = null;
			foreach ( $ids as $id ) if ( $besoin[ $id ] > 0 ) { $a = $id; break; }
			if ( $a === null ) break;
			$meilleur = null; $score = null; $bonus = false;
			foreach ( $ids as $id ) {
				if ( $id === $a ) continue;
				$sc = abs( $pos[ $id ] - $pos[ $a ] ) * 10 + ( isset( $vu[ $cle( $a, $id ) ] ) ? 1000 : 0 ) + ( $besoin[ $id ] > 0 ? 0 : 100000 );
				if ( $score === null || $sc < $score ) { $score = $sc; $meilleur = $id; }
			}
			if ( $meilleur === null ) break; // seul candidat : pas d'adversaire
			$bonus = $besoin[ $meilleur ] <= 0;
			$ajouter( $a, $meilleur, $bonus );
		}

		// Ordre de passage : essai glouton depuis chaque premier combat possible, on garde
		// l'ordre où le moins de candidats enchaînent deux combats.
		$depart = [];
		if ( $faits ) { $f = end( $faits ); $depart = [ intval( $f['a'] ), intval( $f['b'] ) ]; }
		$meilleur = null; $pire = null;
		for ( $d = 0; $d < count( $paires ); $d++ ) {
			$reste   = $paires;
			$ordre   = [ $reste[ $d ] ];
			$suites  = array_intersect( [ $reste[ $d ]['a'], $reste[ $d ]['b'] ], $depart ) ? 1 : 0;
			array_splice( $reste, $d, 1 );
			$dernier = [ $ordre[0]['a'], $ordre[0]['b'] ];
			while ( $reste ) {
				$choix = 0; $mieux = null;
				foreach ( $reste as $i => $p ) {
					$chev = ( in_array( $p['a'], $dernier, true ) ? 1 : 0 ) + ( in_array( $p['b'], $dernier, true ) ? 1 : 0 );
					if ( $mieux === null || $chev < $mieux ) { $mieux = $chev; $choix = $i; }
					if ( $chev === 0 ) break;
				}
				$suites += $mieux ? 1 : 0;
				$p = $reste[ $choix ];
				array_splice( $reste, $choix, 1 );
				$ordre[] = $p;
				$dernier = [ $p['a'], $p['b'] ];
			}
			if ( $pire === null || $suites < $pire ) { $pire = $suites; $meilleur = $ordre; }
			if ( $suites === 0 ) break;
		}
		return $meilleur ?: [];
	}

	/**
	 * Combats d'une table. op = lire | tirer (candidats = ids cochés, garde les combats faits)
	 * | fait (index, fait = 0/1) | effacer. Lecture toujours permise ; le reste demande la
	 * notation ouverte.
	 */
	public function ajax_combats(): void {
		[ $p, $juge ] = $this->contexte();
		$pid   = intval( $p->id );
		$table = intval( $_POST['table'] ?? 0 );
		if ( $table < 1 || $table > self::TABLES_MAX ) wp_send_json_error( 'Numéro de table invalide.', 400 );
		$op  = sanitize_key( $_POST['op'] ?? 'lire' );
		$cle = self::cle_combats( $pid, $table );
		$t   = get_option( $cle, null );
		if ( ! is_array( $t ) ) $t = null;

		if ( $op !== 'lire' ) {
			if ( $p->statut !== 'ouvert' ) wp_send_json_error( 'La notation n\'est pas ouverte.', 409 );
			if ( $op === 'tirer' ) {
				$ids = array_values( array_unique( array_filter( array_map( 'intval', explode( ',', (string) wp_unslash( $_POST['candidats'] ?? '' ) ) ) ) ) );
				$cands = array_values( array_filter( $this->enrichir( $this->get_candidats( $pid ), (string) $p->date ), static function ( $c ) use ( $ids ) {
					return in_array( intval( $c->id ), $ids, true );
				} ) );
				if ( count( $cands ) < 2 ) wp_send_json_error( 'Cochez au moins 2 candidats de votre table.', 400 );
				$faits = $t ? array_values( array_filter( (array) $t['combats'], static function ( $c ) { return ! empty( $c['fait'] ); } ) ) : [];
				$t = [
					'combats' => array_merge( $faits, self::tirage( $cands, $faits ) ),
					'par'     => $juge ? (string) $juge->nom : 'Administration',
					'le'      => current_time( 'H:i' ),
					'version' => time(),
				];
				update_option( $cle, $t, false );
			} elseif ( $op === 'fait' ) {
				$i = intval( $_POST['index'] ?? -1 );
				if ( ! $t || ! isset( $t['combats'][ $i ] ) ) wp_send_json_error( 'Tirage changé entre-temps : actualisez.', 409 );
				$t['combats'][ $i ]['fait'] = ! empty( $_POST['fait'] );
				update_option( $cle, $t, false );
			} elseif ( $op === 'effacer' ) {
				delete_option( $cle );
				$t = null;
			} else {
				wp_send_json_error( 'Action inconnue.', 400 );
			}
		}
		wp_send_json_success( [ 'table' => $table, 'tirage' => $t ] );
	}

	public function ajax_arbitrer(): void {
		[ $p, , $peut_valider ] = $this->contexte();
		if ( ! $peut_valider ) wp_send_json_error( 'Réservé au président de jury.', 403 );
		if ( $p->statut !== 'ouvert' ) wp_send_json_error( 'La notation est fermée.', 409 );
		global $wpdb;
		$cid  = intval( $_POST['candidat'] ?? 0 );
		$crit = sanitize_text_field( wp_unslash( $_POST['critere'] ?? '' ) );
		$cand = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'passage_candidats' ) . ' WHERE id = %d AND passage_id = %d', $cid, intval( $p->id ) ) );
		if ( ! $cand ) wp_send_json_error( 'Candidat introuvable.', 404 );
		$arb  = json_decode( (string) $cand->arbitrages, true ) ?: [];
		$brut = trim( (string) wp_unslash( $_POST['niveau'] ?? '' ) );
		if ( $brut === '' ) {
			unset( $arb[ $crit ] );
		} else {
			$n = intval( $brut );
			if ( ! in_array( $n, [ self::NON, self::REVOIR, self::ACQUIS ], true ) ) wp_send_json_error( 'Niveau invalide.', 400 );
			$arb[ $crit ] = $n;
		}
		$wpdb->update( self::t( 'passage_candidats' ), [ 'arbitrages' => $arb ? wp_json_encode( $arb ) : null ], [ 'id' => $cid ] );
		wp_send_json_success( [ 'candidats' => $this->resultats( $p ) ] );
	}

	/**
	 * Validation finale : une décision (admis / ajourné) par candidat, grade obtenu pour les
	 * admis (grade visé par défaut, modifiable pour un saut). Écrit le grade sur la fiche
	 * (SpCalPro_DB::save_exam_passage(), comme l'ancien module), la note de la présence à
	 * l'examen (frise de la fiche), puis verrouille le passage.
	 */
	/**
	 * Décision du président, candidat par candidat (demande de l'utilisateur du 21/12/2026) :
	 * enregistrée tout de suite sur le candidat (decision + grade obtenu), sans rien écrire sur
	 * la fiche adhérent ni dans l'historique. L'écriture se fait à la clôture (ajax_valider).
	 * decisions = { candidat_id: { decision: 'admis' | 'ajourne' | '', grade } } (un ou plusieurs).
	 */
	public function ajax_decider(): void {
		[ $p, , $peut_valider ] = $this->contexte();
		if ( ! $peut_valider ) wp_send_json_error( 'Réservé au président de jury.', 403 );
		if ( $p->statut !== 'ouvert' ) wp_send_json_error( 'Ce passage n\'est pas ouvert.', 409 );
		global $wpdb;
		$decisions = json_decode( wp_unslash( (string) ( $_POST['decisions'] ?? '' ) ), true );
		if ( ! is_array( $decisions ) || ! $decisions ) wp_send_json_error( 'Décision manquante.', 400 );
		$cands = [];
		foreach ( $this->get_candidats( intval( $p->id ) ) as $c ) $cands[ intval( $c->id ) ] = $c;
		$out = [];
		foreach ( $decisions as $cid => $d ) {
			$c = $cands[ intval( $cid ) ] ?? null;
			if ( ! $c || ! is_array( $d ) ) continue;
			$dec = (string) ( $d['decision'] ?? '' );
			if ( ! in_array( $dec, [ 'admis', 'ajourne', '' ], true ) ) continue;
			$g = $dec === 'admis' ? trim( sanitize_text_field( (string) ( $d['grade'] ?? '' ) ) ) : '';
			if ( $dec === 'admis' && $g === '' ) $g = (string) $c->grade_vise;
			if ( $dec === 'admis' && ( $g === '' || self::est_dan( $g ) ) ) {
				wp_send_json_error( 'Grade obtenu manquant ou invalide pour ' . $c->prenom . ' ' . $c->nom . '.', 400 );
			}
			// Grade forcé (22/12/2026) : il doit exister dans le Parcours de la catégorie du candidat,
			// et il est enregistré avec l'écriture du Parcours (c'est elle qui ira sur la fiche).
			$ch = $dec === 'admis' ? $this->chaine( (string) $c->categorie ) : [];
			if ( $ch && self::cle_grade( $g ) !== self::cle_grade( (string) $c->grade_vise ) ) {
				$i = self::position( $ch, $g );
				if ( $i < 0 ) wp_send_json_error( 'Grade « ' . $g . ' » absent de TKD Parcours (' . $c->categorie . ') pour ' . $c->prenom . ' ' . $c->nom . '.', 400 );
				$g = (string) $ch[ $i ]['grade'];
			}
			$wpdb->update( self::t( 'passage_candidats' ), [ 'decision' => $dec, 'grade_obtenu' => $g ], [ 'id' => intval( $c->id ) ] );
			$out[ intval( $c->id ) ] = [ 'decision' => $dec, 'grade_obtenu' => $g ];
		}
		wp_send_json_success( [ 'decisions' => $out ] );
	}

	/**
	 * Clôture du passage : reprend les décisions déjà enregistrées (ajax_decider), exige une
	 * décision pour chaque candidat, puis écrit le grade des admis sur leur fiche et l'historique
	 * des examens, et verrouille le passage.
	 */
	public function ajax_valider(): void {
		[ $p, $juge, $peut_valider ] = $this->contexte();
		if ( ! $peut_valider ) wp_send_json_error( 'Réservé au président de jury.', 403 );
		if ( $p->statut !== 'ouvert' ) wp_send_json_error( 'Ce passage n\'est pas ouvert à la validation.', 409 );
		global $wpdb;

		$cands = $this->get_candidats( intval( $p->id ) );
		$sans  = array_filter( $cands, static fn( $c ) => ! in_array( $c->decision, [ 'admis', 'ajourne' ], true ) );
		if ( $sans ) wp_send_json_error( count( $sans ) . ' candidat(s) sans décision : le passage ne peut pas être clos.', 400 );
		foreach ( $cands as $c ) {
			if ( $c->decision === 'admis' && ( trim( (string) $c->grade_obtenu ) === '' || self::est_dan( (string) $c->grade_obtenu ) ) ) {
				wp_send_json_error( 'Grade obtenu manquant ou invalide pour ' . $c->prenom . ' ' . $c->nom . '.', 400 );
			}
		}

		$tpe = $this->db->table_presences_eleves();
		foreach ( $cands as $c ) {
			$admis = $c->decision === 'admis';
			$g     = $admis ? trim( (string) $c->grade_obtenu ) : '';
			$this->db->save_exam_passage( intval( $p->event_id ), intval( $c->eleve_id ), $admis ? 1 : 0, $g );
			if ( $admis && $p->event_id ) {
				$wpdb->query( $wpdb->prepare(
					"INSERT INTO $tpe (event_id, eleve_id, present, note) VALUES (%d, %d, 1, %s) ON DUPLICATE KEY UPDATE present = 1, note = VALUES(note)",
					intval( $p->event_id ), intval( $c->eleve_id ), $g
				) );
				do_action( 'sp_cal_passage_grade_valide', intval( $c->eleve_id ), (string) $c->grade_actuel, $g, intval( $p->id ) );
			}
		}
		$par = $juge ? $juge->nom : wp_get_current_user()->display_name;
		$wpdb->update( self::t( 'passages' ), [ 'statut' => 'valide', 'valide_at' => current_time( 'mysql' ), 'valide_par' => (string) $par ], [ 'id' => intval( $p->id ) ] );
		$p = $this->get_passage( intval( $p->id ) );
		wp_send_json_success( [ 'passage' => self::passage_public( $p ), 'candidats' => $this->resultats( $p ) ] );
	}

	// ══════════════════════════════════════════════════════════════════════
	// PRÉVENIR LES CANDIDATS DE LEUR RÉSULTAT (21/12/2026)
	// Bouton du président après la validation, jamais d'envoi automatique. Un e-mail par
	// candidat (parent + élève pour un mineur, sans doublon), points à revoir compris, lien
	// personnel vers l'appli ; remarques des juges laissées dans l'appli. Option
	// sp_pg_prevenus_<passage> : [ candidat_id => 'Y-m-d H:i:s' ] (pas d'autoload).
	// ══════════════════════════════════════════════════════════════════════

	private static function cle_prevenus( int $pid ): string { return 'sp_pg_prevenus_' . $pid; }

	/** Points « à revoir » d'un résultat calculé (même règle que la carte de l'appli). */
	private static function points_a_revoir( array $res, bool $poom, $p ): array {
		$out = [];
		foreach ( $res['criteres'] ?? [] as $l ) {
			if ( $poom && isset( $l['moyenne'] ) ) {
				if ( $l['moyenne'] < floatval( $p->poom_seuil ) ) $out[] = $l['libelle'];
			} elseif ( isset( $l['niveau'] ) && $l['niveau'] !== self::ACQUIS ) {
				$out[] = $l['libelle'];
			}
		}
		return $out;
	}

	/** Lien personnel vers l'application (page [sp_cal_app]), comme SpCalPro_Token::get_app_url(). */
	private function lien_app( string $token ): string {
		static $page = false;
		if ( $token === '' ) return '';
		if ( $page === false ) {
			global $wpdb;
			$page = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_status='publish' AND post_type='page' AND post_content LIKE '%sp_cal_app%' LIMIT 1" );
		}
		return $page ? add_query_arg( 'token', rawurlencode( $token ), trailingslashit( get_permalink( $page ) ) ) : '';
	}

	/** Adresses d'un candidat : mineur (ou âge inconnu) → parent puis élève ; majeur → élève, sinon parent. */
	private static function adresses( $el, ?int $age ): array {
		$mineur = $age === null || $age < 18;
		$brut   = $mineur ? [ $el->email_parent ?? '', $el->email ?? '' ] : [ $el->email ?? '' ];
		$out = [];
		foreach ( $brut as $a ) {
			$a = strtolower( trim( (string) $a ) );
			if ( $a !== '' && is_email( $a ) && ! in_array( $a, $out, true ) ) $out[] = $a;
		}
		if ( ! $out && ! $mineur ) {
			$a = strtolower( trim( (string) ( $el->email_parent ?? '' ) ) );
			if ( $a !== '' && is_email( $a ) ) $out[] = $a;
		}
		return $out;
	}

	/** Adresse masquée pour l'écran du président (« m…@gmail.com »). */
	private static function masquer( string $a ): string {
		$at = strpos( $a, '@' );
		return $at === false ? '…' : mb_substr( $a, 0, 1 ) . '…' . substr( $a, $at );
	}

	/** Candidats d'un passage validé, avec destinataires, points à revoir et date d'envoi. */
	private function liste_prevenir( $p ): array {
		global $wpdb;
		$prev  = get_option( self::cle_prevenus( intval( $p->id ) ), [] );
		$prev  = is_array( $prev ) ? $prev : [];
		$cands = $this->get_candidats( intval( $p->id ) );
		if ( ! $cands ) return [];
		$ids = implode( ',', array_unique( array_map( 'intval', array_column( $cands, 'eleve_id' ) ) ) );
		$els = [];
		foreach ( $wpdb->get_results( 'SELECT * FROM ' . $this->db->table_eleves() . " WHERE id IN ($ids)" ) as $el ) $els[ intval( $el->id ) ] = $el;
		$evals = [];
		$cids  = implode( ',', array_map( 'intval', array_column( $cands, 'id' ) ) );
		foreach ( $wpdb->get_results( 'SELECT * FROM ' . self::t( 'passage_evaluations' ) . " WHERE candidat_id IN ($cids)" ) as $ev ) {
			$ev->juge_id = intval( $ev->juge_id );
			$evals[ intval( $ev->candidat_id ) ][] = $ev;
		}
		$out = [];
		foreach ( $cands as $c ) {
			if ( ! in_array( $c->decision, [ 'admis', 'ajourne' ], true ) ) continue;
			$el  = $els[ intval( $c->eleve_id ) ] ?? null;
			$age = $el ? self::age_a( $el, (string) $p->date ) : null;
			$res = $this->resultat_candidat( $c, $evals[ intval( $c->id ) ] ?? [], $p, [] );
			$out[] = [
				'id'       => intval( $c->id ),
				'prenom'   => (string) $c->prenom,
				'nom'      => (string) $c->nom,
				'decision' => $c->decision,
				'grade'    => $c->decision === 'admis' ? (string) $c->grade_obtenu : (string) $c->grade_vise,
				'revoir'   => self::points_a_revoir( $res, $c->mode === 'poom', $p ),
				'dests'    => $el ? self::adresses( $el, $age ) : [],
				'lien'     => $el ? $this->lien_app( (string) ( $el->token ?? '' ) ) : '',
				'prevenu'  => isset( $prev[ intval( $c->id ) ] ) ? mysql2date( 'd/m/Y à H:i', $prev[ intval( $c->id ) ] ) : '',
			];
		}
		return $out;
	}

	/** [ sujet, corps HTML ] de l'e-mail d'un candidat. */
	private static function mail_resultat( array $c, $p ): array {
		$club  = get_option( 'blogname', 'Club' );
		$date  = mb_strtolower( self::date_fr( $p->date ) );
		$qui   = $c['prenom'] . ' ' . mb_strtoupper( $c['nom'] );
		// E-mail neutre (22/12/2026, choix de l'utilisateur) : il annonce seulement que les résultats
		// sont disponibles ; résultat, points à revoir et remarques des juges se lisent dans
		// l'application (habitude de l'espace adhérent, remarques corrigeables après l'envoi).
		$sujet = '[' . $club . '] Résultats du passage de grade du ' . $date;
		$b  = '<!DOCTYPE html><html><body style="font-family:sans-serif;background:#f8fafc;margin:0;padding:20px;">';
		$b .= '<table width="600" cellpadding="0" cellspacing="0" style="background:#fff;border-radius:12px;overflow:hidden;margin:0 auto;box-shadow:0 2px 8px rgba(0,0,0,.08);">';
		$b .= '<tr><td style="background:#111;padding:24px 32px;"><h1 style="margin:0;font-size:20px;color:#fff;">' . esc_html( $club ) . '</h1>';
		$b .= '<p style="margin:4px 0 0;font-size:13px;color:rgba(255,255,255,.5);">Résultats du passage de grade du ' . esc_html( $date ) . '</p></td></tr>';
		$b .= '<tr><td style="padding:32px;color:#374151;font-size:15px;line-height:1.6;">';
		$b .= '<p style="margin:0 0 16px;">Bonjour,</p>';
		$b .= '<p style="margin:0 0 16px;">Les résultats du passage de grade du ' . esc_html( $date ) . ' sont disponibles.</p>';
		if ( $c['lien'] ) {
			$b .= '<p style="margin:0 0 18px;">Connectez-vous à votre espace pour consulter le résultat de <strong>' . esc_html( $qui ) . '</strong>, les points à travailler et les remarques des juges :</p>'
				. '<p style="margin:0 0 18px;"><a href="' . esc_url( $c['lien'] ) . '" style="display:inline-block;background:#0f70b7;color:#fff;text-decoration:none;padding:14px 24px;border-radius:8px;font-weight:600;font-size:16px;">Voir mon résultat</a></p>';
		} else {
			$b .= '<p style="margin:0 0 18px;">Connectez-vous à votre espace dans l\'application du club pour consulter le résultat de <strong>' . esc_html( $qui ) . '</strong>, les points à travailler et les remarques des juges (onglet Carte, « Dernier passage de grade »).</p>';
		}
		$b .= '<p style="color:#6b7280;font-size:13px;margin-top:20px;">À bientôt sur le tatami ! 🥋</p></td></tr>';
		$b .= '<tr><td style="background:#f8fafc;padding:16px 32px;text-align:center;border-top:1px solid #e2e8f0;"><p style="margin:0;font-size:12px;color:#94a3b8;">' . esc_html( $club ) . ' · Passages de grade</p></td></tr></table></body></html>';
		return [ $sujet, $b ];
	}

	/** Version texte courte d'un e-mail, pour l'aperçu de l'écran du président. */
	private static function apercu_mail( array $c, $p ): array {
		[ $sujet, $corps ] = self::mail_resultat( $c, $p );
		$txt = preg_replace( '/\s+/', ' ', wp_strip_all_tags( str_replace( [ '</h1>', '</div>', '</p>', '</li>' ], "\n", preg_replace( '#<head.*?</head>#s', '', $corps ) ) ) );
		return [ 'sujet' => $sujet, 'texte' => trim( $txt ) ];
	}

	public function ajax_prevenir(): void {
		[ $p, , $peut_valider ] = $this->contexte();
		if ( ! $peut_valider ) wp_send_json_error( 'Réservé au président de jury.', 403 );
		if ( $p->statut !== 'valide' ) wp_send_json_error( 'Le passage doit d\'abord être validé.', 409 );
		$pid   = intval( $p->id );
		$liste = $this->liste_prevenir( $p );
		$op    = sanitize_key( wp_unslash( $_POST['op'] ?? 'apercu' ) );
		$bilan = null;

		if ( $op === 'envoyer' ) {
			$ids = array_values( array_unique( array_filter( array_map( 'intval', explode( ',', (string) wp_unslash( $_POST['candidats'] ?? '' ) ) ) ) ) );
			if ( ! $ids ) wp_send_json_error( 'Aucun candidat choisi.', 400 );
			$envois = [];
			$par_dest = [];
			foreach ( $liste as $c ) {
				if ( ! in_array( $c['id'], $ids, true ) || ! $c['dests'] ) continue;
				[ $sujet, $corps ] = self::mail_resultat( $c, $p );
				foreach ( $c['dests'] as $d ) {
					$envois[] = [ $d, $sujet, $corps, [ 'Content-Type: text/html; charset=UTF-8' ] ];
					$par_dest[ $d ][] = $c['id'];
				}
			}
			if ( ! $envois ) wp_send_json_error( 'Aucune adresse e-mail pour les candidats choisis.', 400 );
			$r = class_exists( 'SP_Cal_Mail_Queue' ) ? SP_Cal_Mail_Queue::envoyer_lot( $envois, 'Résultats passage du ' . mb_strtolower( self::date_fr( $p->date ) ) ) : [ 'envoyes' => 0, 'en_file' => 0, 'echecs' => [ '*' => 'File d\'envoi absente' ] ];
			// « Prévenu » si au moins une adresse du candidat est partie ou en file.
			$rates = [];
			foreach ( array_keys( $r['echecs'] ?? [] ) as $d ) foreach ( $par_dest[ $d ] ?? [] as $cid ) $rates[ $cid ] = ( $rates[ $cid ] ?? 0 ) + 1;
			$prev = get_option( self::cle_prevenus( $pid ), [] );
			$prev = is_array( $prev ) ? $prev : [];
			$ok = 0;
			foreach ( $liste as $c ) {
				if ( ! in_array( $c['id'], $ids, true ) || ! $c['dests'] ) continue;
				if ( ( $rates[ $c['id'] ] ?? 0 ) >= count( $c['dests'] ) ) continue;
				$prev[ $c['id'] ] = current_time( 'mysql' );
				$ok++;
			}
			update_option( self::cle_prevenus( $pid ), $prev, false );
			$bilan = [ 'candidats' => $ok, 'envoyes' => intval( $r['envoyes'] ?? 0 ), 'en_file' => intval( $r['en_file'] ?? 0 ), 'echecs' => count( $r['echecs'] ?? [] ),
				'erreur' => $r['echecs'] ? (string) reset( $r['echecs'] ) : '' ];
			$liste = $this->liste_prevenir( $p );
		}

		$exemples = $liste ? [ 'tous' => self::apercu_mail( $liste[0], $p ) ] : []; // même message pour tous (22/12/2026)
		wp_send_json_success( [
			'candidats' => array_map( static function ( $c ) {
				return [ 'id' => $c['id'], 'prenom' => $c['prenom'], 'nom' => $c['nom'], 'decision' => $c['decision'], 'grade' => $c['grade'],
					'revoir' => $c['revoir'], 'dests' => array_map( [ __CLASS__, 'masquer' ], $c['dests'] ), 'prevenu' => $c['prevenu'] ];
			}, $liste ),
			'exemples'  => $exemples,
			'bilan'     => $bilan,
		] );
	}
}
