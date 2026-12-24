# Dashboard Ooredoo Privilèges : cahier des charges

- **Destinataire :** data analyste Club Privilèges
- **Utilisateurs finaux :** équipe Ooredoo et responsables produit Club Privilèges
- **Date :** 24 décembre 2026
- **Exemple à reproduire :** https://claude.ai/artifact/W8oyqUoSDspXpuSnxpQ2sY

## 1. Ce qu'il faut livrer

Un dashboard en ligne, en lecture seule, que l'équipe Ooredoo pourra personnaliser (dates, offre, blocs affichés). Il doit permettre de répondre chaque matin à trois questions :

1. Les facturations, le taux de facturation et les abonnés actifs baissent-ils ?
2. La communication fait-elle venir de nouveaux abonnés ?
3. La migration de la facturation de TIMWE vers Playholding fonctionne-t-elle bien ?

### À lire avant de commencer

Le **23 décembre 2026 à 16 h (heure de Tunis)**, la facturation est passée de **TIMWE** à **Playholding**. Les statuts de la table `transactions_history` ont changé à ce moment-là : `TIMWE_*` avant, `PLAYHOLDING_*` après.

Un dashboard qui ne lit que les statuts `TIMWE_*` affiche 454 nouveaux abonnés le 23 décembre, au lieu de 2 657, puis zéro les jours suivants. **Toutes les requêtes doivent donc lire les deux systèmes.** Celles de ce document le font.

## 2. Les 5 indicateurs prioritaires

À afficher en haut, en grand, avec la valeur, la variation et le statut.

| Indicateur | Définition | Règle | Statut affiché |
|---|---|---|---|
| Facturations réussies | Nombre de prélèvements réussis | Toute baisse par rapport à la période précédente | Alerte (rouge) |
| Taux de facturation | Facturations réussies ÷ abonnés actifs en fin de journée | Toute baisse | Alerte (rouge) |
| Abonnés actifs en fin de journée | Accès en cours à minuit, essais gratuits compris | Toute baisse | Alerte (rouge) |
| Nouveaux abonnés | Clients distincts dont la demande d'abonnement est acceptée | Baisse de plus de 20 % | À surveiller (orange) |
| Désabonnés | Nombre d'arrêts d'abonnement | Hausse de plus de 30 % | À surveiller (orange) |

Dans tous les autres cas, le statut est « Normal » (vert). Les seuils doivent être modifiables sans toucher au code.

### Formules

```
Taux de facturation (un jour)       = facturations réussies du jour ÷ abonnés actifs en fin de journée × 100
Taux de facturation (une période)   = somme des facturations ÷ somme des abonnés actifs de chaque jour × 100
Taux de facturation hors essais     = facturations réussies ÷ abonnés actifs hors essai gratuit × 100
Taux de réussite des prélèvements   = prélèvements réussis ÷ (réussis + échoués) × 100
Variation d'un nombre (%)           = (période choisie − période précédente) ÷ période précédente × 100
Variation d'un taux (points)        = taux de la période choisie − taux de la période précédente
Conversion après essai              = nouveaux abonnés facturés au moins une fois en 7 jours ÷ nouveaux abonnés × 100
```

### Piège à éviter sur le taux de facturation

Un nouvel abonné a 3 jours d'essai gratuit : il compte dans les abonnés actifs, mais il ne peut pas être facturé. Une campagne réussie fait donc baisser le taux. Exemple :

| | 22 déc. | 23 déc. |
|---|---|---|
| Taux de facturation | 29,2 % | 16,6 % |
| Taux hors essais gratuits | 61,5 % | 58,0 % |
| Abonnés en essai gratuit | 2 546 | 4 620 |

Quand le taux de facturation est en alerte, afficher juste à côté le **taux hors essais gratuits**.

## 3. Filtres et personnalisation

