<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

final class TechnicalDocumentationTest extends TestCase
{
    private const PERMISSION = 'documentation-proof.documentation.access';

    private const DOCUMENT = "unregistered-document";
    private const BASE = '/myspace/documentation';

    protected function setUp(): void
    {
        parent::setUp();

        self::assertSame("testing", app()->environment());
        config(["sarionos.module_key" => "documentation-proof"]);

        /*
         * Exercise the persistent documentation catalogue
         * using the actual module migration.
         * Never migrate the live database from these tests.
         */
        $connection = \Illuminate\Support\Facades\DB::connection();

        self::assertSame(
            'sqlite',
            $connection->getDriverName()
        );

        self::assertSame(
            ':memory:',
            $connection->getDatabaseName()
        );

        $connection->statement('PRAGMA foreign_keys = ON');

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

        Http::preventStrayRequests();

        $this->withoutMiddleware([
            \Sarionos\Ui\Http\Middleware\VerifyTokenFromCore::class,
            \App\Http\Middleware\ResolveVisibleContextFromCore::class,
            \App\Http\Middleware\SyncWorkspaceFromCore::class,
            \App\Http\Middleware\LoadWorkspaceContextFromCore::class,
            \App\Http\Middleware\EnsureModuleEnabled::class,
        ]);

        app('url')->defaults(['contextKey' => 'myspace']);

        view()->share('errors', new ViewErrorBag());
    }

    private function sessionFor(
        array $permissions,
        array $rules = []
    ): array {
        return [
            'sarionos_user_uuid' => (string) Str::uuid(),
            'sarionos_module_scope' => 'personal',
            'sarionos_allowed_access_keys' => $permissions,
            'sarionos_access_route_rules' => $rules,
        ];
    }
    public function test_missing_permission_denies_all_endpoints(): void
    {
        foreach ($this->endpoints() as $endpoint) {
            $this->withSession(
                $this->sessionFor([])
            )->get($endpoint)->assertForbidden();
        }
    }

    public function test_unrelated_permission_denies_all_endpoints(): void
    {
        foreach ($this->endpoints() as $endpoint) {
            $this->withSession(
                $this->sessionFor([
                    'documentation-proof.ai-configuration.access',
                ])
            )->get($endpoint)->assertForbidden();
        }
    }

    public function test_head_requests_require_permission(): void
    {
        foreach ($this->endpoints() as $endpoint) {
            $this->withSession(
                $this->sessionFor([])
            )->call('HEAD', $endpoint)->assertForbidden();
        }
    }

    public function test_core_overlay_cannot_replace_explicit_permission(): void
    {
        $rules = [[
            'method' => 'GET',
            'match_type' => 'route_name',
            'match_value' => 'module.documentation',
            'access_key' => 'documentation-proof.additional.access',
        ]];

        foreach ($this->endpoints() as $endpoint) {
            $this->withSession(
                $this->sessionFor([
                    'documentation-proof.additional.access',
                ], $rules)
            )->get($endpoint)->assertForbidden();

            $this->withSession(
                $this->sessionFor([
                    self::PERMISSION,
                ], $rules)
            )->get($endpoint)->assertForbidden();
        }
    }

    private function managementSession(): array
    {
        return $this->sessionFor([
            self::PERMISSION,
            'documentation-proof.documentation-management.access',
        ]);
    }

    private function folderState(): array
    {
        return \Illuminate\Support\Facades\DB::table(
            'sarionos_logical_folders'
        )->orderBy('uuid')->get()
            ->map(static fn ($row): array => (array) $row)
            ->all();
    }

    public function test_folder_management_requires_both_permissions(): void
    {
        $base = self::BASE . '/folders';
        $id = \Illuminate\Support\Facades\DB::table("sarionos_logical_folders")->where("name", "Integration")->value("uuid");

        $before = $this->folderState();

        foreach ([
            [],
            [self::PERMISSION],
            ['documentation-proof.documentation-management.access'],
        ] as $permissions) {
            $this->withSession(
                $this->sessionFor($permissions)
            );

            $this->postJson($base, [
                'name' => 'Unauthorized',
                'parent_id' => null,
            ])->assertForbidden();

            $this->patchJson($base . '/' . $id . '/rename', [
                'name' => 'Unauthorized',
            ])->assertForbidden();

            $this->patchJson($base . '/' . $id . '/move', [
                'parent_id' => null,
            ])->assertForbidden();

            $this->deleteJson(
                $base . '/' . $id
            )->assertForbidden();

            self::assertSame(
                $before,
                $this->folderState()
            );
        }
    }

