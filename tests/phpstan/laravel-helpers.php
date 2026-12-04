<?php

// Signatures of the laravel/framework helpers the package calls. The package depends on illuminate/console and
// illuminate/support only, and these live in illuminate/foundation, which a Laravel app always has. PHPStan reads
// this file through scanFiles and never runs it.

/**
 * @template TClass of object
 *
 * @param  string|class-string<TClass>|null  $abstract
 * @return ($abstract is class-string<TClass> ? TClass : ($abstract is null ? \Illuminate\Contracts\Foundation\Application : mixed))
 */
function app($abstract = null, array $parameters = []) {}

/**
 * @param  array<string, mixed>|string|null  $key
 * @return ($key is null ? \Illuminate\Contracts\Config\Repository : ($key is string ? mixed : null))
 */
function config($key = null, $default = null) {}

function base_path(string $path = ''): string {}

function config_path(string $path = ''): string {}

function storage_path(string $path = ''): string {}
