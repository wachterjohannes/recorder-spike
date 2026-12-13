<?php

declare(strict_types=1);

namespace Recorder;

enum Level: string
{
    case Minimal = 'minimal';
    case Full = 'full';
}
