<?php
// SourceBans++ (c) 2014-2026 SourceBans++ Dev Team
// Licensed under the Elastic License 2.0.
// See LICENSE.txt for the full license text and THIRD-PARTY-NOTICES.txt for attributions.

declare(strict_types=1);

namespace Sbpp\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `web/includes/` (with the Composer libraries) and `web/configs/` are
 * only read from disk by PHP. The production image denies them in its
 * Apache conf; other Apache installs rely on the shipped `.htaccess`.
 *
 * `web/tests/e2e/specs/flows/internal-directory-access.spec.ts` drives
 * the same contract over HTTP.
 */
final class InternalDirectoryAccessTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function internalDirectories(): iterable
    {
        yield 'includes' => ['includes'];
        yield 'configs' => ['configs'];
    }

    #[DataProvider('internalDirectories')]
    public function testHtaccessDeniesAllRequests(string $directory): void
    {
        $path = ROOT . $directory . '/.htaccess';
        $this->assertFileExists($path, "web/{$directory}/.htaccess must ship so Apache installs block /{$directory}/.");

        $this->assertMatchesRegularExpression(
            '/^\s*Require\s+all\s+denied\s*$/mi',
            (string) file_get_contents($path),
        );
    }

    #[DataProvider('internalDirectories')]
    public function testProductionApacheConfDeniesDirectory(string $directory): void
    {
        $path = ROOT . '../docker/apache/sbpp-prod.conf';
        $this->assertMatchesRegularExpression(
            '#<DirectoryMatch\s+"\^\$\{APACHE_DOCUMENT_ROOT\}/\([a-z|]*\b' . $directory . '\b[a-z|]*\)\(/\|\$\)">\s*Require\s+all\s+denied\s*</DirectoryMatch>#',
            (string) file_get_contents($path),
            "sbpp-prod.conf must deny direct access to {$directory}/.",
        );
    }
}
