# Rubrique « Ooredoo Privilèges » : mode d'emploi, déploiement et exploitation

Ce document s'adresse aux responsables produit Club Privilèges et à la personne qui déploie.
Le besoin d'origine est décrit dans [cahier-des-charges.md](cahier-des-charges.md) ; les « § » cités plus bas renvoient à ce document.

## 1. En bref

La rubrique « Ooredoo Privilèges » est un tableau de bord **en lecture seule** sur la boutique Ooredoo Privilèges (boutique 16). Elle répond chaque matin à trois questions :

1. Les facturations, le taux de facturation et les abonnés actifs baissent-ils ?
2. La communication fait-elle venir de nouveaux abonnés ?
3. La migration de la facturation de TIMWE vers Playholding se passe-t-elle bien ?

Elle n'affiche que des chiffres agrégés : aucun numéro de téléphone, aucun nom, aucun identifiant de client.

## 2. Où la trouver, qui la voit

La rubrique est un **onglet du tableau de bord existant** (`/dashboard`), nommé « Ooredoo Privilèges ». Ce n'est pas une page à part.

- Lien direct : `/dashboard?tab=ooredoo-privileges`.
- L'ancienne adresse `/ooredoo-privileges` renvoie vers ce lien.
- Les chiffres ne sont chargés qu'à l'ouverture de l'onglet.

| Compte | Voit l'onglet | Peut modifier les réglages |
|---|---|---|
| Super admin | Oui | Oui |
| Admin Club Privilèges (équipe interne, non rattaché à un opérateur ni à un sub-store) | Oui | Oui |
| Compte Ooredoo (plateforme `timwe_ooredoo`, ou opérateur actif dont le nom contient Timwe, Ooredoo ou Playholding) | Oui | Non, lecture seule |
| Autre opérateur, sub-store, compte désactivé | Non | Non |

Un compte non autorisé ne reçoit ni l'onglet, ni le contenu de la rubrique, ni aucune donnée : l'adresse `/ooredoo-privileges` et l'API lui répondent « accès refusé » (403).
Les règles sont dans `app/Models/User.php` (`canAccessOoredooPrivileges()`, `canManageOoredooPrivileges()`).

### Ce que l'utilisateur peut faire

- **Période** : raccourcis Hier, 7 jours, 30 jours, Mois en cours, Depuis le 1er octobre, ou deux dates libres. Par défaut : les 7 derniers jours complets. Le dernier jour proposé est hier ; le premier est le 1er janvier 2026.
- **Offre** : Toutes, Daily, Weekly, Monthly. Le choix ne s'applique pas aux blocs 13, 14 et 15.
- **Personnaliser** : afficher, masquer, déplacer les blocs, choisir la période et l'offre à l'ouverture, puis « Enregistrer ma vue ». La vue est enregistrée sur le compte ; « Réinitialiser » revient à la vue par défaut.
- **Exporter** : bouton « CSV » sur chaque tableau, et menu « Exporter » pour la page entière en PDF (impression du navigateur) ou en image PNG.
- **Réglages** (super admin et admin Club Privilèges seulement) : seuils d'alerte, dates de communication, masquage des revenus par compte.

## 3. Les 15 blocs

« Table de la nuit » : chiffres enregistrés chaque nuit et figés. « En direct » : calculé à l'ouverture sur la base source, puis gardé quelques minutes en mémoire.

