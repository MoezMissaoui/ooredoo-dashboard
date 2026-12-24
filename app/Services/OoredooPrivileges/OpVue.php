<?php

namespace App\Services\OoredooPrivileges;

/**
 * Blocs du dashboard Ooredoo Privilèges (cahier des charges §4) et vue enregistrée par
 * l'utilisateur (§3 : afficher, masquer, déplacer les blocs, puis enregistrer sa vue).
 *
 * Classe pure : aucune requête. La vue est rangée par l'appelant dans
 * users.preferences['ooredoo_privileges']['vue'].
 *
 * Forme d'une vue :
 *   ['blocs' => ['alertes', 'indicateurs', ...],   // les 15 blocs, dans l'ordre d'affichage
 *    'masques' => ['marchands'],                   // blocs masqués
 *    'raccourci' => '7j',                          // période par défaut (code d'OpPeriode::RACCOURCIS)
 *    'offre' => 'Toutes']                          // offre par défaut
 */
final class OpVue
{
    /**
     * Les 15 blocs, dans l'ordre du cahier des charges.
     * api : point d'entrée qui alimente le bloc ; filtre_offre : le filtre d'offre s'applique ;
     * filtre_dates : le filtre de dates s'applique ; revenus : le bloc contient des montants.
     */
    private const BLOCS = [
        'alertes' => ['Alertes', 'synthese', true, true, false],
        'indicateurs' => ['Les 5 indicateurs prioritaires', 'synthese', true, true, false],
        'autres_chiffres' => ['Autres chiffres', 'synthese', true, true, true],
        'semaines' => ['Semaine en cours et semaine précédente', 'semaines', true, true, false],
        'detail_jours' => ['Détail jour par jour', 'synthese', true, true, true],
        'revenus_offres' => ['Revenus par jour et par offre', 'synthese', true, true, true],
        'actifs_offres' => ['Abonnés actifs par jour et par offre', 'synthese', true, true, false],
        'taux_facturation' => ['Taux de facturation par jour', 'synthese', true, true, false],
        'nouveaux_desabonnes' => ['Nouveaux et désabonnés par jour', 'synthese', true, true, false],
        'nouveaux_heure' => ['Nouveaux abonnés par heure', 'heures', true, true, false],
        'conversion' => ['Conversion après essai gratuit', 'conversion', true, true, false],
        'prelevements_matin' => ['Prélèvements du matin', 'prelevements_matin', true, false, true],
        'marchands' => ['Top 20 des marchands', 'usage', false, true, false],
        'categories' => ['Remises par catégorie', 'usage', false, true, false],
        'migration' => ['Contrôles de la migration', 'migration', false, true, false],
    ];

    /**
     * Liste des blocs, dans l'ordre du cahier des charges.
     *
     * @return list<array{id: string, numero: int, titre: string, api: string, filtre_offre: bool,
     *                    filtre_dates: bool, revenus: bool}>
     */
    public static function blocs(): array
    {
        $blocs = [];
        $numero = 0;
        foreach (self::BLOCS as $id => [$titre, $api, $filtreOffre, $filtreDates, $revenus]) {
            $blocs[] = [
                'id' => $id,
                'numero' => ++$numero,
                'titre' => $titre,
                'api' => $api,
                'filtre_offre' => $filtreOffre,
                'filtre_dates' => $filtreDates,
                'revenus' => $revenus,
            ];
        }

        return $blocs;
    }

    /**
     * Identifiants des blocs, dans l'ordre du cahier des charges.
     *
     * @return list<string>
     */
    public static function identifiants(): array
    {
        return array_keys(self::BLOCS);
    }

    /**
     * Vue par défaut : tous les blocs visibles, dans l'ordre du cahier des charges,
     * 7 derniers jours complets, toutes les offres.
     *
     * @return array{blocs: list<string>, masques: list<string>, raccourci: string, offre: string}
     */
    public static function parDefaut(): array
    {
        return [
            'blocs' => self::identifiants(),
            'masques' => [],
            'raccourci' => OpPeriode::RACCOURCI_DEFAUT,
            'offre' => OpSql::TOUTES,
        ];
    }