| Élément | Comportement attendu |
|---|---|
| Dates | Date de début et date de fin libres, plus des raccourcis : Hier, 7 jours, 30 jours, Mois en cours, Depuis le 1er octobre |
| Période par défaut | 7 derniers jours complets |
| Dernier jour proposé | Hier. La journée en cours est incomplète : ne l'afficher que dans le bloc « Prélèvements du matin » |
| Offre | Toutes, Daily, Weekly, Monthly. Par défaut : Toutes. Le choix s'applique à tous les blocs, sauf Usage et Contrôles de la migration |
| Comparaison | Automatique avec la période précédente de même durée |
| Blocs | L'utilisateur peut afficher, masquer et déplacer les blocs, puis enregistrer sa vue |
| Export | CSV de chaque tableau, PDF ou image de la page |
| Téléphone | Lisible sans zoomer |

**Période précédente**

```
durée           = date de fin − date de début + 1
début précédent = date de début − durée
fin précédente  = date de début − 1 jour
```

Exemple : du 16 au 22 décembre se compare au 9 au 15 décembre. Si les données manquent pour la période précédente, écrire « Pas de période précédente comparable » et afficher quand même les chiffres de la période choisie.

**Historique :** charger les données depuis le 1er janvier 2026. Les offres Daily et Weekly existent depuis fin juillet 2026 : avant cette date, seule l'offre Monthly a des chiffres.

## 4. Blocs du dashboard

| N° | Bloc | Forme | Contenu |
|---|---|---|---|
| 1 | Alertes | Encadré en haut | Une ligne par alerte : indicateur, valeur, valeur précédente, variation |
| 2 | Les 5 indicateurs prioritaires | Cartes | Valeur, période précédente, variation, statut |
| 3 | Autres chiffres | Cartes | Taux hors essais, abonnés hors essais, revenu, remises utilisées |
| 4 | Semaine en cours et semaine précédente | 2 courbes, du lundi au dimanche | Nouveaux abonnés jour par jour, avec la variation en % sur chaque point |
| 5 | Détail jour par jour | Tableau | Nouveaux, désabonnés, actifs, facturations, taux, revenu ; total, période précédente et variation en bas |
| 6 | Revenus par jour et par offre | Barres empilées | Daily, Weekly, Monthly |
| 7 | Abonnés actifs par jour et par offre | Courbes | Daily, Weekly, Monthly |
| 8 | Taux de facturation par jour | 2 courbes | Taux, et taux hors essais |
| 9 | Nouveaux et désabonnés par jour | Barres | Les deux séries côte à côte |
| 10 | Nouveaux abonnés par heure | Courbe | Période choisie et période précédente, avec les dates de communication |
| 11 | Conversion après essai gratuit | Courbe ou tableau | Par jour d'inscription |
| 12 | Prélèvements du matin | Tableau | Réussis, échoués, montant, taux de réussite, à la même heure que la veille |
| 13 | Top 20 des marchands | Tableau | Marchand, catégorie, remises, clients |
| 14 | Remises par catégorie | Barres | Avec la variation |
| 15 | Contrôles de la migration | Liste | 6 contrôles, « Conforme » ou « À vérifier » |

**Dates de communication (bloc 10) :** prévoir une petite table modifiable (date, heure, libellé). Repères déjà connus : vidéo 1 le 18 décembre 2026 vers 15 h, vidéo 2 le 21 décembre 2026 à 18 h.

**Texte à afficher sous les blocs 4 et 10 :** « Le graphique montre l'évolution des abonnements ; il ne prouve pas à lui seul que la communication en est la cause. »

## 5. Source des données

- Base `clubprivileges`, MariaDB 10.5, réplica en lecture seule, heure de Tunis.
- Boutique Ooredoo Privilèges : `client_store = 16`.

| Offre | `tarif_id` | `productId` TIMWE (dans `result`) | Prix TTC |
|---|---|---|---|
| Daily | 120 | 32878 | 0,300 TND |
| Weekly | 119 | 32879 | 1,000 TND |
| Monthly | 55 | 27026 ou 31251 | 3,000 TND |

