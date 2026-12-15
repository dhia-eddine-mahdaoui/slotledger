<?php

declare(strict_types=1);

namespace Drupal\slotledger\Service;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Drupal\Core\Database\Connection;
use Throwable;

/**
 * UTC half-open intervals. The database constraint arbitrates competing writes.
 */
final class Planner {

  public const TTL = 600;

  public function __construct(private readonly Connection $db) {}

  public static function local(string $value, string $zone): int {
    $tz = new DateTimeZone($zone);
    $instant = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $tz);
    if (!$instant || $instant->format('Y-m-d\TH:i') !== $value) {
      throw new DomainException('time');
    }
    // Reject both readings of a repeated local minute, including half-hour folds.
    $epoch = $instant->getTimestamp();
    $wall = $epoch + $instant->getOffset();
    foreach ($tz->getTransitions($epoch - 86400, $epoch + 86400) ?: [] as $shift) {
      $candidate = $wall - $shift['offset'];
      if ($candidate !== $epoch && $instant->setTimestamp($candidate)->format('Y-m-d\TH:i') === $value) {
        throw new DomainException('time');
      }
    }
    return $epoch;
  }

  public function add(string $name, string $specialty, string $zone): int {
    if (trim($name) === '' || mb_strlen($name) > 80 || mb_strlen($specialty) > 64 || !in_array($zone, DateTimeZone::listIdentifiers(), TRUE)) {
      throw new DomainException('invalid');
    }
    $id = $this->db->query('INSERT INTO {sl_artist} (name, specialty, zone) VALUES (:n,:s,:z) ON CONFLICT DO NOTHING RETURNING id', [
      ':n' => trim($name), ':s' => trim($specialty), ':z' => $zone,
    ])->fetchField();
    if (!$id) {
      throw new DomainException('duplicate');
    }
    return (int) $id;
  }

  public function artists(): array {
    return $this->db->query('SELECT * FROM {sl_artist} ORDER BY name')->fetchAllAssoc('id');
  }

  public function expire(): void {
    $this->db->query("WITH stale AS (
        UPDATE {sl_booking} SET state='expired'
        WHERE state='held' AND expires <= EXTRACT(epoch FROM clock_timestamp())
        RETURNING id
      ) INSERT INTO {sl_change} (booking,actor,action,happened)
      SELECT id,0,'expired',floor(EXTRACT(epoch FROM clock_timestamp())) FROM stale");
  }

  private function log(int $booking, int $actor, string $action): void {
    $this->db->insert('sl_change')->fields([
      'booking' => $booking, 'actor' => $actor, 'action' => $action, 'happened' => time(),
    ])->execute();
  }

  private function atomic(callable $work): int {
    $transaction = $this->db->startTransaction();
    try {
      $id = $work();
      unset($transaction);
      return $id;
    }
    catch (Throwable $e) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }
      throw $e;
    }
  }

  public function hold(int $artist, int $uid, string $project, string $start, string $end, string $key): int {
    $entry = $this->artists()[$artist] ?? throw new DomainException('invalid');
    $from = self::local($start, $entry->zone);
    $to = self::local($end, $entry->zone);
    $project = trim($project);
    if ($uid < 1 || $project === '' || mb_strlen($project) > 110 || $to <= $from || $to - $from > 86400 || !preg_match('/^[a-zA-Z0-9-]{16,40}$/D', $key)) {
      throw new DomainException('invalid');
    }
    return $this->atomic(function () use ($uid, $key, $project, $from, $to, $artist) {
      // Serialize only retries of the same request. Serialize new holds
      // per artist to avoid speculative GiST insert deadlocks on hot dates.
      $this->db->query('SELECT pg_advisory_xact_lock(hashtextextended(:k, 0))', [':k' => "sl:$uid:$key"]);
      $previous = $this->db->query('SELECT * FROM {sl_booking} WHERE owner=:u AND request_key=:k', [':u' => $uid, ':k' => $key])->fetchObject();
      if ($previous) {
        if ((int) $previous->artist !== $artist || (int) $previous->begins !== $from || (int) $previous->ends !== $to || $previous->project !== $project) {
          throw new DomainException('duplicate');
        }
        return (int) $previous->id;
      }
      $this->db->query('SELECT id FROM {sl_artist} WHERE id=:id FOR UPDATE', [':id' => $artist]);
      $this->expire();
      if ($from <= time()) {
        throw new DomainException('past');
      }
      $id = $this->db->query("INSERT INTO {sl_booking}
        (artist, owner, project, begins, ends, expires, state, request_key)
        VALUES (:a,:u,:p,:b,:e,:x,'held',:k) ON CONFLICT DO NOTHING RETURNING id",
        [':a' => $artist, ':u' => $uid, ':p' => $project, ':b' => $from, ':e' => $to, ':x' => min($from, time() + self::TTL), ':k' => $key])->fetchField();
      if (!$id) {
        throw new DomainException('conflict');
      }
      $this->log((int) $id, $uid, 'held');
      return (int) $id;
    });
  }

  public function transition(int $id, int $uid, bool $manager, string $action): int {
    return $this->atomic(function () use ($id, $uid, $manager, $action) {
      $r = $this->db->query('SELECT * FROM {sl_booking} WHERE id=:id FOR UPDATE', [':id' => $id])->fetchObject();
      if (!$r || (!$manager && (int) $r->owner !== $uid)) {
        throw new DomainException('access');
      }
      if (!in_array($action, ['confirmed', 'cancelled'], TRUE)) {
        throw new DomainException('invalid');
      }
      if ($r->state === $action) {
        return $id;
      }
      if ($r->begins <= time() || ($r->state === 'held' && $r->expires <= time()) ||
        ($r->state !== 'held' && !($r->state === 'confirmed' && $action === 'cancelled'))) {
        throw new DomainException('closed');
      }
      $this->db->update('sl_booking')->fields(['state' => $action])->condition('id', $id)->execute();
      $this->log($id, $uid, $action);
      return $id;
    });
  }

  public function period(int $artist, int $from, int $until): array {
    return $this->db->query("SELECT id, owner, project, begins, ends, state, expires FROM {sl_booking}
      WHERE artist=:a AND begins < :end AND ends > :start AND
      (state='confirmed' OR (state='held' AND expires > :now)) ORDER BY begins", [
        ':a' => $artist, ':end' => $until, ':start' => $from, ':now' => time(),
      ])->fetchAll();
  }

}
