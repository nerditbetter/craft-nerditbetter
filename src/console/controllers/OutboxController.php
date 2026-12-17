<?php
/**
 * nerditbetter® for Craft CMS
 *
 * @author    Markus Antoni
 * @copyright Copyright (c) 2026 Markus Antoni
 * @license   Proprietary
 * @link      https://github.com/nerditbetter/craft-nerditbetter
 * @link      https://nerditbetter.com
 */

namespace nerditbetter\craft\console\controllers;

use nerditbetter\craft\Plugin;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Sends stored tracking events to the ingest.
 *
 * @author Markus Antoni
 */
class OutboxController extends Controller
{
    /**
     * Refreshes the replay cache and delivers due rows under the same worker lock.
     *
     * @return int
     */
    public function actionFlush(): int
    {
        $outbox = Plugin::getInstance()->getOutbox();
        $lock = $outbox->acquireFlushLock();
        if ($lock === null) {
            return ExitCode::OK;
        }
        try {
            for ($batch = 0; $batch < 20 && $outbox->flush(); $batch++) {
            }
            Plugin::getInstance()->getCapture()->refreshReplayConfig();
        } finally {
            $outbox->releaseFlushLock($lock);
        }
        return ExitCode::OK;
    }
}
