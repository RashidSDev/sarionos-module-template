<?php

declare(strict_types=1);

namespace App\Services\Documentation;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Sarionos\ModuleSupport\Folders\DatabaseFolderAdapter;
use Sarionos\ModuleSupport\Folders\FolderEngine;
use Sarionos\ModuleSupport\Folders\FolderSchema;

/**
 * Connects the module-owned approved documentation catalogue
 * to the universal folder engine.
 *
 * Folder operations remain implemented by ModuleSupport.
 * Document content and access remain module-owned.
 */
final class DocumentationFolderService
{
    private const PLACEMENTS = 'module_documentation_placements';

    /**
     * The authorization callback must be supplied by a trusted
     * server-side consumer using Core-validated permissions.
     */
    public function engine(
        Closure $authorization
    ): FolderEngine {
        return new FolderEngine(
            $this->adapter(
                DB::connection(),
                $authorization
            )
        );
    }

    /**
     * Project the approved document catalogue into its
     * persistent logical folder hierarchy.
     *
     * Unplaced approved documents remain visible under
     * All documents. Unknown placement keys never publish
     * additional documents.
     */
    public function library(
        array $documents,
        Closure $authorization
    ): array {
        $connection = DB::connection();

        $adapter = $this->adapter(
            $connection,
            $authorization
        );

        $adapter->authorize('list');

        return $adapter->synchronized(
            function () use (
                $connection,
                $adapter,
                $documents
            ): array {
                $engine = new FolderEngine($adapter);

                $categories = [];

                foreach ($engine->folders() as $folder) {
                    $categories[$folder['id']] = [
                        'label' => $folder['name'],
                        'description' => '',
                        'parent_id' => $folder['parent_id'],
                        'sort_order' => $folder['sort_order'],
                        'documents' => [],
                    ];
                }

                $placements = $connection
                    ->table(self::PLACEMENTS)
                    ->useWritePdo()
                    ->where(
                        'collection_uuid',
                        $this->collectionUuid($connection)
                    )
                    ->pluck(
                        'folder_uuid',
                        'document_key'
                    )
                    ->all();

                $result = [];
                $seen = [];

                foreach ($documents as $document) {
                    $key = $document['key'] ?? null;

                    if (
                        !is_string($key)
                        || $key === ''
                        || isset($seen[$key])
                    ) {
                        throw new LogicException(
                            'Invalid approved document identity.'
                        );
                    }

                    $seen[$key] = true;

                    $folderId = $placements[$key] ?? null;

                    if (
                        $folderId !== null
                        && !isset($categories[$folderId])
                    ) {
                        throw new LogicException(
                            'Invalid documentation folder association.'
                        );
                    }

                    $document['category'] =
                        $folderId ?? '__all__';

                    $result[] = $document;

                    if ($folderId !== null) {
                        $categories[$folderId]['documents'][] =
                            $document;
                    }
                }

                return [
                    'categories' => $categories,
                    'documents' => $result,
                    'tree' => $engine->tree(),
                ];
            }
        );
    }

    public function placeDocument(
        string $documentKey,
        ?string $folderId,
        array $approvedDocumentKeys,
        Closure $authorization
    ): array {
        if (
            $authorization('list') !== true
            || $authorization('place') !== true
        ) {
            throw new \Illuminate\Auth\Access\AuthorizationException(
                'Access denied.'
            );
        }

        if (!in_array($documentKey, $approvedDocumentKeys, true)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'document' => 'Unknown documentation identity.',
            ]);
        }

        $connection = DB::connection();
        $collectionUuid = $this->collectionUuid($connection);
        $adapter = $this->adapter($connection, $authorization);

        return $adapter->synchronized(function () use (
            $connection,
            $collectionUuid,
            $adapter,
            $authorization,
            $documentKey,
            $folderId
        ): array {
            $adapter->authorize('list');

            if ($authorization('place') !== true) {
                throw new \Illuminate\Auth\Access\AuthorizationException(
                    'Access denied.'
                );
            }

            $folders = (new FolderEngine($adapter))->folders();

            if (
                $folderId !== null
                && !in_array($folderId, array_column($folders, 'id'), true)
            ) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'folder_id' => 'Unknown destination folder.',
                ]);
            }

            $existing = $connection
                ->table(self::PLACEMENTS)
                ->useWritePdo()
                ->where('document_key', $documentKey)
                ->lockForUpdate()
                ->first();

            if (
                $existing !== null
                && (
                    $existing->collection_uuid !== $collectionUuid
                    || $existing->document_key !== $documentKey
                )
            ) {
                throw new LogicException(
                    'Documentation placement identity mismatch.'
                );
            }

            $placement = $connection
                ->table(self::PLACEMENTS)
                ->where('document_key', $documentKey)
                ->where('collection_uuid', $collectionUuid);

            if ($folderId === null) {
                $placement->delete();
            } elseif ($existing === null) {
                $connection->table(self::PLACEMENTS)->insert([
                    'document_key' => $documentKey,
                    'collection_uuid' => $collectionUuid,
                    'folder_uuid' => $folderId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } elseif ($existing->folder_uuid !== $folderId) {
                $placement->update([
                    'folder_uuid' => $folderId,
                    'updated_at' => now(),
                ]);
            }

            $persisted = $connection
                ->table(self::PLACEMENTS)
                ->useWritePdo()
                ->where('document_key', $documentKey)
                ->where('collection_uuid', $collectionUuid)
                ->first();

            if (
                ($folderId === null && $persisted !== null)
                || (
                    $folderId !== null
                    && (
                        $persisted === null
                        || $persisted->folder_uuid !== $folderId
                    )
                )
            ) {
                throw new LogicException(
                    'Documentation placement was not persisted.'
                );
            }

            return [
                'document_key' => $documentKey,
                'folder_id' => $folderId,
            ];
        });
    }

    private function adapter(
        Connection $connection,
        Closure $authorization
    ): DatabaseFolderAdapter {
        return new DatabaseFolderAdapter(
            $connection,
            $this->collectionUuid($connection),
            $authorization,
            static function (
                Connection $db,
                string $collectionUuid,
                array $folder
            ): bool {
                return $db
                    ->table(self::PLACEMENTS)
                    ->useWritePdo()
                    ->where(
                        'collection_uuid',
                        $collectionUuid
                    )
                    ->where(
                        'folder_uuid',
                        $folder['id']
                    )
                    ->exists();
            }
        );
    }

    private function collectionUuid(
        Connection $connection
    ): string {
        $moduleKey = config("sarionos.module_key");

        if (! is_string($moduleKey)
            || preg_match("/^[a-z0-9]+(?:-[a-z0-9]+)*$/", $moduleKey) !== 1
        ) {
            throw new LogicException("Invalid module identity.");
        }

        $collectionKey = $moduleKey . ":documentation";

        $collection = $connection
            ->table(FolderSchema::COLLECTIONS)
            ->useWritePdo()
            ->where(
                'collection_key',
                $collectionKey
            )
            ->first([
                'uuid',
                'collection_key',
            ]);

        if (
            $collection === null
            || $collection->collection_key !==
                $collectionKey
            || !is_string($collection->uuid)
        ) {
            throw new LogicException(
                'Documentation folder collection is unavailable.'
            );
        }

        return $collection->uuid;
    }
}
