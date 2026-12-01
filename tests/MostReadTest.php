<?php

/**
 * @file plugins/blocks/mostRead/tests/MostReadTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class MostReadTest
 *
 * @brief Settings limits, stored titles, the cost of rendering the block and the lists made again
 *        by one process only.
 */

namespace APP\plugins\blocks\mostRead\tests;

use APP\plugins\blocks\mostRead\MostReadBlockPlugin;
use APP\plugins\blocks\mostRead\MostReadSettingsForm;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\tests\PKPTestCase;

#[CoversClass(MostReadBlockPlugin::class)]
#[CoversClass(MostReadSettingsForm::class)]
class MostReadTest extends PKPTestCase
{
    public function testSettingsFallBackToTheirDefaultsAndLimits(): void
    {
        $this->assertSame(7, MostReadBlockPlugin::boundedInt(null, 7, 3650));
        $this->assertSame(7, MostReadBlockPlugin::boundedInt('abc', 7, 3650), 'A non-number must not become "all time".');
        $this->assertSame(7, MostReadBlockPlugin::boundedInt('-3', 7, 3650));
        $this->assertSame(30, MostReadBlockPlugin::boundedInt(' 30 ', 7, 3650));
        $this->assertSame(50, MostReadBlockPlugin::boundedInt('100000', 5, 50), 'The article count is capped.');
    }

    public function testTheFormAcceptsOnlyWholeNumbersWithinTheLimits(): void
    {
        $this->assertTrue(MostReadSettingsForm::isWholeNumberWithin('7', MostReadBlockPlugin::MAX_DAYS));
        $this->assertTrue(MostReadSettingsForm::isWholeNumberWithin('50', MostReadBlockPlugin::MAX_COUNT));
        $this->assertFalse(MostReadSettingsForm::isWholeNumberWithin('51', MostReadBlockPlugin::MAX_COUNT));
        $this->assertFalse(MostReadSettingsForm::isWholeNumberWithin('0', MostReadBlockPlugin::MAX_COUNT));
        $this->assertFalse(MostReadSettingsForm::isWholeNumberWithin('1.5', MostReadBlockPlugin::MAX_DAYS));
        $this->assertFalse(MostReadSettingsForm::isWholeNumberWithin('seven', MostReadBlockPlugin::MAX_DAYS));
    }

    public function testStoredTitlesAreReadSafely(): void
    {
        $this->assertSame(['en' => 'Most read', 'pt_BR' => 'Mais lidos'], MostReadBlockPlugin::decodeTitles('{"en":" Most read ","pt_BR":"Mais lidos","es":""}'));
        $this->assertSame([], MostReadBlockPlugin::decodeTitles(null));
        $this->assertSame([], MostReadBlockPlugin::decodeTitles('not json'));
    }

    public function testTitlesJoinedByNoBreakSpacesCanWrap(): void
    {
        $nbsp = "\u{00A0}";
        $this->assertSame(
            'Periodização nutricional e <em>modulação</em> metabólica: estratégias',
            MostReadBlockPlugin::readableTitle("Periodização{$nbsp}nutricional&nbsp;e&#160;<em>modulação</em>\nmetabólica:{$nbsp}{$nbsp}estratégias ")
        );
        $this->assertSame('Hipertrofia Muscular', MostReadBlockPlugin::readableTitle('Hipertrofia Muscular'));
        $template = (string) file_get_contents(dirname(__DIR__) . '/templates/block.tpl');
        $this->assertStringContainsString('overflow-wrap: anywhere', $template);
    }

    public function testTheListIsCachedPerJournalAndLanguage(): void
    {
        $plugin = new MostReadBlockPlugin();
        $this->assertSame('plugins.blocks.mostRead.1.pt_BR', $plugin->getCacheKey(1, 'pt_BR'));
        $this->assertTrue($plugin->getCacheKey(1, 'en') !== $plugin->getCacheKey(1, 'pt_BR'));
    }

