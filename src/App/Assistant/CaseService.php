<?php

declare(strict_types=1);

namespace App\Assistant;

use App\Core\Container;
use App\Model\AssistantCase;
use App\Model\Customer;
use App\Notifications\NotificationService;
use App\Notifications\NotificationTypes;
use App\Package\PackageCatalogService;
use App\Repository\AssistantCaseRepository;
use App\Repository\CustomerRepository;
use App\Repository\PermissionRepository;
use App\Repository\UserRepository;
use App\Support\ItalianFormat as F;

/**
 * Il coordinatore: mette insieme quello che i colleghi vedono dello stesso
 * cliente. Rita vede un pagamento in ritardo, Nora un progetto fermo, Teo
 * un cliente scontento, Ada un preventivo che aspetta: da soli sono
 * avvisi, insieme sono un cliente da guardare con un piano (prima la
 * telefonata, poi il sollecito; niente proposte di vendita adesso).
 *
 * - evaluate(): i casi di adesso, calcolati dalle cose di oggi (niente da
 *   tenere allineato). Un caso si apre con almeno due segnali che pesano
 *   (o uno molto pesante, es. un pagamento scaduto da piu' di 15 giorni):
 *   un pagamento in ritardo e basta resta di Rita.
 * - arbitrate(): le regole tra colleghi sulle cose di oggi. Ai clienti con
 *   un caso non si propongono servizi o periodi forti; se il cliente e'
 *   anche scontento, il sollecito non parte da solo.
 * - sync(): il giro programmato salva i casi (assistant_cases) e li
 *   aggiorna solo quando cambia qualcosa, con la storia; avvisa chi segue
 *   il cliente e la direzione quando un caso si apre o peggiora, mai a
 *   ogni giro.
 *
 * Calcoli e regole sono qui, in PHP: l'AI non decide chi e' a rischio.
 */
final class CaseService
{
    /** Quanto pesa ogni segnale, di quale collega e', come si chiama. */
    public const SIGNALS = [
        'payment_late' => ['weight' => 3, 'agent' => 'money', 'label' => 'Pagamento in ritardo'],
        'payment_very_late' => ['weight' => 2, 'agent' => 'money', 'label' => 'Ritardo lungo'],
        'mood' => ['weight' => 3, 'agent' => 'customers', 'label' => 'Scontento'],
        'results' => ['weight' => 2, 'agent' => 'customers', 'label' => 'Risultati scarsi'],
        'client_no_answer' => ['weight' => 2, 'agent' => 'projects', 'label' => 'Non risponde su un progetto'],
        'work_missing' => ['weight' => 2, 'agent' => 'projects', 'label' => 'Lavoro in ritardo per una data'],
        'project_stale' => ['weight' => 1, 'agent' => 'projects', 'label' => 'Progetto fermo'],
        'quote_no_answer' => ['weight' => 1, 'agent' => 'sales', 'label' => 'Preventivo senza risposta'],
        'customer_silent' => ['weight' => 1, 'agent' => 'customers', 'label' => 'Non lo sentite da un po\''],
        'renewal_soon' => ['weight' => 1, 'agent' => 'money', 'label' => 'Rinnovo vicino'],
    ];

    /** Le idee di vendita che si tengono da parte quando il cliente ha problemi aperti. */
    private const SALES = ['service_idea', 'seasonal'];
    /** Segnali che da soli non sono un problema: contano solo insieme ad altri. */
    private const CONTEXT_ONLY = ['renewal_soon', 'payment_very_late'];
    private const OPEN_SCORE = 3;
    private const OPEN_ALONE = 4;
    private const CRITICAL = 6;
    /** Quanto vale l'umore dell'ultimo contatto (entro MOOD_DAYS). */
    private const MOOD_DAYS = 60;

    /** @var array<int, array<string,mixed>>|null i casi dell'ultimo arbitrate() */
    private ?array $current = null;

    public function __construct(private readonly Container $container)
    {
    }

