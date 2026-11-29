<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LEGACY_INTERNSHIP_OPENINGS = [
        'internship-0' => ['Magang Administrasi', 'administrasi'],
        'internship-1' => ['Magang Marketing', 'marketing'],
        'internship-2' => ['Magang IT (Teknologi Informasi)', 'teknologi'],
        'internship-3' => ['Magang Desain Grafis & Kreatif', 'desain'],
        'internship-4' => ['Magang Operasional', 'operasional'],
    ];

    private const FOREIGN_KEYS = [
        'staff_registrations' => 'staff_registrations_job_id_career_openings_fk',
        'internship_registrations' => 'internship_registrations_job_id_career_openings_fk',
    ];

    public function up(): void
    {
        $this->assertPrerequisites();
        $this->assertNoUnexpectedOrphans();
        $this->assertRegistrationTypesMatchOpenings();
        $this->assertLegacyKeysAreAvailable();
        $this->assertExistingForeignKeysAreCompatible();

        $this->createClosedLegacyOpenings();
        $this->assertNoUnexpectedOrphans();
        $this->assertRegistrationTypesMatchOpenings();

        $openingKey = $this->openingKeyDefinition();

        foreach (array_keys(self::FOREIGN_KEYS) as $table) {
            $this->alignJobIdColumn($table, $openingKey);
        }

        foreach (self::FOREIGN_KEYS as $table => $name) {
            $this->addForeignKeyIfMissing($table, $name);
        }
    }

    public function down(): void
    {
        foreach (self::FOREIGN_KEYS as $table => $name) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $foreignKey = $this->foreignKeyByName($table, $name);
            if ($foreignKey !== null) {
                Schema::table($table, function (Blueprint $blueprint) use ($name): void {
                    $blueprint->dropForeign($name);
                });
            }
        }
    }

    private function assertPrerequisites(): void
    {
        foreach (['career_openings', ...array_keys(self::FOREIGN_KEYS)] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $table === 'career_openings' ? 'opening_key' : 'job_id')) {
                throw new RuntimeException("Required table or key column is missing: {$table}.");
            }
        }

        $hasUniqueOpeningKey = collect(Schema::getIndexes('career_openings'))
            ->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === ['opening_key']);

        if (! $hasUniqueOpeningKey) {
            throw new RuntimeException('career_openings.opening_key must have a unique index before registration foreign keys can be added.');
        }

        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException("The career-opening foreign-key migration does not support the {$driver} driver.");
        }

        if ($driver === 'mysql') {
            $tables = DB::select(
                'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?, ?)',
                ['career_openings', 'staff_registrations', 'internship_registrations']
            );
            $engines = collect($tables)->keyBy('TABLE_NAME');

            foreach (['career_openings', ...array_keys(self::FOREIGN_KEYS)] as $table) {
                if (! isset($engines[$table]) || strtolower($engines[$table]->ENGINE) !== 'innodb') {
                    throw new RuntimeException("{$table} must use InnoDB before a foreign key can be added.");
                }
            }

            $openingKey = $this->openingKeyDefinition();
            if (
                strtolower($openingKey->DATA_TYPE) !== 'varchar'
                || (int) $openingKey->CHARACTER_MAXIMUM_LENGTH !== 100
                || $openingKey->IS_NULLABLE !== 'NO'
                || $openingKey->CHARACTER_SET_NAME !== 'utf8mb4'
                || $openingKey->COLLATION_NAME !== 'utf8mb4_unicode_ci'
            ) {
                throw new RuntimeException('career_openings.opening_key must be varchar(100) NOT NULL using utf8mb4_unicode_ci.');
            }
        }
    }

    private function openingKeyDefinition(): object
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return (object) [
                'DATA_TYPE' => 'varchar',
                'CHARACTER_MAXIMUM_LENGTH' => 100,
                'CHARACTER_SET_NAME' => null,
                'COLLATION_NAME' => null,
            ];
        }

        $column = DB::selectOne(
            'SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, CHARACTER_SET_NAME, COLLATION_NAME, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            ['career_openings', 'opening_key']
        );

        if ($column === null) {
            throw new RuntimeException('career_openings.opening_key could not be inspected.');
        }

        return $column;
    }

    private function assertNoUnexpectedOrphans(): void
    {
        $allowedLegacyKeys = array_keys(self::LEGACY_INTERNSHIP_OPENINGS);
        $orphans = [];

        foreach (self::FOREIGN_KEYS as $table => $_) {
            $orphanKeys = DB::table("{$table} as registrations")
                ->leftJoin('career_openings as openings', function (JoinClause $join): void {
                    $this->joinByOpeningKey($join);
                })
                ->whereNotNull('registrations.job_id')
                ->whereNull('openings.opening_key')
                ->distinct()
                ->pluck('registrations.job_id')
                ->all();

            if ($table === 'internship_registrations') {
                $orphanKeys = array_values(array_diff($orphanKeys, $allowedLegacyKeys));
            }

            if ($orphanKeys !== []) {
                $orphans[$table] = $orphanKeys;
            }
        }

        if ($orphans !== []) {
            throw new RuntimeException(
                'Foreign keys were not added because registrations reference missing career openings: '
                .json_encode($orphans, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                .'. Resolve these records explicitly and rerun the migration.'
            );
        }
    }

    private function assertRegistrationTypesMatchOpenings(): void
    {
        foreach (self::FOREIGN_KEYS as $table => $_) {
            $expectedType = $table === 'staff_registrations' ? 'professional' : 'internship';
            $mismatchedKeys = DB::table("{$table} as registrations")
                ->join('career_openings as openings', function (JoinClause $join): void {
                    $this->joinByOpeningKey($join);
                })
                ->whereNotNull('registrations.job_id')
                ->where('openings.type', '!=', $expectedType)
                ->distinct()
                ->pluck('registrations.job_id')
                ->all();

            if ($mismatchedKeys !== []) {
                throw new RuntimeException(
                    "{$table} contains job_id values whose career-opening type is not {$expectedType}: "
                    .json_encode($mismatchedKeys, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    .'. No registration data was changed.'
                );
            }
        }
    }

    private function joinByOpeningKey(JoinClause $join): void
    {
        $jobIdColumn = DB::connection()->getDriverName() === 'mysql'
            ? DB::raw('registrations.job_id COLLATE utf8mb4_unicode_ci')
            : 'registrations.job_id';

        $join->on($jobIdColumn, '=', 'openings.opening_key');
    }

    private function assertLegacyKeysAreAvailable(): void
    {
        foreach (self::LEGACY_INTERNSHIP_OPENINGS as $openingKey => $_) {
            $existingType = DB::table('career_openings')
                ->where('opening_key', $openingKey)
                ->value('type');

            if ($existingType !== null && $existingType !== 'internship') {
                throw new RuntimeException("Legacy key {$openingKey} already belongs to a non-internship opening.");
            }
        }
    }

    private function createClosedLegacyOpenings(): void
    {
        $now = now();

        foreach (self::LEGACY_INTERNSHIP_OPENINGS as $openingKey => [$title, $category]) {
            if (DB::table('career_openings')->where('opening_key', $openingKey)->exists()) {
                continue;
            }

            DB::table('career_openings')->insert([
                'opening_key' => $openingKey,
                'type' => 'internship',
                'title' => $title,
                'category' => $category,
                'major' => 'Data lama',
                'location' => 'Surabaya',
                'work_system' => 'Tidak tersedia',
                'education' => 'Tidak tersedia',
                'qualifications' => 'Data kompatibilitas untuk lamaran lama.',
                'description' => 'Lowongan kompatibilitas untuk data lamaran lama. Lowongan ini telah ditutup dan tidak menerima pendaftaran baru.',
                'benefits' => 'Tidak berlaku; lowongan telah ditutup.',
                'duration' => null,
                'status' => 'closed',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function assertExistingForeignKeysAreCompatible(): void
    {
        foreach (self::FOREIGN_KEYS as $table => $name) {
            $foreignKeys = Schema::getForeignKeys($table);
            $jobIdForeignKeys = collect($foreignKeys)
                ->filter(fn (array $foreignKey): bool => in_array('job_id', $foreignKey['columns'], true));

            foreach ($jobIdForeignKeys as $foreignKey) {
                if (
                    $foreignKey['name'] !== $name
                    || $foreignKey['foreign_table'] !== 'career_openings'
                    || $foreignKey['foreign_columns'] !== ['opening_key']
                    || $foreignKey['on_update'] !== 'cascade'
                    || $foreignKey['on_delete'] !== 'restrict'
                ) {
                    throw new RuntimeException("{$table}.job_id already has an incompatible foreign key.");
                }
            }
        }
    }

    private function alignJobIdColumn(string $table, object $openingKey): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $column = DB::selectOne(
                'SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, CHARACTER_SET_NAME, COLLATION_NAME, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, 'job_id']
            );

            if ($column === null) {
                throw new RuntimeException("{$table}.job_id could not be inspected.");
            }

            $matches = strtolower($column->DATA_TYPE) === strtolower($openingKey->DATA_TYPE)
                && (int) $column->CHARACTER_MAXIMUM_LENGTH === (int) $openingKey->CHARACTER_MAXIMUM_LENGTH
                && $column->CHARACTER_SET_NAME === $openingKey->CHARACTER_SET_NAME
                && $column->COLLATION_NAME === $openingKey->COLLATION_NAME;

            if ($matches) {
                return;
            }

            $hasJobIdForeignKey = collect(Schema::getForeignKeys($table))
                ->contains(fn (array $foreignKey): bool => in_array('job_id', $foreignKey['columns'], true));
            if ($hasJobIdForeignKey) {
                throw new RuntimeException("{$table}.job_id has a foreign key and cannot be aligned safely.");
            }

            $length = (int) $openingKey->CHARACTER_MAXIMUM_LENGTH;
            $nullability = $column->IS_NULLABLE === 'YES' ? 'NULL' : 'NOT NULL';

            DB::statement(
                "ALTER TABLE `{$table}` MODIFY `job_id` VARCHAR({$length}) CHARACTER SET {$openingKey->CHARACTER_SET_NAME} COLLATE {$openingKey->COLLATION_NAME} {$nullability}"
            );

            return;
        }

        $column = collect(Schema::getColumns($table))
            ->first(fn (array $column): bool => $column['name'] === 'job_id');

        if ($column === null) {
            throw new RuntimeException("{$table}.job_id could not be inspected.");
        }

        $hasJobIdForeignKey = collect(Schema::getForeignKeys($table))
            ->contains(fn (array $foreignKey): bool => in_array('job_id', $foreignKey['columns'], true));
        if ($hasJobIdForeignKey && ! str_contains(strtolower($column['type']), 'varchar(100)')) {
            throw new RuntimeException("{$table}.job_id has a foreign key and cannot be aligned safely.");
        }

        if (! str_contains(strtolower($column['type']), 'varchar(100)')) {
            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $jobId = $blueprint->string('job_id', 100);
                $column['nullable'] ? $jobId->nullable() : $jobId->nullable(false);
                $jobId->change();
            });
        }
    }

    private function addForeignKeyIfMissing(string $table, string $name): void
    {
        if ($this->foreignKeyByName($table, $name) !== null) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($name): void {
            $blueprint->foreign('job_id', $name)
                ->references('opening_key')
                ->on('career_openings')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
        });
    }

    private function foreignKeyByName(string $table, string $name): ?array
    {
        return collect(Schema::getForeignKeys($table))
            ->first(fn (array $foreignKey): bool => $foreignKey['name'] === $name);
    }
};