| N° | Bloc | Ce qu'il montre | Source |
|---|---|---|---|
| 1 | Alertes | Une ligne par indicateur en alerte ou à surveiller : valeur, période précédente, variation. Bandeau vert « Aucune alerte sur la période » sinon | Table de la nuit |
| 2 | Les 5 indicateurs prioritaires | Facturations réussies, taux de facturation, abonnés actifs, nouveaux abonnés, désabonnés, avec variation et statut | Table de la nuit |
| 3 | Autres chiffres | Taux hors essais, abonnés hors essai, revenu, remises utilisées | Table de la nuit, sauf « Remises utilisées » en direct |
| 4 | Semaine en cours et semaine précédente | Nouveaux abonnés du lundi au dimanche, variation en % sur chaque point | Table de la nuit |
| 5 | Détail jour par jour | Nouveaux, désabonnés, actifs, facturations, taux, revenu ; total, période précédente et variation en bas | Table de la nuit |
| 6 | Revenus par jour et par offre | Barres empilées Daily, Weekly, Monthly | Table de la nuit |
| 7 | Abonnés actifs par jour et par offre | Une courbe par offre | Table de la nuit |
| 8 | Taux de facturation par jour | Taux, et taux hors essais | Table de la nuit |
| 9 | Nouveaux et désabonnés par jour | Deux séries de barres côte à côte | Table de la nuit |
| 10 | Nouveaux abonnés par heure | Période choisie et période précédente, avec les dates de communication | Table de la nuit |
| 11 | Conversion après essai gratuit | Par jour d'inscription : inscrits, facturés en 7 jours, taux | Table de la nuit |
| 12 | Prélèvements du matin | Réussis, échoués, montant, taux de réussite, aujourd'hui et hier à la même heure | En direct (2 min) |
| 13 | Top 20 des marchands | Marchand, catégorie, remises, clients | En direct (10 min) |
| 14 | Remises par catégorie | Remises par catégorie, avec la variation | En direct (10 min) |
| 15 | Contrôles de la migration | 6 contrôles, « Conforme » ou « À vérifier » avec le nombre de clients | En direct (5 min) |

Sous les blocs 4 et 10, la phrase suivante est toujours affichée : « Le graphique montre l'évolution des abonnements ; il ne prouve pas à lui seul que la communication en est la cause. »

Le bloc 12 est le seul qui montre la journée en cours. Si un bloc en direct ne répond pas, il affiche « Données momentanément indisponibles » avec un bouton « Réessayer » ; les autres blocs continuent de fonctionner.

## 4. Comment les chiffres sont calculés

### Deux systèmes de facturation lus ensemble

Le **23 décembre 2026 à 16 h (heure de Tunis)**, la facturation est passée de TIMWE à Playholding. Avant cette heure, les événements portent des statuts `TIMWE_*` ; après, des statuts `PLAYHOLDING_*`. Tous les calculs lisent **les deux**. Sans cela, le 23 décembre afficherait 454 nouveaux abonnés au lieu de 2 657.

| Chiffre | Règle |
|---|---|
| Nouveaux abonnés | Clients distincts dont la demande d'abonnement est acceptée dans la journée. Un client qui change d'offre dans la journée compte dans chaque offre, mais une seule fois dans « Toutes » : la somme des trois offres peut donc dépasser un peu le total |
| Désabonnés | Nombre d'arrêts d'abonnement. Les demandes d'arrêt automatiques que l'application envoie à Playholding à chaque nouvel abonnement ne sont pas comptées |
| Facturations réussies | Nombre de prélèvements réussis |
| Prélèvements échoués | Connus seulement depuis le 24 décembre 2026 : TIMWE ne les enregistrait pas. Avant cette date : « non disponible », jamais 0 |
| Revenu | Somme des montants prélevés, en dinars (TND), **TTC, avant partage avec l'opérateur**. TIMWE donne les montants en millimes (divisés par 1 000), Playholding en dinars |
| Abonnés actifs en fin de journée | Clients dont l'accès est en cours à minuit, essais gratuits compris. Les arrêts sont lus dans l'historique des transactions, car la date de fin d'abonnement n'est pas toujours mise à jour depuis la migration |
| Essai gratuit | Un accès d'environ 72 heures (entre 71 et 73) est un essai gratuit |
| Remise utilisée | Un client, une offre de remise, un jour. Plusieurs scans de la même offre le même jour comptent une fois |

Pour les notifications TIMWE, l'offre est lue dans le `productId` (et non dans `tarif_id`, souvent faux). Les offres Daily et Weekly n'existent que depuis le 30 juillet 2026 : avant, elles sont « non disponibles ».

### Taux

```
Taux de facturation (un jour)     = facturations réussies ÷ abonnés actifs en fin de journée × 100
Taux de facturation (une période) = somme des facturations ÷ somme des abonnés actifs de chaque jour × 100
Taux hors essais gratuits         = facturations réussies ÷ abonnés actifs hors essai × 100
Taux de réussite des prélèvements = réussis ÷ (réussis + échoués) × 100
Conversion après essai            = inscrits du jour facturés au moins une fois dans les 7 jours ÷ inscrits du jour × 100
```

