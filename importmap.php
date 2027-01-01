<?php

/**
 * Returns the importmap for this application.
 *
 * - "path" is a path inside the asset mapper system. Use the
 *     "debug:asset-map" command to see the full list of paths.
 *
 * - "entrypoint" (JavaScript only) set to true for any module that will
 *     be used as an "entrypoint" (and passed to the importmap() Twig function).
 *
 * The "importmap:require" command can be used to add new entries to this file.
 *
 * @return array<string, array{    // Import name as key, description of the imported file as value
 *     path: string,               // Logical, relative or absolute path to the file
 *     type?: 'js'|'css'|'json',   // Type of the file, defaults to 'js'
 *     entrypoint?: bool,          // Whether the file is an entrypoint, for 'js' only
 * }|array{
 *     version: string,            // Version of the remote package
 *     package_specifier?: string, // Remote "package-name/path" specifier, defaults to the import name
 *     type?: 'js'|'css'|'json',
 *     entrypoint?: bool,
 * }>
 */
return [
    'app' => ['path' => './assets/app.js', 'entrypoint' => true],
    '@hotwired/stimulus' => ['version' => '3.2.2'],
    '@symfony/stimulus-bundle' => ['path' => './vendor/symfony/stimulus-bundle/assets/dist/loader.js'],
    '@hotwired/turbo' => ['version' => '8.0.23'],
    'flatpickr' => ['version' => '4.6.13'],
    'flatpickr/dist/flatpickr.min.css' => ['version' => '4.6.13', 'type' => 'css'],
    'flatpickr/dist/l10n/it.js' => ['version' => '4.6.13'],
    'flatpickr/dist/l10n/fr.js' => ['version' => '4.6.13'],
    'flatpickr/dist/l10n/es.js' => ['version' => '4.6.13'],
    'flatpickr/dist/l10n/de.js' => ['version' => '4.6.13'],
    'tom-select' => ['version' => '2.6.2'],
    '@orchidjs/sifter' => ['version' => '1.1.0'],
    '@orchidjs/unicode-variants' => ['version' => '1.1.2'],
    'tom-select/dist/css/tom-select.default.min.css' => ['version' => '2.6.2', 'type' => 'css'],
    'tom-select/dist/css/tom-select.default.css' => ['version' => '2.6.2', 'type' => 'css'],
    'tom-select/dist/css/tom-select.bootstrap4.css' => ['version' => '2.6.2', 'type' => 'css'],
    'tom-select/dist/css/tom-select.bootstrap5.css' => ['version' => '2.6.2', 'type' => 'css'],
    '@symfony/ux-live-component' => ['path' => './vendor/symfony/ux-live-component/assets/dist/live_controller.js'],
    'codemirror' => ['version' => '6.0.2'],
    '@codemirror/lang-yaml' => ['version' => '6.1.3'],
    '@codemirror/view' => ['version' => '6.44.3'],
    '@codemirror/state' => ['version' => '6.7.6'],
    '@codemirror/language' => ['version' => '6.13.1'],
    '@codemirror/commands' => ['version' => '6.11.2'],
    '@lezer/highlight' => ['version' => '1.2.5'],
    'yaml' => ['version' => '2.9.1'],
    '@codemirror/search' => ['version' => '6.5.11'],
    '@codemirror/autocomplete' => ['version' => '6.18.6'],
    '@codemirror/lint' => ['version' => '6.8.5'],
    '@lezer/yaml' => ['version' => '1.0.4'],
    '@lezer/common' => ['version' => '1.5.3'],
    '@lezer/lr' => ['version' => '1.4.8'],
    'style-mod' => ['version' => '4.1.4'],
    'w3c-keyname' => ['version' => '2.2.8'],
    'crelt' => ['version' => '1.0.7'],
    '@marijn/find-cluster-break' => ['version' => '1.0.4'],
    '@codemirror/streamparser' => ['version' => '6.0.0'],
    'chart.js' => ['version' => '4.6.4'],
    '@kurkle/color' => ['version' => '0.6.6'],
    '@simplewebauthn/browser' => ['version' => '14.2.0'],
];
