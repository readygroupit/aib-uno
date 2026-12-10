<?php

declare(strict_types=1);

namespace App\Assistant;

use App\Core\Config;
use App\Core\Container;
use App\Model\AssistantAction;
use App\Notifications\NotificationService;
use App\Notifications\NotificationTypes;
use App\Package\PackageCatalogService;
use App\Repository\AssistantActionRepository;
use App\Repository\AssistantCaseRepository;
use App\Repository\UserRepository;
use App\Service\AiService;
use App\Service\MailService;
use App\Support\ItalianFormat as F;

/**
 * Il riepilogo del mattino e il resoconto della settimana: l'assistente
 * dice per primo cosa conta, senza che nessuno lo cerchi.
 *
 * - morning(): per ruolo. Ognuno vede le sue cose di oggi; chi ha il
 *   quadro dell'agenzia (assistant.overview) anche i numeri (scaduto da
 *   incassare, in arrivo, clienti da guardare, decisioni) e tutti i casi.
 *   In home ogni volta; per email nei giorni lavorativi verso le 8, solo
 *   se c'e' qualcosa.
 * - weekly(): la settimana passata per la direzione: incassi, clienti da
 *   guardare, progetti, preventivi, cosa ha fatto l'assistente. Il lunedi'
 *   per email e sempre in /assistente/settimana.
 *
 * I numeri li calcola il PHP; l'AI scrive solo le due righe "in breve"
 * del resoconto, partendo da quei numeri (senza AI, un testo di riserva).
 */
final class BriefingService
{
    public const MORNING_HOUR = 8;
    private const MORNING_UNTIL = 11;
    private const EMAIL_ITEMS = 8;

    private string $today;

    public function __construct(private readonly Container $container)
    {
        $this->today = date('Y-m-d');
    }

    public function setToday(string $date): void
    {
        $this->today = $date;
        $this->assistant()->setToday($date);
    }

    /**
     * Il mattino di una persona.
     *
     * @param list<array<string,mixed>>|null $all le cose di oggi per tutti, se gia' calcolate
     * @return array{greeting:string, summary:string, numbers:list<array<string,mixed>>, cases:list<array<string,mixed>>, items:list<array<string,mixed>>, ready:int, count:int}
     */
    public function morning(int $userId, ?array $all = null): array
    {
        $assistant = $this->assistant();
        $all ??= $assistant->collect(null);
        $items = $assistant->briefItems($userId, $all);
        $cases = $this->cases()->forViewer($userId, $this->today);
        $ready = count($this->container->get(AssistantActionRepository::class)->openProposalsFor($userId));
        $overview = $this->cases()->can($userId, 'assistant.overview');

        $user = $this->container->get(UserRepository::class)->find($userId);
        $first = $user !== null && trim((string) $user->firstName) !== '' ? (string) $user->firstName : '';
        $hour = (int) date('G');
        $greeting = ($hour < 13 ? 'Buongiorno' : ($hour < 18 ? 'Buon pomeriggio' : 'Buonasera')) . ($first !== '' ? ", {$first}" : '');

        $today = count(array_filter($items, static fn (array $i) => $i['urgency'] === 'oggi' && $i['section'] !== 'decide'));
        $decide = count(array_filter($items, static fn (array $i) => $i['section'] === 'decide'));
        $soon = count(array_filter($items, static fn (array $i) => $i['urgency'] === 'presto'));
        $critical = count(array_filter($cases, static fn (array $c) => $c['level'] === 'critico'));
        $parts = array_filter([
            $decide > 0 ? F::plural($decide, 'cosa da decidere', 'cose da decidere') : null,
            $today > 0 ? F::plural($today, 'cosa da fare oggi', 'cose da fare oggi') : null,
            $ready > 0 ? F::plural($ready, 'messaggio pronto', 'messaggi pronti') . ' da rileggere' : null,
            $soon > 0 ? $soon . ' in arrivo' : null,
        ]);
        $summary = $parts !== [] ? 'Hai ' . self::join($parts) . '.' : 'Niente di urgente per te, oggi.';
        if ($cases !== []) {
            $summary .= ' ' . ($overview ? '' : 'Tra i tuoi clienti, ') . F::plural(count($cases), 'cliente da guardare', 'clienti da guardare')
                . ($critical > 0 ? " ({$critical} " . ($critical === 1 ? 'critico' : 'critici') . ')' : '') . '.';
        }

        return [
            'greeting' => $greeting,
            'summary' => $summary,
            'numbers' => $overview ? $this->numbers($cases, $decide + $ready) : [],
            'cases' => $cases,
            'items' => $items,
            'ready' => $ready,
            'count' => count($items) + count($cases),
        ];
    }

