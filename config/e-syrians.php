<?php

return [
    'locales' => [
        'en' => 'English',
        'ar' => 'Arabic',
        'ku' => 'Kurdish',
    ],
    'account_deletion' => [
        // Explicitly scheduled requests still run. The historical soft-deleted
        // cohort requires a separately reviewed preview and opt-in.
        'legacy_sweep_enabled' => env('ACCOUNT_DELETION_LEGACY_SWEEP_ENABLED', false),
    ],
    'verification' => [
        // The number of registrants required to verify a profile
        'min' => 1,
        // The difference between verifiers and number of verifications.
        // Ex: A user has 3 verifiers can verify 13 profile(s).
        'diff' => -10,
        // The number of verifications can be made by a user
        'max' => 25,
        // Number of allowed data updates before losing verifications
        'basic_info_updates_limit' => 2,
        'social_links_updates_limit' => 5,
        'country_updates_limit' => 2,
        // Religion changes are rate-limited per year. Polls can
        // target by `religious_affiliation`, so without a cap a
        // user could flip just-in-time to vote in audience-gated
        // polls aimed at a different group. Mirrors the
        // address/country cap of 2 per year.
        'religion_updates_limit' => 2,
    ],
    'cache' => [
        'daily_registrants' => 'daily_registrants',
        'gender' => 'gender',
        'age' => 'age',
        'hometown' => 'hometown',
        'country' => 'country',
        'ethnicity' => 'ethnicity',
        'religion' => 'religion',
    ],
    'files' => [
        'avatar' => [
            'ttl' => 10080, // 7 days
        ],
    ],
    'admin_notification_email' => env('ADMIN_NOTIFICATION_EMAIL'),
];
