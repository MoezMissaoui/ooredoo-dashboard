<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Dashboard Ooredoo Privilèges - Enregistrement des chiffres de la veille (heure de Tunis),
        // toutes les heures à partir de 00 h 30 : un passage sans rien à faire ne coûte presque rien.
        static::planifierOoredooPrivileges($schedule);

        // DÉSACTIVÉ - Système sync:pull désactivé pour éviter les conflits
        // Le système Eklektik gère maintenant toute la synchronisation
        // $schedule->command('sync:pull')->everyThirtyMinutes()->withoutOverlapping();
        // $schedule->command('sync:pull')->dailyAt('02:00')->withoutOverlapping();
        
        // Synchronisation Eklektik - Configuration dynamique via interface
        // La configuration est lue en base pendant la construction du planning : si cette lecture
        // échoue (table absente, base momentanément injoignable), seule la tâche Eklektik est
        // ignorée pour ce passage. Sans cette garde, l'exception annulait TOUT le planning
        // (schedule:run et schedule:list), donc aussi les tâches fixes ci-dessous et op:snapshot.
            try {
                if (\App\Models\EklektikCronConfig::isCronEnabled()) {
                    $cronSchedule = \App\Models\EklektikCronConfig::getConfig('cron_schedule', '0 2 * * *');
                    $schedule->command('eklektik:sync-stats --period=1 --force')
                        ->cron($cronSchedule)
                        ->withoutOverlapping()
                        ->runInBackground()
                        ->appendOutputTo(storage_path('logs/eklektik-sync.log'));
                }
            } catch (\Throwable $e) {
                report($e);
            }

            // Visite du lien de synchronisation Club Privilèges - Toutes les heures
            $schedule->command('cp:visit-sync')
                ->hourly()
                ->withoutOverlapping()
                ->runInBackground()
                ->appendOutputTo(storage_path('logs/cp-sync.log'));

            // Calcul des statistiques Timwe quotidiennes - Chaque jour à 2h30 du matin
            $schedule->command('timwe:calculate-daily')
                ->dailyAt('02:30')
                ->withoutOverlapping()
                ->runInBackground()
                ->appendOutputTo(storage_path('logs/timwe-stats.log'));
            
            // Calcul des statistiques Ooredoo/DGV quotidiennes - Chaque jour à 2h45 du matin
            $schedule->command('ooredoo:update-daily-stats')
                ->dailyAt('02:45')
                ->withoutOverlapping()
                ->runInBackground()
                ->appendOutputTo(storage_path('logs/ooredoo-stats.log'));
    }

    /**
     * Dashboard Ooredoo Privilèges : fige les chiffres de la veille (op_kpi_jour).
     *
     * Premier passage à l'heure configurée (ooredoo_privileges.snapshot.heure, 00 h 30 par défaut),
     * puis un passage par heure à la même minute jusqu'à minuit. La commande ne refait jamais un
     * jour déjà enregistré : les passages suivants ne servent qu'à rattraper une journée reportée
     * (source pas encore à jour à 00 h 30) ou un passage en échec, au lieu d'attendre la nuit suivante.
     * L'heure est exprimée en heure de Tunis, quel que soit le fuseau de l'application.
     */
    public static function planifierOoredooPrivileges(Schedule $schedule): void
    {
        // Heure « HH:MM » ; une valeur illisible retombe sur 00 h 30 plutôt que de casser le planning.
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', (string) config('ooredoo_privileges.snapshot.heure', '00:30'), $m) !== 1) {
            $m = ['00:30', '00', '30'];
        }
        $heure = sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);

        $schedule->command('op:snapshot')
            ->cron(((int) $m[2]).' * * * *')
            ->timezone((string) config('ooredoo_privileges.fuseau', 'Africa/Tunis'))
            ->between($heure, '23:59') // jamais avant l'heure configurée
            ->withoutOverlapping(180) // verrou libéré au bout de 3 h : un arrêt brutal ne bloque pas les passages suivants
            ->runInBackground()
            ->appendOutputTo(storage_path('logs/op-snapshot.log'));
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
