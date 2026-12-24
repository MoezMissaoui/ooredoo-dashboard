<?php

namespace App\Services\OoredooPrivileges;

use DateTimeInterface;

/**
 * Calculs du dashboard Ooredoo Privilèges (cahier des charges §2 et §3) : indicateurs
 * prioritaires, variations, statuts d'alerte, tableau jour par jour.
 *
 * Classe pure : aucune requête, aucune configuration lue. Elle reçoit des lignes déjà
 * filtrées sur une offre, au format partagé (une ligne par jour) :
 *
 *   ['jour' => '2026-12-23', 'offre' => 'Toutes', 'nouveaux' => 2657, 'desabonnes' => 181,
 *    'actifs' => 6481, 'actifs_hors_essai' => 1861, 'facturations' => 1079,
 *    'prelevements_echoues' => null, 'revenu_tnd' => 383.8]
 *
 * Règles de calcul sur une période :
 *  - facturations, nouveaux, désabonnés, revenu : somme des jours ;
 *  - actifs, actifs hors essai, en essai : valeur du DERNIER jour (stock de fin de période) ;
 *  - taux de facturation : somme des facturations ÷ somme des actifs de chaque jour × 100.
 *
 * Arrondis (règle unique, appliquée partout) :
 *  - un taux est arrondi une fois, à 1 décimale ; sa variation en points et son statut sont
 *    calculés sur les taux arrondis : ce qui est affiché (29,2 % → 16,6 % = −12,6 points)
 *    est exactement ce qui est jugé ;
 *  - la variation en % d'un nombre est jugée sur sa valeur exacte (une baisse d'une seule
 *    unité est une baisse), puis arrondie à 1 décimale dans le résultat ;
 *  - le revenu est arrondi à 3 décimales (millimes).
 *
 * Donnée absente : null, jamais 0. Une variation inconnue donne le statut « indisponible »,
 * jamais une alerte.
 */
final class OpIndicateurs
{
    public const STATUT_ALERTE = 'alerte';

    public const STATUT_SURVEILLER = 'surveiller';

    public const STATUT_NORMAL = 'normal';

    public const STATUT_INDISPONIBLE = 'indisponible';

    /** Libellés des statuts (cahier des charges §2). */
    public const STATUTS = [
        self::STATUT_ALERTE => 'Alerte',
        self::STATUT_SURVEILLER => 'À surveiller',
        self::STATUT_NORMAL => 'Normal',
        self::STATUT_INDISPONIBLE => 'Non disponible',
    ];

    /** Les 5 indicateurs prioritaires, dans l'ordre du cahier des charges. */
    public const INDICATEURS = ['facturations', 'taux_facturation', 'actifs', 'nouveaux', 'desabonnes'];

    /** Autres chiffres calculés ici (bloc 3) ; les remises utilisées viennent d'une autre source. */
    public const AUTRES = ['taux_hors_essais', 'actifs_hors_essai', 'en_essai', 'revenu_tnd'];

    public const LIBELLES = [
        'facturations' => 'Facturations réussies',
        'taux_facturation' => 'Taux de facturation',
        'actifs' => 'Abonnés actifs en fin de journée',
        'nouveaux' => 'Nouveaux abonnés',
        'desabonnes' => 'Désabonnés',
        'taux_hors_essais' => 'Taux hors essais gratuits',
        'actifs_hors_essai' => 'Abonnés hors essai gratuit',
        'en_essai' => 'Abonnés en essai gratuit',
        'revenu_tnd' => 'Revenu TTC (TND)',
    ];

    /** Unité de la valeur : nombre, pct (taux en %) ou tnd. */
    public const UNITES = [
        'facturations' => 'nombre',
        'taux_facturation' => 'pct',
        'actifs' => 'nombre',
        'nouveaux' => 'nombre',
        'desabonnes' => 'nombre',
        'taux_hors_essais' => 'pct',
        'actifs_hors_essai' => 'nombre',
        'en_essai' => 'nombre',
        'revenu_tnd' => 'tnd',
    ];

