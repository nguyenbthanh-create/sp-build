<?php
/**
 * Photobooth du club (14/12/2026).
 *
 * Sert le photobooth de Noël à l'adresse {site}/photobooth/, réservée au bureau
 * (même droit que la page Adhérents). La page est le fichier autonome
 * assets/photobooth/photobooth.html (Tailwind, polices, jsPDF et logo intégrés) :
 * elle n'appelle aucun service extérieur. Un service worker la garde en mémoire
 * pour qu'elle s'ouvre aussi sans Internet, et un manifeste la rend installable
 * comme une application (icône sur le bureau du PC).
 *
 * Les photos restent sur le PC qui a servi (IndexedDB du navigateur). Seule exception
 * (19/12/2026) : « ✉ Envoyer » sous une photo l'envoie au site, qui l'expédie par e-mail
 * à l'adresse tapée puis efface le fichier (rien n'est gardé, ni la photo ni l'adresse).
 * Une seule adresse par envoi (décision de l'utilisateur du 19/12/2026 : limiter les envois
 * du site, et RGPD : la page ne mémorise aucune adresse). Hors connexion, l'envoi attend sur le PC et part au retour du réseau.
 *
 * Envoi (admin-ajax, connexion bureau obligatoire) :
 *   sp_photobooth_jeton   donne un nonce frais (la page, gardée hors ligne, n'en a pas de valide)
 *   sp_photobooth_mail    photo (JPEG ≤ 8 Mo) + 1 adresse → un e-mail
 *
 * Adresses servies avant WordPress (pas de règle de réécriture, pas de page en base) :
 *   /photobooth/                       la page (connexion obligatoire)
 *   /photobooth/sw.js                  le service worker (portée /photobooth/)
 *   /photobooth/manifest.webmanifest   le manifeste
 */

defined( 'ABSPATH' ) || exit;

class SP_Cal_Photobooth {

	const CAP     = SP_Cal_Roles::CAP_GESTION_ADHESIONS;
	const PAGE    = 'sp-cal-photobooth';
	const DOSSIER = 'assets/photobooth/';

