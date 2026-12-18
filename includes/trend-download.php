<?php
declare(strict_types=1);

// Only for the importer's fixed HTTPS sources. Website discovery uses separate address checks.
final class TrendDownloadError extends RuntimeException {}

function downloadTrendSource(string $url, array $options, ?int $limit = null): string
{
    // Shared hosting can disable individual functions even when the extension is loaded.
    $missing = array_filter(
        ['curl_init', 'curl_setopt_array', 'curl_exec', 'curl_getinfo', 'curl_errno', 'curl_error'],
        static fn(string $fn): bool => !function_exists($fn)
    );
    $streams = ini_get('allow_url_fopen') && function_exists('stream_context_create')
        && function_exists('file_get_contents') && function_exists('stream_get_wrappers')
        && in_array('https', stream_get_wrappers(), true);
    if (!$missing) {
        try {
            return downloadTrendCurl($url, $options, $limit);
        } catch (TrendDownloadError $error) {
            // Never resend an HTTP rejection, rate limit or timed-out request.
            if (!$streams || !in_array($error->getCode(), [-60, -77, -2], true)) {
                throw $error;
            }
        } catch (Error $error) {
            if (!$streams) {
                throw $error;
            }
            error_log('Trendimport cURL: ' . $error->getMessage());
        }
    }
    if (!$streams) {
        $reason = !function_exists('curl_init') ? 'cURL' : reset($missing);
        throw new TrendDownloadError("HTTPS streams unavailable, missing $reason", -1);
    }

    $context = stream_context_create(['http' => $options]);
    $host = parse_url($url, PHP_URL_HOST);
    error_clear_last();
    $body = @file_get_contents($url, false, $context, 0, $limit);
    if ($body === false) {
        $reason = error_get_last()['message'] ?? 'HTTPS request failed';
        $code = preg_match('~HTTP/\S+ (\d{3})~', $reason, $match) ? (int) $match[1] : 0;
        throw new TrendDownloadError("$host " . substr($reason, strrpos($reason, '): ') ?: 0, 240), $code);
    }
    return $body;
}

function downloadTrendCurl(string $url, array $options, ?int $limit): string
{
    $host = parse_url($url, PHP_URL_HOST);
    $curl = curl_init($url);
    if (!$curl) {
        throw new TrendDownloadError('cURL initialization failed', -2);
    }
    $settings = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => min(5, $options['timeout']),
        CURLOPT_TIMEOUT => $options['timeout'],
        CURLOPT_HTTPHEADER => explode("\r\n", trim($options['header'])),
        CURLOPT_ENCODING => '',
        CURLOPT_FOLLOWLOCATION => (bool) ($options['follow_location'] ?? true),
        CURLOPT_MAXREDIRS => 3,
    ] + (defined('CURLOPT_PROTOCOLS_STR') && defined('CURLOPT_REDIR_PROTOCOLS_STR') ? [
        CURLOPT_PROTOCOLS_STR => 'https',
        CURLOPT_REDIR_PROTOCOLS_STR => 'https',
    ] : [
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA') && !ini_get('curl.cainfo')) {
        $settings[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
    }
    if (!curl_setopt_array($curl, $settings)) {
        throw new TrendDownloadError('cURL configuration failed', -2);
    }
    $body = curl_exec($curl);
    if ($body === false) {
        throw new TrendDownloadError("$host cURL: " . curl_error($curl), -curl_errno($curl));
    }
    $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    if ($status < 200 || $status >= 300) {
        throw new TrendDownloadError("$host returned HTTP $status", $status);
    }
    return $limit === null ? $body : substr($body, 0, $limit);
}

function importFailureMessage(Throwable $error): string
{
    if ($error instanceof TrendDownloadError) {
        return match ($error->getCode()) {
            -1 => 'De hosting biedt geen werkende HTTPS-methode. Laat de beheerder cURL met curl_exec of PHP-streams met allow_url_fopen inschakelen.',
            -2 => 'De server kon cURL niet instellen. Controleer de cURL-configuratie.',
            -60, -77 => 'De server kon het HTTPS-certificaat niet controleren. Controleer de certificaatinstellingen van PHP.',
            -6 => 'De server kon de domeinnaam van de bron niet vinden.',
            -28 => 'De bron reageerde niet op tijd. Probeer het later opnieuw.',
            429 => 'De bron ontvangt te veel verzoeken. Probeer het later opnieuw.',
            401, 403 => 'De bron weigert toegang vanaf deze server.',
            default => 'De server kon de bron niet ophalen. Controleer de uitgaande HTTPS-verbinding.',
        };
    }
    if ($error instanceof PDOException) {
        return match ($error->errorInfo[1] ?? null) {
            5, 6 => 'De database is bezig. Probeer het zo opnieuw.',
            8, 14 => 'Controleer de schrijfrechten van de database en de bijbehorende map.',
            13 => 'De server heeft onvoldoende opslagruimte.',
            default => 'Opslaan in de database is mislukt. Controleer het serverlogboek.',
        };
    }
    if ($error instanceof Error) {
        if (preg_match('/^Call to undefined function ([a-z0-9_]+)\(\)/i', $error->getMessage(), $match)) {
            return 'De PHP-functie ' . $match[1] . '() ontbreekt of is uitgeschakeld.';
        }
        if (preg_match('/^Undefined constant "(CURL[A-Z0-9_]+)"/', $error->getMessage(), $match)) {
            return 'De cURL-installatie mist ' . $match[1] . '.';
        }
        return 'PHP-fout bij de import. Code ' . get_class($error) . '-' . $error->getLine() . '.';
    }
    return 'De gegevens van de bron konden niet worden verwerkt. Controleer het serverlogboek.';
}
