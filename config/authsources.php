<?php

$config = [

    // Nguồn xác thực Admin
    'admin' => [
        'core:AdminPassword',
    ],

    // Nguồn xác thực chính dành cho IdP (test-userpass-users)
    'test-userpass-users' => [
        'exampleauth:UserPass',

        'admin:password' => [
            'uid'      => ['test-admin'],
            'email'    => ['admin@litelms.com'],
            'username' => ['System Admin'],
            'groups'   => ['LMS_Admin', 'Admin'],
        ],

        'teacher:password' => [
            'uid'      => ['test-teacher'],
            'email'    => ['teacher@litelms.com'],
            'username' => ['Test Teacher'],
            'groups'   => ['LMS1_Editor'],
        ],

        'student:password' => [
            'uid'      => ['test-student'],
            'email'    => ['student@litelms.com'],
            'username' => ['Test Student'],
            'groups'   => ['LMS1_Student'],
        ],
    ],

    /*
     * One-time LMS ticket authentication for the BookStack IdP flow.
     *
     * Keep the instance registry server-side. In particular, never accept a
     * consume URL, client id, or shared secret from the browser.
     */
    'litelms-ticket' => [
        'litelms:Ticket',

        'audience' => 'bookstack',
        'bookstack_url' => 'https://wiki.litelms.com',
        'pending_context_ttl' => 60,

        'instances' => [
            'ae2' => [
                'consume_url' => 'https://api.ae2.litelms.com/api/sso/consume-idp-ticket',
                'client_id' => 'ae2',
                'shared_secret' => '7fdc956afb00aff61544a40ac28f4f20fa772092f7752d2ab456086ef1c03dc2',//config SSO_SHARED_SECRET trong LMS AE2
            ],
            'cognify' => [
                'consume_url' => 'https://api.cognify.vn/api/sso/consume-idp-ticket',
                'client_id' => 'cognify',
                'shared_secret' => '7fdc956afb00aff61544a40ac28f4f20fa772092f7752d2ab456086ef1c03dc2',//config SSO_SHARED_SECRET trong LMS Cognify
            ],
        ],
    ],

];