    /** Unité de la variation : % pour un nombre, points pour un taux. */
    public const UNITES_VARIATION = [
        'facturations' => 'pct',
        'taux_facturation' => 'points',
        'actifs' => 'pct',
        'nouveaux' => 'pct',
        'desabonnes' => 'pct',
        'taux_hors_essais' => 'points',
        'actifs_hors_essai' => 'pct',
        'en_essai' => 'pct',
        'revenu_tnd' => 'pct',
    ];

    /** Seuils du cahier des charges ; mêmes valeurs que config('ooredoo_privileges.seuils'). */
    public const SEUILS_DEFAUT = [
        'facturations' => ['sens' => 'baisse', 'seuil' => 0, 'unite' => 'pct', 'niveau' => 'alerte'],
        'taux_facturation' => ['sens' => 'baisse', 'seuil' => 0, 'unite' => 'points', 'niveau' => 'alerte'],
        'actifs' => ['sens' => 'baisse', 'seuil' => 0, 'unite' => 'pct', 'niveau' => 'alerte'],
        'nouveaux' => ['sens' => 'baisse', 'seuil' => 20, 'unite' => 'pct', 'niveau' => 'surveiller'],
        'desabonnes' => ['sens' => 'hausse', 'seuil' => 30, 'unite' => 'pct', 'niveau' => 'surveiller'],
    ];

    public const SENS = ['baisse', 'hausse'];

    public const NIVEAUX = [self::STATUT_ALERTE, self::STATUT_SURVEILLER];

    public const MESSAGE_NON_COMPARABLE = 'Pas de période précédente comparable';

    public const MESSAGE_PERIODE_INCOMPLETE = 'Période choisie incomplète : comparaison non disponible';

    /** Colonnes du tableau jour par jour (bloc 5), hors « jour ». */
    private const COLONNES = [
        'nouveaux', 'desabonnes', 'actifs', 'actifs_hors_essai', 'facturations',
        'taux', 'taux_hors_essais', 'revenu_tnd',
    ];

