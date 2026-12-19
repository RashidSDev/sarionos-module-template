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

<x-app-layout :title="$title">
    <x-so::documentation.page
        :module-name="$moduleName"
        :dashboard-url="route('dashboard')"
        :scope-label="$scopeLabel"
        :scope-type-label="$scopeTypeLabel"
        :overview-title="$moduleName . ' Overview'"
        :page-title="$title"
        :page-description="'Official SarionOS ' . $moduleName . ' technical reference.'"
    >
    <x-so::documentation.reader
        :html="$html"
        :back-url="route('module.documentation.index', [
            'contextKey' => request()->route('contextKey'),
        ])"
        :download-url="route('module.documentation.download', [
            'contextKey' => request()->route('contextKey'),
            'document' => $documentKey,
        ])"
    />
    </x-so::documentation.page>
</x-app-layout>
