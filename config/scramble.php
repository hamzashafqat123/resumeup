<?php

// The package fills in every setting that is not listed here.
return [
    'info' => [
        'version' => '1.0.0',
        'description' => 'Uploads follow the [tus 1.0 protocol](https://tus.io/protocols/resumable-upload), which works with headers. Use a tus client for them. Errors are application/problem+json documents.',
    ],
    'ui' => ['title' => 'ResumeUp API'],
    'dev_tools' => ['enabled' => false],
    'middleware' => [],
];
