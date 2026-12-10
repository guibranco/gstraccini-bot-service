<?php

// Health check endpoint: the body stays "Healthy" for existing monitors,
// the deployed version (written to version.txt by the deploy workflow) goes in X-App-Version.
$version     = "dev";
$versionFile = __DIR__."/version.txt";
if (is_readable($versionFile) === true) {
    $contents = file_get_contents($versionFile);
    if ($contents !== false) {
        $sanitized = preg_replace("/[^0-9A-Za-z.+\-]/", "", trim($contents));
        if ($sanitized !== null && $sanitized !== "") {
            $version = $sanitized;
        }
    }
}

header("Content-Type: text/plain");
header("X-App-Version: ".$version);
http_response_code(200);
echo "Healthy";
