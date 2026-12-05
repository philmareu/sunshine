<?php

use Illuminate\Http\Request;

/**
 * Laravel only checks hosts outside local and testing, so these run as production does.
 */
beforeEach(function () {
    $this->app['env'] = 'production';

    config(['app.url' => 'https://sunshine.test']);
});

afterEach(function () {
    Request::setTrustedHosts([]);
});

it('answers the health check when asked for by the server\'s address, as Laravel Cloud\'s probe does', function () {
    $this->get('http://[2600:1f18:124c:a911:9b62::fe]:8080/up')->assertOk();
});

it('returns 400 for any other page asked for by a host that is not the site\'s', function (string $host) {
    $this->get("http://{$host}/.well-known/oauth-authorization-server")->assertStatus(400);
})->with([
    'the server\'s address' => '[2600:1f18:124c:a911:9b62::fe]:8080',
    'another site' => 'sunshine.example.org',
]);

it('serves pages asked for by the site\'s own host', function () {
    $this->get('https://sunshine.test/.well-known/oauth-authorization-server')->assertOk();
});
