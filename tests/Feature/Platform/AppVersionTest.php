<?php

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Http\Request;

test('an open page can ask which version is on the server', function () {
    $this->mock(HandleInertiaRequests::class)->shouldReceive('version')->with(Mockery::type(Request::class))->andReturn('v2');

    $this->getJson(route('platform.app-version'))
        ->assertOk()
        ->assertExactJson(['version' => 'v2']);
});

test('asking for the version does not touch the session, so it never keeps a sign-in alive', function () {
    $response = $this->get(route('platform.app-version'))->assertOk();

    expect($response->headers->getCookies())->toBeEmpty()
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(app('router')->gatherRouteMiddleware(app('router')->getRoutes()->getByName('platform.app-version')))->toBeEmpty();
});
