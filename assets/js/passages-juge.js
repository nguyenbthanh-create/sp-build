/**
 * Passages de grade — page du juge et écran de validation (class-passages.php).
 *
 * Juge (lien personnel ?sp_passage=JETON) : liste des candidats → une fiche par candidat,
 * un bloc par critère (keup : Acquis / À revoir / Non acquis ; Poom : note sur 10 ; mesure :
 * chiffre relevé). Chaque geste est enregistré tout de suite à l'écran puis envoyé au serveur
 * par une file d'attente, une requête à la fois et dans l'ordre (même principe que « Mes
 * dispos ») ; la file et les données sont gardées sur le téléphone : sans réseau, la saisie
 * continue et repart d'elle-même au retour de la connexion.
 *
 * Président (ou admin, ?sp_passage_admin=ID) : onglet Résultats. Les verdicts viennent du
 * serveur (une seule fonction de calcul, SP_Cal_Passages::resultat_candidat()) ; cette page
 * n'en calcule aucun.
 */
(function () {
	'use strict';

	var CFG  = window.SP_PASSAGE || {};
	var CLE  = 'sp_pg_' + (CFG.token || ('admin' + CFG.passage)) + '_';
	var root = document.getElementById('pg-app');

	var NIV = [
		{ v: 2, lib: 'Acquis',     cls: 'ok' },
		{ v: 1, lib: 'À revoir',   cls: 'rev' },
		{ v: 0, lib: 'Non acquis', cls: 'non' }
	];
	var NIV_LIB = { 2: 'Acquis', 1: 'À revoir', 0: 'Non acquis' };

	var S = {
		data: null, erreur: '',
		vue: 'liste', idx: 0, cat: '', recherche: '',
		sel: {}, // candidats cochés par ce juge (« devant ma table »), gardés sur l'appareil
		tri: 'nom', // 'nom' | 'ceinture' (19/12/2026), gardé sur l'appareil
		resCat: '', resRecherche: '', // filtres de l'onglet Résultats (président)
		couleurs: {}, // couleurs de ceinture choisies (plusieurs à la fois), gardées sur l'appareil (21/12/2026)
		chronoCfg: false,
		table: 0, tirage: null, tirCharge: false, tirOcc: false, depuisCombats: false, // tirage des combats (19/12/2026)
		res: null, resErreur: '', resChargement: false, ouverts: {}, decisions: {}, remOuvertes: {},
		file: [], envoi: false, horsLigne: false, toast: '',
		prev: null, prevSel: {}, prevCharge: false, prevEnvoi: false // « Prévenir les candidats » (21/12/2026)
	};

	// ─── Stockage local (peut être indisponible : navigation privée) ───────────
	function lire(k) { try { return JSON.parse(localStorage.getItem(CLE + k)); } catch (e) { return null; } }
	function ecrire(k, v) { try { localStorage.setItem(CLE + k, JSON.stringify(v)); } catch (e) {} }

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	/** Âge le jour du passage (21/12/2026), '' si inconnu. */
	function age(c) { return c.age == null ? '' : ' <span class="pg-age">' + c.age + ' an' + (c.age > 1 ? 's' : '') + '</span>'; }
	function nb(v) { return (Math.round(v * 100) / 100).toString().replace('.', ','); }

	// ─── Serveur ────────────────────────────────────────────────────────────────
	function post(action, params) {
		var body = new URLSearchParams();
		body.append('action', 'sp_passage_' + action);
		if (CFG.token) body.append('token', CFG.token);
		else { body.append('passage', CFG.passage); body.append('nonce', CFG.nonce); }
		Object.keys(params || {}).forEach(function (k) { body.append(k, params[k] == null ? '' : params[k]); });
		return fetch(CFG.ajax, {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString()
		}).then(function (r) {
			return r.json().catch(function () { return { success: false, data: 'Réponse inattendue du serveur (' + r.status + ').' }; });
		}).then(function (j) {
			return { ok: !!j.success, data: j.data, reseau: false };
		}).catch(function () {
			return { ok: false, data: 'Pas de connexion.', reseau: true };
		});
	}

	function charger() {
		return post('data').then(function (r) {
			if (r.ok) {
				S.data = r.data; S.horsLigne = false; S.erreur = '';
				S.file.forEach(appliquer); // gestes pas encore envoyés : toujours prioritaires à l'écran
				ecrire('d', S.data);
			} else if (r.reseau) {
				var c = lire('d');
				if (c) { S.data = c; S.horsLigne = true; S.file.forEach(appliquer); }
				else S.erreur = 'Pas de connexion, et ce téléphone n\'a pas encore chargé le passage. Réessayez avec du réseau.';
			} else {
				S.erreur = r.data || 'Erreur de chargement.';
			}
			rendre();
		});
	}

	// ─── Évaluations du juge ───────────────────────────────────────────────────
	function mesEvals(cid) {
		var m = S.data.mes_evals;
		if (Array.isArray(m)) m = S.data.mes_evals = {};
		return m[cid] || (m[cid] = {});
	}

	function appliquer(op) {
		var ev = mesEvals(op.candidat);
		if (op.critere === '_remarque') {
			if (op.remarque) ev._remarque = { remarque: op.remarque }; else delete ev._remarque;
		} else if (op.valeur === '' || op.valeur == null) {
			delete ev[op.critere];
		} else {
			ev[op.critere] = op.mode === 'niveau' ? { niveau: +op.valeur, valeur: null } : { niveau: null, valeur: +op.valeur };
		}
	}

	function noter(op) {
		appliquer(op);
		// Un geste plus récent sur le même critère remplace celui qui attend encore.
		S.file = S.file.filter(function (o, i) { return i === 0 && S.envoi ? true : !(o.candidat === op.candidat && o.critere === op.critere); });
		S.file.push(op);
		ecrire('f', S.file);
		ecrire('d', S.data);
		vider();
	}

	function vider() {
		if (S.envoi || !S.file.length) { majSync(); return; }
		S.envoi = true; majSync();
		var op = S.file[0];
		var params = { candidat: op.candidat, critere: op.critere };
		if (op.critere === '_remarque') params.remarque = op.remarque || ''; else params.valeur = op.valeur;
		post('noter', params).then(function (r) {
			S.envoi = false;
			if (r.reseau) { S.horsLigne = true; majSync(); return; } // on retentera
			S.file.shift(); ecrire('f', S.file);
			S.horsLigne = false;
			if (!r.ok) { afficherToast('⚠️ ' + (r.data || 'Note refusée')); charger(); }
			vider();
		});
	}

	window.addEventListener('online', vider);
	setInterval(vider, 15000);

	// ─── Affichage ──────────────────────────────────────────────────────────────
	var COUL = { blanche: '#f8fafc', blanc: '#f8fafc', jaune: '#facc15', orange: '#fb923c', verte: '#22c55e', vert: '#22c55e',
		violette: '#8b5cf6', bleue: '#3b82f6', bleu: '#3b82f6', rouge: '#ef4444', noire: '#111111', noir: '#111111' };

	function ceinture(grade) {
		if (!grade) return '<span class="pg-belt pg-belt-vide">—</span>';
		var g = grade.toLowerCase(), cols = [];
		if (/poom/.test(g)) cols = [COUL.rouge, COUL.noire];
		else if (/\bdan\b/.test(g)) cols = [COUL.noire];
		else g.replace(/\*/g, '').split(/[\s\/]+/).forEach(function (m) { if (COUL[m]) cols.push(COUL[m]); });
		if (!cols.length) cols = ['#475569'];
		var fond = cols.length > 1 ? 'linear-gradient(90deg,' + cols[0] + ' 50%,' + cols[1] + ' 50%)' : cols[0];
		return '<span class="pg-belt"><i style="background:' + fond + '"></i>' + esc(grade) + '</span>';
	}

	function lecture() { return !S.data.moi || S.data.passage.statut !== 'ouvert'; }

	function noteMode(c, crit) { return c.mode === 'poom' || crit.type !== 'niveaux'; }

	function progres(c) {
		var ev = mesEvals(c.id), n = 0;
		c.criteres.forEach(function (k) { if (ev[k.cle]) n++; });
		return n;
	}

	function rendre() {
		if (S.erreur && !S.data) { root.innerHTML = '<div class="pg-erreur">' + esc(S.erreur) + '</div>'; return; }
		if (!S.data) { root.innerHTML = '<p class="pg-chargement">Chargement…</p>'; return; }
		if (!S.data.moi) S.vue = 'resultats';
		var p = S.data.passage, html = '';

		html += '<header class="pg-top' + (S.vue === 'fiche' ? ' pg-top-libre' : '') + '"><div class="pg-top-txt"><div class="pg-titre">' + esc(p.titre) + '</div>'
			+ '<div class="pg-sous">' + esc(p.date_fr) + (S.data.moi ? ' · ' + esc(S.data.moi.nom) + (S.data.moi.president ? ' · président' : '') : ' · administration') + '</div></div>'
			+ '<div id="pg-sync" class="pg-sync"></div></header>';

		if (S.data.moi && S.data.peut_valider) {
			html += '<nav class="pg-onglets"><button data-act="vue" data-v="liste" class="' + (S.vue !== 'resultats' ? 'on' : '') + '">Noter</button>'
				+ '<button data-act="vue" data-v="resultats" class="' + (S.vue === 'resultats' ? 'on' : '') + '">Résultats</button></nav>';
		}
		if (p.statut === 'preparation') html += '<div class="pg-bandeau">⏸ La notation n\'est pas encore ouverte (ou a été suspendue) par l\'organisateur.</div>';
		if (p.statut === 'valide') html += '<div class="pg-bandeau pg-bandeau-ok">✅ Passage validé : les notes ne sont plus modifiables.</div>';

		if (S.vue === 'resultats') html += vueResultats();
		else if (S.vue === 'fiche') html += vueFiche();
		else if (S.vue === 'combats') html += vueCombats();
		else html += vueListe();

		html += '<div id="pg-toast" class="pg-toast' + (S.toast ? ' on' : '') + '">' + esc(S.toast) + '</div>';
		root.innerHTML = html;
		majSync();
	}

	function majSync() {
		var el = document.getElementById('pg-sync');
		if (!el) return;
		var n = S.file.length;
		if (S.horsLigne) { el.className = 'pg-sync warn'; el.textContent = n ? '📴 ' + n + ' en attente' : '📴 Hors ligne'; }
		else if (n) { el.className = 'pg-sync wait'; el.textContent = '⏳ ' + n; }
		else { el.className = 'pg-sync ok'; el.textContent = '✓ À jour'; }
	}

	var toastTimer = null;
	function afficherToast(t) {
		S.toast = t;
		var el = document.getElementById('pg-toast');
		if (el) { el.textContent = t; el.className = 'pg-toast on'; }
		clearTimeout(toastTimer);
		toastTimer = setTimeout(function () { S.toast = ''; var e = document.getElementById('pg-toast'); if (e) e.className = 'pg-toast'; }, 3500);
	}

	// ─── Liste des candidats ────────────────────────────────────────────────────
	// Sans accents ni ordre (10/12/2026).
	function spN(s){return String(s||'').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'').replace(/[-'\u2019]/g,' ');}function spTrouve(t,q){var m=spN(q).split(/\s+/),x=spN(t);for(var i=0;i<m.length;i++){if(m[i]&&x.indexOf(m[i])===-1)return false;}return true;}
	// Sélection (18/12/2026) : le juge coche les candidats qui passent devant sa table ;
	// le filtre « Ma sélection » (S.cat === '*sel') limite la liste et ◀ ▶ à ceux-là.
	function nbSel() {
		return S.data.candidats.filter(function (c) { return S.sel[c.id]; }).length;
	}
	function sauverSel() { ecrire('sel', S.sel); }
	function candidatsFiltres() {
		var q = S.recherche.trim();
		if (S.cat === '*sel') return trier(S.data.candidats.filter(function (c) { return S.sel[c.id]; }));
		var coul = couleursActives();
		return trier(S.data.candidats.filter(function (c) {
			if (S.cat && c.categorie !== S.cat) return false;
			if (coul && !coul[cleCouleur(c.grade_actuel)]) return false;
			return !q || spTrouve(c.prenom + ' ' + c.nom, q);
		}));
	}

	// ─── Filtre par couleurs de ceinture (21/12/2026) ──────────────────────────
	// Plusieurs tables pour une même catégorie : chaque table prend quelques couleurs
	// (blanches, jaunes et jaune/orange…). Couleur = grade actuel sans numéro ni étoiles.
	function cleCouleur(g) {
		g = String(g || '').toLowerCase();
		if (!g.trim()) return 'sans grade';
		if (/poom/.test(g)) return g.replace(/\*/g, '').trim();
		if (/\bdan\b/.test(g)) return 'noire';
		return g.replace(/\*/g, '').replace(/\(.*?\)/g, '').replace(/^\s*\d+\s*(e\s*r|er|ère|re|ème|eme|e)?\b/, '').replace(/ceinture|keup/g, '').replace(/\s+/g, ' ').trim() || 'sans grade';
	}
	/** Couleurs présentes dans la catégorie affichée, dans l'ordre des ceintures : [ [cle, grade exemple], … ]. */
	function couleursPresentes() {
		var vues = {}, l = [];
		S.data.candidats.filter(function (c) { return !S.cat || c.categorie === S.cat; }).slice().sort(function (a, b) {
			return ordreCat(a) - ordreCat(b) || (a.rang - b.rang);
		}).forEach(function (c) { var k = cleCouleur(c.grade_actuel); if (!vues[k]) { vues[k] = 1; l.push([k, c.grade_actuel]); } });
		return l;
	}
	/** Couleurs choisies encore présentes, ou null (toutes). */
	function couleursActives() {
		if (S.cat === '*sel') return null;
		var pres = {}, act = {}, n = 0;
		couleursPresentes().forEach(function (x) { pres[x[0]] = 1; });
		Object.keys(S.couleurs).forEach(function (k) { if (pres[k]) { act[k] = 1; n++; } });
		return n ? act : null;
	}
	function chipsCouleurs() {
		var l = couleursPresentes();
		if (l.length < 2) return '';
		var act = couleursActives();
		var html = '<div class="pg-chips pg-chips-coul"><span class="pg-chips-tit">Ceintures :</span><button data-act="coul" data-v="" class="' + (!act ? 'on' : '') + '">Toutes</button>';
		l.forEach(function (x) {
			html += '<button data-act="coul" data-v="' + esc(x[0]) + '" class="' + (act && act[x[0]] ? 'on' : '') + '">' + ceinture(x[1]).replace(esc(x[1]), esc(x[0].charAt(0).toUpperCase() + x[0].slice(1))) + '</button>';
		});
		return html + '</div>';
	}

	// Tri par couleur de ceinture (19/12/2026) : catégorie, puis rang de la ceinture actuelle
	// dans le Parcours (rang fourni par le serveur), puis nom (ordre d'arrivée du serveur).
	var ORDRE_CAT = { 'Baby': 0, 'Enfant': 1, 'Ado/adulte': 2 };
	function ordreCat(c) { return ORDRE_CAT.hasOwnProperty(c.categorie) ? ORDRE_CAT[c.categorie] : 9; }
	function trier(l) {
		if (S.tri !== 'ceinture') return l;
		return l.map(function (c, i) { return [c, i]; }).sort(function (a, b) {
			return (ordreCat(a[0]) - ordreCat(b[0])) || ((a[0].rang == null ? -1 : a[0].rang) - (b[0].rang == null ? -1 : b[0].rang)) || (a[1] - b[1]);
		}).map(function (x) { return x[0]; });
	}
	function boutonsTri() {
		return '<div class="pg-tri"><span>Trier :</span>'
			+ '<button data-act="tri" data-v="nom" class="' + (S.tri !== 'ceinture' ? 'on' : '') + '">Nom</button>'
			+ '<button data-act="tri" data-v="ceinture" class="' + (S.tri === 'ceinture' ? 'on' : '') + '">Ceinture</button></div>';
	}
	/** Titre de groupe quand la liste est triée par ceinture (catégorie + ceinture actuelle). */
	function groupe(c, prec) {
		if (S.tri !== 'ceinture') return '';
		var k = c.categorie + '|' + (c.grade_actuel || '');
		if (prec && k === prec.categorie + '|' + (prec.grade_actuel || '')) return '';
		return '<li class="pg-groupe">' + ceinture(c.grade_actuel || 'Sans grade') + (c.categorie ? ' <small>' + esc(c.categorie) + '</small>' : '') + '</li>';
	}

	// Petite photo de la fiche adhérent (19/12/2026), initiales sinon.
	function photo(c, cls) {
		if (c.photo) return '<span class="pg-photo ' + cls + '"><img src="' + esc(c.photo) + '" alt="" loading="lazy" style="' + esc(c.photo_style || 'object-fit:cover') + '"></span>';
		var ini = (String(c.prenom || '').charAt(0) + String(c.nom || '').charAt(0)).toUpperCase();
		return '<span class="pg-photo pg-photo-ini ' + cls + '">' + esc(ini) + '</span>';
	}

	function vueListe() {
		var cands = S.data.candidats;
		if (!cands.length) return '<p class="pg-vide">Aucun candidat dans ce passage.</p>';
		var cats = [];
		cands.forEach(function (c) { if (c.categorie && cats.indexOf(c.categorie) === -1) cats.push(c.categorie); });
		var ns = nbSel(), enSel = S.cat === '*sel';
		if (enSel && !ns) S.cat = enSel = '';
		var html = '<div class="pg-filtres">';
		if (cats.length > 1 || ns) {
			html += '<div class="pg-chips"><button data-act="cat" data-v="" class="' + (!S.cat ? 'on' : '') + '">Tous</button>';
			if (cats.length > 1) cats.forEach(function (k) { html += '<button data-act="cat" data-v="' + esc(k) + '" class="' + (S.cat === k ? 'on' : '') + '">' + esc(k) + '</button>'; });
			if (ns) html += '<button data-act="cat" data-v="*sel" class="pg-chip-sel' + (enSel ? ' on' : '') + '">☑ Ma sélection (' + ns + ')</button>';
			html += '</div>';
		}
		if (!enSel) html += chipsCouleurs();
		if (!enSel) html += '<input type="search" id="pg-recherche" placeholder="Rechercher…" value="' + esc(S.recherche) + '">';
		html += boutonsTri();
		if (S.data.moi && aDesCombats()) html += '<button data-act="vue" data-v="combats" class="pg-btn pg-btn-combats">🥊 Combats de ma table' + (S.table ? ' (table ' + S.table + ')' : '') + '</button>';
		var vis = candidatsFiltres(), tousCoches = vis.length && vis.every(function (c) { return S.sel[c.id]; });
		html += '<div class="pg-sel-barre">'
			+ (ns ? '<button data-act="noter-sel" class="pg-btn">▶ Noter la sélection (' + ns + ')</button>' : '<span class="pg-aide">Cochez les candidats qui passent devant votre table.</span>')
			+ '<span class="pg-sel-outils">'
			+ (!enSel && vis.length && !tousCoches ? '<button data-act="cocher-vis" class="pg-lien">Cocher les ' + vis.length + ' affichés</button>' : '')
			+ (ns ? '<button data-act="decocher-tout" class="pg-lien">Tout décocher</button>' : '')
			+ '</span></div>';
		html += '</div><ul class="pg-liste">';
		vis.forEach(function (c, i) {
			var n = progres(c), t = c.criteres.length, coche = !!S.sel[c.id];
			html += groupe(c, vis[i - 1]);
			html += '<li class="' + (coche ? 'sel' : '') + '"><button data-act="cocher" data-id="' + c.id + '" class="pg-case" role="checkbox" aria-checked="' + coche + '" aria-label="Cocher ' + esc(c.prenom + ' ' + c.nom) + '">' + (coche ? '☑' : '☐') + '</button>'
				+ '<button data-act="ouvrir" data-id="' + c.id + '" class="pg-ligne">'
				+ photo(c, '')
				+ '<span class="pg-nom">' + esc(c.prenom) + ' ' + esc(c.nom.toUpperCase()) + age(c) + (c.alerte_age ? ' <span class="pg-alerte-mini">⚠</span>' : '') + '</span>'
				+ '<span class="pg-grades">' + ceinture(c.grade_actuel) + ' → ' + ceinture(c.grade_vise) + '</span>'
				+ '<span class="pg-prog' + (t && n === t ? ' fini' : '') + '">' + (S.data.moi ? n + '/' + t : '') + '</span>'
				+ '</button></li>';
		});
		return html + '</ul>';
	}

	// ─── Fiche d'un candidat ────────────────────────────────────────────────────
	function vueFiche() {
		var liste = candidatsFiltres();
		if (!liste.length) { S.vue = 'liste'; return vueListe(); }
		if (S.idx >= liste.length) S.idx = liste.length - 1;
		var c = liste[S.idx], ev = mesEvals(c.id), ro = lecture();
		var html = '<div class="pg-fiche">'
			// Barre collée en haut de l'écran (19/12/2026) : le retour à la liste reste toujours à portée.
			+ '<div class="pg-nav"><button data-act="prec" ' + (S.idx === 0 ? 'disabled' : '') + ' aria-label="Candidat précédent">◀</button>'
			+ (S.depuisCombats ? '<button data-act="vue" data-v="combats" class="pg-nav-liste">🥊 Retour aux combats</button>' : '<button data-act="vue" data-v="liste" class="pg-nav-liste">☰ Retour à la liste <small>' + (S.cat === '*sel' ? 'Ma sélection · ' : '') + (S.idx + 1) + '/' + liste.length + '</small></button>')
			+ '<button data-act="suiv" ' + (S.idx >= liste.length - 1 ? 'disabled' : '') + '>▶</button></div>'
			+ '<div class="pg-cand-tete">' + photo(c, 'pg-photo-xl') + '<h2 class="pg-cand">' + esc(c.prenom) + ' ' + esc(c.nom.toUpperCase()) + age(c) + '</h2></div>'
			+ '<div class="pg-grades pg-grades-xl">' + ceinture(c.grade_actuel) + ' → ' + ceinture(c.grade_vise)
			+ (c.mode === 'poom' ? ' <span class="pg-tag">notes /10</span>' : '') + '</div>';
		if (c.alerte_age) html += '<div class="pg-alerte">⚠ Trop jeune de ' + c.alerte_age + ' an' + (c.alerte_age > 1 ? 's' : '') + ' pour ce grade (âge conseillé du Parcours).</div>';
		if (!c.criteres.length) html += '<div class="pg-bandeau">Aucun critère : le grade visé n\'est pas dans TKD Parcours et aucune épreuve transverse ne s\'applique.</div>';

		c.criteres.forEach(function (k) {
			var e = ev[k.cle];
			html += '<section class="pg-crit"><div class="pg-crit-lib"><strong>' + esc(k.libelle) + '</strong>'
				+ (k.detail ? '<span>' + esc(k.detail) + '</span>' : '') + '</div>';
			if (/combat/i.test(k.libelle)) html += chronoHtml();
			if (k.type === 'mesure') {
				var mv = e && e.valeur != null ? e.valeur : '';
				html += '<div class="pg-mesure"><input type="number" inputmode="decimal" min="0" step="any" data-act="mesure" data-crit="' + esc(k.cle) + '" value="' + esc(mv) + '"' + (ro ? ' disabled' : '') + '>'
					+ '<span>' + esc(k.unite || '') + '</span></div>'
					+ (k.seuil_acquis != null ? '<div class="pg-aide">' + (c.mode === 'poom' ? nb(k.seuil_acquis) + ' ' + esc(k.unite) + ' = 10/10' : 'Acquis ≥ ' + nb(k.seuil_acquis) + (k.seuil_revoir != null ? ' · à revoir ≥ ' + nb(k.seuil_revoir) : '')) + '</div>' : '');
			} else if (noteMode(c, k)) {
				var nv = e && e.valeur != null ? e.valeur : null;
				html += '<div class="pg-note"><button data-act="note" data-crit="' + esc(k.cle) + '" data-d="-0.5"' + (ro ? ' disabled' : '') + '>−</button>'
					+ '<span class="pg-note-val">' + (nv == null ? '—' : nb(nv)) + '<small>/10</small></span>'
					+ '<button data-act="note" data-crit="' + esc(k.cle) + '" data-d="0.5"' + (ro ? ' disabled' : '') + '>+</button>'
					// Toujours présent (masqué sans note) : son apparition ne doit pas décaler le « + ».
					+ '<button class="pg-effacer" data-act="effacer" data-crit="' + esc(k.cle) + '"' + (nv == null || ro ? ' disabled style="visibility:hidden"' : '') + ' aria-label="Effacer la note">✕</button></div>';
			} else {
				var cur = e && e.niveau != null ? e.niveau : null;
				html += '<div class="pg-niv">';
				NIV.forEach(function (n) {
					html += '<button data-act="niv" data-crit="' + esc(k.cle) + '" data-v="' + n.v + '" class="' + n.cls + (cur === n.v ? ' on' : '') + '"' + (ro ? ' disabled' : '') + '>' + n.lib + '</button>';
				});
				html += '</div>';
			}
			html += '</section>';
		});

		var rem = ev._remarque ? ev._remarque.remarque : '';
		html += '<section class="pg-crit"><div class="pg-crit-lib"><strong>Remarque</strong><span>Facultatif — transmise à l\'élève avec son résultat</span></div>'
			+ '<textarea id="pg-remarque" rows="3"' + (ro ? ' disabled' : '') + ' placeholder="Points forts, points à travailler…">' + esc(rem) + '</textarea></section>';

		html += '<div class="pg-bas"><span id="pg-resume">' + resume(c) + '</span>'
			+ (S.idx < liste.length - 1 ? '<button data-act="suiv" class="pg-btn">Candidat suivant →</button>' : '<button data-act="vue" data-v="liste" class="pg-btn">Retour à la liste</button>') + '</div>';
		return html + '</div>';
	}

	/** Récapitulatif des notes de CE juge (pas un verdict : le verdict est calculé côté serveur). */
	function resume(c) {
		var ev = mesEvals(c.id), restant = 0, compte = { 2: 0, 1: 0, 0: 0 }, notes = [];
		c.criteres.forEach(function (k) {
			var e = ev[k.cle];
			if (!e) { restant++; return; }
			if (e.niveau != null) compte[e.niveau]++;
			else if (e.valeur != null && k.type !== 'mesure') notes.push(e.valeur);
		});
		var t = [];
		if (c.mode === 'poom') { if (notes.length) t.push('moyenne de vos notes ' + nb(notes.reduce(function (a, b) { return a + b; }, 0) / notes.length) + '/10'); }
		else {
			if (compte[2]) t.push(compte[2] + ' acquis');
			if (compte[1]) t.push(compte[1] + ' à revoir');
			if (compte[0]) t.push(compte[0] + ' non acquis');
		}
		if (restant) t.push(restant + ' à noter');
		return t.length ? 'Vos notes : ' + t.join(' · ') : '';
	}

	// ─── Chronomètre de combat (19/12/2026) ─────────────────────────────────────
	// Affiché dans toute épreuve dont le nom contient « combat ». Réglages (durée d'un round,
	// nombre de rounds, repos) gardés sur l'appareil pour tous les passages. Compte à rebours,
	// bip et vibration à chaque fin de round et de repos. Indépendant du candidat affiché :
	// changer de fiche ne l'arrête pas.
	var CH_CLE = 'sp_pg_chrono';
	var CH = { duree: 90, rounds: 1, repos: 30, phase: 'pret', round: 1, restant: 90000, fin: 0, marche: false };
	(function () {
		try {
			var c = JSON.parse(localStorage.getItem(CH_CLE)) || {};
			if (c.duree) CH.duree = c.duree; if (c.rounds) CH.rounds = c.rounds; if (c.repos != null) CH.repos = c.repos;
		} catch (e) {}
		CH.restant = CH.duree * 1000;
	})();
	var CH_BORNES = { duree: [15, 600, 15], rounds: [1, 5, 1], repos: [0, 300, 15] };
	var chTimer = null, audio = null;

	function mmss(ms) {
		var s = Math.max(0, Math.ceil(ms / 1000));
		return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
	}
	function chPhaseLib() {
		if (CH.phase === 'fini') return 'Terminé';
		if (CH.phase === 'repos') return 'Repos';
		return CH.rounds > 1 ? 'Round ' + CH.round + '/' + CH.rounds : 'Combat';
	}
	function chronoHtml() {
		var cfg = '';
		if (S.chronoCfg) {
			cfg = '<div class="pg-ch-cfg">' + [['duree', 'Durée d\'un round', mmss(CH.duree * 1000)], ['rounds', 'Rounds', CH.rounds], ['repos', 'Repos entre rounds', mmss(CH.repos * 1000)]].map(function (l) {
				return '<div class="pg-ch-reg"><span>' + l[1] + '</span><button data-act="ch-reg" data-k="' + l[0] + '" data-d="-1" aria-label="Moins">−</button><b>' + l[2] + '</b><button data-act="ch-reg" data-k="' + l[0] + '" data-d="1" aria-label="Plus">+</button></div>';
			}).join('') + '</div>';
		}
		return '<div id="pg-chrono" class="pg-chrono ' + CH.phase + (CH.marche ? ' marche' : '') + '">'
			+ '<div class="pg-ch-haut"><span id="pg-ch-ph" class="pg-ch-ph">⏱ ' + chPhaseLib() + '</span>'
			+ '<span id="pg-ch-t" class="pg-ch-t">' + mmss(CH.restant) + '</span></div>'
			+ '<div class="pg-ch-btns">'
			+ (CH.phase === 'fini' ? '' : '<button data-act="ch-go" class="pg-ch-go">' + (CH.marche ? '⏸ Pause' : (CH.phase === 'pret' && CH.restant === CH.duree * 1000 ? '▶ Démarrer' : '▶ Reprendre')) + '</button>')
			+ '<button data-act="ch-raz">↺ Remise à zéro</button>'
			+ '<button data-act="ch-cfg" class="' + (S.chronoCfg ? 'on' : '') + '" aria-label="Réglages du chronomètre">⚙</button></div>'
			+ cfg + '</div>';
	}
	function chMaj(complet) {
		var el = document.getElementById('pg-chrono');
		if (!el) return;
		if (complet) { el.outerHTML = chronoHtml(); return; }
		var t = document.getElementById('pg-ch-t');
		if (t) t.textContent = mmss(CH.restant);
	}
	function bip(long) {
		try {
			if (!audio) return;
			var o = audio.createOscillator(), g = audio.createGain();
			o.frequency.value = long ? 660 : 880; o.connect(g); g.connect(audio.destination);
			g.gain.setValueAtTime(0.35, audio.currentTime);
			o.start(); o.stop(audio.currentTime + (long ? 1.2 : 0.4));
		} catch (e) {}
		try { if (navigator.vibrate) navigator.vibrate(long ? [400, 150, 400] : 300); } catch (e) {}
	}
	function chTick() {
		if (!CH.marche) return;
		CH.restant = CH.fin - Date.now();
		if (CH.restant > 0) { chMaj(false); return; }
		// Fin d'une phase
		if (CH.phase !== 'repos' && CH.round < CH.rounds) {
			bip(false);
			if (CH.repos > 0) { CH.phase = 'repos'; CH.restant = CH.repos * 1000; }
			else { CH.round++; CH.restant = CH.duree * 1000; }
			CH.fin = Date.now() + CH.restant;
		} else if (CH.phase === 'repos') {
			bip(false);
			CH.phase = 'combat'; CH.round++; CH.restant = CH.duree * 1000; CH.fin = Date.now() + CH.restant;
		} else {
			bip(true);
			CH.phase = 'fini'; CH.marche = false; CH.restant = 0;
			clearInterval(chTimer); chTimer = null;
		}
		chMaj(true);
	}
	function chRaz() {
		CH.marche = false; CH.phase = 'pret'; CH.round = 1; CH.restant = CH.duree * 1000;
		clearInterval(chTimer); chTimer = null;
	}
	function chAction(act, b) {
		if (act === 'ch-go') {
			if (!audio) { try { audio = new (window.AudioContext || window.webkitAudioContext)(); } catch (e) {} }
			if (audio && audio.state === 'suspended') { try { audio.resume(); } catch (e) {} }
			if (CH.marche) { CH.marche = false; CH.restant = CH.fin - Date.now(); clearInterval(chTimer); chTimer = null; }
			else {
				if (CH.phase === 'pret') CH.phase = 'combat';
				CH.marche = true; CH.fin = Date.now() + CH.restant;
				clearInterval(chTimer); chTimer = setInterval(chTick, 200);
			}
		} else if (act === 'ch-raz') chRaz();
		else if (act === 'ch-cfg') S.chronoCfg = !S.chronoCfg;
		else if (act === 'ch-reg') {
			var k = b.getAttribute('data-k'), bo = CH_BORNES[k];
			CH[k] = Math.max(bo[0], Math.min(bo[1], CH[k] + bo[2] * +b.getAttribute('data-d')));
			try { localStorage.setItem(CH_CLE, JSON.stringify({ duree: CH.duree, rounds: CH.rounds, repos: CH.repos })); } catch (e) {}
			if (!CH.marche) chRaz();
		}
		chMaj(true);
	}

	// ─── Tirage des combats (19/12/2026) ────────────────────────────────────────
	// Chaque juge choisit son numéro de table (gardé sur l'appareil). Un appareil tire les
	// combats de ses candidats cochés ; le tirage est enregistré sur le site (un par table) et
	// relu toutes les 15 s par les autres tablettes de la même table. Le calcul (2 combats par
	// candidat, grades proches, pas deux combats de suite) est fait par le serveur.
	var NB_TABLES = 8;

	function aDesCombats() {
		return S.data.candidats.some(function (c) { return c.criteres.some(function (k) { return /combat/i.test(k.libelle); }); });
	}
	function candParId(id) {
		for (var i = 0; i < S.data.candidats.length; i++) if (S.data.candidats[i].id === +id) return S.data.candidats[i];
		return null;
	}

	function combats(op, params) {
		if (!S.table || S.tirOcc) return Promise.resolve();
		S.tirOcc = true;
		var p = params || {}; p.table = S.table; p.op = op;
		return post('combats', p).then(function (r) {
			S.tirOcc = false;
			if (r.ok) {
				var avant = S.tirCharge ? JSON.stringify(S.tirage) : '';
				S.tirage = r.data.tirage; S.tirCharge = true;
				if (op !== 'lire' || avant !== JSON.stringify(S.tirage)) { if (S.vue === 'combats') rendre(); }
			} else if (op !== 'lire' || !S.tirCharge) {
				S.tirCharge = true;
				afficherToast('⚠️ ' + (r.reseau ? 'Pas de connexion : le tirage a besoin du réseau.' : (r.data || 'Erreur')));
				if (S.vue === 'combats') rendre();
			}
		});
	}
	setInterval(function () { if (S.vue === 'combats' && S.table) combats('lire'); }, 15000);

	/** Nombre de combats faits par candidat dans ce tirage, et nombre prévu. */
	function comptes() {
		var faits = {}, prevus = {};
		(S.tirage ? S.tirage.combats : []).forEach(function (cb) {
			[cb.a, cb.b].forEach(function (x) { prevus[x] = (prevus[x] || 0) + 1; if (cb.fait) faits[x] = (faits[x] || 0) + 1; });
		});
		return { faits: faits, prevus: prevus };
	}

	function combattant(id, cpt, grand) {
		var c = candParId(id);
		if (!c) return '<span class="pg-cb-nom">Candidat retiré</span>';
		var fini = cpt.prevus[id] && cpt.faits[id] >= cpt.prevus[id];
		return '<button data-act="cb-noter" data-id="' + c.id + '" class="pg-cb-c' + (grand ? ' grand' : '') + '">' + photo(c, grand ? 'pg-photo-xl' : '')
			+ '<span class="pg-cb-txt"><span class="pg-cb-nom">' + esc(c.prenom) + ' ' + esc(c.nom.toUpperCase()) + age(c) + '</span>'
			+ '<span class="pg-grades">' + ceinture(c.grade_actuel) + '</span>'
			+ '<span class="pg-cb-etat' + (fini ? ' fini' : '') + '">' + (fini ? '✏️ Combats finis : à noter' : (cpt.faits[id] || 0) + '/' + (cpt.prevus[id] || 0) + ' combat' + ((cpt.prevus[id] || 0) > 1 ? 's' : '')) + '</span></span></button>';
	}

	/** Nom cliquable dans la liste des combats (ouvre la fiche pour noter), ✏️ quand ses combats sont finis. */
	function nomCombat(id, cpt) {
		var c = candParId(id);
		if (!c) return '?';
		var fini = cpt.prevus[id] && cpt.faits[id] >= cpt.prevus[id];
		return '<button data-act="cb-noter" data-id="' + c.id + '" class="pg-cb-lien' + (fini ? ' fini' : '') + '">' + (fini ? '✏️ ' : '') + esc(c.prenom) + ' ' + esc(c.nom.toUpperCase()) + '</button>';
	}

	function vueCombats() {
		var html = '<div class="pg-nav"><button data-act="vue" data-v="liste" class="pg-nav-liste">☰ Retour à la liste</button></div>';
		html += '<h2 class="pg-cand">🥊 Combats</h2><div class="pg-tables"><span>Ma table :</span>';
		for (var t = 1; t <= NB_TABLES; t++) html += '<button data-act="cb-table" data-v="' + t + '" class="' + (S.table === t ? 'on' : '') + '">' + t + '</button>';
		html += '</div>';
		if (!S.table) return html + '<p class="pg-aide">Choisissez le numéro de votre table : les juges d\'une même table choisissent le même numéro et voient les mêmes combats.</p>';
		if (!S.tirCharge) return html + '<p class="pg-chargement">Chargement des combats…</p>';
		var ns = nbSel(), ouvert = S.data.passage.statut === 'ouvert';
		if (!S.tirage) {
			html += '<div class="pg-crit"><p>Aucun tirage pour la table ' + S.table + '.</p>'
				+ (ouvert ? '<button data-act="cb-tirer" class="pg-btn pg-btn-xl"' + (ns < 2 ? ' disabled' : '') + '>🎲 Tirer les combats de ma sélection (' + ns + ')</button>'
					+ '<p class="pg-aide">' + (ns < 2 ? 'Cochez d\'abord, dans la liste, les candidats de votre table (au moins 2).' : 'Un seul appareil tire pour la table. Chacun fera 2 combats contre des grades proches.') + '</p>'
					: '<p class="pg-aide">La notation n\'est pas ouverte.</p>')
				+ '</div>';
			return html;
		}
		var cbs = S.tirage.combats, cpt = comptes(), nFaits = cbs.filter(function (x) { return x.fait; }).length;
		var cour = -1;
		for (var i = 0; i < cbs.length; i++) if (!cbs[i].fait) { cour = i; break; }
		html += '<p class="pg-aide">Tiré par ' + esc(S.tirage.par) + ' à ' + esc(S.tirage.le) + ' · ' + nFaits + '/' + cbs.length + ' combats faits.</p>';
		if (cour >= 0) {
			var c = cbs[cour];
			html += '<div class="pg-cb-cour"><div class="pg-cb-num">Combat ' + (cour + 1) + ' / ' + cbs.length + (c.bonus ? ' <small>(combat en plus pour le second)</small>' : '') + '</div>'
				+ '<div class="pg-cb-duel">' + combattant(c.a, cpt, true) + '<span class="pg-cb-vs">contre</span>' + combattant(c.b, cpt, true) + '</div>'
				+ chronoHtml()
				+ (ouvert ? '<button data-act="cb-fait" data-i="' + cour + '" data-v="1" class="pg-btn pg-btn-xl">✓ Combat fait → suivant</button>' : '')
				+ '</div>';
		} else {
			html += '<div class="pg-bandeau pg-bandeau-ok">✅ Tous les combats de la table sont faits. Pensez à noter l\'épreuve de combat de chaque candidat.</div>';
		}
		html += '<ol class="pg-cb-liste">';
		cbs.forEach(function (x, j) {
			html += '<li class="' + (x.fait ? 'fait' : '') + (j === cour ? ' cour' : '') + '"><span class="pg-cb-n">' + (j + 1) + '</span>'
				+ '<span class="pg-cb-paire">' + nomCombat(x.a, cpt) + ' <i>contre</i> ' + nomCombat(x.b, cpt) + (x.bonus ? ' <small>(+1)</small>' : '') + '</span>'
				+ (ouvert ? '<button data-act="cb-fait" data-i="' + j + '" data-v="' + (x.fait ? 0 : 1) + '" class="pg-cb-coche" aria-label="' + (x.fait ? 'Marquer non fait' : 'Marquer fait') + '">' + (x.fait ? '✓' : '○') + '</button>' : '')
				+ '</li>';
		});
		html += '</ol>';
		html += '<div class="pg-cb-outils"><button data-act="cb-lire" class="pg-btn pg-btn-sec">↻ Actualiser</button>'
			+ (ouvert ? '<button data-act="cb-tirer" class="pg-btn pg-btn-sec">🎲 Refaire le tirage</button><button data-act="cb-effacer" class="pg-lien">Effacer le tirage</button>' : '')
			+ '</div><p class="pg-aide">« Refaire » garde les combats faits et retire de la suite les candidats décochés (absent, blessé) : cochez ou décochez d\'abord dans la liste.</p>';
		return html;
	}

	function actionCombats(act, b) {
		if (act === 'cb-table') {
			S.table = +b.getAttribute('data-v'); ecrire('table', S.table); S.tirage = null; S.tirCharge = false;
			rendre(); combats('lire'); return;
		}
		if (act === 'cb-lire') { combats('lire'); return; }
		if (act === 'cb-tirer') {
			var ids = S.data.candidats.filter(function (c) { return S.sel[c.id]; }).map(function (c) { return c.id; });
			if (ids.length < 2) { afficherToast('⚠️ Cochez au moins 2 candidats dans la liste.'); return; }
			if (S.tirage && !window.confirm('Refaire le tirage de la table ' + S.table + ' avec vos ' + ids.length + ' candidats cochés ?\nLes combats déjà faits sont gardés ; les autres tablettes de la table verront le nouveau tirage.')) return;
			b.disabled = true;
			combats('tirer', { candidats: ids.join(',') }).then(function () { if (S.tirage) afficherToast('🎲 ' + S.tirage.combats.filter(function (x) { return !x.fait; }).length + ' combats tirés.'); });
			return;
		}
		if (act === 'cb-effacer') {
			if (!window.confirm('Effacer le tirage de la table ' + S.table + ' (combats faits compris) ?')) return;
			combats('effacer'); return;
		}
		if (act === 'cb-fait') {
			var i = +b.getAttribute('data-i'), f = b.getAttribute('data-v') === '1';
			if (!S.tirage || !S.tirage.combats[i]) return;
			S.tirage.combats[i].fait = f;
			var x = S.tirage.combats[i];
			if (f) chRaz();
			rendre();
			if (f) {
				var cpt = comptes(), noms = [x.a, x.b].filter(function (id) { return cpt.faits[id] >= cpt.prevus[id]; }).map(function (id) { var c = candParId(id); return c ? c.prenom : ''; });
				if (noms.length) afficherToast('✏️ ' + noms.join(' et ') + ' : combats finis, à noter.');
			}
			S.tirOcc = false;
			combats('fait', { index: i, fait: f ? 1 : 0 });
			return;
		}
		if (act === 'cb-noter') {
			var id = +b.getAttribute('data-id'), liste = candidatsFiltres(), k = liste.findIndex(function (c) { return c.id === id; });
			if (k < 0) { S.cat = S.sel[id] ? '*sel' : ''; S.recherche = ''; liste = candidatsFiltres(); k = liste.findIndex(function (c) { return c.id === id; }); }
			if (k < 0) return;
			S.idx = k; S.vue = 'fiche'; S.depuisCombats = true; rendre(); window.scrollTo(0, 0);
		}
	}

	// ─── Résultats et validation (président / admin) ────────────────────────────
	function chargerResultats() {
		S.resChargement = true; rendre();
		post('resultats').then(function (r) {
			S.resChargement = false;
			if (r.ok) { S.res = r.data; S.resErreur = ''; S.data.passage = r.data.passage; majDecisions(); }
			else S.resErreur = r.reseau ? 'Pas de connexion : les résultats ont besoin du réseau.' : (r.data || 'Erreur');
			rendre();
		});
	}

	/**
	 * Actualisation automatique de l'écran des résultats (24/12/2026, demande de l'utilisateur) :
	 * toutes les 20 s, notation ouverte, onglet visible, les notes des juges, décisions et
	 * remarques sont relues sans « Chargement… ». Pas d'actualisation pendant une saisie (remarque,
	 * grade), un enregistrement en cours, la clôture ou l'envoi des e-mails.
	 */
	function resOccupe() {
		var a = document.activeElement;
		if (a && root.contains(a) && (a.tagName === 'TEXTAREA' || a.tagName === 'SELECT' || (a.tagName === 'INPUT' && a.id !== 'pg-res-recherche'))) return true;
		if (S.resChargement || S.cloture || S.prevEnvoi || S.prevCharge) return true;
		return Object.keys(S.decisions).some(function (id) { return S.decisions[id].envoi; });
	}
	function actualiserResultats() {
		if (S.vue !== 'resultats' || !S.res || !S.data || S.data.passage.statut !== 'ouvert' || document.hidden || resOccupe()) return;
		post('resultats').then(function (r) {
			if (!r.ok || S.vue !== 'resultats' || resOccupe()) return;
			var y = window.scrollY, a = document.activeElement, rech = a && a.id === 'pg-res-recherche', pos = rech ? a.selectionStart : 0;
			S.res = r.data; S.data.passage = r.data.passage; majDecisions();
			S.resMaj = new Date().toLocaleTimeString('fr-FR');
			rendre();
			window.scrollTo(0, y);
			if (rech) { var el = document.getElementById('pg-res-recherche'); if (el) { el.focus(); try { el.setSelectionRange(pos, pos); } catch (x) {} } }
		});
	}
	setInterval(actualiserResultats, 20000);

	/**
	 * Décisions = celles enregistrées sur le site (21/12/2026, demande de l'utilisateur) : chaque
	 * « Admis » / « Ajourné » est envoyé tout de suite, candidat par candidat ; la proposition du
	 * calcul n'est plus qu'une indication. Les fiches ne sont écrites qu'à la clôture du passage.
	 */
	function majDecisions() {
		S.res.candidats.forEach(function (c) {
			S.decisions[c.id] = { decision: c.decision || '', grade: c.grade_obtenu || c.grade_vise };
		});
	}

	/** Enregistre une ou plusieurs décisions ({ id: { decision, grade } }) ; l'écran suit la réponse du site. */
	function decider(dec) {
		var avant = {};
		Object.keys(dec).forEach(function (id) {
			avant[id] = S.decisions[id] ? { decision: S.decisions[id].decision, grade: S.decisions[id].grade } : { decision: '', grade: '' };
			S.decisions[id] = { decision: dec[id].decision, grade: dec[id].grade, envoi: true };
		});
		rendre();
		post('decider', { decisions: JSON.stringify(dec) }).then(function (r) {
			if (r.ok) {
				var rec = r.data.decisions || {};
				S.res.candidats.forEach(function (c) { if (rec[c.id]) { c.decision = rec[c.id].decision; c.grade_obtenu = rec[c.id].grade_obtenu; } });
				majDecisions();
			} else {
				Object.keys(avant).forEach(function (id) { S.decisions[id] = avant[id]; });
				afficherToast('⚠️ ' + (r.reseau ? 'Pas de connexion : décision non enregistrée.' : (r.data || 'Erreur')));
			}
			rendre();
		});
	}

	/**
	 * Liste « Grade obtenu » (22/12/2026, demande de l'utilisateur) : le président force un grade
	 * (un saut par exemple) en le choisissant dans le Parcours de la catégorie du candidat, sans
	 * le taper. Grades au-dessus du grade actuel ; le grade enregistré reste proposé même s'il
	 * n'est pas dans la liste. Sans Parcours pour la catégorie : champ texte, comme avant.
	 */
	function cleG(g) { return String(g || '').toLowerCase().replace(/\s+/g, '').replace(/1er/g, '1e').replace(/°/g, 'e'); }
	function choixGrade(c, d) {
		var liste = ((S.res && S.res.grades) || {})[c.categorie] || [];
		var lib = '<label class="pg-grade-obt">Grade obtenu ';
		if (!liste.length) return lib + '<input type="text" data-act="grade" data-id="' + c.id + '" value="' + esc(d.grade || '') + '"></label>';
		var iAct = -1;
		liste.forEach(function (g, i) { if (cleG(g) === cleG(c.grade_actuel)) iAct = i; });
		var choix = liste.slice(iAct + 1), vu = false, html = '';
		choix.forEach(function (g) {
			var on = cleG(g) === cleG(d.grade);
			if (on) vu = true;
			html += '<option value="' + esc(g) + '"' + (on ? ' selected' : '') + '>' + esc(g) + (cleG(g) === cleG(c.grade_vise) ? ' (grade visé)' : '') + '</option>';
		});
		if (!vu && d.grade) html = '<option value="' + esc(d.grade) + '" selected>' + esc(d.grade) + '</option>' + html;
		return lib + '<select data-act="grade" data-id="' + c.id + '">' + html + '</select></label>';
	}

	/**
	 * Remarques des juges dans l'écran du président (22/12/2026, demande de l'utilisateur) :
	 * modifiables, et le président ajoute la sienne (saut de grade…). Le candidat les lit dans
	 * l'application, sans le nom du juge ; l'e-mail de résultat ne fait que l'y renvoyer.
	 * Zone vidée = remarque supprimée. Enregistrement en quittant la zone.
	 */
	function vueRemarques(c, modifiable) {
		var rems = c.resultat.remarques || [], pid = (S.res && S.res.president_id) || 0, html = '<div class="pg-res-rem"><strong>Remarques</strong>';
		if (!modifiable) {
			if (!rems.length) return '';
			return html + rems.map(function (m) { return '<p><b>' + esc(m.juge) + ' :</b> ' + esc(m.texte) + '</p>'; }).join('') + '</div>';
		}
		var ontEcrit = {};
		rems.forEach(function (m) {
			ontEcrit[m.juge_id] = true;
			html += '<label class="pg-rem-zone"><b>' + esc(m.juge) + (m.juge_id === pid ? ' (vous)' : '') + '</b>'
				+ '<textarea data-act="rem" data-id="' + c.id + '" data-juge="' + m.juge_id + '" rows="2">' + esc(m.texte) + '</textarea></label>';
		});
		// Nouvelle remarque : seulement au nom de celui qui a ouvert l'écran (23/12/2026). Les autres
		// juges n'y viennent pas ; leurs remarques déjà écrites restent modifiables au-dessus.
		if (pid && !ontEcrit[pid]) {
			var moi = '';
			((S.res && S.res.juges) || []).forEach(function (j) { if (j.id === pid) moi = j.nom; });
			html += '<label class="pg-rem-zone"><b>Ajouter une remarque — ' + esc(moi) + ' (vous)</b>'
				+ '<textarea data-act="rem" data-id="' + c.id + '" data-juge="' + pid + '" rows="2" placeholder="Par exemple : saut de grade accordé pour…"></textarea></label>';
		}
		// Aucune remarque : ce que l'élève lira à la place (23/12/2026), selon la décision en cours.
		var dm = S.decisions[c.id] || {}, auto = !rems.length && ((S.res && S.res.messages) || {})[dm.decision];
		if (auto) html += '<p class="pg-aide pg-rem-auto">Sans remarque, l\'élève lira : « ' + esc(auto.split('{grade}').join(dm.grade || c.grade_vise)) + ' » — L\'équipe des entraîneurs</p>';
		return html + '<p class="pg-aide">Lue par le candidat dans l\'application, sans le nom du juge. Zone vidée = remarque supprimée.</p></div>';
	}

	/** Enregistre une remarque modifiée dans l'écran du président. */
	function enregistrerRemarque(t) {
		var cid = t.getAttribute('data-id'), jid = parseInt(t.getAttribute('data-juge'), 10), txt = t.value.trim(), cd = null;
		S.res.candidats.forEach(function (x) { if (String(x.id) === cid) cd = x; });
		if (!cd) return;
		var rems = cd.resultat.remarques, m = null;
		rems.forEach(function (x) { if (x.juge_id === jid) m = x; });
		if ((m ? m.texte : '') === txt) return;
		t.disabled = true;
		post('remarque', { candidat: cid, juge: jid, texte: txt }).then(function (r) {
			t.disabled = false;
			if (!r.ok) { afficherToast('⚠️ ' + (r.reseau ? 'Pas de connexion : remarque non enregistrée.' : (r.data || 'Erreur'))); return; }
			if (!txt) cd.resultat.remarques = rems.filter(function (x) { return x.juge_id !== jid; });
			else if (m) m.texte = txt;
			else {
				var nom = 'Président';
				(S.res.juges || []).forEach(function (j) { if (j.id === jid) nom = j.nom; });
				rems.push({ juge: nom, juge_id: jid, texte: txt });
			}
			afficherToast('✓ Remarque enregistrée');
			rendre();
		});
	}

	var PROP = { admis: ['Admis', 'ok'], ajourne: ['Ajourné', 'non'], incomplet: ['Incomplet', 'rev'] };

	function vueResultats() {
		if (S.resErreur) return '<div class="pg-erreur">' + esc(S.resErreur) + ' <button data-act="actualiser" class="pg-btn">Réessayer</button></div>';
		if (!S.res) return '<p class="pg-chargement">Chargement des résultats…</p>';
		var p = S.data.passage, valide = p.statut === 'valide', ouvert = p.statut === 'ouvert';
		var nA = 0, nJ = 0, nI = 0, sansDecision = 0;
		S.res.candidats.forEach(function (c) {
			var pr = c.resultat.proposition;
			if (pr === 'admis') nA++; else if (pr === 'ajourne') nJ++; else nI++;
			if (!(S.decisions[c.id] || {}).decision) sansDecision++;
		});

		var html = '<div class="pg-res-tete"><div>Proposés : <b class="ok">' + nA + ' admis</b> · <b class="non">' + nJ + ' ajourné' + (nJ > 1 ? 's' : '') + '</b>'
			+ (nI ? ' · <b class="rev">' + nI + ' incomplet' + (nI > 1 ? 's' : '') + '</b>' : '') + '</div>'
			+ '<button data-act="actualiser" class="pg-btn pg-btn-sec">' + (S.resChargement ? '…' : '↻ Actualiser') + '</button></div>'
			+ (ouvert ? '<p class="pg-aide pg-res-maj">Actualisation automatique toutes les 20 s' + (S.resMaj ? ' · actualisé à ' + S.resMaj : '') + '.</p>' : '')
			+ '<p class="pg-aide">Juges : ' + S.res.juges.map(function (j) { return esc(j.nom) + (j.president ? ' (président)' : ''); }).join(', ')
			+ '. Keup : avis majoritaire par critère, égalité tranchée par le président ; admis sans « Non acquis » et avec au plus un « À revoir ». Poom : moyenne ≥ ' + nb(p.poom_seuil) + '/10 et aucune épreuve sous ' + nb(p.poom_plancher) + '/10.</p>';

		// Filtres du président (19/12/2026) : catégorie, recherche, tri par ceinture. La validation
		// porte toujours sur tous les candidats, affichés ou non.
		var rcats = [];
		S.res.candidats.forEach(function (c) { if (c.categorie && rcats.indexOf(c.categorie) === -1) rcats.push(c.categorie); });
		if (S.resCat && rcats.indexOf(S.resCat) === -1) S.resCat = '';
		html += '<div class="pg-filtres">';
		if (rcats.length > 1) {
			html += '<div class="pg-chips"><button data-act="rcat" data-v="" class="' + (!S.resCat ? 'on' : '') + '">Toutes</button>';
			rcats.forEach(function (k) { html += '<button data-act="rcat" data-v="' + esc(k) + '" class="' + (S.resCat === k ? 'on' : '') + '">' + esc(k) + '</button>'; });
			html += '</div>';
		}
		html += '<input type="search" id="pg-res-recherche" placeholder="Rechercher un candidat…" value="' + esc(S.resRecherche) + '">' + boutonsTri() + '</div>';
		var rq = S.resRecherche.trim();
		var rvis = trier(S.res.candidats.filter(function (c) {
			if (S.resCat && c.categorie !== S.resCat) return false;
			return !rq || spTrouve(c.prenom + ' ' + c.nom, rq);
		}));
		S.resVisibles = rvis;
		if (rvis.length < S.res.candidats.length) {
			html += '<p class="pg-aide">' + rvis.length + ' candidat' + (rvis.length > 1 ? 's' : '') + ' affiché' + (rvis.length > 1 ? 's' : '') + ' sur ' + S.res.candidats.length + '.</p>';
		}
		if (!rvis.length) html += '<p class="pg-vide">Aucun candidat ne correspond.</p>';

		rvis.forEach(function (c, i) {
			if (S.tri === 'ceinture') html += groupe(c, rvis[i - 1]).replace('<li class="pg-groupe">', '<div class="pg-groupe">').replace(/<\/li>$/, '</div>');
			var r = c.resultat, d = S.decisions[c.id] || {}, ouv = !!S.ouverts[c.id];
			var desacc = r.criteres.some(function (l) { return l.desaccord || l.statut === 'egalite'; });
			html += '<div class="pg-res' + (r.proposition === 'incomplet' ? ' incomplet' : '') + '">'
				+ '<button class="pg-res-ligne" data-act="deplier" data-id="' + c.id + '">' + photo(c, '')
				+ '<span class="pg-nom">' + esc(c.prenom) + ' ' + esc(c.nom.toUpperCase()) + age(c) + (c.alerte_age ? ' <span class="pg-alerte-mini">⚠ ' + c.alerte_age + ' an' + (c.alerte_age > 1 ? 's' : '') + '</span>' : '') + (desacc ? ' <span class="pg-desacc">≠</span>' : '') + '</span>'
				+ '<span class="pg-grades">' + ceinture(c.grade_actuel) + ' → ' + ceinture(c.grade_vise) + '</span>'
				+ '<span class="pg-prop ' + PROP[r.proposition][1] + '">' + PROP[r.proposition][0] + (r.moyenne != null ? ' · ' + nb(r.moyenne) : '') + '</span></button>';

			if (ouv) {
				html += '<div class="pg-res-detail">' + (r.raison ? '<p class="pg-aide">' + esc(r.raison) + '</p>' : '');
				r.criteres.forEach(function (l) {
					var votes = l.votes.map(function (v) {
						return esc(v.juge) + ' : ' + (c.mode === 'poom' ? nb(v.valeur) : NIV_LIB[v.valeur]) + (v.brut != null && c.mode !== 'poom' && l.cle.indexOf('e:') === 0 ? ' (' + nb(v.brut) + ')' : '');
					}).join(' · ');
					var agr = l.statut === 'manquant' ? '<span class="rev">pas encore noté</span>'
						: l.statut === 'egalite' ? '<span class="rev">égalité</span>'
						: c.mode === 'poom' ? '<b>' + nb(l.moyenne) + '/10</b>'
						: '<b class="' + ({ 2: 'ok', 1: 'rev', 0: 'non' })[l.niveau] + '">' + NIV_LIB[l.niveau] + '</b>' + (l.arbitre ? ' <small>(tranché)</small>' : '');
					html += '<div class="pg-res-crit' + (l.desaccord || l.statut === 'egalite' ? ' desacc' : '') + '"><div><strong>' + esc(l.libelle) + '</strong>' + (l.detail ? ' <small>' + esc(l.detail) + '</small>' : '') + '</div>'
						+ '<div class="pg-res-agr">' + agr + '</div>' + (votes ? '<div class="pg-res-votes">' + votes + '</div>' : '');
					if (c.mode !== 'poom' && ouvert && (l.statut === 'egalite' || l.arbitre)) {
						html += '<div class="pg-niv pg-niv-sm">';
						NIV.forEach(function (n) {
							html += '<button data-act="arb" data-id="' + c.id + '" data-crit="' + esc(l.cle) + '" data-v="' + n.v + '" class="' + n.cls + (l.arbitre && l.niveau === n.v ? ' on' : '') + '">' + n.lib + '</button>';
						});
						if (l.arbitre) html += '<button data-act="arb" data-id="' + c.id + '" data-crit="' + esc(l.cle) + '" data-v="" class="pg-effacer">✕</button>';
						html += '</div>';
					}
					html += '</div>';
				});
				html += vueRemarques(c, false); // lecture seule ici : on les modifie sous la décision (22/12/2026)
				html += '</div>';
			}

			// Décision finale
			html += '<div class="pg-decision">';
			if (valide) {
				html += c.decision === 'admis' ? '<b class="ok">✅ Admis — ' + esc(c.grade_obtenu) + '</b>' : '<b class="non">Ajourné</b>';
			} else if (ouvert) {
				html += '<button data-act="dec" data-id="' + c.id + '" data-v="admis" class="ok' + (d.decision === 'admis' ? ' on' : '') + '">Admis</button>'
					+ '<button data-act="dec" data-id="' + c.id + '" data-v="ajourne" class="non' + (d.decision === 'ajourne' ? ' on' : '') + '">Ajourné</button>';
				if (d.decision === 'admis') html += choixGrade(c, d);
				if (d.decision) html += '<button data-act="dec" data-id="' + c.id + '" data-v="" class="pg-effacer" title="Retirer la décision">✕</button>'
					+ '<small class="pg-dec-etat">' + (d.envoi ? 'enregistrement…' : '✓ enregistré') + '</small>';
			}
			// Remarques sous la décision (22/12/2026, demande de l'utilisateur) : valider, choisir le
			// grade, puis écrire les remarques, dans cet ordre, sans déplier le nom. Elles s'ouvrent
			// d'elles-mêmes quand le président touche Admis / Ajourné ; bouton pour les rouvrir.
			if (valide || (ouvert && d.decision)) {
				var nRem = (r.remarques || []).length, remOuv = !!S.remOuvertes[c.id];
				html += '<button data-act="rem-voir" data-id="' + c.id + '" class="pg-rem-btn' + (remOuv ? ' on' : '') + '">💬 Remarques' + (nRem ? ' (' + nRem + ')' : '') + (remOuv ? ' ▴' : ' ▾') + '</button>';
				if (remOuv) html += '<div class="pg-dec-rem">' + vueRemarques(c, true) + '</div>';
			}
			html += '</div></div>';
		});

		if (valide) html += vuePrevenir();
		if (ouvert) {
			// Raccourci : reprendre la proposition du calcul pour les candidats affichés encore sans décision.
			var aProp = rvis.filter(function (c) { var pr = c.resultat.proposition; return !(S.decisions[c.id] || {}).decision && (pr === 'admis' || pr === 'ajourne'); });
			html += '<div class="pg-valider">';
			if (aProp.length) html += '<button data-act="dec-props" class="pg-btn pg-btn-sec">Reprendre la proposition pour ' + aProp.length + ' candidat' + (aProp.length > 1 ? 's' : '') + ' affiché' + (aProp.length > 1 ? 's' : '') + '</button>';
			html += '<button data-act="valider" class="pg-btn pg-btn-xl"' + (sansDecision ? ' disabled' : '') + '>Clore le passage et écrire les grades</button>'
				+ '<p class="pg-aide">Chaque décision est enregistrée dès qu\'on la touche ; rien n\'est écrit sur les fiches avant la clôture. '
				+ (sansDecision ? sansDecision + ' candidat' + (sansDecision > 1 ? 's' : '') + ' encore sans décision.' : 'Tous les candidats ont une décision : la clôture écrira le grade des admis sur leur fiche et verrouillera le passage.') + '</p></div>';
		}
		return html;
	}

	// ─── Prévenir les candidats de leur résultat (21/12/2026) ─────────────────
	// Après la validation seulement, sur un geste du président : récapitulatif, aperçu des
	// deux messages, cases à cocher, puis envoi par la file d'e-mails du site.
	function vuePrevenir() {
		var html = '<div class="pg-prev">';
		if (!S.prev) {
			return html + '<button data-act="pv-ouvrir" class="pg-btn pg-btn-xl">' + (S.prevCharge ? 'Chargement…' : '✉ Prévenir les candidats par e-mail') + '</button>'
				+ '<p class="pg-aide">Un e-mail par candidat (parents et élève pour un mineur) : il annonce que les résultats sont disponibles, avec un bouton « Voir mon résultat » vers son espace dans l\'application (résultat, points à travailler, remarques des juges). Rien ne part sans votre confirmation.</p></div>';
		}
		var l = S.prev.candidats, nDest = 0, nSans = 0, nDeja = 0, nSel = 0;
		l.forEach(function (c) { if (!c.dests.length) nSans++; if (c.prevenu) nDeja++; if (S.prevSel[c.id]) { nSel++; nDest += c.dests.length; } });
		html += '<h3>✉ Prévenir les candidats</h3><p class="pg-aide">' + l.length + ' candidat' + (l.length > 1 ? 's' : '')
			+ (nDeja ? ' · ' + nDeja + ' déjà prévenu' + (nDeja > 1 ? 's' : '') : '')
			+ (nSans ? ' · <b class="rev">' + nSans + ' sans adresse e-mail</b>' : '') + '</p>';
		var ex = S.prev.exemples && S.prev.exemples.tous; // même message pour tous (22/12/2026)
		if (ex) html += '<details class="pg-prev-ex"><summary>Aperçu du message</summary><p><b>' + esc(ex.sujet) + '</b></p><p>' + esc(ex.texte) + '</p></details>';
		html += '<p class="pg-prev-tous"><button data-act="pv-tous" data-v="1" class="pg-btn pg-btn-sec">Tout cocher</button> <button data-act="pv-tous" data-v="0" class="pg-btn pg-btn-sec">Tout décocher</button></p><ul class="pg-prev-liste">';
		l.forEach(function (c) {
			var on = !!S.prevSel[c.id], dis = !c.dests.length;
			html += '<li class="' + (on ? 'sel' : '') + (dis ? ' off' : '') + '"><button data-act="pv-cocher" data-id="' + c.id + '" class="pg-case"' + (dis ? ' disabled' : '') + ' role="checkbox" aria-checked="' + on + '">' + (on ? '☑' : '☐') + '</button>'
				+ '<span><b>' + esc(c.prenom) + ' ' + esc(c.nom.toUpperCase()) + '</b> · ' + (c.decision === 'admis' ? '<span class="ok">Admis ' + esc(c.grade) + '</span>' : '<span class="non">Ajourné</span>')
				+ (c.revoir.length ? '<small>À revoir : ' + c.revoir.map(esc).join(', ') + '</small>' : '')
				+ '<small>' + (dis ? 'Aucune adresse e-mail sur la fiche' : esc(c.dests.join(', '))) + (c.prevenu ? ' · <b>prévenu le ' + esc(c.prevenu) + '</b>' : '') + '</small></span></li>';
		});
		html += '</ul><button data-act="pv-envoyer" class="pg-btn pg-btn-xl"' + (nSel && !S.prevEnvoi ? '' : ' disabled') + '>'
			+ (S.prevEnvoi ? 'Envoi…' : 'Envoyer à ' + nSel + ' candidat' + (nSel > 1 ? 's' : '') + ' (' + nDest + ' e-mail' + (nDest > 1 ? 's' : '') + ')') + '</button></div>';
		return html;
	}

	function prevenir(op, params) {
		return post('prevenir', Object.assign({ op: op }, params || {})).then(function (r) {
			if (!r.ok) { afficherToast('⚠️ ' + (r.data || 'Erreur')); return null; }
			var ancien = S.prev;
			S.prev = r.data;
			if (!ancien) { S.prevSel = {}; r.data.candidats.forEach(function (c) { if (c.dests.length && !c.prevenu) S.prevSel[c.id] = 1; }); }
			return r.data;
		});
	}

	function actionPrevenir(act, b) {
		if (act === 'pv-ouvrir') { S.prevCharge = true; rendre(); prevenir('apercu').then(function () { S.prevCharge = false; rendre(); }); return; }
		if (act === 'pv-cocher') { var id = +b.getAttribute('data-id'); if (S.prevSel[id]) delete S.prevSel[id]; else S.prevSel[id] = 1; rendre(); return; }
		if (act === 'pv-tous') {
			S.prevSel = {};
			if (b.getAttribute('data-v') === '1') S.prev.candidats.forEach(function (c) { if (c.dests.length) S.prevSel[c.id] = 1; });
			rendre(); return;
		}
		if (act === 'pv-envoyer') {
			var ids = Object.keys(S.prevSel), deja = S.prev.candidats.filter(function (c) { return S.prevSel[c.id] && c.prevenu; }).length;
			if (!ids.length) return;
			if (!window.confirm('Envoyer le résultat par e-mail à ' + ids.length + ' candidat(s) ?' + (deja ? '\n\n' + deja + ' ont déjà été prévenus : ils le seront une deuxième fois.' : ''))) return;
			S.prevEnvoi = true; rendre();
			prevenir('envoyer', { candidats: ids.join(',') }).then(function (d) {
				S.prevEnvoi = false;
				if (d && d.bilan) {
					// Restent cochés : les candidats choisis qui ne sont toujours pas prévenus (échec), pour réessayer.
					var garder = {};
					d.candidats.forEach(function (c) { if (S.prevSel[c.id] && !c.prevenu) garder[c.id] = 1; });
					S.prevSel = garder;
					afficherToast('✉ ' + d.bilan.candidats + ' candidat(s) prévenu(s)' + (d.bilan.en_file ? ' (' + d.bilan.en_file + ' e-mail(s) en file d\'envoi)' : '')
						+ (d.bilan.echecs ? ' · ⚠️ ' + d.bilan.echecs + ' échec(s)' + (d.bilan.erreur ? ' : ' + d.bilan.erreur : '') : ''));
				}
				rendre();
			});
		}
	}

	// ─── Événements ─────────────────────────────────────────────────────────────
	function ficheCourante() { return candidatsFiltres()[S.idx]; }

	function critDe(c, cle) { for (var i = 0; i < c.criteres.length; i++) if (c.criteres[i].cle === cle) return c.criteres[i]; return null; }

	root.addEventListener('click', function (e) {
		var b = e.target.closest('[data-act]');
		if (!b || b.disabled) return;
		var act = b.getAttribute('data-act'), v = b.getAttribute('data-v'), c, crit, ev;

		if (act === 'vue') {
			if (v !== 'fiche') S.depuisCombats = false;
			S.vue = v; if (v === 'resultats') chargerResultats(); if (v === 'combats') combats('lire');
			rendre(); window.scrollTo(0, 0); return;
		}
		if (act.indexOf('cb-') === 0) { actionCombats(act, b); return; }
		if (act.indexOf('pv-') === 0) { actionPrevenir(act, b); return; }
		if (act === 'cat') { S.cat = v; rendre(); return; }
		if (act === 'coul') {
			if (!v) S.couleurs = {}; else if (S.couleurs[v]) delete S.couleurs[v]; else S.couleurs[v] = 1;
			ecrire('couleurs', S.couleurs); S.idx = 0; rendre(); return;
		}
		if (act === 'rcat') { S.resCat = v; rendre(); return; }
		if (act === 'tri') { S.tri = v; ecrire('tri', v); rendre(); return; }
		if (act.indexOf('ch-') === 0) { chAction(act, b); return; }
		if (act === 'cocher') {
			var cid = +b.getAttribute('data-id');
			if (S.sel[cid]) delete S.sel[cid]; else S.sel[cid] = 1;
			sauverSel(); rendre(); return;
		}
		if (act === 'cocher-vis') { candidatsFiltres().forEach(function (x) { S.sel[x.id] = 1; }); sauverSel(); rendre(); return; }
		if (act === 'decocher-tout') {
			if (nbSel() > 3 && !window.confirm('Décocher les ' + nbSel() + ' candidats de votre sélection ? Leurs notes sont gardées.')) return;
			S.sel = {}; if (S.cat === '*sel') S.cat = ''; sauverSel(); rendre(); return;
		}
		if (act === 'noter-sel') { S.cat = '*sel'; S.idx = 0; S.vue = 'fiche'; rendre(); window.scrollTo(0, 0); return; }
		if (act === 'ouvrir') {
			var id = +b.getAttribute('data-id');
			S.depuisCombats = false;
			S.idx = candidatsFiltres().findIndex(function (x) { return x.id === id; });
			S.vue = 'fiche'; rendre(); window.scrollTo(0, 0); return;
		}
		if (act === 'prec') { S.idx--; rendre(); window.scrollTo(0, 0); return; }
		if (act === 'suiv') { S.idx++; rendre(); window.scrollTo(0, 0); return; }

		if (act === 'niv' || act === 'note' || act === 'effacer') {
			c = ficheCourante(); if (!c || lecture()) return;
			crit = b.getAttribute('data-crit'); ev = mesEvals(c.id)[crit];
			if (act === 'niv') {
				var n = +v, deja = ev && ev.niveau === n;
				noter({ candidat: c.id, critere: crit, mode: 'niveau', valeur: deja ? '' : n }); // retoucher le même bouton l'efface
			} else if (act === 'note') {
				var cur = ev && ev.valeur != null ? ev.valeur : null;
				var nv = cur == null ? 5 : Math.max(0, Math.min(10, cur + parseFloat(b.getAttribute('data-d'))));
				noter({ candidat: c.id, critere: crit, mode: 'valeur', valeur: nv });
			} else {
				noter({ candidat: c.id, critere: crit, mode: 'valeur', valeur: '' });
			}
			rendre(); return;
		}

		if (act === 'actualiser') { chargerResultats(); return; }
		if (act === 'rem-voir') { var kr = b.getAttribute('data-id'); S.remOuvertes[kr] = !S.remOuvertes[kr]; rendre(); return; }
		if (act === 'deplier') { var k = b.getAttribute('data-id'); S.ouverts[k] = !S.ouverts[k]; rendre(); return; }
		if (act === 'dec') {
			var idd = b.getAttribute('data-id'), d0 = S.decisions[idd] || {}, cd = null, o = {};
			S.res.candidats.forEach(function (x) { if (String(x.id) === idd) cd = x; });
			if (d0.decision === v) return;
			if (v) S.remOuvertes[idd] = true; // décision prise : les remarques s'ouvrent dessous
			o[idd] = { decision: v, grade: d0.grade || (cd ? cd.grade_vise : '') };
			decider(o); return;
		}
		if (act === 'dec-props') {
			var lot = {}, n = 0;
			(S.resVisibles || []).forEach(function (x) {
				var pr = x.resultat.proposition;
				if (!(S.decisions[x.id] || {}).decision && (pr === 'admis' || pr === 'ajourne')) { lot[x.id] = { decision: pr, grade: x.grade_vise }; n++; }
			});
			if (!n || !window.confirm('Reprendre la proposition du calcul pour ' + n + ' candidat(s) affiché(s) sans décision ?')) return;
			decider(lot); return;
		}
		if (act === 'arb') {
			b.disabled = true;
			post('arbitrer', { candidat: b.getAttribute('data-id'), critere: b.getAttribute('data-crit'), niveau: v }).then(function (r) {
				if (r.ok) { S.res.candidats = r.data.candidats; majDecisions(); }
				else afficherToast('⚠️ ' + (r.data || 'Erreur'));
				rendre();
			});
			return;
		}
		if (act === 'valider') {
			var nA = 0, nJ = 0;
			S.res.candidats.forEach(function (x) { if ((S.decisions[x.id] || {}).decision === 'admis') nA++; else nJ++; });
			if (!window.confirm('Clore le passage ?\n\n' + nA + ' admis, ' + nJ + ' ajourné(s).\nLes grades des admis seront écrits sur leur fiche et le passage sera verrouillé.')) return;
			b.disabled = true; b.textContent = 'Clôture…'; S.cloture = true;
			post('valider', {}).then(function (r) {
				S.cloture = false;
				if (r.ok) { S.res.candidats = r.data.candidats; S.data.passage = r.data.passage; majDecisions(); ecrire('d', S.data); afficherToast('✅ Passage clos : grades écrits sur les fiches.'); }
				else afficherToast('⚠️ ' + (r.data || 'Erreur'));
				rendre();
			});
		}
	});

	root.addEventListener('change', function (e) {
		var t = e.target, c;
		if (t.id === 'pg-remarque') {
			c = ficheCourante(); if (!c || lecture()) return;
			noter({ candidat: c.id, critere: '_remarque', remarque: t.value.trim() });
			majSync(); return;
		}
		if (t.getAttribute('data-act') === 'mesure') {
			c = ficheCourante(); if (!c || lecture()) return;
			var val = t.value.trim() === '' ? '' : Math.max(0, parseFloat(t.value.replace(',', '.')) || 0);
			noter({ candidat: c.id, critere: t.getAttribute('data-crit'), mode: 'valeur', valeur: val });
			// Pas de rendre() : l'écran reconstruit volerait le champ que le juge vient de toucher.
			var r = document.getElementById('pg-resume');
			if (r) r.textContent = resume(c);
			return;
		}
		if (t.getAttribute('data-act') === 'rem') { enregistrerRemarque(t); return; }
		if (t.getAttribute('data-act') === 'grade') {
			var idg = t.getAttribute('data-id'), dg = S.decisions[idg], og = {};
			if (dg && dg.decision === 'admis' && t.value.trim() !== dg.grade) { og[idg] = { decision: 'admis', grade: t.value.trim() }; decider(og); }
		}
	});

	root.addEventListener('input', function (e) {
		if (e.target.id === 'pg-recherche' || e.target.id === 'pg-res-recherche') {
			var idc = e.target.id;
			if (idc === 'pg-recherche') S.recherche = e.target.value; else S.resRecherche = e.target.value;
			var pos = e.target.selectionStart;
			rendre();
			var el = document.getElementById(idc);
			if (el) { el.focus(); try { el.setSelectionRange(pos, pos); } catch (x) {} }
		}
	});

	// ─── Flèche « retour » du navigateur (19/12/2026) ───────────────────────────
	// Par réflexe, le juge revenait à la liste avec la flèche du navigateur, ce qui quittait la
	// page (et obligeait à rescanner le QR code). Une étape d'historique « garde » est posée au
	// premier toucher (les navigateurs l'exigent) : la flèche ramène alors de la fiche à la liste
	// (ou des résultats à la notation) sans quitter la page, puis la garde est reposée au toucher
	// suivant. En dernier recours, le navigateur demande confirmation avant de quitter.
	var garde = false;
	function armerGarde() {
		if (garde || !window.history || !history.pushState) return;
		try { history.pushState({ pg: 'garde' }, ''); garde = true; } catch (x) {}
	}
	document.addEventListener('click', armerGarde, true);
	document.addEventListener('touchend', armerGarde, true);
	window.addEventListener('popstate', function () {
		garde = false;
		if (!S.data) return;
		if (S.vue === 'fiche' && S.depuisCombats) { S.vue = 'combats'; S.depuisCombats = false; rendre(); window.scrollTo(0, 0); }
		else if (S.vue === 'fiche' || S.vue === 'combats' || (S.vue === 'resultats' && S.data.moi)) { S.vue = 'liste'; rendre(); window.scrollTo(0, 0); }
		else afficherToast('↩ Restez sur cette page : utilisez les boutons de l\'écran.');
	});
	if (CFG.token) {
		window.addEventListener('beforeunload', function (e) { e.preventDefault(); e.returnValue = ''; return ''; });
	}

	// ─── Démarrage ──────────────────────────────────────────────────────────────
	S.file = lire('f') || [];
	S.sel = lire('sel') || {};
	S.couleurs = lire('couleurs') || {};
	S.tri = lire('tri') === 'ceinture' ? 'ceinture' : 'nom';
	S.table = +(lire('table') || 0);
	if (!CFG.token) S.vue = 'resultats';
	charger().then(function () {
		if (S.vue === 'resultats' && S.data) chargerResultats();
		vider();
	});
})();
