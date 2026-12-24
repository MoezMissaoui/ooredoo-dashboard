<?php

namespace App\Console\Commands;

use App\Services\OoredooPrivileges\OpSnapshotService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Dashboard Ooredoo Privilèges : enregistre les chiffres de la veille (cahier des charges §7).
 */
class OpSnapshotCommand extends Command
{
    protected $signature = 'op:snapshot
                            {--date= : Un seul jour à enregistrer (AAAA-MM-JJ)}
                            {--from= : Premier jour d\'une période (AAAA-MM-JJ)}
                            {--to= : Dernier jour d\'une période (AAAA-MM-JJ), par défaut hier}
                            {--historique : Tout l\'historique, du début configuré jusqu\'à hier}
                            {--force : Recalcule les jours déjà enregistrés (les chiffres ne sont plus figés)}';

    protected $description = 'Ooredoo Privilèges : enregistre les chiffres par jour et par offre. Sans option : la veille (heure de Tunis), le rattrapage des jours manquants et la conversion des jours mûrs.';

    public function handle(OpSnapshotService $service): int
    {
        $forcer = (bool) $this->option('force');
        $suivi = function (string $message): void {
            $this->line('  '.$message);
        };

        try {
            [$debut, $fin] = $this->periode($service);

            // Dit toujours quelle base est lue : la copie locale et le réplica ne se valent pas
            // (voir docs/ooredoo-privileges/README.md, partie 6.1).
            $this->line('Source lue : '.$service->descriptionSource().'.');

            if ($debut === null) {
                $this->info("Ooredoo Privilèges : enregistrement quotidien (veille : {$service->hier()}, heure de Tunis).");
                $rapport = $service->quotidien($forcer, $suivi);
            } else {
                $libelle = $debut === $fin ? "du {$debut}" : "du {$debut} au {$fin}";
                $this->info("Ooredoo Privilèges : enregistrement {$libelle}".($forcer ? ' (recalcul forcé).' : '.'));
                $rapport = $service->enregistrer($debut, $fin, $forcer, $suivi);
            }
        } catch (Throwable $e) {
            // Le message ne contient jamais de donnée client : requêtes d'agrégats uniquement.
            $this->error('Échec de l\'enregistrement : '.$e->getMessage());

            return self::FAILURE;
        }

        $this->table(['', 'Chiffres du jour', 'Conversion après essai'], [
            ['Jours enregistrés', count($rapport['jours_enregistres']), count($rapport['conversion_enregistres'])],
            ['Jours déjà figés (inchangés)', count($rapport['jours_figes']), count($rapport['conversion_figes'])],
            ['Jours reportés (source incomplète)', count($rapport['jours_reportes']), count($rapport['conversion_reportes'])],
            ['Jours pas encore mûrs', '-', count($rapport['conversion_immatures'])],
        ]);

        $this->line('Dernière ligne reçue dans la source : '.($rapport['derniere_activite'] ?? 'aucune (table vide)').' (heure de Tunis).');

        $reportes = array_values(array_unique(array_merge($rapport['jours_reportes'], $rapport['conversion_reportes'])));
        if ($reportes !== []) {
            $this->error(sprintf(
                'Jours reportés : %s. Dernière ligne reçue dans la source : %s. Relancer la commande une fois la source à jour.',
                implode(', ', $reportes),
                $rapport['derniere_activite'] ?? 'aucune (table vide)'
            ));

            return self::FAILURE;
        }

        $this->info('Terminé.');

        return self::SUCCESS;
    }

    /**
     * Période demandée par les options ; [null, null] = passage quotidien.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function periode(OpSnapshotService $service): array
    {
        $date = $this->option('date');
        $from = $this->option('from');
        $to = $this->option('to');
        $historique = (bool) $this->option('historique');

        if ($date !== null && ($from !== null || $to !== null || $historique)) {
            throw new \InvalidArgumentException('--date ne se combine pas avec --from, --to ou --historique.');
        }
        if ($historique && $from !== null) {
            throw new \InvalidArgumentException('--historique ne se combine pas avec --from.');
        }

        if ($date !== null) {
            return [(string) $date, (string) $date];
        }
        if ($historique) {
            return [(string) config('ooredoo_privileges.historique_depuis'), (string) ($to ?? $service->hier())];
        }
        if ($from !== null) {
            return [(string) $from, (string) ($to ?? $service->hier())];
        }
        if ($to !== null) {
            throw new \InvalidArgumentException('--to demande --from ou --historique.');
        }

        return [null, null];
    }
}
