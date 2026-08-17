<?php

/**
 * SAML 2.0 IdP configuration for SimpleSAMLphp.
 *
 * See: https://simplesamlphp.org/docs/stable/simplesamlphp-reference-idp-hosted
 */
/*
$metadata['__DEV__'] = [
    'host' => '__DEFAULT__',
    'privatekey' => 'idp.pem',
    'certificate' => 'idp.crt',
    'auth' => 'example-userpass',
    'signature.algorithm' => 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256',
];
*/
$metadata['https://auth.litelms.com/saml/idp'] = [

    'host' => '__DEFAULT__',

    'privatekey' => 'idp.pem',
    'certificate' => 'idp.crt',

    'auth' => 'test-userpass-users',

    'NameIDFormat' => [
        'urn:oasis:names:tc:SAML:2.0:nameid-format:persistent',
    ],

    'attributes.NameFormat' =>
        'urn:oasis:names:tc:SAML:2.0:attrname-format:basic',

];
