<?php

declare(strict_types=1);

namespace App\Assistant;

use App\Billing\PaymentPlanService;
use App\Core\Container;
use App\Model\Customer;
use App\Model\CustomerService;
use App\Model\Service;
use App\Package\PackageCatalogService;
use App\Repository\CustomerServiceRepository;
use App\Repository\ServiceRepository;
use App\Repository\WorkOrderRepository;
use App\Repository\WorkOrderTypeRepository;
use App\Service\AuthService;
use App\Support\ItalianFormat as F;
use App\Work\CommessaService;
use App\Work\ProcessService;
use App\Work\ProjectStarter;
use App\Work\ServiceElements;

/**
 * I passi della chat sui servizi ("associa brand identity ad Azienda Test,
 * solo logo e social, e avvia il progetto"): nomi di servizio ed elementi
 * risolti sul listino, importo calcolato come nel form. Cio' che non si
 * capisce con certezza non si fa: si dice cosa manca.
 *
 * resolve() prepara il passo da confermare, describe() lo racconta,
 * run() lo esegue (chiamati da ActionPlanService).
 */
final class ServicePlanner
{
    public const ASSIGN = 'assign_service';
    public const START = 'start_project';
    public const MODES = ['solo', 'in aggiunta', 'senza', 'tutti'];
    public const PLANS = ['unica soluzione', 'acconto e saldo', 'rate'];

    public function __construct(private readonly Container $container)
    {
    }

    /**
     * @param array<string,mixed> $step il passo scritto dall'IA
     * @return array{data: ?array<string,mixed>, problem: ?string}
     */
    public function resolve(string $action, array $step, Customer $customer): array
    {
        $name = trim((string) ($step['service'] ?? ''));
        if ($action === self::START) {
            return $this->resolveStart($name, $customer);
        }
        if ($name === '') {
            return self::problem('quale servizio del listino?');
        }
        [$service, $problem] = $this->service($name);
        if ($service === null) {
            return self::problem($problem);
        }
        [$elementIds, $problem] = $this->elements($service, (array) ($step['elements'] ?? []), (string) ($step['elements_mode'] ?? ''));
        if ($problem !== null) {
            return self::problem($problem);
        }

        $start = !empty($step['start_project']);
        if ($start && !$this->hasProcess((int) $service->id)) {
            return self::problem("\u{ab}{$service->name}\u{bb} non ha un processo di lavoro: definiscilo in Amministrazione > Servizi, oppure chiedimi solo di associarlo");
        }
        if ($start && !$this->container->get(AuthService::class)->hasPermission('work_orders.create')) {
            return self::problem('non hai il permesso di avviare progetti');
        }

        $elements = $this->container->get(ServiceElements::class);
        $computed = $elements->pricing($service, $elementIds);
        $price = $computed ?? [
            'price' => $service->price !== null ? (float) $service->price : null,
            'setup_price' => $service->setupPrice !== null ? (float) $service->setupPrice : null,
            'billing_type' => $service->billingType ?: 'una tantum',
            'recurrence' => $service->recurrence,
        ];
        $said = isset($step['price']) && is_numeric($step['price']) && (float) $step['price'] > 0 ? round((float) $step['price'], 2) : null;
        if ($said !== null) {
            $price['price'] = $said;
        }
        $recurring = $price['billing_type'] !== 'una tantum';
        $plan = in_array($step['payment_plan'] ?? null, self::PLANS, true) ? $step['payment_plan'] : null;
        $deposit = isset($step['deposit_percent']) && is_numeric($step['deposit_percent']) && $step['deposit_percent'] > 0 && $step['deposit_percent'] < 100
            ? (float) $step['deposit_percent'] : null;
        $installments = isset($step['installments']) && (int) $step['installments'] >= 2 && (int) $step['installments'] <= 60 ? (int) $step['installments'] : null;
        if ($plan === 'rate' && $installments === null) {
            return self::problem('in quante rate?');
        }
        // Una commessa ha il suo acconto; un servizio associato e basta si paga come nel form.
        $plan ??= $deposit !== null || ($start && $price['billing_type'] !== 'ricorrente') ? 'acconto e saldo' : 'unica soluzione';

        $twin = null;
        foreach ($this->container->get(CustomerServiceRepository::class)->findByCustomer((int) $customer->id) as $sold) {
            if ((int) $sold->serviceId === (int) $service->id && in_array($sold->stage, ['attivo', CommessaService::IN_QUOTE, 'sospeso'], true)) {
                $twin = (string) $sold->stage;
            }
        }

        $unpriced = [];
        if ($said === null && $computed !== null) {
            $chosen = ServiceElements::parse($elementIds);
            foreach ($elements->forService((int) $service->id) as $element) {
                if ($element->price === null && in_array((int) $element->id, $chosen, true)) {
                    $unpriced[] = (string) $element->label;
                }
            }
        }

        return ['data' => [
            'serviceId' => (int) $service->id,
            'serviceName' => (string) $service->name,
            'elementIds' => $elementIds,
            'elementNames' => $elements->labels((int) $service->id, $elementIds),
            'unpriced' => $unpriced,
            'price' => $price['price'],
            'setupPrice' => $price['billing_type'] === 'entrambi' ? $price['setup_price'] : null,
            'billingType' => $price['billing_type'],
            'recurrence' => $recurring ? ($price['recurrence'] ?: 'mensile') : null,
            'costPrice' => $service->costPrice,
            'supplierId' => $service->supplierCustomerId,
            'paymentPlan' => $plan,
            'depositPercent' => $plan === 'acconto e saldo' ? ($deposit ?? 50.0) : null,
            'installments' => $plan === 'rate' ? $installments : null,
            'startProject' => $start,
            'commercial' => $start && $this->startsCommercial((int) $service->id),
            'twin' => $twin,
        ], 'problem' => null];
    }

