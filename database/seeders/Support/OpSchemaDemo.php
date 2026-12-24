<?php

namespace Database\Seeders\Support;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Tables nécessaires au dashboard Ooredoo Privilèges sur une base LOCALE ou de TEST :
 *  - tables source minimales (mêmes noms et types de colonnes que la base clubprivileges) ;
 *  - tables de l'application nécessaires à la connexion (comptes, rôles, opérateurs) ;
 *  - table de l'ancien tableau de bord nécessaire au rendu de la page /dashboard ;
 *  - tables de résultats op_* (migrations 2026_12_24_*).
 *
 * Tout est créé « si absent » : rien n'est jamais supprimé ni modifié ici. Partagé entre le
 * jeu de démonstration (OpDemoSeeder) et les tests d'intégration (Tests\Support\OpSourceSchema),
 * pour que les deux reposent sur les mêmes définitions.
 */
final class OpSchemaDemo
{
    /**
     * Migrations de base nécessaires à la connexion : [fichier, table, colonne témoin (null = la table)].
     * Exécutées une à une, uniquement si la table ou la colonne manque.
     */
    private const MIGRATIONS_APPLICATION = [
        ['2014_10_12_000000_create_users_table.php', 'users', null],
        ['2025_08_19_150544_create_roles_table.php', 'roles', null],
        ['2025_08_19_150556_create_user_operators_table.php', 'user_operators', null],
        ['2025_08_19_150621_add_auth_fields_to_users_table.php', 'users', 'role_id'],
        ['2025_08_20_221446_add_platform_type_to_users_table.php', 'users', 'platform_type'],
    ];

    /** Migrations des tables de résultats : [fichier, table]. */
    private const MIGRATIONS_RESULTATS = [
        ['2026_12_24_000001_create_op_kpi_jour_table.php', 'op_kpi_jour'],
        ['2026_12_24_000002_create_op_nouveaux_heure_table.php', 'op_nouveaux_heure'],
        ['2026_12_24_000003_create_op_conversion_jour_table.php', 'op_conversion_jour'],
        ['2026_12_24_000004_create_op_parametres_table.php', 'op_parametres'],
        ['2026_12_24_000005_create_op_communications_table.php', 'op_communications'],
    ];

    /**
     * Définitions des tables source, dans l'ordre de création.
     *
     * @return array<string, Closure(Blueprint): void>
     */
    public static function definitionsSource(): array
    {
        return [
            'client' => static function (Blueprint $t): void {
                $t->unsignedBigInteger('client_id', true);
                $t->unsignedBigInteger('client_store')->nullable()->index();
                $t->string('client_telephone')->nullable();
            },
            'transactions_history' => static function (Blueprint $t): void {
                $t->unsignedBigInteger('transaction_history_id', true);
                $t->unsignedBigInteger('client_id')->nullable()->index();
                $t->unsignedBigInteger('tarif_id')->nullable()->index();
                $t->string('order_id')->nullable();
                $t->string('reference')->default('');
                $t->string('status');
                $t->longText('result')->nullable();
                $t->timestamp('created_at')->nullable();
                $t->timestamp('updated_at')->nullable();
                $t->string('transaction_id', 64)->nullable();
                $t->index(['status', 'created_at'], 'idx_trans_status_created');
            },
            'client_abonnement' => static function (Blueprint $t): void {
                $t->unsignedBigInteger('client_abonnement_id', true);
                $t->string('status')->nullable();
                $t->unsignedBigInteger('client_id')->nullable()->index();
                $t->unsignedBigInteger('tarif_id')->nullable()->index();
                $t->dateTime('client_abonnement_creation');
                $t->dateTime('client_abonnement_expiration')->nullable();
                $t->dateTime('created_at')->nullable();
                $t->timestamp('updated_at')->nullable();
            },
            'partner_category' => static function (Blueprint $t): void {
                $t->unsignedBigInteger('partner_category_id', true);
                $t->string('partner_category_name');
            },
            'partner' => static function (Blueprint $t): void {
                $t->unsignedBigInteger('partner_id', true);
                $t->string('partner_name');
                $t->unsignedBigInteger('partner_category_id')->nullable()->index();
            },
            'promotion' => static function (Blueprint $t): void {
                $t->unsignedBigInteger('promotion_id', true);
                $t->unsignedBigInteger('partner_id')->nullable()->index();
            },
            'history' => static function (Blueprint $t): void {
                $t->unsignedBigInteger('history_id', true);
                $t->unsignedBigInteger('promotion_id')->nullable()->index();
                $t->dateTime('time');
                $t->integer('client_id')->nullable();
                $t->string('client_telephone')->nullable();
                $t->index(['client_id', 'promotion_id', 'time'], 'idx_hist_client_promo_time');
            },
        ];
    }

