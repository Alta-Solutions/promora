<?php

use App\Models\Database;
use App\Support\MigrationRunner;
use PHPUnit\Framework\TestCase;

class MigrationRunnerCollationTest extends TestCase {
    public function testArchiveCollationFollowsExistingOwnerColumn(): void {
        $db = new MigrationRunnerCollationFakeDb('utf8mb4_general_ci', 'utf8mb4_unicode_ci');
        $this->runArchiveCollationMigration($db);

        $this->assertCount(2, $db->queries);
        $this->assertStringContainsString(
            'ALTER TABLE `promotion_archives` MODIFY `store_hash` VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL',
            preg_replace('/\s+/', ' ', $db->queries[0])
        );
        $this->assertStringContainsString(
            'ALTER TABLE `promotion_product_history` MODIFY `store_hash` VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL',
            preg_replace('/\s+/', ' ', $db->queries[1])
        );
    }

    public function testMatchingArchiveCollationNeedsNoAlter(): void {
        $db = new MigrationRunnerCollationFakeDb('utf8mb4_unicode_ci', 'utf8mb4_unicode_ci');
        $this->runArchiveCollationMigration($db);

        $this->assertSame([], $db->queries);
    }

    public function testUnexpectedCollationCannotEnterDdl(): void {
        $db = new MigrationRunnerCollationFakeDb('utf8mb4_unicode_ci; DROP TABLE x', 'utf8mb4_general_ci');

        $this->expectException(RuntimeException::class);
        $this->runArchiveCollationMigration($db);
    }

    private function runArchiveCollationMigration(Database $db): void {
        $runner = new MigrationRunner($db);
        $method = new ReflectionMethod($runner, 'migrations');
        $migrations = $method->invoke($runner);
        $migrations['202612160001_archive_store_hash_collation']();
    }
}

class MigrationRunnerCollationFakeDb extends Database {
    public array $queries = [];

    public function __construct(private string $ownerCollation, private string $archiveCollation) {}

    public function fetchOne($sql, $params = []) {
        if (strpos($sql, 'INFORMATION_SCHEMA.COLUMNS') === false) {
            throw new RuntimeException('Unexpected database read');
        }
        return ['COLLATION_NAME' => $params[0] === 'promotion_products'
            ? $this->ownerCollation : $this->archiveCollation];
    }

    public function query($sql, $params = []) {
        $this->queries[] = $sql;
        return true;
    }
}
