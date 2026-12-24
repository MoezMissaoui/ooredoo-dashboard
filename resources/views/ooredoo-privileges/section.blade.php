{{--
    Rubrique « Ooredoo Privilèges » (boutique 16) — onglet du tableau de bord existant.

    Incluse par resources/views/dashboard.blade.php dans <div id="ooredoo-privileges" class="tab-content">,
    uniquement pour les comptes autorisés (User::canAccessOoredooPrivileges()).
    $opAutorise et $bootstrap viennent de App\View\Composers\OpSectionComposer.

    Rien n'est chargé ni calculé tant que l'onglet n'est pas ouvert : cette vue ne contient que la
    structure (en-tête, filtres, coquilles des 15 blocs). Les chiffres viennent de
    /ooredoo-privileges/api/* et sont rendus par public/js/ooredoo-privileges.js.
    Styles : public/css/ooredoo-privileges.css (tout est limité à #ooredoo-privileges, préfixe « op- »).
--}}
@php
    $opAutorise = $opAutorise ?? false;
    $bootstrap = $bootstrap ?? null;
    $opVersion = static function (string $chemin): int {
        $fichier = public_path($chemin);

        return is_file($fichier) ? (int) filemtime($fichier) : 0;
    };
@endphp
@if($opAutorise && is_array($bootstrap))
@php
    $opMasque = (bool) $bootstrap['revenus_masques'];
    $opGestion = (bool) $bootstrap['peut_gerer'];
    $opDroits = $opGestion ? 'lecture et réglages' : 'lecture seule';

    // Présentation des blocs : sous-titre et largeur (pleine, demi, large, etroit).
    $opPresentation = [
        'alertes' => ['', 'pleine'],
        'indicateurs' => ['Valeur, période précédente, variation et statut', 'pleine'],
        'autres_chiffres' => ['', 'pleine'],
        'semaines' => ['Nouveaux abonnés par jour', 'pleine'],
        'detail_jours' => ['', 'pleine'],
        'revenus_offres' => ['TND TTC, avant partage avec l’opérateur', 'demi'],
        'actifs_offres' => ['Fin de journée, essais compris', 'demi'],
        'taux_facturation' => ['', 'demi'],
        'nouveaux_desabonnes' => ['', 'demi'],
        'nouveaux_heure' => ['Avec les dates de communication', 'pleine'],
        'conversion' => ['Par jour d’inscription', 'demi'],
        'prelevements_matin' => ['À la même heure que la veille', 'demi'],
        'marchands' => ['Usage · toutes offres', 'large'],
        'categories' => ['Usage · avec la variation', 'etroit'],
        'migration' => ['TIMWE → Playholding · toutes offres', 'pleine'],
    ];
    $opSansCarte = ['alertes', 'indicateurs', 'autres_chiffres'];
@endphp
<link rel="stylesheet" href="{{ asset('css/ooredoo-privileges.css') }}?v={{ $opVersion('css/ooredoo-privileges.css') }}">

<section class="op-root" id="op-root" lang="fr" aria-label="Ooredoo Privilèges"
         data-op-html2canvas="{{ asset('vendor/html2canvas/html2canvas.min.js') }}?v={{ $opVersion('vendor/html2canvas/html2canvas.min.js') }}"
         data-op-polices="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600;700&amp;display=swap">

    {{-- En-tête de la rubrique --}}
    <header class="op-entete">
        <svg class="op-marque" aria-hidden="true" width="28" height="28" viewBox="0 0 28 28" focusable="false">
            <circle cx="14" cy="14" r="14" fill="#ED1C24"/><circle cx="14" cy="14" r="5.5" fill="none" stroke="#fff" stroke-width="3"/>
        </svg>
        <div class="op-entete-titres">
            <h2 class="op-titre">Ooredoo Privilèges</h2>
            <span class="op-sous-titre">Tableau de bord · <span class="op-puce" id="op-profil">{{ $bootstrap['utilisateur']['profil'] }} · {{ $opDroits }}</span></span>
        </div>
        <span class="op-espace"></span>
        <span class="op-arrete" id="op-arrete"></span>
        <div class="op-entete-actions" data-html2canvas-ignore="true">
            <button type="button" class="op-btn" id="op-btn-personnaliser" aria-haspopup="dialog" aria-controls="op-perso">
                <svg class="op-ico" aria-hidden="true" width="15" height="15" viewBox="0 0 16 16"><path d="M2.5 4.5h6M11.5 4.5h2M2.5 11.5h2M7.5 11.5h6"/><circle cx="10" cy="4.5" r="1.6"/><circle cx="6" cy="11.5" r="1.6"/></svg>
                Personnaliser
            </button>
            @if($opGestion)
            <button type="button" class="op-btn" id="op-btn-reglages" aria-expanded="false" aria-controls="op-reglages">
                <svg class="op-ico" aria-hidden="true" width="15" height="15" viewBox="0 0 16 16"><circle cx="8" cy="8" r="2.2"/><path d="M8 1.8v2M8 12.2v2M1.8 8h2M12.2 8h2M3.6 3.6l1.4 1.4M11 11l1.4 1.4M3.6 12.4L5 11M11 5l1.4-1.4"/></svg>
                Réglages
            </button>
            @endif
            <div class="op-menu">
                <button type="button" class="op-btn" id="op-btn-exporter" aria-haspopup="true" aria-expanded="false" aria-controls="op-menu-export">
                    <svg class="op-ico" aria-hidden="true" width="15" height="15" viewBox="0 0 16 16"><path d="M8 2.5v8M4.5 7.5L8 11l3.5-3.5M3 13.5h10"/></svg>
                    Exporter
                </button>
                <div class="op-menu-liste" id="op-menu-export" role="group" aria-label="Exporter la page" hidden>
                    <button type="button" class="op-menu-item" data-op-export="pdf">PDF <span>impression de la page</span></button>
                    <button type="button" class="op-menu-item" data-op-export="image">Image <span>fichier PNG</span></button>
                </div>
            </div>
        </div>
    </header>

    <p class="op-annonce" id="op-annonce" role="status" aria-live="polite"></p>

    {{-- Vue principale : filtres et blocs --}}
    <div class="op-vue" id="op-vue-principale">
        <section class="op-filtres" aria-label="Filtres">
            <div class="op-filtres-ligne" data-html2canvas-ignore="true">
                <div class="op-champ-groupe">
                    <span class="op-etiquette" id="op-lib-periode">Période</span>
                    <div class="op-chips" role="group" aria-labelledby="op-lib-periode" id="op-raccourcis">
                        @foreach($bootstrap['raccourcis'] as $raccourci)
                        <button type="button" class="op-chip" aria-pressed="false" data-op-raccourci="{{ $raccourci['code'] }}">{{ $raccourci['libelle'] }}</button>
                        @endforeach
                    </div>
                </div>
                <div class="op-dates-groupe">
                    <div class="op-dates">
                        <label class="op-champ" for="op-debut">Du
                            <input type="date" id="op-debut" class="op-saisie" min="{{ $bootstrap['bornes']['min'] }}" max="{{ $bootstrap['bornes']['max'] }}" aria-describedby="op-erreur-debut" autocomplete="off">
                        </label>
                        <label class="op-champ" for="op-fin">Au
                            <input type="date" id="op-fin" class="op-saisie" min="{{ $bootstrap['bornes']['min'] }}" max="{{ $bootstrap['bornes']['max'] }}" aria-describedby="op-erreur-fin" autocomplete="off">
                        </label>
                    </div>
                    <p class="op-erreur" id="op-erreur-debut" role="alert" hidden></p>
                    <p class="op-erreur" id="op-erreur-fin" role="alert" hidden></p>
                </div>
                <div class="op-champ-groupe op-offre-chips">
                    <span class="op-etiquette" id="op-lib-offre">Offre</span>
                    <div class="op-chips" role="group" aria-labelledby="op-lib-offre" id="op-offres">
                        @foreach($bootstrap['offres'] as $offre)
                        <button type="button" class="op-chip" aria-pressed="false" data-op-offre="{{ $offre['code'] }}">{{ $offre['code'] }}</button>
                        @endforeach
                    </div>
                </div>
                <label class="op-champ op-offre-liste" for="op-offre-select">Offre
                    <select id="op-offre-select" class="op-saisie">
                        @foreach($bootstrap['offres'] as $offre)
                        <option value="{{ $offre['code'] }}">{{ $offre['code'] }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
            <p class="op-erreur" id="op-erreur-filtres" role="alert" hidden></p>
            <p class="op-resume" id="op-resume"></p>
            <p class="op-aide"><span id="op-comparaison"></span> Dernier jour proposé : hier. L’offre ne s’applique pas aux blocs Usage (13, 14) ni aux contrôles de la migration (15).</p>
        </section>

        <div class="op-blocs" id="op-blocs">
            @foreach($bootstrap['blocs'] as $bloc)
            @continue($opMasque && $bloc['id'] === 'revenus_offres')
            @php
                $opSousTitre = $opPresentation[$bloc['id']][0] ?? '';
                $opLargeur = $opPresentation[$bloc['id']][1] ?? 'pleine';
            @endphp
            @if($bloc['id'] === 'alertes')
            <section class="op-bloc op-bloc--pleine op-alertes" data-op-bloc="{{ $bloc['id'] }}" data-op-etat="attente" aria-labelledby="op-t-{{ $bloc['id'] }}" aria-live="polite" aria-busy="true">
                <div class="op-bloc-tete">
                    <span class="op-numero">{{ $bloc['numero'] }}</span>
                    <h3 class="op-bloc-titre" id="op-t-{{ $bloc['id'] }}">{{ $bloc['titre'] }}</h3>
                    <span class="op-alertes-resume" data-op-resume></span>
                    <span class="op-espace"></span>
                    <span class="op-bloc-actions" data-op-actions data-html2canvas-ignore="true"></span>
                </div>
                <div class="op-bloc-corps" data-op-corps><div class="op-squelette" aria-hidden="true"><span></span></div></div>
            </section>
            @elseif(in_array($bloc['id'], $opSansCarte, true))
            <section class="op-bloc op-bloc--pleine op-bloc--nu" data-op-bloc="{{ $bloc['id'] }}" data-op-etat="attente" aria-labelledby="op-t-{{ $bloc['id'] }}" aria-busy="true">
                <div class="op-bloc-tete">
                    <span class="op-numero op-numero--fonce">{{ $bloc['numero'] }}</span>
                    <h3 class="op-bloc-titre" id="op-t-{{ $bloc['id'] }}">{{ $bloc['titre'] }}</h3>
                    @if($opSousTitre !== '')<span class="op-bloc-sous">{{ $opSousTitre }}</span>@endif
                </div>
                <div class="op-bloc-corps" data-op-corps><div class="op-squelette op-squelette--cartes" aria-hidden="true"><span></span><span></span><span></span><span></span></div></div>
            </section>
            @else
            <section class="op-bloc op-bloc--{{ $opLargeur }} op-carte" data-op-bloc="{{ $bloc['id'] }}" data-op-etat="attente" aria-labelledby="op-t-{{ $bloc['id'] }}" aria-busy="true">
                <div class="op-bloc-tete">
                    <span class="op-numero">{{ $bloc['numero'] }}</span>
                    <h3 class="op-bloc-titre" id="op-t-{{ $bloc['id'] }}">{{ $bloc['titre'] }}</h3>
                    @if($opSousTitre !== '')<span class="op-bloc-sous">{{ $opSousTitre }}</span>@endif
                    <span class="op-espace"></span>
                    <span class="op-bloc-actions" data-op-actions data-html2canvas-ignore="true"></span>
                </div>
                <div class="op-bloc-corps" data-op-corps><div class="op-squelette" aria-hidden="true"><span></span><span></span><span></span></div></div>
            </section>
            @endif
            @endforeach
        </div>

        <p class="op-vide" id="op-vide" hidden>Tous les blocs sont masqués. Ouvrez « Personnaliser » pour en afficher.</p>
        <p class="op-pied">Boutique Ooredoo Privilèges uniquement · chiffres agrégés · accès par compte personnel{{ $opGestion ? '' : ', en lecture seule' }}</p>
    </div>

    @if($opGestion)
    @include('ooredoo-privileges.reglages')
    @endif

    {{-- Personnaliser ma vue (tous les profils) --}}
    <div class="op-voile" id="op-perso-voile" hidden data-html2canvas-ignore="true">
        <div class="op-tiroir" id="op-perso" role="dialog" aria-modal="true" aria-labelledby="op-perso-titre" aria-describedby="op-perso-aide" tabindex="-1">
            <div class="op-tiroir-tete">
                <h2 class="op-tiroir-titre" id="op-perso-titre">Personnaliser ma vue</h2>
                <button type="button" class="op-btn op-btn--carre" id="op-perso-fermer" aria-label="Fermer">
                    <svg class="op-ico" aria-hidden="true" width="16" height="16" viewBox="0 0 16 16"><path d="M4 4l8 8M12 4l-8 8"/></svg>
                </button>
            </div>
            <p class="op-tiroir-aide" id="op-perso-aide">Cochez les blocs à afficher et changez leur ordre. La vue est enregistrée sur votre compte.</p>
            <ul class="op-perso-liste" id="op-perso-liste"></ul>
            <div class="op-perso-defauts">
                <label class="op-champ" for="op-perso-raccourci">Période à l’ouverture
                    <select id="op-perso-raccourci" class="op-saisie">
                        @foreach($bootstrap['raccourcis'] as $raccourci)
                        <option value="{{ $raccourci['code'] }}">{{ $raccourci['libelle'] }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="op-champ" for="op-perso-offre">Offre à l’ouverture
                    <select id="op-perso-offre" class="op-saisie">
                        @foreach($bootstrap['offres'] as $offre)
                        <option value="{{ $offre['code'] }}">{{ $offre['code'] }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
            {{-- Pied toujours visible : sur un petit écran, la liste défile derrière lui --}}
            <div class="op-tiroir-pied">
                <p class="op-tiroir-etat" id="op-perso-etat" role="status" aria-live="polite"></p>
                <div class="op-tiroir-actions">
                    <button type="button" class="op-btn op-btn--plein op-btn--grand" id="op-perso-enregistrer">Enregistrer ma vue</button>
                    <button type="button" class="op-btn op-btn--grand" id="op-perso-reinitialiser">Réinitialiser</button>
                </div>
            </div>
        </div>
    </div>
</section>

<script type="application/json" id="op-bootstrap">{!! json_encode($bootstrap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
<script defer src="{{ asset('js/ooredoo-privileges.js') }}?v={{ $opVersion('js/ooredoo-privileges.js') }}"></script>
@elseif($opAutorise)
<p style="margin: 24px 0; color: #566070;" lang="fr">La rubrique Ooredoo Privilèges est momentanément indisponible. Réessayez dans quelques minutes.</p>
@endif
