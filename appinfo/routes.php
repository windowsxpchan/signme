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
        ['name' => 'page#attachment', 'url' => '/envelopes/{uid}/attachments/{fid}', 'verb' => 'GET'],
        ['name' => 'page#void', 'url' => '/envelopes/{uid}/void', 'verb' => 'POST'],
        ['name' => 'page#remind', 'url' => '/envelopes/{uid}/remind/{rid}', 'verb' => 'POST'],
        ['name' => 'page#reassign', 'url' => '/envelopes/{uid}/reassign/{rid}', 'verb' => 'POST'],
        ['name' => 'page#seal', 'url' => '/envelopes/{uid}/seal', 'verb' => 'POST'],
        ['name' => 'page#delete', 'url' => '/envelopes/{uid}/delete', 'verb' => 'POST'],
        ['name' => 'page#pdfs', 'url' => '/api/pdfs', 'verb' => 'GET'],
        ['name' => 'page#users', 'url' => '/api/users', 'verb' => 'GET'],

        // Templates
        ['name' => 'template#saveFromDraft', 'url' => '/envelopes/{uid}/template', 'verb' => 'POST'],
        ['name' => 'template#use', 'url' => '/templates/{uid}/use', 'verb' => 'POST'],
        ['name' => 'template#update', 'url' => '/templates/{uid}', 'verb' => 'POST'],
        ['name' => 'template#delete', 'url' => '/templates/{uid}/delete', 'verb' => 'POST'],

        // Bulk sending
        ['name' => 'bulk#form', 'url' => '/bulk/new/{template}', 'verb' => 'GET'],
        ['name' => 'bulk#create', 'url' => '/bulk/new/{template}', 'verb' => 'POST'],
        ['name' => 'bulk#check', 'url' => '/bulk/check', 'verb' => 'POST'],
        ['name' => 'bulk#show', 'url' => '/bulk/{uid}', 'verb' => 'GET'],
        ['name' => 'bulk#status', 'url' => '/bulk/{uid}/status', 'verb' => 'POST'],
        ['name' => 'bulk#remind', 'url' => '/bulk/{uid}/remind', 'verb' => 'POST'],
        ['name' => 'bulk#void', 'url' => '/bulk/{uid}/void', 'verb' => 'POST'],
        ['name' => 'bulk#retry', 'url' => '/bulk/{uid}/retry', 'verb' => 'POST'],
        ['name' => 'bulk#export', 'url' => '/bulk/{uid}/export', 'verb' => 'GET'],

        // Reports
        ['name' => 'report#index', 'url' => '/reports', 'verb' => 'GET'],
        ['name' => 'report#export', 'url' => '/reports/export', 'verb' => 'GET'],

        // Integrations (webhooks and API help)
        ['name' => 'integration#index', 'url' => '/integrations', 'verb' => 'GET'],
        ['name' => 'integration#create', 'url' => '/integrations/webhooks', 'verb' => 'POST'],
        ['name' => 'integration#test', 'url' => '/integrations/webhooks/{id}/test', 'verb' => 'POST'],
        ['name' => 'integration#delete', 'url' => '/integrations/webhooks/{id}/delete', 'verb' => 'POST'],

        // Signing by a Nextcloud user (must be signed in as that recipient)
        ['name' => 'sign#userPage', 'url' => '/r/{rid}', 'verb' => 'GET'],
        ['name' => 'sign#userFile', 'url' => '/r/{rid}/file', 'verb' => 'GET'],
        ['name' => 'sign#userConsent', 'url' => '/r/{rid}/consent', 'verb' => 'POST'],
        ['name' => 'sign#userSubmit', 'url' => '/r/{rid}/submit', 'verb' => 'POST'],
        ['name' => 'sign#userDecline', 'url' => '/r/{rid}/decline', 'verb' => 'POST'],
        ['name' => 'sign#userAttach', 'url' => '/r/{rid}/attach', 'verb' => 'POST'],
        ['name' => 'sign#userReassign', 'url' => '/r/{rid}/reassign', 'verb' => 'POST'],

        // Signing by an outside person (the secret link is the credential)
        ['name' => 'sign#publicPage', 'url' => '/s/{token}', 'verb' => 'GET'],
        ['name' => 'sign#publicAccess', 'url' => '/s/{token}', 'verb' => 'POST'],
        ['name' => 'sign#publicFile', 'url' => '/s/{token}/file', 'verb' => 'GET'],
        ['name' => 'sign#publicConsent', 'url' => '/s/{token}/consent', 'verb' => 'POST'],
        ['name' => 'sign#publicSubmit', 'url' => '/s/{token}/submit', 'verb' => 'POST'],
        ['name' => 'sign#publicDecline', 'url' => '/s/{token}/decline', 'verb' => 'POST'],
        ['name' => 'sign#publicAttach', 'url' => '/s/{token}/attach', 'verb' => 'POST'],
        ['name' => 'sign#publicReassign', 'url' => '/s/{token}/reassign', 'verb' => 'POST'],
        ['name' => 'sign#download', 'url' => '/d/{token}', 'verb' => 'GET'],

        // In-person signing, hosted on the sender's device
        ['name' => 'sign#hostPage', 'url' => '/envelopes/{uid}/host/{rid}', 'verb' => 'GET'],
        ['name' => 'sign#hostFile', 'url' => '/envelopes/{uid}/host/{rid}/file', 'verb' => 'GET'],
        ['name' => 'sign#hostConsent', 'url' => '/envelopes/{uid}/host/{rid}/consent', 'verb' => 'POST'],
        ['name' => 'sign#hostSubmit', 'url' => '/envelopes/{uid}/host/{rid}/submit', 'verb' => 'POST'],
        ['name' => 'sign#hostDecline', 'url' => '/envelopes/{uid}/host/{rid}/decline', 'verb' => 'POST'],
        ['name' => 'sign#hostAttach', 'url' => '/envelopes/{uid}/host/{rid}/attach', 'verb' => 'POST'],

        // Verification
        ['name' => 'verify#form', 'url' => '/verify', 'verb' => 'GET'],
        ['name' => 'verify#upload', 'url' => '/verify', 'verb' => 'POST'],
        ['name' => 'verify#file', 'url' => '/verify/file/{fileId}', 'verb' => 'GET'],

        // Branding logo (public: shown on signing pages)
        ['name' => 'branding#logo', 'url' => '/branding/logo', 'verb' => 'GET'],

        // Admin settings
        ['name' => 'settings#save', 'url' => '/settings', 'verb' => 'POST'],
        ['name' => 'settings#sealMode', 'url' => '/settings/seal', 'verb' => 'POST'],
        ['name' => 'settings#timestamp', 'url' => '/settings/timestamp', 'verb' => 'POST'],
        ['name' => 'settings#sealUpload', 'url' => '/settings/seal/upload', 'verb' => 'POST'],
        ['name' => 'settings#branding', 'url' => '/settings/branding', 'verb' => 'POST'],
        ['name' => 'settings#brandingLogo', 'url' => '/settings/branding/logo', 'verb' => 'POST'],
        ['name' => 'settings#brandingLogoDelete', 'url' => '/settings/branding/logo/delete', 'verb' => 'POST'],
    ],
    'ocs' => [
        // REST API: /ocs/v2.php/apps/signme/api/v1/... (app password + OCS-APIRequest: true)
        ['name' => 'api#envelopes', 'url' => '/api/v1/envelopes', 'verb' => 'GET'],
        ['name' => 'api#create', 'url' => '/api/v1/envelopes', 'verb' => 'POST'],
        ['name' => 'api#envelope', 'url' => '/api/v1/envelopes/{uid}', 'verb' => 'GET'],
        ['name' => 'api#document', 'url' => '/api/v1/envelopes/{uid}/document', 'verb' => 'GET'],
        ['name' => 'api#audit', 'url' => '/api/v1/envelopes/{uid}/audit', 'verb' => 'GET'],
        ['name' => 'api#send', 'url' => '/api/v1/envelopes/{uid}/send', 'verb' => 'POST'],
        ['name' => 'api#remind', 'url' => '/api/v1/envelopes/{uid}/remind', 'verb' => 'POST'],
        ['name' => 'api#void', 'url' => '/api/v1/envelopes/{uid}/void', 'verb' => 'POST'],
        ['name' => 'api#templates', 'url' => '/api/v1/templates', 'verb' => 'GET'],
        ['name' => 'api#batches', 'url' => '/api/v1/batches', 'verb' => 'GET'],
        ['name' => 'api#createBatch', 'url' => '/api/v1/batches', 'verb' => 'POST'],
        ['name' => 'api#batch', 'url' => '/api/v1/batches/{uid}', 'verb' => 'GET'],
        ['name' => 'api#report', 'url' => '/api/v1/reports', 'verb' => 'GET'],
    ],
];