    /**
     * Contrôle une vue envoyée par l'utilisateur et la rend normalisée.
     *
     * Champs : blocs (ordre d'affichage ; les blocs non cités sont ajoutés à la fin), masques,
     * raccourci, offre. Un champ absent prend la valeur par défaut. Tout autre champ est ignoré.
     *
     * @param  array<string, mixed>  $donnees
     * @param  list<string>  $offres  Offres acceptées (« Toutes » comprise)
     * @return array{blocs: list<string>, masques: list<string>, raccourci: string, offre: string}
     *
     * @throws OpParametresInvalidesException
     */
    public static function valider(array $donnees, array $offres): array
    {
        $defaut = self::parDefaut();
        $connus = self::identifiants();
        $erreurs = [];

        $blocs = $donnees['blocs'] ?? $defaut['blocs'];
        if (! self::estListeDeTextes($blocs)) {
            $erreurs['blocs'][] = 'La liste des blocs doit être une liste d\'identifiants.';
            $blocs = [];
        } elseif (array_diff($blocs, $connus) !== []) {
            $erreurs['blocs'][] = 'Bloc inconnu : '.self::apercu(array_diff($blocs, $connus)).'.';
        } elseif (count($blocs) !== count(array_unique($blocs))) {
            $erreurs['blocs'][] = 'Un bloc ne peut figurer qu\'une fois dans la vue.';
        }

        $masques = $donnees['masques'] ?? $defaut['masques'];
        if (! self::estListeDeTextes($masques)) {
            $erreurs['masques'][] = 'La liste des blocs masqués doit être une liste d\'identifiants.';
            $masques = [];
        } elseif (array_diff($masques, $connus) !== []) {
            $erreurs['masques'][] = 'Bloc inconnu : '.self::apercu(array_diff($masques, $connus)).'.';
        }

        $raccourci = $donnees['raccourci'] ?? $defaut['raccourci'];
        if (! is_string($raccourci) || ! isset(OpPeriode::RACCOURCIS[$raccourci])) {
            $erreurs['raccourci'][] = 'Raccourci de période inconnu. Valeurs possibles : '
                .implode(', ', array_keys(OpPeriode::RACCOURCIS)).'.';
        }

        $offre = $donnees['offre'] ?? $defaut['offre'];
        if (! is_string($offre) || ! in_array($offre, $offres, true)) {
            $erreurs['offre'][] = 'Offre inconnue. Valeurs possibles : '.implode(', ', $offres).'.';
        }

        if ($erreurs !== []) {
            throw new OpParametresInvalidesException($erreurs);
        }

        return [
            'blocs' => self::completer($blocs),
            'masques' => array_values(array_intersect($connus, $masques)),
            'raccourci' => $raccourci,
            'offre' => $offre,
        ];
    }

    /**
     * Relit une vue enregistrée, sans jamais échouer : les blocs disparus sont retirés, les
     * nouveaux blocs ajoutés à la fin, une valeur devenue invalide reprend sa valeur par défaut.
     *
     * @param  mixed  $enregistree  Contenu de preferences['ooredoo_privileges']['vue']
     * @param  list<string>  $offres  Offres acceptées (« Toutes » comprise)
     * @return array{blocs: list<string>, masques: list<string>, raccourci: string, offre: string}|null
     *                                                                                                  null = aucune vue enregistrée
     */
    public static function relire($enregistree, array $offres): ?array
    {
        if (! is_array($enregistree) || $enregistree === []) {
            return null;
        }

        $defaut = self::parDefaut();
        $connus = self::identifiants();

        $blocs = self::estListeDeTextes($enregistree['blocs'] ?? null) ? $enregistree['blocs'] : [];
        $masques = self::estListeDeTextes($enregistree['masques'] ?? null) ? $enregistree['masques'] : [];
        $raccourci = $enregistree['raccourci'] ?? null;
        $offre = $enregistree['offre'] ?? null;

        return [
            'blocs' => self::completer(array_values(array_unique(array_intersect($blocs, $connus)))),
            'masques' => array_values(array_intersect($connus, $masques)),
            'raccourci' => is_string($raccourci) && isset(OpPeriode::RACCOURCIS[$raccourci])
                ? $raccourci
                : $defaut['raccourci'],
            'offre' => is_string($offre) && in_array($offre, $offres, true) ? $offre : $defaut['offre'],
        ];
    }

    /**
     * Ajoute à la fin, dans l'ordre du cahier des charges, les blocs absents de la liste.
     *
     * @param  list<string>  $blocs
     * @return list<string>
     */
    private static function completer(array $blocs): array
    {
        return array_values(array_merge($blocs, array_diff(self::identifiants(), $blocs)));
    }

    /**
     * @param  mixed  $valeur
     */
    private static function estListeDeTextes($valeur): bool
    {
        if (! is_array($valeur) || $valeur !== array_values($valeur)) {
            return false;
        }
        foreach ($valeur as $element) {
            if (! is_string($element)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Texte court et sûr d'identifiants reçus de l'extérieur, pour un message d'erreur.
     *
     * @param  array<int, string>  $identifiants
     */
    private static function apercu(array $identifiants): string
    {
        $propres = array_map(
            static fn (string $id): string => mb_substr(preg_replace('/[^\w\-]+/u', '', $id) ?? '', 0, 40),
            array_slice(array_values($identifiants), 0, 3)
        );

        return '« '.implode(' », « ', $propres).' »';
    }
}
