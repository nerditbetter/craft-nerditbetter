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

namespace nerditbetter\craft\controllers;

use Craft;
use craft\helpers\Cp;
use craft\models\Site;
use craft\web\Controller;
use nerditbetter\craft\models\Settings;
use nerditbetter\craft\Plugin;
use yii\web\Response;

/**
 * Saves the tracking settings of the Craft site open in the control panel.
 *
 * @author Markus Antoni
 */
class SettingsController extends Controller
{
    /**
     * Stores the posted site and leaves every other site as it is.
     */
    public function actionSave(): Response
    {
        $this->requirePostRequest();
        $this->requireCpRequest();
        $this->requireAdmin();

        $plugin = Plugin::getInstance();
        $posted = Craft::$app->getRequest()->getBodyParam('settings', []);
        if (!is_array($posted)) {
            $posted = [];
        }
        $settings = $plugin->getSettings();
        if (!$settings instanceof Settings) {
            return $this->asFailure(Craft::t('app', 'Couldn’t save plugin settings.'));
        }
        $settings->setAttributes($posted, false);

        $site = $this->postedSite($posted);
        if ($site === null) {
            $handle = (string) Craft::$app->getRequest()->getBodyParam('site');
            if ($handle !== '') {
                $site = Craft::$app->getSites()->getSiteByHandle($handle);
            }
        }
        $site ??= Cp::requestedSite() ?? Craft::$app->getSites()->getPrimarySite();
        $siteSettings = $settings->getSite($site->uid);
        if ($siteSettings === null || !$settings->validate()) {
            return $this->asModelFailure(
                $siteSettings ?? $settings,
                Craft::t('app', 'Couldn’t save plugin settings.'),
                'siteSettings',
            );
        }
        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, $posted)) {
            $siteSettings = $plugin->getSettings()->getSite($site->uid) ?? $siteSettings;
            return $this->asModelFailure(
                $siteSettings,
                Craft::t('app', 'Couldn’t save plugin settings.'),
                'siteSettings',
            );
        }

        return $this->asSuccess(Craft::t('app', 'Plugin settings saved.'));
    }

    /**
     * The site whose fields were posted, when the request has no `site` parameter.
     *
     * @param array<string, mixed> $posted
     */
    private function postedSite(array $posted): ?Site
    {
        $sites = $posted['sites'] ?? null;
        if (!is_array($sites)) {
            return null;
        }
        foreach ($sites as $uid => $row) {
            if (!is_string($uid) || !is_array($row)) {
                continue;
            }
            $site = Craft::$app->getSites()->getSiteByUid($uid);
            if ($site !== null) {
                return $site;
            }
        }
        return null;
    }
}
