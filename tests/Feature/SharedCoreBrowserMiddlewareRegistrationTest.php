<?php

namespace Tests\Feature;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Sarionos\Ui\Http\Middleware\VerifyTokenFromCore;
use Tests\TestCase;

final class SharedCoreBrowserMiddlewareRegistrationTest extends TestCase
{
    private const USER_UUID = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();

        session()->flush();

        config([
            'sarionos.core_url' => 'https://core.example.test',
            'sarionos.self_url' => 'https://template.example.test',
        ]);
    }

    private function registeredMiddleware(): VerifyTokenFromCore
    {
        app(Kernel::class);

        $alias = app('router')->getMiddleware()['verify.token'] ?? null;

        self::assertSame(
            VerifyTokenFromCore::class,
            $alias,
            'Module Template must register centralized Core authentication.'
        );

        return app($alias);
    }

    private function startCoreSession(): void
    {
        session([
            'sarionos_logged_in' => true,
            'sarionos_token' => 'template-test-token',
            'sarionos_user_uuid' => self::USER_UUID,
            'sarionos_user_name' => 'Test User',
            'sarionos_role_id' => 1,
            'sarionos_runtime_scope' => 'personal',
        ]);
    }

    private function fakeCore(
        array $changes = [],
        bool $includeAccessDecision = true
    ): void {
        $identity = [
            'valid' => true,
            'user_uuid' => self::USER_UUID,
            'user_name' => 'Test User',
            'role_id' => 1,
            'expires_at' => now()->addHour()->toIso8601String(),
        ];

        if ($includeAccessDecision) {
            $identity['access_allowed'] = true;
        }

        $identity = array_replace($identity, $changes);

        Http::fake(function ($request) use ($identity) {
            if (str_contains($request->url(), '/api/sso/validate')) {
                return Http::response($identity, 200);
            }

            return Http::response([], 503);
        });
    }

    private function dispatch(): array
    {
        $request = Request::create(
            '/dashboard',
            'GET',
            [],
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json']
        );

        $reached = false;

        $response = $this->registeredMiddleware()->handle(
            $request,
            function () use (&$reached) {
                $reached = true;

                return response('AUTHORIZED', 200);
            }
        );

        return [$response, $reached];
    }

    public function test_template_registers_shared_authentication(): void
    {
        $this->registeredMiddleware();

        foreach (['dashboard', 'workspace.switch'] as $name) {
            $route = app('router')->getRoutes()->getByName($name);

            self::assertNotNull($route);
            self::assertContains(
                'verify.token',
                $route->gatherMiddleware()
            );
        }
    }

    public function test_valid_core_identity_is_accepted(): void
    {
        $this->startCoreSession();
        $this->fakeCore();

        [$response, $reached] = $this->dispatch();

        self::assertTrue($reached);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            self::USER_UUID,
            session('sarionos_user_uuid')
        );
    }

    public function test_core_access_denial_blocks_request(): void
    {
        $this->startCoreSession();
        $this->fakeCore(['access_allowed' => false]);

        [$response, $reached] = $this->dispatch();

        self::assertFalse($reached);
        self::assertSame(403, $response->getStatusCode());
    }

    public function test_missing_access_decision_fails_closed(): void
    {
        $this->startCoreSession();
        $this->fakeCore([], false);

        [$response, $reached] = $this->dispatch();

        self::assertFalse($reached);
        self::assertSame(403, $response->getStatusCode());
    }

    public function test_core_identity_mismatch_is_rejected(): void
    {
        $this->startCoreSession();

        $this->fakeCore([
            'user_uuid' => '99999999-9999-4999-8999-999999999999',
        ]);

        [$response, $reached] = $this->dispatch();

        self::assertFalse($reached);
        self::assertSame(401, $response->getStatusCode());
    }

    public function test_core_outage_blocks_authentication(): void
    {
        $this->startCoreSession();

        Http::fake(function () {
            throw new \RuntimeException('Simulated Core outage');
        });

        [$response, $reached] = $this->dispatch();

        self::assertFalse($reached);
        self::assertSame(503, $response->getStatusCode());
    }
}
