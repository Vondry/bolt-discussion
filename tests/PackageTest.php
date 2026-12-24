<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests;

use Composer\Semver\Semver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * What the Composer package promises to the sites that install it.
 */
class PackageTest extends TestCase
{
    public function testTwigVersionsWithKnownAdvisoriesAreNotAllowed(): void
    {
        $require = $this->composerJson()['require'] ?? null;
        self::assertIsArray($require);
        $twig = $require['twig/twig'] ?? null;
        self::assertIsString($twig);

        // CVE-2026-156285 to CVE-2026-156288, fixed in 3.32.1.
        self::assertFalse(Semver::satisfies('3.32.0', $twig));
        self::assertTrue(Semver::satisfies('3.32.1', $twig));
    }

    public function testInstallationStepsNeedOnlyFilesOfThePackage(): void
    {
        $readme = (string) file_get_contents(\dirname(__DIR__) . '/README.md');
        self::assertSame(1, preg_match('/^## Requirements$(.*?)^## Upgrading$/ms', $readme, $match));

        // package.json and assets/ are left out of the package (.gitattributes).
        self::assertDoesNotMatchRegularExpression('/npm|\bNode\b/', $match[1]);
    }

    public function testDocumentedSettingsAreTheOnesOfTheConfigFile(): void
    {
        $root = \dirname(__DIR__);
        $config = Yaml::parseFile($root . '/config/config.yaml');
        self::assertIsArray($config);
        $readme = (string) file_get_contents($root . '/README.md');
        self::assertSame(1, preg_match('/^## Configuration$(.*?)^## /ms', $readme, $section));
        self::assertGreaterThan(0, preg_match_all('/^\| `([a-z_]+)`/m', $section[1], $match));

        self::assertEqualsCanonicalizing(array_keys($config), $match[1]);
    }

    /**
     * @return array<mixed>
     */
    private function composerJson(): array
    {
        $composer = json_decode((string) file_get_contents(\dirname(__DIR__) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);

        return $composer;
    }
}
