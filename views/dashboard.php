<!doctype html>
<html lang="nl">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>OSINT app tracker · Internettrends in Nederland</title>
    <link rel="stylesheet" href="style.css?v=<?= (int) filemtime(dirname(__DIR__) . '/style.css') ?>">
    <script defer src="herkomst.js?v=<?= (int) filemtime(dirname(__DIR__) . '/herkomst.js') ?>"></script>
</head>

<body>
    <main>
        <header class="masthead dashboard-masthead">
            <div class="masthead-top">
                <a class="brand" href="<?= h(dashboardUrl($comparisonWindow, false, false, $appRankLimit)) ?>">
                    <span class="brand-mark" aria-hidden="true"></span>OSINT app tracker
                </a>
                <form method="post" id="import-form" action="<?= h($importDashboardUrl) ?>">
                    <input type="hidden" name="action" value="import-trends">
                    <input type="hidden" name="import_token" value="<?= h($importToken) ?>">
                    <button type="submit">
                        <span class="refresh-symbol" aria-hidden="true">↻</span>
                        <span class="refresh-label">Gegevens bijwerken</span>
                    </button>
                </form>
            </div>
            <div class="masthead-body">
                <div class="masthead-copy">
                    <h1>Internettrends <span>in Nederland</span></h1>
                    <p>Volg welke apps stijgen in de Nederlandse App Store en welke websites meer aandacht krijgen.</p>
                </div>
                <div class="radar-art" aria-hidden="true"><span></span></div>
            </div>
        </header>

        <?php if ($importStatus !== []): ?>
            <section class="import-status" aria-labelledby="import-status-title">
                <h2 id="import-status-title">Resultaat van het bijwerken</h2>
                <ul>
                    <?php foreach ($importStatus as $message): ?>
                        <li><?= h($message) ?></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if ($error !== null): ?>
            <div class="error" role="alert">
                <h2>Het overzicht kon niet worden geladen</h2>
                <p><?= h($error) ?></p>
            </div>
        <?php else: ?>
            <div class="dashboard-filters">
                <nav class="window-picker view-filter" aria-label="Dashboardpagina">
                    <a href="<?= h(dashboardUrl($comparisonWindow, $socialOnly, false, $appRankLimit)) ?>"<?= !$olderOnly ? ' aria-current="page"' : '' ?>>Overzicht</a>
                    <a href="<?= h(dashboardUrl($comparisonWindow, $socialOnly, true, $appRankLimit)) ?>"<?= $olderOnly ? ' aria-current="page"' : '' ?>>Grootste stijgers · 7+ jaar</a>
                </nav>
                <nav class="window-picker view-filter" aria-label="Filter op soort trend">
                    <a href="<?= h(dashboardUrl($comparisonWindow, false, $olderOnly, $appRankLimit)) ?>"<?= !$socialOnly ? ' aria-current="true"' : '' ?>>Alles</a>
                    <a href="<?= h(dashboardUrl($comparisonWindow, true, $olderOnly, $appRankLimit)) ?>"<?= $socialOnly ? ' aria-current="true"' : '' ?>>Alleen sociale media</a>
                </nav>
                <nav class="window-picker view-filter" aria-label="Bereik App Store-ranglijst">
                    <?php foreach ([100, 200] as $limit): ?>
                        <a href="<?= h(dashboardUrl($comparisonWindow, $socialOnly, $olderOnly, $limit)) ?>"<?= $limit === $appRankLimit ? ' aria-current="true"' : '' ?>>Top <?= h($limit) ?></a>
                    <?php endforeach; ?>
                </nav>
            </div>
            <?php if ($appRankLimit === 200 && $appChartCoverage < $appRankLimit): ?>
                <p class="comparison-note">
                    <strong>Top 200 is onvolledig.</strong>
                    <span><?= $appChartCoverage > 0
                        ? "De laatste Nederlandse App Store-meting loopt tot positie $appChartCoverage."
                        : 'Er is nog geen Nederlandse App Store-ranglijst opgeslagen.' ?></span>
                </p>
            <?php endif; ?>
            <details class="chat-legend muted">
                <summary>Uitleg bij de iconen</summary>
                <p>Het i-icoon toont het land van herkomst van de organisatie. Is dat onbekend, dan zie je waar de aanbieder volgens de App Store gevestigd is. Dat kan een ander land zijn.</p>
                <p>Het poppetje met een plusje verschijnt als de appbeschrijving inloggen of registreren vermeldt, of als de website daar een knop, link of formulier voor toont. Zonder icoon is dit onbekend.</p>
                <p>Een klikbaar chaticoontje opent de bron. Een vraagteken betekent dat de App Store, appbeschrijving of website op chat wijst. Zonder icoon is de chatfunctie onbekend.</p>
            </details>
            <?php if ($olderOnly): ?>
                <p class="muted older-note">Uitgebracht of online vóór <?= h(dutchDate($ageCutoff, false)) ?>. Elke bron heeft een eigen ranglijst.</p>
            <?php endif; ?>
            <div class="hotspots">
                <?php require __DIR__ . '/partials/app-hotspots.php'; ?>
                <div class="hotspot-column">
                    <?php require __DIR__ . '/partials/trend-hotspots.php'; ?>
                </div>
            </div>
            <?php if (!$olderOnly): ?>
                <?php require __DIR__ . '/partials/feeds.php'; ?>
            <?php endif; ?>
        <?php endif; ?>
    </main>
    <script>
        const importForm = document.getElementById('import-form');
        const importButton = importForm.querySelector('button');
        const importLabel = importButton.querySelector('.refresh-label');

        importForm.addEventListener('submit', () => {
            importButton.disabled = true;
            importLabel.textContent = 'Bezig met bijwerken…';
        });

        window.addEventListener('pageshow', () => {
            importButton.disabled = false;
            importLabel.textContent = 'Gegevens bijwerken';
        });
    </script>
</body>

</html>
