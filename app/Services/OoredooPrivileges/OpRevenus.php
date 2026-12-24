<?php

namespace App\Services\OoredooPrivileges;

/**
 * Revenus du dashboard Ooredoo Privilèges (cahier des charges §9) : mention obligatoire à côté de
 * chaque montant et masquage côté serveur pour les profils qui ne doivent pas les voir.
 *
 * Convention suivie par toutes les réponses de l'API : un chiffre de revenu vit toujours
 *  - sous une clé qui commence par « revenu » ou « montant » (revenu_tnd, montant_tnd,
 *    revenus_par_offre...) ;
 *  - ou dans une carte dont le champ « cle » commence par « revenu » ou « montant ».
 * Le masquage s'appuie sur cette seule convention : il ne dépend d'aucune liste de blocs.
 */
final class OpRevenus
{
    /** Mention à afficher à côté de chaque montant. */
    public const MENTION = "TTC, avant partage avec l'opérateur";

    public const DEVISE = 'TND';

    private const MOTIF = '/^(revenus?|montants?)(_|$)/i';

    /**
     * Retire tous les montants d'une réponse : chaque chiffre de revenu devient null.
     * La structure (clés, dates, libellés, longueur des séries) est conservée.
     *
     * @param  array<int|string, mixed>  $donnees
     * @return array<int|string, mixed>
     */
    public static function masquer(array $donnees): array
    {
        // Carte « revenu » : {cle: 'revenu_tnd', valeur, precedent, variation, ...}.
        if (isset($donnees['cle']) && is_string($donnees['cle']) && self::estCleRevenu($donnees['cle'])) {
            return ['masque' => true] + self::vider($donnees);
        }

        foreach ($donnees as $cle => $valeur) {
            if (is_string($cle) && self::estCleRevenu($cle)) {
                $donnees[$cle] = self::vider($valeur);
            } elseif (is_array($valeur)) {
                $donnees[$cle] = self::masquer($valeur);
            }
        }

        return $donnees;
    }

    /**
     * La clé désigne-t-elle un montant (revenu_tnd, montant_tnd, revenus_par_offre...) ?
     */
    public static function estCleRevenu(string $cle): bool
    {
        return preg_match(self::MOTIF, $cle) === 1;
    }

    /**
     * Met à null tous les nombres d'une valeur (y compris les chaînes numériques) ;
     * les textes, dates et booléens sont conservés.
     *
     * @param  mixed  $valeur
     * @return mixed
     */
    private static function vider($valeur)
    {
        if (is_array($valeur)) {
            foreach ($valeur as $cle => $element) {
                $valeur[$cle] = self::vider($element);
            }

            return $valeur;
        }

        if (is_int($valeur) || is_float($valeur) || (is_string($valeur) && is_numeric($valeur))) {
            return null;
        }

        return $valeur;
    }
}
