<?php

/**
 * @file plugins/blocks/mostRead/MostReadBlockPlugin.php
 *
 * Copyright (c) 2014-2024 Simon Fraser University
 * Copyright (c) 2003-2024 John Willinsky
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class MostReadBlockPlugin
 *
 * @ingroup plugins_blocks_mostRead
 *
 * @brief Class for "Most Read" block plugin
 */

namespace APP\plugins\blocks\mostRead;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\blocks\mostRead\classes\tasks\RefreshLists;
use Illuminate\Support\Facades\Cache;
use PKP\core\JSONMessage;
use PKP\facades\Locale;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\plugins\BlockPlugin;
use PKP\plugins\interfaces\HasTaskScheduler;
use PKP\scheduledTask\PKPScheduler;
use PKP\submission\PKPSubmission;

class MostReadBlockPlugin extends BlockPlugin implements HasTaskScheduler
{
    /** Seconds a list is current (1 day); the scheduled task makes it again before that. */
    public const CACHE_TTL = 60 * 60 * 24;

    /** Seconds a list is kept to be shown while one process makes the new one (30 days). */
    public const KEEP = 60 * 60 * 24 * 30;

    /** Seconds the lock of one list holds at most (a process that died lets go after this). */
    public const LOCK_SECONDS = 600;

    /** Defaults and limits of the settings. */
    public const DEFAULT_DAYS = 7;
    public const MAX_DAYS = 3650;
    public const DEFAULT_COUNT = 5;
    public const MAX_COUNT = 50;

    /**
     * The lists are made again once a day by the scheduler, outside the readers' requests.
     */
    public function registerSchedules(PKPScheduler $scheduler): void
    {
        $scheduler
            ->addSchedule(new RefreshLists([]))
            ->dailyAt('04:30')
            ->name(RefreshLists::class)
            ->withoutOverlapping();
    }

    /**
     * Install default settings on journal creation.
     */
    public function getContextSpecificPluginSettingsFile(): string
    {
        return $this->getPluginPath() . '/settings.xml';
    }

    /**
     * Name shown in the plugins list.
     */
    public function getDisplayName(): string
    {
        return __('plugins.blocks.mostRead.displayName');
    }

    /**
     * Description shown in the plugins list.
     */
    public function getDescription(): string
    {
        return __('plugins.blocks.mostRead.description');
    }

    /**
     * Add the settings action to the plugin entry in the plugins list.
     */
    public function getActions($request, $actionArgs): array
    {
        // The settings belong to a journal; there is nothing to configure site-wide.
        if (!$request->getContext()) {
            return parent::getActions($request, $actionArgs);
        }
        $router = $request->getRouter();
        return array_merge(
            $this->getEnabled() ? [
                new LinkAction(
                    'settings',
                    new AjaxModal(
                        $router->url($request, null, null, 'manage', null, array_merge($actionArgs, ['verb' => 'settings'])),
                        $this->getDisplayName()
                    ),
                    __('manager.plugins.settings'),
                    null
                ),
            ] : [],
            parent::getActions($request, $actionArgs)
        );
    }

    /**
     * Show and save the settings form.
     */
    public function manage($args, $request): JSONMessage
    {
        $context = $request->getContext();
        if ($request->getUserVar('verb') !== 'settings' || !$context) {
            return parent::manage($args, $request);
        }

        $form = new MostReadSettingsForm($this, $context->getId());
        if ($request->getUserVar('save')) {
            $form->readInputData();
            if ($form->validate()) {
                $form->execute();
                return new JSONMessage(true);
            }
        } else {
            $form->initData();
        }

        return new JSONMessage(true, $form->fetch($request));
    }

    /**
     * Render the block for the journal of the request.
     *
     * The list is cached per journal and language as it is rendered - title,
     * best id and count - so a page view costs one cache read, not one query per
     * article.
     *
     * @param null|mixed $request
     */
    public function getContents($templateMgr, $request = null): string
    {
        $request ??= Application::get()->getRequest();
        $context = $request->getContext();
        if (!$context) {
            return '';
        }

        $contextId = (int) $context->getId();
        $locale = Locale::getLocale();

        $items = $this->cachedList($contextId, $locale);

        $mostRead = [];
        foreach ($items as $item) {
            $mostRead[] = [
                'url' => $this->submissionUrl($request, $context, $item['bestId']),
                'metric' => $item['metric'],
                'title' => self::readableTitle($item['title']),
            ];
        }

        $titles = self::decodeTitles($this->getSetting($contextId, 'mostReadBlockTitle'));
        $templateMgr->assign([
            'blockTitle' => $titles[$locale] ?? '',
            'mostRead' => $mostRead,
        ]);

        return parent::getContents($templateMgr, $request);
    }

    /**
     * The reader's page of a published submission: OJS opens the article, OMP the
     * monograph in the catalogue.
     */
    protected function submissionUrl($request, $context, string $bestId): string
    {
        return Application::get()->getName() === 'omp'
            ? $request->url($context->getPath(), 'catalog', 'book', [$bestId])
            : $request->url($context->getPath(), 'article', 'view', [$bestId]);
    }

