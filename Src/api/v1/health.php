<?php

// Health check endpoint: the body stays "Healthy" for existing monitors,
// the deployed version (written to version.txt by the deploy workflow) goes in X-App-Version.
$versionFile = __DIR__ . '/version.txt';
$version = file_exists($versionFile) ? trim(file_get_contents($versionFile)) : 'dev';

header('Content-Type: text/plain');
header('X-App-Version: ' . preg_replace('/[^0-9A-Za-z.+\-]/', '', $version));
header('Access-Control-Expose-Headers: X-App-Version');
http_response_code(200);
echo 'Healthy';
