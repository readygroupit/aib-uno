<?php

declare(strict_types=1);

namespace App\Work;

use App\Billing\PaymentPlanService;
use App\Core\Container;
use App\Model\CustomerService;
use App\Model\Installment;
use App\Model\Quote;
use App\Model\QuoteLine;
use App\Model\Task;
use App\Model\WorkOrder;
use App\Model\WorkOrderTypeStep;
use App\Package\PackageCatalogService;
use App\Repository\CustomerServiceRepository;
use App\Repository\InstallmentRepository;
use App\Repository\QuoteLineRepository;
use App\Repository\QuoteRepository;
use App\Repository\TaskRepository;
use App\Repository\WorkOrderDeliverableRepository;
use App\Repository\WorkOrderRepository;
use App\Repository\WorkOrderTypeStepRepository;
use App\Service\AuthService;
use App\Support\ItalianFormat as F;

/**
 * La commessa: l'accordo con il cliente, distinto dal lavoro per farlo.
 * Richiesta, preventivo, acconto, (lavoro), consegna, saldo. Non sono dati
 * in piu': si leggono dal preventivo, dalle scadenze e dalle fasi.
 *
 * Tiene anche allineato il servizio del cliente: finche' il preventivo non
 * e' accettato resta "in preventivo" e non ha scadenze da incassare.
 */
final class CommessaService
{
    public const AREA = 'commessa';
    public const IN_QUOTE = 'in preventivo';

    public function __construct(private readonly Container $container)
    {
    }

    /**
     * I passi della commessa per la testata del progetto.
     *
     * @param Task[] $tasks
     * @return list<array{key:string,label:string,state:string,text:string,href:?string,tone:string}>
     */
    public function track(WorkOrder $order, array $tasks): array
    {
        $today = date('Y-m-d');
        $auth = $this->container->get(AuthService::class);
        $steps = $this->stepsById($order);
        $isCommessa = static fn (Task $t) => ($steps[(int) $t->sourceStepId]->area ?? null) === self::AREA;
        $work = array_filter($tasks, static fn (Task $t) => !$isCommessa($t) && $t->stage !== 'annullata');
        $workDone = count(array_filter($work, static fn (Task $t) => $t->stage === 'fatta'));
        $signed = !$order->isCommercial() && !in_array($order->stage, ['non acquisita', 'annullata'], true);
        $delivered = $order->stage === 'consegnata';

        $result = [];
        $add = static function (string $key, string $label, string $state, string $text, ?string $href = null, string $tone = 'neutral') use (&$result): void {
            $result[] = compact('key', 'label', 'state', 'text', 'href', 'tone');
        };

        // Richiesta
        $request = array_filter($tasks, static fn (Task $t) => $isCommessa($t) && ($steps[(int) $t->sourceStepId]->phase ?? null) === 'Contatto' && $t->isOpen());
        $add('richiesta', 'Richiesta', $order->stage !== 'contatto' || $request === [] ? 'done' : 'current',
            $order->sourceChannel !== null ? 'arrivata: ' . $order->sourceChannel : ($order->createdAt !== null ? 'del ' . F::shortDate(substr((string) $order->createdAt, 0, 10), $today) : ''));

        // Preventivo
        $quote = $order->quoteId !== null && $this->has('quotes') ? $this->container->get(QuoteRepository::class)->find((int) $order->quoteId) : null;
        if ($quote instanceof Quote) {
            $total = $auth->hasPermission('quotes.view') ? \App\Quotes\QuoteOverviewService::totalLabel($quote) : null;
            $add('preventivo', 'Preventivo', $quote->stage === 'accettato' ? 'done' : 'current',
                $quote->stage . ($total !== null && $total !== "\u{2014}" ? ' · ' . $total : ''),
                $total !== null ? '/preventivi/' . $quote->id : null,
                in_array($quote->stage, ['rifiutato', 'scaduto'], true) ? 'danger' : 'neutral');
        } else {
            $add('preventivo', 'Preventivo', $signed ? 'done' : ($order->stage === 'preventivo' || $request === [] ? 'current' : 'todo'), $signed ? 'non collegato' : 'da preparare');
        }

        $payments = $this->payments($order);
        $deposits = array_values(array_filter($payments, static fn (Installment $i) => $i->kind === 'acconto'));
        $others = array_values(array_filter($payments, static fn (Installment $i) => $i->kind !== 'acconto'));

        // Acconto: solo se c'e', o se il preventivo lo prevede.
        if ($deposits !== [] || ($payments === [] && $this->expectsDeposit($order))) {
            $this->addPayment($add, 'acconto', 'Acconto', $deposits, $today, $order);
        }

        // Lavoro
        $total = count($work);
        $add('lavoro', 'Lavoro', $delivered || ($total > 0 && $workDone === $total) ? 'done' : ($signed ? 'current' : 'todo'),
            $total > 0 ? "{$workDone} di {$total} fasi" : 'nessuna fase');

        // Consegna
        $items = $this->container->get(WorkOrderDeliverableRepository::class)->findByWorkOrder((int) $order->id);
        $ready = count(array_filter($items, static fn ($d) => (int) $d->isDone === 1));
        $late = !$delivered && $order->isActive() && $order->dueDate !== null && $order->dueDate < $today;
        $add('consegna', 'Consegna', $delivered ? 'done' : ($signed && $total > 0 && $workDone === $total ? 'current' : 'todo'),
            $delivered
                ? 'il ' . F::shortDate((string) ($order->deliveredAt ?? $today), $today)
                : (implode(' · ', array_filter([$order->dueDate !== null ? 'entro il ' . F::shortDate($order->dueDate, $today) : null, $items !== [] ? "{$ready} di " . count($items) . ' pronti' : null])) ?: 'da fissare'),
            null, $late ? 'danger' : 'neutral');

        // Saldo, o il pagamento se non c'e' un acconto.
        if ($this->has('customer_services') && $this->has('installments')) {
            $this->addPayment($add, 'saldo', $deposits !== [] || ($payments === [] && $this->expectsDeposit($order)) ? 'Saldo' : 'Pagamento', $others, $today, $order);
        }

        return $result;
    }

