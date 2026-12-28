<?php

declare(strict_types=1);

namespace App\Uploads;

enum State: string
{
    case Open = 'open';

    /** All bytes are stored, but nobody has checked them yet. Clients never see this one. */
    case Received = 'received';

    case Finished = 'finished';

    /** Expired, terminated or damaged. */
    case Gone = 'gone';
}
