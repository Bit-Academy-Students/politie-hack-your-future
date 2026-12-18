<?php
declare(strict_types=1);

// Only for the importer's fixed HTTPS sources. Website discovery uses separate address checks.
final class TrendDownloadError extends RuntimeException {}


function downloadTrendSource(string $url, array $options, ?int $limit = null): string
{
    $missing = array_filter(
        ['curl_init', 'curl_setopt_array', 'curl_exec', 'curl_getinfo', 'curl_errno', 'curl_error'],
        static fn(string $fn): bool => !function_exists($fn)
    );

    $streams = (bool) ini_get('allow_url_fopen')
        && function_exists('stream_context_create')
        && function_exists('file_get_contents')
        && function_exists('stream_get_wrappers')
        && in_array('https', stream_get_wrappers(), true);

    if (!$missing) {
        try {
            return downloadTrendCurl($url, $options, $limit);
        } catch (TrendDownloadError $error) {
            // Only retry transport-related failures, not HTTP rejections or timeouts.
            if (!$streams || !in_array($error->getCode(), [-60, -77, -2], true)) {
                throw $error;
            }
        } catch (Error $error) {
            if (!$streams) {
                error_log('Trendimport cURL: ' . $error->getMessage());
            } else {
                error_log('Trendimport cURL: ' . $error->getMessage());
            }
        }
    }

    if ($streams) {
        $context = stream_context_create(['http' => $options]);
        $host = parse_url($url, PHP_URL_HOST);

        error_clear_last();
        $body = @file_get_contents($url, false, $context, 0, $limit);

        if ($body !== false) {
            return $body;
        }

        $reason = error_get_last()['message'] ?? 'HTTPS request failed';
        throw new TrendDownloadError("$host: $reason", 0);
    }

    // Final fallback: HTTPS over a verified TLS socket.
    return downloadTrendSocket($url, $options, $limit);
}

function downloadTrendSocket(string $url, array $options, ?int $limit): string
{
    $timeout = max(1, (int) ($options['timeout'] ?? 15));
    $maxRedirects = 3;

    for ($redirect = 0; $redirect <= $maxRedirects; $redirect++) {
        $parts = parse_url($url);

        if (
            !is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host'])
        ) {
            throw new TrendDownloadError('Invalid HTTPS source URL', -1);
        }

        $host = $parts['host'];
        $port = (int) ($parts['port'] ?? 443);
        $path = $parts['path'] ?? '/';

        if (isset($parts['query'])) {
            $path .= '?' . $parts['query'];
        }

        $sslContext = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $host,
                'SNI_enabled' => true,
            ],
        ]);

        $errno = 0;
        $errstr = '';

        $socket = @stream_socket_client(
            "tls://{$host}:{$port}",
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $sslContext
        );

        if ($socket === false) {
            throw new TrendDownloadError(
                "$host TLS connection failed: $errstr",
                -60
            );
        }

        stream_set_timeout($socket, $timeout);

        $method = strtoupper((string) ($options['method'] ?? 'GET'));
        $headers = [];

        $rawHeaders = $options['header'] ?? '';
        if (is_string($rawHeaders)) {
            $rawHeaders = preg_split('/\r\n|\n|\r/', trim($rawHeaders));
        }

        foreach ((array) $rawHeaders as $header) {
            if (!is_string($header) || !str_contains($header, ':')) {
                continue;
            }

            [$name, $value] = explode(':', $header, 2);
            $headers[trim($name)] = trim($value);
        }

        // Avoid compressed responses: this fallback does not need a decompressor.
        $headers['Host'] = $host . ($port !== 443 ? ':' . $port : '');
        $headers['Connection'] = 'close';
        $headers['Accept-Encoding'] = 'identity';

        $body = $options['content'] ?? null;
        if ($body !== null) {
            $body = (string) $body;
            $headers['Content-Length'] = (string) strlen($body);
        }

        $request = $method . ' ' . $path . " HTTP/1.1\r\n";

        foreach ($headers as $name => $value) {
            // Prevent header injection.
            if (preg_match('/[\r\n]/', (string) $name . (string) $value)) {
                fclose($socket);
                throw new TrendDownloadError('Invalid HTTP header', -1);
            }

            $request .= $name . ': ' . $value . "\r\n";
        }

        $request .= "\r\n";

        if ($body !== null) {
            $request .= $body;
        }

        $written = 0;
        $requestLength = strlen($request);

        while ($written < $requestLength) {
            $count = @fwrite($socket, substr($request, $written));

            if ($count === false || $count === 0) {
                fclose($socket);
                throw new TrendDownloadError("$host: HTTP request write failed", -2);
            }

            $written += $count;
        }

        $response = stream_get_contents($socket);
        $meta = stream_get_meta_data($socket);
        fclose($socket);

        if ($response === false || !empty($meta['timed_out'])) {
            throw new TrendDownloadError("$host: HTTPS response timed out", -28);
        }

        $headerEnd = strpos($response, "\r\n\r\n");
        if ($headerEnd === false) {
            throw new TrendDownloadError("$host: Invalid HTTP response", 0);
        }

        $headerText = substr($response, 0, $headerEnd);
        $responseBody = substr($response, $headerEnd + 4);

        $headerLines = explode("\r\n", $headerText);
        $statusLine = array_shift($headerLines) ?? '';

        if (!preg_match('~^HTTP/\d(?:\.\d)?\s+(\d{3})~', $statusLine, $match)) {
            throw new TrendDownloadError("$host: Invalid HTTP status", 0);
        }

        $status = (int) $match[1];
        $responseHeaders = [];

        foreach ($headerLines as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }
        }

        // Follow HTTPS redirects only.
        if (in_array($status, [301, 302, 303, 307, 308], true)) {
            $location = $responseHeaders['location'] ?? '';

            if ($location === '' || $redirect === $maxRedirects) {
                throw new TrendDownloadError("$host returned HTTP $status", $status);
            }

            if (str_starts_with($location, '/')) {
                $url = 'https://' . $host
                    . ($port !== 443 ? ':' . $port : '')
                    . $location;
            } elseif (str_starts_with($location, 'https://')) {
                $url = $location;
            } else {
                throw new TrendDownloadError('Unsupported redirect URL', $status);
            }

            continue;
        }

        if ($status < 200 || $status >= 300) {
            throw new TrendDownloadError("$host returned HTTP $status", $status);
        }

        // Decode HTTP chunked transfer encoding.
        if (
            strtolower($responseHeaders['transfer-encoding'] ?? '')
            === 'chunked'
        ) {
            $decoded = '';
            $offset = 0;
            $length = strlen($responseBody);

            while ($offset < $length) {
                $lineEnd = strpos($responseBody, "\r\n", $offset);
                if ($lineEnd === false) {
                    throw new TrendDownloadError("$host: Invalid chunked response", 0);
                }

                $chunkLine = substr($responseBody, $offset, $lineEnd - $offset);
                $chunkSize = hexdec(explode(';', $chunkLine, 2)[0]);

                $offset = $lineEnd + 2;

                if ($chunkSize === 0) {
                    break;
                }

                if ($offset + $chunkSize > $length) {
                    throw new TrendDownloadError("$host: Incomplete HTTP response", 0);
                }

                $decoded .= substr($responseBody, $offset, $chunkSize);
                $offset += $chunkSize + 2;
            }

            $responseBody = $decoded;
        }

        return $limit === null
            ? $responseBody
            : substr($responseBody, 0, $limit);
    }

    throw new TrendDownloadError('Too many HTTPS redirects', 0);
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
