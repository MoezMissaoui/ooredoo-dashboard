<?php

namespace App\Services\OoredooPrivileges;

use App\Models\OpConversionJour;
use App\Models\OpKpiJour;
use App\Models\OpNouveauxHeure;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Données des 15 blocs du dashboard Ooredoo Privilèges (cahier des charges §4).
 *
 * Deux familles de blocs :
 *  - blocs « enregistrés » (1 à 11) : lus dans les tables de résultats op_kpi_jour,
 *    op_nouveaux_heure et op_conversion_jour. Aucune requête sur la source : réponse immédiate ;
 *  - blocs « en direct » (12 à 15) : calculés sur la source par OpSource, mis en cache quelques
 *    minutes (config cache_ttl) et isolés : un bloc en panne rend
 *    ['disponible' => false, 'message' => ...] sans faire tomber la page.
 *
 * Règles communes :
 *  - une donnée absente vaut null (« non disponible »), jamais 0 ;
 *  - uniquement des chiffres agrégés de la boutique 16 : aucun client_id, numéro ou nom (§9) ;
 *  - les montants sont rendus ici sans restriction ; le masquage par profil est appliqué à la
 *    sortie par OpRevenus::masquer(), une fois pour toutes les réponses.
 */
class OpDashboardService
{
    /** Texte à afficher sous les blocs 4 et 10 (cahier des charges §4). */
    public const AVERTISSEMENT_COMMUNICATION = 'Le graphique montre l\'évolution des abonnements ; '
        .'il ne prouve pas à lui seul que la communication en est la cause.';

    public const MESSAGE_INDISPONIBLE = 'Données momentanément indisponibles. Réessayez dans quelques minutes.';

    public const LIBELLE_NON_DISPONIBLE = 'non disponible';

    public const CONFORME = 'conforme';

    public const A_VERIFIER = 'a_verifier';

    public const INDISPONIBLE = 'indisponible';

    /** Statuts d'un contrôle de la migration (bloc 15). */
    public const STATUTS_CONTROLE = [
        self::CONFORME => 'Conforme',
        self::A_VERIFIER => 'À vérifier',
        self::INDISPONIBLE => 'Non disponible',
    ];

    public const EN_OBSERVATION = 'en_observation';

    /** Statuts d'un jour d'inscription (bloc 11). */
    public const STATUTS_CONVERSION = [
        'disponible' => 'Disponible',
        self::EN_OBSERVATION => 'En observation',
        self::INDISPONIBLE => 'Non disponible',
    ];

    private const CACHE_PREFIXE = 'ooredoo_privileges:';

    private OpSource $source;

    private OpParametres $parametres;

    private OpIndicateurs $indicateurs;

    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param  array<string, mixed>|null  $config  Configuration ooredoo_privileges ; null = config()
     */
    public function __construct(
        ?OpSource $source = null,
        ?OpParametres $parametres = null,
        ?OpIndicateurs $indicateurs = null,
        ?array $config = null
    ) {
        $this->config = $config ?? (array) config('ooredoo_privileges');
        $this->source = $source ?? new OpSource(null, $this->config);
        $this->parametres = $parametres ?? new OpParametres;
        $this->indicateurs = $indicateurs ?? new OpIndicateurs;
    }

    // ------------------------------------------------------------------
    // Filtres
    // ------------------------------------------------------------------

    /**
     * Offres du filtre : « Toutes », puis les offres configurées.
     *
     * @return list<string>
     */
    public function offres(): array
    {
        return array_merge([OpSql::TOUTES], array_map('strval', array_keys((array) ($this->config['offres'] ?? []))));
    }

    /**
     * Contrôle l'offre demandée (insensible à la casse) ; absente = « Toutes ».
     *
     * @param  mixed  $offre
     *
     * @throws OpParametresInvalidesException
     */
    public function validerOffre($offre): string
    {
        if ($offre === null || $offre === '') {
            return OpSql::TOUTES;
        }

        if (is_string($offre)) {
            foreach ($this->offres() as $connue) {
                if (strcasecmp($connue, trim($offre)) === 0) {
                    return $connue;
                }
            }
        }

        throw new OpParametresInvalidesException([
            'offre' => ['Offre inconnue. Valeurs possibles : '.implode(', ', $this->offres()).'.'],
        ]);
    }

    /**
     * Contrôle l'heure du bloc « Prélèvements du matin » ; absente = null (heure actuelle).
     *
     * @param  mixed  $heure  'HH:MM' ou 'HH:MM:SS'
     * @return string|null 'HH:MM'
     *
     * @throws OpParametresInvalidesException
     */
    public function validerHeure($heure): ?string
    {
        if ($heure === null || $heure === '') {
            return null;
        }

        if (! is_string($heure) || preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', trim($heure)) !== 1) {
            throw new OpParametresInvalidesException([
                'heure' => ['L\'heure est invalide (format attendu : HH:MM, de 00:00 à 23:59).'],
            ]);
        }

        return substr(trim($heure), 0, 5);
    }

    /**
     * Contrôle la date de référence du bloc 4 ; absente = hier (dernier jour complet).
     *
     * @param  mixed  $date  AAAA-MM-JJ
     *
     * @throws OpPeriodeInvalideException
     */
    public function validerJourReference($date): string
    {
        $bornes = OpPeriode::bornes();
        if ($date === null || $date === '') {
            return $bornes['max'];
        }

        if (! is_string($date)
            || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($date), $m) !== 1
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new OpPeriodeInvalideException('La date de fin est invalide (format attendu : AAAA-MM-JJ).', 'fin');
        }