    /**
     * Le regole tra colleghi sulle cose di oggi.
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    public function arbitrate(array $items, string $today): array
    {
        $cases = $this->evaluate($items, $today);
        $this->current = $cases;
        if ($cases === []) {
            return $items;
        }
        $out = [];
        foreach ($items as $item) {
            $cid = isset($item['customerId']) ? (int) $item['customerId'] : 0;
            $case = $cases[$cid] ?? null;
            if ($case === null) {
                $out[] = $item;
                continue;
            }
            if (in_array($item['rule'], self::SALES, true)) {
                continue;
            }
            if ($item['rule'] === 'payment_late' && $case['relation']) {
                // Cliente scontento: prima si parla, il sollecito non parte da solo.
                if (($item['autonomy'] ?? null) === AssistantRules::AUTONOMY_AUTO) {
                    $item['autonomy'] = AssistantRules::AUTONOMY_CONFIRM;
                }
                $item['why'] .= ' Prima sentilo: ' . self::lc($case['relationWhy']) . '.';
            }
            $item['caseLevel'] = $case['level'];
            $out[] = $item;
        }

        return $out;
    }

    /**
     * I casi di adesso, per cliente, dal piu' grave.
     *
     * @param list<array<string,mixed>> $items
     * @return array<int, array<string,mixed>>
     */
    public function evaluate(array $items, string $today): array
    {
        $installed = PackageCatalogService::installedNames();
        $byCustomer = [];
        $suppressed = [];
        foreach ($items as $item) {
            $cid = isset($item['customerId']) ? (int) $item['customerId'] : 0;
            if ($cid <= 0) {
                continue;
            }
            if (in_array($item['rule'], self::SALES, true)) {
                $suppressed[$cid] = ($suppressed[$cid] ?? 0) + 1;
                continue;
            }
            $code = (string) $item['rule'];
            if (!isset(self::SIGNALS[$code])) {
                continue;
            }
            // Un segnale per cliente e regola (lo stesso arriva a piu' persone).
            $byCustomer[$cid][$code] ??= [
                'code' => $code,
                'detail' => (string) $item['title'],
                'why' => (string) $item['why'],
                'href' => $item['href'] ?? null,
                'orderId' => $item['orderId'] ?? null,
                'what' => $item['proposal']['what'] ?? null,
                'when' => $item['when'] ?? null,
            ];
        }

        // L'umore e i risultati vengono dal registro dei contatti e dai servizi, non dalle regole.
        if (in_array('client_health', $installed, true)) {
            $last = $this->container->get(\App\Repository\CustomerTouchpointRepository::class)->lastPerCustomer();
            foreach ($last as $cid => $touch) {
                $days = F::daysFrom($today, (string) $touch->contactDate);
                if ($days <= self::MOOD_DAYS && in_array($touch->mood, ['scontento', 'freddo'], true)) {
                    $byCustomer[(int) $cid]['mood'] = [
                        'code' => 'mood',
                        'label' => $touch->mood === 'scontento' ? 'Scontento' : 'Freddo',
                        'weight' => $touch->mood === 'scontento' ? 3 : 2,
                        'detail' => "L'ultima volta era {$touch->mood}" . (trim((string) $touch->summary) !== '' ? ": \u{ab}" . mb_strimwidth(trim((string) $touch->summary), 0, 90, "\u{2026}") . "\u{bb}" : ''),
                        'why' => F::relativeDays((string) $touch->contactDate, $today) . '.',
                        'href' => '/clienti/' . $cid,
                    ];
                }
            }
        }
        if (in_array('customer_services', $installed, true)) {
            foreach ($this->container->get(\App\Repository\CustomerServiceRepository::class)->findActive() as $service) {
                if (($service->results ?? null) === 'scarsi') {
                    $byCustomer[(int) $service->customerId]['results'] ??= [
                        'code' => 'results',
                        'detail' => "Risultati scarsi su \u{ab}{$service->title}\u{bb}",
                        'why' => '',
                        'href' => '/servizi-clienti/' . $service->id,
                    ];
                }
            }
        }

        $customers = $this->container->get(CustomerRepository::class);
        $followUp = $this->container->get(\App\Customers\CustomerFollowUpService::class);
        $cases = [];
        foreach ($byCustomer as $cid => $signals) {
            $score = 0;
            $problems = 0;
            foreach ($signals as $code => &$signal) {
                $signal += ['label' => self::SIGNALS[$code]['label'], 'weight' => self::SIGNALS[$code]['weight']];
                $signal['agent'] = self::SIGNALS[$code]['agent'];
                $score += (int) $signal['weight'];
                if (!in_array($code, self::CONTEXT_ONLY, true)) {
                    $problems++;
                }
            }
            unset($signal);
            if ($problems === 0 || $score < self::OPEN_SCORE || ($problems < 2 && $score < self::OPEN_ALONE)) {
                continue;
            }
            $customer = $customers->find((int) $cid);
            if (!$customer instanceof Customer) {
                continue;
            }
            uasort($signals, static fn (array $a, array $b) => $b['weight'] <=> $a['weight']);
            $owner = $followUp->ownerOf($customer);
            $relation = isset($signals['mood']) || isset($signals['results']);
            $cases[(int) $cid] = [
                'customerId' => (int) $cid,
                'name' => $customer->displayName(),
                'href' => '/clienti/' . $cid,
                'owner' => $owner,
                'score' => $score,
                'level' => $score >= self::CRITICAL ? 'critico' : 'da seguire',
                'relation' => $relation,
                'relationWhy' => isset($signals['mood']) ? (string) $signals['mood']['detail'] : (isset($signals['results']) ? (string) $signals['results']['detail'] : ''),
                'signals' => array_values($signals),
                'plan' => $this->plan($customer, $signals, $owner, $suppressed[(int) $cid] ?? 0),
            ];
        }
        uasort($cases, static fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return $cases;
    }

    /**
     * Il piano: in che ordine fare le cose, perche' i segnali si toccano.
     *
     * @param array<string, array<string,mixed>> $signals
     * @return list<array{text:string, agent:string}>
     */
    private function plan(Customer $customer, array $signals, ?int $owner, int $suppressed): array
    {
        $who = $owner !== null ? $this->firstName($owner) : null;
        $paying = isset($signals['payment_late']);
        $relation = isset($signals['mood']) || isset($signals['results']);
        $troubles = $paying || $relation;
        $orders = [];
        foreach (['client_no_answer', 'work_missing', 'project_stale'] as $code) {
            if (isset($signals[$code]['orderId'])) {
                $orders[(int) $signals[$code]['orderId']] = true;
            }
        }
        $titles = $orders !== [] && in_array('work_orders', PackageCatalogService::installedNames(), true)
            ? $this->container->get(\App\Repository\WorkOrderRepository::class)->titlesByIds(array_keys($orders))
            : [];
        $title = static fn (array $s) => isset($s['orderId'], $titles[(int) $s['orderId']]) ? "\u{ab}" . $titles[(int) $s['orderId']] . "\u{bb}" : 'il progetto';
        $steps = [];

        if ($relation) {
            $meet = isset($signals['mood']) && ($signals['mood']['label'] ?? '') === 'Scontento';
            $steps[] = ['agent' => 'customers', 'text' => ($meet ? 'Un incontro' : 'Una telefonata') . ($who ? " di {$who}" : '') . ': capire cosa non va, prima di ogni altra cosa.'];
        }
        if ($paying) {
            $what = (string) ($signals['payment_late']['what'] ?? 'il pagamento');
            $steps[] = $relation
                ? ['agent' => 'money', 'text' => "Il sollecito ({$what}) dopo averlo sentito, non prima: Rita non lo manda da sola."]
                : ['agent' => 'money', 'text' => "Il sollecito ({$what}): Rita l'ha preparato, va riletto e mandato."];
        }
        if (isset($signals['payment_very_late']) && $orders !== []) {
            $steps[] = ['agent' => 'money', 'text' => 'Direzione: decidere se continuare ' . implode(', ', array_map(static fn ($id) => isset($titles[$id]) ? "\u{ab}{$titles[$id]}\u{bb}" : 'il progetto', array_keys($orders))) . " finche' non paga."];
        }
        if (isset($signals['client_no_answer'])) {
            $s = $signals['client_no_answer'];
            $steps[] = $troubles
                ? ['agent' => 'projects', 'text' => 'Su ' . $title($s) . ' aspettiamo lui: chiedetelo quando lo sentite, non con un\'altra email.']
                : ['agent' => 'projects', 'text' => 'Su ' . $title($s) . ' aspettiamo lui: ' . self::lc(rtrim((string) $s['why'], '.')) . '. Nora ha il sollecito pronto.'];
        }
        foreach (['work_missing', 'project_stale'] as $code) {
            if (isset($signals[$code])) {
                $steps[] = ['agent' => 'projects', 'text' => 'Rimettere in moto ' . $title($signals[$code]) . ': ' . self::lc(rtrim((string) $signals[$code]['why'], '.')) . '.'];
                break;
            }
        }
        if (isset($signals['quote_no_answer'])) {
            $steps[] = $troubles
                ? ['agent' => 'sales', 'text' => "Il preventivo che aspetta: non insistete finche' il resto non e' a posto."]
                : ['agent' => 'sales', 'text' => 'Il preventivo che aspetta: risentitelo, Ada ha il messaggio pronto.'];
        }
        if (isset($signals['renewal_soon'])) {
            $service = preg_match('/^Si rinnova (.+): /u', (string) $signals['renewal_soon']['detail'], $m) ? "\u{ab}{$m[1]}\u{bb}" : 'il servizio';
            $steps[] = ['agent' => 'money', 'text' => "Il rinnovo di {$service} " . self::lc((string) ($signals['renewal_soon']['when'] ?? 'presto')) . ": parlatene quando il resto e' sistemato, e' il momento in cui un cliente scontento se ne va."];
        }
        if (isset($signals['customer_silent']) && !$relation) {
            $steps[] = ['agent' => 'customers', 'text' => 'Fatevi sentire' . ($who ? " ({$who})" : '') . ": e' da un po' che non lo sentite."];
        }
        if ($suppressed > 0) {
            $steps[] = ['agent' => 'ideas', 'text' => 'Niente proposte nuove per ora: Leo tiene da parte ' . ($suppressed === 1 ? "un'idea" : "{$suppressed} idee") . ' per quando il cliente sta bene.'];
        }

        return $steps;
    }

    /**
     * Il giro programmato: salva i casi, ne scrive la storia, avvisa solo
     * quando un caso si apre o peggiora. Usa i casi dell'ultimo arbitrate().
     *
     * @return array{opened:int, changed:int, closed:int}
     */
    public function sync(string $today): array
    {
        $result = ['opened' => 0, 'changed' => 0, 'closed' => 0];
        if ($this->current === null || !$this->isAvailable()) {
            return $result;
        }
        $repo = $this->container->get(AssistantCaseRepository::class);
        $open = $repo->openByCustomer();
        $now = date('Y-m-d H:i:s');
        $notify = $this->container->get(NotificationService::class);

        foreach ($this->current as $cid => $case) {
            $codes = array_column($case['signals'], 'code');
            $labels = array_combine($codes, array_column($case['signals'], 'label'));
            $data = [
                'user_id' => $case['owner'],
                'level' => $case['level'],
                'score' => $case['score'],
                'signals' => json_encode(array_map(static fn (array $s) => array_intersect_key($s, array_flip(['code', 'label', 'agent', 'detail', 'why', 'href'])), $case['signals']), JSON_UNESCAPED_UNICODE),
                'plan' => json_encode($case['plan'], JSON_UNESCAPED_UNICODE),
            ];
            $existing = $open[$cid] ?? null;
            if (!$existing instanceof AssistantCase) {
                $repo->insert($data + [
                    'customer_id' => $cid,
                    'stage' => 'aperto',
                    'opened_at' => $now,
                    'changed_at' => $now,
                    'history' => json_encode([['at' => $now, 'text' => 'Aperto: ' . mb_strtolower(implode(', ', $labels)) . '.']], JSON_UNESCAPED_UNICODE),
                ]);
                $this->announce($notify, $case, 'Da guardare: ' . $case['name'], implode(' · ', $labels) . '. ' . ($case['plan'][0]['text'] ?? ''));
                $result['opened']++;
                continue;
            }
            $before = array_column($existing->signalList(), 'code');
            $added = array_values(array_diff($codes, $before));
            $gone = array_values(array_diff($before, $codes));
            $worse = $existing->level !== 'critico' && $case['level'] === 'critico';
            if ($added === [] && $gone === [] && $existing->level === $case['level']) {
                // Niente di nuovo: si aggiornano i dettagli (giorni, importi), non la storia.
                $repo->update((int) $existing->id, $data);
                continue;
            }
            $oldLabels = array_column($existing->signalList(), 'label', 'code');
            $history = $existing->historyList();
            $parts = array_filter([
                $added !== [] ? 'in piu\': ' . mb_strtolower(implode(', ', array_map(static fn ($c) => $labels[$c], $added))) : null,
                $gone !== [] ? 'risolto: ' . mb_strtolower(implode(', ', array_map(static fn ($c) => $oldLabels[$c] ?? $c, $gone))) : null,
                $existing->level !== $case['level'] ? 'ora ' . $case['level'] : null,
            ]);
            $history[] = ['at' => $now, 'text' => ucfirst(implode('; ', $parts)) . '.'];
            $repo->update((int) $existing->id, $data + ['changed_at' => $now, 'history' => json_encode($history, JSON_UNESCAPED_UNICODE)]);
            if ($added !== [] || $worse) {
                $this->announce($notify, $case, ($worse ? 'Peggiora: ' : 'Novita\' su ') . $case['name'], ucfirst(end($history)['text']) . ' ' . ($case['plan'][0]['text'] ?? ''));
            }
            $result['changed']++;
        }

        foreach ($open as $cid => $case) {
            if (isset($this->current[$cid])) {
                continue;
            }
            $history = $case->historyList();
            $history[] = ['at' => $now, 'text' => "Chiuso: non c'e' piu' niente da guardare insieme."];
            $repo->update((int) $case->id, ['stage' => 'chiuso', 'closed_at' => $now, 'changed_at' => $now, 'history' => json_encode($history, JSON_UNESCAPED_UNICODE)]);
            $result['closed']++;
        }

        return $result;
    }

    /**
     * I casi che una persona vede: tutti con il quadro dell'agenzia, gli
     * altri solo i clienti che seguono. Chi non vede i soldi non vede gli importi.
     *
     * @return list<array<string,mixed>>
     */
    public function forViewer(int $userId, string $today): array
    {
        if ($this->current === null) {
            return [];
        }
        $overview = $this->can($userId, 'assistant.overview');
        $money = $this->can($userId, 'installments.view');
        $saved = $this->isAvailable() ? $this->container->get(AssistantCaseRepository::class)->openByCustomer() : [];
        $colleagues = $this->colleagues();
        $result = [];
        foreach ($this->current as $cid => $case) {
            if (!$overview && $case['owner'] !== $userId) {
                continue;
            }
            $row = $saved[$cid] ?? null;
            $since = $row instanceof AssistantCase ? substr((string) $row->openedAt, 0, 10) : $today;
            $result[] = [
                'customerId' => $cid,
                'name' => $case['name'],
                'href' => $case['href'],
                'level' => $case['level'],
                'since' => $since === $today ? 'da oggi' : 'da ' . F::plural(F::daysFrom($today, $since), 'giorno', 'giorni'),
                'owner' => $case['owner'] !== null ? ($case['owner'] === $userId ? 'Lo segui tu' : 'Lo segue ' . $this->firstName((int) $case['owner'])) : 'Nessuno lo segue',
                'signals' => array_map(static fn (array $s) => [
                    'label' => $s['label'],
                    'agent' => $s['agent'],
                    'who' => $colleagues[$s['agent']]['name'] ?? null,
                    'color' => $colleagues[$s['agent']]['color'] ?? null,
                    'detail' => !$money && $s['agent'] === 'money' ? null : $s['detail'],
                    'href' => !$money && $s['agent'] === 'money' ? null : ($s['href'] ?? null),
                ], $case['signals']),
                'plan' => array_values(array_map(
                    static fn (array $p) => (!$money && $p['agent'] === 'money' ? ['agent' => 'money', 'text' => "Pagamenti: se ne occupa l'amministrazione."] : $p)
                        + ['who' => $colleagues[$p['agent']]['name'] ?? null, 'color' => $colleagues[$p['agent']]['color'] ?? null],
                    $case['plan']
                )),
                'history' => $row instanceof AssistantCase ? array_map(static fn (array $h) => ['when' => F::shortDate(substr((string) $h['at'], 0, 10), $today), 'text' => $h['text']], array_reverse($row->historyList())) : [],
            ];
        }

        return $result;
    }

    /** @return array<string,string> collega => nome (con i nomi del progetto) */
    public function colleagueNames(): array
    {
        return array_map(static fn (array $c) => $c['name'], $this->colleagues());
    }

    /** @return array<string, array{name:string, color:string}> */
    public function colleagues(): array
    {
        $config = (array) ($this->container->get(\App\Core\Config::class)->get('assistant.colleagues') ?? []);
        $result = [];
        foreach (AssistantRules::COLLEAGUES as $key => $meta) {
            $result[$key] = ['name' => (string) ($config[$key]['name'] ?? $meta['name']), 'color' => (string) ($config[$key]['color'] ?? $meta['color'])];
        }

        return $result;
    }

    /** La prima lettera minuscola (il resto no: dentro ci sono nomi). */
    private static function lc(string $text): string
    {
        return mb_strtolower(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    public function isAvailable(): bool
    {
        try {
            return $this->container->get(\App\Service\DbService::class)->pdo()->query("SHOW TABLES LIKE 'assistant_cases'")->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Avvisa chi segue il cliente e chi ha il quadro dell'agenzia. */
    private function announce(NotificationService $notify, array $case, string $title, string $body): void
    {
        $to = array_unique(array_filter(array_merge([$case['owner']], $this->usersWith('assistant.overview'))));
        foreach ($to as $userId) {
            $notify->notify((int) $userId, NotificationTypes::ASSISTANT_CASE, $title, $body, $case['href'], 'customers', (int) $case['customerId']);
        }
    }

    /** @var array<int, list<string>> */
    private array $permissionsOf = [];
    /** @var array<int,string>|null */
    private ?array $firstNames = null;

    public function can(int $userId, string $permission): bool
    {
        if (!isset($this->permissionsOf[$userId])) {
            $user = $this->container->get(UserRepository::class)->find($userId);
            $this->permissionsOf[$userId] = $user !== null
                ? $this->container->get(PermissionRepository::class)->findEffectiveCodesForUser($userId, (int) $user->profileId)
                : [];
        }

        return in_array($permission, $this->permissionsOf[$userId], true);
    }

    /** @return list<int> */
    public function usersWith(string $permission): array
    {
        $ids = [];
        foreach ($this->container->get(UserRepository::class)->findAll([], 'id') as $user) {
            if ($this->can((int) $user->id, $permission)) {
                $ids[] = (int) $user->id;
            }
        }

        return $ids;
    }

    private function firstName(int $userId): string
    {
        if ($this->firstNames === null) {
            $this->firstNames = [];
            foreach ($this->container->get(UserRepository::class)->findAll() as $user) {
                $this->firstNames[(int) $user->id] = trim((string) $user->firstName) !== '' ? (string) $user->firstName : (string) $user->username;
            }
        }

        return $this->firstNames[$userId] ?? '—';
    }
}
