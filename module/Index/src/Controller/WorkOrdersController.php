<?php

declare(strict_types=1);

namespace Index\Controller;

use App\Controller\AbstractEntityController;
use App\Model\AbstractModel;
use App\Model\WorkOrder;
use App\Prompt\Tool\EditWorkOrderTool;
use App\Prompt\Tool\ListWorkOrdersTool;
use App\Repository\TaskRepository;
use App\Repository\WorkOrderRepository;
use App\Support\ItalianFormat as F;
use App\Work\TaskService;
use App\Work\WorkOrderService;

/**
 * Commesse. Alla creazione le fasi del tipo diventano attivita'; le azioni
 * con un clic (attesa del cliente, sollecitato, ripresa, pausa, consegna)
 * rispondono con la scheda aggiornata.
 */
final class WorkOrdersController extends AbstractEntityController
{
    protected function repositoryClass(): string
    {
        return WorkOrderRepository::class;
    }

    protected function editToolClass(): string
    {
        return EditWorkOrderTool::class;
    }

    protected function listToolClass(): string
    {
        return ListWorkOrdersTool::class;
    }

    protected function packageName(): string
    {
        return 'work_orders';
    }

    protected function listPageTitle(): string
    {
        return 'Commesse';
    }

    protected function newPageTitle(): string
    {
        return 'Nuova commessa';
    }

    protected function editPageTitle(): string
    {
        return 'Commessa';
    }

    protected function defaultsOnCreate(): array
    {
        // Un processo che parte dal primo contatto nasce in "contatto".
        $typeId = (int) $this->request->get('work_order_type_id', 0);
        $commercial = $typeId > 0 && $this->container->get(\App\Work\ProcessService::class)->startsCommercial($typeId);

        return [
            'stage' => $commercial ? 'contatto' : 'da avviare',
            'priority' => 'normale',
            'start_date' => date('Y-m-d'),
            'owner_user_id' => $this->container->get(\App\Service\AuthService::class)->currentUserId(),
        ];
    }

    protected function requiredPermissionForAction(string $action): ?string
    {
        if ($action === 'quote') {
            return 'quotes.create';
        }
        if ($action === 'fromIdea' || $action === 'fromService') {
            return 'work_orders.create';
        }

        return in_array($action, ['wait', 'resume', 'pause', 'deliver', 'reminded', 'lost'], true)
            ? 'work_orders.edit'
            : parent::requiredPermissionForAction($action);
    }

    protected function afterCreate(int $id): void
    {
        // Un processo con la parte commerciale (fasi che si chiudono col
        // preventivo) parte dal primo contatto, anche se nel form e' rimasto
        // "da avviare".
        $order = $this->repository()->find($id);
        if ($order instanceof WorkOrder && $order->stage === 'da avviare' && $order->quoteId === null
            && $this->container->get(\App\Work\ProcessService::class)->startsCommercial($order->workOrderTypeId !== null ? (int) $order->workOrderTypeId : null)) {
            $this->repository()->update($id, ['stage' => 'contatto']);
        }
        $this->service()->createStepsFromType($id);
        // Le cartelle sul Drive (cliente / progetto / sottocartelle del processo), se il Drive e' collegato in
        // scrittura. Se non riesce, il progetto c'e' lo stesso: si rifanno dal pulsante nella sua pagina.
        if (\App\Documents\DocumentService::isInstalled()) {
            $documents = $this->container->get(\App\Documents\DocumentService::class);
            if ($documents->isReady() && $documents->store()->canWrite()) {
                try {
                    $documents->ensureProjectFolders($id);
                } catch (\App\Connector\ConnectorException) {
                }
            }
        }
    }

    protected function componentsAfterCreate(int $id): array
    {
        $steps = count($this->container->get(TaskRepository::class)->findForEntity(WorkOrderService::ENTITY, $id));
        $message = $steps > 0
            ? 'Commessa creata con ' . F::plural($steps, 'fase', 'fasi') . ' dal modello: la prima e\' gia\' nelle attivita\'.'
            : 'Commessa creata. Aggiungi le fasi con "+ Fase".';

        return $this->container->get(EditWorkOrderTool::class)->buildPage($this->repository()->find($id), $message, 'success');
    }

