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
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\Controller;
use nerditbetter\craft\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Control-panel actions for the local event list.
 *
 * @author Markus Antoni
 */
class EventsController extends Controller
{
    /**
     * Events of the Craft site selected in the control panel.
     */
    public function actionIndex(): Response
    {
        $this->requireCpRequest();
        $this->requireAdmin(false);

        $plugin = Plugin::getInstance();
        $site = $plugin->selectedSite();
        $events = $plugin->getOutbox()->events($site->uid);

        return $this->renderTemplate('nerditbetter/index', [
            'plugin' => $plugin,
            'site' => $site,
            'events' => $events,
            'configured' => $plugin->getCapture()->resolvedIngestKey($site) !== '',
            'crumbs' => $this->siteCrumbs($site),
            'selectedSubnavItem' => 'nerditbetter',
        ]);
    }

    /**
     * Craft's site menu, shown only when the installation has more than one site.
     *
     * @return list<array<string, mixed>>
     */
    private function siteCrumbs(Site $site): array
    {
        if (!Craft::$app->getIsMultiSite()) {
            return [];
        }
        return [[
            'id' => 'site-crumb',
            'icon' => Cp::earthIcon(),
            'label' => Craft::t('site', $site->getName()),
            'menu' => [
                'label' => Craft::t('app', 'Select site'),
                'items' => Cp::siteMenuItems(Craft::$app->getSites()->getEditableSites(), $site, [
                    'includeOmittedSites' => true,
                ]),
            ],
        ]];
    }

    /**
     * One stored event, as a control-panel screen.
     * A full page request renders it in the layout. The list opens the same action in a slideout.
     *
     * @param string|null $rowId Local table id
     * @param string|null $eventId Event id from the hit
     * @return Response
     * @throws NotFoundHttpException if the row does not exist
     */
    public function actionDetail(?string $rowId = null, ?string $eventId = null): Response
    {
        $this->requireCpRequest();
        $this->requireAdmin(false);

        $outbox = Plugin::getInstance()->getOutbox();
        if ($rowId !== null && $rowId !== '') {
            $event = $outbox->detailById($rowId);
        } elseif ($eventId !== null && $eventId !== '') {
            $event = $outbox->detail($eventId);
        } else {
            $event = null;
        }
        if ($event === null) {
            throw new NotFoundHttpException('Event not found');
        }

        $listUrl = 'nerditbetter';
        $siteUid = (string) ($event['siteUid'] ?? '');
        if ($siteUid !== '') {
            $site = Craft::$app->getSites()->getSiteByUid($siteUid);
            if ($site !== null) {
                $listUrl = UrlHelper::cpUrl('nerditbetter', ['site' => $site->handle]);
            }
        }
        $screen = $this->asCpScreen()
            ->title($this->eventTitle((string) ($event['typePhrase'] ?? ''), (string) ($event['name'] ?? '')))
            ->addCrumb('nerditbetter', $listUrl)
            ->tabs([
                'details' => ['label' => Craft::t('nerditbetter', 'Details'), 'url' => '#details'],
            ])
            ->contentTemplate('nerditbetter/_detail', [
                'event' => $event,
            ]);
        if (($event['rowId'] ?? '') !== '') {
            $screen->editUrl('nerditbetter/row/' . $event['rowId']);
        }
        return $screen;
    }

    /**
     * Slideout title from the event type and its name.
     * `update` is the page-update marker, not a stored label.
     *
     * @param string $typePhrase Translated event type, or an empty string
     * @param string $name Event name
     * @return string
     */
    private function eventTitle(string $typePhrase, string $name): string
    {
        $typeLabel = Craft::t('nerditbetter', $typePhrase !== '' ? $typePhrase : 'Event');
        if ($name === '') {
            return $typeLabel;
        }
        $nameLabel = $name === 'update' ? Craft::t('nerditbetter', 'Update') : $name;
        return $typeLabel . ' · ' . $nameLabel;
    }

    /**
     * Deletes the stored events of the site open in the control panel.
     *
     * @return Response
     */
    public function actionClear(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requireAdmin(false);
        $site = Cp::requestedSite();
        if ($site === null) {
            $postedUid = (string) $this->request->getBodyParam('siteUid');
            if ($postedUid !== '') {
                $site = Craft::$app->getSites()->getSiteByUid($postedUid);
            }
        }
        if ($site === null) {
            Craft::$app->getSession()->setError(Craft::t('nerditbetter', 'Events could not be cleared.'));
            return $this->redirectToPostedUrl();
        }
        Plugin::getInstance()->getOutbox()->clear($site->uid);
        Craft::$app->getSession()->setNotice(Craft::t('nerditbetter', 'Events cleared.'));
        return $this->redirectToPostedUrl();
    }
}
