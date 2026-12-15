<?php

declare(strict_types=1);

namespace Drupal\slotledger\Controller;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\slotledger\Service\Planner;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final class Schedule extends ControllerBase {

  public function __construct(private Planner $planner, private Environment $twig) {}

  public static function create(ContainerInterface $container): self {
    return new self($container->get('slotledger.planner'), $container->get('twig'));
  }

  private function right(string $level): bool {
    return $this->currentUser()->hasPermission($level . ' slotledger');
  }

  public function change(Request $request): JsonResponse {
    try {
      $data = $request->toArray();
      if (array_filter($data, static fn ($v) => !is_string($v))) {
        throw new DomainException('invalid');
      }
      $op = $data['action'] ?? '';
      $uid = (int) $this->currentUser()->id();
      $manage = $this->right('manage');
      if (!$manage && (!$this->right('book') || $op === 'add')) {
        throw new DomainException('access');
      }
      $id = match ($op) {
        'hold' => $this->planner->hold((int) ($data['artist'] ?? 0), $uid,
          $data['project'] ?? '', $data['start'] ?? '', $data['end'] ?? '', $data['key'] ?? ''),
        'add' => $this->planner->add($data['name'] ?? '', $data['specialty'] ?? '', $data['zone'] ?? ''),
        default => $this->planner->transition((int) ($data['id'] ?? 0), $uid, $manage, $op),
      };
      return new JsonResponse(['id' => $id]);
    }
    catch (DomainException $e) {
      $reason = $e->getMessage();
      return new JsonResponse(['error' => $reason], match ($reason) {
        'access' => 403, 'duplicate', 'conflict', 'closed' => 409, default => 422,
      });
    }
  }

  private function schedule(Request $request): array {
    $artists = $this->planner->artists();
    $active = $artists[$request->query->getInt('artist')] ?? reset($artists);
    $tz = new DateTimeZone($active->zone ?? 'America/Toronto');
    $today = new DateTimeImmutable('today', $tz);
    $date = $request->query->get('date', '');
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz);
    if (!$start || $start->format('Y-m-d') !== $date || abs($today->diff($start)->days) > 730) {
      $start = $today->modify('+1 day');
    }
    $days = [];
    $list = [];
    $manage = $this->right('manage');
    if ($active) {
      $rows = $this->planner->period((int) $active->id, $start->getTimestamp(), $start->modify('+7 days')->getTimestamp());
      foreach ($rows as $record) {
        $record->own = $manage || (int) $record->owner === (int) $this->currentUser()->id();
        if (!$record->own) {
          $record->project = '';
        }
        $record->begin = $today->setTimestamp((int) $record->begins);
        $record->finish = $today->setTimestamp((int) $record->ends);
        $list[] = $record;
      }
    }
    for ($i = 0; $i < 7; $i++) {
      $day = $start->modify("+$i days");
      $next = $day->modify('+1 day');
      $days[] = [
        'day' => $day,
        'items' => array_filter($list, static fn($r) => $r->begin < $next && $r->finish > $day),
      ];
    }
    return compact('artists', 'active', 'today', 'days', 'list', 'start', 'manage');
  }

  public function board(Request $request): Response {
    $context = $this->schedule($request);
    $fr = $request->query->get('lang', $this->languageManager()->getCurrentLanguage()->getId()) === 'fr';
    $module = base_path() . $this->moduleHandler()->getModule('slotledger')->getPath();
    $html = $this->twig->render('@slotledger/board.html.twig', $context + [
      'fr' => $fr, 'now' => time(), 'canBook' => $context['manage'] || $this->right('book'),
      'assets' => $module . '/assets/', 'zones' => DateTimeZone::listIdentifiers(),
      'endpoint' => Url::fromRoute('slotledger.action')->toString(),
      'token' => Url::fromRoute('system.csrftoken')->toString(),
      'feed' => Url::fromRoute('slotledger.export')->toString(),
    ]);
    return new Response($html, 200, ['Cache-Control' => 'private, no-store']);
  }

  public function export(Request $request): Response {
    $data = $this->schedule($request);
    $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Slotledger//Schedule//EN'];
    foreach ($data['list'] as $r) {
      if ($r->state !== 'confirmed') {
        continue;
      }
      // Deliberately omit production and artist names from shared calendars.
      $lines[] = 'BEGIN:VEVENT';
      $lines[] = 'UID:slot-' . $r->id . '@' . substr(hash('sha256', $request->getHost()), 0, 25);
      $lines[] = 'DTSTAMP:' . gmdate('Ymd\THis\Z');
      $lines[] = 'DTSTART:' . gmdate('Ymd\THis\Z', (int) $r->begins);
      $lines[] = 'DTEND:' . gmdate('Ymd\THis\Z', (int) $r->ends);
      $lines[] = 'SUMMARY:Busy';
      $lines[] = 'END:VEVENT';
    }
    $lines[] = 'END:VCALENDAR';
    return new Response(implode("\r\n", $lines) . "\r\n", 200, [
      'Content-Type' => 'text/calendar; charset=utf-8', 'Content-Disposition' => 'attachment; filename="schedule.ics"',
      'Cache-Control' => 'private, no-store',
    ]);
  }

}