    public function describe(array $step): string
    {
        $s = $step['sale'];
        if ($step['action'] === self::START) {
            return "Avvio il progetto di \u{ab}{$s['title']}\u{bb} per {$step['customer']}: fasi, squadra e avvisi";
        }
        $period = match ($s['recurrence']) { 'mensile' => ' al mese', 'trimestrale' => ' a trimestre', 'semestrale' => ' a semestre', 'annuale' => " all'anno", default => '' };
        $text = "Associo \u{ab}{$s['serviceName']}\u{bb} a {$step['customer']}";
        $text .= $s['elementNames'] !== [] ? ', con: ' . implode(', ', $s['elementNames']) : '';
        $text .= (float) $s['price'] > 0
            ? '. Importo ' . F::euro((float) $s['price']) . $period . ($s['setupPrice'] > 0 ? ' piu\' ' . F::euro((float) $s['setupPrice']) . " all'avvio" : '')
                . ($s['unpriced'] !== [] ? ' (senza prezzo nel listino: ' . implode(', ', $s['unpriced']) . ')' : '')
            : '. Importo da scrivere: nel listino non c\'e\' un prezzo';
        $text .= match ($s['paymentPlan']) {
            'acconto e saldo' => ', acconto ' . rtrim(rtrim(number_format((float) $s['depositPercent'], 2, ',', ''), '0'), ',') . '% e saldo',
            'rate' => ", in {$s['installments']} rate",
            default => '',
        };
        if ($s['startProject']) {
            $text .= '. Poi avvio il progetto: fasi, squadra e avvisi' . ($s['commercial'] ? '; i pagamenti partono quando il cliente accetta il preventivo' : '; i pagamenti partono da oggi');
        } else {
            $text .= (float) $s['price'] > 0 ? '. Attivo da oggi, con le sue scadenze di pagamento' : '. Attivo da oggi';
        }

        return $text . '.' . ($s['twin'] !== null ? " Attenzione: questo cliente ce l'ha gia' ({$s['twin']}), ne nasce un altro." : '');
    }

