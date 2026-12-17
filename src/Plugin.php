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

namespace nerditbetter\craft;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\RegisterUrlRulesEvent;
use craft\helpers\Cp;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\Application as CraftWebApplication;
use craft\web\Controller;
use craft\web\Response;
use craft\web\UrlManager;
use craft\web\View;
use nerditbetter\craft\models\Settings;
use nerditbetter\craft\models\SiteSettings;
use nerditbetter\craft\services\Capture;
use nerditbetter\craft\services\Outbox;
use yii\base\Event;

/**
 * nerditbetter® integration for Craft CMS.
 *
 * @method static Plugin getInstance()
 * @method Settings getSettings()
 * @property-read Capture $capture
 * @property-read Outbox $outbox
 * @author Markus Antoni
 */
class Plugin extends BasePlugin
{
    /**
     * @inheritdoc
     */
    public string $schemaVersion = '1.0.0';

    /**
     * @inheritdoc
     */
    public bool $hasCpSection = true;

    /**
     * @inheritdoc
     */
    public bool $hasCpSettings = true;

    /**
     * Whether a site template was rendered during this request.
     */
    public bool $pageRendered = false;

    /**
     * Returns the control-panel name and the service components.
     *
     * @return array
     */
    public static function config(): array
    {
        return [
            'name' => 'nerditbetter®',
            'components' => [
                'capture' => Capture::class,
                'outbox' => Outbox::class,
            ],
        ];
    }

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();
        $this->hasReadOnlyCpSettings = true;

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->controllerNamespace = 'nerditbetter\\craft\\console\\controllers';
        }

        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function (RegisterUrlRulesEvent $event) {
            $event->rules['nerditbetter'] = 'nerditbetter/events/index';
            $event->rules['nerditbetter/row/<rowId:\d+>'] = 'nerditbetter/events/detail';
            $event->rules['nerditbetter/<eventId:[0-9a-zA-Z]{12}>'] = 'nerditbetter/events/detail';
            $event->rules['nerditbetter/<eventId:[0-9a-fA-F-]{36}>'] = 'nerditbetter/events/detail';
        });

        if (!Craft::$app instanceof CraftWebApplication) {
            return;
        }

        if (!$this->getCapture()->isConfigured()) {
            return;
        }

        Event::on(View::class, View::EVENT_AFTER_RENDER_PAGE_TEMPLATE, function (Event $event) {
            $mode = $event->templateMode ?? Craft::$app->getView()->getTemplateMode();
            if ($mode === View::TEMPLATE_MODE_SITE) {
                $this->pageRendered = true;
            }
        });

        Event::on(Response::class, Response::EVENT_AFTER_PREPARE, function (Event $event) {
            if (!$this->pageRendered || !$event->sender instanceof Response) {
                return;
            }
            $request = Craft::$app->getRequest();
            if ($request->getIsPreview() || $request->getIsLivePreview() || $request->getIsCpRequest()) {
                return;
            }
            $this->injectScript($event->sender);
        });

        // Both event delivery and replay-config requests run off the web request.
        Event::on(Response::class, Response::EVENT_AFTER_SEND, function () {
            $this->getOutbox()->sendLater($this->getCapture()->replayRefreshRequested());
        });

        $this->registerFormie();
    }

    /**
     * @inheritdoc
     */
    protected function createSettingsModel(): ?Model
    {
        return Craft::createObject(Settings::class);
    }

    /**
     * @inheritdoc
     */
    public function getSettingsResponse(): mixed
    {
        return $this->settingsPage(false);
    }

    /**
     * @inheritdoc
     */
    public function getReadOnlySettingsResponse(): mixed
    {
        return $this->settingsPage(true);
    }

    /**
     * Settings for the Craft site selected in the control panel.
     * The site breadcrumb is Craft's own site menu.
     *
     * @param bool $readOnly Whether the screen is read-only
     * @return Response
     */
    private function settingsPage(bool $readOnly): Response
    {
        $site = $this->selectedSite();
        $siteSettings = $this->getSettings()->getSite($site->uid) ?? new SiteSettings();
        /** @var Controller $controller */
        $controller = Craft::$app->controller;
        $continueUrl = UrlHelper::cpUrl('settings/plugins/' . $this->handle, ['site' => $site->handle]);
        $title = Craft::t('nerditbetter', 'nerditbetter® Settings');
        $screen = $controller->asCpScreen()
            ->editUrl('settings/plugins/' . $this->handle)
            ->docTitle($title . ' - ' . Craft::t('app', 'Plugins'))
            ->title($title)
            ->crumbs([
                ['label' => Craft::t('app', 'Settings'), 'url' => 'settings'],
                ['label' => Craft::t('app', 'Plugins'), 'url' => 'settings/plugins'],
            ])
            ->site($site)
            ->selectableSites(Craft::$app->getSites()->getEditableSites())
            ->tabs([
                'settings' => [
                    'label' => Craft::t('app', 'Settings'),
                    'url' => '#settings',
                    'class' => $siteSettings->hasErrors() ? 'error' : null,
                ],
                'information' => [
                    'label' => Craft::t('nerditbetter', 'Tracking documentation'),
                    'url' => '#information',
                ],
            ])
            ->contentTemplate('nerditbetter/_settings', [
                'plugin' => $this,
                'craftSite' => $site,
                'siteSettings' => $siteSettings,
                'readOnly' => $readOnly,
                'solo' => count(Craft::$app->getSites()->getAllSites()) === 1,
                'fields' => $this->getCapture()->formFieldChoices(),
            ]);
        if ($readOnly) {
            $screen->noticeHtml(Craft::$app->getView()->renderString('{{ readOnlyNotice() }}', [], View::TEMPLATE_MODE_CP));
            return $screen;
        }
        return $screen
            ->action('nerditbetter/settings/save')
            ->redirectUrl(UrlHelper::cpUrl('settings'))
            ->addAltAction(Craft::t('app', 'Save and continue editing'), [
                'redirect' => $continueUrl,
                'shortcut' => true,
                'retainScroll' => true,
            ]);
    }

    /**
     * The site chosen in the control panel, or the primary site when none is selected.
     */
    public function selectedSite(): Site
    {
        return Cp::requestedSite() ?? Craft::$app->getSites()->getPrimarySite();
    }

    /**
     * Formie 4 completes a submission in `afterComplete`: last page accepted
     * and payment finished. Page steps and later edits do not fire it.
     * The browser stamps `nbPageId` and `nbEventId` onto the form, so a cached page does not freeze the ids.
     *
     * @return void
     */
    private function registerFormie(): void
    {
        if (!class_exists(\verbb\formie\elements\Submission::class)) {
            return;
        }

        Event::on(
            \verbb\formie\elements\Submission::class,
            \verbb\formie\elements\Submission::EVENT_AFTER_COMPLETE,
            function (\verbb\formie\events\SubmissionCompleteEvent $event): void {
                $submission = $event->submission;
                if ($submission === null || $submission->isSpam || $submission->isIncomplete) {
                    return;
                }
                $tracked = $this->getCapture()->formSubmission($submission);
                if ($tracked !== null) {
                    $this->getOutbox()->push($tracked);
                }
            }
        );
    }

    /**
     * Returns the capture service.
     *
     * @return Capture
     */
    public function getCapture(): Capture
    {
        /** @var Capture $capture */
        $capture = $this->get('capture');
        return $capture;
    }

    /**
     * Returns the outbox service.
     *
     * @return Outbox
     */
    public function getOutbox(): Outbox
    {
        /** @var Outbox $outbox */
        $outbox = $this->get('outbox');
        return $outbox;
    }

    /**
     * Puts a ready visitor cookie on this page response.
     * The collect call itself stays empty. The next page is enough.
     *
     * @return void
     */
    private function settleVisitorCookie(): void
    {
        $capture = $this->getCapture();
        if ($capture->requestAnalytics() === 'denied') {
            $capture->clearVisitorCookie();
            return;
        }
        if ($capture->requestAnalytics() !== 'granted') {
            return;
        }
        $this->getOutbox()->attachVisitorCookie([]);
    }

    /**
     * Inserts the tracking script before `</head>` and stores the page hit.
     *
     * @param Response $response Prepared site response
     * @return void
     */
    private function injectScript(Response $response): void
    {
        $capture = $this->getCapture();
        if (!$capture->injectsScript()) {
            return;
        }
        $html = $response->content;
        if (!is_string($html) || !str_contains(strtolower($html), '</head>')) {
            return;
        }

        $dir = $this->getBasePath() . '/resources/publish';
        $manager = Craft::$app->getAssetManager();
        $src = $manager->getPublishedUrl($dir, true, 'nerditbetter.js');
        if (!is_string($src) || $src === '') {
            return;
        }
        $site = $capture->resolveSite();
        if ($site === null) {
            return;
        }
        $settings = $capture->settingsFor($site);
        $this->settleVisitorCookie();

        $requestId = $settings->capturePageview ? Capture::newId() : null;
        $attrs = [
            'src' => $src,
            'defer' => '',
            'data-endpoint' => $this->collectEndpoint($site),
        ];
        $attrs['data-consent-cookie'] = $capture->consentCookieName($site);
        $attrs['data-cookie-path'] = $capture->basePath($site);
        if ($requestId === null) {
            $attrs['data-pageviews'] = 'off';
        } else {
            $attrs['data-request-id'] = $requestId;
            if ($settings->captureWebVitals) {
                $vitals = $manager->getPublishedUrl($dir, true, 'vitals.js');
                if (is_string($vitals) && $vitals !== '') {
                    $attrs['data-vitals'] = $vitals;
                }
            }
            $replay = $capture->replayEmbed();
            if ($replay !== null) {
                $attrs['data-replay-host'] = $capture->resolvedIngestUrl($site, $settings);
                $attrs['data-replay-token'] = $replay['token'];
                $attrs['data-replay-mouse'] = $replay['mouse'];
                $attrs['data-replay-sample'] = (string) $replay['sample'];
            }
        }
        $script = '<script';
        foreach ($attrs as $name => $value) {
            if ($value === '' && $name !== 'defer') {
                continue;
            }
            if ($value === '') {
                $script .= ' ' . $name;
                continue;
            }
            $script .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES) . '"';
        }
        $script .= '></script>';
        $updated = preg_replace_callback('/<\/head>/i', static fn(array $match): string => $script . $match[0], $html, 1);
        if (is_string($updated)) {
            $response->content = $updated;
            $hit = $requestId !== null ? $capture->requestPage($requestId) : null;
            if ($hit !== null) {
                $this->getOutbox()->push($hit);
            }
        }
    }

    /**
     * Browser collect URL for the site that rendered this page.
     *
     * The path stays under that site's base URL, so Craft resolves the same site
     * as the page. The action trigger, script name, and trailing slash follow
     * the installation's URL settings. No preview token is attached.
     *
     * @param Site $site Site that delivered the HTML
     * @return string
     */
    private function collectEndpoint(Site $site): string
    {
        $general = Craft::$app->getConfig()->getGeneral();
        $path = trim($general->actionTrigger, '/') . '/nerditbetter/pulse';
        $baseUrl = rtrim($site->getBaseUrl() ?? '', '/');
        $request = Craft::$app->getRequest();

        if (!$general->omitScriptNameInUrls && !$request->getIsConsoleRequest()) {
            $root = $baseUrl . '/' . basename($request->getScriptUrl());
            if (!$general->usePathInfo && $general->pathParam) {
                return $root . '?' . http_build_query([$general->pathParam => $path]);
            }
            $url = $root . '/' . $path;
        } else {
            $url = $baseUrl . '/' . $path;
        }

        if ($general->addTrailingSlashesToUrls) {
            $url .= '/';
        }
        return $url;
    }
}
