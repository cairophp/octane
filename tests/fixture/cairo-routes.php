<?php

declare(strict_types=1);

// The routes/cairo.php of the test app, for the one test that has one
// (ServerTest::testRoutesCairoPhpIsServedBesideLaravel).

use Cairo\Http\Request;
use Cairo\Http\Response;
use Cairo\Http\Server;

/** @var Server $http */
$http->get('/octane-test/beside/{id}', static fn (Request $req): Response => new Response(200, [], 'cairo ' . $req->param('id')));
