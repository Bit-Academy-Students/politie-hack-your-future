<?php

declare(strict_types=1);

$databasePath = dirname(__DIR__) . '/trends.sqlite';

$comparisonWindows = ['24h' => 86400, '7d' => 7 * 86400];
$requestedWindow = $_GET['window'] ?? '24h';
$comparisonWindow = is_string($requestedWindow) && isset($comparisonWindows[$requestedWindow])
    ? $requestedWindow : '24h';
$socialOnly = ($_GET['view'] ?? null) === 'social';
$olderOnly = ($_GET['tab'] ?? null) === 'older';
$appRankLimit = in_array($_GET['top'] ?? null, ['200', '1000'], true) ? 200 : 100;
$ageCutoff = (new DateTimeImmutable('today', new DateTimeZone('Europe/Amsterdam')))
    ->sub(new DateInterval('P7Y'))->format('Y-m-d');

function dashboardUrl(string $window, bool $socialOnly, bool $olderOnly, int $appRankLimit): string
{
    return '?' . http_build_query(array_filter([
        'window' => $window,
        'view' => $socialOnly ? 'social' : null,
        'tab' => $olderOnly ? 'older' : null,
        'top' => $appRankLimit === 200 ? 200 : null,
    ]));
}

const SOCIAL_DOMAINS = [
    'instagram.com', 'tiktok.com', 'snapchat.com', 'facebook.com', 'fb.com', 'messenger.com',
    'x.com', 'twitter.com', 'threads.net', 'threads.com', 'reddit.com', 'redd.it', 'youtube.com', 'youtu.be',
    'linkedin.com', 'pinterest.com', 'pinterest.nl', 'discord.com', 'discord.gg', 'whatsapp.com', 'wa.me',
    'telegram.org', 't.me', 'bsky.app', 'mastodon.social', 'twitch.tv', 'signal.org',
];

function isSocialDomain(string $host): bool
{
    $host = strtolower(rtrim($host, '.'));
    foreach (SOCIAL_DOMAINS as $domain) {
        if ($host === $domain || str_ends_with($host, '.' . $domain)) {
            return true;
        }
    }
    return false;
}

function socialSearchDomain(string $term): ?string
{
    $domainPattern = '/[a-z0-9-]+(?:\.[a-z0-9-]+)+/i';
    preg_match_all($domainPattern, $term, $hosts);
    foreach ($hosts[0] as $host) {
        if (isSocialDomain($host)) {
            return $host;
        }
    }

    // Herken platformnamen als losse woorden, zonder onbekende domeinen mee te tellen.
    $words = preg_replace($domainPattern, ' ', $term);
    $platforms = [
        'instagram threads|threads app' => 'threads.com',
        'instagram' => 'instagram.com', 'tiktok|tik tok' => 'tiktok.com', 'snapchat' => 'snapchat.com',
        'facebook' => 'facebook.com', 'twitter' => 'x.com', 'reddit' => 'reddit.com',
        'youtube|you tube' => 'youtube.com', 'linkedin' => 'linkedin.com', 'pinterest' => 'pinterest.com',
        'discord' => 'discord.com', 'whatsapp|whats app' => 'whatsapp.com', 'telegram' => 'telegram.org',
        'bluesky' => 'bsky.app', 'mastodon' => 'mastodon.social', 'twitch' => 'twitch.tv',
        'signal messenger|signal app' => 'signal.org',
    ];
    foreach ($platforms as $names => $domain) {
        if (preg_match('/(?<![\p{L}\p{N}])(?:' . $names . ')(?![\p{L}\p{N}])/u', $words)) {
            return $domain;
        }
    }
    return null;
}

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function normalizeWebsiteHost(string $host): ?string
{
    $host = strtolower(rtrim($host, '.'));
    if (!preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/', $host)) {
        return null;
    }
    return substr_count($host, '.') > 1 && str_starts_with($host, 'www.') ? substr($host, 4) : $host;
}

function chatDirectory(): array
{
    static $directory;
    if ($directory !== null) {
        return $directory;
    }

    $directory = ['apps' => [], 'domains' => [], 'aliases' => []];
    $contents = @file_get_contents(dirname(__DIR__) . '/chat-bronnen.json');
    $entries = $contents === false ? null : json_decode($contents, true);
    foreach (is_array($entries) ? $entries : [] as $entry) {
        $url = $entry['source'] ?? null;
        if (!is_string($url) || webUrl($url) === null) {
            continue;
        }
        $evidence = ['source' => $url, 'live' => ($entry['type'] ?? null) === 'live'];
        foreach ((array) ($entry['app_store_ids'] ?? []) as $id) {
            if (is_string($id) && ctype_digit($id)) {
                $directory['apps'][$id] = $evidence;
            }
        }
        $canonicalDomain = null;
        foreach ((array) ($entry['domains'] ?? []) as $host) {
            if (is_string($host) && ($normalized = normalizeWebsiteHost($host)) !== null) {
                $canonicalDomain ??= $normalized;
                $directory['domains'][$normalized] = $evidence;
            }
        }
        if ($canonicalDomain === null) {
            continue;
        }
        foreach ((array) ($entry['search_names'] ?? []) as $name) {
            if (is_string($name)) {
                $directory['aliases'][mb_strtolower($name, 'UTF-8')] = $canonicalDomain;
            }
        }
    }
    return $directory;
}