**Correspondance des statuts dans `transactions_history`**

| Événement | Avant le 23/12/2026 à 16 h | Depuis le 23/12/2026 à 16 h |
|---|---|---|
| Nouvel abonné | `TIMWE_REQUEST_SUBSCRIPTION`, avec `OPTIN_ACTIVE` dans `result` | `PLAYHOLDING_REQUEST_SUBSCRIPTION`, avec `HE_DIRECTSUB_SUCCESS` dans `result` |
| Facturation réussie | `TIMWE_RENEWED_NOTIF`, avec `"DELIVERED"` dans `result` | `PLAYHOLDING_NOTIF_RENEWAL` et `PLAYHOLDING_NOTIF_BILLED` |
| Prélèvement échoué | Non enregistré | `PLAYHOLDING_NOTIF_CHARGE_FAILED` |
| Désabonnement | `TIMWE_REQUEST_UNSUBSCRIPTION`, avec `OPTOUT_` dans `result`, et `TIMWE_OPTOUT_NOTIF` avec un `client_id` | `PLAYHOLDING_NOTIF_OPTOUT` |
| Montant | `$.totalCharged`, en **millimes** | `$.Amount`, en **dinars** |

Trois erreurs fréquentes :

1. **Le montant change d'unité** : diviser `totalCharged` par 1 000, mais pas `Amount`.
2. **Pour les notifications TIMWE, l'offre se lit dans `productId`**, pas dans `tarif_id`, qui est souvent faux.
3. **Ne pas compter `PLAYHOLDING_REQUEST_UNSUBSCRIPTION` comme un désabonnement.** À chaque nouvel abonnement, l'application envoie une demande d'arrêt pour les autres offres, qui répond presque toujours `SUBSCRIBER_NOT_FOUND`.

## 6. Requêtes SQL

Dans toutes les requêtes, `:debut` et `:fin` sont les dates choisies, au format AAAA-MM-JJ, toutes deux incluses. Pour la période précédente, relancer la même requête avec les dates précédentes.

### 6.1 Vue de base : un événement par ligne

Presque tous les blocs partent de cette vue. Elle réunit les deux systèmes de facturation.

```sql
CREATE OR REPLACE VIEW op_evenements AS
SELECT
  created_at       AS moment,
  DATE(created_at) AS jour,
  HOUR(created_at) AS heure,
  client_id,
  CASE
    WHEN status IN ('TIMWE_REQUEST_SUBSCRIPTION','PLAYHOLDING_REQUEST_SUBSCRIPTION') THEN 'nouveau'
    WHEN status IN ('TIMWE_RENEWED_NOTIF','PLAYHOLDING_NOTIF_RENEWAL','PLAYHOLDING_NOTIF_BILLED') THEN 'facturation'
    WHEN status = 'PLAYHOLDING_NOTIF_CHARGE_FAILED' THEN 'echec'
    ELSE 'desabonnement'
  END AS type,
  CASE
    WHEN status IN ('TIMWE_RENEWED_NOTIF','TIMWE_OPTOUT_NOTIF') THEN
      CASE JSON_VALUE(result,'$.productId')
        WHEN '32878' THEN 'Daily' WHEN '32879' THEN 'Weekly'
        WHEN '27026' THEN 'Monthly' WHEN '31251' THEN 'Monthly' END
    ELSE
      CASE tarif_id WHEN 120 THEN 'Daily' WHEN 119 THEN 'Weekly' WHEN 55 THEN 'Monthly' END
  END AS offre,
  CASE
    WHEN status = 'TIMWE_RENEWED_NOTIF' THEN JSON_VALUE(result,'$.totalCharged') / 1000
    WHEN status IN ('PLAYHOLDING_NOTIF_RENEWAL','PLAYHOLDING_NOTIF_BILLED') THEN JSON_VALUE(result,'$.Amount') + 0
    ELSE 0
  END AS montant
FROM transactions_history
WHERE (status = 'TIMWE_REQUEST_SUBSCRIPTION'   AND result LIKE '%OPTIN_ACTIVE%')
   OR (status = 'TIMWE_RENEWED_NOTIF'          AND result LIKE '%"DELIVERED"%')
   OR (status = 'TIMWE_REQUEST_UNSUBSCRIPTION' AND result LIKE '%OPTOUT_%')
   OR (status = 'TIMWE_OPTOUT_NOTIF'           AND client_id IS NOT NULL)
   OR (status = 'PLAYHOLDING_REQUEST_SUBSCRIPTION' AND result LIKE '%HE_DIRECTSUB_SUCCESS%'
       AND created_at >= '2026-12-23 16:00:00')
   OR (status IN ('PLAYHOLDING_NOTIF_RENEWAL','PLAYHOLDING_NOTIF_BILLED',
                  'PLAYHOLDING_NOTIF_CHARGE_FAILED','PLAYHOLDING_NOTIF_OPTOUT')
       AND created_at >= '2026-12-23 16:00:00');
```

