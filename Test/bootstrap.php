<?php
declare(strict_types=1);

use Composer\Autoload\ClassLoader;

/** @var ClassLoader $loader */
$loader = require getcwd() . '/vendor/autoload.php';
$loader->addPsr4('KramKit\\EuProductSafetyFeed\\', dirname(__DIR__));
$modules = dirname(__DIR__, 2);
$loader->addPsr4('KramKit\\EuProductSafety\\', [$modules . '/KramKit_EuProductSafety', $modules . '/EuProductSafety']);
$loader->addPsr4('KramKit\\ProductFeed\\', [$modules . '/KramKit_ProductFeed', $modules . '/ProductFeed']);
require_once getcwd() . '/vendor/magento/framework/Phrase/__.php';
