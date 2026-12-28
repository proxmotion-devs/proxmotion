<?php

declare(strict_types=1);

namespace App\Domain\PanelBackups;

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use JsonException;
use stdClass;

/**
 * The panel database as one JSON object per row and table (docs/adr/0068 §1),
 * read and written through the query builder so it moves between SQLite,
 * MariaDB and MySQL. Values that are not UTF-8 travel as {"$b64": "…"}.
 */
final class DatabaseDump
{
    /**
     * Tables that describe the running installation, not its data: neither
     * exported nor replaced by a restore. migrations is rebuilt by migrating.
     */
    public const array SKIPPED = [
        'migrations', 'panel_backups', 'panel_upgrades', 'host_upgrades', 'sessions', 'cache', 'cache_locks',
        'jobs', 'job_batches', 'failed_jobs',
    ];

    /**
     * Tables a restore keeps as they are on the installation it runs on.
     */
    public const array KEPT = ['panel_backups', 'panel_upgrades', 'host_upgrades'];

    private const int CHUNK = 500;

    /** Large rows, such as the packages of extensions, must not add up past the database's max_allowed_packet. */
    private const int BATCH_BYTES = 1048576;

    public function __construct(private readonly ?string $connection = null) {}

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function driver(): string
    {
        return $this->db()->getDriverName();
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        $tables = array_map(
            fn (string $table): string => str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table,
            $this->db()->getSchemaBuilder()->getTableListing(schemaQualified: false),
        );
        $tables = array_values(array_filter($tables, fn (string $table): bool => ! in_array($table, self::SKIPPED, true) && ! str_starts_with($table, 'sqlite_')));
        sort($tables);

        return $tables;
    }

    /**
     * The migrations recorded as run, by name.
     *
     * @return list<string>
     */
    public function ranMigrations(): array
    {
        if (! $this->db()->getSchemaBuilder()->hasTable('migrations')) {
            return [];
        }

        /** @var list<string> $ran */
        $ran = $this->db()->table('migrations')->orderBy('id')->pluck('migration')->all();

        return $ran;
    }

    /**
     * The migrations the running code has.
     *
     * @return list<string>
     */
    public static function codeMigrations(): array
    {
        /** @var Migrator $migrator */
        $migrator = app('migrator');
        $names = array_keys($migrator->getMigrationFiles([...$migrator->paths(), database_path('migrations')]));
        sort($names);

        return $names;
    }

    /**
     * Write each table to $directory/<table>.jsonl and return the row counts.
     *
     * @return array<string, int>
     */
    public function export(string $directory): array
    {
        $db = $this->db();
        $counts = [];
        $export = function () use ($db, $directory, &$counts): void {
            foreach ($this->tables() as $table) {
                $handle = fopen($directory.'/'.$table.'.jsonl', 'xb');

                if ($handle === false) {
                    throw new PanelBackupFailed('The file :file could not be opened.', ['file' => $table.'.jsonl']);
                }

                $rows = 0;
                $generated = $this->generated($table);
                $query = $db->table($table);

                foreach ($this->order($table) as $column) {
                    $query->orderBy($column);
                }

                try {
                    foreach ($query->lazy(self::CHUNK) as $row) {
                        fwrite($handle, $this->encode(array_diff_key((array) $row, $generated))."\n");
                        $rows++;
                    }
                } finally {
                    fclose($handle);
                }

                $counts[$table] = $rows;
            }
        };

        // One consistent read on InnoDB; SQLite (development) reads as it is.
        if ($db->getDriverName() === 'sqlite') {
            $export();
        } else {
            $db->transaction($export);
        }

        return $counts;
    }

    /**
     * The tables no migration of this version created: a half-applied migration's, or
     * somebody else's in the panel's database. They must not stop a restore.
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    public function unknown(array $tables): array
    {
        $schema = $this->db()->getSchemaBuilder();

        return array_values(array_filter($tables, static fn (string $table): bool => ! $schema->hasTable($table)));
    }

    /**
     * Replace the rows of every exported table with those of
     * $directory/<table>.jsonl, and return the row counts.
     *
     * @param  list<string>  $tables
     * @return array<string, int>
     */
    public function import(string $directory, array $tables): array
    {
        $db = $this->db();
        $schema = $db->getSchemaBuilder();
        $counts = [];
        $schema->disableForeignKeyConstraints();

        try {
            // Migrations seed some tables (e.g. the built-in roles), and a restore
            // without a new schema starts from the current rows: none may stay.
            foreach ($this->tables() as $table) {
                $db->table($table)->delete();
            }

            foreach ($tables as $table) {
                $handle = fopen($directory.'/'.$table.'.jsonl', 'rb');

                if ($handle === false) {
                    throw new PanelBackupFailed('The file :file could not be opened.', ['file' => $table.'.jsonl']);
                }

                $rows = 0;
                $batch = [];
                $bytes = 0;
                // Archives written before 1.0.8-beta.5 hold these columns too.
                $generated = $this->generated($table);

                try {
                    while (($line = fgets($handle)) !== false) {
                        $batch[] = array_diff_key($this->decode($line), $generated);
                        $rows++;
                        $bytes += strlen($line);

                        if (count($batch) === self::CHUNK || $bytes >= self::BATCH_BYTES) {
                            $db->table($table)->insert($batch);
                            $batch = [];
                            $bytes = 0;
                        }
                    }

                    if ($batch !== []) {
                        $db->table($table)->insert($batch);
                    }
                } finally {
                    fclose($handle);
                }

                $counts[$table] = $rows;
            }
        } finally {
            $schema->enableForeignKeyConstraints();
        }

        return $counts;
    }

    /**
     * The columns the database works out itself, as keys: it refuses rows that
     * bring a value for them.
     *
     * @return array<string, true>
     */
    private function generated(string $table): array
    {
        $columns = array_filter($this->db()->getSchemaBuilder()->getColumns($table), static fn (array $column): bool => $column['generation'] !== null);

        return array_fill_keys(array_column($columns, 'name'), true);
    }

    /**
     * @return list<string>
     */
    private function order(string $table): array
    {
        foreach ($this->db()->getSchemaBuilder()->getIndexes($table) as $index) {
            if ($index['primary']) {
                return $index['columns'];
            }
        }

        return array_column($this->db()->getSchemaBuilder()->getColumns($table), 'name');
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function encode(array $row): string
    {
        foreach ($row as $column => $value) {
            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $row[$column] = ['$b64' => base64_encode($value)];
            }
        }

        return json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $line): array
    {
        try {
            $row = json_decode($line, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PanelBackupFailed('The archive is damaged.');
        }

        if (! $row instanceof stdClass) {
            throw new PanelBackupFailed('The archive is damaged.');
        }

        $values = [];

        foreach (get_object_vars($row) as $column => $value) {
            if ($value instanceof stdClass) {
                $encoded = $value->{'$b64'} ?? null;
                $value = is_string($encoded) ? base64_decode($encoded, true) : false;

                if ($value === false) {
                    throw new PanelBackupFailed('The archive is damaged.');
                }
            } elseif (is_array($value)) {
                throw new PanelBackupFailed('The archive is damaged.');
            }

            $values[$column] = $value;
        }

        return $values;
    }
}
