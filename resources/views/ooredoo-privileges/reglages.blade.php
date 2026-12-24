{{--
    Réglages de la rubrique Ooredoo Privilèges — inclus UNIQUEMENT pour les comptes qui peuvent
    les modifier (User::canManageOoredooPrivileges() : super admin et admin Club Privilèges).
    Les comptes en lecture seule ne reçoivent ni ce balisage ni les adresses de l'API des réglages.
    Les lignes des tableaux sont remplies par public/js/ooredoo-privileges.js à l'ouverture.
--}}
<div class="op-vue op-reglages" id="op-reglages" hidden data-html2canvas-ignore="true">
    <div class="op-reglages-tete">
        <button type="button" class="op-btn" id="op-reglages-retour">
            <svg class="op-ico" aria-hidden="true" width="15" height="15" viewBox="0 0 16 16"><path d="M9.5 3.5L5 8l4.5 4.5"/></svg>
            Retour au tableau de bord
        </button>
        <h2 class="op-reglages-titre" id="op-reglages-titre" tabindex="-1">Réglages</h2>
        <span class="op-reglages-aide">Visible uniquement par les responsables produit Club Privilèges. L’équipe Ooredoo ne voit pas cet écran.</span>
    </div>

    <p class="op-reglages-etat" id="op-reglages-etat" role="status" aria-live="polite" hidden></p>

    <section class="op-carte op-reglage" aria-labelledby="op-r-seuils">
        <div class="op-reglage-tete">
            <h3 class="op-bloc-titre" id="op-r-seuils">Seuils d’alerte</h3>
            <span class="op-bloc-sous">Modifiables sans toucher au code</span>
            <span class="op-espace"></span>
            <button type="button" class="op-btn" id="op-seuils-defaut">Rétablir les valeurs par défaut</button>
            <button type="button" class="op-btn op-btn--plein" id="op-seuils-enregistrer">Enregistrer les seuils</button>
        </div>
        <div class="op-table-cadre op-table-cadre--pile">
            <table class="op-table op-table--gauche op-table--pile op-table--seuils">
                <thead><tr>
                    <th scope="col">Indicateur</th><th scope="col">Règle</th><th scope="col">Seuil</th><th scope="col">Statut affiché</th>
                </tr></thead>
                <tbody id="op-seuils-corps"><tr><td colspan="4" class="op-attente">Chargement…</td></tr></tbody>
            </table>
        </div>
        <p class="op-note">Un seuil à 0 signale toute baisse (ou toute hausse). Les variations de taux sont exprimées en points.</p>
    </section>

    <section class="op-carte op-reglage" aria-labelledby="op-r-comms">
        <div class="op-reglage-tete">
            <h3 class="op-bloc-titre" id="op-r-comms">Dates de communication</h3>
            <span class="op-bloc-sous">Repères affichés sur le bloc 10 « Nouveaux abonnés par heure »</span>
            <span class="op-espace"></span>
            <button type="button" class="op-btn op-btn--plein" id="op-comms-ajouter">Ajouter une date</button>
        </div>
        <div class="op-table-cadre op-table-cadre--pile">
            <table class="op-table op-table--gauche op-table--pile op-table--comms">
                <thead><tr>
                    <th scope="col">Date</th><th scope="col">Heure</th><th scope="col">Libellé</th><th scope="col">Actions</th>
                </tr></thead>
                <tbody id="op-comms-corps"><tr><td colspan="4" class="op-attente">Chargement…</td></tr></tbody>
            </table>
        </div>
    </section>

    <section class="op-carte op-reglage" aria-labelledby="op-r-comptes">
        <div class="op-reglage-tete">
            <h3 class="op-bloc-titre" id="op-r-comptes">Comptes et profils</h3>
            <span class="op-bloc-sous">Accès par compte personnel, jamais par lien public</span>
        </div>
        <div class="op-table-cadre op-table-cadre--pile">
            <table class="op-table op-table--gauche op-table--pile op-table--comptes">
                <thead><tr>
                    <th scope="col">Compte</th><th scope="col">Profil</th><th scope="col">Droits</th><th scope="col">Masquer les revenus</th>
                </tr></thead>
                <tbody id="op-comptes-corps"><tr><td colspan="4" class="op-attente">Chargement…</td></tr></tbody>
            </table>
        </div>
        <p class="op-note">Quand les revenus sont masqués pour un compte, la carte Revenu, la colonne Revenu, le bloc 6 et les montants des prélèvements disparaissent de l’écran et des exports.</p>
    </section>
</div>
