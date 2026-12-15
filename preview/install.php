<?php
chdir('/opt/drupal/web');
$loader = require 'autoload.php';
$path = 'sites/default/settings.php';
if (is_file($path) && str_contains(file_get_contents($path), '/* slotledger-ready */')) {
  exit(0);
}
if (!is_file($path)) {
  copy('sites/default/default.settings.php', $path);
}
require_once 'core/includes/install.core.inc';
$pg = 'Drupal\pgsql\Driver\Database\pgsql';
$password = getenv('SITE_PASS');
install_drupal($loader, [
  'interactive' => FALSE,
  'site_path' => 'sites/default',
  'parameters' => ['profile' => 'minimal', 'langcode' => 'en'],
  'forms' => [
    'install_settings_form' => [
      'driver' => $pg,
      $pg => [
        'database' => 'slots',
        'username' => 'slots',
        'password' => getenv('DB_PASS'),
        'host' => 'db',
        'port' => '5432',
      ],
    ],
    'install_configure_form' => [
      'site_name' => 'Studio Nord',
      'site_mail' => 'office@example.org',
      'account' => [
        'name' => 'director',
        'mail' => 'director@example.org',
        'pass' => ['pass1' => $password, 'pass2' => $password],
      ],
      'enable_update_status_module' => NULL,
      'enable_update_status_emails' => NULL,
    ],
  ],
]);
file_put_contents($path, <<<'CONFIG'

/* slotledger-ready */
$settings['trusted_host_patterns'] = ['^127\.0\.0\.1$', '^localhost$'];
$settings['hash_salt'] = getenv('HASH_SALT');
$config['system.performance']['css']['preprocess'] = FALSE;
$config['system.performance']['js']['preprocess'] = FALSE;
$config['user.settings']['register'] = 'admin_only';
CONFIG, FILE_APPEND);
chown('sites/default/files', 'www-data');