**Pourquoi deux taux.** Un nouvel abonné a 3 jours d'essai gratuit : il compte dans les actifs mais ne peut pas être facturé. Une campagne réussie fait donc baisser le taux de facturation. Exemple : 29,2 % le 22 décembre, 16,6 % le 23, alors que le taux hors essais ne passe que de 61,5 % à 58,0 %. Quand le taux de facturation est en alerte, le taux hors essais est affiché juste à côté.

Sur une période, les facturations, les nouveaux, les désabonnés et le revenu sont des **sommes** ; les abonnés actifs sont ceux du **dernier jour**.

**Conversion (bloc 11).** Un jour d'inscription n'est affiché que s'il a au moins 8 jours : avant, sa période d'observation n'est pas terminée. Le bloc indique combien de jours sont encore en observation.

### Période précédente et variations

La période choisie est comparée à la période de même durée qui la précède : du 16 au 22 décembre se compare au 9 au 15 décembre.

```
Variation d'un nombre (%)    = (période choisie − période précédente) ÷ période précédente × 100
Variation d'un taux (points) = taux de la période choisie − taux de la période précédente
```

Si un seul jour manque dans la période précédente (ou si elle commence avant le 1er janvier 2026), la rubrique écrit « Pas de période précédente comparable », affiche quand même les chiffres de la période choisie, et ne donne ni variation ni alerte. Il en va de même si des jours manquent dans la période choisie : comparer une somme partielle à une période entière fausserait le résultat.

### Alertes et seuils

| Indicateur | Règle par défaut | Statut |
|---|---|---|
| Facturations réussies | Toute baisse | Alerte (rouge) |
| Taux de facturation | Toute baisse (en points) | Alerte (rouge) |
| Abonnés actifs en fin de journée | Toute baisse | Alerte (rouge) |
| Nouveaux abonnés | Baisse de plus de 20 % | À surveiller (orange) |
| Désabonnés | Hausse de plus de 30 % | À surveiller (orange) |

Dans les autres cas : « Normal » (vert). Sans période précédente comparable : « Non disponible », jamais une alerte. Le seuil lui-même ne déclenche rien : une baisse de 20 % exactement des nouveaux abonnés reste « Normal ».

**Changer un seuil, sans toucher au code :** onglet Ooredoo Privilèges, bouton « Réglages », carte « Seuils d'alerte », puis « Enregistrer les seuils ». On peut changer le sens (baisse ou hausse), la valeur et le statut affiché. « Rétablir les valeurs par défaut » revient au tableau ci-dessus. Les seuils modifiés sont rangés dans la table `op_parametres` ; les valeurs par défaut sont dans `config/ooredoo_privileges.php` (clé `seuils`).

## 5. Confidentialité (§9)

- **Chiffres agrégés uniquement.** Aucun numéro de téléphone, nom ou `client_id` n'est affiché, exporté ou envoyé au navigateur. Les contrôles de la migration donnent un nombre de clients, jamais la liste.
- **Boutique 16 uniquement.** Aucun chiffre d'un autre opérateur ou d'un autre programme.
- **Accès par compte personnel**, jamais par lien public. Les comptes Ooredoo sont en lecture seule.
- **Revenus** : toujours accompagnés de la mention « TTC, avant partage avec l'opérateur ». Ils peuvent être masqués compte par compte (voir la partie 7, « Exploitation »). Le masquage est fait par le serveur : les montants ne quittent pas le serveur, ni à l'écran ni dans les exports.
- Dans les journaux, les messages d'erreur de la rubrique sont raccourcis et les longues suites de chiffres y sont masquées.

## 6. Déploiement, pas à pas

Prérequis : MariaDB (le réplica est en 10.5), le code de la branche déployé, y compris les fichiers publics `public/css/ooredoo-privileges.css`, `public/js/ooredoo-privileges.js` et `public/vendor/html2canvas/`.

### 6.1 Variables d'environnement (`.env`)

