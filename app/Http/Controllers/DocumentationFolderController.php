<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Documentation\DocumentationFolderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Sarionos\ModuleSupport\Folders\FolderEngine;

final class DocumentationFolderController extends Controller
{
    public static function readPermission(): string
    {
        return self::moduleKey() . ".documentation.access";
    }

    public static function managePermission(): string
    {
        return self::moduleKey() . ".documentation-management.access";
    }

    private static function moduleKey(): string
    {
        $key = config("sarionos.module_key");

        abort_unless(
            is_string($key)
            && preg_match("/^[a-z0-9]+(?:-[a-z0-9]+)*$/", $key) === 1,
            403,
            "Invalid module identity."
        );

        return $key;
    }

    public function store(
        Request $request,
        DocumentationFolderService $folders
    ): JsonResponse {
        $engine = $this->authorizedEngine(
            $request,
            $folders
        );

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'parent_id' => ['present', 'nullable', 'uuid'],
        ]);

        $folder = $engine->create(
            $data['name'],
            $data['parent_id']
        );

        return $this->result(
            'create',
            $folder['id'],
            $folder,
            201
        );
    }

    public function rename(
        Request $request,
        DocumentationFolderService $folders
    ): JsonResponse {
        $engine = $this->authorizedEngine(
            $request,
            $folders
        );

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $folder = $engine->rename(
            (string) $request->route('folder', ''),
            $data['name']
        );

        return $this->result(
            'rename',
            $folder['id'],
            $folder
        );
    }

    public function move(
        Request $request,
        DocumentationFolderService $folders
    ): JsonResponse {
        $engine = $this->authorizedEngine(
            $request,
            $folders
        );

        $data = $request->validate([
            'parent_id' => ['present', 'nullable', 'uuid'],
        ]);

        $folder = $engine->move(
            (string) $request->route('folder', ''),
            $data['parent_id']
        );

        return $this->result(
            'move',
            $folder['id'],
            $folder
        );
    }

    public function destroy(
        Request $request,
        DocumentationFolderService $folders
    ): JsonResponse {
        $engine = $this->authorizedEngine(
            $request,
            $folders
        );

        $folderId = (string) $request->route(
            'folder',
            ''
        );

        $engine->deleteEmpty($folderId);

        return $this->result(
            'delete',
            $folderId
        );
    }

    private function authorizedEngine(
        Request $request,
        DocumentationFolderService $folders
    ): FolderEngine {
        $permissions = $request->session()->get(
            'sarionos_allowed_access_keys',
            []
        );

        $allowed = is_array($permissions)
            && in_array(
                self::readPermission(),
                $permissions,
                true
            )
            && in_array(
                self::managePermission(),
                $permissions,
                true
            );

        abort_unless(
            $allowed,
            403,
            'Access denied.'
        );

        return $folders->engine(
            static fn (string $operation): bool =>
                $allowed && in_array(
                    $operation,
                    [
                        'list',
                        'create',
                        'rename',
                        'move',
                        'delete',
                    ],
                    true
                )
        );
    }

    private function result(
        string $operation,
        string $folderId,
        ?array $folder = null,
        int $status = 200
    ): JsonResponse {
        return response()->json([
            'ok' => true,
            'operation' => $operation,
            'folder_id' => $folderId,
            'folder' => $folder,
        ], $status)->header(
            'Cache-Control',
            'private, no-store'
        );
    }
}