    /** @return array{done:string, open:string} */
    public function run(array $step): array
    {
        $s = $step['sale'];
        $repo = $this->container->get(CustomerServiceRepository::class);
        if ($step['action'] === self::START) {
            $sold = $repo->find((int) $s['soldId']);
            $project = $sold instanceof CustomerService ? $this->container->get(ProjectStarter::class)->fromService($sold) : null;

            return $project !== null && $project['ok']
                ? ['done' => $project['created'] ? 'progetto avviato' : "il progetto c'era gia'", 'open' => '/commesse/' . $project['id']]
                : ['done' => 'progetto NON avviato', 'open' => '/clienti/' . $step['customerId']];
        }

        $id = $repo->insert([
            'customer_id' => $step['customerId'],
            'service_id' => $s['serviceId'],
            'element_ids' => $s['elementIds'],
            'title' => mb_substr($s['serviceName'], 0, 190),
            'stage' => 'attivo',
            'billing_type' => $s['billingType'],
            'recurrence' => $s['recurrence'],
            'price' => $s['price'] ?? 0,
            'setup_price' => $s['setupPrice'],
            'cost_price' => $s['costPrice'],
            'supplier_customer_id' => $s['supplierId'],
            'start_date' => date('Y-m-d'),
            'auto_renew' => 0,
            'notice_days' => 21,
            'payment_plan' => $s['paymentPlan'],
            'deposit_percent' => $s['depositPercent'],
            'installments_count' => $s['installments'],
            'payment_method' => 'bonifico',
            'notes' => "Associato dalla chat dell'assistente.",
        ]);
        $project = null;
        if ($s['startProject']) {
            $project = $this->container->get(ProjectStarter::class)->fromService($repo->find($id));
        }
        // Con la trattativa aperta il servizio e' "in preventivo": il piano non crea scadenze, nascono all'accettazione.
        if ((float) $s['price'] > 0) {
            $this->container->get(PaymentPlanService::class)->createInitialPlan($id);
        }

        return [
            'done' => "servizio \u{ab}{$s['serviceName']}\u{bb} associato" . ($project === null ? '' : ($project['ok'] ? ' e progetto avviato' : ', ma progetto NON avviato')),
            'open' => $project !== null && $project['ok'] ? '/commesse/' . $project['id'] : '/servizi-clienti/' . $id,
        ];
    }

    /** "Avvia il progetto della brand identity di Rossi": il servizio venduto che aspetta il suo progetto. */
    private function resolveStart(string $name, Customer $customer): array
    {
        $orders = $this->container->get(WorkOrderRepository::class);
        $catalog = $this->container->get(ServiceRepository::class);
        $named = static fn (CustomerService $s): bool => $name === '' || self::matches($name, (string) $s->title)
            || ($s->serviceId !== null && self::matches($name, (string) $catalog->find((int) $s->serviceId)?->name));
        $active = array_filter(
            $this->container->get(CustomerServiceRepository::class)->findByCustomer((int) $customer->id),
            static fn (CustomerService $s) => in_array($s->stage, ['attivo', CommessaService::IN_QUOTE], true) && $named($s)
        );
        $what = $name !== '' ? "\u{ab}{$name}\u{bb}" : 'un servizio';
        if ($active === []) {
            return self::problem("{$customer->displayName()} non ha {$what}: prima va associato");
        }
        $waiting = array_values(array_filter($active, static fn (CustomerService $s) => $orders->findByCustomerService((int) $s->id) === null));
        if ($waiting === []) {
            return self::problem("il progetto di {$what} per {$customer->displayName()} c'e' gia'");
        }
        $ready = array_values(array_filter($waiting, fn (CustomerService $s) => $s->serviceId !== null && $this->hasProcess((int) $s->serviceId)));
        if ($ready === []) {
            return self::problem("{$what} non ha un processo di lavoro: definiscilo in Amministrazione > Servizi");
        }
        if (count($ready) > 1) {
            return self::problem('di quale servizio? ' . implode(', ', array_map(static fn (CustomerService $s) => "\u{ab}{$s->title}\u{bb}", $ready)));
        }

        return ['data' => ['soldId' => (int) $ready[0]->id, 'title' => (string) $ready[0]->title], 'problem' => null];
    }

    /** @return array{0:?Service, 1:?string} */
    private function service(string $name): array
    {
        $all = array_values(array_filter($this->container->get(ServiceRepository::class)->findAll(), static fn (Service $s) => $s->stage !== 'non disponibile'));
        $exact = array_values(array_filter($all, static fn (Service $s) => self::normal((string) $s->name) === self::normal($name)));
        $found = $exact !== [] ? $exact : array_values(array_filter($all, static fn (Service $s) => self::matches($name, (string) $s->name)));
        if (count($found) === 1) {
            return [$found[0], null];
        }

        return [null, $found === []
            ? "non trovo \u{ab}{$name}\u{bb} nel listino dei servizi"
            : "quale servizio? " . implode(', ', array_map(static fn (Service $s) => "\u{ab}{$s->name}\u{bb}", array_slice($found, 0, 5)))];
    }