Le réplica est en lecture seule : créer la vue sur la base principale, ou recopier ce `SELECT` comme sous-requête.

**Toujours filtrer sur `moment`, pas sur `jour`.** La table contient plus de 8 millions de lignes ; sans filtre direct sur la date, la requête dépasse le délai de 15 secondes.

### 6.2 Nouveaux, désabonnés, facturations et revenu, par jour

```sql
SELECT jour,
       COUNT(DISTINCT IF(type='nouveau', client_id, NULL))     AS nouveaux,
       SUM(type='desabonnement')                               AS desabonnes,
       SUM(type='facturation')                                 AS facturations,
       ROUND(SUM(montant), 1)                                  AS revenu_tnd,
       COUNT(DISTINCT IF(type='facturation', client_id, NULL)) AS clients_factures,
       SUM(type='echec')                                       AS prelevements_echoues
FROM op_evenements
WHERE moment >= :debut AND moment < :fin + INTERVAL 1 DAY
GROUP BY jour
ORDER BY jour;
```

- **Par offre :** ajouter `offre` dans le `SELECT` et le `GROUP BY`.
- **Par heure :** remplacer `jour` par `jour, heure`.
- Un client qui change d'offre dans la journée compte dans chaque offre, mais une seule fois dans le total. La somme des trois offres peut donc dépasser légèrement le total des nouveaux abonnés.

### 6.3 Abonnés actifs en fin de journée

