<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Uploads;

/**
 * @api Malware scan outcome carried on every ValidatedUploadData.
 *
 * `not_scanned` is the NullMalwareScanner result — never claim a scan that did not run.
 */
enum ScanResultEnum: string
{
    case NotScanned = 'not_scanned';
    case Clean = 'clean';
    case Infected = 'infected';
    case Failed = 'failed';
}
