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

];