    protected function afterUpdate(int $id, AbstractModel $before): ?string
    {
        $created = 0;
        if ($before instanceof WorkOrder && $before->workOrderTypeId === null) {
            $created = $this->service()->createStepsFromType($id);
        }
        $this->service()->refresh($id);

        return $created > 0 ? 'Salvato: aggiunte ' . F::plural($created, 'fase', 'fasi') . ' dal modello.' : null;
    }

    public function waitAction(): ?string
    {
        $id = (int) $this->param('id');
        $reason = trim((string) $this->request->get('reason', ''));
        $this->service()->setWaiting($id, $reason);

        return $this->reply($id, 'Segnata in attesa del cliente.');
    }

    /**
     * "Il cliente ha risposto": se la commessa era ferma su una fase che
     * aspettava il cliente, quella fase e' fatta e si passa alla prossima.
     */
    public function resumeAction(): ?string
    {
        $id = (int) $this->param('id');
        $tasks = $this->container->get(TaskRepository::class)->findForEntity(WorkOrderService::ENTITY, $id);
        $next = $this->service()->nextStep($tasks);

        if ($next !== null && (int) $next->waitsForClient === 1) {
            $this->container->get(TaskService::class)->complete((int) $next->id);
            $after = $this->service()->nextStep($this->container->get(TaskRepository::class)->findForEntity(WorkOrderService::ENTITY, $id));
            $this->service()->resume($id);
            $this->service()->refresh($id);

            return $this->reply($id, "Fatto: \u{ab}{$next->title}\u{bb}." . ($after !== null ? " Ora tocca a \u{ab}{$after->title}\u{bb}." : ''));
        }

        $this->service()->resume($id);

        return $this->reply($id, 'Ripresa: di nuovo in corso.');
    }

    public function pauseAction(): ?string
    {
        $id = (int) $this->param('id');
        $this->service()->pause($id);

        return $this->reply($id, 'Messa in pausa: non comparira\' tra le commesse ferme.');
    }

    /**
     * Un'idea della roadmap diventa un progetto: con il processo scelto
     * (fasi, squadra, cartelle, come "Nuovo progetto"), titolo e note
     * dall'idea; l'idea si collega al progetto e passa "in corso".
     */
    /**
     * "Avvia il progetto" dal servizio assegnato al cliente: nasce il
     * progetto con il processo del servizio (fasi, squadra proposta, date
     * chiave, cartelle), collegato al servizio. Se c'e' gia', apre quello.
     */
    public function fromServiceAction(): void
    {
        $service = $this->container->get(\App\Repository\CustomerServiceRepository::class)->find((int) $this->param('id'));
        if ($service === null || $service->customerId === null) {
            $this->json(['ok' => false, 'message' => 'Servizio non trovato.'], 404);

            return;
        }
        $existing = $this->repository()->findByCustomerService((int) $service->id);
        if ($existing !== null) {
            $this->json(['ok' => true, 'open' => '/commesse/' . $existing->id, 'message' => "Il progetto di questo servizio c'e' gia'."]);

            return;
        }
        $type = $service->serviceId !== null
            ? $this->container->get(\App\Repository\WorkOrderTypeRepository::class)->findByService((int) $service->serviceId)
            : null;
        if ($type === null || $type->stage === 'non in uso') {
            $this->json(['ok' => false, 'message' => 'Questo servizio non ha un processo di lavoro: definiscilo in Amministrazione > Servizi, scheda "Processo di lavoro".'], 422);

            return;
        }
        // Venduto con un preventivo gia' accettato: la commessa e' fatta, si parte dal lavoro.
        $commessa = $this->container->get(\App\Work\CommessaService::class);
        $quote = $commessa->acceptedQuoteOf((int) $service->id);
        $commercial = $quote === null && $this->container->get(\App\Work\ProcessService::class)->startsCommercial((int) $type->id);
        $customer = $this->container->get(\App\Repository\CustomerRepository::class)->find((int) $service->customerId);
        $id = $this->repository()->insert([
            'quote_id' => $quote?->id,
            'source_channel' => $customer?->contactChannel,
            'customer_id' => $service->customerId,
            'work_order_type_id' => $type->id,
            'customer_service_id' => $service->id,
            'title' => mb_substr((string) ($service->title ?: $type->name), 0, 190),
            'stage' => $commercial ? 'contatto' : 'da avviare',
            'priority' => 'normale',
            'start_date' => date('Y-m-d'),
            'owner_user_id' => $this->container->get(\App\Service\AuthService::class)->currentUserId(),
        ]);
        $this->afterCreate($id);
        $waiting = false;
        if ($commercial) {
            $waiting = $commessa->startNegotiation((int) $service->id);
        } elseif ($quote !== null) {
            $commessa->closeSale($id);
        }
        $this->json(['ok' => true, 'open' => '/commesse/' . $id, 'message' => "Progetto avviato con il processo \u{ab}{$type->name}\u{bb}: la squadra ha ricevuto l'avviso." . ($waiting ? ' I pagamenti partono quando il cliente accetta il preventivo.' : '')]);
    }

