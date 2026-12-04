<?php
namespace Kreck\Backup;

/** Receives progress while a snapshot is built and delivered. */
interface RunSink
{
    public function progress(int $percent, string $message): void;
    public function part(array $info): void;
    public function destination(array $info): void;
}
