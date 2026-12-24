<?php

namespace App\Providers;

use App\View\Composers\OpSectionComposer;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Onglet « Ooredoo Privilèges » du tableau de bord : objet de départ de la rubrique.
        View::composer('ooredoo-privileges.section', OpSectionComposer::class);
    }
}