    public function testAStoredListIsReadWithTheTimeItWasMade(): void
    {
        $this->assertSame([null, 0], MostReadBlockPlugin::readEntry(null));
        $this->assertSame([[['bestId' => 1]], 0], MostReadBlockPlugin::readEntry([['bestId' => 1]]), 'A list of an earlier version is old.');
        $this->assertSame([[], 123], MostReadBlockPlugin::readEntry(['madeAt' => 123, 'items' => []]));
    }

    public function testOnlyOneProcessMakesAnExpiredListAgainAndTheOthersShowTheOldOne(): void
    {
        $plugin = new class () extends MostReadBlockPlugin {
            public int $queries = 0;

            public function loadMostRead(int $contextId, string $locale): array
            {
                $this->queries++;
                return [['bestId' => 'new', 'metric' => 2, 'title' => 'New']];
            }
        };
        $key = $plugin->getCacheKey(999999, 'en');
        $old = [['bestId' => 'old', 'metric' => 1, 'title' => 'Old']];
        try {
            // Current: nothing is made.
            Cache::put($key, ['madeAt' => time(), 'items' => $old], 60);
            $this->assertSame($old, $plugin->cachedList(999999, 'en'));
            $this->assertSame(0, $plugin->queries);

            // Expired while another process holds the lock: the old list, no query.
            Cache::put($key, ['madeAt' => time() - MostReadBlockPlugin::CACHE_TTL - 1, 'items' => $old], 60);
            $lock = Cache::lock($key . '.lock', 60);
            $this->assertTrue($lock->get());
            $this->assertSame($old, $plugin->cachedList(999999, 'en'));
            $this->assertSame(0, $plugin->queries);
            $lock->release();

            // Expired and free: one query, the new list stored with its time.
            $this->assertSame('new', $plugin->cachedList(999999, 'en')[0]['bestId']);
            $this->assertSame(1, $plugin->queries);
            [$items, $madeAt] = MostReadBlockPlugin::readEntry(Cache::get($key));
            $this->assertSame('new', $items[0]['bestId']);
            $this->assertGreaterThan(time() - 5, $madeAt);
            $this->assertSame('new', $plugin->cachedList(999999, 'en')[0]['bestId']);
            $this->assertSame(1, $plugin->queries, 'The new list is current.');
        } finally {
            Cache::forget($key);
            Cache::lock($key . '.lock')->forceRelease();
        }
    }

    public function testRenderingTheBlockDoesNotQueryEachArticle(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__) . '/MostReadBlockPlugin.php');
        $start = strpos($source, 'public function getContents(');
        $end = strpos($source, 'public static function decodeTitles(');
        $this->assertStringNotContainsString('Repo::', substr($source, $start, $end - $start));
    }

    public function testTheBlockEscapesWhatTheManagerTypes(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__) . '/templates/block.tpl');
        $this->assertStringContainsString('{$blockTitle|escape}', $template);
        $this->assertStringContainsString('{$submission.url|escape}', $template);
        // Titles carry HTML in 3.5 (italics, sub/superscript): only the safe part is printed.
        $this->assertStringContainsString('{$submission.title|strip_unsafe_html}', $template);
    }

    public function testTheSiteLevelHasNoSettingsToOpen(): void
    {
        $request = new class () {
            public function getContext()
            {
                return null;
            }

            public function getUserVar($name)
            {
                return $name === 'verb' ? 'settings' : null;
            }

            public function getRouter()
            {
                throw new \RuntimeException('The site level must not build a settings URL.');
            }
        };
        $plugin = new class () extends MostReadBlockPlugin {
            public function getEnabled($contextId = null)
            {
                return true;
            }
        };

        $this->assertSame([], array_filter($plugin->getActions($request, []), fn ($action) => $action->getId() === 'settings'));
        $this->expectExceptionMessage('Unhandled management action!');
        $plugin->manage([], $request);
    }

    public function testTheLinkGoesToTheReaderPageOfEachApplication(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__) . '/MostReadBlockPlugin.php');
        // OJS opens the article; OMP opens the monograph in the catalogue.
        $this->assertStringContainsString("Application::get()->getName() === 'omp'", $source);
        $this->assertStringContainsString("'catalog', 'book'", $source);
        $this->assertStringContainsString("'article', 'view'", $source);
    }
}
