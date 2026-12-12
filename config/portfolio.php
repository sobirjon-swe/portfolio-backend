<?php

return [
    // On a single-user installation the only existing login is the owner.
    // With more than one user the operator must select an account explicitly.
    'admin_email' => env('PORTFOLIO_ADMIN_EMAIL'),
];
