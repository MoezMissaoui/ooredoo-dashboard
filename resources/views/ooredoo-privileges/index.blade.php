{{--
    Dashboard Ooredoo Privilèges — vue provisoire.

    Elle ne fait qu'exposer $bootstrap (filtres, bornes, blocs, droits, adresses de l'API) en
    attendant la page définitive, qui sera construite une fois la maquette validée. Aucun chiffre
    n'est rendu ici : les données viennent de l'API /ooredoo-privileges/api/*.
--}}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>Ooredoo Privilèges</title>
</head>
<body>
    <main id="op-app" data-etat="provisoire">
        <h1>Ooredoo Privilèges</h1>
        <p>Connecté : {{ $bootstrap['utilisateur']['nom'] }} — {{ $bootstrap['peut_gerer'] ? 'gestion des réglages' : 'lecture seule' }}.</p>
        <p>La page est en cours de construction. Les données sont disponibles par l'API.</p>
    </main>

    <script type="application/json" id="op-bootstrap">@json($bootstrap)</script>
</body>
</html>
