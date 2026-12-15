<?php
declare(strict_types=1);

return [
    'name' => 'EcoLot LK',
    'environment' => getenv('APP_ENV') ?: 'local',
    'debug' => filter_var(getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOL),

    'base_path' => getenv('APP_BASE_PATH') !== false ? getenv('APP_BASE_PATH') : '/EcoLot-LK/public',

        // Google Maps key for the registration map. Set the GOOGLE_MAPS_API_KEY
    // environment variable, or replace the placeholder below. Never commit
    // a real key to Git.
    'google_maps_api_key' => getenv('GOOGLE_MAPS_API_KEY') ?: 'AIzaSyC6ftf5Q_of-6h9ItalMvNYZ7dArLaS-b0',

    'roles' => [
        'admin' => [
            'route_prefix' => '/admin',
            'controller' => 'AdminController',
        ],
        'municipal_officer' => [
            'route_prefix' => '/officer',
            'controller' => 'MunicipalOfficerController',
        ],
        'collector' => [
            'route_prefix' => '/collector',
            'controller' => 'CollectorController',
        ],
        'recycler' => [
            'route_prefix' => '/recycler',
            'controller' => 'RecyclerController',
        ],
        'public_user' => [
            'route_prefix' => '/user',
            'controller' => 'PublicUserController',
        ],
    ],
];
