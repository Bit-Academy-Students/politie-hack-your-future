<?php

var_dump([
    'allow_url_fopen' => ini_get('allow_url_fopen'),
    'sockets' => extension_loaded('sockets'),
    'openssl' => extension_loaded('openssl'),
    'stream_socket_client' => function_exists('stream_socket_client'),
    'curl_exec' => function_exists('curl_exec'),
]);