    /**
     * The block titles per locale, from the stored JSON.
     *
     * @return array<string, string>
     */
    public static function decodeTitles($stored): array
    {
        $titles = json_decode((string) $stored, true);

        return is_array($titles) ? array_filter(array_map(fn ($title) => is_string($title) ? trim($title) : '', $titles), 'strlen') : [];
    }

    /**
     * A setting read as a whole number within its limits, or its default.
     */
    public static function boundedInt($value, int $default, int $max): int
    {
        return ctype_digit(trim((string) $value)) && (int) $value >= 1 ? min((int) $value, $max) : $default;
    }

    /**
     * A title that wraps in a narrow sidebar. Titles pasted from a word processor often join their
     * words with no-break spaces (U+00A0 or the &nbsp; entity), which turns the whole title into one
     * word that cannot wrap and runs out of the block. Those spaces and line breaks become plain
     * spaces; the rest of the HTML (italics, sub/superscript) is kept.
     */
    public static function readableTitle(string $title): string
    {
        $title = str_ireplace(['&nbsp;', '&#160;', '&#xa0;'], ' ', $title);
        $title = preg_replace('/[\s\x{00A0}\x{2007}\x{202F}]+/u', ' ', $title) ?? $title;

        return trim($title);
    }

    /**
     * The list of a journal in a language, as stored, made again by one process only when it is
     * older than a day: the others go on showing the list they have (no herd of identical queries
     * when a list expires on a busy journal). Only the very first list of a journal is waited for,
     * by one request; the scheduled task normally makes them before they expire.
     *
     * @return array<int, array{bestId: string|int, metric: int, title: string}>
     */
    public function cachedList(int $contextId, string $locale): array
    {
        [$items, $madeAt] = self::readEntry(Cache::get($this->getCacheKey($contextId, $locale)));
        if ($items !== null && time() - $madeAt < self::CACHE_TTL) {
            return $items;
        }
        $lock = Cache::lock($this->getCacheKey($contextId, $locale) . '.lock', self::LOCK_SECONDS);
        if (!$lock->get()) {
            return $items ?? [];
        }
        try {
            return $this->refreshList($contextId, $locale);
        } finally {
            $lock->release();
        }
    }

    /**
     * Make the list of a journal in a language and store it.
     *
     * @return array<int, array{bestId: string|int, metric: int, title: string}>
     */
    public function refreshList(int $contextId, string $locale): array
    {
        $items = $this->loadMostRead($contextId, $locale);
        Cache::put($this->getCacheKey($contextId, $locale), ['madeAt' => time(), 'items' => $items], self::KEEP);
        return $items;
    }

    /**
     * The list and the time it was made, from what the cache holds: a list stored by an earlier
     * version (the list alone) counts as old.
     *
     * @return array{0: ?array, 1: int}
     */
    public static function readEntry($entry): array
    {
        if (!is_array($entry)) {
            return [null, 0];
        }
        if (isset($entry['items']) && is_array($entry['items'])) {
            return [$entry['items'], (int) ($entry['madeAt'] ?? 0)];
        }
        return [array_is_list($entry) ? $entry : null, 0];
    }

    /**
     * Build the cache key for a context and a locale.
     */
    public function getCacheKey(int $contextId, string $locale): string
    {
        return "plugins.blocks.mostRead.{$contextId}.{$locale}";
    }

    /**
     * Clear the cached lists of a context, in every language it offers.
     */
    public function clearCache(int $contextId): void
    {
        $context = Application::getContextDAO()->getById($contextId);
        foreach ($context ? (array) $context->getSupportedLocales() : [] as $locale) {
            Cache::forget($this->getCacheKey($contextId, $locale));
        }
    }

    /**
     * Query the most read published articles of a context, ready to display.
     *
     * @return array<int, array{bestId: string|int, metric: int, title: string}>
     */
    public function loadMostRead(int $contextId, string $locale): array
    {
        $days = self::boundedInt($this->getSetting($contextId, 'mostReadDays'), self::DEFAULT_DAYS, self::MAX_DAYS);
        $count = self::boundedInt($this->getSetting($contextId, 'mostReadCount'), self::DEFAULT_COUNT, self::MAX_COUNT);

        $totals = $this->getStatsService()->getTotals([
            'dateStart' => date('Y-m-d', strtotime('-' . $days . ' days')),
            'contextIds' => [$contextId],
            'count' => $count,
            'assocTypes' => [Application::ASSOC_TYPE_SUBMISSION_FILE],
        ]);

        $items = [];
        foreach ($totals as $row) {
            if (!$row->submission_id || !$row->metric) {
                continue;
            }
            $submission = Repo::submission()->get((int) $row->submission_id);
            $publication = $submission?->getCurrentPublication();
            if (!$publication || (int) $publication->getData('status') !== PKPSubmission::STATUS_PUBLISHED) {
                continue;
            }
            $items[] = [
                'bestId' => $submission->getBestId(),
                'metric' => (int) $row->metric,
                'title' => (string) $publication->getLocalizedFullTitle($locale, 'html'),
            ];
        }

        return $items;
    }

    /**
     * The publication statistics service of this OJS version.
     */
    protected function getStatsService()
    {
        return app()->get('publicationStats');
    }
}