| Variable | Rôle | Valeur par défaut |
|---|---|---|
| `OP_SOURCE_DB_CONNECTION` | Connexion qui porte les tables source. Vide = connexion par défaut de l'application | vide |
| `OP_SOURCE_DB_HOST`, `OP_SOURCE_DB_PORT` | Serveur du réplica | ceux de `DB_HOST`, `DB_PORT` |
| `OP_SOURCE_DB_DATABASE` | Base du réplica | `clubprivileges` |
| `OP_SOURCE_DB_USERNAME`, `OP_SOURCE_DB_PASSWORD` | Compte en lecture seule | ceux de `DB_USERNAME`, `DB_PASSWORD` |
| `OP_SNAPSHOT_HEURE` | Heure (Tunis) de l'enregistrement nocturne | `00:30` |

Facultatives, lues dans `config/database.php` mais absentes de `.env.example` : `OP_SOURCE_DB_SOCKET`, `OP_SOURCE_MYSQL_ATTR_SSL_CA`.

**Quelle base est lue par défaut ?** Si `OP_SOURCE_DB_CONNECTION` est vide, les tables source (`transactions_history`, `client_abonnement`, `history`, `client`, `promotion`, `partner`, `partner_category`) sont lues sur la **connexion par défaut** de l'application (`DB_*`).

**Pour lire le réplica en lecture seule :**

```
OP_SOURCE_DB_CONNECTION=clubprivileges_source
OP_SOURCE_DB_HOST=<serveur du réplica>
OP_SOURCE_DB_PORT=3306
OP_SOURCE_DB_DATABASE=clubprivileges
OP_SOURCE_DB_USERNAME=<compte en lecture seule>
OP_SOURCE_DB_PASSWORD=<mot de passe>
```

Seules les lectures partent vers le réplica. Les tables de résultats `op_*` restent dans la base de l'application, où elles sont écrites. Après toute modification du `.env` : `php artisan config:clear` (ou `php artisan config:cache` si la configuration est mise en cache).

### 6.2 Créer les tables

```
php artisan migrate
```

Cela crée `op_kpi_jour`, `op_nouveaux_heure`, `op_conversion_jour` (chiffres de la nuit), `op_parametres` (seuils) et `op_communications` (dates de communication, avec les deux repères déjà connus : vidéo 1 le 18/12/2026 à 15 h, vidéo 2 le 21/12/2026 à 18 h). La vue `op_evenements` (§6.1) est créée seulement si `transactions_history` existe sur la connexion par défaut ; elle ne sert qu'aux vérifications en console SQL, et son absence ne bloque rien.

### 6.3 Vérifier l'heure de la base source

Toutes les dates sont en heure de Tunis. La colonne `created_at` de `transactions_history` est de type `TIMESTAMP` : sa lecture dépend du fuseau de la session. Le code ne force pas ce fuseau. Vérifier que la connexion lue rend bien l'heure de Tunis :

```
php artisan tinker --execute="dump(DB::connection(config('ooredoo_privileges.connexion_source'))->select('select @@session.time_zone as fuseau, now() as maintenant'));"
```

`maintenant` doit être l'heure de Tunis (c'était le cas sur le réplica le 24 décembre 2026). Sinon, les journées seraient coupées à la mauvaise heure : corriger le fuseau du serveur ou de la connexion avant de charger l'historique.

### 6.4 Charger l'historique (une seule fois)

```
php artisan op:snapshot --historique
```

Charge tous les jours du 1er janvier 2026 jusqu'à hier, par lots de 7 jours. La commande peut être relancée sans risque : les jours déjà enregistrés sont laissés tels quels. Si elle s'arrête en route, la relancer reprend là où elle s'est arrêtée.

### 6.5 Vérifier les chiffres

```
php artisan op:recette            # compare op_kpi_jour aux valeurs de contrôle du §8
php artisan op:recette --source   # vérifie aussi les blocs calculés en direct sur la source
```

Le résultat attendu est « Recette conforme ». Les tolérances sont de ±2 sur les nombres, ±0,5 TND sur les revenus et ±0,1 point sur les taux.

### 6.6 Planificateur

L'enregistrement nocturne est déjà inscrit dans `app/Console/Kernel.php` : `op:snapshot` chaque jour à `OP_SNAPSHOT_HEURE` (00 h 30 par défaut), **heure de Tunis** quel que soit le fuseau du serveur. Il ne se lance pas deux fois en même temps.

