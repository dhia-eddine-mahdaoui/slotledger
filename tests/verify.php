<?php

declare(strict_types=1);

use Drupal\slotledger\Service\Planner;

require '/private/boot.php';
$p = \Drupal::service('slotledger.planner');
$db = \Drupal::database();
function expect(bool $ok, string $message): void {
  if (!$ok) {
    throw new RuntimeException($message);
  }
}
function rejects(string $reason, callable $action): void {
  try {
    $action();
  }
  catch (DomainException $e) {
    expect($e->getMessage() === $reason, 'Unexpected rejection ' . $e->getMessage());
    return;
  }
  throw new RuntimeException("Expected $reason.");
}
$zone = 'America/Toronto';
$day = date('Y-m-d', strtotime('+60 days'));
if (isset($argv[1])) {
  [$file, $id, $uid, $gate] = $argv;
  file_put_contents($gate . '.' . $uid, 'ready');
  while (!is_file($gate)) {
    usleep(4000);
  }
  try {
    $p->hold((int) $id, (int) $uid, 'Race', $day . 'T10:00', $day . 'T11:00', bin2hex(random_bytes(10)));
    echo 'won';
  }
  catch (DomainException $e) {
    echo $e->getMessage();
  }
  exit;
}
$tag = bin2hex(random_bytes(7));
$id = $p->add('Test-' . $tag, '', $zone);
$gate = '/tmp/slot-' . $tag;
$jobs = [];
try {
  foreach (range(101,106) as $uid) {
    $jobs[$uid] = [proc_open(['php', '/checks/verify.php', $id, $uid, $gate], [
      0 => ['file','/dev/null','r'], 1 => ['pipe','w'], 2 => STDERR,
    ], $pipes), $pipes[1]];
  }
  for ($i = 0; count(glob($gate . '.*')) < count($jobs) && $i < 400; $i++) {
    usleep(30000);
  }
  touch($gate);
  expect($i < 400, 'Barrier timed out');
  $responses = [];
  foreach ($jobs as [$job, $stream]) {
    $responses[] = stream_get_contents($stream);
    expect(proc_close($job) === 0, 'Worker failed');
  }
  expect(count(array_keys($responses,'won')) === 1 && count(array_keys($responses,'conflict')) === 5, json_encode($responses));
  echo "6 synchronized Drupal processes. 1 hold, 5 conflicts.\n";
  $key = bin2hex(random_bytes(10));
  $make = fn() => $p->hold($id, 12, 'Adjacent', $day . 'T11:00', $day . 'T12:00', $key);
  $held = $make();
  expect($held === $make(), 'Replay duplicated hold');
  rejects('duplicate', fn() => $p->hold($id,12,'Changed',$day.'T11:00',$day.'T12:00',$key));
  rejects('access', fn() => $p->transition($held,99,FALSE,'confirmed'));
  $p->transition($held,12,FALSE,'confirmed');
  rejects('conflict', fn() => $p->hold($id,12,'Overlap',$day.'T11:30',$day.'T12:30',bin2hex(random_bytes(10))));
  $p->transition($held,12,FALSE,'cancelled');
  $new = $p->hold($id,12,'Released',$day.'T11:30',$day.'T12:30',bin2hex(random_bytes(10)));
  $db->update('sl_booking')->fields(['expires'=>1])->condition('id',$new)->execute();
  rejects('closed', fn() => $p->transition($new,12,FALSE,'confirmed'));
  $p->hold($id,12,'Reclaimed',$day.'T11:30',$day.'T12:30',bin2hex(random_bytes(10)));
  rejects('time', fn() => Planner::local('2026-03-08T02:30',$zone));
  rejects('time', fn() => Planner::local('2026-11-01T01:30',$zone));
  expect(Planner::local('2026-11-01T03:30',$zone)-Planner::local('2026-11-01T00:30',$zone) === 14400, 'Wrong fall duration');
  echo "Adjacency, replay, ownership, overlaps, cancellation, expiry and DST passed.\n";
}
finally {
  $db->query('DELETE FROM {sl_change} WHERE booking IN (SELECT id FROM {sl_booking} WHERE artist=:a)', [':a'=>$id]);
  $db->delete('sl_booking')->condition('artist',$id)->execute();
  $db->delete('sl_artist')->condition('id',$id)->execute();
  foreach (glob($gate . '*') as $tmp) {
    unlink($tmp);
  }
}
