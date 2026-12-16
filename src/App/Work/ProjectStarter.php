<?php

declare(strict_types=1);

namespace App\Work;

use App\Core\Container;
use App\Documents\DocumentService;
use App\Model\CustomerService;
use App\Model\WorkOrder;
use App\Repository\CustomerRepository;
use App\Repository\WorkOrderRepository;
use App\Repository\WorkOrderTypeRepository;
use App\Service\AuthService;

/**
 * Avvia il progetto di un servizio venduto: lo stesso passo dal pulsante
 * "Avvia il progetto" (WorkOrdersController) e dalla chat (ActionPlanService).
 */
final class ProjectStarter
{
    public function __construct(private readonly Container $container)
    {
    }

    /** @return array{ok:bool, id:?int, created:bool, message:string} */
    public function fromService(CustomerService $service): array
    {
        $orders = $this->container->get(WorkOrderRepository::class);
        $existing = $orders->findByCustomerService((int) $service->id);
        if ($existing !== null) {
            return ['ok' => true, 'id' => (int) $existing->id, 'created' => false, 'message' => "Il progetto di questo servizio c'e' gia'."];
        }
        $type = $service->serviceId !== null ? $this->container->get(WorkOrderTypeRepository::class)->findByService((int) $service->serviceId) : null;
        if ($type === null || $type->stage === 'non in uso') {
            return ['ok' => false, 'id' => null, 'created' => false, 'message' => 'Questo servizio non ha un processo di lavoro: definiscilo in Amministrazione > Servizi, scheda "Processo di lavoro".'];
        }
        // Venduto con un preventivo gia' accettato: la commessa e' fatta, si parte dal lavoro.
        $commessa = $this->container->get(CommessaService::class);
        $quote = $commessa->acceptedQuoteOf((int) $service->id);
        $commercial = $quote === null && $this->container->get(ProcessService::class)->startsCommercial((int) $type->id);
        $customer = $this->container->get(CustomerRepository::class)->find((int) $service->customerId);
        $id = $orders->insert([
            'quote_id' => $quote?->id,
            'source_channel' => $customer?->contactChannel,
            'customer_id' => $service->customerId,
            'work_order_type_id' => $type->id,
            'customer_service_id' => $service->id,
            'title' => mb_substr((string) ($service->title ?: $type->name), 0, 190),
            'stage' => $commercial ? 'contatto' : 'da avviare',
            'priority' => 'normale',
            'start_date' => date('Y-m-d'),
            'owner_user_id' => $this->container->get(AuthService::class)->currentUserId(),
        ]);
        $this->prepare($id);
        $waiting = false;
        if ($commercial) {
            $waiting = $commessa->startNegotiation((int) $service->id);
        } elseif ($quote !== null) {
            $commessa->closeSale($id);
        }

        return ['ok' => true, 'id' => $id, 'created' => true, 'message' => "Progetto avviato con il processo \u{ab}{$type->name}\u{bb}: la squadra ha ricevuto l'avviso."
            . ($waiting ? ' I pagamenti partono quando il cliente accetta il preventivo.' : '')];
    }

    /** Quello che serve a ogni progetto nuovo: fasi, squadra, date e cartelle. */
    public function prepare(int $id): void
    {
        // Un processo con la parte commerciale (fasi che si chiudono col
        // preventivo) parte dal primo contatto, anche se nel form e' rimasto
        // "da avviare".
        $orders = $this->container->get(WorkOrderRepository::class);
        $order = $orders->find($id);
        if ($order instanceof WorkOrder && $order->stage === 'da avviare' && $order->quoteId === null
            && $this->container->get(ProcessService::class)->startsCommercial($order->workOrderTypeId !== null ? (int) $order->workOrderTypeId : null)) {
            $orders->update($id, ['stage' => 'contatto']);
        }
        $this->container->get(WorkOrderService::class)->createStepsFromType($id);
        // Le cartelle sul Drive (cliente / progetto / sottocartelle del processo), se il Drive e' collegato in
        // scrittura. Se non riesce, il progetto c'e' lo stesso: si rifanno dal pulsante nella sua pagina.
        if (DocumentService::isInstalled()) {
            $documents = $this->container->get(DocumentService::class);
            if ($documents->isReady() && $documents->store()->canWrite()) {
                try {
                    $documents->ensureProjectFolders($id);
                } catch (\App\Connector\ConnectorException) {
                }
            }
        }
    }
}
