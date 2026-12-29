<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Helper;

use Tcrawf\Zebra\Client\ZebraApiException;
use Tcrawf\Zebra\Timesheet\TimesheetApiServiceInterface;

/**
 * Zebra server that keeps its entries in memory. It has its own clock.
 */
class FakeTimesheetApi implements TimesheetApiServiceInterface
{
    /** @var array<int, array<string, mixed>> */
    public array $entries = [];

    /** @var list<string> Methods of the requests, with the ID if there is one */
    public array $requests = [];

    /** @var list<array<string, mixed>> Data of the POST and PUT requests */
    public array $sentData = [];

    /** @var list<string> Fields of requests that the server ignores */
    public array $ignoredFields = [];

    /** @var list<string> Fields that are not in the responses */
    public array $hiddenFields = [];

    /** @var array<string, ZebraApiException> Errors by request, e.g. "GET 555" */
    public array $errors = [];

    public string $time = '2026-03-10 12:00:00';

    /**
     * @param array<string, mixed> $data
     */
    public function setEntry(int $id, array $data = []): void
    {
        $this->entries[$id] = $data + ($this->entries[$id] ?? []) + [
            'occupation_id' => 123,
            'date' => '2026-03-10',
            'time' => 1.0,
            'description' => 'Text',
            'client_description' => null,
            'role_id' => 1,
            'individual_action' => false,
        ];
        $this->entries[$id] = ['id' => $id, 'lu_date' => $this->time] + $this->entries[$id];
    }

    public function create(array $data): array
    {
        $this->request('POST');
        $id = max([554, ...array_keys($this->entries)]) + 1;
        $this->store($id, $data);

        return ['success' => true, 'data' => ['timesheet' => $this->getResponse($id)]];
    }

    public function update(int $id, array $data): array
    {
        $this->request("PUT {$id}");
        $this->store($id, $data);

        return ['success' => true, 'data' => null];
    }

    public function delete(int $id): void
    {
        $this->request("DELETE {$id}");
        unset($this->entries[$id]);
    }

    public function fetchAll(array $filters = []): array
    {
        $this->request('GET');
        $ids = array_keys(array_filter(
            $this->entries,
            static fn(array $entry): bool => $entry['date'] >= ($filters['start_date'] ?? '')
                && $entry['date'] <= ($filters['end_date'] ?? '9999')
        ));

        return array_combine($ids, array_map($this->getResponse(...), $ids));
    }

    public function fetchById(int $id): array
    {
        $this->request("GET {$id}");

        return isset($this->entries[$id])
            ? $this->getResponse($id)
            : throw new ZebraApiException("Timesheet with ID {$id} not found (404)", 404);
    }

    /**
     * @return list<string> Requests that change something
     */
    public function getWrites(): array
    {
        return array_values(array_filter(
            $this->requests,
            static fn(string $request): bool => !str_starts_with($request, 'GET')
        ));
    }

    private function request(string $request): void
    {
        $this->requests[] = $request;
        if (isset($this->errors[$request])) {
            throw $this->errors[$request];
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function store(int $id, array $data): void
    {
        $this->sentData[] = $data;
        $data = array_diff_key($data, array_flip($this->ignoredFields));
        if (isset($data['activity_id'])) {
            $data['occupation_id'] = $data['activity_id'];
        }
        unset($data['activity_id'], $data['project_id']);
        $data = array_map(static fn(mixed $value): mixed => $value === '' ? null : $value, $data);

        unset($this->entries[$id]['id'], $this->entries[$id]['lu_date']);
        $this->setEntry($id, $data + (isset($this->entries[$id]) ? [] : ['role_id' => null]));
    }

    /**
     * @return array<string, mixed>
     */
    private function getResponse(int $id): array
    {
        return array_diff_key($this->entries[$id], array_flip($this->hiddenFields));
    }
}
