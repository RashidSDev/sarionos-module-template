<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Documentation\DocumentationFolderService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Sarionos\ModuleSupport\Folders\FolderSchema;
use Tests\TestCase;

final class DocumentationFolderNativeMariaDbTest extends TestCase
{
    private const CONNECTION = 'documentation_folder_native_regression';

    private const DOCUMENT = 'module-scaffold-overview';

    private const PLACEMENTS = 'module_documentation_placements';

    private Connection $db;

    private Migration $migration;

    private DocumentationFolderService $service;

    private string $originalConnection;

    private string $collectionUuid;

    private string $integrationUuid;

    private function allow(): Closure
    {
        return static fn (): bool => true;
    }

    private function readOnly(): Closure
    {
        return static fn (string $operation): bool =>
            $operation === 'list';
    }

    private function documents(): array
    {
        return [[
            'key' => self::DOCUMENT,
            'title' => 'SarionOS Module Scaffold Overview',
            'category' => 'integration',
            'description' => 'Approved documentation fixture.',
            'version' => '1.0',
            'date' => '2026-12-19',
        ]];
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(["sarionos.module_key" => "documentation-proof"]);
        $this->originalConnection =
            DB::getDefaultConnection();

        $socket = getenv('SARIONOS_DOCUMENTATION_NATIVE_TEST_SOCKET');

        if ($socket === false || $socket === '') {
            self::markTestSkipped(
                'Isolated native MariaDB instance is required.'
            );
        }

        if (
            !app()->environment('testing')
            || preg_match(
                '~\A/tmp/sarionos-doc-db\.[A-Za-z0-9]+/server\.sock\z~D',
                $socket
            ) !== 1
            || filetype($socket) !== 'socket'
        ) {
            throw new LogicException(
                'Native documentation proof socket is invalid.'
            );
        }

        config([
            'database.connections.' . self::CONNECTION => [
                'driver' => 'mariadb',
                'url' => null,
                'host' => 'localhost',
                'port' => 0,
                'database' => 'sarionos_documentation_proof',
                'username' => 'root',
                'password' => '',
                'unix_socket' => $socket,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'engine' => 'InnoDB',
                'options' => [],
            ],
        ]);

        DB::purge(self::CONNECTION);

        $this->db = DB::connection(self::CONNECTION);

        $identity = $this->db->selectOne(
            'SELECT @@datadir AS data_directory,
                    (@@skip_networking + 0) AS networking_disabled,
                    DATABASE() AS database_name,
                    @@foreign_key_checks AS foreign_keys'
        );

        self::assertSame(
            dirname($socket) . '/data/',
            (string) $identity->data_directory
        );

        self::assertSame(
            1,
            (int) $identity->networking_disabled
        );

        self::assertSame(
            'sarionos_documentation_proof',
            $identity->database_name
        );

        self::assertSame(
            1,
            (int) $identity->foreign_keys
        );

        DB::setDefaultConnection(self::CONNECTION);

        /*
         * Reset only the documentation fixture tables on
         * the verified private, network-disabled instance.
         */
        $schema = $this->db->getSchemaBuilder();

        $schema->dropIfExists(self::PLACEMENTS);
        $schema->dropIfExists(FolderSchema::FOLDERS);
        $schema->dropIfExists(FolderSchema::COLLECTIONS);

        $this->migration = require database_path(
            'migrations/2026_12_19_140000_create_documentation_folder_persistence.php'
        );

        $this->migration->up();

        $this->service = new DocumentationFolderService();

        $this->collectionUuid = $this->db
            ->table(FolderSchema::COLLECTIONS)
            ->where('collection_key', 'documentation-proof:documentation')
            ->value('uuid');

        self::assertSame(
            0,
            $this->db->table(self::PLACEMENTS)->count()
        );

        $this->integrationUuid = $this->db
            ->table(FolderSchema::FOLDERS)
            ->where('collection_uuid', $this->collectionUuid)
            ->where('name', 'Integration')
            ->value('uuid');

        self::assertTrue(Str::isUuid($this->integrationUuid));

        $initial = $this->library();

        self::assertCount(1, $initial['documents']);

        self::assertSame(
            '__all__',
            $initial['documents'][0]['category']
        );

        $this->service->placeDocument(
            self::DOCUMENT,
            $this->integrationUuid,
            [self::DOCUMENT],
            $this->allow()
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->originalConnection)) {
            DB::setDefaultConnection(
                $this->originalConnection
            );

            DB::purge(self::CONNECTION);
        }

