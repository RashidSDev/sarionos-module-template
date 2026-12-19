<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\CallbackController;
use App\Http\Controllers\Admin\AccessRouteRegistryController;
use App\Http\Controllers\ModuleSystemCheckController;

Route::get('/whoami', function () {
    return strtoupper((string) config('sarionos.module_name', 'SarionOS Module'));
});

/*
|--------------------------------------------------------------------------
| Registered application entry
|--------------------------------------------------------------------------
|
| Core owns selection of Personal vs Workspace scope.
| A trusted scoped launch is carried through the short-lived
| SarionOS launch-context cookie and revalidated by the callback.
|
*/
Route::get(
    '/',
    [
        CallbackController::class,
        'registeredEntry',
    ]
);

Route::get('/auth/callback', [CallbackController::class, 'handle'])
    ->name('auth.callback')
    ->middleware('verify.token')
    ->middleware(\Sarionos\Ui\Http\Middleware\RestorePreviousPage::class);

Route::get('/logout', function (Request $request) {
    // SARIONOS_SHARED_LOGOUT_DELEGATE_V1
    return \Sarionos\Ui\Support\ScopedLogout::forModule(
        $request,
        'template'
    );
})->name('logout');

Route::post('/{contextKey}/workspace/switch', function (Request $request) {
    $request->validate([
        'workspace_uuid' => [
            'required',
            'uuid',
        ],
        'return_to' => [
            'nullable',
            'string',
            'max:4096',
        ],
    ]);

    $token =
        trim(
            (string) session(
                'sarionos_token',
                ''
            )
        );

    if ($token === '') {
        return redirect()->route(
            'logout'
        );
    }

    $currentContextKey =
        strtolower(
            trim(
                (string) $request->attributes->get(
                    'sarionos_context_key',
                    ''
                )
            )
        );

    $runtimeScope =
        strtolower(
            trim(
                (string) $request->attributes->get(
                    'sarionos_runtime_scope',
                    ''
                )
            )
        );

    abort_unless(
        in_array(
            $runtimeScope,
            [
                'personal',
                'workspace',
            ],
            true
        ),
        403,
        'Workspace selection is unavailable in this context.'
    );

    /*
     * return_to is presentation state only.
     *
     * It cannot select runtime scope and must remain inside the currently
     * validated visible context.
     */
    $returnTo =
        trim(
            (string) $request->input(
                'return_to',
                ''
            )
        );

    $safeReturnTo =
        null;

    if (
        $returnTo !== ''
        && str_starts_with(
            $returnTo,
            '/'
        )
        && ! str_starts_with(
            $returnTo,
            '//'
        )
    ) {
        $parts =
            parse_url(
                $returnTo
            );

        if (
            is_array(
                $parts
            )
            && ! isset(
                $parts['scheme']
            )
            && ! isset(
                $parts['host']
            )
        ) {
            $returnPath =
                (string) (
                    $parts['path']
                    ?? ''
                );

            $currentPrefix =
                '/'
                . $currentContextKey;

            if (
                $returnPath === $currentPrefix
                || str_starts_with(
                    $returnPath,
                    $currentPrefix . '/'
                )
            ) {
                $safeReturnTo =
                    $returnPath;

                if (
                    isset(
                        $parts['query']
                    )
                    && $parts['query'] !== ''
                ) {
                    $safeReturnTo .=
                        '?'
                        . $parts['query'];
                }
            }
        }
    }

    if ($safeReturnTo === null) {
        $safeReturnTo =
            '/'
            . $currentContextKey
            . '/dashboard';
    }

    $core =
        rtrim(
            (string) config(
                'sarionos.core_url'
            ),
            '/'
        );

    $targetWorkspaceUuid =
        strtolower(
            trim(
                (string) $request->workspace_uuid
            )
        );

    /*
     * The Workspace catalogue was loaded from Core.
     * The POST below still revalidates membership server-side.
     */
    $targetWorkspace =
        collect(
            session(
                'sarionos_user_workspaces',
                []
            )
        )->first(
            fn ($workspace): bool =>
                is_array(
                    $workspace
                )
                && strtolower(
                    trim(
                        (string) (
                            $workspace['uuid']
                            ?? ''
                        )
                    )
                ) === $targetWorkspaceUuid
        );

    if (! is_array($targetWorkspace)) {
        return redirect(
            $safeReturnTo
        )->withErrors([
            'workspace_uuid' =>
                'Selected workspace is no longer available.',
        ]);
    }

    $targetWorkspaceSlug =
        strtolower(
            trim(
                (string) (
                    $targetWorkspace['slug']
                    ?? ''
                )
            )
        );

    if (
        $targetWorkspaceSlug === ''
        || preg_match(
            '/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
            $targetWorkspaceSlug
        ) !== 1
    ) {
        return redirect(
            $safeReturnTo
        )->withErrors([
            'workspace_uuid' =>
                'Selected workspace has no valid URL identifier.',
        ]);
    }

    /*
     * A Workspace runtime may move only to another Workspace where this module
     * is actually entitled. Personal runtime does not acquire Workspace
     * authority merely because the user's remembered Workspace changes.
     */
    if ($runtimeScope === 'workspace') {
        try {
            $targetContext =
                Http::withToken(
                    $token
                )
                    ->acceptJson()
                    ->timeout(5)
                    ->connectTimeout(3)
                    ->get(
                        $core
                        . '/api/context/version',
                        [
                            'app_key' =>
                                config(
                                    'sarionos.module_key'
                                ),
                            'context_key' =>
                                $targetWorkspaceSlug,
                        ]
                    );
        } catch (\Throwable) {
            return redirect(
                $safeReturnTo
            )->withErrors([
                'workspace_uuid' =>
                    'Unable to validate the selected workspace.',
            ]);
        }

        if (
            ! $targetContext->ok()
            || $targetContext->json(
                'entitled'
            ) !== true
            || strtolower(
                trim(
                    (string) $targetContext->json(
                        'runtime_scope',
                        ''
                    )
                )
            ) !== 'workspace'
            || strtolower(
                trim(
                    (string) $targetContext->json(
                        'workspace_uuid',
                        ''
                    )
                )
            ) !== $targetWorkspaceUuid
        ) {
            return redirect(
                $safeReturnTo
            )->withErrors([
                'workspace_uuid' =>
                    'Application is not available in the selected workspace.',
            ]);
        }
    }

    try {
        $res =
            Http::withToken(
                $token
            )
                ->acceptJson()
                ->timeout(10)
                ->connectTimeout(3)
                ->post(
                    $core
                    . '/api/me/workspace',
                    [
                        'workspace_uuid' =>
                            $targetWorkspaceUuid,
                    ]
                );
    } catch (\Throwable) {
        return redirect(
            $safeReturnTo
        )->withErrors([
            'workspace_uuid' =>
                'Unable to switch workspace.',
        ]);
    }

    if (! $res->ok()) {
        if (
            in_array(
                $res->status(),
                [
                    401,
                    403,
                ],
                true
            )
        ) {
            return redirect()->route(
                'logout'
            );
        }

        return redirect(
            $safeReturnTo
        )->withErrors([
            'workspace_uuid' =>
                'Unable to switch workspace.',
        ]);
    }

    $rememberedWorkspaceUuid =
        strtolower(
            trim(
                (string) $res->json(
                    'workspace_uuid',
                    ''
                )
            )
        );

    $rememberedWorkspaceName =
        trim(
            (string) $res->json(
                'workspace_name',
                ''
            )
        );

    $rememberedWorkspaceSlug =
        strtolower(
            trim(
                (string) $res->json(
                    'workspace_slug',
                    ''
                )
            )
        );

    abort_unless(
        $rememberedWorkspaceUuid
            === $targetWorkspaceUuid
        && $rememberedWorkspaceSlug
            === $targetWorkspaceSlug,
        409,
        'Core returned a different Workspace context.'
    );

    /*
     * Remembered account selection and visible runtime are distinct.
     * ResolveVisibleContextFromCore owns the runtime Workspace alias.
     */
    session([
        'sarionos_remembered_workspace_uuid' =>
            $rememberedWorkspaceUuid,
        'sarionos_remembered_workspace_name' =>
            $rememberedWorkspaceName,
        'sarionos_remembered_workspace_slug' =>
            $rememberedWorkspaceSlug,
    ]);

    if ($runtimeScope === 'personal') {
        return redirect(
            $safeReturnTo
        );
    }

    /*
     * Preserve context-neutral pages when switching Workspaces.
     * Preserve those pages when moving between Workspaces.
     */
    $parts =
        parse_url(
            $safeReturnTo
        );

    $currentPath =
        (string) (
            $parts['path']
            ?? ''
        );

    $currentPrefix =
        '/'
        . $currentContextKey;

    $remainder =
        str_starts_with(
            $currentPath,
            $currentPrefix
        )
            ? substr(
                $currentPath,
                strlen(
                    $currentPrefix
                )
            )
            : '/dashboard';

    if ($remainder === '') {
        $remainder =
            '/dashboard';
    }

    $preservable =
        preg_match(
            '#^/(?:'
            . 'dashboard'
            . '|admin/(?:system-check|access-routes)'
            . ')/?$#',
            $remainder
        ) === 1;

    if (! $preservable) {
        $remainder =
            '/dashboard';
    }

    $destination =
        '/'
        . $rememberedWorkspaceSlug
        . $remainder;

    if (
        $preservable
        && isset(
            $parts['query']
        )
        && $parts['query'] !== ''
    ) {
        $destination .=
            '?'
            . $parts['query'];
    }

    return redirect(
        $destination
    );
})
    ->where([
        'contextKey' =>
            '[a-z0-9]+(?:-[a-z0-9]+)*',
    ])
    ->middleware([
        'verify.token',
        'resolve.visible.context',
    ])
    ->name('workspace.switch');


