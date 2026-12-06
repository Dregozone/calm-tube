<?php

namespace App\Services;

use App\Support\BackupVerification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use SplFileObject;
use Throwable;
use ZipArchive;

/**
 * Proves a backup zip can be read back, by counting the rows it holds for a
 * few tables and comparing them with the live database.
 *
 * A SQLite dump is restored into a throwaway SQLite file and counted there.
 * A MySQL dump is read back instead, counting the rows of its INSERT
 * statements, since there is no second MySQL server to restore it into.
 * Either way the backup itself is only read, and a mismatch is logged to the
 * `calm` channel.
 */
class BackupVerifier
{
    private const string Connection = 'backup_verify';

    /**
     * @param  list<string>  $tables
     */
    public function verify(string $zipPath, string $connection, array $tables): BackupVerification
    {
        $workspace = storage_path('app/backup-verify/'.Str::random(16));

        try {
            $dump = $this->extractDump($zipPath, $workspace);

            // spatie names each dump after its dumper: sqlite-…, mysql-…, mariadb-….
            $backupCounts = str_starts_with(basename($dump), 'sqlite-')
                ? $this->countRestoredSqlite($dump, $workspace, $tables)
                : $this->countInsertedRows($dump, $tables);

            $counts = [];

            foreach ($tables as $table) {
                $counts[$table] = [
                    'backup' => $backupCounts[$table] ?? null,
                    'live' => DB::connection($connection)->table($table)->count(),
                ];
            }

            $verification = new BackupVerification($counts);
        } catch (Throwable $exception) {
            $verification = BackupVerification::failed($exception->getMessage());
        } finally {
            DB::purge(self::Connection);
            File::deleteDirectory($workspace);
        }

        if (! $verification->passed()) {
            Log::channel('calm')->error('Backup verification failed', [
                'backup' => basename($zipPath),
                'summary' => $verification->summary(),
            ]);
        }

        return $verification;
    }

    /**
     * Unpacks the first SQL dump in the zip and returns its path.
     */
    private function extractDump(string $zipPath, string $workspace): string
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('the zip could not be opened.');
        }

        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);

                if (str_ends_with($name, '.sql')) {
                    File::ensureDirectoryExists($workspace);
                    $zip->extractTo($workspace, $name);

                    return $workspace.'/'.$name;
                }
            }
        } finally {
            $zip->close();
        }

        throw new RuntimeException('the zip holds no database dump.');
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, int>
     */
    private function countRestoredSqlite(string $dump, string $workspace, array $tables): array
    {
        $database = $workspace.'/restored.sqlite';
        File::put($database, '');

        config()->set('database.connections.'.self::Connection, [
            'driver' => 'sqlite',
            'database' => $database,
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);

        $restored = DB::connection(self::Connection);
        // A dump is many statements, which PDO's exec runs in one go for SQLite.
        $restored->getPdo()->exec(File::get($dump));

        $counts = [];

        foreach ($tables as $table) {
            if ($restored->getSchemaBuilder()->hasTable($table)) {
                $counts[$table] = $restored->table($table)->count();
            }
        }

        return $counts;
    }

    /**
     * Counts the rows of every INSERT statement in a mysqldump file, which
     * writes one statement to a line, each holding one or many row tuples.
     *
     * @param  list<string>  $tables
     * @return array<string, int>
     */
    private function countInsertedRows(string $dump, array $tables): array
    {
        $counts = [];
        $file = new SplFileObject($dump);

        while (! $file->eof()) {
            $line = $file->fgets();

            if (preg_match('/^INSERT INTO [`"]?(\w+)[`"]?\s*(?:\([^)]*\)\s*)?VALUES\s*/i', $line, $matches) !== 1) {
                continue;
            }

            if (! in_array($matches[1], $tables, true)) {
                continue;
            }

            $counts[$matches[1]] = ($counts[$matches[1]] ?? 0) + $this->countTuples(substr($line, strlen($matches[0])));
        }

        return $counts;
    }

    /**
     * Counts the top-level parenthesised tuples in a VALUES list, skipping
     * anything inside a quoted string (mysqldump escapes quotes with a backslash).
     */
    private function countTuples(string $values): int
    {
        $tuples = 0;
        $depth = 0;
        $inString = false;
        $length = strlen($values);

        for ($position = 0; $position < $length; $position++) {
            $character = $values[$position];

            if ($inString) {
                if ($character === '\\') {
                    $position++;
                } elseif ($character === "'") {
                    $inString = false;
                }

                continue;
            }

            if ($character === "'") {
                $inString = true;
            } elseif ($character === '(') {
                if ($depth === 0) {
                    $tuples++;
                }

                $depth++;
            } elseif ($character === ')') {
                $depth--;
            }
        }

        return $tuples;
    }
}
