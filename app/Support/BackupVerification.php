<?php

namespace App\Support;

/**
 * What a backup was checked against: row counts read back from the dump
 * beside the same counts from the live database, per table.
 */
final readonly class BackupVerification
{
    /**
     * @param  array<string, array{backup: int|null, live: int}>  $counts  null where the dump has no such table
     */
    public function __construct(
        public array $counts,
        public ?string $error = null,
    ) {}

    public static function failed(string $error): self
    {
        return new self([], $error);
    }

    public function passed(): bool
    {
        if ($this->error !== null || $this->counts === []) {
            return false;
        }

        foreach ($this->counts as $count) {
            if ($count['backup'] !== $count['live']) {
                return false;
            }
        }

        return true;
    }

    /**
     * One plain sentence, for the console and the email.
     */
    public function summary(): string
    {
        if ($this->error !== null) {
            return "The backup could not be verified: {$this->error}";
        }

        $parts = [];

        foreach ($this->counts as $table => $count) {
            $parts[] = $count['backup'] === $count['live']
                ? "{$table} {$count['live']}"
                : sprintf('%s %s in the backup but %d live', $table, $count['backup'] ?? 'missing', $count['live']);
        }

        return ($this->passed() ? 'Verified: the backup holds ' : 'The backup does not match the database: ')
            .implode(', ', $parts).'.';
    }
}
