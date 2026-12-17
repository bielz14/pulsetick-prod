<?php

declare(strict_types=1);

namespace App\Scheduler;

use App\Message\RunMaintenance;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * Consumed by its own worker (docker-compose "core-scheduler"):
 *   php bin/console messenger:consume scheduler_maintenance
 * so a backlog on seat_events can never starve it. Several scheduler replicas
 * are safe: ReservationJanitor claims rows with SKIP LOCKED.
 */
#[AsSchedule('maintenance')]
final class MaintenanceSchedule implements ScheduleProviderInterface
{
    public const INTERVAL = '60 seconds';

    public function getSchedule(): Schedule
    {
        return (new Schedule())->add(RecurringMessage::every(self::INTERVAL, new RunMaintenance()));
    }
}
