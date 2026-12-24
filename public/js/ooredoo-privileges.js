/*!
 * Rubrique « Ooredoo Privilèges » du tableau de bord (onglet #ooredoo-privileges).
 *
 * - Un seul module (IIFE) : n'expose que window.OoredooPrivileges et ne touche à aucune variable
 *   de la page hôte (en particulier pas à « charts »).
 * - Rien n'est lu ni chargé tant que l'onglet n'est pas ouvert (événement « dashboard:tab » émis
 *   par showTab(), ou lien direct ?tab=ooredoo-privileges / #ooredoo-privileges).
 * - Les chiffres viennent de /ooredoo-privileges/api/* ; les adresses sont dans l'objet de départ
 *   (<script type="application/json" id="op-bootstrap">).
 * - Toute chaîne venue de l'API est insérée avec textContent, jamais avec innerHTML.
 * - Graphiques : Chart.js 3.9 déjà chargé par la page ; s'il manque, les chiffres et les tableaux
 *   restent affichés avec la mention « Graphique indisponible ».
 */
(function () {
  'use strict';

  if (window.OoredooPrivileges) { return; }

  var ONGLET = 'ooredoo-privileges';
  var SVGNS = 'http://www.w3.org/2000/svg';
  var NNBSP = '\u202f';   // espace fine insécable (milliers)
  var NBSP = '\u00a0';    // espace insécable (avant % ou TND)
  var MOINS = '\u2212';
  var TIRET = '\u2013';
  var DELAI_FILTRES = 250;
  var FRAICHEUR_MS = 5 * 60 * 1000;
  var SEUIL_HEBDO = 120;  // au-delà, les graphiques en barres regroupent les jours par semaine

  var C = {
    encre: '#14171F', discret: '#566070', filet: '#E3E6EB',
    bleu: '#1D4ED8', orange: '#D97706', marine: '#0B2A6B', gris: '#8A94A6'
  };
  var COULEURS_OFFRES = { Daily: C.bleu, Weekly: C.orange, Monthly: C.marine, Toutes: C.bleu };
  var MOIS = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
  var JOURS_COURTS = { lundi: 'Lun.', mardi: 'Mar.', mercredi: 'Mer.', jeudi: 'Jeu.', vendredi: 'Ven.', samedi: 'Sam.', dimanche: 'Dim.' };
  var POLICE = "Inter, system-ui, -apple-system, 'Segoe UI', sans-serif";

  // Tracés des icônes (constantes internes : jamais de données de l'API ici).
  var ICONES = {
    alerte: '<path d="M8 2.5l6 11H2z"/><path d="M8 7v3M8 12v.4"/>',
    surveiller: '<path d="M1.5 8s2.5-4.5 6.5-4.5S14.5 8 14.5 8 12 12.5 8 12.5 1.5 8 1.5 8z"/><circle cx="8" cy="8" r="2"/>',
    normal: '<path d="M3 8.5l3 3 7-7"/>',
    indisponible: '<circle cx="8" cy="8" r="5.5"/><path d="M5.5 8h5"/>',
    telecharger: '<path d="M8 2.5v8M4.5 7.5L8 11l3.5-3.5M3 13.5h10"/>',
    haut: '<path d="M4 10l4-4 4 4"/>',
    bas: '<path d="M4 6l4 4 4-4"/>',
    recharger: '<path d="M13 8a5 5 0 1 1-1.5-3.5M13 3v2.5h-2.5"/>'
  };

  // Blocs : source principale, autres sources utilisées, fonction de rendu (définies plus bas).
  var BLOCS = {};

  var S = {
    pret: false,
    visible: false,
    boot: null,
    vue: null,
    vueModifiee: false,
    filtres: { raccourci: null, debut: null, fin: null, offre: 'Toutes' },
    heure: null,
    heureDemandee: null,
    masque: false,
    sources: {},
    graphiques: {},
    enAttente: {},
    dernierChargement: 0,
    minuterie: null,
    aCharger: {},
    perime: false,
    reglages: null,
    exportEnCours: false
  };

  var racine = null;

  // ====================================================================
  // Outils DOM
  // ====================================================================

  function $(id) { return document.getElementById(id); }

  function ajouter(noeud, enfant) {
    if (enfant === null || enfant === undefined || enfant === false) { return; }
    if (Array.isArray(enfant)) { enfant.forEach(function (e) { ajouter(noeud, e); }); return; }
    noeud.appendChild(enfant instanceof Node ? enfant : document.createTextNode(String(enfant)));
  }

  /** Crée un élément. Les textes passent toujours par des nœuds texte (jamais par innerHTML). */
  function el(balise, attributs) {
    var noeud = document.createElement(balise);
    var cle, valeur, i;
    if (attributs) {
      for (cle in attributs) {
        if (!Object.prototype.hasOwnProperty.call(attributs, cle)) { continue; }
        valeur = attributs[cle];
        if (valeur === null || valeur === undefined || valeur === false) { continue; }
        if (cle === 'class') { noeud.className = valeur; }
        else if (cle === 'text') { noeud.textContent = String(valeur); }
        else if (cle === 'on') { for (i in valeur) { noeud.addEventListener(i, valeur[i]); } }
        else { noeud.setAttribute(cle, valeur === true ? '' : String(valeur)); }
      }
    }
    for (i = 2; i < arguments.length; i++) { ajouter(noeud, arguments[i]); }
    return noeud;
  }

  function vider(noeud) { while (noeud && noeud.firstChild) { noeud.removeChild(noeud.firstChild); } }

  function icone(nom, taille) {
    var svg = document.createElementNS(SVGNS, 'svg');
    svg.setAttribute('class', 'op-ico');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    svg.setAttribute('width', String(taille || 14));
    svg.setAttribute('height', String(taille || 14));
    svg.setAttribute('viewBox', '0 0 16 16');
    svg.innerHTML = ICONES[nom] || '';
    return svg;
  }

  function nd() { return el('span', { class: 'op-nd', text: (S.boot && S.boot.libelle_non_disponible) || 'non disponible' }); }

  function pastille(statut, libelle) {
    var style = { alerte: 'alerte', surveiller: 'surveiller', a_verifier: 'surveiller', normal: 'normal', conforme: 'normal' }[statut] || 'indisponible';
    return el('span', { class: 'op-pastille op-pastille--' + style }, icone(style, 13), libelle);
  }

  function annoncer(message, ton) {
    var zone = $('op-annonce');
    if (!zone) { return; }
    zone.textContent = message || '';
    if (ton) { zone.setAttribute('data-op-ton', ton); } else { zone.removeAttribute('data-op-ton'); }
    clearTimeout(annoncer.minuterie);
    if (message) { annoncer.minuterie = setTimeout(function () { zone.textContent = ''; }, 6000); }
  }

  // ====================================================================
  // Formats français
  // ====================================================================

  function estNombre(v) { return typeof v === 'number' && isFinite(v); }

  function nombre(v, decimales) {
    if (!estNombre(v)) { return null; }
    var parties = Math.abs(v).toFixed(decimales || 0).split('.');
    var entier = parties[0].replace(/\B(?=(\d{3})+(?!\d))/g, NNBSP);
    var negatif = v < 0 && Number(Math.abs(v).toFixed(decimales || 0)) !== 0;
    return (negatif ? MOINS : '') + entier + (parties[1] ? ',' + parties[1] : '');
  }

  /** Valeur selon son unité : nombre, pct (taux), tnd (montant). null si absente. */
  function valeurTexte(v, unite) {
    if (!estNombre(v)) { return null; }
    if (unite === 'pct') { return nombre(v, 1) + NBSP + '%'; }
    if (unite === 'tnd') { return nombre(v, 1) + NBSP + 'TND'; }
    if (unite === 'dec1') { return nombre(v, 1); }
    return nombre(v, 0);
  }

  /** Variation signée : % pour un nombre, points pour un taux. */
  function variationTexte(v, unite, decimales) {
    if (!estNombre(v)) { return null; }
    var d = decimales === undefined ? 1 : decimales;
    var absolu = nombre(Math.abs(v), d);
    var nul = Number(Math.abs(v).toFixed(d)) === 0;
    var signe = nul ? '' : (v > 0 ? '+' : MOINS);
    return signe + absolu + NBSP + (unite === 'points' ? 'pts' : '%');
  }

  function noeudValeur(v, unite) { var t = valeurTexte(v, unite); return t === null ? nd() : t; }
  function noeudVariation(v, unite) { var t = variationTexte(v, unite); return t === null ? nd() : t; }

  function decoupe(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || '');
    return m ? { a: +m[1], m: +m[2], j: +m[3] } : null;
  }
  function jourTexte(j) { return j === 1 ? '1er' : String(j); }
  function dateCourte(iso) { var d = decoupe(iso); return d ? jourTexte(d.j) + ' ' + MOIS[d.m - 1] + ' ' + d.a : ''; }
  function jourMois(iso) { var d = decoupe(iso); return d ? jourTexte(d.j) + ' ' + MOIS[d.m - 1] : ''; }
  function dateFr(iso) { var d = decoupe(iso); return d ? ('0' + d.j).slice(-2) + '/' + ('0' + d.m).slice(-2) + '/' + d.a : ''; }

  /** « 17 – 23 déc. 2026 », « 28 nov. – 4 déc. 2026 », « 23 déc. 2026 ». */
  function plage(debut, fin, sansAnnee) {
    var a = decoupe(debut), b = decoupe(fin);
    if (!a || !b) { return ''; }
    var annee = sansAnnee ? '' : ' ' + b.a;
    if (debut === fin) { return jourTexte(b.j) + ' ' + MOIS[b.m - 1] + annee; }
    if (a.a === b.a && a.m === b.m) { return jourTexte(a.j) + ' ' + TIRET + ' ' + jourTexte(b.j) + ' ' + MOIS[b.m - 1] + annee; }
    if (a.a === b.a) { return jourTexte(a.j) + ' ' + MOIS[a.m - 1] + ' ' + TIRET + ' ' + jourTexte(b.j) + ' ' + MOIS[b.m - 1] + annee; }
    return dateCourte(debut) + ' ' + TIRET + ' ' + dateCourte(fin);
  }

  /** « 15 h », « 10 h 30 » ; deuxChiffres : « 00 h 30 ». */
  function heureTexte(hhmm, deuxChiffres) {
    var m = /(\d{1,2}):(\d{2})/.exec(hhmm || '');
    if (!m) { return ''; }
    var h = deuxChiffres ? ('0' + (+m[1])).slice(-2) : String(+m[1]);
    return h + NBSP + 'h' + (m[2] === '00' ? '' : NBSP + m[2]);
  }

  /** Termine une phrase par un point, sans le doubler après une abréviation (« déc. »). */
  function phrase(texte) { return /[.!?…]$/.test(texte) ? texte : texte + '.'; }

  function pluriel(n, singulier, plurielTexte) { return n > 1 ? (plurielTexte || singulier + 's') : singulier; }

  // ====================================================================
  // Appels à l'API : annulables, la dernière réponse l'emporte
  // ====================================================================

  function definirSources() {
    var boot = S.boot;
    var defs = {};
    boot.blocs.forEach(function (bloc) {
      var d = defs[bloc.api] || (defs[bloc.api] = { offre: false, dates: false, blocs: [] });
      d.offre = d.offre || !!bloc.filtre_offre;
      d.dates = d.dates || !!bloc.filtre_dates;
      d.blocs.push(bloc.id);
    });
    Object.keys(defs).forEach(function (cle) {
      S.sources[cle] = {
        cle: cle, url: boot.urls[cle], offre: defs[cle].offre, dates: defs[cle].dates, blocs: defs[cle].blocs,
        statut: 'vide', donnees: null, message: null, erreurs: null, seq: 0, ctrl: null
      };
    });
    // « Remises utilisées » (bloc 3) vient de l'usage.
    if (S.sources.usage && S.sources.usage.blocs.indexOf('autres_chiffres') === -1) {
      S.sources.usage.blocs.push('autres_chiffres');
    }
  }

  function parametres(src) {
    var f = S.filtres, p = {};
    if (src.dates) {
      if (src.cle === 'semaines') { if (f.fin) { p.fin = f.fin; } }
      else if (f.raccourci) { p.raccourci = f.raccourci; }
      else { p.debut = f.debut; p.fin = f.fin; }
    }
    if (src.offre) { p.offre = f.offre; }
    if (src.cle === 'prelevements_matin' && S.heure) { p.heure = S.heure; }
    return p;
  }

  function adresse(url, params) {
    var q = Object.keys(params || {}).filter(function (k) { return params[k] !== null && params[k] !== undefined && params[k] !== ''; })
      .map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(params[k]); }).join('&');
    return q ? url + (url.indexOf('?') === -1 ? '?' : '&') + q : url;
  }

  // Messages d'origine du serveur ou d'un relais (en anglais), jamais montrés tels quels.
  var MESSAGE_GENERIQUE = /^(server error|service unavailable|unauthenticated|not found|forbidden|bad gateway|gateway time-?out|too many (attempts|requests)|csrf token mismatch|this action is unauthorized|no query results for model)/i;

  function messageHttp(statut, corps) {
    if (statut === 401 || statut === 419) { return 'Session expirée. Rechargez la page pour vous reconnecter.'; }
    if (statut === 429) { return 'Trop de demandes à la suite. Patientez un instant, puis réessayez.'; }
    // Seuls les messages rédigés par l'API de la rubrique (en français) sont repris tels quels ; une erreur
    // inattendue du serveur (500 « Server Error », page d'erreur…) reçoit le message générique.
    var redige = statut === 0 || statut === 200 || statut === 403 || statut === 404 || statut === 422 || statut === 503;
    if (redige && corps && typeof corps.message === 'string' && corps.message && !MESSAGE_GENERIQUE.test(corps.message)) {
      return corps.message;
    }
    if (statut === 403) { return 'Accès refusé.'; }
    if (statut === 404) { return 'Élément introuvable : il a peut-être déjà été supprimé.'; }
    return 'Données momentanément indisponibles. Réessayez dans quelques minutes.';
  }

  /** Charge une source ; les blocs qui en dépendent passent en chargement puis sont rendus. */
  function charger(cle) {
    var src = S.sources[cle];
    if (!src || !src.url) { return Promise.resolve(); }
    if (src.ctrl) { src.ctrl.abort(); }
    var ctrl = src.ctrl = ('AbortController' in window) ? new AbortController() : null;
    var seq = ++src.seq;
    src.statut = 'chargement';
    rendreSource(cle);

    return fetch(adresse(src.url, parametres(src)), {
      method: 'GET',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
      signal: ctrl ? ctrl.signal : undefined
    }).then(function (reponse) {
      return reponse.json().then(function (corps) { return { statut: reponse.status, corps: corps }; },
        function () { return { statut: reponse.status, corps: null }; });
    }).then(function (r) {
      if (seq !== src.seq) { return; }            // une demande plus récente est partie
      src.ctrl = null;
      src.erreurs = null;
      if (r.statut === 200 && r.corps && typeof r.corps === 'object') {
        if (r.corps.disponible === false) {       // bloc calculé en direct, momentanément indisponible
          src.statut = 'erreur';
          src.donnees = null;
          src.message = messageHttp(503, r.corps);
        } else {
          src.statut = 'ok';
          src.donnees = r.corps;
          src.message = null;
          if (typeof r.corps.revenus_masques === 'boolean' && r.corps.revenus_masques !== S.masque) {
            S.masque = r.corps.revenus_masques;
            appliquerMasquage();
          }
        }
      } else if (r.statut === 422 && r.corps) {
        src.erreurs = r.corps.errors || {};
        src.message = messageHttp(422, r.corps);
        src.statut = src.donnees ? 'ok' : 'erreur'; // les derniers chiffres valides restent affichés
      } else {
        src.statut = 'erreur';
        src.donnees = null;
        src.message = messageHttp(r.statut, r.corps);
      }
      apresReponse(cle);
    }, function (erreur) {
      if (seq !== src.seq || (erreur && erreur.name === 'AbortError')) { return; }
      src.ctrl = null;
      src.statut = 'erreur';
      src.donnees = null;
      src.erreurs = null;
      src.message = 'Connexion impossible. Vérifiez votre réseau, puis réessayez.';
      apresReponse(cle);
    });
  }

  function apresReponse(cle) {
    if (cle === 'synthese') { majEntete(); }
    majErreursFiltres();
    rendreSource(cle);
  }

  /** Une source est utile si au moins un de ses blocs est affiché (la synthèse l'est toujours). */
  function sourceUtile(cle) {
    if (cle === 'synthese') { return true; }
    return S.sources[cle].blocs.some(function (id) { var sec = section(id); return sec && !sec.hidden; });
  }

  function chargerTout() {
    S.dernierChargement = Date.now();
    S.perime = false;
    Object.keys(S.sources).forEach(function (cle) { if (sourceUtile(cle)) { charger(cle); } });
  }

  /**
   * Source dont tous les blocs sont masqués quand les filtres changent : ses chiffres ne valent plus,
   * et une demande encore en route (ancienne période) ne doit pas les remettre à son arrivée.
   * Elle sera redemandée quand un de ses blocs sera réaffiché.
   */
  function oublier(src) {
    if (src.ctrl) { src.ctrl.abort(); src.ctrl = null; }
    src.seq++;
    src.statut = 'vide';
    src.donnees = null;
    src.message = null;
    src.erreurs = null;
  }

  /** Demande différée après un changement de filtre (« dates » ou « offre »). */
  function planifier(type) {
    S.aCharger[type] = true;
    clearTimeout(S.minuterie);
    S.minuterie = setTimeout(function () {
      var types = S.aCharger;
      var f = S.filtres;
      // Saisie de dates incomplète : rien n'est demandé, mais ce qui est en attente (un changement
      // d'offre fait entre-temps, par exemple) le reste jusqu'à ce que les dates soient complètes.
      if (!f.raccourci && (!f.debut || !f.fin)) { return; }
      S.aCharger = {};
      S.dernierChargement = Date.now();
      Object.keys(S.sources).forEach(function (cle) {
        var src = S.sources[cle];
        if (!((types.dates && src.dates) || (types.offre && src.offre))) { return; }
        if (sourceUtile(cle)) { charger(cle); } else { oublier(src); }
      });
    }, DELAI_FILTRES);
  }

  // ====================================================================
  // Rendu des blocs
  // ====================================================================

  function section(id) { return racine ? racine.querySelector('[data-op-bloc="' + id + '"]') : null; }

  function rendreSource(cle) {
    S.sources[cle].blocs.forEach(rendreBloc);
  }

  function squelette(type) {
    var s = el('div', { class: 'op-squelette' + (type ? ' op-squelette--' + type : ''), 'aria-hidden': 'true' });
    for (var i = 0; i < (type === 'cartes' ? 4 : 3); i++) { s.appendChild(el('span')); }
    return s;
  }

  function etatErreur(message, reessayer) {
    return el('div', { class: 'op-etat-erreur', role: 'group', 'aria-label': 'Erreur de chargement' },
      icone('alerte', 16),
      el('span', { text: message || 'Données momentanément indisponibles.' }),
      el('span', { class: 'op-espace' }),
      reessayer ? el('button', { type: 'button', class: 'op-btn op-btn--petit op-reessayer', on: { click: reessayer } }, icone('recharger', 13), 'Réessayer') : null);
  }

  function detruireGraphique(id) {
    Object.keys(S.graphiques).forEach(function (cle) {
      if (cle === id || cle.indexOf(id + ':') === 0) {
        try { S.graphiques[cle].destroy(); } catch (e) { /* déjà détruit */ }
        delete S.graphiques[cle];
      }
    });
    Object.keys(S.enAttente).forEach(function (cle) {
      if (cle === id || cle.indexOf(id + ':') === 0) { delete S.enAttente[cle]; }
    });
  }

  /**
   * Vide le corps d'un bloc. Les éléments marqués data-op-fixe (champ de saisie du bloc 12) sont
   * gardés tels quels, sauf remise à zéro complète : un champ reconstruit à chaque rafraîchissement
   * perdrait le curseur et fermerait le sélecteur du navigateur en pleine saisie.
   */
  function viderCorps(corps, tout) {
    var noeud = corps.firstChild, suivant;
    while (noeud) {
      suivant = noeud.nextSibling;
      if (tout || !(noeud.nodeType === 1 && noeud.hasAttribute('data-op-fixe'))) { corps.removeChild(noeud); }
      noeud = suivant;
    }
  }

  /** Repère l'élément qui a le focus dans un bloc, pour le retrouver après la reconstruction du bloc. */
  function focusDuBloc(sec) {
    var actif = document.activeElement;
    if (!actif || actif === document.body || !sec.contains(actif)) { return null; }
    if (actif.id) { return { noeud: actif, id: actif.id }; }
    var selecteur = actif.tagName.toLowerCase() + (actif.classList && actif.classList.length ? '.' + actif.classList[0] : '');
    return { noeud: actif, selecteur: selecteur, rang: Array.prototype.indexOf.call(sec.querySelectorAll(selecteur), actif) };
  }

  /**
   * Après la reconstruction d'un bloc : si l'élément qui avait le focus a disparu (bouton « Réessayer »,
   * bouton CSV, ligne « Voir les données »), le focus va sur son remplaçant, sinon sur le titre du bloc.
   * Sans cela il retombe sur <body> : la personne au clavier est renvoyée en haut de la page.
   */
  function rendreFocus(sec, repere) {
    if (!repere || document.body.contains(repere.noeud)) { return; }
    var cible = null;
    if (repere.id) { cible = $(repere.id); }
    else if (repere.rang >= 0) { cible = sec.querySelectorAll(repere.selecteur)[repere.rang] || null; }
    if (!cible || cible.disabled || cible.offsetParent === null) {
      cible = sec.querySelector('.op-bloc-titre');
      if (cible) { cible.setAttribute('tabindex', '-1'); }
    }
    if (cible && cible.focus) { try { cible.focus({ preventScroll: true }); } catch (e) { cible.focus(); } }
  }

  function rendreBloc(id) {
    var sec = section(id), def = BLOCS[id];
    if (!sec || !def) { return; }
    var src = S.sources[def.source];
    var corps = sec.querySelector('[data-op-corps]');
    var actions = sec.querySelector('[data-op-actions]');
    var repere = focusDuBloc(sec);

    if (src.statut === 'chargement' || src.statut === 'vide') {
      sec.setAttribute('aria-busy', src.statut === 'chargement' ? 'true' : 'false');
      if (sec.getAttribute('data-op-rendu') === '1' && src.statut === 'chargement') {
        sec.setAttribute('data-op-etat', 'maj');   // on garde les chiffres précédents, atténués
      } else if (sec.getAttribute('data-op-etat') !== 'attente') {
        detruireGraphique(id);
        viderCorps(corps, src.statut === 'vide');
        if (actions) { vider(actions); }
        corps.appendChild(squelette(def.squelette));
        sec.setAttribute('data-op-etat', 'attente');
        sec.removeAttribute('data-op-rendu');
        rendreFocus(sec, repere);
      }
      return;
    }

    sec.setAttribute('aria-busy', 'false');
    detruireGraphique(id);
    viderCorps(corps, false);
    if (actions) { vider(actions); }
    if (def.reinitialiser) { def.reinitialiser(sec); }

    if (src.statut === 'erreur') {
      corps.appendChild(etatErreur(src.message, function () { charger(def.source); }));
      sec.setAttribute('data-op-etat', 'erreur');
      sec.removeAttribute('data-op-rendu');
      rendreFocus(sec, repere);
      return;
    }

    try {
      def.rendre({ id: id, sec: sec, corps: corps, actions: actions, d: src.donnees, src: src, bloc: def.bloc });
      sec.setAttribute('data-op-etat', 'pret');
      sec.setAttribute('data-op-rendu', '1');
    } catch (erreur) {
      // Un bloc en échec ne doit jamais casser les autres.
      if (window.console && console.error) { console.error('Ooredoo Privilèges : bloc « ' + id + ' » non rendu.', erreur); }
      detruireGraphique(id);
      viderCorps(corps, true);
      corps.appendChild(etatErreur('Affichage impossible pour ce bloc.', function () { charger(def.source); }));
      sec.setAttribute('data-op-etat', 'erreur');
      sec.removeAttribute('data-op-rendu');
    }
    rendreFocus(sec, repere);
  }

  function rendreTout() { Object.keys(BLOCS).forEach(rendreBloc); }

  /** Les revenus viennent d'être masqués (ou réaffichés) pour le compte : le bloc 6 suit. */
  function appliquerMasquage() {
    appliquerVue();
    rendreTout();
  }

  // ---------- Tableaux et CSV ----------

  /**
   * Modèle de tableau : { colonnes: [{titre, type, csv}], lignes: [[cellule]], groupes: [...], pied: [[cellule]] }.
   * Une cellule est une valeur brute (du type de la colonne) ou un objet {v, t} (type propre),
   * {texte} (texte libre affiché tel quel) ou {noeud, csv} (affichage particulier).
   */
  function celluleTexte(cellule, type) {
    if (cellule && typeof cellule === 'object') {
      if ('texte' in cellule) { return cellule.texte; }
      if ('noeud' in cellule) { return null; }
      return celluleTexte(cellule.v, cellule.t || type);
    }
    if (cellule === null || cellule === undefined) { return null; }
    switch (type) {
      case 'jour': return dateCourte(cellule);
      case 'pct': return valeurTexte(cellule, 'pct');
      case 'tnd': case 'dec1': return nombre(cellule, 1);
      case 'var_pct': return variationTexte(cellule, 'pct');
      case 'var_points': return variationTexte(cellule, 'points');
      case 'nombre': return nombre(cellule, 0);
      default: return String(cellule);
    }
  }

  /** Jour d'un tableau : l'année est dans un élément à part, masqué sur téléphone pour gagner de la place. */
  function noeudJour(iso) {
    var d = decoupe(iso);
    return [jourTexte(d.j) + ' ' + MOIS[d.m - 1], el('span', { class: 'op-annee', text: ' ' + d.a })];
  }

  function celluleNoeud(cellule, type) {
    if (cellule && typeof cellule === 'object' && 'noeud' in cellule) { return cellule.noeud(); }
    var brut = cellule, typeReel = type;
    if (cellule && typeof cellule === 'object' && !('texte' in cellule)) { brut = cellule.v; typeReel = cellule.t || type; }
    if (typeReel === 'jour' && typeof brut === 'string' && decoupe(brut)) { return noeudJour(brut); }
    var t = celluleTexte(cellule, type);
    return t === null ? nd() : t;
  }

  function ligneTableau(ligne, colonnes, options) {
    var tr = el('tr', options && options.groupe ? { class: 'op-ligne-groupe' } : null);
    if (options && options.groupe) {
      tr.appendChild(el('th', { scope: 'rowgroup', colspan: colonnes.length, text: ligne }));
      return tr;
    }
    ligne.forEach(function (cellule, i) {
      var td = i === 0 ? el('th', { scope: 'row' }) : el('td', { 'data-op-libelle': colonnes[i].titre });
      ajouter(td, celluleNoeud(cellule, colonnes[i].type));
      tr.appendChild(td);
    });
    return tr;
  }

  function tableau(modele, options) {
    options = options || {};
    var table = el('table', { class: 'op-table' + (options.classe ? ' ' + options.classe : '') });
    if (options.largeurMin) { table.style.minWidth = options.largeurMin + 'px'; }
    if (options.legende) { table.appendChild(el('caption', { class: 'op-sr', text: options.legende })); }
    var tete = el('tr');
    modele.colonnes.forEach(function (c) { tete.appendChild(el('th', { scope: 'col', text: c.titre })); });
    table.appendChild(el('thead', null, tete));
    var corps = el('tbody');
    modele.lignes.forEach(function (ligne) {
      if (ligne && ligne.groupe) {
        if (corps.childNodes.length) { table.appendChild(corps); corps = el('tbody'); }
        corps.appendChild(ligneTableau(ligne.groupe, modele.colonnes, { groupe: true }));
      } else {
        corps.appendChild(ligneTableau(ligne, modele.colonnes));
      }
    });
    table.appendChild(corps);
    if (modele.pied && modele.pied.length) {
      var pied = el('tfoot');
      modele.pied.forEach(function (ligne) { pied.appendChild(ligneTableau(ligne, modele.colonnes)); });
      table.appendChild(pied);
    }
    return el('div', { class: 'op-table-cadre' + (options.cadre ? ' ' + options.cadre : '') }, table);
  }

  /** Données d'un graphique, lisibles aussi sous forme de tableau (construit à l'ouverture). */
  function detailsDonnees(fabriqueModele, options) {
    var details = el('details', { class: 'op-details' }, el('summary', { text: 'Voir les données du graphique' }));
    var construit = false;
    details.addEventListener('toggle', function () {
      if (!details.open || construit) { return; }
      construit = true;
      var o = options || {};
      details.appendChild(tableau(fabriqueModele(), { cadre: 'op-table-cadre--haut', largeurMin: o.largeurMin, legende: o.legende }));
    });
    return details;
  }

  function csvNombre(v, decimales) { return v.toFixed(decimales).replace('.', ','); }

  function csvValeur(cellule, type) {
    if (cellule && typeof cellule === 'object') {
      if ('csv' in cellule) { return csvTexte(cellule.csv); }
      if ('texte' in cellule) { return csvTexte(cellule.texte); }
      return csvValeur(cellule.v, cellule.t || type);
    }
    if (cellule === null || cellule === undefined) { return 'non disponible'; }
    switch (type) {
      case 'jour': return dateFr(cellule);
      case 'pct': case 'tnd': case 'dec1': case 'var_pct': case 'var_points':
        return estNombre(cellule) ? csvNombre(cellule, 1) : 'non disponible';
      case 'nombre': return estNombre(cellule) ? csvNombre(cellule, 0) : 'non disponible';
      default: return csvTexte(cellule);
    }
  }

  /** Texte libre : neutralise les formules (= + - @) et protège le séparateur. */
  function csvTexte(texte) {
    var s = String(texte === null || texte === undefined ? '' : texte).replace(/[\r\n]+/g, ' ');
    if (/^[=+\-@\t]/.test(s)) { s = "'" + s; }
    return /[";]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
  }

  function csvContenu(modele) {
    var lignes = [modele.colonnes.map(function (c) { return csvTexte(c.csv || c.titre); })];
    modele.lignes.concat(modele.pied || []).forEach(function (ligne) {
      if (ligne && ligne.groupe) { lignes.push([csvTexte(ligne.groupe)]); return; }
      lignes.push(ligne.map(function (cellule, i) { return csvValeur(cellule, modele.colonnes[i].type); }));
    });
    return '\ufeff' + lignes.map(function (l) { return l.join(';'); }).join('\r\n') + '\r\n';
  }

  function slug(texte) {
    return String(texte).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
  }

  function nomFichier(id, suffixe) {
    var bloc = BLOCS[id].bloc;
    var nom = 'ooredoo-privileges_bloc-' + ('0' + bloc.numero).slice(-2) + '_' + slug(bloc.titre);
    return nom + (suffixe ? '_' + suffixe : '');
  }

  function suffixePeriode(d, avecOffre) {
    var p = d && d.periode ? d.periode : { debut: S.filtres.debut, fin: S.filtres.fin };
    var s = p.debut + '_' + p.fin;
    var offre = (d && d.offre) || S.filtres.offre;
    return s + (avecOffre && offre && offre !== 'Toutes' ? '_offre-' + slug(offre) : '');
  }

  function telecharger(blob, nom) {
    var url = URL.createObjectURL(blob);
    var lien = el('a', { href: url, download: nom, style: 'display:none' });
    document.body.appendChild(lien);
    lien.click();
    setTimeout(function () { document.body.removeChild(lien); URL.revokeObjectURL(url); }, 1000);
  }

  function boutonCsv(ctx, fabriqueModele, suffixe) {
    if (!ctx.actions) { return; }
    var titre = BLOCS[ctx.id].bloc.titre;
    ctx.actions.appendChild(el('button', {
      type: 'button', class: 'op-btn op-btn--petit op-csv', 'aria-label': 'Exporter en CSV : ' + titre,
      on: { click: function () {
        var blob = new Blob([csvContenu(fabriqueModele())], { type: 'text/csv;charset=utf-8' });
        telecharger(blob, nomFichier(ctx.id, suffixe) + '.csv');
      } }
    }, icone('telecharger', 13), 'CSV'));
  }

  // ---------- Graphiques ----------

  function legende(elements) {
    return el('div', { class: 'op-legende' }, elements.map(function (e) {
      return el('span', { class: 'op-legende-item' },
        el('span', { class: 'op-trait' + (e.pointille ? ' op-trait--pointille' : ''), style: 'color:' + e.couleur, 'aria-hidden': 'true' }), e.libelle);
    }));
  }

  function tracerEnAttente() {
    if (!S.visible) { return; }
    Object.keys(S.enAttente).forEach(function (cle) {
      var sec = section(cle.split(':')[0]);
      if (sec && sec.hidden) { return; }
      var creer = S.enAttente[cle];
      delete S.enAttente[cle];
      creer();
    });
  }

  function redimensionner() {
    Object.keys(S.graphiques).forEach(function (cle) {
      try { S.graphiques[cle].resize(); } catch (e) { /* graphique détruit entre-temps */ }
    });
  }

  /** Place un graphique ; il n'est créé que lorsque l'onglet et le bloc sont visibles. */
  function graphique(ctx, libelle, config, taille, cle) {
    var boite = el('div', { class: 'op-graphique' + (taille ? ' op-graphique--' + taille : '') });
    ctx.corps.appendChild(boite);
    if (typeof window.Chart !== 'function') {
      boite.className = 'op-graphique-indispo';
      boite.textContent = 'Graphique indisponible';
      return;
    }
    var canvas = el('canvas', { role: 'img', 'aria-label': libelle });
    boite.appendChild(canvas);
    var nom = ctx.id + (cle ? ':' + cle : '');
    var creer = function () {
      try {
        S.graphiques[nom] = new window.Chart(canvas.getContext('2d'), config);
      } catch (erreur) {
        if (window.console && console.error) { console.error('Ooredoo Privilèges : graphique « ' + nom + ' » non tracé.', erreur); }
        boite.className = 'op-graphique-indispo';
        boite.textContent = 'Graphique indisponible';
      }
    };
    if (S.visible && !ctx.sec.hidden) { creer(); } else { S.enAttente[nom] = creer; }
  }

  /** 0 décimale pour une graduation entière, 1 sinon. */
  function decimalesAxe(v) { return estNombre(v) && Math.abs(v - Math.round(v)) > 1e-9 ? 1 : 0; }

  function optionsGraphique(o) {
    var police = { family: POLICE, size: 11 };
    return {
      responsive: true,
      maintainAspectRatio: false,
      animation: false,
      interaction: { mode: 'index', intersect: false },
      layout: { padding: { top: o.margeHaut || 6, right: 10, left: 0, bottom: 0 } },
      plugins: {
        legend: { display: false },
        title: { display: false },
        tooltip: {
          enabled: true,
          backgroundColor: C.encre,
          titleFont: { family: POLICE, size: 12, weight: '600' },
          bodyFont: { family: POLICE, size: 12 },
          padding: 10,
          cornerRadius: 8,
          displayColors: true,
          boxWidth: 10,
          boxHeight: 10,
          callbacks: {
            title: function (items) { return o.titreInfobulle && items.length ? o.titreInfobulle(items[0].dataIndex) : (items.length ? items[0].label : ''); },
            label: function (item) {
              var v = item.parsed ? item.parsed.y : null;
              return ' ' + item.dataset.label + ' : ' + (estNombre(v) ? o.format(v) : 'non disponible');
            }
          }
        },
        opEtiquettes: o.etiquettes || { textes: [] }
      },
      scales: {
        x: {
          stacked: !!o.empile,
          offset: o.centre === undefined ? undefined : !!o.centre,
          grid: { display: false, drawBorder: false },
          ticks: Object.assign({ color: C.discret, font: police, maxRotation: 0, autoSkip: true, autoSkipPadding: 14 }, o.graduationsX || {})
        },
        y: {
          stacked: !!o.empile,
          beginAtZero: true,
          suggestedMax: o.maxSuggere,
          grid: { color: C.filet, drawBorder: false },
          // Comptages : graduations entières uniquement. Montants et taux : une décimale quand la
          // graduation n'est pas entière (sinon « 0, 1, 1, 2, 2 » pour 0 ; 0,5 ; 1 ; 1,5 ; 2).
          ticks: {
            color: C.discret, font: police, maxTicksLimit: 6, precision: o.decimales ? undefined : 0,
            callback: function (v) { return o.formatAxe ? o.formatAxe(v) : nombre(v, decimalesAxe(v)); }
          }
        }
      }
    };
  }

  /** Écrit un texte au-dessus de chaque point de la première série (bloc 4 : variation en %). */
  var greffonEtiquettes = {
    id: 'opEtiquettes',
    afterDatasetsDraw: function (chart, args, options) {
      var textes = (options && options.textes) || [];
      if (!textes.length) { return; }
      var meta = chart.getDatasetMeta(0), ctx = chart.ctx, zone = chart.chartArea;
      ctx.save();
      ctx.font = '700 11px ' + POLICE;
      ctx.fillStyle = C.encre;
      ctx.textAlign = 'center';
      ctx.textBaseline = 'alphabetic';
      // Liseré blanc : l'étiquette reste lisible quand la courbe passe derrière elle.
      ctx.lineJoin = 'round';
      ctx.lineWidth = 4;
      ctx.strokeStyle = '#FFFFFF';
      meta.data.forEach(function (point, i) {
        if (!textes[i] || point.skip || !estNombre(point.y)) { return; }
        var x = Math.min(Math.max(point.x, zone.left + 22), zone.right - 18), y = Math.max(point.y - 10, zone.top + 10);
        ctx.strokeText(textes[i], x, y);
        ctx.fillText(textes[i], x, y);
      });
      ctx.restore();
    }
  };

  var RANGS_REPERES = 3;   // au-delà de trois rangées d'étiquettes, le graphique passe aux numéros

  /**
   * Traits verticaux des dates de communication (bloc 10), avec leur étiquette.
   *
   * Chaque étiquette prend la première rangée où elle ne recouvre aucune autre (place mesurée en
   * pixels). S'il faudrait plus de trois rangées (dates rapprochées, écran étroit), les étiquettes
   * sont remplacées par des numéros et la liste « n. libellé · date » est affichée sous le graphique
   * (surMode(true)) : aucune étiquette n'en masque une autre.
   *
   * @param  liste    [{index, precedent, texte}]
   * @param  surMode  fonction(compact) appelée quand le mode change
   */
  function greffonReperes(liste, surMode) {
    var dernierMode = null;

    var placer = function (ctx, visibles, zone, texteDe) {
      var rangees = [], hauteur = 0;
      visibles.forEach(function (v) {
        v.texte = texteDe(v);
        v.largeur = ctx.measureText(v.texte).width + 12;
        v.gauche = Math.max(v.x + 5 + v.largeur > zone.right ? v.x - 5 - v.largeur : v.x + 5, zone.left);
        var rang = 0;
        var occupee = function (o) { return v.gauche < o[1] + 4 && v.gauche + v.largeur + 4 > o[0]; };
        while (rangees[rang] && rangees[rang].some(occupee)) { rang++; }
        (rangees[rang] = rangees[rang] || []).push([v.gauche, v.gauche + v.largeur]);
        v.rang = rang;
        hauteur = Math.max(hauteur, rang + 1);
      });
      return hauteur;
    };

    return {
      id: 'opReperes',
      afterDatasetsDraw: function (chart) {
        if (!liste.length) { return; }
        var ctx = chart.ctx, zone = chart.chartArea, axe = chart.scales.x;
        ctx.save();
        ctx.font = '600 11px ' + POLICE;
        var visibles = [];
        liste.forEach(function (repere, i) {
          var x = axe.getPixelForValue(repere.index);
          if (!estNombre(x) || x < zone.left - 1 || x > zone.right + 1) { return; }
          visibles.push({ repere: repere, x: x, numero: i + 1 });
        });
        var compact = placer(ctx, visibles, zone, function (v) { return v.repere.texte; }) > RANGS_REPERES;
        if (compact) { placer(ctx, visibles, zone, function (v) { return String(v.numero); }); }
        if (compact !== dernierMode) {
          dernierMode = compact;
          if (surMode) { surMode(compact); }
        }
        visibles.forEach(function (v) {
          var couleur = v.repere.precedent ? C.gris : C.encre;
          ctx.strokeStyle = couleur;
          ctx.lineWidth = 1.2;
          ctx.setLineDash([3, 3]);
          ctx.beginPath(); ctx.moveTo(v.x, zone.top); ctx.lineTo(v.x, zone.bottom); ctx.stroke();
          ctx.setLineDash([]);
          var haut = zone.top + 2 + v.rang * 22;
          ctx.fillStyle = couleur;
          ctx.fillRect(v.gauche, haut, v.largeur, 18);
          ctx.fillStyle = '#FFFFFF';
          ctx.textAlign = 'left';
          ctx.textBaseline = 'middle';
          ctx.fillText(v.texte, v.gauche + 6, haut + 9.5);
        });
        ctx.restore();
      }
    };
  }

  function serieLigne(nom, couleur, valeurs, options) {
    var o = options || {};
    return {
      label: nom, data: valeurs, borderColor: couleur, backgroundColor: '#FFFFFF',
      borderWidth: 2.2, borderDash: o.pointille ? [5, 4] : [], tension: 0, spanGaps: false, fill: false,
      pointRadius: o.sansPoints ? 0 : 3.2, pointHoverRadius: o.sansPoints ? 3 : 4.5, pointBorderWidth: 2,
      pointBackgroundColor: '#FFFFFF', pointBorderColor: couleur, order: o.ordre || 0
    };
  }

  function serieBarres(nom, couleur, valeurs, options) {
    var o = options || {};
    // Un à trois jours : barres plus larges et rapprochées, au lieu de deux traits fins très écartés.
    var peu = !o.empile && o.categories >= 1 && o.categories <= 3;
    return {
      label: nom, data: valeurs, backgroundColor: couleur, borderWidth: 0, borderRadius: o.empile ? 0 : 2,
      maxBarThickness: o.empile ? 44 : (peu ? 56 : 26),
      categoryPercentage: peu ? (o.categories === 1 ? 0.3 : 0.5) : 0.7, barPercentage: o.empile ? 0.8 : 0.9
    };
  }

  function toutesNulles(series) {
    return series.every(function (s) { return (s.valeurs || []).every(function (v) { return v === null || v === undefined; }); });
  }

  // ---------- Bloc 1 : alertes ----------

  function modeleAlertes(d) {
    var lignes = [];
    d.alertes.forEach(function (a) {
      var unite = a.unite === 'pct' ? 'pct' : 'nombre';
      lignes.push([a.libelle, { texte: a.niveau_libelle }, { v: a.valeur, t: unite }, { v: a.precedent, t: unite },
        { v: a.variation, t: 'dec1' }, { texte: a.unite_variation === 'points' ? 'points' : '%' }, { texte: a.regle || '' }]);
      if (a.taux_hors_essais) {
        var t = a.taux_hors_essais;
        lignes.push([t.libelle, { texte: 'Pour information' }, { v: t.valeur, t: 'pct' }, { v: t.precedent, t: 'pct' },
          { v: t.variation, t: 'dec1' }, { texte: 'points' }, { texte: '' }]);
      }
    });
    return {
      colonnes: [{ titre: 'Indicateur' }, { titre: 'Statut' }, { titre: 'Valeur' }, { titre: 'Période précédente' },
        { titre: 'Variation' }, { titre: 'Unité de la variation' }, { titre: 'Règle' }],
      lignes: lignes
    };
  }

  function rendreAlertes(ctx) {
    var d = ctx.d, sec = ctx.sec;
    var resume = sec.querySelector('[data-op-resume]');
    var alertes = d.alertes || [];
    var comparable = !!(d.comparaison && d.comparaison.comparable);
    var precedente = plage(d.precedente.debut, d.precedente.fin, true);

    if (!alertes.length) {
      if (!comparable) {
        sec.setAttribute('data-op-niveau', 'neutre');
        // Le motif vient de l'API : c'est soit la période précédente qui est incomplète, soit la période
        // choisie elle-même (un de ses jours n'est pas enregistré). Le bloc dit lequel, comme sous les filtres.
        var incomplete = !!d.comparaison && d.comparaison.motif === 'periode_incomplete';
        ajouter(resume, [icone('indisponible', 15), 'Alertes non évaluées',
          el('small', { text: (incomplete ? 'Période choisie incomplète' : 'Pas de période précédente comparable')
            + ' : les indicateurs ne peuvent pas être comparés.' })]);
        return;
      }
      var indisponibles = (d.indicateurs || []).filter(function (i) { return i.statut === 'indisponible'; }).length;
      sec.setAttribute('data-op-niveau', indisponibles ? 'neutre' : 'calme');
      ajouter(resume, [icone(indisponibles ? 'indisponible' : 'normal', 15), 'Aucune alerte sur la période',
        el('small', { text: phrase('Aucun indicateur ne franchit son seuil par rapport au ' + precedente)
          + (indisponibles ? ' ' + indisponibles + ' ' + pluriel(indisponibles, 'indicateur non disponible', 'indicateurs non disponibles') + '.' : '') })]);
      return;
    }

    var nbAlertes = alertes.filter(function (a) { return a.niveau === 'alerte'; }).length;
    var nbSurveiller = alertes.length - nbAlertes;
    var titre = [];
    if (nbAlertes) { titre.push(nbAlertes + ' ' + pluriel(nbAlertes, 'alerte')); }
    if (nbSurveiller) { titre.push(nbSurveiller + ' ' + pluriel(nbSurveiller, 'indicateur') + ' à surveiller'); }
    sec.setAttribute('data-op-niveau', nbAlertes ? 'alerte' : 'surveiller');
    ajouter(resume, [titre.join(' · '),
      el('small', { text: plage(d.periode.debut, d.periode.fin, true) + ' comparé au ' + precedente })]);

    var liste = el('ul', { class: 'op-alertes-liste' });
    alertes.forEach(function (a) {
      var unite = a.unite === 'pct' ? 'pct' : 'nombre';
      var extra = null;
      if (a.taux_hors_essais) {
        var t = a.taux_hors_essais;
        extra = el('span', { class: 'op-alerte-extra' }, t.libelle + ' : ',
          el('strong', null, noeudValeur(t.valeur, 'pct')), ' contre ', noeudValeur(t.precedent, 'pct'),
          estNombre(t.variation) ? ' (' + variationTexte(t.variation, t.unite_variation) + ')' : null);
      }
      liste.appendChild(el('li', { class: 'op-alerte' },
        pastille(a.niveau, a.niveau_libelle),
        el('span', { class: 'op-alerte-libelle', text: a.libelle }),
        el('span', { class: 'op-alerte-valeur' }, noeudValeur(a.valeur, unite)),
        el('span', { class: 'op-alerte-prec' }, 'contre ', noeudValeur(a.precedent, unite)),
        el('span', { class: 'op-alerte-var', 'data-op-niveau': a.niveau }, noeudVariation(a.variation, a.unite_variation)),
        extra));
    });
    ctx.corps.appendChild(liste);

    // Explication du piège des essais gratuits, quand le taux de facturation est en alerte.
    var enEssai = (d.autres || []).filter(function (c) { return c.cle === 'en_essai'; })[0];
    var tauxEnAlerte = alertes.some(function (a) { return a.indicateur === 'taux_facturation'; });
    if (tauxEnAlerte && enEssai && estNombre(enEssai.valeur) && estNombre(enEssai.precedent) && enEssai.valeur > enEssai.precedent) {
      ctx.corps.appendChild(el('p', { class: 'op-alertes-note', text: 'Les abonnés en essai gratuit sont passés de '
        + nombre(enEssai.precedent, 0) + ' à ' + nombre(enEssai.valeur, 0)
        + ' : ils comptent dans les actifs mais ne peuvent pas encore être facturés, ce qui fait baisser le taux.' }));
    }
    boutonCsv(ctx, function () { return modeleAlertes(d); }, suffixePeriode(d, true));
  }

  function reinitialiserAlertes(sec) {
    sec.removeAttribute('data-op-niveau');
    vider(sec.querySelector('[data-op-resume]'));
  }

  // ---------- Bloc 2 : les 5 indicateurs prioritaires ----------

  function rendreIndicateurs(ctx) {
    var d = ctx.d;
    var cartes = el('div', { class: 'op-cartes' });
    (d.indicateurs || []).forEach(function (i) {
      var unite = i.unite === 'pct' ? 'pct' : 'nombre';
      var statut = { alerte: 'alerte', surveiller: 'surveiller', normal: 'normal' }[i.statut] || 'indisponible';
      var extra = [];
      if (i.cle === 'taux_facturation' && i.taux_hors_essais && statut === 'alerte') {
        var t = i.taux_hors_essais;
        extra.push(el('div', { class: 'op-kpi-extra' }, 'Hors essais gratuits : ', el('strong', null, noeudValeur(t.valeur, 'pct')),
          estNombre(t.precedent) ? ' (' + valeurTexte(t.precedent, 'pct') + (d.periode.duree === 1 ? ' la veille' : ' sur la période précédente') + ')' : null));
      }
      if (i.cle === 'actifs') {
        extra.push(el('div', { class: 'op-kpi-note', text: 'Au ' + jourMois(d.periode.fin) + ', essais gratuits compris' }));
      }
      if (i.seuil && estNombre(i.seuil.seuil) && i.seuil.seuil > 0) {
        extra.push(el('div', { class: 'op-kpi-note', text: (i.seuil.niveau === 'alerte' ? 'Alerte' : 'À surveiller') + ' au-delà de '
          + (i.seuil.sens === 'hausse' ? '+' : MOINS) + nombre(i.seuil.seuil, i.seuil.seuil % 1 ? 1 : 0) + NBSP + (i.seuil.unite === 'points' ? 'pts' : '%') }));
      }
      cartes.appendChild(el('article', { class: 'op-kpi', 'data-op-statut': statut, 'data-op-cle': i.cle },
        el('div', { class: 'op-kpi-tete' }, el('span', { class: 'op-kpi-libelle', text: i.libelle }), pastille(statut, i.statut_libelle)),
        el('div', { class: 'op-kpi-valeur' }, noeudValeur(i.valeur, unite)),
        el('div', { class: 'op-kpi-pied' },
          el('span', { class: 'op-kpi-var' }, estNombre(i.variation) ? variationTexte(i.variation, i.unite_variation) : ['Variation : ', nd()]),
          el('span', { class: 'op-kpi-prec' }, 'Période précédente : ', noeudValeur(i.precedent, unite))),
        extra,
        i.regle ? el('span', { class: 'op-sr', text: 'Règle : ' + i.regle }) : null));
    });
    ctx.corps.appendChild(cartes);
  }

  // ---------- Bloc 3 : autres chiffres ----------

  function petiteCarte(cle, libelle, valeur, precedent, variation, note) {
    return el('article', { class: 'op-kpi op-petite', 'data-op-cle': cle },
      el('span', { class: 'op-kpi-libelle', text: libelle }),
      el('div', { class: 'op-kpi-valeur' }, valeur),
      el('div', { class: 'op-kpi-pied' },
        el('span', { class: 'op-kpi-var' }, variation),
        el('span', { class: 'op-kpi-prec' }, 'Précédent : ', precedent)),
      note ? el('div', { class: 'op-kpi-note', text: note }) : null);
  }

  function rendreAutres(ctx) {
    var d = ctx.d, parCle = {};
    (d.autres || []).forEach(function (c) { parCle[c.cle] = c; });
    var cartes = el('div', { class: 'op-cartes' });
    var carte = function (c, libelle, note) {
      var unite = c.unite === 'pct' ? 'pct' : (c.unite === 'tnd' ? 'tnd' : 'nombre');
      return petiteCarte(c.cle, libelle || c.libelle, noeudValeur(c.valeur, unite), noeudValeur(c.precedent, unite),
        estNombre(c.variation) ? variationTexte(c.variation, c.unite_variation) : ['Variation : ', nd()], note);
    };

    if (parCle.taux_hors_essais) { cartes.appendChild(carte(parCle.taux_hors_essais)); }
    if (parCle.actifs_hors_essai) {
      var essai = parCle.en_essai;
      cartes.appendChild(carte(parCle.actifs_hors_essai, null, essai && estNombre(essai.valeur)
        ? nombre(essai.valeur, 0) + ' abonnés en essai gratuit au ' + jourMois(d.periode.fin) : null));
    }
    // Revenu : absent (et non « non disponible ») quand les revenus sont masqués pour le compte.
    var revenu = parCle.revenu_tnd;
    if (revenu && !S.masque && !revenu.masque) {
      cartes.appendChild(carte(revenu, 'Revenu', revenu.mention || S.boot.mention_revenus));
    }

    // Remises utilisées : source « usage », toutes offres.
    var usage = S.sources.usage;
    var noteUsage = 'Toutes offres : le filtre Offre ne s’applique pas';
    if (usage) {
      if (usage.statut === 'ok' && usage.donnees && usage.donnees.remises_utilisees) {
        var r = usage.donnees.remises_utilisees;
        cartes.appendChild(petiteCarte('remises_utilisees', r.libelle || 'Remises utilisées', noeudValeur(r.valeur, 'nombre'),
          noeudValeur(r.precedent, 'nombre'), estNombre(r.variation) ? variationTexte(r.variation, r.unite_variation) : ['Variation : ', nd()], noteUsage));
      } else if (usage.statut === 'erreur') {
        cartes.appendChild(el('article', { class: 'op-kpi op-petite', 'data-op-cle': 'remises_utilisees' },
          el('span', { class: 'op-kpi-libelle', text: 'Remises utilisées' }),
          etatErreur(usage.message, function () { charger('usage'); })));
      } else {
        cartes.appendChild(el('article', { class: 'op-kpi op-petite', 'data-op-cle': 'remises_utilisees', 'aria-busy': 'true' },
          el('span', { class: 'op-kpi-libelle', text: 'Remises utilisées' }), squelette('ligne')));
      }
    }
    ctx.corps.appendChild(cartes);
  }

  // ---------- Bloc 4 : semaine en cours et semaine précédente ----------

  function modeleSemaines(d) {
    return {
      colonnes: [{ titre: 'Jour' }, { titre: 'Date', type: 'jour' }, { titre: 'Nouveaux abonnés', type: 'nombre' },
        { titre: 'Date (semaine précédente)', type: 'jour' }, { titre: 'Nouveaux abonnés (semaine précédente)', type: 'nombre' },
        { titre: 'Variation', csv: 'Variation (%)', type: 'var_pct' }],
      lignes: d.points.map(function (p) {
        return [p.jour_semaine.charAt(0).toUpperCase() + p.jour_semaine.slice(1), p.jour, p.nouveaux, p.jour_precedent, p.nouveaux_precedent, p.variation];
      })
    };
  }

  function rendreSemaines(ctx) {
    var d = ctx.d, boot = S.boot;
    var enCours = d.courante.debut <= boot.aujourdhui && boot.aujourdhui <= d.courante.fin;
    var nomCourante = 'Semaine du ' + jourMois(d.courante.debut) + (enCours ? ' (en cours)' : '');
    var nomPrecedente = 'Semaine du ' + jourMois(d.precedente.debut);
    var courante = d.points.map(function (p) { return p.nouveaux; });
    var precedente = d.points.map(function (p) { return p.nouveaux_precedent; });

    ctx.corps.appendChild(legende([{ libelle: nomCourante, couleur: C.bleu }, { libelle: nomPrecedente, couleur: C.gris, pointille: true }]));
    if (toutesNulles([{ valeurs: courante }, { valeurs: precedente }])) {
      ctx.corps.appendChild(el('p', { class: 'op-note' }, 'Nouveaux abonnés de ces deux semaines : ', nd(), '.'));
    } else {
      graphique(ctx, 'Nouveaux abonnés par jour, semaine du ' + dateCourte(d.courante.debut) + ' comparée à la semaine du ' + dateCourte(d.precedente.debut), {
        type: 'line',
        data: {
          labels: d.points.map(function (p) { return JOURS_COURTS[p.jour_semaine] || p.jour_semaine; }),
          datasets: [serieLigne(nomCourante, C.bleu, courante), serieLigne(nomPrecedente, C.gris, precedente, { pointille: true, ordre: 1 })]
        },
        options: optionsGraphique({
          margeHaut: 22,
          format: function (v) { return nombre(v, 0); },
          titreInfobulle: function (i) { var p = d.points[i]; return jourMois(p.jour) + ' / ' + jourMois(p.jour_precedent); },
          etiquettes: { textes: d.points.map(function (p) { return estNombre(p.nouveaux) && estNombre(p.variation) ? variationTexte(p.variation, 'pct', 0) : ''; }) }
        }),
        plugins: [greffonEtiquettes]
      }, 'grand');
    }
    ctx.corps.appendChild(detailsDonnees(function () { return modeleSemaines(d); }, { largeurMin: 620, legende: 'Nouveaux abonnés par jour, deux semaines' }));
    ctx.corps.appendChild(el('p', { class: 'op-avertissement', text: d.avertissement || boot.avertissement_communication }));
    boutonCsv(ctx, function () { return modeleSemaines(d); }, d.courante.debut + '_' + d.courante.fin + (d.offre && d.offre !== 'Toutes' ? '_offre-' + slug(d.offre) : ''));
  }

  // ---------- Bloc 5 : détail jour par jour ----------

  function modeleDetail(d) {
    var revenus = !S.masque;
    var champs = ['nouveaux', 'desabonnes', 'actifs', 'facturations', 'taux', 'taux_hors_essais'].concat(revenus ? ['revenu_tnd'] : []);
    var colonnes = [{ titre: 'Jour', type: 'jour' }, { titre: 'Nouveaux', type: 'nombre' }, { titre: 'Désabonnés', type: 'nombre' },
      { titre: 'Actifs', type: 'nombre' }, { titre: 'Facturations', type: 'nombre' }, { titre: 'Taux', csv: 'Taux (%)', type: 'pct' },
      { titre: 'Taux hors essais', csv: 'Taux hors essais (%)', type: 'pct' }];
    if (revenus) { colonnes.push({ titre: 'Revenu (TND)', type: 'tnd' }); }
    var ligne = function (titre, valeurs) {
      return [{ texte: titre }].concat(champs.map(function (c) { return valeurs ? valeurs[c] : null; }));
    };
    var variation = [{ texte: 'Variation', csv: 'Variation (% ; points pour les taux)' }].concat(champs.map(function (c) {
      return { v: d.detail.variation ? d.detail.variation[c] : null, t: (c === 'taux' || c === 'taux_hors_essais') ? 'var_points' : 'var_pct' };
    }));
    return {
      colonnes: colonnes,
      lignes: d.detail.jours.map(function (j) { return [j.jour].concat(champs.map(function (c) { return j.disponible === false ? null : j[c]; })); }),
      pied: [ligne('Total', d.detail.total), ligne('Période précédente', d.detail.precedent), variation]
    };
  }

  function rendreDetail(ctx) {
    var d = ctx.d;
    if (d.jours_manquants && d.jours_manquants.length) {
      ctx.corps.appendChild(el('p', { class: 'op-bandeau', text: d.jours_manquants.length + ' '
        + pluriel(d.jours_manquants.length, 'jour') + ' de la période sans chiffres enregistrés : affichés « non disponible ».' }));
    }
    ctx.corps.appendChild(tableau(modeleDetail(d), { cadre: 'op-table-cadre--haut', largeurMin: 640, legende: 'Détail jour par jour' }));
    ctx.corps.appendChild(el('p', { class: 'op-note', text: 'Actifs : valeur du dernier jour de la période.'
      + (S.masque ? '' : ' Revenu ' + (d.mention_revenus || S.boot.mention_revenus) + '.') }));
    boutonCsv(ctx, function () { return modeleDetail(d); }, suffixePeriode(d, true));
  }

  // ---------- Blocs 6 à 9 : séries par jour ----------

  function modeleSeries(d, series, type, titreCsv) {
    return {
      colonnes: [{ titre: 'Jour', type: 'jour' }].concat(series.map(function (s) {
        return { titre: s.nom, csv: titreCsv ? s.nom + ' ' + titreCsv : s.nom, type: type };
      })),
      lignes: d.series.jours.map(function (jour, i) { return [jour].concat(series.map(function (s) { return s.valeurs[i]; })); })
    };
  }

  /** Lundi (AAAA-MM-JJ) de la semaine d'un jour. */
  function lundiDe(iso) {
    var d = decoupe(iso);
    var t = new Date(Date.UTC(d.a, d.m - 1, d.j));
    t.setUTCDate(t.getUTCDate() - ((t.getUTCDay() + 6) % 7));
    return t.toISOString().slice(0, 10);
  }

  /**
   * Regroupe des séries journalières par semaine (du lundi au dimanche) : somme des jours connus,
   * null si aucun jour de la semaine n'a de chiffre. Sert aux barres des longues périodes.
   */
  function parSemaine(jours, series) {
    var semaines = [], courante = null;
    jours.forEach(function (jour, i) {
      var lundi = lundiDe(jour);
      if (!courante || courante.lundi !== lundi) { courante = { lundi: lundi, debut: jour, fin: jour, indices: [] }; semaines.push(courante); }
      courante.fin = jour;
      courante.indices.push(i);
    });
    return {
      semaines: semaines,
      series: series.map(function (s) {
        return {
          nom: s.nom, couleur: s.couleur, legende: s.legende,
          valeurs: semaines.map(function (sem) {
            var somme = 0, connus = 0;
            sem.indices.forEach(function (i) { if (estNombre(s.valeurs[i])) { somme += s.valeurs[i]; connus++; } });
            return connus ? Math.round(somme * 1000) / 1000 : null;
          })
        };
      })
    };
  }

  function blocSeries(ctx, o) {
    var d = ctx.d;
    var jours = d.series.jours;
    // Barres : au-delà de SEUIL_HEBDO jours, une barre par semaine (sinon elles font moins d'un pixel).
    var hebdo = o.barres && jours.length > SEUIL_HEBDO ? parSemaine(jours, o.series) : null;
    var tracees = hebdo ? hebdo.series : o.series;
    var categories = hebdo ? hebdo.semaines.length : jours.length;
    ctx.corps.appendChild(legende(o.series.map(function (s) { return { libelle: s.legende || s.nom, couleur: s.couleur }; })));
    if (toutesNulles(o.series)) {
      ctx.corps.appendChild(el('p', { class: 'op-note' }, 'Chiffres de la période : ', nd(), '.'));
    } else {
      graphique(ctx, o.libelle + (hebdo ? ' (regroupés par semaine)' : '') + ', ' + d.periode.libelle, {
        type: o.barres ? 'bar' : 'line',
        data: {
          labels: hebdo ? hebdo.semaines.map(function (s) { return jourMois(s.debut); }) : jours.map(jourMois),
          datasets: tracees.map(function (s) {
            return o.barres ? serieBarres(s.nom, s.couleur, s.valeurs, { empile: o.empile, categories: categories }) : serieLigne(s.nom, s.couleur, s.valeurs, { sansPoints: jours.length > 45 });
          })
        },
        options: optionsGraphique({
          empile: o.empile, format: o.format, formatAxe: o.formatAxe, maxSuggere: o.maxSuggere, decimales: o.decimales,
          centre: o.barres || jours.length < 3,   // un ou deux jours : points au milieu, pas collés à l'axe
          titreInfobulle: function (i) {
            if (!hebdo) { return dateCourte(jours[i]); }
            var s = hebdo.semaines[i];
            return s ? 'Semaine du ' + plage(s.debut, s.fin).replace(' ' + TIRET + ' ', ' au ') : '';
          }
        })
      });
      if (hebdo) {
        ctx.corps.appendChild(el('p', { class: 'op-note op-note-hebdo', text: 'Période de plus de ' + SEUIL_HEBDO
          + ' jours : une barre par semaine (somme des jours). Le détail par jour reste dans « Voir les données du graphique » et dans le CSV.' }));
      }
    }
    ctx.corps.appendChild(detailsDonnees(function () { return modeleSeries(d, o.series, o.type, o.titreCsv); }, { legende: o.libelle }));
    if (o.note) { ctx.corps.appendChild(el('p', { class: 'op-note', text: o.note })); }
    boutonCsv(ctx, function () { return modeleSeries(d, o.series, o.type, o.titreCsv); }, suffixePeriode(d, true));
  }

  function seriesParOffre(liste) {
    return (liste || []).map(function (s) { return { nom: s.offre, couleur: COULEURS_OFFRES[s.offre] || C.gris, valeurs: s.valeurs || [] }; });
  }

  function rendreRevenusOffres(ctx) {
    if (S.masque) { ctx.sec.hidden = true; return; }
    blocSeries(ctx, {
      libelle: 'Revenus par jour et par offre, en dinars', series: seriesParOffre(ctx.d.series.revenus_par_offre),
      barres: true, empile: true, type: 'tnd', titreCsv: '(TND)', decimales: true,
      format: function (v) { return valeurTexte(v, 'tnd'); }
    });
  }

  function rendreActifsOffres(ctx) {
    blocSeries(ctx, {
      libelle: 'Abonnés actifs par jour et par offre', series: seriesParOffre(ctx.d.series.actifs_par_offre),
      type: 'nombre', format: function (v) { return nombre(v, 0); }
    });
  }

  function rendreTaux(ctx) {
    var t = ctx.d.series.taux_facturation || {};
    blocSeries(ctx, {
      libelle: 'Taux de facturation par jour, avec et hors essais gratuits',
      series: [{ nom: 'Taux de facturation', couleur: C.bleu, valeurs: t.taux || [] }, { nom: 'Taux hors essais gratuits', couleur: C.orange, valeurs: t.taux_hors_essais || [] }],
      type: 'pct', titreCsv: '(%)', decimales: true,
      format: function (v) { return valeurTexte(v, 'pct'); },
      formatAxe: function (v) { return nombre(v, decimalesAxe(v)) + NBSP + '%'; },
      note: 'Un nouvel abonné a 3 jours d’essai gratuit : il compte dans les actifs mais ne peut pas être facturé. Une campagne réussie fait donc baisser le taux.'
    });
  }

  function rendreNouveauxDesabonnes(ctx) {
    var n = ctx.d.series.nouveaux_desabonnes || {};
    blocSeries(ctx, {
      libelle: 'Nouveaux abonnés et désabonnés par jour',
      series: [{ nom: 'Nouveaux abonnés', couleur: C.bleu, valeurs: n.nouveaux || [] }, { nom: 'Désabonnés', couleur: C.orange, valeurs: n.desabonnes || [] }],
      barres: true, type: 'nombre', format: function (v) { return nombre(v, 0); }
    });
  }

  // ---------- Bloc 10 : nouveaux abonnés par heure ----------

  function modeleHeures(d) {
    var lignes = [];
    d.courante.forEach(function (jour, i) {
      var prec = d.precedents[i] || null;
      for (var h = 0; h < 24; h++) {
        lignes.push([jour.jour, { texte: h + ' h', csv: String(h) }, jour.heures ? jour.heures[h] : null,
          { v: prec ? prec.jour : null, t: 'jour' }, prec && prec.heures ? prec.heures[h] : null]);
      }
    });
    return {
      colonnes: [{ titre: 'Jour', type: 'jour' }, { titre: 'Heure' }, { titre: 'Nouveaux abonnés', type: 'nombre' },
        { titre: 'Jour (période précédente)', type: 'jour' }, { titre: 'Nouveaux abonnés (période précédente)', type: 'nombre' }],
      lignes: lignes
    };
  }

  function rendreHeures(ctx) {
    var d = ctx.d, boot = S.boot;
    var jours = d.courante || [], nbJours = jours.length;
    var aplatir = function (liste) {
      var sortie = [];
      for (var i = 0; i < nbJours; i++) {
        var heures = liste[i] && liste[i].heures ? liste[i].heures : null;
        for (var h = 0; h < 24; h++) { sortie.push(heures ? heures[h] : null); }
      }
      return sortie;
    };
    var courante = aplatir(jours), precedente = aplatir(d.precedents || []);
    var communications = d.communications || [];
    // Sans période précédente comparable (ou sans donnée horaire pour elle), ni légende ni courbe grise.
    var avecPrecedente = !toutesNulles([{ valeurs: precedente }]);
    var elements = [{ libelle: 'Période choisie (' + plage(d.periode.debut, d.periode.fin, true) + ')', couleur: C.bleu }];
    if (avecPrecedente) {
      elements.push({ libelle: 'Période précédente (' + plage(d.precedente.debut, d.precedente.fin, true) + ')', couleur: C.gris, pointille: true });
    }
    if (communications.length) { elements.push({ libelle: 'Date de communication', couleur: C.encre, pointille: true }); }
    ctx.corps.appendChild(legende(elements));

    // Liste des dates de communication : lue par les lecteurs d'écran, et affichée (numérotée) sous le
    // graphique quand les étiquettes sont trop serrées pour y tenir sans se recouvrir.
    var listeReperes = communications.length ? el('ol', { class: 'op-reperes-liste op-sr', 'aria-label': 'Dates de communication' },
      communications.map(function (c) {
        return el('li', { text: c.libelle + ' · ' + dateCourte(c.date) + ' à ' + heureTexte(c.heure)
          + (c.serie === 'precedente' ? ' (période précédente)' : '') });
      })) : null;

    if (toutesNulles([{ valeurs: courante }, { valeurs: precedente }])) {
      ctx.corps.appendChild(el('p', { class: 'op-note' }, 'Nouveaux abonnés par heure : ', nd(), '.'));
    } else {
      var etiquettes = [];
      for (var i = 0; i < nbJours * 24; i++) { etiquettes.push(i); }
      var series = [serieLigne('Période choisie', C.bleu, courante, { sansPoints: true })];
      if (avecPrecedente) { series.push(serieLigne('Période précédente', C.gris, precedente, { sansPoints: true, pointille: true, ordre: 1 })); }
      graphique(ctx, 'Nouveaux abonnés par heure, ' + d.periode.libelle
        + (avecPrecedente ? ', comparés à la période précédente (' + d.precedente.libelle + ')' : ', sans période précédente comparable')
        + ', avec les dates de communication', {
        type: 'line',
        data: { labels: etiquettes, datasets: series },
        options: optionsGraphique({
          margeHaut: 8,
          format: function (v) { return nombre(v, 0); },
          titreInfobulle: function (index) {
            var jour = jours[Math.floor(index / 24)];
            return (jour ? jourMois(jour.jour) : '') + ' · ' + (index % 24) + NBSP + 'h';
          },
          graduationsX: {
            autoSkip: false,
            callback: function (valeur, index) {
              var heure = index % 24, rang = Math.floor(index / 24);
              if (nbJours === 1) { return heure % 6 === 0 ? heure + NBSP + 'h' : null; }
              var largeur = this.chart && this.chart.width ? this.chart.width : 800;
              var pas = Math.max(1, Math.ceil(nbJours / Math.max(2, Math.floor(largeur / 84))));
              return heure === 12 && rang % pas === 0 ? jourMois(jours[rang].jour) : null;
            }
          }
        }),
        plugins: [greffonReperes(communications.map(function (c) {
          return {
            index: c.index_jour * 24 + c.index_heure,
            precedent: c.serie === 'precedente',
            texte: c.libelle + ' · ' + jourMois(c.date) + ' ' + heureTexte(c.heure)
          };
        }), function (compact) {
          if (listeReperes) { listeReperes.classList.toggle('op-sr', !compact); }
        })]
      }, 'grand');
    }
    if (listeReperes) { ctx.corps.appendChild(listeReperes); }
    ctx.corps.appendChild(detailsDonnees(function () { return modeleHeures(d); }, { largeurMin: 620, legende: 'Nouveaux abonnés par heure' }));
    ctx.corps.appendChild(el('p', { class: 'op-avertissement', text: d.avertissement || boot.avertissement_communication }));
    boutonCsv(ctx, function () { return modeleHeures(d); }, suffixePeriode(d, true));
  }

  // ---------- Bloc 11 : conversion après essai gratuit ----------

  /*
   * Seuls les jours d'inscription vieux d'au moins 8 jours sont affichés (cahier des charges, 6.5) :
   * les jours encore en période d'observation sont annoncés dans le bandeau, pas dans le tableau.
   * Si aucun jour de la période n'est complet, on montre les derniers jours complets (période précédente).
   */
  function ligneConversion(j) {
    return [j.jour, j.inscrits, j.factures_7j, { v: j.taux, t: 'pct' }];
  }

  function horsObservation(jours) {
    return (jours || []).filter(function (j) { return j.statut !== 'en_observation'; });
  }

  /** Jours complets de la période précédente, montrés quand toute la période choisie est en observation. */
  function joursDeRepli(d) {
    return (d.jours_precedents || []).filter(function (j) { return j.statut === 'disponible'; });
  }

  /**
   * Total des lignes affichées en repli. Le total « precedent » de l'API est vide dès qu'un seul jour
   * de la période précédente est encore en observation : il ne correspond donc pas aux lignes montrées.
   */
  function totalDesJours(jours) {
    var inscrits = 0, factures = 0, connus = 0;
    jours.forEach(function (j) {
      if (estNombre(j.inscrits) && estNombre(j.factures_7j)) { inscrits += j.inscrits; factures += j.factures_7j; connus++; }
    });
    if (!connus) { return null; }
    return { inscrits: inscrits, factures_7j: factures, taux: inscrits > 0 ? Math.round(factures / inscrits * 1000) / 10 : null };
  }

  function modeleConversion(d, repli) {
    var total = function (titre, t) { return [{ texte: titre }, t ? t.inscrits : null, t ? t.factures_7j : null, { v: t ? t.taux : null, t: 'pct' }]; };
    return {
      colonnes: [{ titre: 'Jour d’inscription', type: 'jour' }, { titre: 'Inscrits', type: 'nombre' },
        { titre: 'Facturés en ' + (d.fenetre_jours || 7) + ' jours', type: 'nombre' }, { titre: 'Conversion', csv: 'Conversion (%)', type: 'pct' }],
      lignes: (repli ? joursDeRepli(d) : horsObservation(d.jours)).map(ligneConversion),
      pied: repli
        ? [total('Total', totalDesJours(joursDeRepli(d)))]
        : [total('Total des jours complets', d.total), total('Période précédente', d.precedent),
          [{ texte: 'Variation', csv: 'Variation (points)' }, { texte: '\u2014', csv: '' }, { texte: '\u2014', csv: '' }, { v: d.variation, t: 'var_points' }]]
    };
  }

  function rendreConversion(ctx) {
    var d = ctx.d;
    var observes = d.jours.filter(function (j) { return j.statut === 'en_observation'; });
    var complets = d.jours.filter(function (j) { return j.statut === 'disponible'; });
    var precedents = joursDeRepli(d);
    // Toute la période est encore en observation : on montre les derniers jours complets (période précédente).
    var repli = !complets.length && observes.length === d.jours.length && precedents.length > 0;

    if (observes.length) {
      var premier = observes.map(function (j) { return j.disponible_le; }).filter(Boolean).sort()[0];
      ctx.corps.appendChild(el('p', { class: 'op-bandeau', text: 'Les inscrits du '
        + plage(observes[0].jour, observes[observes.length - 1].jour, true).replace(' ' + TIRET + ' ', ' au ')
        + ' sont encore en période d’observation' + (premier ? ' (premier résultat le ' + jourMois(premier) + ')' : '') + '.'
        + (repli ? ' ' + phrase((precedents.length > 1 ? 'Derniers jours complets affichés : ' : 'Dernier jour complet affiché : ')
          + plage(precedents[0].jour, precedents[precedents.length - 1].jour, true)) : '') }));
    }

    var traces = repli ? precedents : complets;
    if (traces.length && toutesNulles([{ valeurs: traces.map(function (j) { return j.taux; }) }])) {
      ctx.corps.appendChild(el('p', { class: 'op-note' }, 'Conversion après essai gratuit : ', nd(), '.'));
    } else if (traces.length) {
      graphique(ctx, 'Conversion après essai gratuit par jour d’inscription, '
        + (repli ? plage(precedents[0].jour, precedents[precedents.length - 1].jour) : d.periode.libelle), {
        type: 'line',
        data: {
          labels: traces.map(function (j) { return jourMois(j.jour); }),
          datasets: [serieLigne('Conversion', C.bleu, traces.map(function (j) { return j.taux; }), { sansPoints: traces.length > 45 })]
        },
        options: optionsGraphique({
          decimales: true,
          format: function (v) { return valeurTexte(v, 'pct'); },
          formatAxe: function (v) { return nombre(v, decimalesAxe(v)) + NBSP + '%'; },
          centre: traces.length < 3,
          titreInfobulle: function (i) { return 'Inscrits du ' + dateCourte(traces[i].jour); }
        })
      }, 'petit');
    } else {
      ctx.corps.appendChild(el('p', { class: 'op-note' }, 'Conversion sur la période : ', nd(), '.'));
    }
    var modele = modeleConversion(d, repli);
    if (modele.lignes.length) {
      ctx.corps.appendChild(tableau(modele, { cadre: 'op-table-cadre--haut op-table-cadre--moyen', classe: 'op-table--serre', largeurMin: 420,
        legende: 'Conversion après essai gratuit' + (repli ? ', ' + plage(precedents[0].jour, precedents[precedents.length - 1].jour) : '') }));
    }
    ctx.corps.appendChild(el('p', { class: 'op-note', text: 'Conversion : nouveaux abonnés facturés au moins une fois en '
      + (d.fenetre_jours || 7) + ' jours. Un jour d’inscription s’affiche au bout de ' + (d.maturite_jours || 8) + ' jours.' }));
    if (modele.lignes.length) {
      boutonCsv(ctx, function () { return modeleConversion(d, repli); },
        repli ? precedents[0].jour + '_' + precedents[precedents.length - 1].jour + (d.offre && d.offre !== 'Toutes' ? '_offre-' + slug(d.offre) : '') : suffixePeriode(d, true));
    }
  }

  // ---------- Bloc 12 : prélèvements du matin ----------

  function modelePrelevements(d) {
    var montants = !S.masque;
    var parRole = {};
    (d.lignes || []).forEach(function (l) { parRole[l.role] = l; });
    var ligne = function (l, titre) {
      var cellules = [{ texte: titre + ' · ' + jourMois(l.jour), csv: titre + ' ' + dateFr(l.jour) }, l.reussis, l.echoues];
      if (montants) { cellules.push(l.montant_tnd); }
      cellules.push({ v: l.taux_reussite, t: 'pct' });
      return cellules;
    };
    var v = d.variation || {};
    var variation = [{ texte: 'Variation', csv: 'Variation (% ; points pour le taux)' }, { v: v.reussis, t: 'var_pct' }, { v: v.echoues, t: 'var_pct' }];
    if (montants) { variation.push({ v: v.montant_tnd, t: 'var_pct' }); }
    variation.push({ v: v.taux_reussite, t: 'var_points' });
    var colonnes = [{ titre: 'Jour, avant ' + heureTexte(d.heure) }, { titre: 'Réussis', type: 'nombre' }, { titre: 'Échoués', type: 'nombre' }];
    if (montants) { colonnes.push({ titre: 'Montant (TND)', csv: 'Montant (TND, TTC avant partage avec l\'opérateur)', type: 'tnd' }); }
    colonnes.push({ titre: 'Taux de réussite', csv: 'Taux de réussite (%)', type: 'pct' });
    var lignes = [];
    if (parRole.aujourdhui) { lignes.push(ligne(parRole.aujourdhui, 'Aujourd’hui')); }
    if (parRole.veille) { lignes.push(ligne(parRole.veille, 'Hier')); }
    return { colonnes: colonnes, lignes: lignes, pied: [variation] };
  }

  /** Message de l'API quand la base source est en retard (blocs calculés en direct). */
  function bandeauSource(d) {
    var source = d && d.source;
    if (!source || !source.message) { return null; }
    return el('p', { class: 'op-bandeau op-bandeau--source', role: 'note' }, icone('alerte', 14), ' ' + source.message);
  }

  /** « Source à jour jusqu'à 15 h 27 » (avec le jour si ce n'est pas aujourd'hui). */
  function fraicheurTexte(d) {
    var source = d && d.source;
    var m = source ? /^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/.exec(source.a_jour_jusqua || '') : null;
    if (!m) { return null; }
    return 'Source à jour jusqu’à ' + (m[1] === d.aujourdhui ? '' : 'au ' + jourMois(m[1]) + ', ') + heureTexte(m[2]) + '.';
  }

  var DELAI_SAISIE_HEURE = 1000;   // pause après la dernière modification de l'heure avant de recharger

  /**
   * Ligne de saisie de l'heure du bloc 12, créée une seule fois (data-op-fixe) : elle n'est pas
   * reconstruite quand les chiffres du bloc sont rafraîchis. Le bloc est rechargé à la sortie du
   * champ, sur Entrée, ou après une pause : jamais entre la saisie des heures et celle des minutes.
   */
  function ligneSaisieHeure(valeur) {
    var minuterie = null;
    var saisie = el('input', { type: 'time', id: 'op-heure', class: 'op-saisie', value: valeur || '', step: 60, 'aria-describedby': 'op-erreur-heure' });
    var demander = function (toutDeSuite) {
      clearTimeout(minuterie);
      var heure = /^\d{2}:\d{2}/.test(saisie.value) ? saisie.value.slice(0, 5) : null;
      if (!heure || heure === S.heureDemandee) { return; }   // saisie incomplète, ou heure déjà demandée
      // Champ seulement traversé au clavier : l'heure proposée par le serveur n'a pas été modifiée.
      if (!S.heureDemandee && heure === saisie.getAttribute('data-op-defaut')) { return; }
      S.heure = heure;
      var lancer = function () {
        if (S.heureDemandee === heure) { return; }
        S.heureDemandee = heure;
        charger('prelevements_matin');
      };
      if (toutDeSuite) { lancer(); } else { minuterie = setTimeout(lancer, DELAI_SAISIE_HEURE); }
    };
    saisie.addEventListener('input', function () { demander(false); });
    saisie.addEventListener('change', function () { demander(false); });
    saisie.addEventListener('blur', function () { demander(true); });
    saisie.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); demander(true); }
    });
    return el('div', { class: 'op-ligne-saisie', 'data-op-fixe': true },
      el('label', { class: 'op-champ', for: 'op-heure' }, 'Heure de comparaison', saisie),
      el('span', { class: 'op-note', text: 'Seul bloc qui montre la journée en cours.' }));
  }

  function rendrePrelevements(ctx) {
    var d = ctx.d;
    var erreur = ctx.src.erreurs && ctx.src.erreurs.heure ? ctx.src.erreurs.heure[0] : null;
    var saisie = ctx.corps.querySelector('#op-heure');
    if (!saisie) {
      ctx.corps.insertBefore(ligneSaisieHeure(S.heure || d.heure), ctx.corps.firstChild);
      saisie = ctx.corps.querySelector('#op-heure');
    } else if (document.activeElement !== saisie && !S.heure && d.heure) {
      saisie.value = d.heure;                     // heure par défaut du serveur, tant que rien n'a été saisi
    }
    if (!S.heure && d.heure) { saisie.setAttribute('data-op-defaut', d.heure); }
    saisie.setAttribute('aria-invalid', erreur ? 'true' : 'false');
    ctx.corps.appendChild(el('p', { class: 'op-erreur', id: 'op-erreur-heure', role: 'alert', hidden: !erreur, text: erreur || '' }));
    if (d.heure_plafonnee) {
      ctx.corps.appendChild(el('p', { class: 'op-note', text: 'Heure ramenée à ' + heureTexte(d.heure) + ' : la comparaison ne dépasse pas l’heure actuelle.' }));
    }
    ajouter(ctx.corps, bandeauSource(d));
    ctx.corps.appendChild(tableau(modelePrelevements(d), { cadre: 'op-table-cadre--pile', classe: 'op-table--pile', largeurMin: 0, legende: 'Prélèvements du matin, aujourd’hui et hier à la même heure' }));
    // Les montants portent toujours leur mention (cahier des charges, 9).
    if (!S.masque) {
      ctx.corps.appendChild(el('p', { class: 'op-note', text: 'Montant ' + (d.mention_revenus || S.boot.mention_revenus) + '.' }));
    }
    (d.notes || []).forEach(function (note) { ctx.corps.appendChild(el('p', { class: 'op-note', text: note })); });
    var fraicheur = d.source && d.source.message ? null : fraicheurTexte(d);   // le bandeau « source en retard » le dit déjà
    if (fraicheur) { ctx.corps.appendChild(el('p', { class: 'op-note op-fraicheur', text: fraicheur })); }
    boutonCsv(ctx, function () { return modelePrelevements(d); }, d.aujourdhui + '_avant-' + String(d.heure || '').replace(':', 'h'));
  }

  // ---------- Blocs 13 et 14 : usage ----------

  function modeleMarchands(d) {
    return {
      colonnes: [{ titre: 'Marchand' }, { titre: 'Catégorie' }, { titre: 'Remises', type: 'nombre' }, { titre: 'Clients', type: 'nombre' }],
      lignes: (d.marchands || []).map(function (m) {
        var categorie = m.categorie === null || m.categorie === undefined ? '' : String(m.categorie);
        // Sur téléphone, la colonne Catégorie est masquée : la catégorie est reprise sous le nom du marchand.
        return [{ noeud: function () { return [m.rang + '. ' + m.marchand, categorie ? el('small', { class: 'op-marchand-cat', text: categorie }) : null]; }, csv: m.marchand },
          { texte: categorie }, m.remises, m.clients];
      })
    };
  }

  function rendreMarchands(ctx) {
    var d = ctx.d;
    ajouter(ctx.corps, bandeauSource(d));
    if (!(d.marchands || []).length) {
      ctx.corps.appendChild(el('p', { class: 'op-note', text: 'Aucune remise utilisée sur la période.' }));
    } else {
      ctx.corps.appendChild(tableau(modeleMarchands(d), { classe: 'op-table--marchands', largeurMin: 460, legende: 'Top 20 des marchands' }));
    }
    ctx.corps.appendChild(el('p', { class: 'op-note', text: 'Une remise = un client, une offre, un jour. Aucun nom de client, aucun numéro.' }));
    if ((d.marchands || []).length) { boutonCsv(ctx, function () { return modeleMarchands(d); }, suffixePeriode(d, false)); }
  }

  function modeleCategories(d) {
    return {
      colonnes: [{ titre: 'Catégorie' }, { titre: 'Remises', type: 'nombre' }, { titre: 'Clients', type: 'nombre' },
        { titre: 'Remises (période précédente)', type: 'nombre' }, { titre: 'Variation', csv: 'Variation (%)', type: 'var_pct' }],
      lignes: (d.categories || []).map(function (c) { return [{ texte: c.categorie }, c.remises, c.clients, c.precedent, c.variation]; })
    };
  }

  function rendreCategories(ctx) {
    var d = ctx.d, categories = d.categories || [];
    ajouter(ctx.corps, bandeauSource(d));
    if (!categories.length) {
      ctx.corps.appendChild(el('p', { class: 'op-note', text: 'Aucune remise utilisée sur la période.' }));
      return;
    }
    var maximum = Math.max.apply(null, categories.map(function (c) { return estNombre(c.remises) ? c.remises : 0; })) || 1;
    var table = el('table', { class: 'op-table op-table--barres' },
      el('caption', { class: 'op-sr', text: 'Remises par catégorie, avec la variation' }),
      el('thead', { class: 'op-sr' }, el('tr', null, el('th', { scope: 'col', text: 'Catégorie' }), el('th', { scope: 'col', text: 'Part' }),
        el('th', { scope: 'col', text: 'Remises' }), el('th', { scope: 'col', text: 'Variation' }))));
    var corps = el('tbody');
    categories.forEach(function (c) {
      var part = estNombre(c.remises) ? Math.max(0, Math.min(100, c.remises / maximum * 100)) : 0;
      var barre = el('span', { class: 'op-barre', 'aria-hidden': 'true' }, el('span'));
      barre.firstChild.style.width = part.toFixed(0) + '%';
      corps.appendChild(el('tr', null,
        el('th', { scope: 'row', text: c.categorie }),
        el('td', { class: 'op-cellule-barre' }, barre),
        el('td', { class: 'op-fort' }, noeudValeur(c.remises, 'nombre')),
        el('td', { class: 'op-discret' }, estNombre(c.variation) ? variationTexte(c.variation, 'pct', 0) : nd())));
    });
    table.appendChild(corps);
    ctx.corps.appendChild(table);
    ctx.corps.appendChild(el('p', { class: 'op-note', text: d.comparaison && d.comparaison.comparable === false
      ? 'Pas de période précédente comparable.'
      : phrase('Variation par rapport au ' + plage(d.precedente.debut, d.precedente.fin, true)) }));
    boutonCsv(ctx, function () { return modeleCategories(d); }, suffixePeriode(d, false));
  }

  // ---------- Bloc 15 : contrôles de la migration ----------

  function libelleControle(c) {
    if (c.statut === 'conforme') { return c.statut_libelle || 'Conforme'; }
    if (c.statut === 'a_verifier') {
      var unite = c.code === 'F' ? pluriel(c.valeur, 'opération') : pluriel(c.valeur, 'client');
      return (c.statut_libelle || 'À vérifier') + (estNombre(c.valeur) ? ' · ' + nombre(c.valeur, 0) + ' ' + unite : '');
    }
    return c.statut_libelle || 'Non disponible';
  }

  function modeleMigration(d) {
    return {
      colonnes: [{ titre: 'Contrôle' }, { titre: 'Libellé' }, { titre: 'Valeur', type: 'nombre' }, { titre: 'Statut' }, { titre: 'Remarque' }],
      lignes: (d.controles || []).map(function (c) { return [{ texte: c.code }, { texte: c.libelle }, c.valeur, { texte: c.statut_libelle || '' }, { texte: c.note || '' }]; })
    };
  }

  function rendreMigration(ctx) {
    var d = ctx.d;
    ajouter(ctx.corps, bandeauSource(d));
    ctx.corps.appendChild(el('ul', { class: 'op-controles' }, (d.controles || []).map(function (c) {
      return el('li', { class: 'op-controle', 'data-op-statut': c.statut },
        el('span', { class: 'op-controle-code', text: c.code }),
        el('span', { class: 'op-controle-libelle' }, c.libelle, c.note ? el('small', { text: c.note }) : null),
        pastille(c.statut, libelleControle(c)));
    })));
    var bascule = d.migration_le || S.boot.migration_le;
    ctx.corps.appendChild(el('p', { class: 'op-note', text: 'Facturation passée de TIMWE à Playholding le ' + dateCourte(bascule)
      + ' à ' + heureTexte(String(bascule).slice(11, 16)) + '. Seuls les nombres sont affichés ; les listes de clients restent en interne.' }));
    boutonCsv(ctx, function () { return modeleMigration(d); }, suffixePeriode(d, false));
  }

  function definirBlocs() {
    var rendus = {
      alertes: { rendre: rendreAlertes, reinitialiser: reinitialiserAlertes },
      indicateurs: { rendre: rendreIndicateurs, squelette: 'cartes' },
      autres_chiffres: { rendre: rendreAutres, squelette: 'cartes' },
      semaines: { rendre: rendreSemaines },
      detail_jours: { rendre: rendreDetail },
      revenus_offres: { rendre: rendreRevenusOffres },
      actifs_offres: { rendre: rendreActifsOffres },
      taux_facturation: { rendre: rendreTaux },
      nouveaux_desabonnes: { rendre: rendreNouveauxDesabonnes },
      nouveaux_heure: { rendre: rendreHeures },
      conversion: { rendre: rendreConversion },
      prelevements_matin: { rendre: rendrePrelevements },
      marchands: { rendre: rendreMarchands },
      categories: { rendre: rendreCategories },
      migration: { rendre: rendreMigration }
    };
    S.boot.blocs.forEach(function (bloc) {
      if (!rendus[bloc.id]) { return; }
      BLOCS[bloc.id] = { bloc: bloc, source: bloc.api, rendre: rendus[bloc.id].rendre, squelette: rendus[bloc.id].squelette, reinitialiser: rendus[bloc.id].reinitialiser };
    });
  }

  // ====================================================================
  // En-tête et filtres
  // ====================================================================

  /**
   * « · calculées à 00 h 30 » : heure réelle du calcul (op_kpi_jour.calcule_le), jamais l'heure
   * prévue. Le jour est ajouté quand ce n'est pas le lendemain du dernier jour enregistré
   * (jour rattrapé plus tard, historique chargé en une fois). Vide si l'heure n'est pas connue.
   */
  function calculTexte(dernierJour, calculeLe) {
    var m = /^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/.exec(calculeLe || '');
    if (!m) { return ''; }
    var j = decoupe(dernierJour);
    var lendemain = new Date(Date.UTC(j.a, j.m - 1, j.j + 1)).toISOString().slice(0, 10);
    return ' · calculées ' + (m[1] === lendemain ? '' : 'le ' + dateCourte(m[1]) + ' ') + 'à ' + heureTexte(m[2], true);
  }

  function majEntete() {
    var src = S.sources.synthese, d = src.donnees, boot = S.boot;
    var arrete = $('op-arrete'), comparaison = $('op-comparaison'), resume = $('op-resume');
    if (!d) { return; }
    if (arrete) {
      arrete.textContent = d.dernier_jour_enregistre
        ? 'Données arrêtées au ' + dateCourte(d.dernier_jour_enregistre) + calculTexte(d.dernier_jour_enregistre, d.calcule_le)
        : 'Aucun chiffre enregistré pour l’instant';
    }
    var phrase = d.comparaison && d.comparaison.comparable
      ? 'Comparé au ' + plage(d.precedente.debut, d.precedente.fin) + ' (période précédente de même durée).'
      : ((d.comparaison && d.comparaison.message) || 'Pas de période précédente comparable') + '.';
    if (comparaison) { comparaison.textContent = phrase; }
    if (resume) {
      resume.textContent = 'Période : ' + plage(d.periode.debut, d.periode.fin) + ' · Offre : ' + d.offre + ' · ' + phrase;
    }
    // Un raccourci est résolu par le serveur : les champs de dates suivent sa réponse.
    if (S.filtres.raccourci && d.raccourci === S.filtres.raccourci && src.statut === 'ok') {
      S.filtres.debut = d.periode.debut;
      S.filtres.fin = d.periode.fin;
      majFiltres();
    }
  }

  function majFiltres() {
    var f = S.filtres;
    Array.prototype.forEach.call(racine.querySelectorAll('[data-op-raccourci]'), function (b) {
      b.setAttribute('aria-pressed', b.getAttribute('data-op-raccourci') === f.raccourci ? 'true' : 'false');
    });
    Array.prototype.forEach.call(racine.querySelectorAll('[data-op-offre]'), function (b) {
      b.setAttribute('aria-pressed', b.getAttribute('data-op-offre') === f.offre ? 'true' : 'false');
    });
    var debut = $('op-debut'), fin = $('op-fin'), liste = $('op-offre-select');
    if (debut && document.activeElement !== debut && f.debut) { debut.value = f.debut; }
    if (fin && document.activeElement !== fin && f.fin) { fin.value = f.fin; }
    if (liste) { liste.value = f.offre; }
  }

  /** Messages 422 du serveur, à côté du champ concerné. */
  function majErreursFiltres() {
    var erreurs = {};
    Object.keys(S.sources).forEach(function (cle) {
      var e = S.sources[cle].erreurs;
      if (!e) { return; }
      Object.keys(e).forEach(function (champ) { if (!erreurs[champ] && e[champ] && e[champ][0]) { erreurs[champ] = e[champ][0]; } });
    });
    [['debut', 'Du : '], ['fin', 'Au : ']].forEach(function (c) {
      var zone = $('op-erreur-' + c[0]), saisie = $('op-' + c[0]);
      if (!zone || !saisie) { return; }
      var message = erreurs[c[0]] || '';
      zone.hidden = !message;
      zone.textContent = message ? c[1] + message : '';
      saisie.setAttribute('aria-invalid', message ? 'true' : 'false');
    });
    var autre = $('op-erreur-filtres');
    if (autre) {
      var message = erreurs.offre || erreurs.raccourci || '';
      autre.hidden = !message;
      autre.textContent = message;
    }
  }

  function choisirRaccourci(code) {
    var r = S.boot.raccourcis.filter(function (x) { return x.code === code; })[0];
    if (!r) { return; }
    S.filtres.raccourci = code;
    S.filtres.debut = r.debut;
    S.filtres.fin = r.fin;
    majFiltres();
    planifier('dates');
  }

  function choisirOffre(code) {
    if (S.filtres.offre === code) { return; }
    S.filtres.offre = code;
    majFiltres();
    planifier('offre');
  }

  function lierFiltres() {
    $('op-raccourcis').addEventListener('click', function (e) {
      var bouton = e.target.closest ? e.target.closest('[data-op-raccourci]') : null;
      if (bouton) { choisirRaccourci(bouton.getAttribute('data-op-raccourci')); }
    });
    $('op-offres').addEventListener('click', function (e) {
      var bouton = e.target.closest ? e.target.closest('[data-op-offre]') : null;
      if (bouton) { choisirOffre(bouton.getAttribute('data-op-offre')); }
    });
    $('op-offre-select').addEventListener('change', function (e) { choisirOffre(e.target.value); });

    var surDate = function () {
      var debut = $('op-debut').value, fin = $('op-fin').value;
      var complete = function (v) { return /^(19|2\d)\d{2}-\d{2}-\d{2}$/.test(v) ? v : null; };  // année en cours de frappe : on attend
      S.filtres.raccourci = null;                 // une saisie de dates désélectionne le raccourci
      S.filtres.debut = complete(debut);
      S.filtres.fin = complete(fin);
      majFiltres();
      planifier('dates');
    };
    ['op-debut', 'op-fin'].forEach(function (id) {
      $(id).addEventListener('change', surDate);
      $(id).addEventListener('input', surDate);
    });
  }

  // ====================================================================
  // Vue : ordre et visibilité des blocs
  // ====================================================================

  function copieVue(vue) {
    return { blocs: (vue.blocs || []).slice(), masques: (vue.masques || []).slice(), raccourci: vue.raccourci, offre: vue.offre };
  }

  function blocPresent(id) { return !!section(id) && !(id === 'revenus_offres' && S.masque); }

  function appliquerVue() {
    var conteneur = $('op-blocs'), visibles = 0;
    S.vue.blocs.forEach(function (id) {
      var sec = section(id);
      if (!sec) { return; }
      conteneur.appendChild(sec);                 // remet les blocs dans l'ordre de la vue
      var masque = S.vue.masques.indexOf(id) !== -1 || !blocPresent(id);
      sec.hidden = masque;
      if (!masque) { visibles++; }
    });
    $('op-vide').hidden = visibles > 0;

    // Un bloc réaffiché dont la source n'a pas encore été demandée est chargé maintenant.
    if (S.pret) {
      Object.keys(S.sources).forEach(function (cle) {
        var src = S.sources[cle];
        if (src.statut === 'vide' && sourceUtile(cle)) { charger(cle); }
      });
      tracerEnAttente();
      redimensionner();
    }
  }

  // ---------- Personnaliser ----------

  var perso = { ouvert: false, retour: null };

  function etatPerso(message, ton) {
    var zone = $('op-perso-etat');
    zone.textContent = message || '';
    if (ton) { zone.setAttribute('data-op-ton', ton); } else { zone.removeAttribute('data-op-ton'); }
  }

  function construireListePerso(focus) {
    var liste = $('op-perso-liste');
    vider(liste);
    var presents = S.vue.blocs.filter(blocPresent);
    presents.forEach(function (id, rang) {
      var bloc = BLOCS[id].bloc;
      var masque = S.vue.masques.indexOf(id) !== -1;
      var case_ = el('input', { type: 'checkbox', id: 'op-perso-case-' + id, checked: !masque });
      case_.checked = !masque;
      case_.addEventListener('change', function () {
        var position = S.vue.masques.indexOf(id);
        if (case_.checked && position !== -1) { S.vue.masques.splice(position, 1); }
        if (!case_.checked && position === -1) { S.vue.masques.push(id); }
        S.vueModifiee = true;
        appliquerVue();
        construireListePerso('op-perso-case-' + id);
        etatPerso('Bloc « ' + bloc.titre + ' » ' + (case_.checked ? 'affiché' : 'masqué') + '. Pensez à enregistrer votre vue.', 'info');
      });
      var deplacer = function (sens) {
        return function () {
          var voisin = presents[rang + sens];
          if (!voisin) { return; }
          var a = S.vue.blocs.indexOf(id), b = S.vue.blocs.indexOf(voisin);
          S.vue.blocs[a] = voisin;
          S.vue.blocs[b] = id;
          S.vueModifiee = true;
          appliquerVue();
          var nouveau = rang + sens;
          var cible = 'op-perso-' + (sens < 0 ? 'haut' : 'bas') + '-' + id;
          if ((sens < 0 && nouveau === 0) || (sens > 0 && nouveau === presents.length - 1)) {
            cible = 'op-perso-' + (sens < 0 ? 'bas' : 'haut') + '-' + id;
          }
          construireListePerso(cible);
          etatPerso('Bloc « ' + bloc.titre + ' » en position ' + (nouveau + 1) + ' sur ' + presents.length + '. Pensez à enregistrer votre vue.', 'info');
        };
      };
      liste.appendChild(el('li', { class: 'op-perso-ligne', 'data-op-masque': masque ? '1' : '0' },
        el('label', { for: 'op-perso-case-' + id }, case_, el('span', { class: 'op-numero', text: bloc.numero }), el('span', { text: bloc.titre })),
        el('button', { type: 'button', class: 'op-btn op-btn--carre', id: 'op-perso-haut-' + id, 'aria-label': 'Monter ' + bloc.titre, disabled: rang === 0, on: { click: deplacer(-1) } }, icone('haut', 16)),
        el('button', { type: 'button', class: 'op-btn op-btn--carre', id: 'op-perso-bas-' + id, 'aria-label': 'Descendre ' + bloc.titre, disabled: rang === presents.length - 1, on: { click: deplacer(1) } }, icone('bas', 16))));
    });
    $('op-perso-raccourci').value = S.vue.raccourci;
    $('op-perso-offre').value = S.vue.offre;
    if (focus && $(focus)) { $(focus).focus(); }
  }

  function focalisables(conteneur) {
    return Array.prototype.filter.call(conteneur.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'),
      function (e) { return !e.disabled && e.offsetParent !== null; });
  }

  function ouvrirPerso() {
    if (perso.ouvert) { return; }
    perso.ouvert = true;
    perso.retour = document.activeElement;
    fermerMenuExport();
    etatPerso('');
    construireListePerso();
    $('op-perso-voile').hidden = false;
    document.documentElement.classList.add('op-modale');
    $('op-perso-fermer').focus();
  }

  function fermerPerso() {
    if (!perso.ouvert) { return; }
    perso.ouvert = false;
    $('op-perso-voile').hidden = true;
    document.documentElement.classList.remove('op-modale');
    if (perso.retour && perso.retour.focus && document.body.contains(perso.retour)) { perso.retour.focus(); }
    perso.retour = null;
  }

  /** Écriture (PUT, POST, DELETE) avec le jeton CSRF de la page. */
  function ecrire(methode, url, corps) {
    var jeton = S.boot.csrf;
    var meta = document.querySelector('meta[name="csrf-token"]');
    if (meta && meta.getAttribute('content')) { jeton = meta.getAttribute('content'); }
    return fetch(url, {
      method: methode,
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': jeton, 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
      body: corps === undefined ? undefined : JSON.stringify(corps)
    }).then(function (reponse) {
      return reponse.json().then(function (json) { return { ok: reponse.ok, statut: reponse.status, corps: json }; },
        function () { return { ok: reponse.ok, statut: reponse.status, corps: null }; });
    }, function () {
      return { ok: false, statut: 0, corps: { message: 'Connexion impossible. Vérifiez votre réseau, puis réessayez.' } };
    });
  }

  function lierPerso() {
    var tiroir = $('op-perso'), voile = $('op-perso-voile');
    $('op-btn-personnaliser').addEventListener('click', ouvrirPerso);
    $('op-perso-fermer').addEventListener('click', fermerPerso);
    voile.addEventListener('mousedown', function (e) { if (e.target === voile) { fermerPerso(); } });
    tiroir.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' || e.key === 'Esc') { e.preventDefault(); e.stopPropagation(); fermerPerso(); return; }
      if (e.key !== 'Tab') { return; }
      var liste = focalisables(tiroir);
      if (!liste.length) { e.preventDefault(); return; }
      var premier = liste[0], dernier = liste[liste.length - 1];
      if (e.shiftKey && (document.activeElement === premier || document.activeElement === tiroir)) { e.preventDefault(); dernier.focus(); }
      else if (!e.shiftKey && document.activeElement === dernier) { e.preventDefault(); premier.focus(); }
    });
    $('op-perso-raccourci').addEventListener('change', function (e) { S.vue.raccourci = e.target.value; S.vueModifiee = true; });
    $('op-perso-offre').addEventListener('change', function (e) { S.vue.offre = e.target.value; S.vueModifiee = true; });

    $('op-perso-enregistrer').addEventListener('click', function () {
      var bouton = $('op-perso-enregistrer');
      bouton.disabled = true;
      etatPerso('Enregistrement…', 'info');
      ecrire('PUT', S.boot.urls.vue, copieVue(S.vue)).then(function (r) {
        bouton.disabled = false;
        if (r.ok && r.corps && r.corps.vue) {
          S.vue = copieVue(r.corps.vue);
          S.vueModifiee = false;
          appliquerVue();
          construireListePerso('op-perso-enregistrer');
          etatPerso('Vue enregistrée sur votre compte.');
        } else {
          etatPerso(messageHttp(r.statut, r.corps), 'erreur');
        }
      });
    });

    $('op-perso-reinitialiser').addEventListener('click', function () {
      var bouton = $('op-perso-reinitialiser');
      bouton.disabled = true;
      etatPerso('Réinitialisation…', 'info');
      ecrire('DELETE', S.boot.urls.vue).then(function (r) {
        bouton.disabled = false;
        if (r.ok && r.corps) {
          S.vue = copieVue(r.corps.vue_defaut || S.boot.vue_defaut);
          S.vueModifiee = false;
          appliquerVue();
          construireListePerso('op-perso-reinitialiser');
          etatPerso('Vue par défaut rétablie.');
        } else {
          etatPerso(messageHttp(r.statut, r.corps), 'erreur');
        }
      });
    });
  }

  // ====================================================================
  // Réglages (comptes qui peuvent les modifier uniquement)
  // ====================================================================

  function etatReglages(message, ton) {
    var zone = $('op-reglages-etat');
    if (!zone) { return; }
    zone.hidden = !message;
    zone.textContent = message || '';
    if (ton) { zone.setAttribute('data-op-ton', ton); } else { zone.removeAttribute('data-op-ton'); }
  }

  function erreurReglages(r) {
    var corps = r.corps || {};
    var premiere = corps.errors ? Object.keys(corps.errors).map(function (k) { return corps.errors[k][0]; })[0] : null;
    etatReglages(premiere || messageHttp(r.statut, corps), 'erreur');
  }

  function lireReglage(url) {
    return fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
      .then(function (reponse) {
        return reponse.json().then(function (json) { return { ok: reponse.ok, statut: reponse.status, corps: json }; },
          function () { return { ok: false, statut: reponse.status, corps: null }; });
      }, function () { return { ok: false, statut: 0, corps: { message: 'Connexion impossible. Vérifiez votre réseau, puis réessayez.' } }; });
  }

  function ligneMessage(colonnes, message, reessayer) {
    return el('tr', null, el('td', { colspan: colonnes }, reessayer ? etatErreur(message, reessayer) : el('span', { class: 'op-attente', text: message })));
  }

  /**
   * Reconstruit les lignes d'un tableau des réglages sans faire perdre la saisie en cours : si le
   * focus est dans une de ses lignes, il y est remis (même champ, même texte en cours de frappe).
   */
  function avecSaisieConservee(corps, reconstruire) {
    var actif = document.activeElement;
    var saisie = actif && actif.id && corps.contains(actif) ? { id: actif.id, texte: actif.type === 'checkbox' ? null : actif.value } : null;
    reconstruire();
    var champ = saisie ? $(saisie.id) : null;
    if (!champ) { return; }
    if (saisie.texte !== null && saisie.texte !== undefined) { champ.value = saisie.texte; }
    champ.focus();
  }

  function rendreSeuils(p) {
    avecSaisieConservee($('op-seuils-corps'), function () { construireSeuils(p); });
  }

  function construireSeuils(p) {
    var corps = $('op-seuils-corps');
    vider(corps);
    S.reglages.seuils = p.seuils;
    (p.indicateurs || []).forEach(function (i) {
      var seuil = p.seuils[i.cle] || {};
      var unite = seuil.unite === 'points' ? 'pts' : '%';
      var saisie = el('input', {
        type: 'number', class: 'op-saisie', id: 'op-seuil-' + i.cle, min: 0, max: (S.reglages.options && S.reglages.options.seuil_max) || 1000,
        step: 'any', inputmode: 'decimal', value: estNombre(seuil.seuil) ? seuil.seuil : '', 'aria-label': 'Seuil, ' + i.libelle + ' (' + unite + ')',
        'data-op-seuil': i.cle
      });
      corps.appendChild(el('tr', null,
        el('th', { scope: 'row', text: i.libelle }),
        el('td', { 'data-op-libelle': 'Règle', text: i.regle || '' }),
        el('td', { 'data-op-libelle': 'Seuil' }, el('span', { class: 'op-seuil' }, saisie, el('span', { text: unite })), el('span', { class: 'op-champ-erreur', id: 'op-seuil-erreur-' + i.cle, hidden: true })),
        el('td', { 'data-op-libelle': 'Statut affiché' }, pastille(seuil.niveau, seuil.niveau === 'alerte' ? 'Alerte' : 'À surveiller'))));
    });
    $('op-seuils-defaut').disabled = !p.seuils_personnalises;
  }

  function erreursSeuils(erreurs) {
    Array.prototype.forEach.call(racine.querySelectorAll('[data-op-seuil]'), function (saisie) {
      var cle = saisie.getAttribute('data-op-seuil');
      var zone = $('op-seuil-erreur-' + cle);
      var message = erreurs && (erreurs[cle + '.seuil'] || erreurs[cle]) ? (erreurs[cle + '.seuil'] || erreurs[cle])[0] : '';
      zone.hidden = !message;
      zone.textContent = message;
      saisie.setAttribute('aria-invalid', message ? 'true' : 'false');
    });
  }

  function ligneCommunication(c) {
    var nouveau = !c.id;
    var cle = nouveau ? 'nouveau' : String(c.id);
    var champ = function (type, nom, valeur, libelle, extra) {
      var attributs = { type: type, class: 'op-saisie', value: valeur || '', 'aria-label': libelle, 'data-op-champ': nom, id: 'op-comm-' + nom + '-' + cle };
      Object.keys(extra || {}).forEach(function (k) { attributs[k] = extra[k]; });
      return [el('input', attributs), el('span', { class: 'op-champ-erreur', 'data-op-erreur': nom, hidden: true })];
    };
    var tr = el('tr', { 'data-op-comm': cle });
    var valeurs = function () {
      return { date: tr.querySelector('[data-op-champ="date"]').value, heure: tr.querySelector('[data-op-champ="heure"]').value, libelle: tr.querySelector('[data-op-champ="libelle"]').value };
    };
    var erreurs = function (liste) {
      ['date', 'heure', 'libelle'].forEach(function (nom) {
        var zone = tr.querySelector('[data-op-erreur="' + nom + '"]');
        var message = liste && liste[nom] ? liste[nom][0] : '';
        zone.hidden = !message;
        zone.textContent = message;
        tr.querySelector('[data-op-champ="' + nom + '"]').setAttribute('aria-invalid', message ? 'true' : 'false');
      });
    };
    var envoyer = function (methode, url, corps, succes) {
      erreurs(null);
      etatReglages('');
      ecrire(methode, url, corps).then(function (r) {
        if (r.ok && r.corps && r.corps.communications) {
          // Seule la ligne concernée est refaite : les autres gardent ce qui y est en cours de saisie.
          rendreCommunications(r.corps.communications, { ecrite: cle, conserver: true });
          etatReglages(succes);
          S.perime = true;
        } else {
          if (r.statut === 422 && r.corps && r.corps.errors) { erreurs(r.corps.errors); }
          erreurReglages(r);
        }
      });
    };
    var actions = nouveau
      ? [el('button', { type: 'button', class: 'op-btn op-btn--moyen op-btn--plein', 'data-op-action': 'ajouter', on: { click: function () {
          envoyer('POST', S.boot.urls.communications, valeurs(), 'Date de communication ajoutée.');
        } } }, 'Ajouter'),
        el('button', { type: 'button', class: 'op-btn op-btn--moyen', 'data-op-action': 'annuler', on: { click: function () {
          var corpsTable = tr.parentNode;
          corpsTable.removeChild(tr);
          if (!corpsTable.querySelector('[data-op-comm]')) { corpsTable.appendChild(ligneMessage(4, 'Aucune date de communication.')); }
          $('op-comms-ajouter').focus();
        } } }, 'Annuler')]
      : [el('button', { type: 'button', class: 'op-btn op-btn--moyen', 'data-op-action': 'enregistrer', 'aria-label': 'Enregistrer ' + c.libelle, on: { click: function () {
          envoyer('PUT', S.boot.urls.communications + '/' + encodeURIComponent(c.id), valeurs(), 'Date de communication enregistrée.');
        } } }, 'Enregistrer'),
        el('button', { type: 'button', class: 'op-btn op-btn--moyen op-btn--danger', 'data-op-action': 'supprimer', 'aria-label': 'Supprimer ' + c.libelle, on: { click: function () {
          if (!window.confirm('Supprimer la date de communication « ' + c.libelle + ' » ?')) { return; }
          envoyer('DELETE', S.boot.urls.communications + '/' + encodeURIComponent(c.id), undefined, 'Date de communication supprimée.');
        } } }, 'Supprimer')];
    var nomLigne = nouveau ? 'nouvelle date' : c.libelle;
    ajouter(tr, [
      el('td', { 'data-op-libelle': 'Date' }, el('span', { class: 'op-cellule-champ' }, champ('date', 'date', c.date, 'Date, ' + nomLigne))),
      el('td', { 'data-op-libelle': 'Heure' }, el('span', { class: 'op-cellule-champ' }, champ('time', 'heure', c.heure, 'Heure, ' + nomLigne, { step: 60 }))),
      el('td', { 'data-op-libelle': 'Libellé' }, el('span', { class: 'op-cellule-champ' }, champ('text', 'libelle', c.libelle, 'Libellé, ' + nomLigne, { maxlength: 120, placeholder: nouveau ? 'Exemple : Vidéo 3' : null }))),
      el('td', { 'data-op-libelle': 'Actions' }, el('div', { class: 'op-actions-ligne' }, actions))
    ]);
    return tr;
  }

  /**
   * Met à jour les lignes des dates de communication d'après la liste du serveur.
   *
   * - options.ecrite : clé de la ligne qui vient d'être enregistrée, ajoutée ou supprimée : elle est refaite.
   * - options.conserver : les autres lignes déjà affichées sont gardées telles quelles (saisie en cours
   *   comprise) ; sans cette option (ouverture des réglages), seule la ligne qui a le focus est gardée.
   * Le focus ne retombe jamais sur <body> : s'il était dans une ligne refaite, il va sur le même champ
   * ou le même bouton de la nouvelle ligne, sinon sur « Ajouter une date ».
   */
  function rendreCommunications(liste, options) {
    var o = options || {};
    var corps = $('op-comms-corps');
    var actif = document.activeElement;
    var ligneActive = actif && corps.contains(actif) && actif.closest ? actif.closest('[data-op-comm]') : null;
    var repere = ligneActive ? {
      cle: ligneActive.getAttribute('data-op-comm'), champ: actif.getAttribute('data-op-champ'), action: actif.getAttribute('data-op-action')
    } : null;

    var existantes = {};
    Array.prototype.forEach.call(corps.querySelectorAll('[data-op-comm]'), function (tr) { existantes[tr.getAttribute('data-op-comm')] = tr; });
    var gardee = function (cle, tr) { return !!tr && cle !== o.ecrite && (o.conserver || tr === ligneActive); };

    var ordre = liste.map(function (c) {
      var cle = String(c.id);
      return gardee(cle, existantes[cle]) ? existantes[cle] : ligneCommunication(c);
    });
    if (gardee('nouveau', existantes.nouveau)) { ordre.push(existantes.nouveau); }   // ajout en cours de saisie
    if (!ordre.length) { ordre.push(ligneMessage(4, 'Aucune date de communication.')); }

    Array.prototype.slice.call(corps.childNodes).forEach(function (noeud) { if (ordre.indexOf(noeud) === -1) { corps.removeChild(noeud); } });
    ordre.forEach(function (tr, i) { if (corps.childNodes[i] !== tr) { corps.insertBefore(tr, corps.childNodes[i] || null); } });

    if (!repere) { return; }
    if (document.body.contains(actif)) {
      if (document.activeElement !== actif) { actif.focus(); }   // ligne déplacée : le focus y revient
      return;
    }
    var ligne = corps.querySelector('[data-op-comm="' + repere.cle + '"]');
    var cible = ligne ? (repere.champ ? ligne.querySelector('[data-op-champ="' + repere.champ + '"]')
      : ligne.querySelector('[data-op-action="' + (repere.action || 'enregistrer') + '"]')) : null;
    (cible || $('op-comms-ajouter')).focus();
  }

  function rendreComptes(liste) {
    avecSaisieConservee($('op-comptes-corps'), function () { construireComptes(liste); });
  }

  function construireComptes(liste) {
    var corps = $('op-comptes-corps');
    vider(corps);
    if (!liste.length) { corps.appendChild(ligneMessage(4, 'Aucun compte.')); }
    liste.forEach(function (u) {
      var texte = el('span', { text: u.masquer_revenus ? 'Revenus masqués' : 'Revenus visibles' });
      var case_ = el('input', { type: 'checkbox', id: 'op-compte-' + u.id, 'aria-label': 'Masquer les revenus pour ' + u.nom, 'data-op-compte': u.id });
      case_.checked = !!u.masquer_revenus;
      case_.addEventListener('change', function () {
        var masquer = case_.checked;
        case_.disabled = true;
        etatReglages('');
        ecrire('PUT', S.boot.urls.utilisateurs + '/' + encodeURIComponent(u.id) + '/revenus', { masquer: masquer }).then(function (r) {
          case_.disabled = false;
          if (r.ok && r.corps && r.corps.utilisateur) {
            u.masquer_revenus = !!r.corps.utilisateur.masquer_revenus;
            case_.checked = u.masquer_revenus;
            texte.textContent = u.masquer_revenus ? 'Revenus masqués' : 'Revenus visibles';
            etatReglages('Revenus ' + (u.masquer_revenus ? 'masqués' : 'visibles') + ' pour ' + u.nom + '.');
            S.perime = true;
          } else {
            case_.checked = !masquer;
            erreurReglages(r);
          }
          case_.focus();
        });
      });
      var profil = [u.role_libelle || u.role || '', u.operateur || (u.plateforme === 'timwe_ooredoo' ? 'Équipe Ooredoo' : '')].filter(Boolean).join(' · ');
      corps.appendChild(el('tr', null,
        el('th', { scope: 'row' }, el('span', { class: 'op-compte-nom', text: u.nom }), el('span', { class: 'op-compte-courriel', text: u.email })),
        el('td', { 'data-op-libelle': 'Profil', text: profil }),
        el('td', { 'data-op-libelle': 'Droits', text: u.peut_gerer ? 'Lecture et réglages' : 'Lecture seule' }),
        el('td', { 'data-op-libelle': 'Masquer les revenus' }, el('label', { class: 'op-bascule' }, case_, texte))));
    });
  }

  function chargerReglages() {
    var urls = S.boot.urls;
    S.reglages = S.reglages || {};
    lireReglage(urls.parametres).then(function (r) {
      if (!r.ok || !r.corps) {
        var message = messageHttp(r.statut, r.corps);
        vider($('op-seuils-corps')); $('op-seuils-corps').appendChild(ligneMessage(4, message, chargerReglages));
        vider($('op-comms-corps')); $('op-comms-corps').appendChild(ligneMessage(4, message));
        return;
      }
      S.reglages.options = r.corps.options || {};
      rendreSeuils(r.corps);
      rendreCommunications(r.corps.communications || []);
    });
    lireReglage(urls.utilisateurs).then(function (r) {
      if (!r.ok || !r.corps) {
        vider($('op-comptes-corps'));
        $('op-comptes-corps').appendChild(ligneMessage(4, messageHttp(r.statut, r.corps), chargerReglages));
        return;
      }
      rendreComptes(r.corps.utilisateurs || []);
    });
  }

  function ouvrirReglages() {
    if (!S.boot.peut_gerer || !$('op-reglages')) { return; }
    fermerMenuExport();
    $('op-vue-principale').hidden = true;
    $('op-reglages').hidden = false;
    $('op-btn-reglages').setAttribute('aria-expanded', 'true');
    etatReglages('');
    chargerReglages();
    $('op-reglages-titre').focus();
  }

  function reglagesOuverts() { var vue = $('op-reglages'); return !!(vue && !vue.hidden); }

  /** Revient au tableau de bord. sansFocus : fermeture provoquée par un export, le focus ne bouge pas. */
  function fermerReglages(sansFocus) {
    if (!reglagesOuverts()) { return; }
    $('op-reglages').hidden = true;
    $('op-vue-principale').hidden = false;
    $('op-btn-reglages').setAttribute('aria-expanded', 'false');
    tracerEnAttente();
    redimensionner();
    if (S.perime) { chargerTout(); }           // un réglage a changé : les chiffres sont rafraîchis
    if (sansFocus !== true) { $('op-btn-reglages').focus(); }
  }

  function lierReglages() {
    if (!$('op-reglages') || !$('op-btn-reglages')) { return; }
    $('op-btn-reglages').addEventListener('click', function () {
      if ($('op-reglages').hidden) { ouvrirReglages(); } else { fermerReglages(); }
    });
    $('op-reglages-retour').addEventListener('click', function () { fermerReglages(); });

    $('op-seuils-enregistrer').addEventListener('click', function () {
      var seuils = {};
      Array.prototype.forEach.call(racine.querySelectorAll('[data-op-seuil]'), function (saisie) {
        var valeur = saisie.value === '' ? NaN : Number(String(saisie.value).replace(',', '.'));
        seuils[saisie.getAttribute('data-op-seuil')] = { seuil: isFinite(valeur) ? valeur : saisie.value };
      });
      erreursSeuils(null);
      etatReglages('');
      ecrire('PUT', S.boot.urls.seuils, { seuils: seuils }).then(function (r) {
        if (r.ok && r.corps && r.corps.seuils) {
          rendreSeuils(r.corps);
          etatReglages('Seuils enregistrés. Les alertes du tableau de bord en tiennent compte.');
          S.perime = true;
        } else {
          if (r.corps && r.corps.errors) { erreursSeuils(r.corps.errors); }
          erreurReglages(r);
        }
      });
    });

    $('op-seuils-defaut').addEventListener('click', function () {
      if (!window.confirm('Rétablir les seuils par défaut du cahier des charges ?')) { return; }
      etatReglages('');
      ecrire('DELETE', S.boot.urls.seuils).then(function (r) {
        if (r.ok && r.corps && r.corps.seuils) {
          rendreSeuils(r.corps);
          etatReglages('Seuils par défaut rétablis.');
          S.perime = true;
        } else {
          erreurReglages(r);
        }
      });
    });

    $('op-comms-ajouter').addEventListener('click', function () {
      var corps = $('op-comms-corps');
      var existante = corps.querySelector('[data-op-comm="nouveau"]');
      if (!existante) {
        if (corps.querySelector('.op-attente')) { vider(corps); }
        existante = ligneCommunication({ id: null, date: S.boot.bornes.max, heure: '12:00', libelle: '' });
        corps.appendChild(existante);
      }
      existante.querySelector('[data-op-champ="date"]').focus();
    });
  }

  // ====================================================================
  // Export : PDF (impression) et image
  // ====================================================================

  var LARGEUR_IMPRESSION = 700;   // A4 portrait, marges de 12 mm, à 96 points par pouce
  var LIGNES_PAR_FEUILLE = 24;    // au-delà, le tableau d'un bloc peut être coupé entre deux pages

  function fermerMenuExport() {
    var menu = $('op-menu-export'), bouton = $('op-btn-exporter');
    if (!menu || menu.hidden) { return; }
    menu.hidden = true;
    bouton.setAttribute('aria-expanded', 'false');
  }

  /**
   * L'export porte toujours sur le tableau de bord : depuis l'écran des réglages (non exporté), on
   * revient d'abord à la vue principale, sinon le document ne contiendrait que l'en-tête.
   */
  function revenirAuTableauDeBord() {
    if (reglagesOuverts()) { fermerReglages(true); }
  }

  /** Appelle « suite » quand plus aucun bloc n'est en cours de chargement (au plus tard après 8 s). */
  function quandCharge(suite) {
    var debut = Date.now();
    (function attendre() {
      var enCours = Object.keys(S.sources).some(function (cle) { return S.sources[cle].statut === 'chargement'; });
      if (!enCours || Date.now() - debut > 8000) { suite(); } else { setTimeout(attendre, 100); }
    })();
  }

  function preparerImpression() {
    if (!S.pret || !S.visible || S.exportEnCours) { return; }
    S.exportEnCours = true;
    fermerMenuExport();
    revenirAuTableauDeBord();
    // Format de la feuille : la règle @page ne peut pas être limitée à la rubrique dans la feuille de
    // styles (elle s'appliquerait à l'impression de tous les onglets de la page). Elle n'existe donc
    // que le temps d'imprimer la rubrique.
    if (!$('op-page-impression')) {
      document.head.appendChild(el('style', { id: 'op-page-impression', text: '@page { size: A4 portrait; margin: 12mm; }' }));
    }
    racine.classList.add('op-export');
    racine.style.width = LARGEUR_IMPRESSION + 'px';
    // Un bloc reste entier sur sa page, sauf si son tableau est trop long pour tenir sur une feuille.
    Array.prototype.forEach.call(racine.querySelectorAll('.op-bloc'), function (bloc) {
      var lignes = 0;
      Array.prototype.forEach.call(bloc.querySelectorAll('table.op-table'), function (t) {
        if (!t.closest('.op-details')) { lignes += t.rows.length; }
      });
      bloc.classList.toggle('op-bloc--secable', lignes > LIGNES_PAR_FEUILLE);
    });
    redimensionner();
  }

  function terminerImpression() {
    var regle = $('op-page-impression');
    if (regle && regle.parentNode) { regle.parentNode.removeChild(regle); }
    if (!S.exportEnCours) { return; }
    S.exportEnCours = false;
    racine.classList.remove('op-export');
    racine.style.width = '';
    redimensionner();
  }

  function exporterPdf() {
    revenirAuTableauDeBord();
    // L'impression est lancée quand les blocs ont fini de charger, après la mise en page à la largeur de la feuille.
    quandCharge(function () {
      preparerImpression();
      setTimeout(function () {
        try { window.print(); } finally { setTimeout(terminerImpression, 500); }
      }, 60);
    });
  }

  function chargerScript(url) {
    return new Promise(function (resoudre, rejeter) {
      var script = el('script', { src: url, async: true });
      script.onload = resoudre;
      script.onerror = function () { rejeter(new Error('script')); };
      document.head.appendChild(script);
    });
  }

  var HAUTEUR_IMAGE_MAX = 14000;  // hauteur maximale du fichier PNG, en pixels (limites des navigateurs : 16 384 pour le plus strict)
  var LIGNES_IMAGE = 40;          // lignes gardées d'un long tableau quand l'image complète dépasserait cette hauteur

  /** Tableaux à défilement de la vue principale (ceux de « Voir les données » ne sont pas exportés). */
  function longsTableaux(conteneur) {
    return Array.prototype.filter.call(conteneur.querySelectorAll('.op-table-cadre--haut'), function (cadre) {
      return !(cadre.closest && cadre.closest('.op-details')) && !!cadre.querySelector('table');
    });
  }

  function lignesDuCorps(table) {
    var lignes = [];
    Array.prototype.forEach.call(table.tBodies, function (corps) { Array.prototype.push.apply(lignes, corps.rows); });
    return lignes;
  }

  /**
   * Hauteur qu'aura la rubrique dans l'image : dans l'image, les tableaux à défilement sont dépliés.
   * abrege : les longs tableaux sont ramenés à LIGNES_IMAGE lignes.
   */
  function hauteurImage(abrege) {
    var hauteur = (racine.scrollHeight || 1) + 40;
    longsTableaux(racine).forEach(function (cadre) {
      if (cadre.offsetParent === null) { return; }
      var table = cadre.querySelector('table');
      var deplie = table.offsetHeight;
      var lignes = lignesDuCorps(table).length;
      if (abrege && lignes > LIGNES_IMAGE) { deplie -= (lignes - LIGNES_IMAGE - 1) * (table.offsetHeight / Math.max(1, table.rows.length)); }
      hauteur += Math.max(0, deplie - cadre.clientHeight);
    });
    return hauteur;
  }

  /** Dans la copie exportée : ne garde que les LIGNES_IMAGE dernières lignes des longs tableaux, et le dit. */
  function abregerTableaux(conteneur) {
    longsTableaux(conteneur).forEach(function (cadre) {
      var table = cadre.querySelector('table');
      var lignes = lignesDuCorps(table);
      if (lignes.length <= LIGNES_IMAGE) { return; }
      var retirees = lignes.slice(0, lignes.length - LIGNES_IMAGE);
      var document_ = table.ownerDocument;
      var note = document_.createElement('tr');
      var cellule = document_.createElement('td');
      note.className = 'op-ligne-abregee';
      cellule.colSpan = table.rows[0] ? table.rows[0].cells.length : 1;
      cellule.textContent = 'Tableau abrégé dans l’image : les ' + retirees.length + ' lignes précédentes sont dans l’export CSV du bloc.';
      note.appendChild(cellule);
      var premiere = lignes[lignes.length - LIGNES_IMAGE];
      premiere.parentNode.insertBefore(note, premiere);
      retirees.forEach(function (tr) { tr.parentNode.removeChild(tr); });
    });
  }

  function exporterImage() {
    fermerMenuExport();
    revenirAuTableauDeBord();
    annoncer('Préparation de l’image…');
    var abrege = false;
    var pret = typeof window.html2canvas === 'function' ? Promise.resolve() : chargerScript(racine.getAttribute('data-op-html2canvas'));
    return pret.then(function () {
      return new Promise(function (resoudre) { quandCharge(resoudre); });
    }).then(function () {
      // La hauteur est estimée tableaux dépliés (comme dans l'image), pas sur la page telle qu'affichée.
      // Si l'image complète ne tient pas à taille réelle sous la hauteur maximale, les longs tableaux
      // sont abrégés ; l'échelle garantit ensuite que le fichier reste sous cette hauteur.
      abrege = hauteurImage(false) > HAUTEUR_IMAGE_MAX;
      var echelle = Math.max(0.5, Math.min(2, HAUTEUR_IMAGE_MAX / hauteurImage(abrege)));
      return window.html2canvas(racine, {
        backgroundColor: '#F4F5F7',
        scale: echelle,
        logging: false,
        useCORS: true,
        onclone: function (copie) {
          var r = copie.getElementById('op-root');
          if (!r) { return; }
          r.classList.add('op-export', 'op-export-image');
          if (abrege) { abregerTableaux(r); }
        }
      });
    }).then(function (canvas) {
      return new Promise(function (resoudre, rejeter) {
        canvas.toBlob(function (blob) { if (blob) { resoudre(blob); } else { rejeter(new Error('image')); } }, 'image/png');
      });
    }).then(function (blob) {
      telecharger(blob, 'ooredoo-privileges_' + (S.filtres.debut || '') + '_' + (S.filtres.fin || '') + '.png');
      annoncer('Image enregistrée.' + (abrege ? ' Les longs tableaux y sont abrégés à leurs ' + LIGNES_IMAGE + ' dernières lignes ; le détail complet est dans les exports CSV.' : ''));
      return blob;
    }).catch(function (erreur) {
      if (window.console && console.warn) { console.warn('Ooredoo Privilèges : export en image impossible.', erreur); }
      annoncer('L’export en image a échoué. Réessayez, ou utilisez l’export PDF.', 'erreur');
      return null;
    });
  }

  function lierEntete() {
    var bouton = $('op-btn-exporter'), menu = $('op-menu-export');
    bouton.addEventListener('click', function () {
      menu.hidden = !menu.hidden;
      bouton.setAttribute('aria-expanded', menu.hidden ? 'false' : 'true');
      if (!menu.hidden) { menu.querySelector('button').focus(); }
    });
    menu.addEventListener('click', function (e) {
      var item = e.target.closest ? e.target.closest('[data-op-export]') : null;
      if (!item) { return; }
      fermerMenuExport();
      bouton.focus();
      if (item.getAttribute('data-op-export') === 'pdf') { exporterPdf(); } else { exporterImage(); }
    });
    menu.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' || e.key === 'Esc') { e.stopPropagation(); fermerMenuExport(); bouton.focus(); }
    });
    document.addEventListener('click', function (e) {
      if (!menu.hidden && !(e.target.closest && e.target.closest('.op-menu'))) { fermerMenuExport(); }
    });
    window.addEventListener('beforeprint', preparerImpression);
    window.addEventListener('afterprint', terminerImpression);
  }

  // ====================================================================
  // Cycle de vie : onglet ouvert, onglet quitté
  // ====================================================================

  function chargerPolices() {
    var url = racine.getAttribute('data-op-polices');
    if (!url || document.querySelector('link[data-op-polices]')) { return; }
    document.head.appendChild(el('link', { rel: 'stylesheet', href: url, 'data-op-polices': '1' }));
  }

  function filtresDeLaVue(vue) {
    var boot = S.boot;
    var raccourci = boot.raccourcis.filter(function (r) { return r.code === vue.raccourci; })[0]
      || boot.raccourcis.filter(function (r) { return r.code === boot.periode_defaut.raccourci; })[0];
    var offres = boot.offres.map(function (o) { return o.code; });
    return {
      raccourci: raccourci ? raccourci.code : null,
      debut: raccourci ? raccourci.debut : boot.periode_defaut.debut,
      fin: raccourci ? raccourci.fin : boot.periode_defaut.fin,
      offre: offres.indexOf(vue.offre) !== -1 ? vue.offre : boot.offre_defaut
    };
  }

  function initialiser() {
    racine = $('op-root');
    var donnees = $('op-bootstrap');
    if (!racine || !donnees) { return false; }
    try {
      S.boot = JSON.parse(donnees.textContent);
    } catch (erreur) {
      if (window.console && console.error) { console.error('Ooredoo Privilèges : objet de départ illisible.', erreur); }
      return false;
    }
    S.masque = !!S.boot.revenus_masques;
    S.vue = copieVue(S.boot.vue || S.boot.vue_defaut);
    S.filtres = filtresDeLaVue(S.vue);
    definirBlocs();
    definirSources();
    chargerPolices();
    lierEntete();
    lierFiltres();
    lierPerso();
    if (S.boot.peut_gerer) { lierReglages(); }
    appliquerVue();
    majFiltres();
    S.pret = true;
    chargerTout();
    return true;
  }

  function majAdresse(actif) {
    if (!window.history || !history.replaceState) { return; }
    try {
      var url = new URL(window.location.href);
      if (actif) {
        if (url.searchParams.get('tab') === ONGLET) { return; }
        url.searchParams.set('tab', ONGLET);
      } else {
        if (url.searchParams.get('tab') !== ONGLET && url.hash !== '#' + ONGLET) { return; }
        url.searchParams.delete('tab');
        if (url.hash === '#' + ONGLET) { url.hash = ''; }
      }
      history.replaceState(history.state, '', url.pathname + url.search + url.hash);
    } catch (e) { /* adresse inchangée */ }
  }

  function activer() {
    S.visible = true;
    document.documentElement.classList.add('op-onglet');
    if (!S.pret) {
      initialiser();
    } else {
      tracerEnAttente();
      redimensionner();
      if (S.perime || Date.now() - S.dernierChargement > FRAICHEUR_MS) { chargerTout(); }
    }
    majAdresse(true);
  }

  function desactiver() {
    if (!S.visible) { return; }
    S.visible = false;
    document.documentElement.classList.remove('op-onglet');
    if (S.pret) { fermerPerso(); fermerMenuExport(); }
    majAdresse(false);
  }

  function lienDirect() {
    try {
      return new URL(window.location.href).searchParams.get('tab') === ONGLET || window.location.hash === '#' + ONGLET;
    } catch (e) { return window.location.hash === '#' + ONGLET; }
  }

  function ouvrir() {
    if (!document.getElementById(ONGLET) || typeof window.showTab !== 'function') { return false; }
    if (!S.visible) { window.showTab(ONGLET); }
    return true;
  }

  document.addEventListener('dashboard:tab', function (e) {
    if (e.detail && e.detail.tab === ONGLET) { activer(); } else { desactiver(); }
  });

  // Les raccourcis clavier à une touche de la page hôte (1 à 5 : changer d'onglet ; D, E, H, ?) ne
  // doivent pas agir tant que la rubrique est affichée, où que soit le focus : une frappe destinée à
  // un champ de la rubrique ne doit jamais changer d'onglet ni ouvrir une fenêtre de la page.
  // Ils sont arrêtés avant la page hôte, sans gêner la saisie (la touche reste saisie dans le champ).
  document.addEventListener('keydown', function (e) {
    if (!S.visible || e.ctrlKey || e.metaKey || e.altKey) { return; }
    if (/^[1-5deh?]$/.test(String(e.key || '').toLowerCase())) { e.stopPropagation(); }
  }, true);

  window.addEventListener('hashchange', function () { if (lienDirect()) { ouvrir(); } });

  // À l'exécution du script (différée), l'onglet peut déjà être affiché : lien direct, ou onglet
  // cliqué pendant que la page finissait de se charger (l'événement « dashboard:tab » est alors
  // passé avant que l'écouteur ci-dessus existe). Dans les deux cas la rubrique démarre.
  function demarrer() {
    var panneau = document.getElementById(ONGLET);
    if (S.visible || !panneau) { return; }
    if (panneau.classList.contains('active')) { activer(); }
    else if (lienDirect()) { ouvrir(); }
  }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', demarrer); }
  else { setTimeout(demarrer, 0); }

  window.OoredooPrivileges = {
    ouvrir: ouvrir,
    recharger: function () { if (S.pret) { chargerTout(); } },
    exporterImage: function () { return S.pret ? exporterImage() : Promise.resolve(null); },
    preparerImpression: preparerImpression,
    terminerImpression: terminerImpression,
    /** État résumé, pour les contrôles automatiques : aucune donnée, seulement des statuts. */
    etat: function () {
      var sources = {};
      Object.keys(S.sources).forEach(function (cle) { sources[cle] = S.sources[cle].statut; });
      return { pret: S.pret, visible: S.visible, sources: sources, graphiques: Object.keys(S.graphiques), filtres: S.pret ? JSON.parse(JSON.stringify(S.filtres)) : null };
    }
  };
})();
