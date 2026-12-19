<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Sarionos\ModuleSupport\Folders\FolderSchema;
use Tests\TestCase;

final class DocumentationFolderPersistenceTest extends TestCase
{
    public function test_generic_documentation_migration(): void
    {
        self::assertSame('testing', app()->environment());

        config([
            'database.default' => 'documentation_proof',
            'database.connections.documentation_proof' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'sarionos.module_key' => 'documentation-proof',
        ]);

        DB::purge('documentation_proof');

        $connection = DB::connection('documentation_proof');

        self::assertInstanceOf(
            SQLiteConnection::class,
            $connection
        );

        self::assertSame(
            ':memory:',
            $connection->getDatabaseName()
        );

        self::assertSame(
            1,
            (int) $connection->selectOne(
                'PRAGMA foreign_keys'
            )->foreign_keys
        );

        $migration = require database_path(
            'migrations/2026_12_19_140000_create_documentation_folder_persistence.php'
        );

        $migration->up();

        $schema = $connection->getSchemaBuilder();

        self::assertTrue(
            $schema->hasTable(FolderSchema::COLLECTIONS)
        );

        self::assertTrue(
            $schema->hasTable(FolderSchema::FOLDERS)
        );

        self::assertTrue(
            $schema->hasTable('module_documentation_placements')
        );

        $collections = $connection
            ->table(FolderSchema::COLLECTIONS)
            ->get();

        self::assertCount(1, $collections);

        $collection = $collections->first();

        self::assertSame(
            'documentation-proof:documentation',
            $collection->collection_key
        );

        $folders = $connection
            ->table(FolderSchema::FOLDERS)
            ->orderBy('sort_order')
            ->get();

        self::assertCount(6, $folders);

        self::assertSame([
            'Overview',
            'Functionality',
            'Architecture',
            'Integration',
            'Administration',
            'User Guides',
        ], $folders->pluck('name')->all());

        foreach ($folders as $position => $folder) {
            self::assertSame(
                $collection->uuid,
                $folder->collection_uuid
            );

            self::assertNull($folder->parent_uuid);

            self::assertSame(
                $position,
                (int) $folder->sort_order
            );
        }

        self::assertSame(
            0,
            $connection
                ->table('module_documentation_placements')
                ->count()
        );

        self::assertSame(
            'ok',
            $connection->selectOne(
                'PRAGMA integrity_check'
            )->integrity_check
        );

        self::assertSame(
            [],
            $connection->select('PRAGMA foreign_key_check')
        );

        try {
            $migration->down();

            self::fail(
                'Migration removed retained folder data.'
            );
        } catch (LogicException $exception) {
            self::assertSame(
                'Cannot remove retained folder persistence.',
                $exception->getMessage()
            );
        }

        self::assertEquals(
            $collections->all(),
            $connection
                ->table(FolderSchema::COLLECTIONS)
                ->get()
                ->all()
        );

        self::assertEquals(
            $folders->all(),
            $connection
                ->table(FolderSchema::FOLDERS)
                ->orderBy('sort_order')
                ->get()
                ->all()
        );

        self::assertTrue(
            $schema->hasTable('module_documentation_placements')
        );

        $service = new \App\Services\Documentation\DocumentationFolderService();

        $authorize = static fn (string $operation): bool =>
            in_array($operation, ['list', 'place'], true);

        $documents = [
            [
                'key' => 'proof-document',
                'title' => 'Proof document',
                'version' => '1.0',
            ],
        ];

        $approvedKeys = ['proof-document'];

        $library = $service->library($documents, $authorize);

        self::assertCount(6, $library['categories']);
        self::assertCount(1, $library['documents']);
        self::assertSame(
            '__all__',
            $library['documents'][0]['category']
        );

        $destinations = [
            $folders[0]->uuid,
            $folders[0]->uuid,
            $folders[3]->uuid,
            null,
        ];

        foreach ($destinations as $destination) {
            $result = $service->placeDocument(
                'proof-document',
                $destination,
                $approvedKeys,
                $authorize
            );

            self::assertSame([
                'document_key' => 'proof-document',
                'folder_id' => $destination,
            ], $result);

            $library = $service->library(
                $documents,
                $authorize
            );

            self::assertCount(1, $library['documents']);

            self::assertSame(
                array_merge($documents[0], [
                    'category' => $destination ?? '__all__',
                ]),
                $library['documents'][0]
            );

            self::assertSame(
                $destination === null ? 0 : 1,
                $connection
                    ->table('module_documentation_placements')
                    ->count()
            );

            foreach ($library['categories'] as $id => $category) {
                self::assertCount(
                    $id === $destination ? 1 : 0,
                    $category['documents']
                );
            }

            self::assertSame(
                0,
                $connection->transactionLevel()
            );
        }

        try {
            $service->placeDocument(
                'proof-document',
                $folders[0]->uuid,
                $approvedKeys,
                static fn (string $operation): bool =>
                    $operation === 'list'
            );

            self::fail('Read-only placement was accepted.');
        } catch (\Illuminate\Auth\Access\AuthorizationException $exception) {
            self::assertSame(
                'Access denied.',
                $exception->getMessage()
            );
        }

        try {
            $service->placeDocument(
                'unapproved-document',
                $folders[0]->uuid,
                $approvedKeys,
                $authorize
            );

            self::fail('Unapproved document was accepted.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            self::assertArrayHasKey(
                'document',
                $exception->errors()
            );
        }

        try {
            $service->placeDocument(
                'proof-document',
                '00000000-0000-4000-8000-000000000001',
                $approvedKeys,
                $authorize
            );

            self::fail('Unknown destination was accepted.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            self::assertArrayHasKey(
                'folder_id',
                $exception->errors()
            );
        }

        try {
            $service->library(
                $documents,
                static fn (string $operation): bool => false
            );

            self::fail('Unauthorized library access was accepted.');
        } catch (\Illuminate\Auth\Access\AuthorizationException $exception) {
            self::assertInstanceOf(
                \Illuminate\Auth\Access\AuthorizationException::class,
                $exception
            );
        }

        self::assertSame(
            0,
            $connection
                ->table('module_documentation_placements')
                ->count()
        );

        self::assertSame(
            [],
            $connection->select('PRAGMA foreign_key_check')
        );

        self::assertSame(
            0,
            $connection->transactionLevel()
        );

        DB::purge('documentation_proof');
    }
}
