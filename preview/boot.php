<?php
use Drupal\Core\DrupalKernel;
use Symfony\Component\HttpFoundation\Request;
chdir('/opt/drupal/web');
$loader = require 'autoload.php';
$request = Request::create('http://localhost/');
$kernel = DrupalKernel::createFromRequest($request, $loader, 'prod');
$kernel->boot();
$kernel->preHandle($request);