    /**
     * Calcule les blocs 1, 2, 3 et 5 pour une offre et une période.
     *
     * La période précédente n'est comparable que si CHAQUE jour attendu a une ligne ; sinon
     * « precedent » et « variation » valent null partout et les statuts sont « indisponible ».
     * Il en va de même si la période choisie est elle-même incomplète : comparer une somme
     * partielle à une période entière reviendrait à compter les jours manquants pour zéro.
     * Dans ce cas les sommes portent sur les seuls jours disponibles (voir jours_manquants).
     *
     * @param  iterable<array<string,mixed>|object>  $lignes  Lignes de la période choisie (une offre)
     * @param  iterable<array<string,mixed>|object>  $lignesPrecedentes  Lignes de la période précédente (même offre)
     * @param  list<string>  $jours  Jours attendus de la période choisie (AAAA-MM-JJ)
     * @param  list<string>  $joursPrecedents  Jours attendus de la période précédente
     * @param  array<string,array<string,mixed>>|null  $seuils  Seuils par indicateur ; null = SEUILS_DEFAUT
     * @return array{
     *   indicateurs: list<array{cle:string,libelle:string,unite:string,valeur:int|float|null,precedent:int|float|null,
     *     variation:float|null,unite_variation:string,statut:string,statut_libelle:string,regle:string,
     *     seuil:array{sens:string,seuil:int|float,unite:string,niveau:string},
     *     taux_hors_essais?:array{libelle:string,valeur:float|null,precedent:float|null,variation:float|null,unite_variation:string}}>,
     *   autres: list<array{cle:string,libelle:string,unite:string,valeur:int|float|null,precedent:int|float|null,
     *     variation:float|null,unite_variation:string}>,
     *   alertes: list<array{indicateur:string,libelle:string,niveau:string,niveau_libelle:string,unite:string,
     *     valeur:int|float|null,precedent:int|float|null,variation:float|null,unite_variation:string,regle:string,
     *     taux_hors_essais?:array<string,mixed>}>,
     *   jours: list<array{jour:string,disponible:bool,nouveaux:int|null,desabonnes:int|null,actifs:int|null,
     *     actifs_hors_essai:int|null,facturations:int|null,taux:float|null,taux_hors_essais:float|null,revenu_tnd:float|null}>,
     *   total: array<string,int|float|null>,
     *   precedent: array<string,int|float|null>,
     *   variation: array<string,float|null>,
     *   comparaison: array{comparable:bool,message:string|null,motif:string|null},
     *   jours_manquants: list<string>,
     *   jours_manquants_precedents: list<string>
     * }
     */
    public function calculer(
        iterable $lignes,
        iterable $lignesPrecedentes,
        array $jours,
        array $joursPrecedents,
        ?array $seuils = null
    ): array {
        $seuils = self::normaliserSeuils($seuils);
        $courant = self::agreger($lignes, $jours);
        $precedent = self::agreger($lignesPrecedentes, $joursPrecedents);

        $comparaison = self::comparaison($courant, $precedent);
        if (! $comparaison['comparable']) {
            // Aucune comparaison : les valeurs précédentes ne sont pas exposées.
            $precedent['totaux'] = array_fill_keys(array_keys($precedent['totaux']), null);
        }

        $actuel = $courant['totaux'];
        $avant = $precedent['totaux'];

        $compagnon = ['libelle' => self::LIBELLES['taux_hors_essais']]
            + self::comparer($actuel['taux_hors_essais'], $avant['taux_hors_essais'], 'points');

        $indicateurs = [];
        $alertes = [];
        foreach (self::INDICATEURS as $cle) {
            $seuil = $seuils[$cle];
            $evaluation = self::evaluer($actuel[$cle], $avant[$cle], $seuil);

            $indicateur = [
                'cle' => $cle,
                'libelle' => self::LIBELLES[$cle],
                'unite' => self::UNITES[$cle],
                'valeur' => $actuel[$cle],
                'precedent' => $avant[$cle],
                'variation' => $evaluation['variation'],
                'unite_variation' => self::UNITES_VARIATION[$cle],
                'statut' => $evaluation['statut'],
                'statut_libelle' => self::STATUTS[$evaluation['statut']],
                'regle' => self::regle($seuil),
                'seuil' => $seuil,
            ];
            if ($cle === 'taux_facturation') {
                // Une campagne réussie fait baisser le taux (essais gratuits) : toujours joindre le taux hors essais.
                $indicateur['taux_hors_essais'] = $compagnon;
            }
            $indicateurs[] = $indicateur;

            if (in_array($evaluation['statut'], self::NIVEAUX, true)) {
                $alerte = [
                    'indicateur' => $cle,
                    'libelle' => self::LIBELLES[$cle],
                    'niveau' => $evaluation['statut'],
                    'niveau_libelle' => self::STATUTS[$evaluation['statut']],
                    'unite' => self::UNITES[$cle],
                    'valeur' => $actuel[$cle],
                    'precedent' => $avant[$cle],
                    'variation' => $evaluation['variation'],
                    'unite_variation' => self::UNITES_VARIATION[$cle],
                    'regle' => self::regle($seuil),
                ];
                if ($cle === 'taux_facturation') {
                    $alerte['taux_hors_essais'] = $compagnon;
                }
                $alertes[] = $alerte;
            }
        }

        // Alertes (rouge) avant « à surveiller » (orange), ordre du cahier des charges conservé.
        $rouges = array_filter($alertes, static fn (array $a): bool => $a['niveau'] === self::STATUT_ALERTE);
        $oranges = array_filter($alertes, static fn (array $a): bool => $a['niveau'] !== self::STATUT_ALERTE);
        $alertes = array_merge(array_values($rouges), array_values($oranges));

        $autres = [];
        foreach (self::AUTRES as $cle) {
            $autres[] = [
                'cle' => $cle,
                'libelle' => self::LIBELLES[$cle],
                'unite' => self::UNITES[$cle],
            ] + self::comparer($actuel[$cle], $avant[$cle], self::UNITES_VARIATION[$cle]);
        }

        $total = self::lignePied($actuel);
        $pied = self::lignePied($avant);
        $variation = [];
        foreach (self::COLONNES as $colonne) {
            $unite = in_array($colonne, ['taux', 'taux_hors_essais'], true) ? 'points' : 'pct';
            $variation[$colonne] = self::variation($total[$colonne], $pied[$colonne], $unite);
        }

        return [
            'indicateurs' => $indicateurs,
            'autres' => $autres,
            'alertes' => $alertes,
            'jours' => self::lignesJours($courant['par_jour']),
            'total' => $total,
            'precedent' => $pied,
            'variation' => $variation,
            'comparaison' => $comparaison,
            'jours_manquants' => $courant['manquants'],
            'jours_manquants_precedents' => $precedent['manquants'],
        ];
    }

