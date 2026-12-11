<?php

// Plain test runner: php tests/php/run.php
// Everything happens in temporary local folders. No server is contacted.

declare(strict_types=1);

namespace CpanelKit\Tests;

require __DIR__ . '/helpers.php';
require __DIR__ . '/deploy.test.php';
require __DIR__ . '/drill.test.php';

exit(run());