    /**
     * I numeri del mattino per la direzione.
     *
     * @param list<array<string,mixed>> $cases
     * @return list<array{label:string, value:string, note:?string, tone:string, href:?string}>
     */
    private function numbers(array $cases, int $decisions): array
    {
        $numbers = [];
        if (in_array('installments', PackageCatalogService::installedNames(), true)) {
            $repo = $this->container->get(\App\Repository\InstallmentRepository::class);
            $overdue = 0.0;
            $who = 0;
            foreach ($repo->openSummaryByCustomer($this->today) as $row) {
                if ($row['overdue'] > 0) {
                    $overdue += $row['overdue'];
                    $who++;
                }
            }
            $week = date('Y-m-d', strtotime($this->today . ' +7 days'));
            $coming = 0.0;
            foreach ($repo->findOpenUntil($week) as $installment) {
                if ((string) $installment->dueDate >= $this->today) {
                    $coming += (float) $installment->amount;
                }
            }
            $numbers[] = ['label' => 'Scaduto da incassare', 'value' => F::euro($overdue), 'note' => $who > 0 ? F::plural($who, 'cliente', 'clienti') : 'nessuno in ritardo', 'tone' => $overdue > 0 ? 'danger' : 'success', 'href' => '/scadenzario'];
            $numbers[] = ['label' => 'In arrivo in 7 giorni', 'value' => F::euro($coming), 'note' => 'da incassare', 'tone' => 'info', 'href' => '/scadenzario'];
        }
        $critical = count(array_filter($cases, static fn (array $c) => $c['level'] === 'critico'));
        $numbers[] = ['label' => 'Clienti da guardare', 'value' => (string) count($cases), 'note' => $critical > 0 ? "{$critical} critic" . ($critical === 1 ? 'o' : 'i') : (count($cases) > 0 ? 'da seguire' : 'tutto a posto'), 'tone' => $critical > 0 ? 'danger' : (count($cases) > 0 ? 'warning' : 'success'), 'href' => '/assistente/casi'];
        $numbers[] = ['label' => 'Decisioni per te', 'value' => (string) $decisions, 'note' => $decisions > 0 ? 'approvazioni e messaggi' : 'nessuna', 'tone' => $decisions > 0 ? 'warning' : 'success', 'href' => '/assistente'];

        return $numbers;
    }

    /**
     * Le email del mattino: nei giorni lavorativi, dal primo giro dopo le 8,
     * una volta per persona, solo a chi ha qualcosa e non le ha spente.
     *
     * @return int email mandate
     */
    public function sendMorning(bool $force = false): int
    {
        $hour = (int) date('G');
        $weekday = (int) date('N', strtotime($this->today));
        if (!$force && ($weekday > 5 || $hour < self::MORNING_HOUR || $hour >= self::MORNING_UNTIL)) {
            return 0;
        }
        $actions = $this->container->get(AssistantActionRepository::class);
        $notifications = $this->container->get(NotificationService::class);
        $mail = $this->container->get(MailService::class);
        $base = NotificationService::appUrl($this->container->get(Config::class));
        $all = $this->assistant()->collect(null);
        $sent = 0;

        foreach ($this->container->get(UserRepository::class)->findAll([], 'id') as $user) {
            $userId = (int) $user->id;
            $key = "morning:{$userId}:{$this->today}";
            if (trim((string) $user->email) === '' || !$notifications->channels($userId, NotificationTypes::MORNING_BRIEF)[1] || $actions->findByKey($key) !== null) {
                continue;
            }
            $brief = $this->morning($userId, $all);
            if ($brief['count'] === 0 && $brief['ready'] === 0) {
                continue;
            }
            [$subject, $body] = $this->morningEmail($brief, $base);
            if ($mail->send((string) $user->email, $subject, $body)) {
                $sent++;
            }
            $actions->insert(['rule_code' => 'morning_brief', 'user_id' => $userId, 'dedupe_key' => $key, 'title' => mb_substr($subject, 0, 200), 'stage' => 'segnalata']);
        }

        return $sent;
    }