/*
|--------------------------------------------------------------------------
| Transitional dashboard canonicalizer
|--------------------------------------------------------------------------
|
| Legacy /dashboard does not choose runtime context.
| It can only reuse an already Core-authorized visible context.
|
*/
Route::get('/dashboard', function () {
    $contextKey =
        strtolower(
            trim(
                (string) session(
                    'sarionos_runtime_context_key',
                    ''
                )
            )
        );

    if (
        $contextKey !== ''
        && preg_match(
            '/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
            $contextKey
        ) === 1
    ) {
        return redirect(
            '/' . $contextKey . '/dashboard'
        );
    }

    return redirect('/');
})
    ->middleware('verify.token');


Route::prefix('{contextKey}')
    ->where([
        'contextKey' =>
            '[a-z0-9]+(?:-[a-z0-9]+)*',
    ])
    ->middleware([
        'verify.token',
        'resolve.visible.context',
        'sync.workspace.from.core',
        'load.workspace.context',
        'ensure.module.enabled',
        'access',
    ])
    ->group(function () {
    Route::get('/dashboard', function () {
        return view('dashboard');
    })->name('dashboard');

    Route::get('/admin/system-check', [ModuleSystemCheckController::class, 'index'])
        ->name('module.admin.system-check');

    Route::post('/admin/system-check/queue-heartbeat', [ModuleSystemCheckController::class, 'heartbeat'])
        ->name('module.admin.system-check.heartbeat');

    Route::get('/admin/access-routes', [AccessRouteRegistryController::class, 'index'])
        ->name('module.admin.access-routes.index');

    Route::post('/admin/access-routes/register', [AccessRouteRegistryController::class, 'register'])
        ->name('module.admin.access-routes.register');

    Route::prefix('documentation')
        ->name('module.documentation.')
        ->group(function () {
            Route::get('/', [
                \App\Http\Controllers\TechnicalDocumentationController::class,
                'index',
            ])->name('index');

            Route::post('/folders', [
                \App\Http\Controllers\DocumentationFolderController::class,
                'store',
            ])->name('folders.store');

            Route::patch('/folders/{folder}/rename', [
                \App\Http\Controllers\DocumentationFolderController::class,
                'rename',
            ])->whereUuid('folder')->name('folders.rename');

            Route::patch('/folders/{folder}/move', [
                \App\Http\Controllers\DocumentationFolderController::class,
                'move',
            ])->whereUuid('folder')->name('folders.move');

            Route::delete('/folders/{folder}', [
                \App\Http\Controllers\DocumentationFolderController::class,
                'destroy',
            ])->whereUuid('folder')->name('folders.destroy');

            Route::patch('/placements/{document}', [
                \App\Http\Controllers\TechnicalDocumentationController::class,
                'placeDocument',
            ])->where('document', '[a-z0-9]+(?:-[a-z0-9]+)*')
                ->name('placements.update');

            Route::get('/{document}/download', [
                \App\Http\Controllers\TechnicalDocumentationController::class,
                'download',
            ])->where('document', '[a-z0-9]+(?:-[a-z0-9]+)*')
                ->name('download');

            Route::get('/{document}', [
                \App\Http\Controllers\TechnicalDocumentationController::class,
                'show',
            ])->where('document', '[a-z0-9]+(?:-[a-z0-9]+)*')
                ->name('show');
        });
});
