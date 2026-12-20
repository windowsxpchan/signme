<?php
declare(strict_types=1);

return [
    'routes' => [
        // Sender pages
        ['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
        ['name' => 'page#newForm', 'url' => '/new', 'verb' => 'GET'],
        ['name' => 'page#create', 'url' => '/new', 'verb' => 'POST'],
        ['name' => 'page#prepare', 'url' => '/envelopes/{uid}/prepare', 'verb' => 'GET'],
        ['name' => 'page#savePrepare', 'url' => '/envelopes/{uid}/prepare', 'verb' => 'POST'],
        ['name' => 'page#send', 'url' => '/envelopes/{uid}/send', 'verb' => 'POST'],
        ['name' => 'page#show', 'url' => '/envelopes/{uid}', 'verb' => 'GET'],
        ['name' => 'page#file', 'url' => '/envelopes/{uid}/file/{which}', 'verb' => 'GET'],
        ['name' => 'page#void', 'url' => '/envelopes/{uid}/void', 'verb' => 'POST'],
        ['name' => 'page#remind', 'url' => '/envelopes/{uid}/remind/{rid}', 'verb' => 'POST'],
        ['name' => 'page#seal', 'url' => '/envelopes/{uid}/seal', 'verb' => 'POST'],
        ['name' => 'page#delete', 'url' => '/envelopes/{uid}/delete', 'verb' => 'POST'],
        ['name' => 'page#pdfs', 'url' => '/api/pdfs', 'verb' => 'GET'],
        ['name' => 'page#users', 'url' => '/api/users', 'verb' => 'GET'],

        // Templates
        ['name' => 'template#saveFromDraft', 'url' => '/envelopes/{uid}/template', 'verb' => 'POST'],
        ['name' => 'template#use', 'url' => '/templates/{uid}/use', 'verb' => 'POST'],
        ['name' => 'template#update', 'url' => '/templates/{uid}', 'verb' => 'POST'],
        ['name' => 'template#delete', 'url' => '/templates/{uid}/delete', 'verb' => 'POST'],

        // Signing by a Nextcloud user (must be signed in as that recipient)
        ['name' => 'sign#userPage', 'url' => '/r/{rid}', 'verb' => 'GET'],
        ['name' => 'sign#userFile', 'url' => '/r/{rid}/file', 'verb' => 'GET'],
        ['name' => 'sign#userConsent', 'url' => '/r/{rid}/consent', 'verb' => 'POST'],
        ['name' => 'sign#userSubmit', 'url' => '/r/{rid}/submit', 'verb' => 'POST'],
        ['name' => 'sign#userDecline', 'url' => '/r/{rid}/decline', 'verb' => 'POST'],

        // Signing by an outside person (the secret link is the credential)
        ['name' => 'sign#publicPage', 'url' => '/s/{token}', 'verb' => 'GET'],
        ['name' => 'sign#publicFile', 'url' => '/s/{token}/file', 'verb' => 'GET'],
        ['name' => 'sign#publicConsent', 'url' => '/s/{token}/consent', 'verb' => 'POST'],
        ['name' => 'sign#publicSubmit', 'url' => '/s/{token}/submit', 'verb' => 'POST'],
        ['name' => 'sign#publicDecline', 'url' => '/s/{token}/decline', 'verb' => 'POST'],
        ['name' => 'sign#download', 'url' => '/d/{token}', 'verb' => 'GET'],

        // Verification
        ['name' => 'verify#form', 'url' => '/verify', 'verb' => 'GET'],
        ['name' => 'verify#upload', 'url' => '/verify', 'verb' => 'POST'],
        ['name' => 'verify#file', 'url' => '/verify/file/{fileId}', 'verb' => 'GET'],

        // Admin settings
        ['name' => 'settings#save', 'url' => '/settings', 'verb' => 'POST'],
        ['name' => 'settings#sealMode', 'url' => '/settings/seal', 'verb' => 'POST'],
        ['name' => 'settings#timestamp', 'url' => '/settings/timestamp', 'verb' => 'POST'],
        ['name' => 'settings#sealUpload', 'url' => '/settings/seal/upload', 'verb' => 'POST'],
    ],
];
