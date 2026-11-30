<?php

namespace App\Services\SiteAudit;

use RuntimeException;

final class SiteAuditBlockedException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?string $outboundReasonCode = null,
    ) {
        parent::__construct($message);
    }
}
