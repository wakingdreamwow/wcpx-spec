<?php
/**
 * FCMS module manifest for WCPX.
 * Copy to application/modules/wcpx/manifest.php on install.
 */
return [
    'name'        => 'WCPX Character Portability',
    'slug'        => 'wcpx',
    'version'     => '0.1.0',
    'author'      => 'Wakingdream',
    'url'         => 'https://github.com/wakingdreamwow/wcpx-spec',
    'description' => 'Player-facing UI for exporting and importing characters '
                   . 'via the WCPX-1.0 format. Requires mod-character-portability '
                   . 'on the worldserver.',
    'sql'         => 'install/install.sql',
    'requires'    => [
        'fusion' => '>=9.5',
        'php'    => '>=7.4',
    ],
];
