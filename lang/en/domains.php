<?php

return [
    'in-use' => 'This domain is used by folders or files, so it cannot be removed. Move them to another domain first.',
    'mail-subject' => ':host stopped working on Vulpload',
    'mail-greeting' => 'Hello :name,',
    'mail-intro' => 'The custom domain :host has not reached Vulpload for :count checks in a row.',
    'mail-effect' => 'Uploads to this domain are paused until it works again. Existing share links and files keep being served.',
    'mail-action' => 'Open the Domains page',
    'mail-outro' => 'We check again every hour. Once the domain works, uploads resume by themselves and you will not get this e-mail again for the same problem.',
    'check-running' => 'A check of this domain is already running. Try again in a moment.',
    'cloudflare-not-configured' => 'Save the Cloudflare zone ID and API token first.',
];