    /**
     * Taux en %, arrondi à 1 décimale : numérateur ÷ dénominateur × 100.
     *
     * @param  int|float|string|null  $numerateur
     * @param  int|float|string|null  $denominateur
     * @return float|null null si une valeur manque ou si le dénominateur est nul
     */
    public static function taux($numerateur, $denominateur): ?float
    {
        $numerateur = self::nombre($numerateur);
        $denominateur = self::nombre($denominateur);
        if ($numerateur === null || $denominateur === null || $denominateur <= 0) {
            return null;
        }

        return round($numerateur * 100 / $denominateur, 1);
    }

    /**
     * Taux de réussite des prélèvements : réussis ÷ (réussis + échoués) × 100.
     *
     * @param  int|float|string|null  $reussis
     * @param  int|float|string|null  $echoues  null = échecs non enregistrés (avant le 24/12/2026)
     * @return float|null null (« non disponible ») si les échecs sont inconnus : jamais 100 %
     */
    public static function tauxReussite($reussis, $echoues): ?float
    {
        $reussis = self::nombre($reussis);
        $echoues = self::nombre($echoues);
        if ($reussis === null || $echoues === null) {
            return null;
        }

        return self::taux($reussis, $reussis + $echoues);
    }

    /**
     * Conversion après essai : nouveaux abonnés facturés au moins une fois en 7 jours ÷ nouveaux abonnés × 100.
     *
     * @param  int|float|string|null  $inscrits
     * @param  int|float|string|null  $factures7j
     */
    public static function conversion($inscrits, $factures7j): ?float
    {
        return self::taux($factures7j, $inscrits);
    }

    /**
     * Variation exacte (non arrondie) entre la période choisie et la période précédente.
     *
     * 'pct'    : (valeur − précédent) ÷ précédent × 100 ; null si le précédent est nul ou absent.
     * 'points' : valeur − précédent (deux taux déjà arrondis à 1 décimale), arrondi à 1 décimale.
     *
     * @param  int|float|string|null  $valeur
     * @param  int|float|string|null  $precedent
     */
    public static function variationExacte($valeur, $precedent, string $unite = 'pct'): ?float
    {
        $valeur = self::nombre($valeur);
        $precedent = self::nombre($precedent);
        if ($valeur === null || $precedent === null) {
            return null;
        }

        if ($unite === 'points') {
            return self::sansZeroNegatif(round($valeur - $precedent, 1));
        }

        if ($precedent == 0) {
            return null;
        }

        // Multiplication avant division : une variation de −20 % tombe exactement sur −20.
        return ($valeur - $precedent) * 100 / abs($precedent);
    }

