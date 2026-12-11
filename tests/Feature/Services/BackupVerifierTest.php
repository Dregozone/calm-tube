<?php

use App\Models\Channel;
use App\Models\Mix;
use App\Models\Video;
use App\Services\BackupVerifier;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/*
 * The zips are built by hand, with dumps shaped like the ones sqlite3 and
 * mysqldump write, so these run without either binary.
 */
beforeEach(function (): void {
    $this->zip = storage_path('framework/testing/backup-verify-test.zip');
    File::ensureDirectoryExists(dirname($this->zip));
});

afterEach(function (): void {
    File::delete($this->zip);
});

function zipDump(string $zipPath, string $name, string $sql): void
{
    $zip = new ZipArchive;
    $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('db-dumps/'.$name, $sql);
    $zip->close();
}

function sqliteDump(int $channels, int $videos, int $mixes): string
{
    $sql = "PRAGMA foreign_keys=OFF;\nBEGIN TRANSACTION;\n"
        ."CREATE TABLE channels (id integer primary key, title text);\n"
        ."CREATE TABLE videos (id integer primary key, title text);\n"
        ."CREATE TABLE mixes (id integer primary key, title text);\n";

    foreach (['channels' => $channels, 'videos' => $videos, 'mixes' => $mixes] as $table => $count) {
        for ($row = 1; $row <= $count; $row++) {
            $sql .= "INSERT INTO {$table} VALUES({$row},'It''s a (row); number {$row}');\n";
        }
    }

    return $sql."COMMIT;\n";
}

it('passes when a restored SQLite dump holds the same rows as the database', function (): void {
    Video::factory()->count(2)->create();
    Mix::factory()->create();
    zipDump($this->zip, 'sqlite-database.sql', sqliteDump(Channel::query()->count(), 2, 1));

    $verification = app(BackupVerifier::class)->verify($this->zip, 'sqlite', ['channels', 'videos', 'mixes']);

    expect($verification->passed())->toBeTrue()
        ->and($verification->counts['videos'])->toBe(['backup' => 2, 'live' => 2]);
});

it('fails and logs when the backup is missing rows', function (): void {
    Log::shouldReceive('channel')->with('calm')->andReturnSelf();
    Log::shouldReceive('error')->once()->withArgs(fn (string $message): bool => $message === 'Backup verification failed');

    Video::factory()->count(3)->create();
    zipDump($this->zip, 'sqlite-database.sql', sqliteDump(Channel::query()->count(), 2, 0));

    $verification = app(BackupVerifier::class)->verify($this->zip, 'sqlite', ['channels', 'videos', 'mixes']);

    expect($verification->passed())->toBeFalse()
        ->and($verification->summary())->toContain('videos 2 in the backup but 3 live');
});

it('reads a MySQL dump back by counting its inserted rows', function (): void {
    Video::factory()->count(3)->create();
    $channels = Channel::query()->count();

    $tuples = collect(range(1, $channels))->map(fn (int $id): string => "({$id},'Bridges \\'and\\' (clay), \\\\')")->implode(',');
    $sql = "-- MySQL dump\n"
        ."INSERT INTO `channels` VALUES {$tuples};\n"
        ."INSERT INTO `videos` VALUES (1,'One),(not two'),(2,'Two');\n"
        ."INSERT INTO `videos` VALUES (3,'Three');\n"
        ."INSERT INTO `archived_images` VALUES (1,'x'),(2,'y');\n";
    zipDump($this->zip, 'mysql-calm_tube.sql', $sql);

    $verification = app(BackupVerifier::class)->verify($this->zip, 'sqlite', ['channels', 'videos', 'mixes']);

    expect($verification->counts)->toBe([
        'channels' => ['backup' => $channels, 'live' => $channels],
        'videos' => ['backup' => 3, 'live' => 3],
        'mixes' => ['backup' => null, 'live' => 0],
    ])->and($verification->passed())->toBeFalse();
});

it('fails when the zip holds no dump', function (): void {
    $zip = new ZipArchive;
    $zip->open($this->zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('readme.txt', 'nothing here');
    $zip->close();

    $verification = app(BackupVerifier::class)->verify($this->zip, 'sqlite', ['channels']);

    expect($verification->passed())->toBeFalse()
        ->and($verification->summary())->toBe('The backup could not be verified: the zip holds no database dump.');
});