```sql
WITH RECURSIVE jours AS (
  SELECT DATE(:debut) AS jour
  UNION ALL
  SELECT jour + INTERVAL 1 DAY FROM jours WHERE jour < :fin
),
arrets AS (
  SELECT client_id, tarif_id, created_at AS t
  FROM transactions_history
  WHERE status IN ('REMOVED_SUBSCRIPTION','PLAYHOLDING_NOTIF_OPTOUT','TIMWE_OPTOUT_NOTIF')
    AND created_at >= DATE(:debut) - INTERVAL 47 DAY
    AND (status = 'REMOVED_SUBSCRIPTION'
         OR (status = 'PLAYHOLDING_NOTIF_OPTOUT' AND created_at >= '2026-12-23 16:00:00')
         OR (status = 'TIMWE_OPTOUT_NOTIF' AND created_at < '2026-08-01' AND client_id IS NOT NULL))
  GROUP BY client_id, tarif_id, created_at
),
acces AS (
  SELECT a.client_id, a.tarif_id,
         DATE(a.client_abonnement_creation) AS debut_acces,
         DATE(LEAST(a.client_abonnement_expiration, IFNULL(MIN(s.t),'2099-01-01'))) AS fin_acces,
         TIMESTAMPDIFF(HOUR, a.client_abonnement_creation, a.client_abonnement_expiration)
           BETWEEN 71 AND 73 AS essai
  FROM client_abonnement a
  LEFT JOIN arrets s
    ON s.client_id = a.client_id
   AND s.t >= a.client_abonnement_creation
   AND (s.tarif_id = a.tarif_id OR s.tarif_id IS NULL)
  WHERE a.tarif_id IN (55,119,120)
    AND a.client_abonnement_creation >= DATE(:debut) - INTERVAL 47 DAY
    AND a.client_abonnement_creation <  DATE(:fin) + INTERVAL 1 DAY
  GROUP BY a.client_abonnement_id
  HAVING fin_acces > debut_acces
)
SELECT x.jour,
       SUM(x.tarif_id = 120) AS daily_actifs,
       SUM(x.tarif_id = 119) AS weekly_actifs,
       SUM(x.tarif_id = 55)  AS monthly_actifs,
       COUNT(*)              AS actifs,
       SUM(x.essai)          AS en_essai,
       SUM(1 - x.essai)      AS hors_essai
FROM (
  SELECT j.jour, a.client_id, a.tarif_id, MIN(a.essai) AS essai
  FROM jours j
  JOIN acces a ON a.debut_acces <= j.jour AND a.fin_acces > j.jour
  GROUP BY j.jour, a.client_id, a.tarif_id
) x
GROUP BY x.jour
ORDER BY x.jour;
```

- **Essai gratuit :** un accès d'environ 72 heures est un essai.
- **47 jours :** marge nécessaire pour retrouver les abonnements Monthly encore ouverts au début de la période.
- **Arrêts :** ils doivent être lus dans `transactions_history`. Depuis la migration, la date de fin dans `client_abonnement` n'est pas toujours avancée quand un client arrête son abonnement.

### 6.4 Prélèvements du matin, à la même heure que la veille

```sql
SELECT jour,
       SUM(type='facturation') AS reussis,
       SUM(type='echec')       AS echoues,
       ROUND(SUM(montant), 1)  AS montant_tnd,
       ROUND(100 * SUM(type='facturation') / SUM(type IN ('facturation','echec')), 1) AS taux_reussite
FROM op_evenements
WHERE moment >= CURDATE() - INTERVAL 1 DAY
  AND TIME(moment) < :heure          -- exemple : '10:30:00'
  AND type IN ('facturation','echec')
GROUP BY jour
ORDER BY jour;
```

TIMWE n'enregistrait pas les échecs : avant le 24 décembre 2026, afficher « non disponible » pour les échecs et le taux de réussite, et non 0 ou 100 %.

### 6.5 Conversion après l'essai gratuit

```sql
SELECT n.jour,
       COUNT(*) AS inscrits,
       SUM(EXISTS (SELECT 1 FROM op_evenements f
                   WHERE f.client_id = n.client_id
                     AND f.type = 'facturation'
                     AND f.moment >= n.jour
                     AND f.moment <  n.jour + INTERVAL 8 DAY)) AS factures_7j
FROM (SELECT DISTINCT jour, client_id
      FROM op_evenements
      WHERE type = 'nouveau'
        AND moment >= :debut AND moment < :fin + INTERVAL 1 DAY) n
GROUP BY n.jour
ORDER BY n.jour;
```

N'afficher que les jours d'inscription vieux d'au moins 8 jours : les autres n'ont pas fini leur période d'observation.

### 6.6 Remises : marchands et catégories

```sql
SELECT r.partner_name AS marchand,
       k.partner_category_name AS categorie,
       COUNT(*) AS remises,
       COUNT(DISTINCT u.client_id) AS clients
FROM (SELECT DISTINCT DATE(h.time) AS jour, h.client_id, h.promotion_id
      FROM history h
      JOIN client c ON c.client_id = h.client_id
      WHERE c.client_store = 16
        AND h.time >= :debut AND h.time < :fin + INTERVAL 1 DAY) u
JOIN promotion p        ON p.promotion_id = u.promotion_id
JOIN partner r          ON r.partner_id = p.partner_id
JOIN partner_category k ON k.partner_category_id = r.partner_category_id
GROUP BY r.partner_id, r.partner_name, k.partner_category_name
ORDER BY remises DESC, marchand
LIMIT 20;
```