        parent::tearDown();
    }

    private function library(): array
    {
        return $this->service->library(
            $this->documents(),
            $this->readOnly()
        );
    }

    public function test_initial_collection_and_categories(): void
    {
        self::assertTrue(
            Str::isUuid($this->collectionUuid)
        );

        self::assertSame(
            1,
            $this->db
                ->table(FolderSchema::COLLECTIONS)
                ->count()
        );

        $library = $this->library();

        self::assertCount(6, $library['categories']);

        self::assertSame(
            [
                'Overview',
                'Functionality',
                'Architecture',
                'Integration',
                'Administration',
                'User Guides',
            ],
            array_column($library['tree'], 'label')
        );

        self::assertSame(
            1,
            $this->db->table(self::PLACEMENTS)->count()
        );
    }

    public function test_existing_document_association(): void
    {
        $library = $this->library();

        self::assertCount(1, $library['documents']);

        self::assertSame(
            $this->integrationUuid,
            $library['documents'][0]['category']
        );

        self::assertSame(
            'Integration',
            $library['categories'][
                $this->integrationUuid
            ]['label']
        );

        self::assertSame(
            [$library['documents'][0]],
            $library['categories'][
                $this->integrationUuid
            ]['documents']
        );
    }

    public function test_rename_preserves_document_association(): void
    {
        $engine = $this->service->engine($this->allow());

        $engine->rename(
            $this->integrationUuid,
            'Integration Contracts'
        );

        $library = $this->library();

        self::assertSame(
            'Integration Contracts',
            $library['categories'][
                $this->integrationUuid
            ]['label']
        );

        self::assertSame(
            $this->integrationUuid,
            $library['documents'][0]['category']
        );

        self::assertSame(
            self::DOCUMENT,
            $library['documents'][0]['key']
        );

        self::assertSame(
            '1.0',
            $library['documents'][0]['version']
        );
    }

    public function test_nested_folder_and_document_move(): void
    {
        $engine = $this->service->engine($this->allow());

        $parent = $engine->create('Technical Reference');

        $engine->move(
            $this->integrationUuid,
            $parent['id']
        );

        $library = $this->library();

        self::assertSame(
            $parent['id'],
            $library['categories'][
                $this->integrationUuid
            ]['parent_id']
        );

        self::assertSame(
            $this->integrationUuid,
            $library['documents'][0]['category']
        );

        $parentNode = collect($library['tree'])
            ->firstWhere('id', $parent['id']);

        self::assertNotNull($parentNode);

        self::assertSame(
            $this->integrationUuid,
            $parentNode['children'][0]['id']
        );
    }

    public function test_native_document_placement_lifecycle(): void
    {
        $engine = $this->service->engine($this->allow());
        $destination = $engine->create('Placement Destination');
        $destinationId = $destination['id'];

        $approved = [self::DOCUMENT];

        $before = $this->library()['documents'][0];

        self::assertSame(
            $this->integrationUuid,
            $before['category']
        );

        foreach ([
            $destinationId,
            $destinationId,
            null,
            $this->integrationUuid,
        ] as $folderId) {
            $result = $this->service->placeDocument(
                self::DOCUMENT,
                $folderId,
                $approved,
                $this->allow()
            );

            self::assertSame([
                'document_key' => self::DOCUMENT,
                'folder_id' => $folderId,
            ], $result);

            $placements = $this->db
                ->table(self::PLACEMENTS);

            self::assertSame(
                $folderId === null ? 0 : 1,
                $placements->count()
            );

            self::assertSame(
                $folderId,
                $placements
                    ->where('document_key', self::DOCUMENT)
                    ->value('folder_uuid')
            );

            $library = $this->library();

            self::assertCount(1, $library['documents']);

            $expected = $before;
            $expected['category'] = $folderId ?? '__all__';

            self::assertSame(
                $expected,
                $library['documents'][0]
            );

            foreach ($library['categories'] as $id => $category) {
                self::assertSame(
                    $id === $folderId ? [$expected] : [],
                    $category['documents']
                );
            }

            self::assertSame(
                0,
                $this->db->transactionLevel()
            );
        }

        $engine->deleteEmpty($destinationId);

        self::assertArrayNotHasKey(
            $destinationId,
            $this->library()['categories']
        );

        self::assertSame(
            $before,
            $this->library()['documents'][0]
        );
    }

    public function test_occupied_folder_cannot_be_deleted(): void
    {
        $engine = $this->service->engine($this->allow());

        try {
            $engine->deleteEmpty($this->integrationUuid);

            self::fail('Occupied folder was deleted.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey(
                'folder',
                $exception->errors()
            );
        }

        self::assertCount(6, $this->library()['categories']);

        self::assertSame(
            1,
            $this->db->table(self::PLACEMENTS)->count()
        );
    }

    public function test_database_protects_document_association(): void
    {
        $this->expectException(QueryException::class);

        $this->db
            ->table(FolderSchema::FOLDERS)
            ->where('uuid', $this->integrationUuid)
            ->delete();
    }

    public function test_deleted_category_is_not_recreated(): void
    {
        $engine = $this->service->engine($this->allow());

        $overview = collect($engine->folders())
            ->firstWhere('name', 'Overview');

        self::assertNotNull($overview);

        $engine->deleteEmpty($overview['id']);

        $library = $this->library();

        self::assertCount(5, $library['categories']);

        self::assertArrayNotHasKey(
            $overview['id'],
            $library['categories']
        );

        self::assertCount(
            5,
            $this->library()['categories']
        );
    }

    public function test_unplaced_approved_documents_remain_visible(): void
    {
        $documents = $this->documents();

        $documents[] = [
            'key' => 'approved-new-document',
            'title' => 'New approved document',
        ];

        $library = $this->service->library(
            $documents,
            $this->readOnly()
        );

        self::assertCount(2, $library['documents']);

        self::assertSame(
            '__all__',
            $library['documents'][1]['category']
        );
    }

    public function test_unknown_placement_does_not_publish_content(): void
    {
        $this->db->table(self::PLACEMENTS)->insert([
            'document_key' => 'unapproved-document',
            'collection_uuid' => $this->collectionUuid,
            'folder_uuid' => $this->integrationUuid,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $library = $this->library();

        self::assertCount(1, $library['documents']);

        self::assertSame(
            self::DOCUMENT,
            $library['documents'][0]['key']
        );
    }

    public function test_read_only_authority_cannot_mutate_folders(): void
    {
        $engine = $this->service->engine($this->readOnly());

        $operations = [
            fn () => $engine->create('Denied'),
            fn () => $engine->rename(
                $this->integrationUuid,
                'Denied'
            ),
            fn () => $engine->move(
                $this->integrationUuid,
                null
            ),
            fn () => $engine->deleteEmpty(
                $this->integrationUuid
            ),
        ];

        $before = $this->library();

        foreach ($operations as $operation) {
            try {
                $operation();

                self::fail('Read-only authority mutated folders.');
            } catch (AuthorizationException) {
                self::assertSame(
                    $before,
                    $this->library()
                );
            }
        }
    }

    public function test_missing_read_authority_is_denied(): void
    {
        $this->expectException(AuthorizationException::class);

        $this->service->library(
            $this->documents(),
            static fn (): bool => false
        );
    }

    public function test_duplicate_approved_document_is_rejected(): void
    {
        $this->expectException(LogicException::class);

        $this->service->library(
            array_merge(
                $this->documents(),
                $this->documents()
            ),
            $this->readOnly()
        );
    }

    public function test_migration_cannot_destroy_retained_data(): void
    {
        try {
            $this->migration->down();

            self::fail('Destructive rollback was accepted.');
        } catch (LogicException $exception) {
            self::assertSame(
                'Cannot remove retained folder persistence.',
                $exception->getMessage()
            );
        }

        self::assertCount(6, $this->library()['categories']);

        self::assertSame(
            1,
            $this->db->table(self::PLACEMENTS)->count()
        );
    }

    public function test_concurrent_writer_cannot_bypass_collection_lock(): void
    {
        $secondName = 'documentation_folder_second_writer';

        config([
            'database.connections.' . $secondName =>
                config('database.connections.' . self::CONNECTION),
        ]);

        DB::purge($secondName);

        $second = DB::connection($secondName);

        try {
            self::assertNotSame(
                $this->db->getPdo(),
                $second->getPdo()
            );

            $second->statement(
                'SET SESSION innodb_lock_wait_timeout = 1'
            );

            $firstAdapter =
                new \Sarionos\ModuleSupport\Folders\DatabaseFolderAdapter(
                    $this->db,
                    $this->collectionUuid,
                    $this->allow(),
                    static fn (): bool => false
                );

            $secondEngine =
                new \Sarionos\ModuleSupport\Folders\FolderEngine(
                    new \Sarionos\ModuleSupport\Folders\DatabaseFolderAdapter(
                        $second,
                        $this->collectionUuid,
                        $this->allow(),
                        static fn (): bool => false
                    )
                );

            $created = $firstAdapter->synchronized(
                function () use (
                    $firstAdapter,
                    $secondEngine,
                    $second
                ): array {
                    $folder = $firstAdapter->insert(
                        'Concurrent Folder',
                        null
                    );

                    try {
                        $secondEngine->create(
                            'Concurrent Folder'
                        );

                        self::fail(
                            'Concurrent writer bypassed collection lock.'
                        );
                    } catch (QueryException $exception) {
                        self::assertSame(
                            1205,
                            (int) ($exception->errorInfo[1] ?? 0)
                        );
                    }

                    self::assertSame(
                        0,
                        $second->transactionLevel()
                    );

                    return $folder;
                }
            );

            self::assertSame(
                0,
                $this->db->transactionLevel()
            );

            try {
                $secondEngine->create(
                    ' concurrent folder '
                );

                self::fail(
                    'Duplicate accepted after collection lock release.'
                );
            } catch (ValidationException $exception) {
                self::assertArrayHasKey(
                    'name',
                    $exception->errors()
                );
            }

            self::assertSame(
                1,
                $this->db
                    ->table(FolderSchema::FOLDERS)
                    ->where(
                        'collection_uuid',
                        $this->collectionUuid
                    )
                    ->where('name', 'Concurrent Folder')
                    ->count()
            );

            self::assertSame(
                $created['id'],
                $this->db
                    ->table(FolderSchema::FOLDERS)
                    ->where(
                        'collection_uuid',
                        $this->collectionUuid
                    )
                    ->where('name', 'Concurrent Folder')
                    ->value('uuid')
            );

            $recovered = $secondEngine->create(
                'Second Writer Recovered'
            );

            self::assertSame(
                'Second Writer Recovered',
                $recovered['name']
            );

            self::assertSame(
                0,
                $second->transactionLevel()
            );
        } finally {
            DB::purge($secondName);
        }
    }
}