        $date = trim($date);
        if ($date > $bornes['max']) {
            throw new OpPeriodeInvalideException(
                'La date de fin ne peut pas dépasser hier ('.self::dateCourte($bornes['max'])
                .') : la journée en cours est incomplète.',
                'fin'
            );
        }
        if ($date < $bornes['min']) {
            throw new OpPeriodeInvalideException(
                'La date de fin ne peut pas être antérieure au '.self::dateCourte($bornes['min'])
                .' (début de l\'historique).',
                'fin'
            );
        }

        return $date;
    }

    /**
     * Tout ce que la page doit connaître avant son premier appel : filtres, bornes, blocs, textes.
     * Rien ici ne dépend du compte connecté.
     *
     * @return array{
     *   fuseau: string, aujourdhui: string, bornes: array{min: string, max: string},
     *   periode_defaut: array{raccourci: string, debut: string, fin: string, duree: int, libelle: string},
     *   raccourcis: list<array{code: string, libelle: string, debut: string, fin: string}>,
     *   offres: list<array{code: string, libelle: string, depuis: string|null}>, offre_defaut: string,
     *   blocs: list<array<string, mixed>>, vue_defaut: array<string, mixed>,
     *   migration_le: string, echecs_disponibles_depuis: string,
     *   mention_revenus: string, devise: string, avertissement_communication: string,
     *   libelle_non_disponible: string
     * }
     */
    public function contexte(): array
    {
        $raccourcis = [];
        foreach (OpPeriode::RACCOURCIS as $code => $libelle) {
            try {
                $periode = OpPeriode::fromRaccourci($code);
            } catch (OpPeriodeInvalideException $e) {
                continue; // raccourci sans journée complète pour l'instant
            }
            $raccourcis[] = ['code' => $code, 'libelle' => $libelle, 'debut' => $periode->debut(), 'fin' => $periode->fin()];
        }

        $offres = [['code' => OpSql::TOUTES, 'libelle' => 'Toutes les offres', 'depuis' => null]];
        foreach ((array) ($this->config['offres'] ?? []) as $nom => $offre) {
            $offres[] = ['code' => (string) $nom, 'libelle' => (string) $nom, 'depuis' => $offre['depuis'] ?? null];
        }

        return [
            'fuseau' => OpPeriode::fuseau(),
            'aujourdhui' => OpPeriode::aujourdhui(),
            'bornes' => OpPeriode::bornes(),
            'periode_defaut' => ['raccourci' => OpPeriode::RACCOURCI_DEFAUT] + OpPeriode::parDefaut()->toArray(),
            'raccourcis' => $raccourcis,
            'offres' => $offres,
            'offre_defaut' => OpSql::TOUTES,
            'blocs' => OpVue::blocs(),
            'vue_defaut' => OpVue::parDefaut(),
            'migration_le' => (string) $this->config['migration_le'],
            'echecs_disponibles_depuis' => (string) $this->config['echecs_disponibles_depuis'],
            'mention_revenus' => OpRevenus::MENTION,
            'devise' => OpRevenus::DEVISE,
            'avertissement_communication' => self::AVERTISSEMENT_COMMUNICATION,
            'libelle_non_disponible' => self::LIBELLE_NON_DISPONIBLE,
        ];
    }

    // ------------------------------------------------------------------
    // Blocs 1, 2, 3, 5, 6, 7, 8 et 9 : synthèse de la période
    // ------------------------------------------------------------------

    /**
     * Alertes, indicateurs, autres chiffres, détail jour par jour et séries des graphiques.
     * Une seule lecture d'op_kpi_jour (période choisie + période précédente, toutes offres).
     *
     * @return array{
     *   periode: array{debut: string, fin: string, duree: int, libelle: string},
     *   precedente: array{debut: string, fin: string, duree: int, libelle: string},
     *   raccourci: string|null, offre: string,
     *   comparaison: array{comparable: bool, message: string|null, motif: string|null},
     *   jours_manquants: list<string>, jours_manquants_precedents: list<string>,
     *   dernier_jour_enregistre: string|null, calcule_le: string|null,
     *   alertes: list<array<string, mixed>>, indicateurs: list<array<string, mixed>>,
     *   autres: list<array<string, mixed>>,
     *   detail: array{jours: list<array<string, mixed>>, total: array<string, int|float|null>,
     *                 precedent: array<string, int|float|null>, variation: array<string, float|null>},
     *   series: array{jours: list<string>,
     *                 revenus_par_offre: list<array{offre: string, valeurs: list<float|null>}>,
     *                 actifs_par_offre: list<array{offre: string, valeurs: list<int|null>}>,
     *                 taux_facturation: array{taux: list<float|null>, taux_hors_essais: list<float|null>},
     *                 nouveaux_desabonnes: array{nouveaux: list<int|null>, desabonnes: list<int|null>}}
     * }
     */
    public function synthese(OpPeriode $periode, string $offre): array
    {
        $precedente = $periode->precedente();
        $jours = $periode->jours();

        $parOffre = [];
        foreach (OpKpiJour::lignes($precedente->debut(), $periode->fin()) as $ligne) {
            $parOffre[$ligne['offre']][$ligne['jour']] = $ligne;
        }

        $selection = array_values($parOffre[$offre] ?? []);
        $calcul = $this->indicateurs->calculer(
            $selection,
            $selection,
            $jours,
            $precedente->jours(),
            $this->parametres->seuils()
        );

        // La mention accompagne le revenu partout où il est rendu (§9).
        $autres = array_map(static function (array $carte): array {
            return $carte['cle'] === 'revenu_tnd' ? $carte + ['mention' => OpRevenus::MENTION] : $carte;
        }, $calcul['autres']);

        // Blocs 6 et 7 : une série par offre ; avec un filtre d'offre, seule cette offre est rendue.
        $revenus = [];
        $actifs = [];
        foreach ($offre === OpSql::TOUTES ? array_slice($this->offres(), 1) : [$offre] as $nom) {
            $serieRevenus = [];
            $serieActifs = [];
            foreach ($jours as $jour) {
                $ligne = $parOffre[$nom][$jour] ?? null;
                $serieRevenus[] = $ligne === null ? null : round((float) $ligne['revenu_tnd'], 3);
                $serieActifs[] = $ligne === null ? null : (int) $ligne['actifs'];
            }
            $revenus[] = ['offre' => $nom, 'valeurs' => $serieRevenus];
            $actifs[] = ['offre' => $nom, 'valeurs' => $serieActifs];
        }

        // Dernier jour enregistré pour l'offre : dit jusqu'où vont les chiffres quand des jours manquent,
        // et quand ils ont réellement été calculés (op_kpi_jour.calcule_le, heure de Tunis) : un jour
        // reporté puis enregistré à la main, ou un chargement d'historique, ne sont pas calculés à 00 h 30.
        $derniere = OpKpiJour::query()->toBase()->where('offre', $offre)->orderByDesc('jour')->first(['jour', 'calcule_le']);
        $dernierJour = $derniere === null ? null : substr((string) $derniere->jour, 0, 10);
        $calculeLe = $derniere === null || $derniere->calcule_le === null ? null : substr((string) $derniere->calcule_le, 0, 19);

        return [
            'periode' => $periode->toArray(),
            'precedente' => $precedente->toArray(),
            'raccourci' => $this->raccourciDe($periode),
            'offre' => $offre,
            'comparaison' => $calcul['comparaison'],
            'jours_manquants' => $calcul['jours_manquants'],
            'jours_manquants_precedents' => $calcul['jours_manquants_precedents'],
            'dernier_jour_enregistre' => $dernierJour,
            'calcule_le' => $calculeLe,
            'alertes' => $calcul['alertes'],
            'indicateurs' => $calcul['indicateurs'],
            'autres' => $autres,
            'detail' => [
                'jours' => $calcul['jours'],
                'total' => $calcul['total'],
                'precedent' => $calcul['precedent'],
                'variation' => $calcul['variation'],
            ],
            'series' => [
                'jours' => $jours,
                'revenus_par_offre' => $revenus,
                'actifs_par_offre' => $actifs,
                'taux_facturation' => [
                    'taux' => array_column($calcul['jours'], 'taux'),
                    'taux_hors_essais' => array_column($calcul['jours'], 'taux_hors_essais'),
                ],
                'nouveaux_desabonnes' => [
                    'nouveaux' => array_column($calcul['jours'], 'nouveaux'),
                    'desabonnes' => array_column($calcul['jours'], 'desabonnes'),
                ],
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Bloc 4 : semaine en cours et semaine précédente
    // ------------------------------------------------------------------

    /**
     * Nouveaux abonnés jour par jour, du lundi au dimanche, pour la semaine qui contient
     * $reference et pour la semaine d'avant, avec la variation en % sur chaque point.
     * Un jour pas encore enregistré (ou à venir) vaut null.
     *
     * @param  string  $reference  AAAA-MM-JJ, déjà contrôlée par validerJourReference()
     * @return array{
     *   reference: string, offre: string,
     *   courante: array{debut: string, fin: string, duree: int, libelle: string},
     *   precedente: array{debut: string, fin: string, duree: int, libelle: string},
     *   points: list<array{jour_semaine: string, jour: string, nouveaux: int|null,
     *                      jour_precedent: string, nouveaux_precedent: int|null, variation: float|null}>,
     *   avertissement: string
     * }
     */
    public function semaines(string $reference, string $offre): array
    {
        $semaines = OpPeriode::semaines($reference);
        $courante = $semaines['courante'];
        $precedente = $semaines['precedente'];

        $nouveaux = array_column(
            OpKpiJour::lignes($precedente->debut(), $courante->fin(), $offre),
            'nouveaux',
            'jour'
        );

        $joursPrecedents = $precedente->jours();
        $points = [];
        foreach ($courante->jours() as $i => $jour) {
            $valeur = $nouveaux[$jour] ?? null;
            $avant = $nouveaux[$joursPrecedents[$i]] ?? null;
            $points[] = [
                'jour_semaine' => OpPeriode::jourSemaine($jour),
                'jour' => $jour,
                'nouveaux' => $valeur,
                'jour_precedent' => $joursPrecedents[$i],
                'nouveaux_precedent' => $avant,
                'variation' => OpIndicateurs::variation($valeur, $avant),
            ];
        }

        return [
            'reference' => $reference,
            'offre' => $offre,
            'courante' => $courante->toArray(),
            'precedente' => $precedente->toArray(),
            'points' => $points,
            'avertissement' => self::AVERTISSEMENT_COMMUNICATION,
        ];
    }

    // ------------------------------------------------------------------
    // Bloc 10 : nouveaux abonnés par heure
    // ------------------------------------------------------------------

    /**
     * Nouveaux abonnés par heure pour la période choisie et la période précédente, alignées par
     * indice (le jour i de « precedente » se compare au jour i de « courante »), et dates de
     * communication tombant dans l'une des deux périodes.
     *
     * Un jour enregistré a 24 valeurs (0 pour une heure sans abonné) ; un jour sans ligne dans
     * op_kpi_jour a 24 null (« non disponible »).
     *
     * @return array{
     *   periode: array{debut: string, fin: string, duree: int, libelle: string},
     *   precedente: array{debut: string, fin: string, duree: int, libelle: string},
     *   offre: string,
     *   courante: list<array{jour: string, jour_semaine: string, disponible: bool, heures: list<int|null>}>,
     *   precedents: list<array{jour: string, jour_semaine: string, disponible: bool, heures: list<int|null>}>,
     *   communications: list<array{id: int|null, date: string, heure: string, libelle: string,
     *                              serie: string, index_jour: int, index_heure: int}>,
     *   avertissement: string
     * }
     */
    public function heures(OpPeriode $periode, string $offre): array
    {
        $precedente = $periode->precedente();

        // Un jour est « disponible » s'il a sa ligne dans op_kpi_jour pour l'offre choisie.
        $enregistres = array_flip(array_column(
            OpKpiJour::lignes($precedente->debut(), $periode->fin(), $offre),
            'jour'
        ));

        $parHeure = [];
        foreach (OpNouveauxHeure::lignes($precedente->debut(), $periode->fin(), $offre) as $ligne) {
            $parHeure[$ligne['jour']][$ligne['heure']] = $ligne['nouveaux'];
        }

        $serie = static function (array $jours) use ($enregistres, $parHeure): array {
            $lignes = [];
            foreach ($jours as $jour) {
                $disponible = isset($enregistres[$jour]);
                $heures = [];
                for ($heure = 0; $heure < 24; $heure++) {
                    $heures[] = $disponible ? (int) ($parHeure[$jour][$heure] ?? 0) : null;
                }
                $lignes[] = [
                    'jour' => $jour,
                    'jour_semaine' => OpPeriode::jourSemaine($jour),
                    'disponible' => $disponible,
                    'heures' => $heures,
                ];
            }

            return $lignes;
        };

        $joursCourants = $periode->jours();
        $joursPrecedents = $precedente->jours();

        $communications = [];
        foreach ($this->parametres->communications($precedente->debut(), $periode->fin()) as $repere) {
            $dansPeriode = $periode->contient($repere['date']);
            $communications[] = $repere + [
                'serie' => $dansPeriode ? 'courante' : 'precedente',
                'index_jour' => (int) array_search($repere['date'], $dansPeriode ? $joursCourants : $joursPrecedents, true),
                'index_heure' => (int) substr($repere['heure'], 0, 2),
            ];
        }

        return [
            'periode' => $periode->toArray(),
            'precedente' => $precedente->toArray(),
            'offre' => $offre,
            'courante' => $serie($joursCourants),
            'precedents' => $serie($joursPrecedents),
            'communications' => $communications,
            'avertissement' => self::AVERTISSEMENT_COMMUNICATION,
        ];
    }

    // ------------------------------------------------------------------
    // Bloc 11 : conversion après essai gratuit
    // ------------------------------------------------------------------

    /**
     * Conversion après essai par jour d'inscription : inscrits, facturés au moins une fois en
     * 7 jours, taux. Un jour d'inscription de moins de 8 jours est « en_observation » : son
     * taux n'existe pas encore (null) ; seul le nombre d'inscrits est connu.
     *
     * Le total porte sur les jours « disponible » uniquement. La période précédente n'est
     * comparée que si tous ses jours sont enregistrés.
     *
     * @return array{
     *   periode: array{debut: string, fin: string, duree: int, libelle: string},
     *   precedente: array{debut: string, fin: string, duree: int, libelle: string},
     *   offre: string, fenetre_jours: int, maturite_jours: int,
     *   jours: list<array{jour: string, statut: string, statut_libelle: string, inscrits: int|null,
     *                     factures_7j: int|null, taux: float|null, disponible_le: string|null}>,
     *   jours_precedents: list<array<string, mixed>>,
     *   total: array{inscrits: int|null, factures_7j: int|null, taux: float|null, jours: int},
     *   precedent: array{inscrits: int|null, factures_7j: int|null, taux: float|null, jours: int},
     *   variation: float|null,
     *   comparaison: array{comparable: bool, message: string|null}
     * }
     */
    public function conversion(OpPeriode $periode, string $offre): array
    {
        $precedente = $periode->precedente();
        $maturite = max(1, (int) ($this->config['conversion']['maturite_jours'] ?? 8));
        $dernierMur = OpSource::decaler(OpPeriode::aujourdhui(), -$maturite);

        $enregistres = [];
        foreach (OpConversionJour::lignes($precedente->debut(), $periode->fin(), $offre) as $ligne) {
            $enregistres[$ligne['jour']] = $ligne;
        }

        // Jours encore en observation : le nombre d'inscrits est déjà connu (nouveaux abonnés du jour).
        $inscritsRecents = [];
        if ($periode->fin() > $dernierMur) {
            $inscritsRecents = array_column(
                OpKpiJour::lignes(max($precedente->debut(), OpSource::decaler($dernierMur, 1)), $periode->fin(), $offre),
                'nouveaux',
                'jour'
            );
        }

        $lignes = function (array $jours) use ($enregistres, $inscritsRecents, $dernierMur, $maturite): array {
            $resultat = [];
            foreach ($jours as $jour) {
                $ligne = $enregistres[$jour] ?? null;
                if ($jour > $dernierMur) {
                    $statut = self::EN_OBSERVATION;
                    $ligne = null;
                } else {
                    $statut = $ligne === null ? self::INDISPONIBLE : 'disponible';
                }

                $resultat[] = [
                    'jour' => $jour,
                    'statut' => $statut,
                    'statut_libelle' => self::STATUTS_CONVERSION[$statut],
                    'inscrits' => $ligne['inscrits'] ?? ($statut === self::EN_OBSERVATION ? ($inscritsRecents[$jour] ?? null) : null),
                    'factures_7j' => $ligne['factures_7j'] ?? null,
                    'taux' => $ligne === null ? null : OpIndicateurs::conversion($ligne['inscrits'], $ligne['factures_7j']),
                    'disponible_le' => $statut === self::EN_OBSERVATION ? OpSource::decaler($jour, $maturite) : null,
                ];
            }

            return $resultat;
        };

        $total = static function (array $lignes): array {
            $disponibles = array_values(array_filter($lignes, static fn (array $l): bool => $l['statut'] === 'disponible'));
            if ($disponibles === []) {
                return ['inscrits' => null, 'factures_7j' => null, 'taux' => null, 'jours' => 0];
            }
            $inscrits = array_sum(array_column($disponibles, 'inscrits'));
            $factures = array_sum(array_column($disponibles, 'factures_7j'));

            return [
                'inscrits' => $inscrits,
                'factures_7j' => $factures,
                'taux' => OpIndicateurs::conversion($inscrits, $factures),
                'jours' => count($disponibles),
            ];
        };

        $jours = $lignes($periode->jours());
        $joursPrecedents = $lignes($precedente->jours());
        $totalCourant = $total($jours);
        $totalPrecedent = $total($joursPrecedents);

        $comparable = $totalPrecedent['jours'] === count($joursPrecedents);
        if (! $comparable) {
            $totalPrecedent = ['inscrits' => null, 'factures_7j' => null, 'taux' => null, 'jours' => $totalPrecedent['jours']];
        }

        return [
            'periode' => $periode->toArray(),
            'precedente' => $precedente->toArray(),
            'offre' => $offre,
            'fenetre_jours' => (int) ($this->config['conversion']['fenetre_jours'] ?? 7),
            'maturite_jours' => $maturite,
            'jours' => $jours,
            'jours_precedents' => $joursPrecedents,
            'total' => $totalCourant,
            'precedent' => $totalPrecedent,
            'variation' => OpIndicateurs::variation($totalCourant['taux'], $totalPrecedent['taux'], 'points'),
            'comparaison' => [
                'comparable' => $comparable,
                'message' => $comparable ? null : OpIndicateurs::MESSAGE_NON_COMPARABLE,
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Bloc 12 : prélèvements du matin (en direct)
    // ------------------------------------------------------------------

    /**
     * Prélèvements d'aujourd'hui et de la veille (heure de Tunis), avant la même heure.
     * Seul bloc qui montre la journée en cours. Avant le 24/12/2026, échecs et taux de réussite
     * valent null (« non disponible ») : TIMWE n'enregistrait pas les échecs.
     *
     * @param  string|null  $heure  'HH:MM' ; null = heure actuelle. Une heure à venir est ramenée à l'heure actuelle
     * @return array{
     *   offre: string, aujourdhui: string, veille: string, heure: string, heure_demandee: string|null,
     *   heure_plafonnee: bool, disponible: bool, message: string|null,
     *   lignes?: list<array{role: string, jour: string, reussis: int, echoues: int|null,
     *                       montant_tnd: float, taux_reussite: float|null}>,
     *   variation?: array{reussis: float|null, echoues: float|null, montant_tnd: float|null, taux_reussite: float|null},
     *   notes?: list<string>, source?: array<string, mixed>, genere_le?: string
     * }
     */
    public function prelevementsMatin(string $offre, ?string $heure = null): array
    {
        $maintenant = CarbonImmutable::now(OpPeriode::fuseau());
        $aujourdhui = $maintenant->format('Y-m-d');
        $heureActuelle = $maintenant->format('H:i');
        $plafonnee = $heure !== null && $heure > $heureActuelle;
        $effective = $heure === null || $plafonnee ? $heureActuelle : $heure;

        $entete = [
            'offre' => $offre,
            'aujourdhui' => $aujourdhui,
            'veille' => OpSource::decaler($aujourdhui, -1),
            'heure' => $effective,
            'heure_demandee' => $heure,
            'heure_plafonnee' => $plafonnee,
        ];

        return $entete + $this->enDirect(
            'prelevements_matin',
            "matin:{$aujourdhui}:{$effective}:{$offre}",
            $this->ttl('direct'),
            function () use ($aujourdhui, $effective, $offre): array {
                [$veille, $jour] = $this->source->prelevementsMatin(
                    $aujourdhui,
                    $effective,
                    $offre === OpSql::TOUTES ? null : $offre
                );

                $notes = [];
                if ($veille['echoues'] === null || $jour['echoues'] === null) {
                    $notes[] = 'Prélèvements échoués et taux de réussite : '.self::LIBELLE_NON_DISPONIBLE.' avant le '
                        .self::dateCourte((string) $this->config['echecs_disponibles_depuis'])
                        .' (TIMWE n\'enregistrait pas les échecs).';
                }

                return [
                    // Fraîcheur de la source : la ligne « aujourd'hui » ne peut pas aller plus loin qu'elle.
                    'source' => $this->fraicheurSource($aujourdhui.' '.$effective.':00', 'matin'),
                    'lignes' => [['role' => 'veille'] + $veille, ['role' => 'aujourdhui'] + $jour],
                    'variation' => [
                        'reussis' => OpIndicateurs::variation($jour['reussis'], $veille['reussis']),
                        'echoues' => OpIndicateurs::variation($jour['echoues'], $veille['echoues']),
                        'montant_tnd' => OpIndicateurs::variation($jour['montant_tnd'], $veille['montant_tnd']),
                        'taux_reussite' => OpIndicateurs::variation($jour['taux_reussite'], $veille['taux_reussite'], 'points'),
                    ],
                    'notes' => $notes,
                    'genere_le' => $this->horodatage(),
                ];
            }
        );
    }

    // ------------------------------------------------------------------
    // Blocs 13 et 14, « remises utilisées » du bloc 3 : usage (en direct)
    // ------------------------------------------------------------------

    /**
     * Top 20 des marchands, remises par catégorie (avec période précédente et variation) et total
     * des remises utilisées. Le filtre d'offre ne s'applique pas à ces blocs.
     *
     * La période précédente n'est lue que si elle commence après le début de l'historique ;
     * sinon « precedent » et « variation » valent null.
     *
     * @return array{
     *   periode: array{debut: string, fin: string, duree: int, libelle: string},
     *   precedente: array{debut: string, fin: string, duree: int, libelle: string},
     *   disponible: bool, message: string|null,
     *   comparaison?: array{comparable: bool, message: string|null},
     *   remises_utilisees?: array{cle: string, libelle: string, unite: string, valeur: int, precedent: int|null,
     *                             variation: float|null, unite_variation: string, clients: int, clients_precedent: int|null},
     *   marchands?: list<array{rang: int, marchand: string, categorie: string, remises: int, clients: int}>,
     *   categories?: list<array{categorie: string, remises: int, clients: int, precedent: int|null, variation: float|null}>,
     *   source?: array<string, mixed>, genere_le?: string
     * }
     */
    public function usage(OpPeriode $periode): array
    {
        $precedente = $periode->precedente();
        $entete = ['periode' => $periode->toArray(), 'precedente' => $precedente->toArray()];

        return $entete + $this->enDirect(
            'usage',
            "usage:{$periode->debut()}:{$periode->fin()}",
            $this->ttl('usage'),
            function () use ($periode, $precedente): array {
                $comparable = $precedente->debut() >= OpPeriode::historiqueDepuis();

                $total = $this->source->totalRemises($periode->debut(), $periode->fin());
                $categories = $this->source->categories($periode->debut(), $periode->fin());
                $marchands = $this->source->marchands($periode->debut(), $periode->fin(), 20);

                $totalAvant = $comparable ? $this->source->totalRemises($precedente->debut(), $precedente->fin()) : null;
                $categoriesAvant = $comparable
                    ? array_column($this->source->categories($precedente->debut(), $precedente->fin()), 'remises', 'categorie')
                    : [];

                $lignes = [];
                foreach ($categories as $categorie) {
                    $avant = $comparable ? (int) ($categoriesAvant[$categorie['categorie']] ?? 0) : null;
                    $lignes[] = $categorie + [
                        'precedent' => $avant,
                        'variation' => OpIndicateurs::variation($categorie['remises'], $avant),
                    ];
                    unset($categoriesAvant[$categorie['categorie']]);
                }
                // Catégories utilisées avant et plus du tout maintenant : un vrai 0, pas une absence.
                foreach ($categoriesAvant as $nom => $avant) {
                    $lignes[] = [
                        'categorie' => (string) $nom,
                        'remises' => 0,
                        'clients' => 0,
                        'precedent' => (int) $avant,
                        'variation' => OpIndicateurs::variation(0, $avant),
                    ];
                }

                $rang = 0;

                return [
                    'comparaison' => [
                        'comparable' => $comparable,
                        'message' => $comparable ? null : OpIndicateurs::MESSAGE_NON_COMPARABLE,
                    ],
                    'remises_utilisees' => [
                        'cle' => 'remises_utilisees',
                        'libelle' => 'Remises utilisées',
                        'unite' => 'nombre',
                    ] + OpIndicateurs::comparer($total['remises'], $totalAvant['remises'] ?? null) + [
                        'clients' => $total['clients'],
                        'clients_precedent' => $totalAvant['clients'] ?? null,
                    ],
                    'marchands' => array_map(static function (array $marchand) use (&$rang): array {
                        return ['rang' => ++$rang] + $marchand;
                    }, $marchands),
                    'categories' => $lignes,
                    'source' => $this->fraicheurSource(OpSource::decaler($periode->fin(), 1).' 00:00:00', 'periode'),
                    'genere_le' => $this->horodatage(),
                ];
            }
        );
    }

    // ------------------------------------------------------------------
    // Bloc 15 : contrôles de la migration (en direct)
    // ------------------------------------------------------------------

    /**
     * Les 6 contrôles de la migration TIMWE → Playholding (§6.7). Chaque contrôle doit donner 0 :
     * « conforme », sinon « a_verifier » avec le nombre (jamais la liste des clients, §9).
     *
     * Les six requêtes du cahier des charges sont exécutées quelle que soit la période : sur une
     * période antérieure à la migration elles rendent 0, donc « conforme » (§4, §6.7, §8), avec une
     * remarque qui dit à partir de quand le contrôle porte. « indisponible » (valeur null) est
     * réservé à une requête qui échoue : jamais un faux « conforme » dans ce cas.
     *
     * Chaque contrôle est exécuté, limité dans le temps et mis en cache séparément : l'échec ou la
     * lenteur de l'un ne masque pas les autres et ne les fait pas recalculer.
     *
     * @return array{
     *   periode: array{debut: string, fin: string, duree: int, libelle: string},
     *   migration_le: string, disponible: bool, message: string|null,
     *   controles: list<array{code: string, libelle: string, valeur: int|null, statut: string,
     *                         statut_libelle: string, note: string|null}>,
     *   resume: array{conformes: int, a_verifier: int, indisponibles: int},
     *   source: array<string, mixed>, genere_le: string
     * }
     */
    public function migration(OpPeriode $periode): array
    {
        $cle = self::CACHE_PREFIXE."migration:{$periode->debut()}:{$periode->fin()}";

        try {
            $enCache = Cache::get($cle);
            if (is_array($enCache)) {
                return $enCache;
            }
        } catch (Throwable $e) {
            // Cache indisponible : calcul direct.
        }

        $migrationLe = (string) $this->config['migration_le'];
        $jourMigration = substr($migrationLe, 0, 10);
        $premierJourPlayholding = OpSource::decaler($jourMigration, 1);
        $avantMigration = $periode->fin() < $jourMigration;

        $controles = [];
        $echec = false;

        try {
            $requetes = (new OpSql($this->config))->controlesMigration($periode->debut(), $periode->fin());
        } catch (Throwable $e) {
            $this->signaler('migration', $e);
            $requetes = [];
            $echec = true;
        }

        foreach (OpSql::CONTROLES as $code => $libelle) {
            // F ne porte que sur les jours entièrement gérés par Playholding (lendemain de la migration).
            $applicableDes = $code === 'F' ? $premierJourPlayholding : $jourMigration;
            $valeur = null;
            $statut = self::INDISPONIBLE;
            $note = null;

            if (! isset($requetes[$code])) {
                $note = self::MESSAGE_INDISPONIBLE;
            } else {
                try {
                    $valeur = $this->controleMigration($code, $periode, $requetes[$code]);
                    $statut = $valeur === 0 ? self::CONFORME : self::A_VERIFIER;
                    if ($periode->fin() < $applicableDes) {
                        $note = $code === 'F'
                            ? 'Porte sur les opérations à partir du '.self::dateCourte($premierJourPlayholding)
                                .', premier jour entièrement géré par Playholding : aucune sur cette période.'
                            : 'Porte sur les opérations à partir de la migration du '
                                .self::dateCourte($jourMigration).' : aucune sur cette période.';
                    }
                } catch (Throwable $e) {
                    $this->signaler('migration.'.$code, $e);
                    $echec = true;
                    $note = self::MESSAGE_INDISPONIBLE;
                }
            }

            $controles[] = [
                'code' => $code,
                'libelle' => $libelle,
                'valeur' => $valeur,
                'statut' => $statut,
                'statut_libelle' => self::STATUTS_CONTROLE[$statut],
                'note' => $note,
            ];
        }

        $statuts = array_count_values(array_column($controles, 'statut'));
        $tousIndisponibles = ($statuts[self::INDISPONIBLE] ?? 0) === count($controles);

        $resultat = [
            'periode' => $periode->toArray(),
            'migration_le' => $migrationLe,
            // « disponible » = au moins un contrôle a pu être évalué.
            'disponible' => ! ($echec && $tousIndisponibles),
            'message' => $echec
                ? ($tousIndisponibles ? self::MESSAGE_INDISPONIBLE : 'Certains contrôles sont momentanément indisponibles.')
                : ($avantMigration
                    ? 'La période se termine avant la migration du '.self::dateCourte($jourMigration)
                        .' : aucune opération à contrôler.'
                    : null),
            'controles' => $controles,
            'resume' => [
                'conformes' => $statuts[self::CONFORME] ?? 0,
                'a_verifier' => $statuts[self::A_VERIFIER] ?? 0,
                'indisponibles' => $statuts[self::INDISPONIBLE] ?? 0,
            ],
            'source' => $this->fraicheurSource(OpSource::decaler($periode->fin(), 1).' 00:00:00', 'periode'),
            'genere_le' => $this->horodatage(),
        ];

        if (! $echec) {
            try {
                Cache::put($cle, $resultat, $this->ttl('migration'));
            } catch (Throwable $e) {
                // Cache indisponible : sans conséquence.
            }
        }

        return $resultat;
    }

    /**
     * Valeur d'un contrôle de la migration, gardée en cache contrôle par contrôle : quand l'un des
     * six échoue, la réponse d'ensemble n'est pas mise en cache, mais les cinq autres ne sont pas
     * relancés à chaque affichage. La requête est limitée dans le temps (config controles.delai_secondes)
     * pour qu'un contrôle lent échoue vite au lieu de bloquer la page.
     *
     * @param  array{0: string, 1: list<mixed>}  $requete
     *
     * @throws Throwable si la requête échoue ou dépasse le délai
     */
    private function controleMigration(string $code, OpPeriode $periode, array $requete): int
    {
        $cle = self::CACHE_PREFIXE."migration:{$code}:{$periode->debut()}:{$periode->fin()}";

        try {
            $enCache = Cache::get($cle);
            if (is_int($enCache)) {
                return $enCache;
            }
        } catch (Throwable $e) {
            // Cache indisponible : calcul direct.
        }

        $delai = (int) ($this->config['controles']['delai_secondes'] ?? 12);
        $ligne = $this->source->lireAvecDelai($requete, $delai)[0] ?? null;
        $valeur = (int) ($ligne->total ?? 0);

        try {
            Cache::put($cle, $valeur, $this->ttl('migration'));
        } catch (Throwable $e) {
            // Cache indisponible : sans conséquence.
        }

        return $valeur;
    }

    // ------------------------------------------------------------------
    // Interne
    // ------------------------------------------------------------------

    /**
     * Exécute un bloc « en direct » : résultat mis en cache, panne isolée.
     *
     * @param  callable(): array<string, mixed>  $calcul
     * @return array<string, mixed> ['disponible' => true, 'message' => null] + résultat, ou
     *                              ['disponible' => false, 'message' => ...] si la source ne répond pas
     */
    private function enDirect(string $bloc, string $cle, int $ttl, callable $calcul): array
    {
        $cle = self::CACHE_PREFIXE.$cle;

        try {
            $enCache = Cache::get($cle);
            if (is_array($enCache)) {
                return ['disponible' => true, 'message' => null] + $enCache;
            }
        } catch (Throwable $e) {
            // Cache indisponible : calcul direct.
        }

        try {
            $resultat = $calcul();
        } catch (Throwable $e) {
            $this->signaler($bloc, $e);

            return ['disponible' => false, 'message' => self::MESSAGE_INDISPONIBLE];
        }

        try {
            Cache::put($cle, $resultat, $ttl);
        } catch (Throwable $e) {
            // Cache indisponible : sans conséquence.
        }

        return ['disponible' => true, 'message' => null] + $resultat;
    }

    /**
     * Fraîcheur de la base source pour un bloc calculé en direct : horodatage de la dernière ligne
     * reçue dans transactions_history, retard par rapport à maintenant, et couverture de ce que
     * le bloc mesure.
     *
     * La source peut être une copie synchronisée de temps en temps (OP_SOURCE_DB_CONNECTION vide) :
     * sans cette information, un chiffre calculé sur une copie en retard ressemble à une vraie baisse.
     *
     * @param  string  $jusqua  instant ('Y-m-d H:i:s', Tunis) que la source doit avoir atteint pour
     *                          que le bloc soit complet
     * @param  string  $portee  'matin' (bloc 12 : aujourd'hui avant une heure) ou 'periode' (jours entiers)
     * @return array{a_jour_jusqua: string|null, retard_minutes: int|null, seuil_minutes: int,
     *               en_retard: bool, couvre: bool|null, message: string|null}
     *               couvre = null si la fraîcheur n'a pas pu être lue ; message = texte à afficher, ou null
     */
    private function fraicheurSource(string $jusqua, string $portee): array
    {
        $seuil = max(1, (int) ($this->config['source']['retard_minutes'] ?? 20));
        $inconnue = [
            'a_jour_jusqua' => null, 'retard_minutes' => null, 'seuil_minutes' => $seuil,
            'en_retard' => false, 'couvre' => null, 'message' => null,
        ];

        try {
            $derniere = $this->source->derniereActivite();
        } catch (Throwable $e) {
            $this->signaler('fraicheur_source', $e);

            return $inconnue;
        }

        if ($derniere === null) {
            return ['en_retard' => true, 'couvre' => false, 'message' => 'La base source ne contient aucune ligne : les chiffres de ce bloc ne peuvent pas être calculés.'] + $inconnue;
        }

        $fuseau = OpPeriode::fuseau();
        $maintenant = CarbonImmutable::now($fuseau);
        try {
            $instant = CarbonImmutable::createFromFormat('Y-m-d H:i:s', substr($derniere, 0, 19), $fuseau);
            $limite = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $jusqua, $fuseau);
        } catch (Throwable $e) {
            return $inconnue;
        }
        if (! $instant instanceof CarbonImmutable || ! $limite instanceof CarbonImmutable) {
            return $inconnue;
        }

        $retard = max(0, (int) floor(($maintenant->getTimestamp() - $instant->getTimestamp()) / 60));
        $enRetard = $retard > $seuil;
        // Le bloc est complet si la source a atteint l'instant mesuré, à la tolérance près
        // (la toute dernière ligne précède toujours un peu l'instant présent).
        $couvre = $portee === 'matin'
            ? $instant->getTimestamp() >= $limite->getTimestamp() - $seuil * 60
            : $instant->getTimestamp() >= $limite->getTimestamp();

        $quand = ($instant->format('Y-m-d') === $maintenant->format('Y-m-d') ? '' : 'le '.$instant->format('d/m/Y').' ')
            .'à '.self::heureCourte($instant->format('H:i'));
        $message = null;
        if ($portee === 'matin' && $enRetard) {
            $message = 'Source en retard : dernière ligne reçue '.$quand.' (il y a '.self::dureeCourte($retard).'). '
                .($couvre
                    ? 'La comparaison avant '.self::heureCourte($limite->format('H:i')).' n\'est pas touchée.'
                    : 'Les chiffres d\'aujourd\'hui s\'arrêtent à cette heure, ceux d\'hier vont jusqu\'à '
                        .self::heureCourte($limite->format('H:i')).' : aujourd\'hui est sous-estimé.');
        } elseif ($portee === 'periode' && ! $couvre) {
            $message = 'Source en retard : dernière ligne reçue '.$quand
                .'. La fin de la période n\'y est pas encore arrivée en entier : les chiffres de ce bloc sont incomplets.';
        }

        return [
            'a_jour_jusqua' => $instant->format('Y-m-d H:i:s'),
            'retard_minutes' => $retard,
            'seuil_minutes' => $seuil,
            'en_retard' => $enRetard,
            'couvre' => $couvre,
            'message' => $message,
        ];
    }

    /** « 15 h 27 », « 9 h ». */
    private static function heureCourte(string $hhmm): string
    {
        [$h, $m] = array_pad(explode(':', $hhmm), 2, '00');

        return ((int) $h).' h'.($m === '00' ? '' : ' '.$m);
    }

    /** « 12 min », « 2 h 05 », « 3 jours ». */
    private static function dureeCourte(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes.' min';
        }
        if ($minutes < 2880) {
            return intdiv($minutes, 60).' h '.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
        }

        return intdiv($minutes, 1440).' jours';
    }

    /**
     * Code du raccourci qui correspond exactement à la période, ou null pour des dates libres.
     */
    private function raccourciDe(OpPeriode $periode): ?string
    {
        foreach (array_keys(OpPeriode::RACCOURCIS) as $code) {
            try {
                if (OpPeriode::fromRaccourci($code)->egale($periode)) {
                    return $code;
                }
            } catch (OpPeriodeInvalideException $e) {
                continue;
            }
        }

        return null;
    }

    private function ttl(string $bloc): int
    {
        return max(1, (int) ($this->config['cache_ttl'][$bloc] ?? 120));
    }

    /**
     * Instant courant, heure de Tunis ('Y-m-d H:i:s').
     */
    private function horodatage(): string
    {
        return CarbonImmutable::now(OpPeriode::fuseau())->format('Y-m-d H:i:s');
    }

    /**
     * Journalise la panne d'un bloc : type et début du message, jamais de donnée de client (§9).
     * Toute suite de 6 chiffres ou plus est retirée du message : une erreur du serveur de base
     * peut citer une valeur lue (numéro de téléphone, identifiant) ; les dates restent lisibles.
     */
    private function signaler(string $bloc, Throwable $e): void
    {
        try {
            $message = preg_replace('/\d{6,}/', '[masqué]', mb_substr($e->getMessage(), 0, 300));
            Log::warning("Ooredoo Privilèges : bloc « {$bloc} » indisponible.", [
                'erreur' => get_class($e),
                'message' => $message ?? '',
            ]);
        } catch (Throwable $ignore) {
            // Journal indisponible : la panne reste isolée.
        }
    }

    private static function dateCourte(string $date): string
    {
        return substr($date, 8, 2).'/'.substr($date, 5, 2).'/'.substr($date, 0, 4);
    }
}
