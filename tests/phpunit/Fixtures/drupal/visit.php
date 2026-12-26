<?php

/**
 * @file
 * Prints the page of the test article. Run it with "drush php:script".
 */

declare(strict_types=1);

use Symfony\Component\HttpFoundation\Request;

$response = \Drupal::service('http_kernel')->handle(Request::create('/node/1'));

print 'Status: ' . $response->getStatusCode() . PHP_EOL . $response->getContent();
