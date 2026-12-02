<?php

return [
    'intro' => 'The store catalogue as JSON, for your website: products that are not hidden or retired, their prices in the default currency, options and addons. Anyone can read it, as anyone can read the store.',
    'parameters' => 'Parameters: group=<group slug>, product=<product slug>, lang=<language code> (descriptions and order links in that language).',
    'published_groups' => 'Published groups',
    'no_groups' => 'No group is published.',
    'groups' => 'Groups to publish',
    'groups_hint' => 'Group slugs, separated by commas. Empty: every group the store lists.',
    'allowed_origins' => 'Websites allowed to read it from the browser',
    'allowed_origins_hint' => 'One address per line, for example https://www.example.com, or * for any. Not needed when your site reads the feed on the server or at build time.',
    'cache_minutes' => 'Cache (minutes)',
    'cache_minutes_hint' => 'How long an answer is kept before it is built again. Price changes show after this time. 0 turns the cache off.',
];
