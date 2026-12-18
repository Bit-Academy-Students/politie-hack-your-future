<?php

declare(strict_types=1);

require_once __DIR__ . '/herkomst.php';
require_once __DIR__ . '/leeftijden.php';
require_once __DIR__ . '/includes/dashboard_helpers.php';

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$importDashboardUrl = dashboardUrl($comparisonWindow, $socialOnly, $olderOnly, $appRankLimit);
session_start(['use_strict_mode' => 1, 'cookie_httponly' => 1, 'cookie_samesite' => 'Lax']);
$importToken = $_SESSION['import_token'] ??= bin2hex(random_bytes(32));

if ($requestMethod === 'POST' && ($_POST['action'] ?? null) === 'import-trends') {
    $submittedToken = $_POST['import_token'] ?? null;
    if (!is_string($submittedToken) || !hash_equals($importToken, $submittedToken)) {
        http_response_code(403);
        exit('Vernieuw de dashboardpagina en probeer het opnieuw.');
    }

    $_SESSION['import_token'] = bin2hex(random_bytes(32));
    require_once __DIR__ . '/import.php';
    if (function_exists('set_time_limit')) {
        set_time_limit(180);
    }

    $importStatus = [];
    try {
        foreach (importTrends($databasePath) as $import => $result) {
            if ($result['error'] !== null) {
                error_log($import . ': ' . $result['error']);
                $importStatus[] = $result['source'] . ' kon niet worden bijgewerkt. ' . $result['hint'];
            } else {
                $count = $result['count'];
                $importStatus[] = $result['source'] . ' bijgewerkt (' . $count
                    . ($count === 1 ? ' resultaat).' : ' resultaten).');
            }
        }
    } catch (Throwable $error) {
        error_log('Trendimport: ' . $error->getMessage());
        $importStatus[] = 'Bijwerken mislukt. Controleer de database en het serverlogboek.';
    }

    $_SESSION['import_status'] = $importStatus;
    session_write_close();
    header('Location: ' . $importDashboardUrl, true, 303);
    exit;
}
$importStatus = $_SESSION['import_status'] ?? [];
unset($_SESSION['import_status']);
session_write_close();

require __DIR__ . '/includes/dashboard_data.php';
require __DIR__ . '/views/dashboard.php';