    /** @return array{0:string,1:string} oggetto e testo (le regole di EmailTemplate: schede "- ", pulsanti) */
    public function morningEmail(array $brief, string $base): array
    {
        $first = $brief['items'][0]['title'] ?? ($brief['cases'][0]['name'] ?? null);
        $subject = 'Il tuo giorno: ' . rtrim(lcfirst(str_replace('. ', ', ', (string) preg_replace('/^Hai /', '', $brief['summary']))), '.');
        if (mb_strlen($subject) > 90 || str_starts_with($brief['summary'], 'Niente')) {
            $subject = 'Il tuo giorno' . ($first !== null ? ": {$first}" : '');
        }
        $blocks = [$brief['greeting'] . ',', $brief['summary']];
        if ($brief['numbers'] !== []) {
            $blocks[] = implode("\n", array_map(static fn (array $n) => "{$n['label']}: {$n['value']}" . ($n['note'] ? " ({$n['note']})" : ''), $brief['numbers']));
        }
        foreach (array_slice($brief['cases'], 0, 3) as $case) {
            $blocks[] = '- Da guardare: ' . $case['name'] . ($case['level'] === 'critico' ? ' (critico)' : '') . "\n"
                . implode(' · ', array_column($case['signals'], 'label')) . "\n"
                . 'Prima cosa: ' . ($case['plan'][0]['text'] ?? 'guardalo insieme a chi lo segue.') . "\n"
                . '[Apri il cliente](' . $base . $case['href'] . ')';
        }
        $names = $this->cases()->colleagueNames();
        // Quello che la scheda di un caso gia' racconta non si ripete sotto.
        $inCases = array_column(array_slice($brief['cases'], 0, 3), 'customerId');
        $items = array_values(array_filter($brief['items'], static fn (array $i) => !in_array((int) ($i['customerId'] ?? 0), $inCases, true)));
        foreach (array_slice($items, 0, self::EMAIL_ITEMS) as $item) {
            $tag = ['oggi' => 'Oggi', 'presto' => 'A breve', 'importante' => 'Da non dimenticare', 'idea' => 'Idea'][$item['urgency']] ?? '';
            $blocks[] = '- ' . $item['title'] . "\n"
                . trim(($tag !== '' ? "{$tag} · " : '') . ($item['context'] ? $item['context'] . ' · ' : '') . ($names[$item['agent']] ?? '')) . "\n"
                . trim((string) $item['why'])
                . ($item['href'] ? "\n" . $base . $item['href'] : '');
        }
        if (count($items) > self::EMAIL_ITEMS) {
            $blocks[] = 'E altre ' . (count($items) - self::EMAIL_ITEMS) . " cose nei tuoi agenti.";
        }
        $blocks[] = '[Apri il gestionale](' . $base . '/)';
        $blocks[] = "Non vuoi il riepilogo del mattino? Spegnilo da {$base}/avvisi/preferenze";

        return [$subject, implode("\n\n", $blocks)];
    }

