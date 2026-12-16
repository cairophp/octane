<?php

declare(strict_types=1);

// The fixture app's routes/cairo.php requires this file.

use Cairo\Http\GoRoute;
use Cairo\Http\Server;

/** @var Server $http */
if (($route = getenv('OCTANE_TEST_GO_ROUTE')) !== false) {
    $http->get('/octane-test/near/{point}', new GoRoute($route));
}
