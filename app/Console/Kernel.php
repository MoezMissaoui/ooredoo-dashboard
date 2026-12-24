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
        // Dashboard Ooredoo Privilèges - Enregistrement des chiffres de la veille, chaque nuit (heure de Tunis)
        static::planifierOoredooPrivileges($schedule);

        // DÉSACTIVÉ - Système sync:pull désactivé pour éviter les conflits
        // Le système Eklektik gère maintenant toute la synchronisation
        // $schedule->command('sync:pull')->everyThirtyMinutes()->withoutOverlapping();
        // $schedule->command('sync:pull')->dailyAt('02:00')->withoutOverlapping();
        
        // Synchronisation Eklektik - Configuration dynamique via interface
            if (\App\Models\EklektikCronConfig::isCronEnabled()) {
                $cronSchedule = \App\Models\EklektikCronConfig::getConfig('cron_schedule', '0 2 * * *');
                $schedule->command('eklektik:sync-stats --period=1 --force')
                    ->cron($cronSchedule)
                    ->withoutOverlapping()
                    ->runInBackground()
                    ->appendOutputTo(storage_path('logs/eklektik-sync.log'));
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
     * Dashboard Ooredoo Privilèges : fige chaque nuit les chiffres de la veille (op_kpi_jour).
     * L'heure (config ooredoo_privileges.snapshot.heure) est exprimée en heure de Tunis,
     * quel que soit le fuseau de l'application.
     */
    public static function planifierOoredooPrivileges(Schedule $schedule): void
    {
        $schedule->command('op:snapshot')
            ->dailyAt((string) config('ooredoo_privileges.snapshot.heure', '00:30'))
            ->timezone((string) config('ooredoo_privileges.fuseau', 'Africa/Tunis'))
            ->withoutOverlapping(180) // verrou libéré au bout de 3 h : un arrêt brutal ne bloque pas la nuit suivante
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
