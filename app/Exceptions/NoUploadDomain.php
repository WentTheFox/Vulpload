<?php

namespace App\Exceptions;

use RuntimeException;

/** An upload that no verified domain can serve: there is no default domain, so one has to be configured and chosen. */
class NoUploadDomain extends RuntimeException
{
    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? __('uploads.no-domain'));
    }
}
