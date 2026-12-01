<?php

declare(strict_types=1);

use FluxImporter\Tests\GlobalState;

require_once __DIR__ . '/wp-functions.php';
require_once __DIR__ . '/wp-classes.php';
require_once __DIR__ . '/wp-cli.php';
require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/vendor-prefixed/autoload.php';

GlobalState::capture();
