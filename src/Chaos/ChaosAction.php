<?php

declare(strict_types=1);

namespace Demo\Chaos;

/** What the chaos routes can break (the route's `_action`). */
enum ChaosAction: string
{
    case KillImporter = 'kill_importer';
    case CutConnections = 'cut_connections';
}
