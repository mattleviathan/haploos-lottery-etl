<?php

namespace App\Enums;

enum InboundFileStatus: string
{
    case Discovered = 'discovered';
    case Processed = 'processed';
    case Failed = 'failed';
    case Unrecognized = 'unrecognized';
}
