<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

class ResolveVisibleContextFromCore
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        $contextKey =
            strtolower(
                trim(
                    (string) $request->route(
                        'contextKey',
                        ''
                    )
                )
            );

        abort_unless(
            $contextKey !== ''
            && preg_match(
                '/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                $contextKey
            ) === 1,
            404,
            'Invalid application context.'
        );

        /*
         * The URL context is syntactically valid at this point.
         *
         * Install it before Core authorization so any 401/403/503
         * response rendered during context validation can still
         * generate context-scoped routes safely.
         *
         * This is routing state only. It does not establish scope,
         * entitlement, workspace access, or authorization.
         */
        URL::defaults([
            'contextKey' =>
                $contextKey,
        ]);

        $token =
            trim(
                (string) session(
                    'sarionos_token',
                    ''
                )
            );

        if ($token === '') {
            return redirect(
                '/logout'
            );
        }

        $coreUrl =
            rtrim(
                (string) config(
                    'sarionos.core_url'
                ),
                '/'
            );

        try {
            $response =
                Http::withToken(
                    $token
                )
                    ->acceptJson()
                    ->timeout(5)
                    ->connectTimeout(3)
                    ->get(
                        $coreUrl
                        . '/api/context/version',
                        [
                            'app_key' =>
                                config(
                                    'sarionos.module_key'
                                ),

                            'context_key' =>
                                $contextKey,
                        ]
                    );
        } catch (\Throwable) {
            abort(
                503,
                'Unable to validate application context with Core.'
            );
        }

        if (
            $response->status()
            === 401
        ) {
            return redirect(
                '/logout'
            );
        }

        abort_unless(
            $response->ok(),
            403,
            'Application context was rejected by Core.'
        );

        $runtimeScope =
            strtolower(
                trim(
                    (string) $response->json(
                        'runtime_scope',
                        ''
                    )
                )
            );

        $workspaceUuid =
            strtolower(
                trim(
                    (string) $response->json(
                        'workspace_uuid',
                        ''
                    )
                )
            );

        $entitled =
            $response->json(
                'entitled'
            ) === true;

        abort_unless(
            $entitled
            && in_array(
                $runtimeScope,
                [
                    'personal',
                    'workspace',
                ],
                true
            ),
            403,
            'Application context is not entitled.'
        );

        if (
            $runtimeScope
            === 'personal'
        ) {
            abort_unless(
                $workspaceUuid === '',
                403,
                'Personal context must not carry a Workspace.'
            );
        }

        if (
            $runtimeScope
            === 'workspace'
        ) {
            abort_unless(
                $workspaceUuid !== '',
                403,
                'Workspace context is missing.'
            );
        }

        $previousContextKey =
            strtolower(
                trim(
                    (string) session(
                        'sarionos_runtime_context_key',
                        ''
                    )
                )
            );

        $previousWorkspaceUuid =
            strtolower(
                trim(
                    (string) session(
                        'sarionos_active_workspace_uuid',
                        ''
                    )
                )
            );

        $contextChanged =
            $previousContextKey
                !== $contextKey
            || $previousWorkspaceUuid
                !== $workspaceUuid;

        if ($contextChanged) {
            session()->forget([
                'sarionos_workspace_users',
                'sarionos_workspace_modules',
                'sarionos_user_workspaces',
                'sarionos_navigation_items',
                'sarionos_navigation_authoritative',
                'sarionos_allowed_access_keys',
                'sarionos_access_route_rules',
                'sarionos_context_version',
                'sarionos_context_version_checked_at',
            ]);

            session([
                'force_refresh_users' =>
                    true,

                'force_refresh_modules' =>
                    true,

                'force_refresh_context' =>
                    true,
            ]);
        }

        /*
         * These values describe the current request's
         * visible URL context.
         *
         * sarionos_active_workspace_uuid is retained for
         * compatibility with existing module ACL/services,
         * but from this middleware onward it means the
         * URL-selected runtime Workspace, not the account's
         * remembered Workspace.
         */
        session([
            'sarionos_runtime_scope' =>
                $runtimeScope,

            'sarionos_runtime_context_key' =>
                $contextKey,

            'sarionos_runtime_workspace_uuid' =>
                $workspaceUuid,

            'sarionos_context_runtime_scope' =>
                $runtimeScope,

            'sarionos_context_workspace_uuid' =>
                $workspaceUuid,

            'sarionos_context_entitled' =>
                true,
        ]);

        if (
            $runtimeScope
            === 'workspace'
        ) {
            session([
                'sarionos_active_workspace_uuid' =>
                    $workspaceUuid,
            ]);
        } else {
            session()->forget([
                'sarionos_active_workspace_uuid',
                'sarionos_active_workspace_name',
                'sarionos_runtime_workspace_name',
            ]);
        }

        $request->attributes->set(
            'sarionos_context_key',
            $contextKey
        );

        $request->attributes->set(
            'sarionos_runtime_scope',
            $runtimeScope
        );

        $request->attributes->set(
            'sarionos_runtime_workspace_uuid',
            $workspaceUuid !== ''
                ? $workspaceUuid
                : null
        );

        /*
         * contextKey is transport metadata for the visible application
         * context. It has already been validated and copied into request
         * attributes/session state, so it must not leak into controller
         * action arguments.
         */
        $route =
            $request->route();

        if (
            $route
            instanceof \Illuminate\Routing\Route
        ) {
            $route->forgetParameter(
                'contextKey'
            );
        }

        return $next(
            $request
        );
    }
}
