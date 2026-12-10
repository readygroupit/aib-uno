<?php

declare(strict_types=1);

namespace App\Job\Handler;

use App\Core\Container;
use App\Documents\DocumentService;
use App\Job\JobHandlerInterface;

/**
 * job_type 'describe_documents': ogni 10 minuti l'IA legge i file dei
 * Documenti non ancora letti (arrivati dal Drive, o caricati quando l'IA
 * non rispondeva), 20 per volta. Quelli caricati dal sito si leggono gia'
 * al caricamento. Senza IA configurata non fa nulla.
 */
final class DescribeDocumentsHandler implements JobHandlerInterface
{
    public function __construct(private readonly Container $container)
    {
    }

    public function handle(array $payload): array
    {
        if (!$this->container->get(\App\Documents\DocumentAnalyzer::class)->isAvailable()) {
            return ['status' => 'success', 'result' => 'IA non configurata: niente da fare.'];
        }
        $outcome = $this->container->get(DocumentService::class)->describePending(20);

        return ['status' => 'success', 'result' => "Letti: {$outcome['done']}, senza niente da leggere: {$outcome['empty']}, non riusciti: {$outcome['failed']}"];
    }
}