    /**
     * La settimana passata (da lunedi' a domenica) per chi ha il quadro dell'agenzia.
     *
     * @param string|null $monday il lunedi' della settimana da raccontare (default: la scorsa)
     * @return array<string,mixed>
     */
    public function weekly(int $viewerId, ?string $monday = null, bool $withAi = true): array
    {
        // I casi si calcolano dalle cose di oggi.
        $this->assistant()->collect(null);
        $monday ??= date('Y-m-d', strtotime('monday last week', strtotime($this->today)));
        $monday = date('Y-m-d', strtotime('monday this week', strtotime($monday)));
        $sunday = date('Y-m-d', strtotime($monday . ' +6 days'));
        $from = $monday . ' 00:00:00';
        $to = $sunday . ' 23:59:59';
        $installed = PackageCatalogService::installedNames();
        $sections = [];
        $facts = [];

        // Soldi.
        if (in_array('installments', $installed, true)) {
            $repo = $this->container->get(\App\Repository\InstallmentRepository::class);
            $paid = $repo->findPaidBetween($monday, $sunday);
            $paidTotal = array_sum(array_map(static fn ($i) => (float) $i->amount, $paid));
            $overdue = 0.0;
            $late = [];
            $customers = $this->container->get(\App\Repository\CustomerRepository::class);
            foreach ($repo->openSummaryByCustomer($this->today) as $cid => $row) {
                if ($row['overdue'] > 0) {
                    $overdue += $row['overdue'];
                    $late[] = ['cid' => $cid, 'amount' => $row['overdue'], 'since' => $row['oldestOverdue']];
                }
            }
            usort($late, static fn (array $a, array $b) => $b['amount'] <=> $a['amount']);
            $nextWeek = date('Y-m-d', strtotime($this->today . ' +7 days'));
            $coming = array_sum(array_map(fn ($i) => (string) $i->dueDate >= $this->today ? (float) $i->amount : 0.0, $repo->findOpenUntil($nextWeek)));
            $rows = [];
            foreach (array_slice($late, 0, 5) as $l) {
                $c = $customers->find((int) $l['cid']);
                $rows[] = ['text' => ($c?->displayName() ?? 'Cliente') . ': ' . F::euro($l['amount']), 'note' => $l['since'] ? 'scaduto ' . F::relativeDays((string) $l['since'], $this->today) : null, 'href' => '/clienti/' . $l['cid']];
            }
            $sections[] = [
                'key' => 'money', 'title' => 'Soldi', 'agent' => 'money',
                'numbers' => [
                    ['label' => 'Incassato', 'value' => F::euro($paidTotal), 'note' => F::plural(count($paid), 'pagamento', 'pagamenti'), 'tone' => 'success'],
                    ['label' => 'Scaduto oggi', 'value' => F::euro($overdue), 'note' => F::plural(count($late), 'cliente', 'clienti'), 'tone' => $overdue > 0 ? 'danger' : 'success'],
                    ['label' => 'In arrivo questa settimana', 'value' => F::euro($coming), 'note' => null, 'tone' => 'info'],
                ],
                'rows' => $rows,
                'rowsTitle' => $rows !== [] ? 'Chi deve ancora pagare' : null,
                'href' => '/scadenzario',
            ];
            $facts[] = 'Incassato ' . F::euro($paidTotal) . ' (' . count($paid) . ' pagamenti); scaduto ancora da incassare ' . F::euro($overdue) . ' da ' . count($late) . ' clienti; in arrivo nei prossimi 7 giorni ' . F::euro($coming) . '.';
        }

        // Clienti da guardare.
        $cases = $this->cases()->forViewer($viewerId, $this->today);
        $caseRepo = $this->cases()->isAvailable() ? $this->container->get(AssistantCaseRepository::class) : null;
        $opened = $caseRepo !== null ? count($caseRepo->openedBetween($from, $to)) : 0;
        $closed = $caseRepo !== null ? $caseRepo->closedBetween($from, $to) : [];
        $customers = $this->container->get(\App\Repository\CustomerRepository::class);
        $sections[] = [
            'key' => 'cases', 'title' => 'Clienti da guardare', 'agent' => 'customers',
            'numbers' => [
                ['label' => 'Aperti adesso', 'value' => (string) count($cases), 'note' => F::plural(count(array_filter($cases, static fn ($c) => $c['level'] === 'critico')), 'critico', 'critici'), 'tone' => $cases !== [] ? 'warning' : 'success'],
                ['label' => 'Nuovi in settimana', 'value' => (string) $opened, 'note' => null, 'tone' => 'info'],
                ['label' => 'Risolti in settimana', 'value' => (string) count($closed), 'note' => null, 'tone' => 'success'],
            ],
            'rows' => array_merge(
                array_map(static fn (array $c) => ['text' => $c['name'] . ($c['level'] === 'critico' ? ' (critico)' : ''), 'note' => ($c['plan'][0]['text'] ?? ''), 'href' => $c['href']], array_slice($cases, 0, 6)),
                array_map(static fn ($c) => ['text' => ($customers->find((int) $c->customerId)?->displayName() ?? 'Cliente') . ': risolto', 'note' => null, 'href' => '/clienti/' . $c->customerId], array_slice($closed, 0, 4))
            ),
            'rowsTitle' => null,
            'href' => '/assistente/casi',
        ];
        $facts[] = count($cases) . ' clienti da guardare adesso (' . implode('; ', array_map(static fn (array $c) => $c['name'] . ': ' . implode(', ', array_column($c['signals'], 'label')), array_slice($cases, 0, 4))) . "); {$opened} nuovi e " . count($closed) . ' risolti in settimana.';

        // Progetti.
        if (in_array('work_orders', $installed, true)) {
            $orders = $this->container->get(\App\Repository\WorkOrderRepository::class)->findAll();
            $delivered = array_values(array_filter($orders, static fn ($o) => $o->deliveredAt !== null && substr((string) $o->deliveredAt, 0, 10) >= $monday && substr((string) $o->deliveredAt, 0, 10) <= $sunday));
            $active = array_filter($orders, static fn ($o) => in_array($o->stage, ['da avviare', 'in corso', 'in attesa del cliente'], true));
            $waiting = array_filter($active, static fn ($o) => $o->stage === 'in attesa del cliente');
            $late = array_filter($active, fn ($o) => $o->dueDate !== null && (string) $o->dueDate < $this->today);
            $new = array_filter($orders, static fn ($o) => substr((string) $o->createdAt, 0, 10) >= $monday && substr((string) $o->createdAt, 0, 10) <= $sunday && !in_array($o->stage, ['non acquisita', 'annullata'], true));
            $sections[] = [
                'key' => 'projects', 'title' => 'Progetti', 'agent' => 'projects',
                'numbers' => [
                    ['label' => 'Consegnati', 'value' => (string) count($delivered), 'note' => null, 'tone' => 'success'],
                    ['label' => 'In corso', 'value' => (string) count($active), 'note' => count($waiting) . ' aspettano il cliente', 'tone' => 'info'],
                    ['label' => 'Oltre la data', 'value' => (string) count($late), 'note' => null, 'tone' => $late !== [] ? 'danger' : 'success'],
                ],
                'rows' => array_merge(
                    array_map(static fn ($o) => ['text' => 'Consegnato: ' . $o->title, 'note' => null, 'href' => '/commesse/' . $o->id], array_slice($delivered, 0, 5)),
                    array_map(fn ($o) => ['text' => 'Oltre la data: ' . $o->title, 'note' => 'era per ' . F::relativeDays((string) $o->dueDate, $this->today), 'href' => '/commesse/' . $o->id], array_slice(array_values($late), 0, 5))
                ),
                'rowsTitle' => null,
                'href' => '/commesse',
            ];
            $facts[] = count($delivered) . ' progetti consegnati, ' . count($new) . ' nuovi; ' . count($active) . ' in corso, di cui ' . count($waiting) . ' in attesa del cliente e ' . count($late) . ' oltre la data prevista.';
        }

        // Preventivi.
        if (in_array('quotes', $installed, true)) {
            $quotes = $this->container->get(\App\Repository\QuoteRepository::class)->findAll();
            $in = static fn (?string $at) => $at !== null && substr($at, 0, 10) >= $monday && substr($at, 0, 10) <= $sunday;
            $value = static fn (array $list) => array_sum(array_map(static fn ($q) => (float) $q->totalOneOff + (float) $q->totalYearly, $list));
            $sent = array_filter($quotes, static fn ($q) => $in($q->sentAt));
            $accepted = array_filter($quotes, static fn ($q) => $in($q->acceptedAt) && $q->stage === 'accettato');
            $pending = array_filter($quotes, static fn ($q) => $q->stage === 'inviato');
            $sections[] = [
                'key' => 'sales', 'title' => 'Preventivi', 'agent' => 'sales',
                'numbers' => [
                    ['label' => 'Inviati', 'value' => (string) count($sent), 'note' => F::euro($value($sent)), 'tone' => 'info'],
                    ['label' => 'Accettati', 'value' => (string) count($accepted), 'note' => F::euro($value($accepted)), 'tone' => 'success'],
                    ['label' => 'In attesa di risposta', 'value' => (string) count($pending), 'note' => F::euro($value($pending)), 'tone' => $pending !== [] ? 'warning' : 'success'],
                ],
                'rows' => [],
                'rowsTitle' => null,
                'href' => '/preventivi',
            ];
            $facts[] = count($sent) . ' preventivi inviati (' . F::euro($value($sent)) . '), ' . count($accepted) . ' accettati (' . F::euro($value($accepted)) . '); ' . count($pending) . ' in attesa di risposta (' . F::euro($value($pending)) . ').';
        }

        // Cosa ha fatto l'assistente.
        $done = ['auto' => 0, 'confirmed' => 0, 'dismissed' => 0, 'pending' => 0, 'notices' => 0];
        foreach ($this->container->get(AssistantActionRepository::class)->between($from, $to) as $action) {
            if (in_array($action->ruleCode, ['morning_brief', 'weekly_report'], true)) {
                continue;
            }
            match ($action->stage) {
                'eseguita' => $action->decidedBy === null ? $done['auto']++ : $done['confirmed']++,
                'scartata' => $done['dismissed']++,
                'proposta' => $done['pending']++,
                default => $done['notices']++,
            };
        }
        $sections[] = [
            'key' => 'assistant', 'title' => "Cosa ha fatto l'assistente", 'agent' => 'ideas',
            'numbers' => [
                ['label' => 'Messaggi mandati da solo', 'value' => (string) $done['auto'], 'note' => null, 'tone' => 'info'],
                ['label' => 'Preparati e mandati da voi', 'value' => (string) $done['confirmed'], 'note' => $done['dismissed'] > 0 ? "{$done['dismissed']} non mandati" : null, 'tone' => 'success'],
                ['label' => 'Avvisi dati', 'value' => (string) $done['notices'], 'note' => $done['pending'] > 0 ? "{$done['pending']} messaggi ancora da rileggere" : null, 'tone' => 'neutral'],
            ],
            'rows' => [],
            'rowsTitle' => null,
            'href' => '/assistente',
        ];
        $facts[] = "L'assistente ha mandato da solo {$done['auto']} messaggi, ne ha preparati {$done['confirmed']} poi mandati da voi ({$done['dismissed']} scartati, {$done['pending']} ancora da rileggere) e dato {$done['notices']} avvisi.";

        $fallback = $this->weeklyFallback($sections);

        return [
            'title' => 'La settimana dal ' . F::shortDate($monday) . ' al ' . F::shortDate($sunday),
            'monday' => $monday,
            'previous' => date('Y-m-d', strtotime($monday . ' -7 days')),
            // La settimana dopo solo se e' gia' finita.
            'next' => date('Y-m-d', strtotime($sunday . ' +7 days')) < $this->today ? date('Y-m-d', strtotime($monday . ' +7 days')) : null,
            'intro' => $intro = ($withAi ? $this->weeklyIntro($facts, $viewerId, "weekly_intro:{$monday}:{$this->today}") : null) ?? $fallback,
            'introAi' => $intro !== $fallback,
            'sections' => $sections,
            'colleagues' => $this->cases()->colleagues(),
        ];
    }

