<?php

/**
 * @file plugins/blocks/mostRead/classes/tasks/RefreshLists.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class RefreshLists
 *
 * @brief Once a day, makes again the lists of every journal or press where the block is on, in each
 *  of its languages, so that no reader waits for them (each under the same lock a page view takes).
 */

namespace APP\plugins\blocks\mostRead\classes\tasks;

use APP\core\Application;
use APP\plugins\blocks\mostRead\MostReadBlockPlugin;
use Illuminate\Support\Facades\Cache;
use PKP\plugins\PluginRegistry;
use PKP\scheduledTask\ScheduledTask;
use PKP\scheduledTask\ScheduledTaskHelper;

class RefreshLists extends ScheduledTask
{
    public function getName(): string
    {
        return __('plugins.blocks.mostRead.task.name');
    }

    protected function executeActions(): bool
    {
        $plugin = PluginRegistry::getPlugin('blocks', 'mostreadblockplugin');
        if (!$plugin instanceof MostReadBlockPlugin) {
            return true;
        }
        foreach (Application::getContextDAO()->getAll(true)->toIterator() as $context) {
            $contextId = (int) $context->getId();
            if (!$plugin->getSetting($contextId, 'enabled')) {
                continue;
            }
            foreach ((array) $context->getSupportedLocales() as $locale) {
                $lock = Cache::lock($plugin->getCacheKey($contextId, $locale) . '.lock', MostReadBlockPlugin::LOCK_SECONDS);
                if (!$lock->get()) {
                    continue;
                }
                try {
                    $plugin->refreshList($contextId, $locale);
                } catch (\Throwable $e) {
                    $this->addExecutionLogEntry($context->getPath() . " {$locale}: " . $e->getMessage(), ScheduledTaskHelper::SCHEDULED_TASK_MESSAGE_TYPE_WARNING);
                } finally {
                    $lock->release();
                }
            }
        }
        return true;
    }
}