    public function fromIdeaAction(): void
    {
        $note = $this->container->get(\App\Repository\CustomerNoteRepository::class)->find((int) $this->param('id'));
        $typeId = (int) $this->request->get('type_id', 0);
        $type = $typeId > 0 ? $this->container->get(\App\Repository\WorkOrderTypeRepository::class)->find($typeId) : null;
        if ($note === null || $note->customerId === null || (int) $note->onRoadmap !== 1) {
            $this->json(['ok' => false, 'message' => 'Idea non trovata.'], 404);

            return;
        }
        if ($type === null) {
            $this->json(['ok' => false, 'message' => 'Scegli il servizio (il processo) del progetto.'], 422);

            return;
        }
        $commercial = $this->container->get(\App\Work\ProcessService::class)->startsCommercial($typeId);
        $id = $this->repository()->insert([
            'customer_id' => $note->customerId,
            'work_order_type_id' => $typeId,
            'title' => mb_substr((string) $note->title, 0, 190),
            'stage' => $commercial ? 'contatto' : 'da avviare',
            'priority' => 'normale',
            'start_date' => date('Y-m-d'),
            'owner_user_id' => $this->container->get(\App\Service\AuthService::class)->currentUserId(),
            'notes' => $note->body,
        ]);
        $this->afterCreate($id);
        $this->container->get(\App\Knowledge\KnowledgeService::class)->linkIdeaToProject((int) $note->id, $id);
        $this->json(['ok' => true, 'open' => '/commesse/' . $id, 'message' => "Progetto creato dall'idea, con il processo \u{ab}{$type->name}\u{bb}."]);
    }

    public function deliverAction(): ?string
    {
        $id = (int) $this->param('id');
        $this->service()->deliver($id);

        return $this->reply($id, 'Consegnata. Bel lavoro!');
    }

    public function remindedAction(): ?string
    {
        $id = (int) $this->param('id');
        $this->service()->markReminded($id);

        return $this->reply($id, 'Segnato: cliente sollecitato oggi.');
    }

