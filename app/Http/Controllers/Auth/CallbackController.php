<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CallbackController extends Controller
{
    private const LAUNCH_SCHEMA =
        'sarionos_application_launch_v1';

    private const LAUNCH_COOKIE =
        'sarionos_launch_context';

    public function handle(Request $request)
    {
        $payload =
            $this->encryptedCookiePayload(
                $request,
                'sarionos_sso'
            );

        if (! is_array($payload)) {
            Log::warning(
                'MODULE CALLBACK → invalid or missing sarionos_sso cookie'
            );

            return $request->hasCookie('sarionos_sso')
                ? $this->redirectToCoreLogout()
                : $this->redirectToCoreLogin();
        }

        $token =
            $payload[
                'token'
            ]
            ?? null;

        $userUuid =
            $payload[
                'user_uuid'
            ]
            ?? null;

        $roleId =
            $payload[
                'role_id'
            ]
            ?? null;

        $userName =
            $payload[
                'user_name'
            ]
            ?? (
                $payload[
                    'name'
                ]
                ?? null
            );

        if (
            ! $token
            || ! $userUuid
            || ! $roleId
            || ! $userName
        ) {
            Log::warning(
                'MODULE CALLBACK → missing required SSO payload fields'
            );

            return $this->redirectToCoreLogout();
        }

        $userUuid =
            strtolower(
                trim(
                    (string)
                    $userUuid
                )
            );

        $runtimeScope =
            null;

        $contextKey =
            null;

        $authorizedWorkspaceUuid =
            null;

        $scopedLaunch =
            $request->attributes->get(
                'sarionos_internal_scoped_launch'
            ) === true
            || (
                $request->query(
                    'reason'
                )
                === 'core_scoped_launch'
            );

        if ($scopedLaunch) {
            $launch =
                $this->encryptedCookiePayload(
                    $request,
                    self::LAUNCH_COOKIE
                );

            $resolved =
                is_array($launch)
                    ? $this->resolveScopedLaunch(
                        launch:
                            $launch,

                        token:
                            (string)
                            $token,

                        ssoUserUuid:
                            $userUuid
                    )
                    : null;

            if (! is_array($resolved)) {
                Log::warning(
                    'MODULE CALLBACK → trusted scoped launch rejected'
                );

                return $this->redirectToCoreLogout();
            }

            $runtimeScope =
                $resolved[
                    'runtime_scope'
                ];

            $contextKey =
                $resolved[
                    'context_key'
                ];

            $authorizedWorkspaceUuid =
                $resolved[
                    'workspace_uuid'
                ];
        }

        $this->clearRuntimeContextCache();

        $sessionState = [
            'sarionos_logged_in' =>
                true,

            'sarionos_token' =>
                $token,

            'sarionos_user_name' =>
                $userName,

            'sarionos_user_uuid' =>
                $userUuid,

            'sarionos_role_id' =>
                $roleId,

            'sarionos_is_workspace_owner' =>
                false,
        ];

        if (
            is_string(
                $runtimeScope
            )
            && $runtimeScope !== ''
        ) {
            $sessionState[
                'sarionos_runtime_scope'
            ] =
                $runtimeScope;
        } else {
            session()->forget(
                'sarionos_runtime_scope'
            );
        }

        if (
            is_string(
                $contextKey
            )
            && $contextKey !== ''
        ) {
            $sessionState[
                'sarionos_runtime_context_key'
            ] =
                $contextKey;
        }

        session(
            $sessionState
        );

        if (
            $runtimeScope
            === 'workspace'
        ) {
            session([
                'sarionos_active_workspace_uuid' =>
                    $authorizedWorkspaceUuid,

                'sarionos_active_workspace_name' =>
                    $this->workspaceNameFor(
                        $payload,
                        $authorizedWorkspaceUuid
                    ),

                'sarionos_is_workspace_owner' =>
                    $this->workspaceOwnerFor(
                        $payload,
                        $authorizedWorkspaceUuid
                    ),
            ]);
        } else {
            session()->forget([
                'sarionos_active_workspace_uuid',
                'sarionos_active_workspace_name',
                'sarionos_context_workspace_uuid',
            ]);
        }

        session()->put(
            'force_refresh_users',
            true
        );

        session()->put(
            'force_refresh_modules',
            true
        );

        session()->put(
            'force_refresh_context',
            true
        );

        $destinationContextKey =
            strtolower(
                trim(
                    (string) (
                        $contextKey
                        ?? session(
                            'sarionos_runtime_context_key',
                            ''
                        )
                    )
                )
            );

        $destination =
            $destinationContextKey !== ''
            && preg_match(
                '/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                $destinationContextKey
            ) === 1
                ? '/'
                    . $destinationContextKey
                    . '/dashboard'
                : '/dashboard';

        return redirect(
            $destination
        )->withCookie(
            cookie()->forget(
                self::LAUNCH_COOKIE,
                '/',
                config(
                    'sarionos.cookie_domain'
                )
            )
        );
    }

    public function registeredEntry(
        Request $request
    ) {
        $launch =
            $this->encryptedCookiePayload(
                $request,
                self::LAUNCH_COOKIE
            );

        if (! is_array($launch)) {
            return redirect(
                '/dashboard'
            );
        }

        $request->attributes->set(
            'sarionos_internal_scoped_launch',
            true
        );

        return $this->handle(
            $request
        );
    }

    private function resolveScopedLaunch(
        array $launch,
        string $token,
        string $ssoUserUuid
    ): ?array {
        if (
            (
                $launch[
                    'schema_version'
                ]
                ?? null
            )
            !== self::LAUNCH_SCHEMA
        ) {
            return null;
        }

        if (
            strtolower(
                trim(
                    (string) (
                        $launch[
                            'app_key'
                        ]
                        ?? ''
                    )
                )
            )
            !== strtolower(
                trim(
                    (string)
                    config(
                        'sarionos.module_key'
                    )
                )
            )
        ) {
            return null;
        }

        $moduleUuid =
            trim(
                (string) (
                    $launch[
                        'module_uuid'
                    ]
                    ?? ''
                )
            );

        if (
            ! Str::isUuid(
                $moduleUuid
            )
        ) {
            return null;
        }

        $launchUserUuid =
            strtolower(
                trim(
                    (string) (
                        $launch[
                            'user_uuid'
                        ]
                        ?? ''
                    )
                )
            );

        if (
            $launchUserUuid === ''
            || $launchUserUuid
                !== strtolower(
                    $ssoUserUuid
                )
        ) {
            return null;
        }

        $runtimeScope =
            strtolower(
                trim(
                    (string) (
                        $launch[
                            'runtime_scope'
                        ]
                        ?? ''
                    )
                )
            );

        if (
            ! in_array(
                $runtimeScope,
                [
                    'workspace',
                    'personal',
                ],
                true
            )
        ) {
            return null;
        }

        $contextKey =
            strtolower(
                trim(
                    (string) (
                        $launch[
                            'context_key'
                        ]
                        ?? ''
                    )
                )
            );

        if (
            $contextKey === ''
            || preg_match(
                '/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                $contextKey
            ) !== 1
        ) {
            return null;
        }

        $issuedAt =
            (int) (
                $launch[
                    'issued_at'
                ]
                ?? 0
            );

        $expiresAt =
            (int) (
                $launch[
                    'expires_at'
                ]
                ?? 0
            );

        $now =
            time();

        if (
            $issuedAt <= 0
            || $expiresAt <= $now
            || $issuedAt > ($now + 30)
            || $expiresAt <= $issuedAt
            || (
                $expiresAt
                - $issuedAt
            ) > 180
        ) {
            return null;
        }

        $workspaceUuid =
            $this->normalizedUuid(
                $launch[
                    'workspace_uuid'
                ]
                ?? null
            );

        if (
            $runtimeScope
            === 'workspace'
            && $workspaceUuid === null
        ) {
            return null;
        }

        if (
            $runtimeScope
            === 'personal'
            && (
                $launch[
                    'workspace_uuid'
                ]
                ?? null
            ) !== null
        ) {
            return null;
        }

        $core =
            rtrim(
                (string)
                config(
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
                    ->timeout(
                        5
                    )
                    ->get(
                        $core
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
        } catch (\Throwable $e) {
            Log::warning(
                'MODULE CALLBACK → Core scoped-runtime revalidation failed',
                [
                    'error' =>
                        $e->getMessage(),
                ]
            );

            return null;
        }

        if (! $response->ok()) {
            return null;
        }

        if (
            $response->json(
                'entitled'
            )
            !== true
            || strtolower(
                trim(
                    (string)
                    $response->json(
                        'runtime_scope',
                        ''
                    )
                )
            )
            !== $runtimeScope
            || strtolower(
                trim(
                    (string)
                    $response->json(
                        'app_key',
                        ''
                    )
                )
            )
            !== strtolower(
                trim(
                    (string)
                    config(
                        'sarionos.module_key'
                    )
                )
            )
        ) {
            return null;
        }

        $coreWorkspaceUuid =
            $this->normalizedUuid(
                $response->json(
                    'workspace_uuid'
                )
            );

        if (
            $runtimeScope
            === 'personal'
        ) {
            if (
                $coreWorkspaceUuid
                !== null
            ) {
                return null;
            }

            return [
                'runtime_scope' =>
                    'personal',

                'context_key' =>
                    $contextKey,

                'workspace_uuid' =>
                    null,
            ];
        }

        if (
            $coreWorkspaceUuid
            === null
            || $workspaceUuid
                !== $coreWorkspaceUuid
        ) {
            return null;
        }

        return [
            'runtime_scope' =>
                'workspace',

            'context_key' =>
                $contextKey,

            'workspace_uuid' =>
                $coreWorkspaceUuid,
        ];
    }

    private function encryptedCookiePayload(
        Request $request,
        string $name
    ): ?array {
        if (
            ! $request->hasCookie(
                $name
            )
        ) {
            return null;
        }

        try {
            $decoded =
                json_decode(
                    Crypt::decrypt(
                        $request->cookie(
                            $name
                        )
                    ),
                    true
                );
        } catch (\Throwable) {
            return null;
        }

        return is_array(
            $decoded
        )
            ? $decoded
            : null;
    }

    private function normalizedUuid(
        mixed $value
    ): ?string {
        $value =
            strtolower(
                trim(
                    (string) (
                        $value
                        ?? ''
                    )
                )
            );

        if ($value === '') {
            return null;
        }

        return Str::isUuid(
            $value
        )
            ? $value
            : null;
    }

    private function workspaceNameFor(
        array $payload,
        ?string $authorizedWorkspaceUuid
    ): ?string {
        if (
            $authorizedWorkspaceUuid
            === null
        ) {
            return null;
        }

        $payloadWorkspaceUuid =
            $this->normalizedUuid(
                $payload[
                    'active_workspace_uuid'
                ]
                ?? null
            );

        if (
            $payloadWorkspaceUuid
            !== $authorizedWorkspaceUuid
        ) {
            return null;
        }

        $name =
            trim(
                (string) (
                    $payload[
                        'active_workspace_name'
                    ]
                    ?? ''
                )
            );

        return $name === ''
            ? null
            : $name;
    }

    private function workspaceOwnerFor(
        array $payload,
        ?string $authorizedWorkspaceUuid
    ): bool {
        return
            $authorizedWorkspaceUuid !== null
            && $this->normalizedUuid(
                $payload[
                    'active_workspace_uuid'
                ]
                ?? null
            )
                === $authorizedWorkspaceUuid
            && (bool) (
                $payload[
                    'is_workspace_owner'
                ]
                ?? false
            );
    }

    private function clearRuntimeContextCache(): void
    {
        session()->forget([
            'sarionos_workspace_users',
            'sarionos_workspace_modules',
            'sarionos_user_workspaces',
            'sarionos_navigation_items',
            'sarionos_allowed_access_keys',
            'sarionos_access_route_rules',
            'sarionos_context_version',
            'sarionos_context_version_checked_at',
            'sarionos_context_runtime_scope',
            'sarionos_context_workspace_uuid',
            'sarionos_context_entitled',
            'sarionos_core_alive_checked_at',
            'sarionos_core_alive_last_ok',
            'sarionos_token_expires_at',
        ]);
    }

    private function redirectToCoreLogin()
    {
        $core =
            rtrim(
                (string)
                config(
                    'sarionos.core_url'
                ),
                '/'
            );

        $self =
            rtrim(
                (string)
                config(
                    'sarionos.self_url'
                ),
                '/'
            );

        return redirect()
            ->away(
                $core
                . '/login?redirect='
                . urlencode(
                    $self
                    . '/auth/callback'
                )
            );
    }

    private function redirectToCoreLogout()
    {
        session()->flush();

        $core =
            rtrim(
                (string)
                config(
                    'sarionos.core_url'
                ),
                '/'
            );

        $self =
            rtrim(
                (string)
                config(
                    'sarionos.self_url'
                ),
                '/'
            );

        return redirect()
            ->away(
                $core
                . '/logout?redirect='
                . urlencode(
                    $self
                    . '/auth/callback'
                )
            )
            ->withCookie(
                cookie()->forget(
                    'sarionos_sso',
                    '/',
                    config(
                        'sarionos.cookie_domain'
                    )
                )
            )
            ->withCookie(
                cookie()->forget(
                    self::LAUNCH_COOKIE,
                    '/',
                    config(
                        'sarionos.cookie_domain'
                    )
                )
            );
    }
}
