<?php

return [
    'key-missing' => 'This account has no upload key.',
    'folder-not-found' => 'Could not find the specified folder.',
    'folder-name-taken' => 'A folder with this name already exists here.',
    'wipe-notfound' => 'Could not find the specified files.',
    'file-not-found' => 'Could not find the specified file.',
    'files-protected' => 'Protected files cannot be deleted. Clear their protection first.',
    'folder-protected' => 'This folder contains protected files. Clear their protection before deleting the folder.',
    'upload-over-quota' => 'Uploading this would exceed the :max maximum uploadable amount. Delete some files and try again.',
    'move-locked' => 'The folder these files are in has a domain of its own, which decides where they are served. Change the folder\'s domain instead.',
    'domain-not-found' => 'The selected domain does not exist or is not verified.',
    'no-domain' => 'Uploading needs a domain. Set a default domain in your account settings, add one under Domains, choose it for the folder, or send the upload to https://<your domain>/api/upload.',
    'domain-misconfigured' => 'Uploads to :host are paused: the domain stopped reaching this instance. An admin has been notified; they resume once the domain is fixed.',
];