    /**
     * "Prepara il preventivo" dal progetto: nasce gia' collegato, con la
     * riga del servizio del processo se c'e'. Da qui le fasi commerciali
     * avanzano da sole (bozza, approvazione, invio, firma).
     */
    public function quoteAction(): ?string
    {
        $id = (int) $this->param('id');
        $order = $this->repository()->find($id);
        if (!$order instanceof WorkOrder || $order->customerId === null) {
            $this->json(['ok' => false, 'message' => 'Serve un cliente per il preventivo.'], 422);

            return null;
        }
        if ($order->quoteId !== null) {
            $this->json(['ok' => true, 'open' => '/preventivi/' . $order->quoteId]);

            return null;
        }
        $quotes = $this->container->get(\App\Repository\QuoteRepository::class);
        $quoteId = $quotes->insert([
            'customer_id' => $order->customerId,
            'title' => $order->title,
            'stage' => 'bozza',
            'quote_date' => date('Y-m-d'),
            'valid_until' => date('Y-m-d', strtotime('+30 days')),
            'owner_user_id' => $this->container->get(\App\Service\AuthService::class)->currentUserId(),
        ]);
        $type = $order->workOrderTypeId !== null ? $this->container->get(\App\Repository\WorkOrderTypeRepository::class)->find((int) $order->workOrderTypeId) : null;
        $service = $type instanceof \App\Model\WorkOrderType && $type->serviceId !== null && in_array('services', \App\Package\PackageCatalogService::installedNames(), true)
            ? $this->container->get(\App\Repository\ServiceRepository::class)->find((int) $type->serviceId)
            : null;
        if ($service !== null) {
            // Dal servizio gia' assegnato al cliente (elementi, importo, pagamento), altrimenti dal listino.
            $elements = $this->container->get(\App\Work\ServiceElements::class);
            $sold = $order->customerServiceId !== null ? $this->container->get(\App\Repository\CustomerServiceRepository::class)->find((int) $order->customerServiceId) : null;
            if ($sold !== null && (int) $sold->serviceId !== (int) $service->id) {
                $sold = null;
            }
            $chosen = $sold !== null ? $sold->elementIds : $elements->defaults((int) $service->id);
            $price = $sold !== null && (float) $sold->price > 0
                ? ['price' => $sold->price, 'setup_price' => $sold->setupPrice, 'billing_type' => $sold->billingType, 'recurrence' => $sold->recurrence]
                : ($elements->pricing($service, $chosen) ?? ['price' => $service->price ?? 0, 'setup_price' => $service->setupPrice, 'billing_type' => $service->billingType, 'recurrence' => $service->recurrence]);
            $this->container->get(\App\Repository\QuoteLineRepository::class)->insert([
                'quote_id' => $quoteId,
                'service_id' => $service->id,
                'element_ids' => $chosen,
                'description' => $sold?->title ?: $service->name,
                'details' => implode(', ', $elements->labels((int) $service->id, $chosen)) ?: null,
                'quantity' => 1,
                'unit_price' => $price['price'],
                'setup_price' => $price['setup_price'],
                'billing_type' => $price['billing_type'],
                'recurrence' => $price['recurrence'],
                // Senza un servizio gia' assegnato: acconto e saldo, si cambia nella riga.
                'payment_plan' => $sold?->paymentPlan ?: ($price['billing_type'] === 'ricorrente' ? 'unica soluzione' : 'acconto e saldo'),
                'deposit_percent' => $sold?->depositPercent,
                'installments_count' => $sold?->installmentsCount,
                'position' => 1,
            ]);
        }
        $quoteService = $this->container->get(\App\Quotes\QuoteService::class);
        $quoteService->initialize($quoteId);
        $quoteService->recalc($quoteId);
        $this->container->get(\App\Work\ProcessService::class)->linkQuote($id, $quoteId);
        $this->json(['ok' => true, 'open' => '/preventivi/' . $quoteId, 'message' => 'Preventivo creato e collegato al progetto.']);

        return null;
    }

    /** Non acquisita: il cliente non ha accettato. Il motivo serve ai follow-up. */
    public function lostAction(): ?string
    {
        $id = (int) $this->param('id');
        $reason = trim((string) $this->request->get('reason', ''));
        $this->repository()->update($id, [
            'stage' => 'non acquisita',
            'lost_reason' => $reason !== '' ? mb_substr($reason, 0, 255) : null,
            'last_activity_at' => date('Y-m-d H:i:s'),
        ]);
        $order = $this->repository()->find($id);
        if ($order instanceof WorkOrder) {
            $this->container->get(\App\Work\CommessaService::class)->drop($order);
        }
        // L'idea della roadmap da cui era nato: scartata.
        if (\App\Knowledge\KnowledgeService::isInstalled()) {
            $this->container->get(\App\Knowledge\KnowledgeService::class)->syncRoadmap($id, 'scartata');
        }

        return $this->reply($id, 'Segnato come non acquisito.');
    }

    private function reply(int $id, string $message): ?string
    {
        return $this->renderPage(
            $this->container->get(EditWorkOrderTool::class)->buildPage($this->repository()->find($id), $message, 'success'),
            ['title' => $this->editPageTitle()]
        );
    }

    private function service(): WorkOrderService
    {
        return $this->container->get(WorkOrderService::class);
    }
}
