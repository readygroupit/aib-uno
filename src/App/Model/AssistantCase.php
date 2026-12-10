<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Un caso aperto: un cliente da guardare tutto insieme (vedi
 * App\Assistant\CaseService). signals, plan e history sono JSON.
 */
final class AssistantCase extends AbstractModel
{
    public ?int $customerId = null;
    public ?int $userId = null;
    public ?string $level = null;
    public ?int $score = null;
    public ?string $signals = null;
    public ?string $plan = null;
    public ?string $history = null;
    public ?string $stage = null;
    public ?string $openedAt = null;
    public ?string $changedAt = null;
    public ?string $closedAt = null;

    /** @return list<array<string,mixed>> */
    public function signalList(): array
    {
        return self::json($this->signals);
    }

    /** @return list<array<string,mixed>> */
    public function planList(): array
    {
        return self::json($this->plan);
    }

    /** @return list<array{at:string,text:string}> */
    public function historyList(): array
    {
        return self::json($this->history);
    }

    private static function json(?string $value): array
    {
        $data = $value !== null && $value !== '' ? json_decode($value, true) : [];

        return is_array($data) ? array_values($data) : [];
    }
}
