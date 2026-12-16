<?php
declare(strict_types=1);

// English and Dutch region names from Intl.DisplayNames (CLDR), plus Apple variants.
function providerCountry(string $line, bool $exact = false): ?string
{
    static $names;
    if ($names === null) {
        $names = json_decode(file_get_contents(__DIR__ . '/countries.json'), true, flags: JSON_THROW_ON_ERROR);
        $names += array_combine(array_values($names), array_values($names));
        $names += [
            'Hongkong' => 'Hongkong', 'Hong Kong' => 'Hongkong', 'Turkey' => 'Turkije',
            'Korea, Republic of' => 'Zuid-Korea', 'Verenigde Staten van Amerika' => 'Verenigde Staten',
            'United States of America' => 'Verenigde Staten', 'Macao' => 'Macau', 'Macau' => 'Macau',
        ];
        uksort($names, static fn($a, $b) => strlen($b) <=> strlen($a));
    }
    $line = trim(preg_replace('/\s+/u', ' ', $line) ?? '');
    foreach ($names as $suffix => $country) {
        if ($line === $suffix || (!$exact && str_ends_with($line, ' ' . $suffix))) {
            return $country;
        }
    }
    return null;
}

function appStoreProviderCountry(string $html): ?string
{
    $document = new DOMDocument();
    if (trim($html) === '' || !$document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        return null;
    }
    $xpath = new DOMXPath($document);
    $address = $xpath->query(
        "//dt[normalize-space(.)='Provider' or normalize-space(.)='Aanbieder' or normalize-space(.)='Seller']"
        . "/following-sibling::dd[1]//li[strong[normalize-space(.)='Adres' or normalize-space(.)='Address']]"
    )->item(0);
    if (!$address) {
        return null;
    }
    $lines = preg_split('~<br\s*/?>~i', $document->saveHTML($address));
    if (count($lines) < 3) {
        return null;
    }
    $cleanLine = static fn(string $line): string => trim(html_entity_decode(strip_tags($line), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    // Apple can also format addresses from the largest region to the smallest.
    $last = providerCountry($cleanLine(end($lines)));
    if ($last !== null) {
        return $last;
    }
    return providerCountry($cleanLine($lines[1]), exact: true);
}

function storeProviderCountry(PDO $db, string $appId, ?string $developerUrl, string $url, ?string $country): void
{
    $db->prepare(
        'INSERT INTO app_store_origins (app_id, developer_url, source_url, country, checked_at)
         VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)
         ON CONFLICT(app_id) DO UPDATE SET developer_url = excluded.developer_url,
         source_url = excluded.source_url, country = excluded.country, checked_at = excluded.checked_at'
    )->execute([$appId, $developerUrl, $url, $country]);
}
