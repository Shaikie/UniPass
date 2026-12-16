<?php

return [
    'page_paths' => [resource_path('js/pages')],
    'page_extensions' => ['tsx'],
    'testing' => [
        'ensure_pages_exist' => true,
        'page_paths' => [resource_path('js/pages')],
        'page_extensions' => ['tsx'],
    ],
    'history' => ['encrypt' => true],
];
