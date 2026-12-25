<?php

/**
 * @file
 * Settings of the test site.
 *
 * The connection comes from variables, so the password is not in any file.
 */

declare(strict_types=1);

$databases['default']['default'] = [
  'driver' => 'mysql',
  'namespace' => 'Drupal\\mysql\\Driver\\Database\\mysql',
  'autoload' => 'core/modules/mysql/src/Driver/Database/mysql/',
  'host' => getenv('TEST_SITE_DB_HOST'),
  'port' => getenv('TEST_SITE_DB_PORT'),
  'database' => getenv('TEST_SITE_DB_DATABASE'),
  'username' => getenv('TEST_SITE_DB_USER'),
  'password' => getenv('TEST_SITE_DB_PASSWORD'),
  'prefix' => '',
];

$settings['hash_salt'] = 'sanitizer-test-site';
$settings['config_sync_directory'] = 'sites/default/files/sync';
$settings['skip_permissions_hardening'] = TRUE;