    /**
     * Tables de l'ancien tableau de bord dont le RENDU de la page /dashboard a besoin, en plus
     * des comptes : la liste des opérateurs proposée au super admin. Définition minimale, pour
     * une base locale ou de test uniquement — en production la table existe déjà.
     *
     * @return array<string, Closure(Blueprint): void>
     */
    public static function definitionsPage(): array
    {
        return [
            'country_payments_methods' => static function (Blueprint $t): void {
                $t->unsignedBigInteger('country_payments_methods_id', true);
                $t->unsignedBigInteger('country_id')->nullable();
                $t->string('country_payments_methods_name');
            },
        ];
    }

    /**
     * Crée, si elles manquent, les tables nécessaires au rendu de la page /dashboard (onglet
     * Ooredoo Privilèges compris). Refusé hors des environnements « local » et « testing ».
     *
     * @return list<string> tables créées
     */
    public static function creerTablesPage(): array
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException(
                'OpSchemaDemo::creerTablesPage() est réservé aux environnements « local » et « testing ».'
            );
        }

        $creees = [];
        foreach (self::definitionsPage() as $table => $definition) {
            if (! Schema::hasTable($table)) {
                Schema::create($table, $definition);
                $creees[] = $table;
            }
        }

        return $creees;
    }

    /**
     * Crée les tables source absentes. Une table déjà présente n'est pas touchée.
     *
     * @return list<string> tables créées
     */
    public static function creerTablesSource(): array
    {
        $creees = [];
        foreach (self::definitionsSource() as $table => $definition) {
            if (! Schema::hasTable($table)) {
                Schema::create($table, $definition);
                $creees[] = $table;
            }
        }

        return $creees;
    }

    /**
     * Crée, si elles manquent, les tables de l'application nécessaires à la connexion
     * (users, roles, user_operators et colonnes d'authentification).
     *
     * @param  bool  $enregistrer  true : passe par « artisan migrate --path » (la migration est notée
     *                             dans la table migrations) ; false : exécute up() directement (tests)
     * @return list<string> migrations exécutées
     */
    public static function creerTablesApplication(bool $enregistrer = false): array
    {
        $executees = [];
        foreach (self::MIGRATIONS_APPLICATION as [$fichier, $table, $colonne]) {
            $present = static fn (): bool => $colonne === null
                ? Schema::hasTable($table)
                : Schema::hasColumn($table, $colonne);

            if (self::migrer($fichier, $present, $enregistrer)) {
                $executees[] = $fichier;
            }
        }

        return $executees;
    }

    /**
     * Crée, si elles manquent, les tables de résultats op_* (et la vue op_evenements si possible).
     *
     * @param  bool  $enregistrer  voir creerTablesApplication()
     * @return list<string> migrations exécutées
     */
    public static function creerTablesResultats(bool $enregistrer = false): array
    {
        $executees = [];
        foreach (self::MIGRATIONS_RESULTATS as [$fichier, $table]) {
            if (self::migrer($fichier, static fn (): bool => Schema::hasTable($table), $enregistrer)) {
                $executees[] = $fichier;
            }
        }

        // Vue de confort (sans effet si la source ou le droit manque). Créée seulement si elle
        // manque : un CREATE VIEW validerait implicitement la transaction en cours.
        if (! Schema::hasView('op_evenements')) {
            (require database_path('migrations/2026_12_24_000006_create_op_evenements_view.php'))->up();
        }

        return $executees;
    }

    /**
     * Exécute une migration si son résultat est absent.
     *
     * @param  callable(): bool  $present
     * @return bool true si la migration a été exécutée
     */
    private static function migrer(string $fichier, callable $present, bool $enregistrer): bool
    {
        if ($present()) {
            return false;
        }

        if ($enregistrer) {
            Artisan::call('migrate', ['--path' => 'database/migrations/'.$fichier, '--force' => true]);
        }

        // Migration déjà notée mais table absente, ou exécution directe demandée.
        if (! $present()) {
            (require database_path('migrations/'.$fichier))->up();
        }

        return true;
    }
}
