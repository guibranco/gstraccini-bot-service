<?php

chdir(__DIR__.'/../');
require_once "config/config.php";

use GuiBranco\GStracciniBot\Handlers\WorkflowRunsHandler;
use GuiBranco\GStracciniBot\Library\ProcessingManager;
use GuiBranco\Pancake\GUIDv4;
use GuiBranco\Pancake\HealthChecks;

// Set by config/config.php.
global $healthChecksIoWorkflowRuns, $logger, $logStream;

$handler = new WorkflowRunsHandler();
$healthCheck = new HealthChecks($healthChecksIoWorkflowRuns, GUIDv4::random());
$processor = new ProcessingManager("workflow_runs", $healthCheck, $logger, $logStream);
$processor->run([$handler, "handleItem"], 60);
