<?php

use App\Services\AuditContextBuilder;
use Illuminate\Http\Request;

test('audit context omits query strings', function () {
    config(['audit.include_context' => ['url' => true]]);
    $this->app->instance('request', Request::create('https://fvn.example/auth/itchio/callback?code=secret-code'));

    expect((new AuditContextBuilder)->build()['url'])->toBe('https://fvn.example/auth/itchio/callback');
});