    /** Il resoconto del lunedi' per email a chi ha il quadro dell'agenzia (una volta a settimana). */
    public function sendWeekly(bool $force = false): int
    {
        $hour = (int) date('G');
        if (!$force && ((int) date('N', strtotime($this->today)) !== 1 || $hour < self::MORNING_HOUR || $hour >= self::MORNING_UNTIL)) {
            return 0;
        }
        $actions = $this->container->get(AssistantActionRepository::class);
        $notifications = $this->container->get(NotificationService::class);
        $mail = $this->container->get(MailService::class);
        $base = NotificationService::appUrl($this->container->get(Config::class));
        $users = $this->container->get(UserRepository::class);
        $report = null;
        $sent = 0;
        foreach ($this->cases()->usersWith('assistant.overview') as $userId) {
            $user = $users->find($userId);
            $key = "weekly:{$userId}:{$this->today}";
            if ($user === null || $actions->findByKey($key) !== null) {
                continue;
            }
            [$inApp, $email] = $notifications->channels($userId, NotificationTypes::WEEKLY_REPORT);
            if (!$inApp && !$email) {
                continue;
            }
            // Una sola chiamata all'AI per tutti: i numeri sono dell'agenzia, non della persona.
            $report ??= $this->weekly($userId);
            if ($email && trim((string) $user->email) !== '') {
                $first = trim((string) $user->firstName) !== '' ? (string) $user->firstName : (string) $user->username;
                if ($mail->send((string) $user->email, 'Com\'e\' andata la settimana: ' . mb_strtolower(mb_substr($report['title'], 13)), $this->weeklyEmail($report, $first, $base))) {
                    $sent++;
                }
            }
            if ($inApp) {
                $notifications->notify($userId, NotificationTypes::WEEKLY_REPORT, "Il resoconto della settimana e' pronto", $report['intro'], '/assistente/settimana');
            }
            $actions->insert(['rule_code' => 'weekly_report', 'user_id' => $userId, 'dedupe_key' => $key, 'title' => $report['title'], 'stage' => 'segnalata']);
        }

        return $sent;
    }

