<?php

declare(strict_types=1);

namespace App\Job\Handler;

use App\Assistant\BriefingService;
use App\Core\Container;
use App\Job\JobHandlerInterface;

/**
 * job_type 'send_briefings': ogni mezz'ora. Nei giorni lavorativi dalle 8
 * il riepilogo del mattino (una volta per persona, solo a chi ha qualcosa);
 * il lunedi' anche il resoconto della settimana per la direzione. Fuori
 * da quegli orari non fa niente.
 */
final class SendBriefingsHandler implements JobHandlerInterface
{
    public function __construct(private readonly Container $container)
    {
    }

    public function handle(array $payload): array
    {
        $briefing = $this->container->get(BriefingService::class);
        $force = !empty($payload['force']);
        $morning = $briefing->sendMorning($force);
        $weekly = $briefing->sendWeekly($force);

        return ['status' => 'success', 'result' => "Riepiloghi del mattino: {$morning}, resoconti della settimana: {$weekly}"];
    }
}
