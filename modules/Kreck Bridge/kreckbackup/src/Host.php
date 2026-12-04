<?php
namespace Kreck\Backup;

/** What the library needs from the application it is embedded in (Gibbon module or Moodle plugin). */
interface Host
{
    public function id(): string;                       // 'sms' | 'lms'
    public function siteName(): string;                 // used in file names
    public function stagingDir(): string;               // protected directory OUTSIDE the web root
    public function webRoots(): array;                  // directories served by the web server (for the safety check)
    /** ['type'=>'mysql|pgsql','host','port','socket','name','user','pass'] — contains secrets: never log. */
    public function dbInfo(): array;
    /** A NEW PDO connection able to run unbuffered queries (MySQL family). */
    public function dbPdo(): \PDO;
    /** [['label'=>'uploads','path'=>'/abs','exclude'=>['cache', ...]], ...] */
    public function fileRoots(): array;
    public function versions(): array;
    public function timezone(): string;
    public function log(string $level, string $message, array $context = []): void;
    public function mail(array $to, string $subject, string $body): void;
    /** Command hooks defined in the SERVER config file only (never editable from the web). Empty = disabled. */
    public function commandHooks(): array;
    public function secretEncrypt(string $plain): string;
    public function secretDecrypt(string $stored): string;
}
