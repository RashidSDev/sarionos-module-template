<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ScopedForbiddenViewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')
            ->get(
                '/{contextKey}/__test/forbidden',
                static function () {
                    abort(
                        403,
                        'Access denied.'
                    );
                }
            )
            ->where([
                'contextKey' =>
                    '[a-z0-9]+(?:-[a-z0-9]+)*',
            ]);

        Route::middleware('web')
            ->get(
                '/__test/early-forbidden',
                static function () {
                    abort(
                        403,
                        'Access denied.'
                    );
                }
            );
    }

    public function test_scoped_403_returns_to_same_visible_context_dashboard(): void
    {
        $response =
            $this->get(
                '/workspace-a/__test/forbidden'
            );

        $response
            ->assertForbidden()
            ->assertSee(
                url(
                    '/workspace-a/dashboard'
                ),
                false
            );

        $response->assertDontSee(
            'route(&#039;dashboard&#039;)',
            false
        );
    }

    public function test_early_403_without_visible_context_falls_back_to_application_root(): void
    {
        $response =
            $this->get(
                '/__test/early-forbidden'
            );

        $response
            ->assertForbidden()
            ->assertSee(
                'href="'
                . url('/')
                . '"',
                false
            );
    }
}
