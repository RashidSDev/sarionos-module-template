<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Sarionos\ModuleSupport\Folders\FolderSchema;

return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection(
            $this->getConnection()
        );

        $moduleKey = config("sarionos.module_key");

        if (! is_string($moduleKey)
            || preg_match("/^[a-z0-9]+(?:-[a-z0-9]+)*$/", $moduleKey) !== 1
        ) {
            throw new LogicException("Invalid module identity.");
        }

        $schema = $connection->getSchemaBuilder();

        if (
            $schema->hasTable(FolderSchema::COLLECTIONS)
            || $schema->hasTable(FolderSchema::FOLDERS)
            || $schema->hasTable(
                'module_documentation_placements'
            )
        ) {
            throw new LogicException(
                'Documentation folder persistence already exists.'
            );
        }

        /*
         * Shared module-local folder persistence.
         * The module owns its documentation associations.
         */
        FolderSchema::install($schema);

        $schema->create(
            'module_documentation_placements',
            static function (Blueprint $table): void {
                $table->string('document_key', 191)
                    ->primary();

                $table->uuid('collection_uuid');
                $table->uuid('folder_uuid');

                $table->timestamps();

                $table->index(
                    ['collection_uuid', 'folder_uuid'],
                    'mdp_collection_folder_idx'
                );

                $table->foreign(
                    ['collection_uuid', 'folder_uuid'],
                    'mdp_collection_folder_fk'
                )
                    ->references(['collection_uuid', 'uuid'])
                    ->on(FolderSchema::FOLDERS)
                    ->restrictOnDelete();
            }
        );

        $connection->transaction(
            static function () use ($connection, $moduleKey): void {
                $collectionUuid =
                    strtolower((string) Str::uuid());

                $now = now();

                $connection
                    ->table(FolderSchema::COLLECTIONS)
                    ->insert([
                        'uuid' => $collectionUuid,
                        'collection_key' =>
                            $moduleKey . ":documentation",
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                /*
                 * Initial standard documentation categories.
                 * These names are initial migration data,
                 * not runtime folder identities.
                 */
                $categories = [
                    'overview' => 'Overview',
                    'functionality' => 'Functionality',
                    'architecture' => 'Architecture',
                    'integration' => 'Integration',
                    'administration' => 'Administration',
                    'user-guides' => 'User Guides',
                ];

                $sortOrder = 0;

                foreach ($categories as $name) {
                    $uuid = strtolower(
                        (string) Str::uuid()
                    );

                    $connection
                        ->table(FolderSchema::FOLDERS)
                        ->insert([
                            'uuid' => $uuid,
                            'collection_uuid' =>
                                $collectionUuid,
                            'parent_uuid' => null,
                            'name' => $name,
                            'sort_order' => $sortOrder++,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                }
            }
        );
    }

    public function down(): void
    {
        $connection = DB::connection(
            $this->getConnection()
        );

        $schema = $connection->getSchemaBuilder();

        foreach ([
            'module_documentation_placements',
            FolderSchema::FOLDERS,
            FolderSchema::COLLECTIONS,
        ] as $table) {
            if (
                $schema->hasTable($table)
                && $connection->table($table)->exists()
            ) {
                throw new LogicException(
                    'Cannot remove retained folder persistence.'
                );
            }
        }

        $schema->dropIfExists(
            'module_documentation_placements'
        );

        $schema->dropIfExists(FolderSchema::FOLDERS);
        $schema->dropIfExists(FolderSchema::COLLECTIONS);
    }
};
