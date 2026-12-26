<?php

/**
 * @file
 * Prints the page of the test article, the status of the pages that use the keys
 * of the site, and the length of the private key. Run it with "drush php:script".
 */

declare(strict_types=1);

use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;

$response = \Drupal::service('http_kernel')->handle(Request::create('/node/1'));

print 'Status: ' . $response->getStatusCode() . PHP_EOL . $response->getContent();

\Drupal::currentUser()->setAccount(User::load(1));
$response = \Drupal::service('http_kernel')->handle(Request::create('/admin/config/system/cron'));
$cron_url = '/cron/' . \Drupal::state()->get('system.cron_key');

print PHP_EOL . 'Status report: ' . \Drupal::service('http_kernel')->handle(Request::create('/admin/reports/status'))->getStatusCode();
print PHP_EOL . 'Cron page: ' . $response->getStatusCode();
print PHP_EOL . 'Link to cron: ' . (str_contains((string) $response->getContent(), $cron_url) ? 'yes' : 'no');
print PHP_EOL . 'Cron: ' . \Drupal::service('http_kernel')->handle(Request::create($cron_url))->getStatusCode();
print PHP_EOL . 'Private key: ' . strlen(\Drupal::service('private_key')->get()) . PHP_EOL;
