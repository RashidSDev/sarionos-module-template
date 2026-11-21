<?php

namespace Tests\Feature;

use App\Http\Controllers\Auth\CallbackController;
use Illuminate\Http\Request;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_root_uses_registered_application_entry(): void
    {
        $route =
            app('router')
                ->getRoutes()
                ->match(
                    Request::create(
                        '/',
                        'GET'
                    )
                );

        $this->assertSame(
            CallbackController::class
            . '@registeredEntry',
            $route->getActionName()
        );
    }

    public function test_legacy_dashboard_is_only_a_context_canonicalizer(): void
    {
        $routes =
            file_get_contents(
                dirname(__DIR__, 2)
                . '/routes/web.php'
            );

        $this->assertIsString(
            $routes
        );

        $this->assertStringContainsString(
            "Route::get('/dashboard', function ()",
            $routes
        );

        $this->assertStringContainsString(
            "sarionos_runtime_context_key",
            $routes
        );

        $this->assertStringContainsString(
            "'/' . \$contextKey . '/dashboard'",
            $routes
        );

        $this->assertStringNotContainsString(
            "return redirect('/dashboard');",
            $routes
        );
    }
}