    /**
     * Variation prête à afficher, arrondie à 1 décimale (en % ou en points).
     *
     * @param  int|float|string|null  $valeur
     * @param  int|float|string|null  $precedent
     */
    public static function variation($valeur, $precedent, string $unite = 'pct'): ?float
    {
        $exacte = self::variationExacte($valeur, $precedent, $unite);

        return $exacte === null ? null : self::sansZeroNegatif(round($exacte, 1));
    }

    /**
     * Statut d'une variation au regard d'un seuil.
     *
     * sens 'baisse' : déclenché si variation < −seuil (seuil 0 = toute baisse) ;
     * sens 'hausse' : déclenché si variation > +seuil. Le seuil lui-même n'est pas déclenchant.
     *
     * @param  float|int|null  $variation  En % ou en points ; null = inconnue
     * @param  array{sens?:string,seuil?:int|float,niveau?:string}  $seuil
     * @return string 'alerte' | 'surveiller' | 'normal' | 'indisponible'
     */
    public static function statut($variation, array $seuil): string
    {
        if ($variation === null) {
            return self::STATUT_INDISPONIBLE;
        }

        $limite = (float) ($seuil['seuil'] ?? 0);
        $niveau = in_array($seuil['niveau'] ?? null, self::NIVEAUX, true) ? $seuil['niveau'] : self::STATUT_ALERTE;
        $declenche = ($seuil['sens'] ?? 'baisse') === 'hausse'
            ? $variation > $limite
            : $variation < -$limite;

        return $declenche ? $niveau : self::STATUT_NORMAL;
    }

    /**
     * Variation affichable et statut d'un indicateur, selon la règle d'arrondi de la classe :
     * le statut d'un nombre est jugé sur la variation exacte, celui d'un taux sur les taux arrondis.
     *
     * Précédent égal à 0 (nombre) : variation null (pourcentage non calculable), statut décidé
     * sur le sens — « normal » pour une règle de baisse, niveau du seuil pour une règle de hausse
     * si la valeur est positive. « indisponible » seulement quand une valeur manque.
     *
     * @param  int|float|string|null  $valeur
     * @param  int|float|string|null  $precedent
     * @param  array{sens?:string,seuil?:int|float,unite?:string,niveau?:string}  $seuil
     * @return array{variation: float|null, statut: string}
     */
    public static function evaluer($valeur, $precedent, array $seuil): array
    {
        $unite = ($seuil['unite'] ?? 'pct') === 'points' ? 'points' : 'pct';
        $exacte = self::variationExacte($valeur, $precedent, $unite);
        $statut = self::statut($exacte, $seuil);

        // Valeur précédente égale à 0 : le pourcentage n'existe pas, mais les deux valeurs sont
        // connues et le sens de l'évolution aussi. « Non disponible » est réservé aux données
        // absentes (§10.6) : on ne peut pas baisser sous 0 (« Normal », §2), et passer de 0 à
        // une valeur positive dépasse tout seuil de hausse exprimé en %.
        if ($exacte === null && $unite === 'pct') {
            $actuelle = self::nombre($valeur);
            $avant = self::nombre($precedent);
            if ($actuelle !== null && $avant !== null && $avant == 0) {
                $niveau = in_array($seuil['niveau'] ?? null, self::NIVEAUX, true) ? $seuil['niveau'] : self::STATUT_ALERTE;
                $declenche = ($seuil['sens'] ?? 'baisse') === 'hausse' ? $actuelle > 0 : $actuelle < 0;
                $statut = $declenche ? $niveau : self::STATUT_NORMAL;
            }
        }

        return [
            'variation' => $exacte === null ? null : self::sansZeroNegatif(round($exacte, 1)),
            'statut' => $statut,
        ];
    }

