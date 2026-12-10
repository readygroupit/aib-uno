<?php

declare(strict_types=1);

namespace App\Prompt\Tool;

use App\Model\AbstractModel;
use App\Model\ClientRequest;
use App\Repository\ClientRequestRepository;

final class EditClientRequestTool extends AbstractEditEntityTool
{
    private \App\Core\Container $requestContainer;

    public function __construct(\App\Core\Container $container)
    {
        parent::__construct($container);
        $this->requestContainer = $container;
    }

    protected function repositoryClass(): string
    {
        return ClientRequestRepository::class;
    }

    protected function packageName(): string
    {
        return 'client_requests';
    }

    protected function entityTag(): string
    {
        return 'client_request';
    }

    protected function baseUrl(): string
    {
        return '/richieste';
    }

    protected function formTitle(bool $isNew): string
    {
        return $isNew ? 'Cosa ha chiesto il cliente?' : 'Richiesta del cliente';
    }

    protected function systemManagedFields(): array
    {
        return ['installment_id', 'task_id', 'done_at', 'ai_note'];
    }

    /**
     * Sopra il form, se l'ha letta l'assistente: cosa ha capito (con la
     * stellina), a chi la darebbe e la risposta pronta da rileggere.
     */
    protected function detailComponents(AbstractModel $model): array
    {
        if (!$model instanceof ClientRequest || trim((string) $model->aiNote) === '') {
            return [];
        }
        $actions = [];
        if ($model->stage === 'nuova') {
            $proposed = $this->requestContainer->get(\App\ClientRequests\ClientRequestService::class)->proposedAssignee($model);
            $user = $proposed !== null ? $this->requestContainer->get(\App\Repository\UserRepository::class)->find($proposed) : null;
            if ($user !== null) {
                $actions[] = ['label' => 'Assegna a ' . $user->firstName, 'action' => '/richieste/' . $model->id . '/assegna', 'body' => ['user' => (string) $user->id], 'variant' => 'primary', 'icon' => 'user'];
            }
        }
        if (in_array('assistant', \App\Package\PackageCatalogService::installedNames(), true)) {
            $reply = $this->requestContainer->get(\App\Repository\AssistantActionRepository::class)->findByKey('proposal:request_new:' . $model->id);
            if ($reply !== null && $reply->stage === 'proposta') {
                $actions[] = ['label' => 'Rileggi la risposta', 'href' => '/assistente/azioni/' . $reply->id, 'variant' => 'secondary', 'icon' => 'envelope'];
            } elseif ($reply !== null && $reply->stage === 'eseguita') {
                $actions[] = ['label' => 'Risposta mandata', 'href' => '/assistente/azioni/' . $reply->id, 'variant' => 'ghost', 'icon' => 'check'];
            }
        }

        return [[
            'type' => 'ai-note',
            'title' => "Letta dall'assistente",
            'text' => (string) $model->aiNote,
            'actions' => $actions,
            'guide' => "L'assistente ha letto l'email del cliente: se chiedeva piu' cose le ha divise in piu' richieste, ha proposto tipo, priorita', scadenza e progetto, e ti dice se gli sembra un extra (decidi tu). Correggi pure i campi qui sotto.",
        ]];
    }

    protected function searchColumns(): array
    {
        return ['summary', 'details'];
    }

    protected function candidateColumns(): array
    {
        return [
            ['key' => 'summary', 'label' => 'Richiesta'],
            ['key' => 'stage', 'label' => 'Stato'],
        ];
    }

    public function name(): string
    {
        return 'edit_client_request';
    }

    public function description(): string
    {
        return "Registra una richiesta di un cliente (arrivata al telefono, su WhatsApp, per email) o ne apre una, cercata per id o testo.";
    }

    public function requiredPermission(): ?string
    {
        return 'client_requests.create';
    }
}