    /** @param Installment[] $rows */
    private function addPayment(callable $add, string $key, string $label, array $rows, string $today, WorkOrder $order): void
    {
        if ($rows === []) {
            $add($key, $label, 'todo', $order->isCommercial() || $order->customerServiceId === null ? 'dopo l\'accettazione' : 'nessuna scadenza');

            return;
        }
        $money = $this->container->get(AuthService::class)->hasPermission('installments.view');
        $open = array_values(array_filter($rows, static fn (Installment $i) => $i->stage === 'da incassare'));
        $amount = $money ? F::euro(array_sum(array_map(static fn (Installment $i) => (float) $i->amount, $open !== [] ? $open : $rows))) : null;
        if ($open === []) {
            $add($key, $label, 'done', implode(' · ', array_filter(['incassato', $amount])));

            return;
        }
        $late = (string) $open[0]->dueDate < $today;
        $add($key, $label, (string) $open[0]->dueDate <= $today ? 'current' : 'todo',
            implode(' · ', array_filter([$late ? 'scaduto il ' . F::shortDate($open[0]->dueDate, $today) : 'entro il ' . F::shortDate($open[0]->dueDate, $today), $amount])),
            $this->container->get(AuthService::class)->hasPermission('customer_services.edit') ? '/servizi-clienti/' . $order->customerServiceId : null,
            $late ? 'danger' : 'neutral');
    }

    /** @return Installment[] i pagamenti della vendita (non i rinnovi dei periodi dopo) */
    private function payments(WorkOrder $order): array
    {
        if ($order->customerServiceId === null || !$this->has('installments')) {
            return [];
        }

        return array_values(array_filter(
            $this->container->get(InstallmentRepository::class)->findByService((int) $order->customerServiceId),
            static fn (Installment $i) => $i->kind !== 'rinnovo' && $i->stage !== 'annullato'
        ));
    }

    private function expectsDeposit(WorkOrder $order): bool
    {
        if ($order->quoteId !== null && $this->has('quotes')) {
            foreach ($this->container->get(QuoteLineRepository::class)->findByQuote((int) $order->quoteId) as $line) {
                if ($line->paymentPlan === 'acconto e saldo') {
                    return true;
                }
            }

            return false;
        }
        $sold = $this->soldService($order);

        return $sold === null ? $order->isCommercial() : $sold->paymentPlan === 'acconto e saldo';
    }

    /**
     * Il progetto parte con la sua trattativa: il servizio torna "in
     * preventivo" e le scadenze si tolgono, nascono con l'accettazione. Non
     * si tocca un servizio gia' incassato in parte o gia' fatturato.
     */
    public function startNegotiation(int $customerServiceId): bool
    {
        $repo = $this->container->get(CustomerServiceRepository::class);
        $sold = $repo->find($customerServiceId);
        if (!$sold instanceof CustomerService || $sold->stage !== 'attivo' || $this->isBilled($customerServiceId)) {
            return false;
        }
        if ($this->has('installments')) {
            $this->container->get(InstallmentRepository::class)->deleteOpenForService($customerServiceId);
        }
        $repo->update($customerServiceId, ['stage' => self::IN_QUOTE]);

        return true;
    }