- Une remise = un client, une offre, un jour. Plusieurs scans de la même offre le même jour comptent une seule fois.
- **Par catégorie :** grouper seulement par `k.partner_category_name` et retirer `LIMIT`.

### 6.7 Contrôles de la migration

Chaque contrôle doit donner 0. Sinon, afficher « À vérifier » et le nombre de clients.

```sql
-- A. Clients prélevés deux fois le même jour pour la même offre
SELECT COUNT(DISTINCT client_id) FROM (
  SELECT client_id FROM transactions_history
  WHERE status IN ('PLAYHOLDING_NOTIF_RENEWAL','PLAYHOLDING_NOTIF_BILLED')
    AND created_at >= '2026-12-23 16:00:00'
    AND created_at >= :debut AND created_at < :fin + INTERVAL 1 DAY
  GROUP BY client_id, tarif_id, DATE(created_at)
  HAVING COUNT(*) > 1) x;

-- B. Clients prélevés après un arrêt, sans nouvel abonnement entre les deux
SELECT COUNT(DISTINCT f.client_id)
FROM transactions_history f
JOIN transactions_history o
  ON o.client_id = f.client_id AND o.tarif_id = f.tarif_id
 AND o.status = 'PLAYHOLDING_NOTIF_OPTOUT'
 AND o.created_at >= '2026-12-23 16:00:00' AND o.created_at < f.created_at
WHERE f.status IN ('PLAYHOLDING_NOTIF_RENEWAL','PLAYHOLDING_NOTIF_BILLED')
  AND f.created_at >= '2026-12-23 16:00:00'
  AND f.created_at >= :debut AND f.created_at < :fin + INTERVAL 1 DAY
  AND NOT EXISTS (SELECT 1 FROM transactions_history n
                  WHERE n.client_id = f.client_id AND n.tarif_id = f.tarif_id
                    AND n.status = 'PLAYHOLDING_NOTIF_NEW_SUBSCRIBER'
                    AND n.created_at > o.created_at AND n.created_at <= f.created_at);

-- C. Clients renouvelés pendant leur essai gratuit
SELECT COUNT(DISTINCT f.client_id)
FROM transactions_history f
JOIN transactions_history n
  ON n.client_id = f.client_id AND n.tarif_id = f.tarif_id
 AND n.status = 'PLAYHOLDING_NOTIF_NEW_SUBSCRIBER'
 AND JSON_VALUE(n.result,'$.freeperiod') + 0 > 0
 AND n.created_at >= f.created_at - INTERVAL 71 HOUR AND n.created_at < f.created_at
WHERE f.status = 'PLAYHOLDING_NOTIF_RENEWAL'
  AND f.created_at >= '2026-12-23 16:00:00'
  AND f.created_at >= :debut AND f.created_at < :fin + INTERVAL 1 DAY;

-- D. Demandes acceptées, mais jamais confirmées par Playholding
SELECT COUNT(DISTINCT s.client_id)
FROM transactions_history s
WHERE s.status = 'PLAYHOLDING_REQUEST_SUBSCRIPTION'
  AND s.result LIKE '%HE_DIRECTSUB_SUCCESS%'
  AND s.created_at >= '2026-12-23 16:00:00'
  AND s.created_at >= :debut AND s.created_at < :fin + INTERVAL 1 DAY
  AND NOT EXISTS (SELECT 1 FROM transactions_history n
                  WHERE n.client_id = s.client_id
                    AND n.status = 'PLAYHOLDING_NOTIF_NEW_SUBSCRIBER'
                    AND n.created_at >= s.created_at - INTERVAL 5 MINUTE);

-- E. Nouveaux abonnés confirmés, mais sans accès au service
SELECT COUNT(DISTINCT n.client_id)
FROM transactions_history n
WHERE n.status = 'PLAYHOLDING_NOTIF_NEW_SUBSCRIBER'
  AND n.created_at >= '2026-12-23 16:00:00'
  AND n.created_at >= :debut AND n.created_at < :fin + INTERVAL 1 DAY
  AND NOT EXISTS (SELECT 1 FROM client_abonnement a
                  WHERE a.client_id = n.client_id AND a.tarif_id IN (55,119,120)
                    AND a.client_abonnement_expiration > n.created_at);

-- F. Opérations encore traitées par TIMWE après la migration
SELECT COUNT(*) FROM transactions_history
WHERE status IN ('TIMWE_RENEWED_NOTIF','TIMWE_REQUEST_SUBSCRIPTION')
  AND created_at >= '2026-12-24'
  AND created_at >= :debut AND created_at < :fin + INTERVAL 1 DAY;
```

