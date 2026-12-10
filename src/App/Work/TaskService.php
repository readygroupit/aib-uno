<?php

declare(strict_types=1);

namespace App\Work;

use App\Core\Container;
use App\Model\Task;
use App\Package\PackageCatalogService;
use App\Repository\TaskRepository;

/**
 * Fare e disfare un'attivita': completata (con il tempo impiegato, se lo
 * si dice), riaperta, la prossima di una ricorrente, e la commessa a cui
 * appartiene che si aggiorna di conseguenza.
 */
final class TaskService
{
    private const INTERVALS = ['ogni giorno' => '+1 day', 'ogni settimana' => '+1 week', 'ogni mese' => '+1 month'];

    private TaskRepository $tasks;
    private ?WorkOrderService $workOrders = null;
    private Container $container;

    public function __construct(Container $container)
    {
        $this->container = $container;
        $this->tasks = $container->get(TaskRepository::class);
        if (in_array('work_orders', PackageCatalogService::installedNames(), true)) {
            $this->workOrders = $container->get(WorkOrderService::class);
        }
    }

    /** @return ?Task la prossima occorrenza creata, per un'attivita' che si ripete */
    /** Lavorare le fasi di tutti i progetti, non solo le proprie (titolari, coordinamento). */
    public const MANAGE_PERMISSION = 'work_orders.manage';

    /**
     * Chi puo' lavorare un'attivita' (segnarla fatta, spuntare, scrivere,
     * caricare file, approvare, passarla a un altro): chi ce l'ha assegnata,
     * chi gestisce le fasi di tutti (MANAGE_PERMISSION) e il responsabile del
     * progetto. Senza nessuno assegnato, chiunque possa modificare le
     * attivita'. Gli altri la vedono, in sola lettura.
     */
    public function canWork(Task $task): bool
    {
        $auth = $this->container->get(\App\Service\AuthService::class);
        $me = (int) $auth->currentUserId();
        if ($task->assignedUserId === null || (int) $task->assignedUserId === $me || $auth->hasPermission(self::MANAGE_PERMISSION)) {
            return true;
        }

        return $task->entityType === WorkOrderService::ENTITY && $task->entityId !== null && $this->isProjectOwner((int) $task->entityId, $me);
    }

    /**
     * Per le cose della fase fatte da un'altra pagina (la data chiave, la
     * squadra): puo' chi puo' lavorare una fase del progetto che risponde a
     * $matches (riceve il modello della fase); se nessuna fase risponde,
     * solo chi gestisce le fasi di tutti o il responsabile del progetto.
     */
    public function canWorkStepOf(int $workOrderId, \Closure $matches): bool
    {
        $auth = $this->container->get(\App\Service\AuthService::class);
        if ($auth->hasPermission(self::MANAGE_PERMISSION) || $this->isProjectOwner($workOrderId, (int) $auth->currentUserId())) {
            return true;
        }
        $steps = $this->container->get(\App\Repository\WorkOrderTypeStepRepository::class);
        foreach ($this->tasks->findForEntity(WorkOrderService::ENTITY, $workOrderId) as $task) {
            $step = $task->sourceStepId !== null ? $steps->find((int) $task->sourceStepId) : null;
            if ($step !== null && $matches($step) && $task->assignedUserId !== null && $this->canWork($task)) {
                return true;
            }
        }

        return false;
    }

    /** Il messaggio per chi prova a lavorare una fase non sua. */
    public function notYoursMessage(Task $task): string
    {
        $user = $task->assignedUserId !== null ? $this->container->get(\App\Repository\UserRepository::class)->find((int) $task->assignedUserId) : null;
        $name = $user !== null ? trim("{$user->firstName} {$user->lastName}") : '';

        return ($name !== '' ? "Questa fase tocca a {$name}" : "Questa fase non e' tua")
            . ": la puo' fare solo chi ce l'ha assegnata o il responsabile del progetto.";
    }

    private function isProjectOwner(int $workOrderId, int $userId): bool
    {
        if ($this->workOrders === null) {
            return false;
        }
        $order = $this->container->get(\App\Repository\WorkOrderRepository::class)->find($workOrderId);

        return $order !== null && $order->ownerUserId !== null && (int) $order->ownerUserId === $userId;
    }