    /**
     * Valeur, valeur précédente et variation d'un chiffre (cartes du bloc 3, remises, etc.).
     *
     * @param  int|float|null  $valeur
     * @param  int|float|null  $precedent
     * @return array{valeur:int|float|null,precedent:int|float|null,variation:float|null,unite_variation:string}
     */
    public static function comparer($valeur, $precedent, string $unite = 'pct'): array
    {
        return [
            'valeur' => $valeur,
            'precedent' => $precedent,
            'variation' => self::variation($valeur, $precedent, $unite),
            'unite_variation' => $unite === 'points' ? 'points' : 'pct',
        ];
    }

    /**
     * Variation en % point par point entre deux séries alignées (blocs 4 et 10).
     *
     * @param  array<int|string,int|float|null>  $courantes
     * @param  array<int|string,int|float|null>  $precedentes
     * @return list<float|null> Une variation par point de la série courante ; null si non calculable
     */
    public static function variations(array $courantes, array $precedentes): array
    {
        $precedentes = array_values($precedentes);
        $variations = [];
        foreach (array_values($courantes) as $i => $valeur) {
            $variations[] = self::variation($valeur, $precedentes[$i] ?? null);
        }

        return $variations;
    }

    /**
     * Description lisible de la règle d'un seuil : « Toute baisse par rapport à la période
     * précédente », « Baisse de plus de 20 % », « Hausse de plus de 1,5 point ».
     *
     * @param  array{sens?:string,seuil?:int|float,unite?:string}  $seuil
     */
    public static function regle(array $seuil): string
    {
        $sens = ($seuil['sens'] ?? 'baisse') === 'hausse' ? 'hausse' : 'baisse';
        $limite = (float) ($seuil['seuil'] ?? 0);

        if ($limite <= 0) {
            return 'Toute '.$sens.' par rapport à la période précédente';
        }

        $nombre = rtrim(rtrim(number_format($limite, 2, ',', ''), '0'), ',');
        $unite = ($seuil['unite'] ?? 'pct') === 'points'
            ? ($limite < 2 ? 'point' : 'points')
            : '%';

        return ucfirst($sens).' de plus de '.$nombre.' '.$unite;
    }

    /**
     * Complète des seuils partiels avec ceux du cahier des charges. L'unité est imposée par
     * l'indicateur (points pour le taux, % pour les nombres) ; une valeur invalide est remplacée
     * par la valeur par défaut. Les indicateurs inconnus sont ignorés.
     *
     * @param  array<string,mixed>|null  $seuils
     * @return array<string,array{sens:string,seuil:int|float,unite:string,niveau:string}> Les 5 indicateurs, dans l'ordre
     */
    public static function normaliserSeuils(?array $seuils): array
    {
        $normalises = [];
        foreach (self::SEUILS_DEFAUT as $cle => $defaut) {
            $seuil = is_array($seuils[$cle] ?? null) ? $seuils[$cle] : [];

            $limite = $seuil['seuil'] ?? null;
            $limite = is_numeric($limite) && is_finite((float) $limite) && (float) $limite >= 0
                ? $limite + 0
                : $defaut['seuil'];

            $normalises[$cle] = [
                'sens' => in_array($seuil['sens'] ?? null, self::SENS, true) ? $seuil['sens'] : $defaut['sens'],
                'seuil' => $limite,
                'unite' => $defaut['unite'],
                'niveau' => in_array($seuil['niveau'] ?? null, self::NIVEAUX, true) ? $seuil['niveau'] : $defaut['niveau'],
            ];
        }

        return $normalises;
    }