    public function test_authorized_folder_management_lifecycle(): void
    {
        $this->withSession($this->managementSession());

        $base = self::BASE . '/folders';

        $parent = $this->postJson($base, [
            'name' => 'Technical Reference',
            'parent_id' => null,
        ])->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('operation', 'create')
            ->json('folder_id');

        self::assertTrue(Str::isUuid($parent));

        $child = $this->postJson($base, [
            'name' => 'Nested Reference',
            'parent_id' => $parent,
        ])->assertCreated()
            ->assertJsonPath('folder.parent_id', $parent)
            ->json('folder_id');

        $this->patchJson($base . '/' . $child . '/rename', [
            'name' => 'Updated Reference',
        ])->assertOk()
            ->assertJsonPath('operation', 'rename')
            ->assertJsonPath('folder_id', $child)
            ->assertJsonPath(
                'folder.name',
                'Updated Reference'
            );

        $this->patchJson($base . '/' . $child . '/move', [
            'parent_id' => null,
        ])->assertOk()
            ->assertJsonPath('operation', 'move')
            ->assertJsonPath('folder.parent_id', null);

        $this->get(self::BASE)
            ->assertOk()
            ->assertSee('Technical Reference')
            ->assertSee('Updated Reference');

        $this->deleteJson(
            $base . '/' . $child
        )->assertOk()
            ->assertJsonPath('operation', 'delete')
            ->assertJsonPath('folder_id', $child);

        $this->deleteJson(
            $base . '/' . $parent
        )->assertOk();

        self::assertCount(6, $this->folderState());

    }

    private function endpoints(): array
    {
        return [
            self::BASE,
            self::BASE . '/' . self::DOCUMENT,
            self::BASE . '/' . self::DOCUMENT . '/download',
        ];
    }

    public function test_catalogue_rejects_unregistered_documents(): void
    {
        $this->withSession($this->managementSession());

        $this->get(self::BASE)->assertOk();

        $this->get(
            self::BASE . '/' . self::DOCUMENT
        )->assertNotFound();

        $this->get(
            self::BASE . '/' . self::DOCUMENT . '/download'
        )->assertNotFound();

        self::assertSame(
            0,
            \Illuminate\Support\Facades\DB::table(
                'module_documentation_placements'
            )->count()
        );
    }

    public function test_registered_document_requires_read_permission(): void
    {
        $base = self::BASE . '/module-scaffold-overview';

        foreach ([
            [],
            ['documentation-proof.documentation-management.access'],
        ] as $permissions) {
            $this->withSession($this->sessionFor($permissions));

            $this->get($base)->assertForbidden();
            $this->get($base . '/download')->assertForbidden();
        }
    }

    public function test_registered_document_reader_and_download(): void
    {
        $this->withSession(
            $this->sessionFor([self::PERMISSION])
        );

        $base = self::BASE . '/module-scaffold-overview';

        $this->get(self::BASE)
            ->assertOk()
            ->assertSee('SarionOS Module Scaffold Overview')
            ->assertSee('1.0')
            ->assertSee('2026-12-19')
            ->assertSee($base)
            ->assertSee($base . '/download');

        $this->get($base)
            ->assertOk()
            ->assertSee('SarionOS Module Scaffold Overview')
            ->assertSee('Ownership boundaries')
            ->assertSee('Documentation infrastructure')
            ->assertSee($base . '/download');

        $response = $this->get($base . '/download');

        $response->assertOk()
            ->assertDownload('module-scaffold-overview.md')
            ->assertHeader(
                'Content-Type',
                'text/markdown; charset=UTF-8'
            )
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $binary = $response->baseResponse;

        self::assertInstanceOf(BinaryFileResponse::class, $binary);

        self::assertSame(
            realpath(base_path('docs/module-scaffold-overview.md')),
            $binary->getFile()->getRealPath()
        );

        self::assertTrue(
            $binary->headers->hasCacheControlDirective('private')
        );

        self::assertTrue(
            $binary->headers->hasCacheControlDirective('no-store')
        );
    }

    public function test_registered_document_placement_lifecycle(): void
    {
        $db = \Illuminate\Support\Facades\DB::connection();

        $folder = $db->table('sarionos_logical_folders')
            ->where('name', 'Overview')
            ->value('uuid');

        self::assertTrue(Str::isUuid($folder));

        $endpoint = self::BASE
            . '/placements/module-scaffold-overview';

        $source = base_path('docs/module-scaffold-overview.md');
        $sourceHash = hash_file('sha256', $source);

        foreach ([
            [],
            [self::PERMISSION],
            ['documentation-proof.documentation-management.access'],
        ] as $permissions) {
            $this->withSession($this->sessionFor($permissions));

            $this->patchJson($endpoint, [
                'folder_id' => $folder,
            ])->assertForbidden();

            self::assertSame(
                0,
                $db->table('module_documentation_placements')->count()
            );
        }

        $this->withSession($this->managementSession());

        $this->patchJson(
            self::BASE . '/placements/unregistered-document',
            ['folder_id' => $folder]
        )->assertNotFound();

        foreach ([$folder, $folder, null, $folder] as $destination) {
            $this->patchJson($endpoint, [
                'folder_id' => $destination,
            ])->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('operation', 'place')
                ->assertJsonPath(
                    'document_key',
                    'module-scaffold-overview'
                )
                ->assertJsonPath('folder_id', $destination);

            $placements = $db->table(
                'module_documentation_placements'
            );

            self::assertSame(
                $destination === null ? 0 : 1,
                $placements->count()
            );

            if ($destination !== null) {
                self::assertSame(
                    $destination,
                    $placements
                        ->where('document_key', 'module-scaffold-overview')
                        ->value('folder_uuid')
                );
            }

            self::assertSame(
                $sourceHash,
                hash_file('sha256', $source)
            );

            self::assertSame(0, $db->transactionLevel());

            $this->get(self::BASE)
                ->assertOk()
                ->assertSee('SarionOS Module Scaffold Overview');
        }

        $this->get(
            self::BASE . '/module-scaffold-overview'
        )->assertOk();
    }
}
