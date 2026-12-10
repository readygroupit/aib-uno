<?php

declare(strict_types=1);

namespace App\Repository;

use App\Model\AssistantCase;

final class AssistantCaseRepository extends AbstractRepository
{
    protected string $table = 'assistant_cases';
    protected string $modelClass = AssistantCase::class;

    /** @return array<int, AssistantCase> cliente => caso aperto */
    public function openByCustomer(): array
    {
        $result = [];
        foreach ($this->findAll(['stage' => 'aperto'], 'id') as $case) {
            $result[(int) $case->customerId] = $case;
        }

        return $result;
    }

    /** @return AssistantCase[] i casi chiusi tra due momenti, il piu' recente prima */
    public function closedBetween(string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            "SELECT * FROM assistant_cases WHERE status != 0 AND stage = 'chiuso' AND closed_at BETWEEN :from AND :to ORDER BY closed_at DESC",
            ['from' => $from, 'to' => $to]
        );

        return array_map(static fn (array $row) => AssistantCase::fromArray($row), $rows);
    }

    /** @return AssistantCase[] aperti tra due momenti (anche se poi chiusi) */
    public function openedBetween(string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            "SELECT * FROM assistant_cases WHERE status != 0 AND opened_at BETWEEN :from AND :to ORDER BY opened_at DESC",
            ['from' => $from, 'to' => $to]
        );

        return array_map(static fn (array $row) => AssistantCase::fromArray($row), $rows);
    }
}
