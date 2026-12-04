<?php
namespace Kreck\Backup;

/** Persistence supplied by the host. Arrays use the keys documented in Service. */
interface Store
{
    public function jobs(): array;
    public function job(int $id): ?array;
    public function saveJob(array $job): int;            // insert when no 'id'; merges into an existing row
    public function deleteJob(int $id): void;
    public function dests(): array;                      // each with 'config' (decrypted, secrets included)
    public function dest(int $id): ?array;
    public function saveDest(array $dest): int;
    public function deleteDest(int $id): void;
    public function runs(int $limit = 40, ?int $jobId = null): array;   // newest first
    public function run(int $id): ?array;
    public function createRun(array $run): int;
    public function updateRun(int $id, array $fields): void;
    public function setting(string $key, $default = null);
    public function setSetting(string $key, $value): void;
}
