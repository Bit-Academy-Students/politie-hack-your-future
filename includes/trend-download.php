<?php
declare(strict_types=1);

// Only for the importer's fixed HTTPS sources. Website discovery uses separate address checks.
final class TrendDownloadError extends RuntimeException {}

function downloadTrendSource(string $url, $context, ?int $limit = null): string
{
    $host = parse_url($url, PHP_URL_HOST);
    $options = stream_context_get_options($context)['http'];
    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA') && !ini_get('curl.cainfo')) {
            curl_setopt($curl, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(5, $options['timeout']),
            CURLOPT_TIMEOUT => $options['timeout'],
            CURLOPT_HTTPHEADER => explode("\r\n", trim($options['header'])),
            CURLOPT_ENCODING => '',
            CURLOPT_FOLLOWLOCATION => (bool) ($options['follow_location'] ?? true),
            CURLOPT_MAXREDIRS => 3,
        ] + (defined('CURLOPT_PROTOCOLS_STR') ? [
            CURLOPT_PROTOCOLS_STR => 'https',
            CURLOPT_REDIR_PROTOCOLS_STR => 'https',
        ] : [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        ]));
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($body !== false && $status >= 200 && $status < 300) {
            return $limit === null ? $body : substr($body, 0, $limit);
        }
        if ($body !== false) {
            throw new TrendDownloadError("$host returned HTTP $status", $status);
        }
        $failure = "$host cURL " . curl_errno($curl) . ': ' . curl_error($curl);
        // Some installations have a working system trust store only for PHP streams.
        if (curl_errno($curl) !== 60 || !ini_get('allow_url_fopen')) {
            throw new TrendDownloadError($failure, -curl_errno($curl));
        }
    }

    if (!ini_get('allow_url_fopen') || !in_array('https', stream_get_wrappers(), true)) {
        throw new TrendDownloadError('No HTTPS transport available', -1);
    }
    error_clear_last();
    $body = @file_get_contents($url, false, $context, 0, $limit);
    if ($body === false) {
        $reason = error_get_last()['message'] ?? 'HTTPS request failed';
        $code = preg_match('~HTTP/\S+ (\d{3})~', $reason, $match) ? (int) $match[1] : 0;
        throw new TrendDownloadError("$host " . substr($reason, strrpos($reason, '): ') ?: 0, 240), $code);
    }
    return $body;
}

function importFailureMessage(Throwable $error): string
{
    if ($error instanceof TrendDownloadError) {
        return match ($error->getCode()) {
            -1 => 'De server heeft cURL of HTTPS via allow_url_fopen nodig.',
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
        return 'Controleer de PHP-modules en het serverlogboek.';
    }
    return 'De gegevens van de bron konden niet worden verwerkt. Controleer het serverlogboek.';
}
