<?php

return [

    'url' => env('BAMBOO_URL'),

    'token' => env('BAMBOO_TOKEN'),

    'timeout' => env('BAMBOO_TIMEOUT', 20),

    // The first step of a two-step form is sent while the visitor waits, so this is a
    // budget for how long a page may hang on the CRM before giving up on the second step.
    'first_step_timeout' => env('BAMBOO_FIRST_STEP_TIMEOUT', 4),

    'date_format' => 'j F Y',

    // Where the follow-up page lives on this site. The CRM is told the same path, as the
    // organization's follow_up_base_url, and builds its links from it.
    'follow_up_path' => env('BAMBOO_FOLLOW_UP_PATH', 'follow-up'),

    // The page renders inside the site's own layout, so it carries the header, the footer
    // and everything else a page of the site carries. Publish the templates to restyle
    // them: they land in resources/views, where a site's Tailwind can also see them.
    'follow_up_layout' => 'layout',

    'follow_up_views' => 'bamboo-connector::follow-up',

    // Where the appointment page lives on this site. The CRM appends /<id>/<token> to the
    // organization's site address and this path, so the two have to agree.
    'appointment_path' => env('BAMBOO_APPOINTMENT_PATH', 'appointment'),

    'appointment_layout' => 'layout',

    'appointment_views' => 'bamboo-connector::appointment',

    'organization_field' => 'target_organization',

    'organization_id_field' => 'crm_id',

    'max_file_size' => 20480,

    'allowed_extensions' => [
        'pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif',
        'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'rtf', 'zip',
    ],

    'image_max_dimension' => 2400,

    'image_quality' => 88,

];
