@php
    $moduleName = config('sarionos.module_name', 'Module');

    $scopeTypeLabel = match ((string) session('sarionos_module_scope', '')) {
        'workspace' => 'Workspace',
        'personal' => 'Personal',
        'system' => 'System',
        default => 'Unknown',
    };

    $scopeLabel = $scopeTypeLabel === 'Workspace'
        ? (session('sarionos_active_workspace_name') ?: $scopeTypeLabel)
        : $scopeTypeLabel;
@endphp

<x-app-layout title="Technical Documentation">
    <x-so::documentation.page
        :module-name="$moduleName"
        :dashboard-url="route('dashboard')"
        :scope-label="$scopeLabel"
        :scope-type-label="$scopeTypeLabel"
        :overview-title="$moduleName . ' Overview'"
        :page-description="'Official SarionOS ' . $moduleName . ' architecture, integration contracts and technical references.'"
    >
    @php
        $permissions = session(
            'sarionos_allowed_access_keys',
            []
        );

        $canManageFolders = is_array($permissions)
            && in_array(
                \App\Http\Controllers\DocumentationFolderController::readPermission(),
                $permissions,
                true
            )
            && in_array(
                \App\Http\Controllers\DocumentationFolderController::managePermission(),
                $permissions,
                true
            );

        $contextParameters = [
            'contextKey' => request()->route('contextKey'),
        ];

        $folderManagement = [
            'enabled' => $canManageFolders,
            'folders' => [],
            'endpoints' => [],
        ];

        if ($canManageFolders) {
            $folderManagement['endpoints']['create'] = route(
                'module.documentation.folders.store',
                $contextParameters
            );

            foreach ($categories as $folderId => $category) {
                $parameters = array_merge(
                    $contextParameters,
                    ['folder' => $folderId]
                );

                $folderManagement['folders'][] = [
                    'id' => $folderId,
                    'name' => $category['label'],
                    'parent_id' => $category['parent_id'],
                    'endpoints' => [
                        'rename' => route(
                            'module.documentation.folders.rename',
                            $parameters
                        ),
                        'move' => route(
                            'module.documentation.folders.move',
                            $parameters
                        ),
                        'delete' => route(
                            'module.documentation.folders.destroy',
                            $parameters
                        ),
                    ],
                ];
            }
        }

        $libraryDocuments = array_map(
            static function (array $document) use (
                $contextParameters,
                $canManageFolders
            ): array {
                $parameters = array_merge(
                    $contextParameters,
                    ['document' => $document['key']]
                );

                $document = array_merge($document, [
                    'readUrl' => route(
                        'module.documentation.show',
                        $parameters
                    ),
                    'downloadUrl' => route(
                        'module.documentation.download',
                        $parameters
                    ),
                ]);

                if ($canManageFolders) {
                    $document['placementUrl'] = route(
                        'module.documentation.placements.update',
                        $parameters
                    );
                }

                return $document;
            },
            $documents
        );
    @endphp

    <x-so::documentation.library
        :categories="$categories"
        :documents="$libraryDocuments"
        :tree="$tree"
        :folder-management="$folderManagement"
    />
    </x-so::documentation.page>
</x-app-layout>
