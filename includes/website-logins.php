<?php

declare(strict_types=1);

require_once __DIR__ . '/dashboard_helpers.php';

function homepageCapabilities(string $html): ?array
{
    $document = new DOMDocument();
    if (trim($html) === '' || !$document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        return null;
    }

    $xpath = new DOMXPath($document);
    $visible = '[not(ancestor-or-self::*[@hidden or @aria-hidden="true" or self::template or self::noscript or self::script or self::style])]';
    $nodes = $xpath->query('//*[self::a or self::button or @role="button" or @role="link" or self::input or self::form or self::p or self::li or self::h1 or self::h2 or self::h3 or self::meta[@name="description"]]' . $visible);
    $login = $chat = false;
    foreach ($nodes as $node) {
        $tag = $node->nodeName;
        if ($tag === 'form') {
            if ($xpath->query('.//input[@type="password" or @autocomplete="current-password" or @autocomplete="new-password"]' . $visible, $node)->length
                && $xpath->query('.//input[@type="email" or @autocomplete="username" or @name="username" or @name="email"]' . $visible, $node)->length) {
                $login = true;
            }
            continue;
        }
        if ($tag === 'input' && !in_array($node->getAttribute('type'), ['submit', 'button'], true)) {
            continue;
        }
        $control = in_array($tag, ['a', 'button', 'input'], true) || in_array($node->getAttribute('role'), ['button', 'link'], true);
        $labels = [$node->getAttribute('aria-label'), $node->getAttribute('title')];
        if ($tag === 'meta') {
            $labels[] = $node->getAttribute('content');
        } elseif ($tag === 'input') {
            $labels[] = $node->getAttribute('value');
        } else {
            $parts = [];
            foreach ($xpath->query('.//text()' . $visible, $node) as $part) {
                $parts[] = $part->nodeValue;
            }
            $labels[] = implode(' ', $parts);
        }
        $label = trim(preg_replace('/\s+/u', ' ', implode(' ', $labels)) ?? '');
        if (mb_strlen($label) > 800) {
            continue;
        }
        $chat = $chat || appDescriptionSuggestsChat($label);
        if ($control && !$login && !preg_match('/\b(?:nieuwsbrief|newsletter|waitlist|wachtlijst|webinar|event|updates|subscribe|mailing list)\b/iu', $label)) {
            $path = parse_url($node->getAttribute('href'), PHP_URL_PATH);
            $login = preg_match('~/(?:log-?in|sign-?(?:in|up)|inloggen|registreren|register|account/create)/?$~i', (string) $path)
                || appDescriptionSuggestsLogin($label);
            foreach ($labels as $item) {
                $login = $login || preg_match('/^(?:register|registreer|registratie|mijn account|my account)$/iu', trim($item));
            }
        }
        if ($chat && $login) {
            break;
        }
    }
    return ['login' => $login, 'chat' => $chat];
}

function readPublicHomepage(string $domain, float $deadline): ?string
{
    $domain = normalizeWebsiteHost($domain);
    if ($domain === null || strlen($domain) > 253) {
        return null;
    }
    $host = $domain;
    $path = '/';
    for ($attempt = 0; $attempt < 3 && microtime(true) < $deadline; $attempt++) {
        // Pin the validated public address, keeping the hostname for TLS and virtual hosting.
        $ip = gethostbyname($host);
        $flags = defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | $flags)
            || preg_match('/^100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7])\./', $ip)) {
            return null;
        }
        $context = stream_context_create([
            'ssl' => ['peer_name' => $host],
            'http' => [
                'timeout' => min(2, max(0.1, $deadline - microtime(true))),
                'follow_location' => 0,
                'header' => "Host: $host\r\nAccept: text/html\r\nAccept-Language: nl,en;q=0.8\r\nUser-Agent: Trendradar/1.0\r\n",
            ],
        ]);
        $stream = @fopen("https://$ip$path", 'rb', false, $context);
        if ($stream === false) {
            return null;
        }
        try {
            $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
            $status = (int) (explode(' ', $headers[0] ?? '')[1] ?? 0);
            if ($status === 200 && preg_grep('~^Content-Type:\s*text/html\b~i', $headers)) {
                $html = @stream_get_contents($stream, 1_500_000);
                return $html === false || stream_get_meta_data($stream)['timed_out'] ? null : $html;
            }
            // Only follow HTTPS redirects within the original domain and its www alias.
            $location = preg_grep('/^Location:/i', $headers);
            if ($status < 300 || $status >= 400 || !$location) {
                return null;
            }
            $target = trim(substr(reset($location), 9));
            if (!preg_match('~\A(?:https://([a-z0-9.-]+))?(/(?!/)[^\s\\\\]*)?\z~i', $target, $match)) {
                return null;
            }
            $host = ($match[1] ?? '') ?: $host;
            if (normalizeWebsiteHost($host) !== $domain) {
                return null;
            }
            $path = $match[2] ?? '/';
        } finally {
            fclose($stream);
        }
    }
    return null;
}

