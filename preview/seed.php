<?php
require __DIR__ . '/boot.php';
\Drupal::service('module_installer')->install(['slotledger']);
drupal_flush_all_caches();
$p = \Drupal::service('slotledger.planner');
if (!$p->artists()) {
  date_default_timezone_set('America/Toronto');
  foreach (['Anaïs Leduc' => 'Cinéma', 'Félix Roy' => 'Radio', 'Maya Desrosiers' => 'Télévision', 'Samuel Bouchard' => 'Théâtre'] as $name => $role) {
    $a = $p->add($name, $role, 'America/Toronto');
    foreach (['Studio Laurent' => [1,9,11], 'Les Échos' => [1,13,15], 'Projection Nord' => [2,10,13], 'Radio Plateau' => [4,14,16], 'Atelier du canal' => [6,11,14]] as $title => [$offset,$start,$end]) {
      $date = date('Y-m-d', strtotime("+$offset days"));
      $id = $p->hold($a, 1, $title, sprintf('%sT%02d:00',$date,$start), sprintf('%sT%02d:00',$date,$end), bin2hex(random_bytes(12)));
      $p->transition($id, 1, TRUE, 'confirmed');
    }
  }
}
echo "Schedule ready.\n";