- Il faut que le planificateur Laravel tourne sur le serveur (tâche cron habituelle, une fois par minute) :
  `* * * * * cd /chemin/du/projet && php artisan schedule:run >> /dev/null 2>&1`
  Si les autres tâches planifiées du tableau de bord tournent déjà, il n'y a rien à ajouter.
- Journal : `storage/logs/op-snapshot.log`.
- Vérification : `php artisan schedule:list` doit montrer la ligne `op:snapshot`.

### 6.7 Dernier contrôle

Se connecter avec un compte autorisé et ouvrir `/dashboard?tab=ooredoo-privileges`. L'en-tête de la rubrique indique « Données arrêtées au … » : ce doit être hier. Se connecter ensuite avec un compte d'un autre opérateur : l'onglet ne doit pas apparaître.

## 7. Exploitation

**Recalculer un jour.** Les chiffres enregistrés sont figés : un compte client supprimé plus tard ne change plus les totaux passés. Pour recalculer volontairement un jour :

```
php artisan op:snapshot --date=2026-12-23 --force
```

Sans `--force`, un jour déjà enregistré n'est pas touché. Après un recalcul, les totaux peuvent bouger d'une ou deux unités (comptes supprimés depuis).

**Un jour a été « reporté ».** Avant de figer un jour, la commande vérifie que la base source a déjà reçu des lignes du lendemain. Si la copie est en retard, le jour est reporté plutôt qu'enregistré incomplet ; la commande se termine en erreur avec le message « Jours reportés : … Dernière ligne reçue dans la source : … ». Rien à corriger à la main : le passage de la nuit suivante rattrape seul les jours manquants des 10 derniers jours. Pour ne pas attendre, relancer `php artisan op:snapshot` une fois la source à jour. Au-delà de 10 jours, utiliser `--from` et `--to`. La conversion suit la même règle, avec 8 jours de recul.

**« non disponible » : ce que cela veut dire.**

| Cas | Normal ? | Que faire |
|---|---|---|
| Bandeau « … jour(s) de la période sans chiffres enregistrés » | Non | Lire `storage/logs/op-snapshot.log`, puis lancer `php artisan op:snapshot` (ou `--date=…`) |
| Offre Daily ou Weekly avant le 30 juillet 2026 | Oui | Rien : l'offre n'existait pas |
| Prélèvements échoués et taux de réussite avant le 24 décembre 2026 | Oui | Rien : TIMWE n'enregistrait pas les échecs |
| « Pas de période précédente comparable » | Oui si la période précédente commence avant le 1er janvier 2026 | Sinon, enregistrer les jours manquants de la période précédente |
| Conversion : jours encore en période d'observation | Oui | Attendre que le jour ait 8 jours |
| Contrôles de la migration « Non disponible » | Oui si la période se termine avant la migration (contrôle F : avant le 24 décembre) | Rien |
| « Données momentanément indisponibles » sur un bloc en direct | Non | Cliquer « Réessayer ». Si cela dure, chercher « Ooredoo Privilèges : bloc » dans `storage/logs/laravel.log` et vérifier l'accès à la base source |

Une donnée absente n'est jamais affichée 0.

**Ajouter une date de communication.** Réglages, carte « Dates de communication », « Ajouter une date » : date, heure, libellé, puis « Enregistrer ». Le repère apparaît sur le bloc 10 quand la date tombe dans la période affichée ou dans la période précédente. Les dates se modifient et se suppriment au même endroit.

**Masquer les revenus pour un compte.** Réglages, carte « Comptes et profils », colonne « Masquer les revenus » : cocher la case du compte. À son prochain chargement, la carte Revenu, la colonne Revenu, le bloc 6 et les montants des prélèvements disparaissent de l'écran et des exports.

**Donner l'accès à un compte.** Il n'y a pas de droit à cocher : l'accès découle du profil du compte (tableau de la partie 2). Créer ou modifier le compte dans la gestion des utilisateurs existante (`/admin/users`) et lui donner un opérateur Ooredoo, par exemple « S'abonner via Timwe ». Le compte doit être actif. Il apparaît alors dans Réglages, carte « Comptes et profils », qui liste tous les comptes ayant accès : c'est le moyen de vérifier. Pour retirer l'accès : désactiver le compte.