    /**
     * Gli elementi detti a parole, sul listino. Uno che non si trova ferma
     * il passo: cambierebbe quello che si vende e quanto costa.
     *
     * @param array<int,mixed> $names
     * @return array{0:?string, 1:?string} la scelta da salvare, il problema
     */
    private function elements(Service $service, array $names, string $mode): array
    {
        $elements = $this->container->get(ServiceElements::class);
        $available = $elements->forService((int) $service->id);
        $names = array_values(array_filter(array_map(static fn ($n) => is_scalar($n) ? trim((string) $n) : '', $names)));
        if ($available === []) {
            return $names === [] ? [null, null] : [null, "\u{ab}{$service->name}\u{bb} non ha elementi da scegliere"];
        }
        if ($mode === 'tutti') {
            return [implode(',', array_keys($available)), null];
        }
        $defaults = $elements->defaults((int) $service->id);
        if ($names === []) {
            return [$defaults, null];
        }

        $ids = [];
        foreach ($names as $name) {
            $exact = array_filter($available, static fn ($e) => self::normal((string) $e->label) === self::normal($name));
            $found = $exact !== [] ? $exact : array_filter($available, static fn ($e) => self::matches($name, (string) $e->label));
            // "I biglietti da visita" stanno dentro "Applicazioni": lo dice la descrizione.
            $found = $found !== [] ? $found : array_filter($available, static fn ($e) => self::matches($name, (string) $e->description));
            if (count($found) !== 1) {
                $list = implode(', ', array_map(static fn ($e) => (string) $e->label, $found !== [] ? $found : $available));

                return [null, $found === [] ? "\u{ab}{$name}\u{bb} non e' tra gli elementi di {$service->name} ({$list})" : "con \u{ab}{$name}\u{bb} quale intendi? {$list}"];
            }
            $ids[] = (int) array_key_first($found);
        }

        if ($mode === 'senza') {
            foreach ($ids as $id) {
                if ((int) $available[$id]->alwaysIncluded === 1) {
                    return [null, "{$available[$id]->label} e' obbligatorio in {$service->name}"];
                }
            }
            $chosen = array_diff(ServiceElements::parse($defaults), $ids);
        } else {
            $chosen = $mode === 'in aggiunta' ? array_merge(ServiceElements::parse($defaults), $ids) : $ids;
        }

        // Gli obbligatori entrano sempre; senza nessuno scelto, solo loro.
        $required = array_keys(array_filter($available, static fn ($e) => (int) $e->alwaysIncluded === 1));

        return [$elements->normalize((int) $service->id, implode(',', array_merge($required, $chosen))), null];
    }

    private function hasProcess(int $serviceId): bool
    {
        if (!in_array('work_orders', PackageCatalogService::installedNames(), true)) {
            return false;
        }
        $type = $this->container->get(WorkOrderTypeRepository::class)->findByService($serviceId);

        return $type !== null && $type->stage !== 'non in uso';
    }

    private function startsCommercial(int $serviceId): bool
    {
        $type = $this->container->get(WorkOrderTypeRepository::class)->findByService($serviceId);

        return $type !== null && $this->container->get(ProcessService::class)->startsCommercial((int) $type->id);
    }

    /** Tutte le parole dette ci sono, come parole intere ("logo" non e' "catalogo"). */
    private static function matches(string $said, string $text): bool
    {
        $words = array_filter(explode(' ', self::normal($said)), static fn (string $w) => !in_array($w, ['il', 'lo', 'la', 'i', 'gli', 'le', 'un', 'una', 'di', 'da', 'del', 'della', 'e', 'servizio'], true));

        return $words !== [] && array_diff($words, explode(' ', self::normal($text))) === [];
    }

    private static function normal(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)));
    }

    /** @return array{data: null, problem: string} */
    private static function problem(?string $text): array
    {
        return ['data' => null, 'problem' => (string) $text];
    }
}
