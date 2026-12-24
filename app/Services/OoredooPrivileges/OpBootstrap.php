<?php

namespace App\Services\OoredooPrivileges;

use App\Models\User;

/**
 * Objet de départ (« bootstrap ») de la rubrique Ooredoo Privilèges, intégrée au tableau de bord
 * existant (/dashboard, onglet « Ooredoo Privilèges »).
 *
 * Il contient tout ce qu'il faut pour le premier affichage : droits du compte, vue enregistrée,
 * bornes des filtres, liste des blocs et adresses de l'API. Aucun chiffre et aucune donnée de
 * client : les chiffres viennent ensuite de /ooredoo-privileges/api/*.
 *
 * Les adresses des réglages ne sont renseignées que pour les comptes qui peuvent les modifier.
 */
final class OpBootstrap
{
    /** Nom de l'onglet dans le tableau de bord (id du panneau, paramètre ?tab=). */
    public const ONGLET = 'ooredoo-privileges';

    /**
     * Adresse (relative) de la rubrique : le tableau de bord, onglet Ooredoo Privilèges ouvert.
     */
    public static function adressePage(): string
    {
        return route('dashboard', ['tab' => self::ONGLET], false);
    }

    /**
     * @return array<string, mixed>
     */
    public function pour(User $utilisateur): array
    {
        // Service construit à chaque appel : une instance gardée relirait des réglages périmés.
        $service = app(OpDashboardService::class);
        $peutGerer = $utilisateur->canManageOoredooPrivileges();

        return [
            'utilisateur' => [
                'nom' => self::nomAffiche($utilisateur),
                'profil' => $utilisateur->getUserTypeLabel(),
            ],
            'peut_gerer' => $peutGerer,
            'revenus_masques' => $utilisateur->opRevenusMasques(),
            'lecture_seule' => ! $peutGerer,
            'vue' => self::vueEnregistree($utilisateur, $service->offres()),
        ] + $service->contexte() + [
            'onglet' => self::ONGLET,
            // Heure (Tunis) de l'enregistrement nocturne des chiffres de la veille.
            'heure_calcul' => (string) config('ooredoo_privileges.snapshot.heure', '00:30'),
            'csrf' => csrf_token(),
            'urls' => [
                'page' => self::adressePage(),
                'synthese' => route('op.api.synthese', [], false),
                'semaines' => route('op.api.semaines', [], false),
                'heures' => route('op.api.heures', [], false),
                'conversion' => route('op.api.conversion', [], false),
                'prelevements_matin' => route('op.api.prelevements-matin', [], false),
                'usage' => route('op.api.usage', [], false),
                'migration' => route('op.api.migration', [], false),
                'vue' => route('op.api.vue', [], false),
                // Réglages : renseignés uniquement pour les comptes qui peuvent les modifier.
                'parametres' => $peutGerer ? route('op.api.parametres', [], false) : null,
                'seuils' => $peutGerer ? route('op.api.parametres.seuils', [], false) : null,
                'communications' => $peutGerer ? route('op.api.communications.creer', [], false) : null,
                'utilisateurs' => $peutGerer ? route('op.api.utilisateurs', [], false) : null,
                'dashboard' => route('dashboard', [], false),
                'deconnexion' => route('auth.logout', [], false),
            ],
        ];
    }

    /**
     * Vue enregistrée du compte (ordre et masquage des blocs, période et offre à l'ouverture).
     *
     * @param  list<string>  $offres  Offres acceptées (« Toutes » comprise)
     * @return array{blocs: list<string>, masques: list<string>, raccourci: string, offre: string}|null
     */
    public static function vueEnregistree(User $utilisateur, array $offres): ?array
    {
        $preferences = is_array($utilisateur->preferences) ? $utilisateur->preferences : [];

        return OpVue::relire($preferences['ooredoo_privileges']['vue'] ?? null, $offres);
    }

    /**
     * Nom affiché du compte connecté (son propre nom : ce n'est pas une donnée de client).
     */
    public static function nomAffiche(User $utilisateur): string
    {
        $nom = trim(trim((string) $utilisateur->first_name).' '.trim((string) $utilisateur->last_name));

        return $nom !== '' ? $nom : (string) $utilisateur->name;
    }
}
