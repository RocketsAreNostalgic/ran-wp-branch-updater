<?php
/**
 * PHPUnit bootstrap loading the Composer autoloader for unit tests.
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/updater-support-fread-spy.php';