## 7. Performance : enregistrer les chiffres chaque nuit

Ne pas recalculer tout l'historique à chaque ouverture. Chaque nuit après minuit, enregistrer la veille dans une table de résultats, une ligne par jour et par offre, plus une ligne « Toutes ».

```sql
CREATE TABLE op_kpi_jour (
  jour DATE NOT NULL,
  offre VARCHAR(10) NOT NULL,             -- Toutes, Daily, Weekly, Monthly
  nouveaux INT NOT NULL,
  desabonnes INT NOT NULL,
  actifs INT NOT NULL,
  actifs_hors_essai INT NOT NULL,
  facturations INT NOT NULL,
  prelevements_echoues INT NULL,          -- NULL avant le 24/12/2026 : non disponible
  revenu_tnd DECIMAL(12,3) NOT NULL,
  calcule_le DATETIME NOT NULL,
  PRIMARY KEY (jour, offre)
);
```

La ligne « Toutes » est nécessaire pour les nouveaux abonnés, car leur total n'est pas la somme des offres.

Cette table **fige aussi les chiffres**. Quand un client supprime son compte, son identifiant disparaît de l'historique et les anciens totaux peuvent bouger d'une unité. C'est arrivé le 24 décembre : le total des nouveaux abonnés du 23 est passé de 2 658 à 2 657.

## 8. Valeurs de contrôle

Relevées le 24 décembre 2026 à 13 h 17, toutes offres confondues. Les résultats doivent être identiques, à une ou deux unités près (comptes supprimés depuis).

| Jour | Nouveaux | Désabonnés | Actifs | Hors essai | Facturations | Taux | Taux hors essais | Revenu (TND) |
|---|---|---|---|---|---|---|---|---|
| 14/12/2026 | 615 | 265 | 3 195 | 1 796 | 981 | 30,7 % | 54,6 % | 372,6 |
| 15/12/2026 | 602 | 166 | 3 282 | 1 824 | 1 020 | 31,1 % | 55,9 % | 376,2 |
| 16/12/2026 | 707 | 143 | 3 488 | 1 864 | 1 046 | 30,0 % | 56,1 % | 408,3 |
| 17/12/2026 | 631 | 234 | 3 531 | 1 890 | 1 081 | 30,6 % | 57,2 % | 414,8 |
| 18/12/2026 | 692 | 175 | 3 672 | 1 948 | 1 146 | 31,2 % | 58,8 % | 430,2 |
| 19/12/2026 | 611 | 148 | 3 652 | 2 029 | 1 220 | 33,4 % | 60,1 % | 445,0 |
| 20/12/2026 | 639 | 153 | 3 660 | 2 044 | 1 241 | 33,9 % | 60,7 % | 449,3 |
| 21/12/2026 | 851 | 200 | 3 880 | 2 133 | 1 339 | 34,5 % | 62,8 % | 512,4 |
| 22/12/2026 | 1 586 | 268 | 4 849 | 2 303 | 1 417 | 29,2 % | 61,5 % | 495,3 |
| 23/12/2026 | 2 657 | 181 | 6 481 | 1 861 | 1 079 | 16,6 % | 58,0 % | 383,8 |

