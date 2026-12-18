<?php

declare(strict_types=1);

require_once __DIR__ . '/social-apps.php';
require_once __DIR__ . '/trend-download.php';
require_once __DIR__ . '/app-store-origin.php';
require_once dirname(__DIR__) . '/herkomst.php';

function appStoreChatDeclaration(string $html): ?bool
{
    $document = new DOMDocument();
    if (!$document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        return null;
    }
    $xpath = new DOMXPath($document);
    $rating = $xpath->query("//dt[normalize-space(.)='Leeftijd' or normalize-space(.)='Age Rating']/following-sibling::dd[1]")->item(0);
    if ($rating === null) {
        return null;
    }

    $details = $xpath->query('.//li', $rating);
    foreach ($details as $detail) {
        $lines = preg_split('/<br\s*\/?\s*>/i', $document->saveHTML($detail));
        foreach ($lines as $line) {
            $label = trim(html_entity_decode(strip_tags($line), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (in_array($label, ['Berichten en chatten', 'Messaging and Chat'], true)) {
                return true;
            }
        }
    }
    return false;
}

function refreshAppStoreChat(PDO $db): void
{
    if ((int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('app_store_chat', 'app_store_origins')")->fetchColumn() !== 2) {
        $schema = file_get_contents(dirname(__DIR__) . '/sql/schema.sql');
        if ($schema === false) {
            throw new RuntimeException('Het SQLite-schema kon niet worden geladen.');
        }
        $db->exec($schema);
    }

    $apps = $db->query(
        "SELECT a.app_id, a.store_url, a.category_id, a.developer_url,
                (p.checked_at IS NULL OR p.developer_url IS NOT a.developer_url
                 OR p.checked_at <= datetime('now', '-30 days')) AS needs_country,
                (c.checked_at IS NULL OR c.checked_at <= datetime('now', '-7 days')) AS needs_chat
         FROM trend_observations o
         JOIN source_items i ON i.item_id = o.item_id
         JOIN apps a ON a.app_id = i.app_id
         LEFT JOIN app_store_chat c ON c.app_id = a.app_id
         LEFT JOIN app_store_origins p ON p.app_id = a.app_id
         WHERE o.snapshot_id = (
             SELECT f.snapshot_id FROM feed_snapshots f JOIN sources s USING (source_id)
             WHERE s.provider = 'apple' AND s.feed_name = 'top_free_apps' AND s.country_code = 'NL'
             ORDER BY f.fetched_at DESC, f.snapshot_id DESC LIMIT 1
         )
         ORDER BY o.list_position"
    )->fetchAll(PDO::FETCH_ASSOC);
    // Share one download between both checks. Prioritize missing countries and social apps.
    $queue = [];
    foreach ($apps as $app) {
        $app['needs_country'] = $app['needs_country'] && originFor($app['app_id'], $app['developer_url']) === null;
        if ($app['needs_country'] || $app['needs_chat']) {
            $app['priority'] = (int) $app['needs_country'] + (int) isSocialApp($app);
            $queue[] = $app;
        }
    }
    usort($queue, static fn(array $a, array $b): int => $b['priority'] <=> $a['priority']);
    $save = $db->prepare(
        'INSERT INTO app_store_chat (app_id, source_url, checked_at) VALUES (?, ?, ?)
         ON CONFLICT(app_id) DO UPDATE SET source_url = excluded.source_url, checked_at = excluded.checked_at'
    );
    $context = stream_context_create(['http' => [
        'timeout' => 2,
        'follow_location' => 0,
        'header' => "Accept: text/html\r\nAccept-Language: nl-NL\r\n",
    ]]);
    $deadline = microtime(true) + 8;
    foreach (array_slice($queue, 0, 24) as $app) {
        if (microtime(true) >= $deadline) {
            break;
        }
        $id = (string) $app['app_id'];
        $path = parse_url($app['store_url'] ?? '', PHP_URL_PATH);
        if (!ctype_digit($id) || !is_string($path)
            || !preg_match('~\A/nl/app/[^/]+/id' . $id . '\z~', $path)) {
            continue;
        }
        $url = 'https://apps.apple.com' . $path;
        try {
            $html = downloadTrendSource($url, $context, 3_000_000);
        } catch (TrendDownloadError $error) {
            continue;
        }
        if ($app['needs_country'] && $html && preg_match('~<dt\b[^>]*>\s*(Provider|Aanbieder|Seller)\s*</dt>~i', $html)) {
            storeProviderCountry($db, $id, $app['developer_url'], $url, appStoreProviderCountry($html));
        }
        $listed = $html === '' ? null : appStoreChatDeclaration($html);
        if ($listed !== null) {
            $save->execute([$id, $listed ? $url : null, gmdate('Y-m-d H:i:s')]);
        }
    }
}
