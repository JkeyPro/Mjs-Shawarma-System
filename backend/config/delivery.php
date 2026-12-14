<?php

return [
    // Administrative polygons only; these are approximate and not legal
    // cadastral boundaries.
    'tagum_barangay_boundary_file' => base_path('resources/geography/tagum_barangay_boundaries.geojson'),

    'tagum_barangay_boundary_metadata' => [
        'snapshot' => '2026-3q',
        'built_at' => '2026-11-07',
        'source_release' => 'faeldon/philippines-psgc-shapefiles:v1.0.1',
        'source_url' => 'https://github.com/faeldon/philippines-json-maps',
        'official_lineage_url' => 'https://portal.georisk.gov.ph/arcgis/rest/services/PSA/Barangay/MapServer/4',
        'underlying_license' => 'CC BY-IGO; credit NAMRIA and PSA through OCHA COD-AB',
        'repository_license' => 'MIT',
        'resolution' => 'medium; 1% simplification of source vertices',
        'validation_note' => 'Indicative administrative boundaries; not legal cadastral boundaries.',
    ],

    'tagum_city_bounds' => [
        'min_latitude' => 7.30,
        'max_latitude' => 7.62,
        'min_longitude' => 125.68,
        'max_longitude' => 125.98,
    ],
    /*
    | Representative points are barangay-level approximations, never exact
    | customer locations. Values are the published Tagum barangay coordinates
    | from PhilAtlas barangay profiles, keyed by the PSA 10-digit PSGC code.
    |
    | Source: https://www.philatlas.com/mindanao/r11/davao-del-norte/tagum.html
    | Individual barangay profile pages provide the points used below.
    */
    'tagum_barangay_coordinates' => [
        '1102319001' => ['latitude' => 7.4250, 'longitude' => 125.8275], // Apokon
        '1102319003' => ['latitude' => 7.3792, 'longitude' => 125.7548], // Bincungan
        '1102319004' => ['latitude' => 7.3548, 'longitude' => 125.7559], // Busaon
        '1102319005' => ['latitude' => 7.4084, 'longitude' => 125.7788], // Canocotan
        '1102319006' => ['latitude' => 7.4907, 'longitude' => 125.7936], // Cuambogan
        '1102319007' => ['latitude' => 7.4765, 'longitude' => 125.8054], // La Filipina
        '1102319008' => ['latitude' => 7.3484, 'longitude' => 125.7756], // Liboganon
        '1102319009' => ['latitude' => 7.3832, 'longitude' => 125.8084], // Madaum
        '1102319010' => ['latitude' => 7.4725, 'longitude' => 125.8403], // Magdum
        '1102319011' => ['latitude' => 7.4602, 'longitude' => 125.7849], // Mankilam
        '1102319012' => ['latitude' => 7.4908, 'longitude' => 125.8527], // New Balamban
        '1102319013' => ['latitude' => 7.5000, 'longitude' => 125.8163], // Nueva Fuerza
        '1102319014' => ['latitude' => 7.4804, 'longitude' => 125.7516], // Pagsabangan
        '1102319015' => ['latitude' => 7.4824, 'longitude' => 125.8752], // Pandapan
        '1102319016' => ['latitude' => 7.4487, 'longitude' => 125.8056], // Magugpo Poblacion
        '1102319018' => ['latitude' => 7.4923, 'longitude' => 125.8261], // San Agustin
        '1102319019' => ['latitude' => 7.3930, 'longitude' => 125.7870], // San Isidro
        '1102319020' => ['latitude' => 7.4435, 'longitude' => 125.7747], // San Miguel
        '1102319022' => ['latitude' => 7.4350, 'longitude' => 125.8001], // Visayan Village
        '1102319023' => ['latitude' => 7.4496, 'longitude' => 125.8153], // Magugpo East
        '1102319024' => ['latitude' => 7.4595, 'longitude' => 125.8149], // Magugpo North
        '1102319025' => ['latitude' => 7.4474, 'longitude' => 125.7958], // Magugpo South
        '1102319026' => ['latitude' => 7.4570, 'longitude' => 125.8026], // Magugpo West
    ],
];