**Détail par offre du 23 décembre**

| Offre | Nouveaux | Désabonnés | Actifs | Facturations | Revenu (TND) |
|---|---|---|---|---|---|
| Daily | 2 649 | 163 | 5 691 | 1 056 | 316,8 |
| Weekly | 12 | 5 | 18 | 1 | 1,0 |
| Monthly | 15 | 13 | 772 | 22 | 66,0 |

**Prélèvements avant 10 h 30**

| Jour | Réussis | Échoués | Montant (TND) | Taux de réussite |
|---|---|---|---|---|
| 23/12/2026 | 1 075 | Non disponible | 379,2 | Non disponible |
| 24/12/2026 | 1 193 | 10 604 | 422,7 | 10,1 % |

**Autres contrôles**

- Conversion après essai, inscrits du 7 au 15 décembre : 1 795 facturés sur 6 239 inscrits, soit 28,8 %.
- Top 3 des marchands du 1er au 23 décembre : Baguette & Baguette (24 remises), Waffle Snap (9), Zen (8).
- Contrôles de la migration le 23 décembre : A = 1, B = 0, C = 0, D = 6, E = 17. Contrôle F, le 24 décembre à 13 h 17 : 0.

**Écart connu sur les désabonnés d'août à octobre 2026.** Le premier dashboard utilisait le statut `REMOVED_SUBSCRIPTION` pour le total. La définition de ce document donne un total un peu plus élevé : 2 631 au lieu de 2 435 en août, 2 641 au lieu de 2 546 en septembre, 3 572 au lieu de 3 548 en octobre. Les totaux sont identiques en novembre, et du 1er au 22 décembre. Garder la définition de ce document partout.

## 9. Accès et confidentialité

- **Uniquement des chiffres agrégés.** Ne jamais afficher ni exporter un numéro de téléphone, un nom ou un `client_id` dans la version Ooredoo. Les listes de clients des contrôles de la migration restent en interne.
- **Uniquement la boutique 16.** Aucun chiffre des autres opérateurs ou des autres programmes ne doit être visible ou comparable.
- **Accès par compte personnel**, en lecture seule, et non par un lien public.
- **Revenus :** montants TTC, avant partage avec l'opérateur. L'écrire à côté du chiffre. Prévoir un réglage par profil pour masquer les revenus.

## 10. Critères d'acceptation

1. Les valeurs de la section 8 sont retrouvées.
2. Le 23 décembre 2026 affiche environ 2 657 nouveaux abonnés, et non 454.
3. Changer les dates ou l'offre met à jour tous les blocs concernés et leur comparaison.
4. Une baisse des facturations, du taux ou des abonnés actifs affiche une alerte. Test : le 23 décembre comparé au 22 doit donner 2 alertes (facturations et taux).
5. Avec « Depuis le 1er octobre », la période précédente s'affiche.
6. Une donnée absente s'affiche « non disponible », jamais 0.
7. La page s'ouvre en moins de 5 secondes et reste lisible sur téléphone.
8. Aucune donnée personnelle n'est visible ni exportable dans la version Ooredoo.

## 11. Ordre de réalisation conseillé

1. Vue `op_evenements`, table `op_kpi_jour` et chargement de l'historique, puis vérification avec la section 8.
2. Filtres, 5 indicateurs prioritaires, alertes et tableau jour par jour (blocs 1 à 5).
3. Graphiques, prélèvements du matin et contrôles de la migration (blocs 6 à 10, 12 et 15).
4. Conversion, marchands et catégories (blocs 11, 13 et 14).
5. Vues personnalisées, exports et comptes d'accès Ooredoo.
