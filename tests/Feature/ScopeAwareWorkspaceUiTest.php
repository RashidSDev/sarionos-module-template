<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ScopeAwareWorkspaceUiTest extends TestCase
{
    private const USER_UUID =
        '11111111-1111-4111-8111-111111111111';

    private const WORKSPACE_A_UUID =
        '22222222-2222-4222-8222-222222222222';

    private const WORKSPACE_B_UUID =
        '33333333-3333-4333-8333-333333333333';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sarionos.core_url' =>
                'https://core.example.test',

            'sarionos.self_url' =>
                'https://template.example.test',

            'sarionos.web_url' =>
                'https://web.example.test',

            'sarionos.module_key' =>
                'template',

            'sarionos.module_name' =>
                'Template',
        ]);
    }

    public function test_personal_runtime_can_change_remembered_workspace_without_changing_visible_context(): void
    {
        $this->fakeCore(
            currentScope: 'personal',
            currentWorkspaceUuid: null,
            switchToWorkspaceUuid:
                self::WORKSPACE_B_UUID
        );

        $response =
            $this->authenticatedSession([
                'sarionos_runtime_scope' =>
                    'personal',

                'sarionos_runtime_context_key' =>
                    'myspace',

                'sarionos_runtime_workspace_uuid' =>
                    null,

                'sarionos_context_runtime_scope' =>
                    'personal',

                'sarionos_context_workspace_uuid' =>
                    null,

                'sarionos_user_workspaces' =>
                    $this->workspaceCatalogue(),
            ])->post(
                '/myspace/workspace/switch',
                [
                    'workspace_uuid' =>
                        self::WORKSPACE_B_UUID,
                ]
            );

        $response->assertRedirect(
            '/myspace/dashboard'
        );

        $response->assertSessionHas(
            'sarionos_runtime_scope',
            'personal'
        );

        $response->assertSessionHas(
            'sarionos_runtime_context_key',
            'myspace'
        );

        $response->assertSessionHas(
            'sarionos_remembered_workspace_uuid',
            self::WORKSPACE_B_UUID
        );

        $response->assertSessionHas(
            'sarionos_remembered_workspace_slug',
            'workspace-b'
        );

        $response->assertSessionMissing(
            'sarionos_active_workspace_uuid'
        );

        Http::assertSent(
            fn (HttpRequest $request): bool =>
                $request->method() === 'POST'
                && $request->url()
                    === 'https://core.example.test/api/me/workspace'
                && $request[
                    'workspace_uuid'
                ] === self::WORKSPACE_B_UUID
        );

        /*
         * Personal runtime changes only remembered account
         * selection. It must not ask Core to authorize the
         * selected Workspace as this module's visible runtime.
         */
        Http::assertNotSent(
            fn (HttpRequest $request): bool =>
                $request->method() === 'GET'
                && str_starts_with(
                    $request->url(),
                    'https://core.example.test/api/context/version'
                )
                && $request[
                    'context_key'
                ] === 'workspace-b'
        );
    }

    public function test_system_visible_runtime_cannot_switch_workspace(): void
    {
        $this->fakeCore(
            currentScope: 'system',
            currentWorkspaceUuid: null
        );

        $response =
            $this->authenticatedSession([
                'sarionos_user_workspaces' =>
                    $this->workspaceCatalogue(),
            ])->post(
                '/system/workspace/switch',
                [
                    'workspace_uuid' =>
                        self::WORKSPACE_B_UUID,
                ]
            );

        $response->assertForbidden();

        Http::assertNotSent(
            fn (HttpRequest $request): bool =>
                $request->method() === 'POST'
                && $request->url()
                    === 'https://core.example.test/api/me/workspace'
        );
    }

    public function test_workspace_runtime_switch_revalidates_destination_and_moves_to_same_module_page(): void
    {
        $this->fakeCore(
            currentScope: 'workspace',
            currentWorkspaceUuid:
                self::WORKSPACE_A_UUID,
            switchToWorkspaceUuid:
                self::WORKSPACE_B_UUID
        );

        $response =
            $this->authenticatedSession([
                'sarionos_runtime_scope' =>
                    'workspace',

                'sarionos_runtime_context_key' =>
                    'workspace-a',

                'sarionos_runtime_workspace_uuid' =>
                    self::WORKSPACE_A_UUID,

                'sarionos_context_runtime_scope' =>
                    'workspace',

                'sarionos_context_workspace_uuid' =>
                    self::WORKSPACE_A_UUID,

                'sarionos_active_workspace_uuid' =>
                    self::WORKSPACE_A_UUID,

                'sarionos_user_workspaces' =>
                    $this->workspaceCatalogue(),
            ])->post(
                '/workspace-a/workspace/switch',
                [
                    'workspace_uuid' =>
                        self::WORKSPACE_B_UUID,
                ]
            );

        $response->assertRedirect(
            '/workspace-b/dashboard'
        );

        /*
         * The current request is still workspace-a.
         * Only the remembered account selection changes here.
         * The redirect enters workspace-b and its resolver will
         * establish workspace-b as the next visible runtime.
         */
        $response->assertSessionHas(
            'sarionos_active_workspace_uuid',
            self::WORKSPACE_A_UUID
        );

        $response->assertSessionHas(
            'sarionos_runtime_context_key',
            'workspace-a'
        );

        $response->assertSessionHas(
            'sarionos_remembered_workspace_uuid',
            self::WORKSPACE_B_UUID
        );

        $response->assertSessionHas(
            'sarionos_remembered_workspace_name',
            'Workspace B'
        );

        $response->assertSessionHas(
            'sarionos_remembered_workspace_slug',
            'workspace-b'
        );

        Http::assertSent(
            fn (HttpRequest $request): bool =>
                $request->method() === 'GET'
                && str_starts_with(
                    $request->url(),
                    'https://core.example.test/api/context/version'
                )
                && $request[
                    'context_key'
                ] === 'workspace-b'
        );

        Http::assertSent(
            fn (HttpRequest $request): bool =>
                $request->method() === 'POST'
                && $request->url()
                    === 'https://core.example.test/api/me/workspace'
                && $request[
                    'workspace_uuid'
                ] === self::WORKSPACE_B_UUID
        );
    }

    public function test_workspace_runtime_rejects_destination_where_module_is_not_entitled(): void
    {
        $this->fakeCore(
            currentScope: 'workspace',
            currentWorkspaceUuid:
                self::WORKSPACE_A_UUID,
            switchToWorkspaceUuid:
                self::WORKSPACE_B_UUID,
            destinationEntitled: false
        );

        $response =
            $this->authenticatedSession([
                'sarionos_runtime_scope' =>
                    'workspace',

                'sarionos_runtime_context_key' =>
                    'workspace-a',

                'sarionos_runtime_workspace_uuid' =>
                    self::WORKSPACE_A_UUID,

                'sarionos_context_runtime_scope' =>
                    'workspace',

                'sarionos_context_workspace_uuid' =>
                    self::WORKSPACE_A_UUID,

                'sarionos_active_workspace_uuid' =>
                    self::WORKSPACE_A_UUID,

                'sarionos_user_workspaces' =>
                    $this->workspaceCatalogue(),
            ])->post(
                '/workspace-a/workspace/switch',
                [
                    'workspace_uuid' =>
                        self::WORKSPACE_B_UUID,
                ]
            );

        $response->assertRedirect(
            '/workspace-a/dashboard'
        );

        $response->assertSessionHasErrors(
            'workspace_uuid'
        );

        Http::assertNotSent(
            fn (HttpRequest $request): bool =>
                $request->method() === 'POST'
                && $request->url()
                    === 'https://core.example.test/api/me/workspace'
        );
    }

    public function test_personal_dashboard_does_not_render_workspace_runtime_controls(): void
    {
        $this->fakeCore(
            currentScope: 'personal',
            currentWorkspaceUuid: null
        );

        $response =
            $this->authenticatedSession()
                ->get(
                    '/myspace/dashboard'
                );

        $response
            ->assertOk()
            ->assertSee('Personal')
            ->assertSee(
                'No active workspace is required.'
            )
            ->assertDontSee('Workspace Users');
    }

    public function test_system_dashboard_is_rejected_by_visible_context_contract(): void
    {
        $this->fakeCore(
            currentScope: 'system',
            currentWorkspaceUuid: null
        );

        $response =
            $this->authenticatedSession()
                ->get(
                    '/system/dashboard'
                );

        $response->assertForbidden();
    }

    public function test_workspace_dashboard_renders_authorized_workspace_context(): void
    {
        $this->fakeCore(
            currentScope: 'workspace',
            currentWorkspaceUuid:
                self::WORKSPACE_A_UUID
        );

        $response =
            $this->authenticatedSession()
                ->get(
                    '/workspace-a/dashboard'
                );

        $response
            ->assertOk()
            ->assertSee('Workspace Context')
            ->assertSee('Workspace Users')
            ->assertSee(
                self::WORKSPACE_A_UUID
            );
    }

    public function test_callback_revalidates_trusted_launch_before_establishing_runtime_context(): void
    {
        $source =
            file_get_contents(
                dirname(__DIR__, 2)
                . '/app/Http/Controllers/Auth/'
                . 'CallbackController.php'
            );

        $this->assertIsString(
            $source
        );

        $this->assertStringContainsString(
            'public function registeredEntry(',
            $source
        );

        $this->assertStringContainsString(
            'resolveScopedLaunch(',
            $source
        );

        $this->assertStringContainsString(
            '/api/context/version',
            $source
        );

        $this->assertStringContainsString(
            'MODULE CALLBACK → Core scoped-runtime revalidation failed',
            $source
        );

        $this->assertStringContainsString(
            'sarionos_runtime_context_key',
            $source
        );

        $this->assertStringContainsString(
            "'sarionos_active_workspace_uuid' =>",
            $source
        );

        $this->assertStringNotContainsString(
            'The callback establishes authentication only.',
            $source
        );
    }

    private function authenticatedSession(
        array $extra = []
    ): static {
        return $this->withSession(
            array_merge(
                [
                    'sarionos_logged_in' =>
                        true,

                    'sarionos_token' =>
                        'test-token',

                    'sarionos_user_uuid' =>
                        self::USER_UUID,

                    'sarionos_user_name' =>
                        'Test User',

                    'sarionos_role_id' =>
                        1,
                ],
                $extra
            )
        );
    }

    private function workspaceCatalogue(): array
    {
        return [
            [
                'uuid' =>
                    self::WORKSPACE_A_UUID,

                'name' =>
                    'Workspace A',

                'slug' =>
                    'workspace-a',

                'is_owner' =>
                    true,
            ],
            [
                'uuid' =>
                    self::WORKSPACE_B_UUID,

                'name' =>
                    'Workspace B',

                'slug' =>
                    'workspace-b',

                'is_owner' =>
                    false,
            ],
        ];
    }

    private function fakeCore(
        string $currentScope,
        ?string $currentWorkspaceUuid,
        ?string $switchToWorkspaceUuid = null,
        bool $destinationEntitled = true
    ): void {
        $switchToWorkspaceUuid ??=
            self::WORKSPACE_B_UUID;

        Http::fake(
            function (
                HttpRequest $request
            ) use (
                $currentScope,
                $currentWorkspaceUuid,
                $switchToWorkspaceUuid,
                $destinationEntitled
            ) {
                $url =
                    $request->url();

                if (
                    str_ends_with(
                        $url,
                        '/api/sso/validate'
                    )
                ) {
                    return Http::response(
                        [
                            'access_allowed' => true,
                            'user_uuid' => self::USER_UUID,
                            'user_name' => 'Test User',
                            'role_id' => 1,
                            'expires_at' => now()->addHour()->toIso8601String(),
                            'valid' =>
                                true,
                        ],
                        200
                    );
                }

                if (
                    str_starts_with(
                        $url,
                        'https://core.example.test/api/context/version'
                    )
                ) {
                    $contextKey =
                        strtolower(
                            trim(
                                (string) (
                                    $request[
                                        'context_key'
                                    ]
                                    ?? ''
                                )
                            )
                        );

                    if (
                        $contextKey
                        === 'myspace'
                    ) {
                        return Http::response(
                            [
                                'version' =>
                                    'personal-context',

                                'app_key' =>
                                    'template',

                                'runtime_scope' =>
                                    'personal',

                                'workspace_uuid' =>
                                    null,

                                'entitled' =>
                                    true,
                            ],
                            200
                        );
                    }

                    if (
                        $contextKey
                        === 'system'
                    ) {
                        return Http::response(
                            [
                                'version' =>
                                    'system-context',

                                'app_key' =>
                                    'template',

                                'runtime_scope' =>
                                    'system',

                                'workspace_uuid' =>
                                    null,

                                'entitled' =>
                                    true,
                            ],
                            200
                        );
                    }

                    if (
                        $contextKey
                        === 'workspace-a'
                    ) {
                        return Http::response(
                            [
                                'version' =>
                                    'workspace-a-context',

                                'app_key' =>
                                    'template',

                                'runtime_scope' =>
                                    'workspace',

                                'workspace_uuid' =>
                                    self::WORKSPACE_A_UUID,

                                'entitled' =>
                                    true,
                            ],
                            200
                        );
                    }

                    if (
                        $contextKey
                        === 'workspace-b'
                    ) {
                        return Http::response(
                            [
                                'version' =>
                                    'workspace-b-context',

                                'app_key' =>
                                    'template',

                                'runtime_scope' =>
                                    'workspace',

                                'workspace_uuid' =>
                                    $switchToWorkspaceUuid,

                                'entitled' =>
                                    $destinationEntitled,
                            ],
                            200
                        );
                    }

                    return Http::response(
                        [
                            'version' =>
                                'fallback-context',

                            'app_key' =>
                                'template',

                            'runtime_scope' =>
                                $currentScope,

                            'workspace_uuid' =>
                                $currentWorkspaceUuid,

                            'entitled' =>
                                true,
                        ],
                        200
                    );
                }

                if (
                    $url
                    === 'https://core.example.test/api/me/modules'
                ) {
                    return Http::response(
                        [
                            'workspace_uuid' =>
                                $currentWorkspaceUuid,

                            'modules' => [
                                [
                                    'uuid' =>
                                        '44444444-4444-4444-8444-444444444444',

                                    'key' =>
                                        'template',

                                    'name' =>
                                        'Template',

                                    'url' =>
                                        'https://template.example.test',

                                    'scope_type' =>
                                        $currentScope,

                                    'personal_availability' =>
                                        $currentScope
                                        === 'personal'
                                            ? 'all_users'
                                            : null,

                                    'presentation' =>
                                        null,
                                ],
                            ],
                        ],
                        200
                    );
                }

                if (
                    $url
                    === 'https://core.example.test/api/me/workspaces'
                ) {
                    return Http::response(
                        [
                            'workspaces' =>
                                $this->workspaceCatalogue(),
                        ],
                        200
                    );
                }

                if (
                    str_starts_with(
                        $url,
                        'https://core.example.test/api/workspaces/'
                    )
                    && str_ends_with(
                        $url,
                        '/users'
                    )
                ) {
                    return Http::response(
                        [
                            [
                                'uuid' =>
                                    '55555555-5555-4555-8555-555555555555',

                                'name' =>
                                    'Workspace User',
                            ],
                        ],
                        200
                    );
                }

                if (
                    str_starts_with(
                        $url,
                        'https://core.example.test/api/navigation/sidebar'
                    )
                ) {
                    return Http::response(
                        [
                            'navigation' =>
                                [],

                            'allowed_access_keys' =>
                                [],

                            'access_route_rules' =>
                                [],

                            'workspace_modules' =>
                                $currentScope
                                === 'workspace'
                                    ? [
                                        [
                                            'uuid' =>
                                                '44444444-4444-4444-8444-444444444444',

                                            'key' =>
                                                'template',

                                            'name' =>
                                                'Template',
                                        ],
                                    ]
                                    : [],

                            'runtime_scope' =>
                                $currentScope,

                            'workspace_uuid' =>
                                $currentWorkspaceUuid,

                            'entitled' =>
                                true,

                            'navigation_authoritative' =>
                                true,
                        ],
                        200
                    );
                }

                if (
                    $url
                    === 'https://core.example.test/api/me/workspace'
                    && $request->method()
                        === 'POST'
                ) {
                    return Http::response(
                        [
                            'workspace_uuid' =>
                                $switchToWorkspaceUuid,

                            'workspace_name' =>
                                'Workspace B',

                            'workspace_slug' =>
                                'workspace-b',
                        ],
                        200
                    );
                }

                return Http::response(
                    [],
                    404
                );
            }
        );
    }
}