## 8. Les commandes

### `op:snapshot` : enregistrer les chiffres

| Option | Effet |
|---|---|
| (aucune) | Passage quotidien : la veille, le rattrapage des jours manquants des 10 derniers jours, et la conversion des jours devenus mûrs |
| `--date=AAAA-MM-JJ` | Un seul jour |
| `--from=AAAA-MM-JJ` | Premier jour d'une période |
| `--to=AAAA-MM-JJ` | Dernier jour (par défaut hier) ; demande `--from` ou `--historique` |
| `--historique` | Tout l'historique depuis le 1er janvier 2026 |
| `--force` | Recalcule les jours déjà enregistrés |

`--date` ne se combine pas avec `--from`, `--to` ou `--historique` ; `--historique` ne se combine pas avec `--from`. La journée en cours et les jours à venir sont refusés.

```
php artisan op:snapshot --date=2026-12-23
php artisan op:snapshot --from=2026-12-01 --to=2026-12-23
php artisan op:snapshot --historique --to=2026-06-30
```

### `op:sql` : obtenir la requête SQL d'un chiffre

Affiche la requête exacte du tableau de bord, prête à coller dans une console SQL du réplica, pour vérifier un chiffre à la main. Elle n'exécute rien.

- Sans argument : liste des requêtes disponibles (`jour`, `jour-offre`, `heure`, `heure-offre`, `actifs`, `conversion`, `conversion-offre`, `matin`, `marchands`, `categories`, `remises`, `controles`, `vue`).
- `--debut`, `--fin` : la période (par défaut hier ; `--fin` vaut `--debut` s'il est absent).
- `--heure` (défaut `10:30`) et `--offre` : pour la requête `matin` seulement.

```
php artisan op:sql jour --debut=2026-12-14 --fin=2026-12-23
php artisan op:sql actifs --debut=2026-12-23
php artisan op:sql matin --fin=2026-12-24 --heure=10:30 --offre=Daily
php artisan op:sql controles --debut=2026-12-23
```

### `op:recette` : comparer aux valeurs de contrôle

| Option | Effet |
|---|---|
| (aucune) | Compare `op_kpi_jour` aux valeurs du §8 : 14 au 23 décembre toutes offres, et détail par offre du 23 |
| `--source` | Ajoute les contrôles calculés en direct : prélèvements avant 10 h 30, conversion du 7 au 15 décembre, top 3 des marchands, contrôles de la migration |
| `--ecarts` | N'affiche que les lignes en écart |

La commande se termine en erreur s'il reste un écart. Les valeurs du §8 ont été relevées le 24 décembre 2026 : avec le temps, des comptes supprimés peuvent créer de petits écarts qui ne sont pas des anomalies.

## 9. Démonstration en local

Réservé à un poste de développement : le jeu de démonstration refuse de s'exécuter hors des environnements `local` et `testing`, si `OP_SOURCE_DB_CONNECTION` est renseigné, ou si la base contient déjà des données qui ne viennent pas de lui. Toutes ses données sont fictives.

```
php artisan db:seed --class=OpDemoSeeder
php artisan serve
```

Puis ouvrir `/login`, et après connexion `/dashboard?tab=ooredoo-privileges`. Mot de passe de tous les comptes : `password`.

| Compte | Profil |
|---|---|
| `admin@demo.test` | Super admin : tout voir, modifier les réglages |
| `admin-cp@demo.test` | Admin Club Privilèges : tout voir, modifier les réglages |
| `ooredoo@demo.test` | Équipe Ooredoo : lecture seule |
| `ooredoo-sans-revenus@demo.test` | Équipe Ooredoo : lecture seule, revenus masqués |
| `autre@demo.test` | Autre opérateur : accès refusé |

Ces comptes n'existent que dans la base locale ; ils ne doivent jamais être créés en production.

L'historique de démonstration va du 1er janvier 2026 à hier ; du 14 au 23 décembre 2026, ce sont exactement les valeurs de contrôle du §8. Avec ces données, la vue par défaut (17 au 23 décembre) affiche une alerte sur le taux de facturation, et « Hier » (23 décembre) en affiche deux : facturations et taux.

En local, les autres onglets du tableau de bord ne fonctionnent pas : leurs tables ne font pas partie du jeu de démonstration.

## 10. Tests

```
vendor/bin/phpunit tests/Unit/OoredooPrivileges tests/Feature/OoredooPrivileges
```

303 tests au 24 décembre 2026. Ils couvrent les calculs, les requêtes SQL, l'enregistrement nocturne, l'API, les droits d'accès, le masquage des revenus et l'intégration dans le tableau de bord.
`phpunit.xml` impose la base `ooredoo_dashboard_test`. Les tests d'intégration ne tournent que sur une base dont le nom se termine par `_test` ; sinon ils sont ignorés.

## 11. Limites connues

- **Vérifié sur des données de démonstration.** L'interface a été contrôlée sur le jeu de démonstration. Sur les données réelles, la vérification se fait au déploiement avec `php artisan op:recette --source`.
- **Durée du chargement de l'historique** sur le réplica : non mesurée. **Fuseau horaire** : le code suppose que la base source rend les dates en heure de Tunis et ne le force pas (voir l'étape 6.3).
- **Désabonnés d'août à octobre 2026** : un peu plus élevés que dans le premier tableau de bord (écart connu, §8). La définition du cahier des charges est appliquée partout.
- **Bloc 12** : les valeurs de contrôle de 10 h 30 du §8 n'ont pas été vérifiées à l'écran ; `op:recette --source` les vérifie.
- **Blocs 6 et 9** : au-delà de 120 jours, une barre par semaine au lieu d'une par jour. Le détail par jour reste dans « Voir les données du graphique » et dans le CSV.
- **Bloc 10 sur une très longue période** : la courbe devient dense et ne se lit plus que comme une tendance. **Bloc 11** : la ligne « Variation » ne donne que l'écart de taux en points.
- **PDF et image** : le PDF passe par l'impression du navigateur ; un bloc n'est pas coupé entre deux pages (sauf les longs tableaux), ce qui laisse du blanc en bas de certaines pages. L'image est un seul fichier PNG, très haut quand tous les blocs sont affichés.
- **Navigateurs** : contrôlé dans Chromium, en taille ordinateur et téléphone. Firefox, Safari, un vrai téléphone et un lecteur d'écran n'ont pas été testés. Le format des champs de date et d'heure suit la langue du navigateur.
- **Police des titres** : Space Grotesk est demandée à Google Fonts à l'ouverture de l'onglet ; si le réseau la bloque, la police de remplacement est utilisée.
- **Sur téléphone**, la rubrique commence sous l'en-tête et la barre d'onglets du tableau de bord : il faut faire défiler un peu.
- **Tant que l'onglet est ouvert**, la barre de filtres du tableau de bord général est masquée (la rubrique a ses propres filtres) et les raccourcis clavier D et E de la page sont désactivés.
- **Listes de clients des contrôles de la migration** : elles ne sont pas dans la rubrique. L'équipe interne part de `php artisan op:sql controles` pour les établir.

## 12. Où est le code

| Sujet | Fichiers |
|---|---|
| Paramètres | `config/ooredoo_privileges.php`, `.env.example` |
| Calculs et requêtes | `app/Services/OoredooPrivileges/` |
| Tables de résultats | `app/Models/Op*.php`, `database/migrations/2026_12_24_*` |
| API (`/ooredoo-privileges/api/*`) | `app/Http/Controllers/OoredooPrivilegesController.php`, `app/Http/Controllers/Admin/OoredooPrivilegesAdminController.php`, `routes/web.php` |
| Droits d'accès | `app/Models/User.php`, `app/Http/Middleware/CheckOoredooPrivilegesAccess.php` |
| Onglet et écran | `resources/views/dashboard.blade.php`, `resources/views/ooredoo-privileges/`, `public/js/ooredoo-privileges.js`, `public/css/ooredoo-privileges.css` |
| Commandes | `app/Console/Commands/Op*Command.php`, `app/Console/Kernel.php` |
| Démonstration et tests | `database/seeders/OpDemoSeeder.php`, `tests/Unit/OoredooPrivileges/`, `tests/Feature/OoredooPrivileges/` |