    /**
     * Rassemble les lignes d'une période : valeurs par jour, jours manquants et totaux.
     *
     * @param  iterable<array<string,mixed>|object>  $lignes
     * @param  list<string>  $jours  Jours attendus
     * @return array{par_jour: array<string,array<string,int|float|null>|null>, manquants: list<string>,
     *               complet: bool, totaux: array<string,int|float|null>}
     */
    private static function agreger(iterable $lignes, array $jours): array
    {
        $parJour = [];
        foreach ($jours as $jour) {
            $parJour[self::jour($jour)] = null;
        }

        foreach ($lignes as $ligne) {
            $ligne = self::tableau($ligne);
            $jour = self::jour($ligne['jour'] ?? null);
            // Les lignes hors période sont ignorées ; en cas de doublon, la dernière l'emporte.
            if ($jour !== null && array_key_exists($jour, $parJour)) {
                $parJour[$jour] = [
                    'nouveaux' => self::entier($ligne['nouveaux'] ?? null),
                    'desabonnes' => self::entier($ligne['desabonnes'] ?? null),
                    'actifs' => self::entier($ligne['actifs'] ?? null),
                    'actifs_hors_essai' => self::entier($ligne['actifs_hors_essai'] ?? null),
                    'facturations' => self::entier($ligne['facturations'] ?? null),
                    'revenu_tnd' => self::nombre($ligne['revenu_tnd'] ?? null),
                ];
            }
        }

        $manquants = array_keys(array_filter($parJour, static fn ($ligne): bool => $ligne === null));
        $disponibles = array_filter($parJour, static fn ($ligne): bool => $ligne !== null);

        $sommes = [];
        foreach (['nouveaux', 'desabonnes', 'actifs', 'actifs_hors_essai', 'facturations', 'revenu_tnd'] as $champ) {
            $sommes[$champ] = self::somme(array_column($disponibles, $champ));
        }

        // Stock de fin de période : la ligne du dernier jour attendu, et aucune autre.
        $dernierJour = $parJour === [] ? null : array_key_last($parJour);
        $fin = $dernierJour === null ? null : $parJour[$dernierJour];
        $actifs = $fin['actifs'] ?? null;
        $horsEssai = $fin['actifs_hors_essai'] ?? null;

        return [
            'par_jour' => $parJour,
            'manquants' => array_values(array_map('strval', $manquants)),
            'complet' => $parJour !== [] && $manquants === [],
            'totaux' => [
                'facturations' => $sommes['facturations'],
                'taux_facturation' => self::taux($sommes['facturations'], $sommes['actifs']),
                'actifs' => $actifs,
                'nouveaux' => $sommes['nouveaux'],
                'desabonnes' => $sommes['desabonnes'],
                'taux_hors_essais' => self::taux($sommes['facturations'], $sommes['actifs_hors_essai']),
                'actifs_hors_essai' => $horsEssai,
                'en_essai' => $actifs === null || $horsEssai === null ? null : $actifs - $horsEssai,
                'revenu_tnd' => $sommes['revenu_tnd'] === null ? null : round($sommes['revenu_tnd'], 3),
            ],
        ];
    }

    /**
     * @param  array{complet: bool, par_jour: array<string,mixed>}  $courant
     * @param  array{complet: bool, par_jour: array<string,mixed>}  $precedent
     * @return array{comparable: bool, message: string|null, motif: string|null}
     */
    private static function comparaison(array $courant, array $precedent): array
    {
        if (! $precedent['complet']) {
            return [
                'comparable' => false,
                'message' => self::MESSAGE_NON_COMPARABLE,
                'motif' => 'periode_precedente_incomplete',
            ];
        }
        if (! $courant['complet']) {
            return [
                'comparable' => false,
                'message' => self::MESSAGE_PERIODE_INCOMPLETE,
                'motif' => 'periode_incomplete',
            ];
        }

        return ['comparable' => true, 'message' => null, 'motif' => null];
    }

