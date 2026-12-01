<?php

namespace App\Exceptions;

/** The domain an upload would be served from is flagged misconfigured (its probes keep failing): no new uploads until it is fixed. */
class DomainMisconfigured extends NoUploadDomain
{
    public function __construct(string $host)
    {
        parent::__construct(__('uploads.domain-misconfigured', ['host' => $host]));
    }
}
