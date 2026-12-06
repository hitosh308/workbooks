#!/usr/bin/php -q
<?php
require_once dirname(__DIR__) . '/config/environment.php';
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Application;
use App\Console\RestoreDrainCommandRunner;

// Build the runner with an application and root executable name.
$runner = new RestoreDrainCommandRunner(new Application(dirname(__DIR__) . '/config'), 'cake');
exit($runner->run($argv));
