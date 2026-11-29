<?php
// SourceBans++ (c) 2014-2026 SourceBans++ Dev Team
// Licensed under the Elastic License 2.0.
// See LICENSE.txt for the full license text and THIRD-PARTY-NOTICES.txt for attributions.

declare(strict_types=1);

namespace Sbpp\Tests\Integration;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Sbpp\Tests\ApiTestCase;
use Sbpp\Tests\Fixture;
use Smarty\Smarty;

/**
 * System log advanced search (`?p=admin&c=settings&section=logs`
 * with `advType` / `advSearch`).
 *
 * Two bugs pinned here:
 *
 *   1. `advType=message` built `l.message LIKE :value OR l.title LIKE :value`
 *      with a single bind(). Under native prepares
 *      (`PDO::ATTR_EMULATE_PREPARES => false`) that raises
 *      `SQLSTATE[HY093] Invalid parameter number` and the page renders
 *      blank. The title side now binds its own `:valueOther`.
 *   2. The search form (`box_admin_log_search.tpl`) was not included by
 *      `page_admin_settings_logs.tpl` since the #1160 cutover, so the
 *      filters were only reachable through a hand-built URL.
 */
final class LogSearchTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $pdo  = Fixture::rawPdo();
        $stmt = $pdo->prepare(sprintf(
            'INSERT INTO `%s_log` (`type`, `title`, `message`, `function`, `query`, `aid`, `host`, `created`)
             VALUES (?, ?, ?, \'\', \'\', ?, \'127.0.0.1\', ?)',
            DB_PREFIX
        ));
        $now = time();
        $stmt->execute(['m', 'Block edited', 'Block for (STEAM_0:0:80923393) has been updated.', Fixture::adminAid(), $now - 30]);
        $stmt->execute(['m', 'Ban Added', 'Ban against (STEAM_0:1:1234) has been added.', 0, $now - 20]);
        $stmt->execute(['w', 'Hacking Attempt', 'Somebody tried something.', 0, $now - 10]);
        unset($_GET['advType'], $_GET['advSearch']);
    }

    protected function tearDown(): void
    {
        unset($_GET['advType'], $_GET['advSearch']);
        parent::tearDown();
    }

    /**
     * @return list<string>
     */
    private function search(string $type, string $value): array
    {
        $_GET['advType']   = $type;
        $_GET['advSearch'] = $value;
        $rows = \Log::getAll(0, 50);
        $this->assertSame(count($rows), (int) \Log::getCount(), 'getCount() must agree with getAll()');
        return array_map(static fn (array $r): string => (string) $r['title'], $rows);
    }

    public function testMessageSearchMatchesTheMessageColumn(): void
    {
        $this->assertSame(['Block edited'], $this->search('message', '80923393'));
    }

    public function testMessageSearchMatchesTheTitleColumn(): void
    {
        $this->assertSame(['Hacking Attempt'], $this->search('message', 'Hacking'));
    }

    public function testMessageSearchWithNoMatchReturnsNothing(): void
    {
        $this->assertSame([], $this->search('message', 'no-such-entry'));
    }

    public function testAdminSearchFiltersByAid(): void
    {
        $this->assertSame(['Block edited'], $this->search('admin', (string) Fixture::adminAid()));
    }

    public function testTypeSearchFiltersBySeverity(): void
    {
        $this->assertSame(['Hacking Attempt'], $this->search('type', 'w'));
    }

    public function testDateSearchCoversTheRequestedRange(): void
    {
        $titles = $this->search('date', date('d,m,Y') . ',00,00,23,59');
        sort($titles);
        $this->assertSame(['Ban Added', 'Block edited', 'Hacking Attempt'], $titles);
    }

    /**
     * End to end: the System Log page with a message filter renders
     * (no HY093), shows the matching row only, and ships the search
     * form inside an open disclosure. Separate process because
     * admin.settings.php declares top-level helpers.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLogsPageRendersAMessageSearch(): void
    {
        $this->loginAsAdmin();
        $_GET['p']         = 'admin';
        $_GET['c']         = 'settings';
        $_GET['section']   = 'logs';
        $_GET['advType']   = 'message';
        $_GET['advSearch'] = '80923393';

        require_once INCLUDES_PATH . '/SmartyCustomFunctions.php';
        $compileDir = sys_get_temp_dir() . '/sbpp-test-smarty-' . getmypid();
        if (!is_dir($compileDir)) {
            mkdir($compileDir, 0o775, true);
        }
        $theme = new Smarty();
        $theme->setUseSubDirs(false);
        $theme->setCompileId('default');
        $theme->setCaching(Smarty::CACHING_OFF);
        $theme->setForceCompile(true);
        $theme->setTemplateDir(SB_THEMES . SB_THEME);
        $theme->setCompileDir($compileDir);
        $theme->setCacheDir($compileDir);
        $theme->setEscapeHtml(true);
        $theme->registerPlugin(Smarty::PLUGIN_FUNCTION, 'load_template', 'smarty_function_load_template');
        $theme->registerPlugin(Smarty::PLUGIN_FUNCTION, 'csrf_field',    'smarty_function_csrf_field');
        $theme->registerPlugin(Smarty::PLUGIN_BLOCK,    'has_access',    'smarty_block_has_access');
        $theme->registerPlugin('modifier', 'smarty_stripslashes',     'smarty_stripslashes');
        $theme->registerPlugin('modifier', 'smarty_htmlspecialchars', 'smarty_htmlspecialchars');
        $GLOBALS['theme'] = $theme;

        ob_start();
        try {
            (function (): void {
                global $userbank, $theme;
                $userbank = $GLOBALS['userbank'];
                $theme    = $GLOBALS['theme'];
                require ROOT . 'pages/admin.settings.php';
            })();
        } finally {
            $html = (string) ob_get_clean();
        }

        $this->assertStringContainsString('data-testid="search-log-form"', $html);
        $this->assertMatchesRegularExpression('/<details\b[^>]*data-testid="logs-advsearch-disclosure"[^>]*\bopen\b/', $html);
        $this->assertStringContainsString('data-testid="logs-advsearch-active"', $html);
        $this->assertSame(2, substr_count($html, 'Block edited'), 'desktop row + mobile card');
        $this->assertStringNotContainsString('Ban Added', $html);
        $this->assertStringNotContainsString('Hacking Attempt', $html);
    }

    public function testLogsPageIncludesTheSearchForm(): void
    {
        $template = file_get_contents(ROOT . 'themes/default/page_admin_settings_logs.tpl');
        $this->assertIsString($template);
        $this->assertStringContainsString('{load_template file="admin.log.search"}', $template);
        $this->assertStringContainsString('data-testid="logs-advsearch-disclosure"', $template);
    }
}
