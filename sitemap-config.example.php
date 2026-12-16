<?php
/**
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copy as sitemap-config.php into the directory ABOVE the Joomla web root.
 * Never commit your site-specific configuration or Joomla configuration.php.
 */
return [
    // HTTPS origin only: no trailing path, explicit port or query.
    'base_url' => 'https://example.org',

    // Set false for Joomla installations without ZOO.
    'zoo_enabled' => true,

    // Include selected ZOO content types. Set [] for menu-linked items only,
    // or null for all published types. Published categories are included separately.
    'zoo_types' => ['article', 'author', 'recipe'],

    // Prefer this menu type when multiple menus reference one content item.
    'preferred_menu' => 'mainmenu',

    // Official XSD downloaded from sitemaps.org; keep outside the public root.
    'schema_path' => __DIR__ . '/sitemap.xsd',

    // Delay between sequential HTTP checks to reduce server load (100–5000 ms).
    'http_delay_ms' => 150,
];
