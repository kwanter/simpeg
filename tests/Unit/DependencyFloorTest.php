<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Pins the advisory patch floors recorded in
 * docs/review/dependency-review-monthly-pkp-2026-11-06.md.
 *
 * Assertions are floors, never exact versions, so routine lock refreshes stay
 * legal while a downgrade below a patched release fails loudly.
 */
final class DependencyFloorTest extends TestCase
{
    /**
     * Advisory patch floors for the locked PHP packages.
     */
    private const COMPOSER_FLOORS = [
        'egulias/email-validator' => '4.0.7',
        'guzzlehttp/guzzle' => '7.19.1',
        'guzzlehttp/psr7' => '2.13.4',
        'laravel/framework' => '12.77.0',
        'laravel/pint' => '1.30.7',
        'league/commonmark' => '2.12.0',
        'league/flysystem' => '3.35.3',
        'masterminds/html5' => '2.13.1',
        'nesbot/carbon' => '3.17.0',
        'nette/utils' => '4.1.7',
        'symfony/error-handler' => '7.4.27',
        'symfony/http-foundation' => '7.4.27',
        'symfony/http-kernel' => '7.4.27',
        'symfony/mailer' => '7.4.27',
        'symfony/mime' => '7.4.27',
        'symfony/psr-http-message-bridge' => '7.4.27',
        'symfony/routing' => '7.4.27',
        'symfony/yaml' => '7.4.23',
        'vlucas/phpdotenv' => '5.8.1',
    ];

    /**
     * Advisory patch floors for the locked npm packages.
     */
    private const NPM_FLOORS = [
        'axios' => '1.22.0',
        'vite' => '8.3.7',
        'sucrase' => '3.35.1',
        'postcss-selector-parser' => '6.1.6',
        'source-map-js' => '1.2.2',
        'follow-redirects' => '1.16.2',
    ];

    /**
     * Packages whose vulnerable ranges must not reappear at any depth:
     * first element is the inclusive vulnerable floor, second the fix.
     */
    private const NPM_FORBIDDEN_RANGES = [
        'glob' => ['9.0.0', '14.0.2'],
        'minimatch' => ['7.0.0', '11.0.1'],
    ];

    public function test_php_dependencies_meet_advisory_patch_floors(): void
    {
        $lock = $this->composerLock();

        foreach (self::COMPOSER_FLOORS as $package => $floor) {
            $version = isset($lock[$package]) ? ltrim($lock[$package], 'v') : null;

            $this->assertNotNull(
                $version,
                "Package {$package} is missing from composer.lock."
            );
            $this->assertFalse(
                version_compare($version, $floor, '<'),
                "Package {$package} is locked at {$version}, below the patched floor {$floor}."
            );
        }
    }

    public function test_pint_avoids_the_second_vulnerable_range(): void
    {
        $lock = $this->composerLock();

        $this->assertArrayHasKey('laravel/pint', $lock, 'Package laravel/pint is missing from composer.lock.');
        $version = ltrim($lock['laravel/pint'], 'v');

        $this->assertFalse(
            version_compare($version, '1.31.0', '>=') && version_compare($version, '1.32.2', '<'),
            "Pint {$version} is affected by GHSA-x3fj-vxgr-g763."
        );
    }

    public function test_javascript_dependencies_meet_advisory_patch_floors(): void
    {
        $lock = $this->packageLock();

        foreach (self::NPM_FLOORS as $package => $floor) {
            $version = $this->installedNpmVersion($lock, $package);

            $this->assertNotNull(
                $version,
                "Package {$package} is missing from package-lock.json."
            );
            $this->assertFalse(
                version_compare($version, $floor, '<'),
                "Package {$package} is locked at {$version}, below the patched floor {$floor}."
            );
        }
    }

    /**
     * Re-adding the backup package silently raises the PHP floor: its 9.x
     * releases require PHP ^8.3, and its 8.x releases cap the framework at
     * Laravel 11. Backups are taken by the pg_dump script documented in
     * VPS-DEPLOYMENT-GUIDE.md, so the package stays out of the lockfile.
     */
    public function test_the_unused_backup_package_stays_out_of_the_lockfile(): void
    {
        $lock = $this->composerLock();

        $this->assertArrayNotHasKey(
            'spatie/laravel-backup',
            $lock,
            'spatie/laravel-backup is locked again; it forces PHP ^8.3 and duplicates the systemd backup script.'
        );
    }

    public function test_no_copy_of_a_forbidden_npm_package_is_installed(): void
    {
        $lock = $this->packageLock();

        foreach (self::NPM_FORBIDDEN_RANGES as $package => [$vulnerableFloor, $fixed]) {
            foreach ($this->allNpmVersions($lock, $package) as $version) {
                $isVulnerable = version_compare($version, $vulnerableFloor, '>=')
                    && version_compare($version, $fixed, '<');

                $this->assertFalse(
                    $isVulnerable,
                    "Package {$package} is installed at {$version}, inside the vulnerable range."
                );
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function composerLock(): array
    {
        $raw = file_get_contents($this->projectPath('composer.lock'));
        $this->assertIsString($raw, 'composer.lock must be readable.');

        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $versions = [];

        foreach (array_merge($decoded['packages'] ?? [], $decoded['packages-dev'] ?? []) as $package) {
            $versions[$package['name']] = $package['version'];
        }

        return $versions;
    }

    /**
     * @return array<string, mixed>
     */
    private function packageLock(): array
    {
        $raw = file_get_contents($this->projectPath('package-lock.json'));
        $this->assertIsString($raw, 'package-lock.json must be readable.');

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $lock
     */
    private function installedNpmVersion(array $lock, string $package): ?string
    {
        $entry = $lock['packages']['node_modules/'.$package] ?? null;

        return is_array($entry) && isset($entry['version']) ? $entry['version'] : null;
    }

    /**
     * @param  array<string, mixed>  $lock
     * @return list<string>
     */
    private function allNpmVersions(array $lock, string $package): array
    {
        $versions = [];
        $suffix = '/node_modules/'.$package;

        foreach ($lock['packages'] ?? [] as $path => $entry) {
            if (! is_array($entry) || ! isset($entry['version'])) {
                continue;
            }

            if ($path === 'node_modules/'.$package || str_ends_with((string) $path, $suffix)) {
                $versions[] = $entry['version'];
            }
        }

        return $versions;
    }

    private function projectPath(string $file): string
    {
        return dirname(__DIR__, 2).DIRECTORY_SEPARATOR.$file;
    }
}
