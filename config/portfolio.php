<?php

return [
    // On a single-user installation the only existing login is the owner.
    // With more than one user the operator must select an account explicitly.
    'admin_email' => env('PORTFOLIO_ADMIN_EMAIL'),
    'recovery_mailer' => env('PORTFOLIO_RECOVERY_MAILER', env('MAIL_MAILER', 'log')),
    'admin_url' => env('PORTFOLIO_ADMIN_URL', 'https://my.sobirjonswe.com/admin'),
];