    public function complete(int $taskId, ?int $actualMinutes = null): ?Task
    {
        $task = $this->tasks->find($taskId);
        if (!$task instanceof Task) {
            return null;
        }

        $data = ['stage' => 'fatta', 'completed_at' => date('Y-m-d H:i:s')];
        if ($actualMinutes !== null && $actualMinutes > 0) {
            $data['actual_minutes'] = $actualMinutes;
        }
        $this->tasks->update($taskId, $data);

        $next = $this->createNextOccurrence($task);
        if ($this->workOrders !== null && $task->entityType === WorkOrderService::ENTITY && $task->entityId !== null) {
            $this->workOrders->replan((int) $task->entityId);
        }
        $this->afterChange($task);
        if ($this->workOrders !== null) {
            $this->container->get(ProcessService::class)->afterTaskDone($task);
        }
        // L'attivita' di una richiesta del cliente fatta: e' fatta anche la richiesta.
        if ($task->entityType === 'client_requests' && $task->entityId !== null && in_array('client_requests', PackageCatalogService::installedNames(), true)) {
            $this->container->get(\App\ClientRequests\ClientRequestService::class)->markDoneFromTask((int) $task->entityId);
        }

        return $next;
    }

    /**
     * Spunta (o toglie la spunta a) un punto della checklist di un'attivita'.
     * Il punto fatto si segna con "[x] " davanti, nello stesso testo.
     *
     * @return bool|null il nuovo stato del punto; null se il punto non c'e'
     */
    public function toggleChecklistItem(int $taskId, int $index): ?bool
    {
        $task = $this->tasks->find($taskId);
        if (!$task instanceof Task) {
            return null;
        }
        $lines = array_values(array_filter(array_map('rtrim', explode("\n", (string) $task->checklist)), static fn (string $l) => trim($l) !== ''));
        if (!isset($lines[$index])) {
            return null;
        }
        $line = trim($lines[$index]);
        $done = preg_match('/^\[x\]\s*/i', $line) === 1;
        $text = trim((string) preg_replace('/^\[x\]\s*/i', '', $line));
        $lines[$index] = $done ? $text : '[x] ' . $text;
        $this->tasks->update($taskId, ['checklist' => implode("\n", $lines)]);

        return !$done;
    }

    /**
     * A chi tocca un'attivita' (es. la presentazione interna la fa Sara e non
     * il team leader): cambia solo questa, e la persona riceve l'avviso.
     */
    public function assign(int $taskId, ?int $userId): ?Task
    {
        $task = $this->tasks->find($taskId);
        if (!$task instanceof Task) {
            return null;
        }
        $this->tasks->update($taskId, ['assigned_user_id' => $userId]);
        if ($userId !== null && $userId !== (int) $task->assignedUserId && in_array('notifications', PackageCatalogService::installedNames(), true)) {
            $this->container->get(\App\Notifications\NotificationService::class)->notify(
                $userId,
                \App\Notifications\NotificationTypes::TASK_ASSIGNED,
                "Tocca a te: {$task->title}",
                null,
                '/attivita/' . $taskId,
                'tasks',
                $taskId
            );
        }

        return $this->tasks->find($taskId);
    }

    public function reopen(int $taskId): void
    {
        $task = $this->tasks->find($taskId);
        if (!$task instanceof Task) {
            return;
        }
        $this->tasks->update($taskId, ['stage' => 'da fare', 'completed_at' => null]);
        $this->afterChange($task);
    }

    /** Dopo un salvataggio dal form: la commessa collegata si riallinea. */
    public function afterChange(Task $task): void
    {
        if ($this->workOrders !== null && $task->entityType === WorkOrderService::ENTITY && $task->entityId !== null) {
            $this->workOrders->refresh((int) $task->entityId);
        }
    }

    private function createNextOccurrence(Task $task): ?Task
    {
        $interval = self::INTERVALS[$task->recurrence] ?? null;
        if ($interval === null) {
            return null;
        }

        $base = $task->day() ?? date('Y-m-d');
        $nextDay = date('Y-m-d', strtotime("{$base} {$interval}"));
        // Una ricorrente rimasta indietro non genera arretrati: riparte da oggi.
        while ($nextDay < date('Y-m-d')) {
            $nextDay = date('Y-m-d', strtotime("{$nextDay} {$interval}"));
        }
        $nextDay = Workdays::adjust($nextDay);
        $dueAt = null;
        if ($task->dueAt !== null) {
            $shift = strtotime($nextDay) - strtotime((string) $task->day());
            $dueAt = date('Y-m-d H:i:s', strtotime($task->dueAt) + $shift);
        }

        $id = $this->tasks->insert([
            'title' => $task->title,
            'description' => $task->description,
            'checklist' => $task->checklist !== null ? preg_replace('/^\s*\[x\]\s*/mi', '', $task->checklist) : null,
            'planned_date' => $nextDay,
            'due_at' => $dueAt,
            'priority' => $task->priority,
            'estimated_minutes' => $task->estimatedMinutes,
            'assigned_user_id' => $task->assignedUserId,
            'recurrence' => $task->recurrence,
            'stage' => 'da fare',
            'entity_type' => $task->entityType,
            'entity_id' => $task->entityId,
        ]);

        return $this->tasks->find($id);
    }
}