    /**
     * Lignes du tableau jour par jour ; un jour sans donnée garde des null (« non disponible »).
     *
     * @param  array<string,array<string,int|float|null>|null>  $parJour
     * @return list<array<string,mixed>>
     */
    private static function lignesJours(array $parJour): array
    {
        $lignes = [];
        foreach ($parJour as $jour => $ligne) {
            $lignes[] = [
                'jour' => (string) $jour,
                'disponible' => $ligne !== null,
                'nouveaux' => $ligne['nouveaux'] ?? null,
                'desabonnes' => $ligne['desabonnes'] ?? null,
                'actifs' => $ligne['actifs'] ?? null,
                'actifs_hors_essai' => $ligne['actifs_hors_essai'] ?? null,
                'facturations' => $ligne['facturations'] ?? null,
                'taux' => self::taux($ligne['facturations'] ?? null, $ligne['actifs'] ?? null),
                'taux_hors_essais' => self::taux($ligne['facturations'] ?? null, $ligne['actifs_hors_essai'] ?? null),
                'revenu_tnd' => isset($ligne['revenu_tnd']) ? round($ligne['revenu_tnd'], 3) : null,
            ];
        }

        return $lignes;
    }

    /**
     * Ligne de pied du tableau (total ou période précédente), mêmes colonnes que les jours.
     * « actifs » et « actifs_hors_essai » y sont des stocks de fin de période, pas des sommes.
     *
     * @param  array<string,int|float|null>  $totaux
     * @return array<string,int|float|null>
     */
    private static function lignePied(array $totaux): array
    {
        return [
            'nouveaux' => $totaux['nouveaux'],
            'desabonnes' => $totaux['desabonnes'],
            'actifs' => $totaux['actifs'],
            'actifs_hors_essai' => $totaux['actifs_hors_essai'],
            'facturations' => $totaux['facturations'],
            'taux' => $totaux['taux_facturation'],
            'taux_hors_essais' => $totaux['taux_hors_essais'],
            'revenu_tnd' => $totaux['revenu_tnd'],
        ];
    }

    /**
     * Somme des valeurs connues ; null (et non 0) s'il n'y en a aucune.
     *
     * @param  array<int,int|float|null>  $valeurs
     * @return int|float|null
     */
    private static function somme(array $valeurs)
    {
        $connues = array_filter($valeurs, static fn ($valeur): bool => $valeur !== null);

        return $connues === [] ? null : array_sum($connues);
    }

    /**
     * @param  mixed  $valeur
     * @return int|float|null null si la valeur n'est pas un nombre
     */
    private static function nombre($valeur)
    {
        if (is_int($valeur) || is_float($valeur)) {
            return is_finite((float) $valeur) ? $valeur : null;
        }

        return is_string($valeur) && is_numeric($valeur) ? (float) $valeur : null;
    }

    /**
     * @param  mixed  $valeur
     */
    private static function entier($valeur): ?int
    {
        $nombre = self::nombre($valeur);

        return $nombre === null ? null : (int) round($nombre);
    }

    /**
     * Jour AAAA-MM-JJ d'une valeur de colonne (chaîne, date ou date et heure).
     *
     * @param  mixed  $jour
     */
    private static function jour($jour): ?string
    {
        if ($jour instanceof DateTimeInterface) {
            return $jour->format('Y-m-d');
        }
        if (! is_string($jour) || preg_match('/^\d{4}-\d{2}-\d{2}/', $jour) !== 1) {
            return null;
        }

        return substr($jour, 0, 10);
    }

    /**
     * @param  mixed  $ligne  Tableau, modèle Eloquent ou objet de résultat
     * @return array<string,mixed>
     */
    private static function tableau($ligne): array
    {
        if (is_array($ligne)) {
            return $ligne;
        }
        if (is_object($ligne) && method_exists($ligne, 'getAttributes')) {
            return $ligne->getAttributes();
        }
        if (is_object($ligne) && method_exists($ligne, 'toArray')) {
            return (array) $ligne->toArray();
        }

        return is_object($ligne) ? get_object_vars($ligne) : [];
    }

    private static function sansZeroNegatif(float $valeur): float
    {
        return $valeur == 0.0 ? 0.0 : $valeur;
    }
}
