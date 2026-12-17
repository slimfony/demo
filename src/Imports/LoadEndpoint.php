<?php

declare(strict_types=1);

namespace Demo\Imports;

/** The endpoints the page's "Send requests" may hit (the database holds the same list). */
enum LoadEndpoint: string
{
    case Health = '/healthz';
    case Runtime = '/api/runtime';
}
