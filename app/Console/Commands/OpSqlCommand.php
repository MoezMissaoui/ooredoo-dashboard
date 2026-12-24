<?php

namespace App\Console\Commands;

use App\Services\OoredooPrivileges\OpSql;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Dashboard Ooredoo Privilèges : affiche le SQL final d'une requête, valeurs en littéraux,
 * pour le coller dans une console SQL du réplica et vérifier un chiffre.
 */
class OpSqlCommand extends Command
{
    /** Requêtes proposées : code => description. */
    private const REQUETES = [
        'jour' => 'Nouveaux, désabonnés, facturations, revenu par jour, toutes offres (§6.2)',
        'jour-offre' => 'Idem, par jour et par offre (§6.2)',
        'heure' => 'Nouveaux abonnés par jour et par heure (§6.2)',
        'heure-offre' => 'Idem, par offre',
        'actifs' => 'Abonnés actifs en fin de journée (§6.3)',
        'conversion' => 'Conversion après essai par jour d\'inscription (§6.5)',
        'conversion-offre' => 'Idem, par offre',
        'matin' => 'Prélèvements du matin, --fin et sa veille avant --heure (§6.4)',
        'marchands' => 'Top 20 des marchands (§6.6)',
        'categories' => 'Remises par catégorie (§6.6)',
        'remises' => 'Total des remises utilisées (§6.6)',
        'controles' => 'Les 6 contrôles de la migration (§6.7)',
        'vue' => 'CREATE OR REPLACE VIEW op_evenements (§6.1)',
    ];

    protected $signature = 'op:sql
                            {requete? : jour, jour-offre, heure, heure-offre, actifs, conversion, conversion-offre, matin, marchands, categories, remises, controles, vue}
                            {--debut= : Premier jour (AAAA-MM-JJ), par défaut hier à Tunis}
                            {--fin= : Dernier jour (AAAA-MM-JJ), par défaut --debut}
                            {--heure=10:30 : Heure limite des prélèvements du matin (HH:MM)}
                            {--offre= : Offre des prélèvements du matin (Daily, Weekly, Monthly)}';

    protected $description = 'Ooredoo Privilèges : affiche le SQL d\'une requête du dashboard, prêt à coller dans une console SQL.';

    public function handle(): int
    {
        $requete = $this->argument('requete');

        if ($requete === null || ! isset(self::REQUETES[$requete])) {
            if ($requete !== null) {
                $this->error("Requête inconnue : {$requete}");
            }
            $this->table(['Requête', 'Contenu'], array_map(
                static fn (string $code, string $texte): array => [$code, $texte],
                array_keys(self::REQUETES),
                self::REQUETES
            ));

            return $requete === null ? self::SUCCESS : self::FAILURE;
        }

        try {
            $sql = new OpSql;
            $hier = CarbonImmutable::now((string) config('ooredoo_privileges.fuseau', 'Africa/Tunis'))
                ->subDay()->format('Y-m-d');
            $debut = (string) ($this->option('debut') ?? $this->option('fin') ?? $hier);
            $fin = (string) ($this->option('fin') ?? $debut);

            foreach ($this->requetes($sql, $requete, $debut, $fin) as $titre => $texte) {
                $this->line("-- {$titre}");
                $this->line($texte.';');
                $this->line('');
            }
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, string> titre => SQL final
     */
    private function requetes(OpSql $sql, string $requete, string $debut, string $fin): array
    {
        $periode = "du {$debut} au {$fin}";
        $final = static fn (array $r): string => OpSql::interpoler($r[0], $r[1]);

        switch ($requete) {
            case 'jour':
                return ["Chiffres par jour, toutes offres, {$periode}" => $final($sql->evenementsParJour($debut, $fin))];
            case 'jour-offre':
                return ["Chiffres par jour et par offre, {$periode}" => $final($sql->evenementsParJour($debut, $fin, true))];
            case 'heure':
                return ["Nouveaux abonnés par heure, {$periode}" => $final($sql->nouveauxParHeure($debut, $fin))];
            case 'heure-offre':
                return ["Nouveaux abonnés par heure et par offre, {$periode}" => $final($sql->nouveauxParHeure($debut, $fin, true))];
            case 'actifs':
                return ["Abonnés actifs en fin de journée, {$periode}" => $final($sql->actifsParJour($debut, $fin))];
            case 'conversion':
                return ["Conversion après essai, inscrits {$periode}" => $final($sql->conversion($debut, $fin))];
            case 'conversion-offre':
                return ["Conversion après essai par offre, inscrits {$periode}" => $final($sql->conversion($debut, $fin, true))];
            case 'matin':
                $heure = (string) $this->option('heure');
                $veille = CarbonImmutable::createFromFormat('!Y-m-d', OpSql::jour($fin), 'UTC')->subDay()->format('Y-m-d');

                return ["Prélèvements avant {$heure}, le {$veille} et le {$fin}" => $final(
                    $sql->prelevementsMatin($veille, $fin, $heure, $this->option('offre'))
                )];
            case 'marchands':
                return ["Top 20 des marchands, {$periode}" => $final($sql->marchands($debut, $fin))];
            case 'categories':
                return ["Remises par catégorie, {$periode}" => $final($sql->categories($debut, $fin))];
            case 'remises':
                return ["Total des remises utilisées, {$periode}" => $final($sql->totalRemises($debut, $fin))];
            case 'controles':
                $textes = [];
                foreach ($sql->controlesMigration($debut, $fin) as $code => $r) {
                    $textes["{$code}. ".OpSql::CONTROLES[$code].", {$periode}"] = $final($r);
                }

                return $textes;
            default:
                return ['Vue op_evenements' => $sql->vueEvenements()];
        }
    }
}