    /** Il cliente ha accettato senza un preventivo nel gestionale: il servizio diventa attivo, con le sue scadenze. */
    public function confirm(WorkOrder $order): void
    {
        $sold = $this->soldService($order);
        if ($sold === null || $sold->stage !== self::IN_QUOTE) {
            return;
        }
        $this->container->get(CustomerServiceRepository::class)->update((int) $sold->id, ['stage' => 'attivo', 'start_date' => date('Y-m-d'), 'renewal_date' => null]);
        $this->container->get(PaymentPlanService::class)->createInitialPlan((int) $sold->id);
        $this->container->get(\App\Customers\CustomerFollowUpService::class)->won((int) $order->customerId);
    }

    /** Non se ne fa niente: il servizio in preventivo si chiude. */
    public function drop(WorkOrder $order): void
    {
        $sold = $this->soldService($order);
        if ($sold !== null && $sold->stage === self::IN_QUOTE) {
            $this->container->get(CustomerServiceRepository::class)->update((int) $sold->id, ['stage' => 'concluso', 'end_date' => date('Y-m-d')]);
        }
    }

    /**
     * Il servizio del progetto che questa riga del preventivo conferma: non
     * se ne crea un altro. null se la riga e' una vendita nuova.
     */
    public function serviceForLine(Quote $quote, QuoteLine $line): ?CustomerService
    {
        if (!$this->has('work_orders') || $line->serviceId === null) {
            return null;
        }
        $order = $this->container->get(WorkOrderRepository::class)->findByQuote((int) $quote->id);
        $sold = $order instanceof WorkOrder ? $this->soldService($order) : null;

        return $sold !== null && (int) $sold->serviceId === (int) $line->serviceId ? $sold : null;
    }

    /** Il preventivo gia' accettato da cui e' nato un servizio del cliente, se c'e'. */
    public function acceptedQuoteOf(int $customerServiceId): ?Quote
    {
        if (!$this->has('quotes')) {
            return null;
        }
        $line = $this->container->get(QuoteLineRepository::class)->findAll(['customer_service_id' => $customerServiceId], 'id DESC')[0] ?? null;
        $quote = $line instanceof QuoteLine ? $this->container->get(QuoteRepository::class)->find((int) $line->quoteId) : null;

        return $quote instanceof Quote && $quote->stage === 'accettato' ? $quote : null;
    }

    /** Il preventivo c'e' gia': le fasi fino alla firma risultano fatte, si parte dal lavoro. */
    public function closeSale(int $workOrderId): void
    {
        $order = $this->container->get(WorkOrderRepository::class)->find($workOrderId);
        if (!$order instanceof WorkOrder) {
            return;
        }
        $steps = $this->stepsById($order);
        $signature = null;
        foreach ($steps as $step) {
            if ($step->completesOn === ProcessService::QUOTE_ACCEPTED) {
                $signature = (int) $step->position;
            }
        }
        if ($signature === null) {
            return;
        }
        $tasks = $this->container->get(TaskRepository::class);
        foreach ($tasks->findForEntity(WorkOrderService::ENTITY, $workOrderId) as $task) {
            $step = $steps[(int) $task->sourceStepId] ?? null;
            if ($task->isOpen() && $step !== null && $step->area === self::AREA && (int) $step->position <= $signature) {
                $tasks->update((int) $task->id, ['stage' => 'fatta', 'completed_at' => date('Y-m-d H:i:s')]);
            }
        }
        $this->container->get(WorkOrderService::class)->refresh($workOrderId);
    }

    /** Una parte e' gia' incassata o fatturata: le scadenze non si toccano. */
    public function isBilled(int $customerServiceId): bool
    {
        if (!$this->has('installments')) {
            return false;
        }
        foreach ($this->container->get(InstallmentRepository::class)->findByService($customerServiceId) as $row) {
            if ($row->stage === 'incassato' || $row->invoiceId !== null) {
                return true;
            }
        }

        return false;
    }

    private function soldService(WorkOrder $order): ?CustomerService
    {
        if ($order->customerServiceId === null || !$this->has('customer_services')) {
            return null;
        }
        $sold = $this->container->get(CustomerServiceRepository::class)->find((int) $order->customerServiceId);

        return $sold instanceof CustomerService ? $sold : null;
    }

    /** @return array<int, WorkOrderTypeStep> */
    private function stepsById(WorkOrder $order): array
    {
        $result = [];
        if ($order->workOrderTypeId !== null) {
            foreach ($this->container->get(WorkOrderTypeStepRepository::class)->findByType((int) $order->workOrderTypeId) as $step) {
                $result[(int) $step->id] = $step;
            }
        }

        return $result;
    }

    private function has(string $package): bool
    {
        return in_array($package, PackageCatalogService::installedNames(), true);
    }
}