    public function weeklyEmail(array $report, string $firstName, string $base): string
    {
        $blocks = ["Ciao {$firstName},", $report['title'] . '. ' . $report['intro']];
        foreach ($report['sections'] as $section) {
            $lines = array_map(static fn (array $n) => "{$n['label']}: {$n['value']}" . ($n['note'] ? " ({$n['note']})" : ''), $section['numbers']);
            foreach (array_slice($section['rows'], 0, 4) as $row) {
                $lines[] = $row['text'] . ($row['note'] ? ' - ' . $row['note'] : '');
            }
            $blocks[] = '- ' . $section['title'] . "\n" . implode("\n", $lines);
        }
        $blocks[] = '[Apri il resoconto](' . $base . '/assistente/settimana)';

        return implode("\n\n", $blocks);
    }

    /** Le due righe "in breve" scritte dall'AI dai numeri (mai numeri inventati). */
    private function weeklyIntro(array $facts, int $userId, string $key): ?string
    {
        // Una volta al giorno per settimana: riaprire la pagina non richiama l'AI.
        $actions = $this->container->get(AssistantActionRepository::class);
        $cached = $actions->findByKey($key);
        if ($cached instanceof AssistantAction && trim((string) $cached->body) !== '') {
            return (string) $cached->body;
        }
        $ai = $this->container->get(AiService::class);
        if (!$ai->isConfigured()) {
            return null;
        }
        try {
            $answer = $ai->json(
                "Sei l'assistente di un'agenzia di comunicazione. Dai numeri della settimana scrivi per il titolare, in italiano, "
                . "2 o 3 frasi brevi: com'e' andata e la cosa piu' importante da fare adesso. Usa solo i numeri dati, non inventarne, "
                . 'niente elenchi ne\' saluti. Rispondi con {"intro": "..."}.',
                implode("\n", $facts),
                400
            );
            $intro = trim((string) ($answer['intro'] ?? ''));
            if ($intro === '') {
                return null;
            }
            $actions->insert(['rule_code' => 'weekly_report', 'user_id' => $userId, 'dedupe_key' => $key, 'title' => 'In breve', 'body' => $intro, 'stage' => 'segnalata']);

            return $intro;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param list<array<string,mixed>> $sections */
    private function weeklyFallback(array $sections): string
    {
        $by = [];
        foreach ($sections as $section) {
            $by[$section['key']] = array_column($section['numbers'], 'value', 'label');
        }
        $parts = array_filter([
            isset($by['money']) ? 'Incassati ' . $by['money']['Incassato'] . ', scaduti ancora ' . $by['money']['Scaduto oggi'] : null,
            isset($by['projects']) ? $by['projects']['Consegnati'] . ' progetti consegnati' : null,
            isset($by['cases']) ? $by['cases']['Aperti adesso'] . ' clienti da guardare' : null,
        ]);

        return $parts !== [] ? implode('; ', $parts) . '.' : 'Ecco la settimana.';
    }

    /** "a, b e c" */
    private static function join(array $parts): string
    {
        $parts = array_values($parts);
        $last = array_pop($parts);

        return $parts === [] ? (string) $last : implode(', ', $parts) . ' e ' . $last;
    }

    private function assistant(): AssistantService
    {
        return $this->container->get(AssistantService::class);
    }

    private function cases(): CaseService
    {
        return $this->container->get(CaseService::class);
    }
}