	private static $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) self::$instance = new self();
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', [ $this, 'maybe_servir' ], 1 );
		add_action( 'admin_menu', [ $this, 'register_menu' ], 21 );
		add_action( 'wp_ajax_sp_photobooth_jeton', [ $this, 'ajax_jeton' ] );
		add_action( 'wp_ajax_sp_photobooth_mail', [ $this, 'ajax_mail' ] );
	}

	/** Chemin de base du site (« / » ou « /sous-dossier/ »). */
	private static function base(): string {
		$p = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		return $p === '' ? '/' : trailingslashit( $p );
	}

	public static function url(): string {
		return home_url( '/photobooth/' );
	}

	private static function peut(): bool {
		return current_user_can( self::CAP ) || current_user_can( 'manage_options' );
	}

	/** Version du fichier : change à chaque dépôt, ce qui met à jour le service worker. */
	private static function version(): string {
		$f = SP_CAL_PRO_PATH . self::DOSSIER . 'photobooth.html';
		return is_file( $f ) ? (string) filemtime( $f ) . '-' . (string) filesize( $f ) : '0';
	}

	public function maybe_servir(): void {
		$chemin = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
		$racine = self::base() . 'photobooth';
		if ( strpos( $chemin, $racine ) !== 0 ) return;
		$reste = substr( $chemin, strlen( $racine ) );
		if ( $reste === '' ) {
			wp_safe_redirect( self::url(), 301 );
			exit;
		}
		switch ( $reste ) {
			case '/':
				$this->servir_page();
				break;
			case '/sw.js':
				$this->servir_sw();
				break;
			case '/manifest.webmanifest':
				$this->servir_manifeste();
				break;
			default:
				return; // laisse WordPress répondre (404)
		}
		exit;
	}

	private function servir_page(): void {
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) define( 'DONOTCACHEPAGE', true );
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( self::url() ) );
			exit;
		}
		if ( ! self::peut() ) {
			status_header( 403 );
			header( 'Content-Type: text/html; charset=utf-8' );
			echo '<!DOCTYPE html><meta charset="utf-8"><title>Photobooth</title><p style="font:16px sans-serif;margin:40px">Le photobooth est réservé au bureau du club.</p>';
			return;
		}
		$f = SP_CAL_PRO_PATH . self::DOSSIER . 'photobooth.html';
		$html = is_file( $f ) ? (string) file_get_contents( $f ) : '';
		if ( $html === '' ) {
			status_header( 500 );
			echo 'Fichier du photobooth absent.';
			return;
		}
		$base  = self::base() . 'photobooth/';
		$icone = SP_CAL_PRO_URL . self::DOSSIER . 'icone-192.png';
		$tete  = '<link rel="manifest" href="' . esc_attr( $base . 'manifest.webmanifest' ) . '">'
			. '<meta name="theme-color" content="#7f1d1d">'
			. '<link rel="icon" type="image/png" href="' . esc_url( $icone ) . '">'
			. '<link rel="apple-touch-icon" href="' . esc_url( $icone ) . '">'
			. '<script>if("serviceWorker" in navigator){addEventListener("load",function(){navigator.serviceWorker.register(' . wp_json_encode( $base . 'sw.js' ) . ',{scope:' . wp_json_encode( $base ) . '}).catch(function(){});});}</script>';
		$pos = stripos( $html, '</head>' );
		$html = $pos === false ? $tete . $html : substr( $html, 0, $pos ) . $tete . substr( $html, $pos );
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Photobooth: 1' ); // repère pour le service worker : seule la vraie page est gardée
		echo $html; // fichier du plugin, servi tel quel
	}

	private function servir_sw(): void {
		status_header( 200 );
		header( 'Content-Type: application/javascript; charset=utf-8' );
		header( 'Cache-Control: no-cache' );
		header( 'X-Robots-Tag: noindex' );
		$page  = self::base() . 'photobooth/';
		$cache = 'photobooth-' . self::version();
		echo '/* Photobooth du club : garde la page pour l\'ouvrir sans Internet. */
const CACHE = ' . wp_json_encode( $cache ) . ';
const PAGE = ' . wp_json_encode( $page ) . ';
const MANIFESTE = PAGE + "manifest.webmanifest";
self.addEventListener("install", () => self.skipWaiting());
self.addEventListener("activate", (e) => {
  e.waitUntil(caches.keys()
    .then((ks) => Promise.all(ks.filter((k) => k.startsWith("photobooth-") && k !== CACHE).map((k) => caches.delete(k))))
    .then(() => self.clients.claim()));
});
function garder(cle, r) {
  if (r && r.ok && !r.redirected && r.type === "basic") {
    const copie = r.clone();
    caches.open(CACHE).then((c) => c.put(cle, copie));
  }
  return r;
}
async function reseauPuisMemoire(req, cle, attendre) {
  const enMemoire = await caches.match(cle);
  const reseau = fetch(req).then((r) => {
    if (cle !== PAGE || (r.headers.get("X-Photobooth") === "1")) garder(cle, r);
    return r;
  });
  if (!enMemoire) return reseau;
  // Réseau lent (Wi-Fi de la salle) : la copie en mémoire au bout de quelques secondes.
  const delai = new Promise((ok) => setTimeout(() => ok(enMemoire), attendre));
  return Promise.race([reseau.catch(() => enMemoire), delai]);
}
self.addEventListener("fetch", (e) => {
  const req = e.request;
  if (req.method !== "GET") return;
  const u = new URL(req.url);
  if (u.origin !== self.location.origin) return;
  if (u.pathname === PAGE && req.mode === "navigate") {
    e.respondWith(reseauPuisMemoire(req, PAGE, 4000).catch(() => new Response(
      "<!DOCTYPE html><meta charset=utf-8><title>Photobooth</title><p style=\"font:16px sans-serif;margin:40px\">Pas de connexion. Ouvrez le photobooth une première fois avec Internet pour qu\'il marche ensuite sans.</p>",
      { status: 503, headers: { "Content-Type": "text/html; charset=utf-8" } })));
  } else if (u.pathname === MANIFESTE) {
    e.respondWith(reseauPuisMemoire(req, MANIFESTE, 3000));
  }
});
';
	}

	private function servir_manifeste(): void {
		status_header( 200 );
		header( 'Content-Type: application/manifest+json; charset=utf-8' );
		header( 'Cache-Control: no-cache' );
		$base = self::base() . 'photobooth/';
		$ic   = SP_CAL_PRO_URL . self::DOSSIER;
		echo wp_json_encode( [
			'name'             => 'Photobooth Taekwondo Claira',
			'short_name'       => 'Photobooth',
			'description'      => 'Photobooth des fêtes du club : photos avec titre et logo, album PDF.',
			'lang'             => 'fr',
			'start_url'        => $base,
			'scope'            => $base,
			'id'               => $base,
			'display'          => 'standalone',
			'background_color' => '#020617',
			'theme_color'      => '#7f1d1d',
			'icons'            => [
				[ 'src' => $ic . 'icone-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any' ],
				[ 'src' => $ic . 'icone-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any' ],
			],
		], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	// ══════════════════════════════════════════════════════════════
	// ENVOI D'UNE PHOTO PAR E-MAIL (19/12/2026)
	// ══════════════════════════════════════════════════════════════

	const MAX_DEST  = 1; // une seule adresse par envoi
	const MAX_OCTETS = 8388608; // 8 Mo

	public function ajax_jeton(): void {
		if ( ! self::peut() ) wp_send_json_error( [ 'code' => 'droit', 'msg' => 'Réservé au bureau : reconnectez-vous.' ], 403 );
		wp_send_json_success( [ 'nonce' => wp_create_nonce( 'sp_photobooth_mail' ) ] );
	}

	public function ajax_mail(): void {
		if ( ! self::peut() ) wp_send_json_error( [ 'code' => 'droit', 'msg' => 'Réservé au bureau : reconnectez-vous.' ], 403 );
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ), 'sp_photobooth_mail' ) ) {
			wp_send_json_error( [ 'code' => 'nonce', 'msg' => 'Session expirée.' ], 403 );
		}

		// Adresses : séparées par virgule, point-virgule ou espace ; doublons retirés.
		$brut  = preg_split( '/[\s,;]+/', (string) wp_unslash( $_POST['destinataires'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY );
		$dests = [];
		foreach ( $brut as $a ) {
			$a = sanitize_email( $a );
			if ( $a === '' || ! is_email( $a ) ) wp_send_json_error( [ 'code' => 'adresse', 'msg' => 'Adresse e-mail invalide.' ], 400 );
			$dests[ strtolower( $a ) ] = $a;
		}
		$dests = array_values( $dests );
		if ( ! $dests ) wp_send_json_error( [ 'code' => 'adresse', 'msg' => 'Aucune adresse.' ], 400 );
		if ( count( $dests ) > self::MAX_DEST ) wp_send_json_error( [ 'code' => 'adresse', 'msg' => 'Une seule adresse par envoi.' ], 400 );

		// Plafond du site (Brevo) : tous les e-mails du jour sont comptés par la file d'envoi.
		if ( class_exists( 'SP_Cal_Mail_Queue' ) && SP_Cal_Mail_Queue::envoyes_aujourdhui() + count( $dests ) > SP_Cal_Mail_Queue::quota_jour() ) {
			wp_send_json_error( [ 'code' => 'quota', 'msg' => 'Plafond d\'e-mails du jour atteint : l\'envoi repartira demain.' ], 429 );
		}

		$fic = $_FILES['photo'] ?? null;
		if ( ! $fic || ! empty( $fic['error'] ) || ! is_uploaded_file( $fic['tmp_name'] ) ) wp_send_json_error( [ 'code' => 'photo', 'msg' => 'Photo non reçue.' ], 400 );
		if ( $fic['size'] > self::MAX_OCTETS ) wp_send_json_error( [ 'code' => 'photo', 'msg' => 'Photo trop lourde.' ], 400 );
		$info = @getimagesize( $fic['tmp_name'] );
		if ( ! $info || ( $info[2] ?? 0 ) !== IMAGETYPE_JPEG ) wp_send_json_error( [ 'code' => 'photo', 'msg' => 'La photo doit être un JPEG.' ], 400 );

		$nom = sanitize_file_name( (string) wp_unslash( $_POST['nom'] ?? '' ) );
		if ( ! preg_match( '/\.jpe?g$/i', $nom ) ) $nom = 'photo-claira.jpg';
		$titre = trim( wp_strip_all_tags( (string) wp_unslash( $_POST['titre'] ?? '' ) ) );
		$titre = mb_substr( preg_replace( '/\s+/', ' ', $titre ), 0, 90 );

		// Copie au bon nom dans un dossier temporaire propre à cet envoi, effacé ensuite.
		$dossier = trailingslashit( get_temp_dir() ) . 'sp-photobooth-' . wp_generate_password( 12, false );
		if ( ! wp_mkdir_p( $dossier ) ) wp_send_json_error( [ 'code' => 'serveur', 'msg' => 'Dossier temporaire indisponible.' ], 500 );
		$chemin = $dossier . '/' . $nom;
		if ( ! @move_uploaded_file( $fic['tmp_name'], $chemin ) ) { @rmdir( $dossier ); wp_send_json_error( [ 'code' => 'serveur', 'msg' => 'Photo non enregistrée.' ], 500 ); }

		$club  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$sujet = '📸 Votre photo' . ( $titre !== '' ? ' — ' . $titre : '' );
		$corps = "Bonjour,\n\nVoici votre photo prise au photobooth du " . $club . ( $titre !== '' ? ' (' . $titre . ')' : '' ) . ".\nElle est en pièce jointe.\n\nMerci et à bientôt !\n" . $club . "\n";

		$ok = 0; $echecs = [];
		foreach ( $dests as $a ) { // un e-mail par adresse : personne ne voit les autres destinataires
			if ( wp_mail( $a, $sujet, $corps, [ 'Content-Type: text/plain; charset=UTF-8' ], [ $chemin ] ) ) $ok++;
			else $echecs[] = $a;
		}
		@unlink( $chemin );
		@rmdir( $dossier );

		if ( ! $ok ) wp_send_json_error( [ 'code' => 'envoi', 'msg' => 'Le site n\'a pas pu envoyer l\'e-mail.' ], 500 );
		wp_send_json_success( [ 'envoyes' => $ok, 'echecs' => $echecs ] );
	}

	// ══════════════════════════════════════════════════════════════
	// ADMINISTRATION : une page qui donne le lien et le mode d'emploi
	// ══════════════════════════════════════════════════════════════

	public function register_menu(): void {
		add_submenu_page( 'sp-cal-pro', 'Photobooth', '📸 Photobooth', self::CAP, self::PAGE, [ $this, 'render_page' ] );
	}

	public function render_page(): void {
		if ( ! self::peut() ) wp_die( 'Accès refusé.' );
		$url = self::url();
		echo '<div class="wrap"><h1>📸 Photobooth</h1>';
		echo '<div style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:14px 18px;margin:14px 0;max-width:820px">';
		echo '<p><a class="button button-primary button-hero" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">Ouvrir le photobooth</a></p>';
		echo '<p>Adresse : <code>' . esc_html( $url ) . '</code> (réservée au bureau, connexion demandée).</p>';
		echo '<h2>Avant la fête, avec Internet</h2><ol>';
		echo '<li>Sur le PC du photobooth, ouvrez l\'adresse dans <strong>Chrome ou Edge</strong> et connectez-vous.</li>';
		echo '<li>Pour l\'installer comme une application : icône <strong>« Installer »</strong> à droite de la barre d\'adresse (ou menu ⋮ → « Caster, enregistrer et partager » → « Installer la page en tant qu\'application »). Une icône « Photobooth » arrive sur le bureau.</li>';
		echo '<li>Autorisez la caméra quand le navigateur le demande.</li></ol>';
		echo '<h2>Le jour de la fête</h2><ul style="list-style:disc;margin-left:20px">';
		echo '<li>Le photobooth s\'ouvre <strong>même sans Internet</strong>, sur ce PC, s\'il a été ouvert une fois avant.</li>';
		echo '<li>Les photos restent <strong>sur le PC</strong>. Pensez à « Tout télécharger » ou à l\'album PDF en fin de soirée.</li>';
		echo '<li><strong>« ✉ Envoyer »</strong> sous la photo qui vient d\'être prise (ou dans la galerie) : tapez une adresse, elle reçoit un e-mail avec la photo (une seule adresse par envoi, aucune adresse n\'est gardée). Sans Internet, l\'envoi attend sur le PC et part tout seul au retour de la connexion (le PC doit rester connecté au site). Rien n\'est gardé sur le site.</li>';
		echo '<li>Les photos d\'enfants ne se diffusent qu\'avec l\'accord des parents.</li></ul>';
		echo '</div></div>';
	}
}