function refreshWebsiteLogins(PDO $db): void
{
    if (!$db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'website_logins'")->fetchColumn()) {
        $schema = file_get_contents(dirname(__DIR__) . '/sql/schema.sql');
        if ($schema === false) {
            throw new RuntimeException('Het SQLite-schema kon niet worden geladen.');
        }
        $db->exec($schema);
    }

    if (!in_array('has_chat', $db->query('PRAGMA table_info(website_logins)')->fetchAll(PDO::FETCH_COLUMN, 1), true)) {
        $db->exec('ALTER TABLE website_logins ADD COLUMN has_chat INTEGER CHECK (has_chat IN (0, 1))');
    }

    $snapshots = $db->query(
        "SELECT s.provider, f.snapshot_id, f.raw_payload FROM sources s JOIN feed_snapshots f USING (source_id)
         WHERE s.country_code = 'NL' AND (
             (s.provider = 'google_trends' AND s.feed_name = 'trending_searches')
             OR (s.provider = 'cloudflare_radar' AND s.feed_name = 'rising_domains')
         )
           AND f.snapshot_id = (SELECT snapshot_id FROM feed_snapshots WHERE source_id = s.source_id
                                ORDER BY fetched_at DESC, snapshot_id DESC LIMIT 1)"
    )->fetchAll(PDO::FETCH_ASSOC);
    $domains = [];
    foreach ($snapshots as $snapshot) {
        if ($snapshot['provider'] === 'cloudflare_radar') {
            $payload = json_decode($snapshot['raw_payload'], true);
            foreach ($payload['result']['top_0'] ?? [] as $entry) {
                $domains[] = normalizeWebsiteHost($entry['domain']);
            }
        } else {
            $titles = $db->prepare('SELECT title FROM trend_observations WHERE snapshot_id = ? ORDER BY list_position');
            $titles->execute([$snapshot['snapshot_id']]);
            foreach ($titles->fetchAll(PDO::FETCH_COLUMN) as $title) {
                $domains[] = websiteSearchDomain($title);
            }
        }
    }

    $recent = $db->query(
        "SELECT domain FROM website_logins WHERE checked_at >= datetime('now', '-7 days')
         AND (has_chat IS NOT NULL OR (has_login IS NULL AND checked_at >= datetime('now', '-1 day')))"
    )->fetchAll(PDO::FETCH_COLUMN);
    $pending = array_diff(array_unique(array_filter($domains)), $recent);
    $save = $db->prepare(
        'INSERT INTO website_logins (domain, has_login, has_chat, checked_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)
         ON CONFLICT(domain) DO UPDATE SET has_login = excluded.has_login, has_chat = excluded.has_chat, checked_at = excluded.checked_at'
    );
    $deadline = microtime(true) + 8;
    foreach ($pending as $domain) {
        if (microtime(true) >= $deadline) {
            break;
        }
        $html = readPublicHomepage($domain, $deadline);
        $found = $html === null ? null : homepageCapabilities($html);
        if ($found === null) {
            $save->execute([$domain, null, null]);
            continue;
        }
        $save->execute([$domain, (int) $found['login'], (int) $found['chat']]);
    }
}