function websiteSearchDomain(string $query): ?string
{
    $query = trim($query);
    $domain = normalizeWebsiteHost($query) ?? chatDirectory()['aliases'][mb_strtolower($query, 'UTF-8')] ?? null;
    if ($domain !== null) {
        return $domain;
    }

    // Een losse domeinvermelding in een zoekzin identificeert de website niet.
    if (preg_match('/[\s\\\\]/u', $query) || !preg_match('~\Ahttps?://~i', $query)) {
        return null;
    }
    $url = parse_url($query);
    if ($url === false || !isset($url['host']) || isset($url['user']) || isset($url['pass'])) {
        return null;
    }
    return normalizeWebsiteHost($url['host']);
}

function capabilityClauses(?string $description): array
{
    $text = html_entity_decode(strip_tags($description ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/[\p{Z}\t]+/u', ' ', mb_strtolower($text, 'UTF-8')) ?? '';
    return preg_split('/[.!?;,\r\n•]+|\b(?:maar|but|however)\b/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

function appDescriptionSuggestsChat(?string $description): bool
{
    $people = '(?:friends?|users?|players?|members?|followers?|contacts?|teammates?|matches|each other|people|strangers|vriend(?:en|innen)?|gebruikers|spelers|leden|volgers|contacten|teamgenoten|elkaar|mensen|onbekenden|kopers|verkopers|buyers|sellers)';
    $channel = '(?:(?:video|spraak|voice|text|tekst|groeps?|group|priv[eé]|private|live)[ -]?)?chat(?:s|ten|ting|rooms?|groepen|functie)?|messag(?:e|es|ing)|(?:priv[eé][ -]?)?bericht(?:en|jes?)?|dms?';
    foreach (capabilityClauses($description) as $text) {
        if (preg_match('/\b(?:chatbots?|bots?|ai|artificial intelligence|kunstmatige intelligentie|automated|automatisch|support|customer (?:service|care)|klantenservice|klantenondersteuning|helpdesk|medewerkers?|assistent|assistant|npc[s]?|virtual characters?|message notifications?|push notifications?|pushberichten|via sociale media|using the texts in)\b/u', $text)
            || preg_match('/\b(?:geen|zonder|niet|no|not|without|cannot|can[’\x27]t|disables?|disabled|block|blokkeer)\b.{0,45}\b(?:' . $channel . ')\b/u', $text)
            || preg_match('/\b(?:' . $channel . ')\b.{0,35}\b(?:unavailable|disabled|not (?:supported|available|possible)|niet (?:beschikbaar|mogelijk|ondersteund)|uitgeschakeld|ontbreekt)\b/u', $text)) {
            continue;
        }
        if (preg_match('/\b(?:direct (?:messages?|messaging)|directe berichten|priv[eé][ -]?berichten?|private (?:messages?|messaging)|instant messaging|dms|(?:group|groeps|private|priv[eé]|in-game|team|party)[ -]?chats?|chatgroepen|chatrooms?)\b/u', $text)
            || preg_match('/\b(?:chat(?:s|ten|ting)?|messaging)\s+(?:1[-: ](?:on[- ]|op[- ])?1|one.on.one|[ée]{2}n.op.[ée]{2}n)\b|\b(?:one.on.one|1.on.1|1.op.1|1:1|1-1|[ée]{2}n.op.[ée]{2}n) chats?\b/u', $text)
            || preg_match('/\b(?:' . $channel . ')\b.{0,48}\b' . $people . '\b/u', $text)
            || preg_match('/\b' . $people . '\b.{0,40}\b(?:' . $channel . ')\b/u', $text)
            || preg_match('/\b(?:exchange messages|send (?:a )?dm|berichten uitwisselen|stuur (?:een )?dm)\b/u', $text)) {
            return true;
        }
    }
    return false;
}

function renderChatBadge(?string $appId = null, ?string $description = null, ?string $domain = null, ?string $appleChatSource = null, array $websiteChats = []): void
{
    $directory = chatDirectory();
    $evidence = $domain === null
        ? ($directory['apps'][$appId ?? ''] ?? null)
        : ($directory['domains'][normalizeWebsiteHost($domain) ?? ''] ?? null);
    $appleSource = $evidence === null && $domain === null ? webUrl($appleChatSource) : null;
    if ($evidence === null && $appleSource === null && ($domain !== null
        ? !isset($websiteChats[normalizeWebsiteHost($domain) ?? ''])
        : !appDescriptionSuggestsChat($description))) {
        return;
    }

    $label = match (true) {
        $appleSource !== null => 'App Store vermeldt berichten en chatten. Dit kan ook openbare interactie zijn.',
        $evidence === null && $domain !== null => 'Mogelijke chat tussen gebruikers volgens de website',
        $evidence === null => 'Mogelijke chat tussen gebruikers volgens de appbeschrijving',
        $evidence['live'] => 'Livechat bij streams. Bekijk de bron.',
        default => 'Chat tussen gebruikers bevestigd. Bekijk de bron.',
    };
    $svg = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor"'
        . ' stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" aria-hidden="true" focusable="false">'
        . '<path d="M20 11.5a7.5 7.5 0 0 1-7.5 7.5H6l-3 2v-5.5A7.5 7.5 0 1 1 20 11.5Z"></path>'
        . '<path d="M8 11.5h.01M12 11.5h.01M16 11.5h.01"></path></svg>';
    $text = ' title="' . h($label) . '" aria-label="' . h($label) . '"';
    if ($appleSource !== null) {
        echo '<a class="chat-capability chat-possible" href="' . h($appleSource) . '"' . $text
            . ' target="_blank" rel="noopener noreferrer">' . $svg . '<span aria-hidden="true">?</span></a>';
    } elseif ($evidence === null) {
        echo '<span class="chat-capability chat-possible" role="img"' . $text . '>'
            . $svg . '<span aria-hidden="true">?</span></span>';
    } else {
        echo '<a class="chat-capability" href="' . h($evidence['source']) . '"' . $text
            . ' target="_blank" rel="noopener noreferrer">' . $svg . '</a>';
    }
}

function appDescriptionSuggestsLogin(?string $description): bool
{
    $login = 'log[ -]?in|sign[ -]?(?:in|up)|inloggen|inlogt|inlogpagina|aanmelden|registreren(?=\s*(?:$|[—:!]|met\b|en\b|bij\b|voor\b|via\b))|log (?:je |u |nu |veilig |direct |eenvoudig )*in|meld (?:je|u) (?:nu |gratis )?aan|registreer (?:je|u)(?=\s*(?:$|gratis\b|nu\b|met\b|voor\b|bij\b|via\b|als\b|en\b))';
    $account = 'account|registration|registratie|' . $login;
    foreach (capabilityClauses($description) as $text) {
        if (preg_match('/\b(?:geen|zonder|niet|no|without|never|skip|cannot|do not need to)\s+(?:(?:een|nieuw|an?|new|need to|te|verplichte?|required|any|having to) )*(?:' . $account . ')\b/u', $text)
            || preg_match('/\b(?:' . $account . ')\s+(?:(?:is|are) )?(?:not required|not necessary|not needed|niet nodig|niet vereist|niet verplicht|niet mogelijk|niet beschikbaar)\b/u', $text)
            || preg_match('/\b(?:newsletter|nieuwsbrief|mailing list|wachtlijst|waitlist|webinar|evenement|event|workshop|wedstrijd|cursus|les|register (?:a |your )?(?:device|product)|meld (?:je|u) aan voor (?:updates|meldingen|pushberichten|notificaties))\b/u', $text)) {
            continue;
        }
        if (preg_match('/\b(?:' . $login . '|registratie vereist|aan te melden bij|in te loggen|account aan te maken)\b/u', $text)
            || preg_match('/\b(?:maak (?:eenvoudig |nu |gratis )?(?:een|je|jouw|uw) (?:gratis |persoonlijk |nieuw )?account|account (?:aanmaken|maken|vereist|nodig|required)|toegang tot (?:je|jouw|uw) (?:persoonlijke )?account)\b/u', $text)
            || preg_match('/\b(?:(?:create|set up|open) (?:an? |your )?(?:free |new |personal )?account|register (?:for|with|an account|now)|access your account|continue with (?:google|apple|facebook|email)|(?:ga verder|doorgaan) met (?:google|apple|facebook|e-?mail))\b/u', $text)) {
            return true;
        }
    }
    return false;
}

function renderLoginBadge(?string $description = null, ?string $domain = null, array $websiteLogins = []): void
{
    if ($domain !== null) {
        if (!isset($websiteLogins[normalizeWebsiteHost($domain) ?? ''])) {
            return;
        }
        $label = 'De website toont aanwijzingen voor inloggen of registreren';
    } elseif (appDescriptionSuggestsLogin($description)) {
        $label = 'Appbeschrijving vermeldt registreren of inloggen';
    } else {
        return;
    }

    $svg = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor"'
        . ' stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" aria-hidden="true" focusable="false">'
        . '<circle cx="9" cy="7" r="4"></circle>'
        . '<path d="M2 21v-2a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v2M19 6v6m-3-3h6"></path></svg>';
    echo '<span class="login-capability" role="img" title="' . h($label) . '"'
        . ' aria-label="' . h($label) . '">' . $svg . '</span>';
}

function webUrl(?string $url): ?string
{
    if ($url === null || !filter_var($url, FILTER_VALIDATE_URL)) {
        return null;
    }
    return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
        ? $url : null;
}

function dutchDate(string $utc, bool $withTime = true): string
{
    $months = [1 => 'jan', 'feb', 'mrt', 'apr', 'mei', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
    $date = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('Europe/Amsterdam'));
    $label = $date->format('j') . ' ' . $months[(int) $date->format('n')] . ' ' . $date->format('Y');
    return $withTime ? $label . ', ' . $date->format('H:i') : $label;
}
