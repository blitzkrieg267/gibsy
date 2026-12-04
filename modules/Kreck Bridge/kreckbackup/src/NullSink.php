<?php
namespace Kreck\Backup;

class NullSink implements RunSink
{
    public function progress(int $percent, string $message): void {}
    public function part(array $info): void {}
    public function destination(array $info): void {}
}
