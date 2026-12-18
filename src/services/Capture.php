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

namespace nerditbetter\craft\services;

use Craft;
use craft\base\Component;
use craft\helpers\App;
use craft\models\Site;
use craft\web\Request;
use nerditbetter\craft\models\Settings;
use nerditbetter\craft\models\SiteSettings;
use nerditbetter\craft\Plugin;
use Throwable;
use yii\web\Cookie;

/**
 * Builds collect hits from the current Craft request.
 * The visitor id comes back from the ingest. This class does not mint one.
 * The browser never receives the ingest key.
 *
 * @author Markus Antoni
 */
class Capture extends Component
{
    private const VISITOR_SECONDS = 395 * 86400;
    private const REPLAY_REFRESH_AFTER = 45;
    private const REPLAY_CACHE_TTL = 90;
    private const REPLAY_RETRY_AFTER = 15;

    /** First-party cookie the script writes with the last banner decision. */
    public const CONSENT_COOKIE = 'nb_consent';

    private string $ingestUrl = 'https://tm.nerditbetter.com';
    private bool $replayRefreshRequested = false;

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();
        $config = Craft::$app->getConfig()->getConfigFromFile('nerditbetter');
        $this->ingestUrl = rtrim((string) ($config['ingestUrl'] ?? $this->ingestUrl), '/');
    }

    /**
     * Whether any Craft site has an ingest key from the environment or its settings.
     */
    public function isConfigured(): bool
    {
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if ($this->resolvedIngestKey($site) !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * Stored settings for a Craft site, or the defaults when that site has not been saved yet.
     */
    public function settingsFor(Site $site): SiteSettings
    {
        $plugin = Plugin::getInstance();
        $stored = $plugin !== null ? $plugin->getSettings()->getSite($site->uid) : null;
        return $stored ?? new SiteSettings();
    }

    /**
     * The Craft site for a front-end request, or the site with this id.
     */
    public function resolveSite(?int $siteId = null): ?Site
    {
        $sites = Craft::$app->getSites();
        return $siteId !== null ? $sites->getSiteById($siteId) : $sites->getCurrentSite();
    }

    /**
     * Reads cached replay settings for the current site.
     * The ingest is not called from a page response.
     *
     * @return array{token: string, mouse: string, sample: int}|null
     */
    public function replayEmbed(): ?array
    {
        $site = $this->resolveSite();
        if ($site === null) {
            return null;
        }
        $settings = $this->settingsFor($site);
        if (!$settings->capturePageview) {
            return null;
        }
        $key = $this->resolvedIngestKey($site, $settings);
        if ($key === '') {
            return null;
        }
        $cacheKey = $this->replayCacheKey($this->resolvedIngestUrl($site, $settings), $key);
        $cache = Craft::$app->getCache();
        $cached = $cache->get($cacheKey);
        if ($this->replayRefreshDue($cached) && $cache->get($cacheKey . '-retry') === false) {
            $this->replayRefreshRequested = true;
        }
        return is_array($cached) ? $this->replayFromCache($cached) : null;
    }

    public function replayRefreshRequested(): bool
    {
        return $this->replayRefreshRequested;
    }

    /**
     * Refreshes the replay settings of every due site in the CLI worker.
     * A transient failure leaves the previous settings usable only until their original expiry.
     */
    public function refreshReplayConfig(): void
    {
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $settings = $this->settingsFor($site);
            if (!$settings->active || !$settings->capturePageview) {
                continue;
            }
            $key = $this->resolvedIngestKey($site, $settings);
            if ($key === '') {
                continue;
            }
            $this->refreshSiteReplay($site, $this->resolvedIngestUrl($site, $settings), $key);
        }
    }

    private function refreshSiteReplay(Site $site, string $url, string $key): void
    {
        $cacheKey = $this->replayCacheKey($url, $key);
        $cache = Craft::$app->getCache();
        if (!$this->replayRefreshDue($cache->get($cacheKey)) || $cache->get($cacheKey . '-retry') !== false) {
            return;
        }

        try {
            $response = Craft::createGuzzleClient(['timeout' => 3, 'http_errors' => false])->get($url . '/v1/config', [
                'headers' => [
                    'Accept' => 'application/json',
                    'Authorization' => 'Bearer ' . $key,
                ],
            ]);
        } catch (Throwable $exception) {
            Craft::warning('nerditbetter replay config failed for ' . $site->handle . ': ' . $exception->getMessage(), __METHOD__);
            $cache->set($cacheKey . '-retry', true, self::REPLAY_RETRY_AFTER);
            return;
        }
        $decoded = $response->getStatusCode() === 200 ? json_decode((string) $response->getBody(), true) : null;
        if (!is_array($decoded)) {
            $cache->set($cacheKey . '-retry', true, self::REPLAY_RETRY_AFTER);
            return;
        }
        $replay = is_array($decoded['replay'] ?? null) ? $decoded['replay'] : [];
        $cache->set($cacheKey, [
            'enabled' => ($replay['enabled'] ?? false) === true,
            'token' => is_string($replay['token'] ?? null) ? $replay['token'] : '',
            'mouse' => is_string($replay['mouse'] ?? null) ? $replay['mouse'] : 'off',
            'sample' => is_numeric($replay['sample'] ?? null) ? (int) $replay['sample'] : 10,
            'refreshAt' => time() + self::REPLAY_REFRESH_AFTER,
        ], self::REPLAY_CACHE_TTL);
    }

    private function replayCacheKey(string $url, string $key): string
    {
        return 'nerditbetter-replay-v2-' . hash('sha256', $url . "\n" . $key);
    }

    private function replayRefreshDue(mixed $cached): bool
    {
        return !is_array($cached) || (int) ($cached['refreshAt'] ?? 0) <= time();
    }

    /**
     * Returns replay settings from a cached config read.
     *
     * @param array<string, mixed> $cached Cached config payload
     * @return array{token: string, mouse: string, sample: int}|null
     */
    private function replayFromCache(array $cached): ?array
    {
        $token = is_string($cached['token'] ?? null) ? $cached['token'] : '';
        if (($cached['enabled'] ?? false) !== true || $token === '') {
            return null;
        }
        $mouse = $cached['mouse'] ?? 'off';
        if (!in_array($mouse, ['off', 'low', 'high'], true)) {
            $mouse = 'off';
        }
        $sample = is_numeric($cached['sample'] ?? null) ? (int) $cached['sample'] : 10;
        return [
            'token' => $token,
            'mouse' => $mouse,
            'sample' => max(0, min(100, $sample)),
        ];
    }

    /**
     * Returns the installation's default ingest host, without a trailing slash.
     * A site URL replaces this for that site.
     */
    public function ingestUrl(): string
    {
        return $this->ingestUrl;
    }

    /**
     * Environment key for this site, ignoring the stored key.
     * `TRACKING_INGEST_KEY_{HANDLE}` wins. With one site, `TRACKING_INGEST_KEY` is also read.
     */
    public function envIngestKey(Site $site): string
    {
        $specific = $this->envValue('TRACKING_INGEST_KEY_' . strtoupper($site->handle));
        if ($specific !== '') {
            return $specific;
        }
        if (count(Craft::$app->getSites()->getAllSites()) === 1) {
            return $this->envValue('TRACKING_INGEST_KEY');
        }
        return '';
    }

    /**
     * Environment URL for this site. Empty when the variable is unset.
     */
    public function envIngestUrl(Site $site): string
    {
        return $this->envValue('TRACKING_INGEST_URL_' . strtoupper($site->handle));
    }

    /**
     * Key sent for this site. The environment variable wins over the stored setting.
     */
    public function resolvedIngestKey(Site $site, ?SiteSettings $settings = null): string
    {
        $env = $this->envIngestKey($site);
        if ($env !== '') {
            return $env;
        }
        $settings ??= $this->settingsFor($site);
        return trim($settings->getIngestKey());
    }

    /**
     * Ingest host for this site, without a trailing slash.
     * The site's environment variable wins, then the stored URL, then the installation default.
     */
    public function resolvedIngestUrl(Site $site, ?SiteSettings $settings = null): string
    {
        $env = $this->envIngestUrl($site);
        if ($env !== '') {
            return rtrim($env, '/');
        }
        $settings ??= $this->settingsFor($site);
        if ($this->isHttpUrl($settings->ingestUrl)) {
            return $settings->ingestUrl;
        }
        return $this->ingestUrl;
    }

    public function websiteTrackingEnabled(): bool
    {
        $site = $this->resolveSite();
        if ($site === null) {
            return false;
        }
        $settings = $this->settingsFor($site);
        return $settings->active && $this->resolvedIngestKey($site, $settings) !== '';
    }

    /**
     * Cookie name stored for this site.
     * The default name gets the site handle when another site on the same host uses it.
     * A name chosen in the settings is kept, including when two sites share it on purpose.
     */
    public function cookieName(SiteSettings $settings, ?Site $site = null): string
    {
        $name = trim($settings->visitorCookie);
        if (preg_match(Settings::VISITOR_COOKIE_PATTERN, $name) !== 1) {
            $name = Settings::DEFAULT_VISITOR_COOKIE;
        }
        $site ??= $this->resolveSite();
        if ($site === null || $name !== Settings::DEFAULT_VISITOR_COOKIE || !$this->cookieNameCollides($site, $name)) {
            return $name;
        }
        return $this->suffixedCookieName($name, $site->handle);
    }

    /**
     * Path of the site base URL, always starting and ending with a slash.
     */
    public function basePath(Site $site): string
    {
        return $this->normalizedPath(parse_url((string) $site->getBaseUrl(), PHP_URL_PATH));
    }

    /**
     * Consent cookie for this site. Sites whose paths overlap on one host do not share it.
     */
    public function consentCookieName(?Site $site = null): string
    {
        $site ??= $this->resolveSite();
        if ($site === null || !$this->hasOverlappingSite($site)) {
            return self::CONSENT_COOKIE;
        }
        return $this->suffixedCookieName(self::CONSENT_COOKIE, $site->handle);
    }

    /**
     * Cookie name for a stored site UID. The default name is used when that site is gone.
     */
    public function cookieNameForSite(string $uid): string
    {
        $site = Craft::$app->getSites()->getSiteByUid($uid);
        if ($site === null) {
            return Settings::DEFAULT_VISITOR_COOKIE;
        }
        return $this->cookieName($this->settingsFor($site), $site);
    }

    /**
     * Whether the tracking script belongs on this response.
     *
     * @return bool
     */
    public function injectsScript(): bool
    {
        $request = Craft::$app->getRequest();
        return $this->websiteTrackingEnabled() && $request instanceof Request && $this->shouldCapturePage($request);
    }

    /**
     * One browser hit, with the request's client block attached.
     * A hit the wire would reject comes back as null and is not stored.
     *
     * @param array<string, mixed> $raw Browser payload
     * @return array<string, mixed>|null
     */
    public function browserHit(array $raw): ?array
    {
        $site = $this->resolveSite();
        if ($site === null) {
            return null;
        }
        $settings = $this->settingsFor($site);
        $kind = (string) ($raw['kind'] ?? '');
        $pageviews = $settings->capturePageview;
        if ($kind === 'page') {
            if (!$pageviews) {
                return null;
            }
            $hit = $this->pageHit($raw);
        } elseif ($kind === 'event') {
            if (!$pageviews) {
                unset($raw['page_id']);
            }
            $hit = $this->eventHit($raw);
        } else {
            return null;
        }
        if ($hit === null || isset($hit['__invalid'])) {
            return null;
        }
        unset($hit['__invalid']);
        return $this->decorate($hit, 'browser', $site, $settings);
    }

    /**
     * Successful Formie submission. The posted `nbEventId` is the id the browser event reuses.
     * The form response does not wait for the ingest and does not change the visitor cookie.
     *
     * @param object $submission Formie submission element
     * @return array<string, mixed>|null
     */
    public function formSubmission(object $submission): ?array
    {
        $siteId = isset($submission->siteId) && is_numeric($submission->siteId) ? (int) $submission->siteId : null;
        $site = $this->resolveSite($siteId);
        if ($site === null) {
            return null;
        }
        $settings = $this->settingsFor($site);
        if (!$settings->captureFormieSubmit || $this->resolvedIngestKey($site, $settings) === '') {
            return null;
        }
        $request = Craft::$app->getRequest();
        if (!$request instanceof Request || $request->getIsCpRequest() || $request->getIsPreview() || $request->getBodyParam('editingSubmission')) {
            return null;
        }
        if (!method_exists($submission, 'getForm')) {
            return null;
        }
        $form = $submission->getForm();
        if (!is_object($form)) {
            return null;
        }

        $contact = $this->formContact($submission, $form, $settings);
        $props = [
            'form_id' => $this->clip((string) ($form->handle ?? ''), 128),
            'form_name' => $this->clip((string) ($form->title ?? ''), 255),
            'fields' => $contact['fields'],
        ];
        $submissionId = (string) ($submission->id ?? '');
        if ($submissionId !== '') {
            $props['submission_id'] = $submissionId;
        }

        $postedId = $request->getBodyParam('nbEventId', '');
        if (is_array($postedId)) {
            $postedId = reset($postedId);
        }
        $pageId = $request->getBodyParam('nbPageId', '');
        if (is_array($pageId)) {
            $pageId = reset($pageId);
        }

        $formName = $this->formEventName($form);
        $hit = [
            'kind' => 'event',
            'event_id' => $this->idOrNull(is_string($postedId) ? $postedId : '') ?? self::newId(),
            'type' => 'form_submit',
            'props' => $props,
            'conversion_key' => 'form_submit',
        ];
        $origin = $this->requestOriginUrl();
        if ($origin !== '') {
            $hit['url'] = $origin;
        }
        if ($formName !== '' && $formName !== 'form_submit') {
            $hit['event_name'] = $formName;
        }
        $knownPage = $this->idOrNull(is_string($pageId) ? $pageId : '');
        if ($knownPage !== null && $settings->capturePageview) {
            $hit['page_id'] = $knownPage;
        }
        if ($contact['user'] !== []) {
            $hit['user'] = $contact['user'];
        }
        return $this->decorate($hit, 'server', $site, $settings);
    }

    /**
     * Stores one event for the current site request. A Twig template calls this.
     * The response does not wait for the ingest.
     *
     * A catalog name such as `purchase` is the event type. Any other name is a
     * custom event. `value`, `currency`, and `transaction_id` in `$props` are
     * also written on the hit.
     *
     * @param string $name Catalog name or a custom event name
     * @param array<string, mixed> $props Fields sent with the event
     * @return bool Whether the event was stored
     */
    public function record(string $name, array $props = []): bool
    {
        $site = $this->resolveSite();
        if ($site === null || $this->resolvedIngestKey($site) === '') {
            return false;
        }
        $request = Craft::$app->getRequest();
        if (!$request instanceof Request || $request->getIsCpRequest() || $request->getIsPreview() || $request->getIsLivePreview()) {
            return false;
        }
        $name = $this->clip(trim($name), 64);
        if ($name === '') {
            return false;
        }
        $catalog = array_values(array_filter(
            $this->eventTypes(),
            static fn(string $type): bool => !in_array($type, ['event', 'identify', 'consent'], true),
        ));
        $type = in_array($name, $catalog, true) ? $name : 'event';
        $raw = [
            'kind' => 'event',
            'event_id' => self::newId(),
            'type' => $type,
            'props' => $props,
        ];
        if ($type === 'event') {
            $raw['event_name'] = $name;
        }
        foreach (['value', 'currency', 'transaction_id'] as $key) {
            if (array_key_exists($key, $props)) {
                $raw[$key] = $props[$key];
            }
        }
        $hit = $this->eventHit($raw);
        if ($hit === null) {
            return false;
        }
        $origin = $this->requestOriginUrl();
        if ($origin !== '') {
            $hit['url'] = $origin;
        }
        $decorated = $this->decorate($hit, 'server', $site);
        if ($decorated === null) {
            return false;
        }
        return Plugin::getInstance()->getOutbox()->push($decorated);
    }

    /**
     * Forced value for one Google signal, or null when the page decides.
     *
     * @param string $signal Consent signal name
     * @return string|null `granted` or `denied`
     */
    public function signalOverride(string $signal): ?string
    {
        $site = $this->resolveSite();
        if ($site === null) {
            return null;
        }
        $value = $this->settingsFor($site)->consentOverrides()[$signal] ?? null;
        return $value === 'granted' || $value === 'denied' ? $value : null;
    }

    /**
     * Returns the visitor cookie name for the current site.
     * The default name is used when the stored name is unusable.
     */
    public function visitorCookieName(): string
    {
        $site = $this->resolveSite();
        if ($site === null) {
            return Settings::DEFAULT_VISITOR_COOKIE;
        }
        return $this->cookieName($this->settingsFor($site), $site);
    }

    /**
     * Stores the signed visitor cookie from an ingest instruction.
     *
     * @param string $value Cookie value
     * @param int $maxAge Lifetime in seconds
     * @return void
     */
    public function setVisitorCookie(string $value, int $maxAge): void
    {
        if ($value === '' || $maxAge <= 0) {
            return;
        }
        $this->setCookie($this->visitorCookieName(), $value, $maxAge);
    }

    /**
     * Drops the visitor cookie when a hit reports analytics denial.
     *
     * @return void
     */
    public function clearVisitorCookie(): void
    {
        $this->setCookie($this->visitorCookieName(), '', -1);
    }

    /**
     * Builds a page hit from the browser payload.
     *
     * @param array<string, mixed> $raw Browser payload
     * @return array<string, mixed>|null
     */
    private function pageHit(array $raw): ?array
    {
        $pageId = $this->idOrNull(isset($raw['page_id']) ? (string) $raw['page_id'] : null);
        if ($pageId === null) {
            return null;
        }
        $scroll = $this->boundedInt($raw['scroll_percent'] ?? null, 0, 100);
        $engaged = $this->boundedInt($raw['engaged_ms'] ?? null, 0, 86400000);
        if ($scroll === false || $engaged === false) {
            return null;
        }
        $hit = [
            'kind' => 'page',
            'page_id' => $pageId,
            'scroll_percent' => $scroll ?? 0,
            'engaged_ms' => $engaged ?? 0,
        ];
        $this->attachMeasured($hit, $raw);
        if (($raw['update'] ?? false) === true) {
            $url = $this->browserPageUrl($raw);
            if ($url === null) {
                return null;
            }
            $hit['update'] = true;
            if ($url !== '') {
                $hit['url'] = $url;
            }
            return $this->withBrowserFacts($hit, $raw);
        }
        $requestId = $this->idOrNull(isset($raw['request_id']) ? (string) $raw['request_id'] : null);
        if ($requestId !== null) {
            $hit['request_id'] = $requestId;
        }
        $url = $this->sameHostUrl($this->clip((string) ($raw['url'] ?? ''), 4096));
        if ($url === '') {
            return null;
        }
        $hit['url'] = $url;
        $hit['title'] = $this->clip((string) ($raw['title'] ?? ''), 512);
        $hit['referrer'] = $this->referrerUrl((string) ($raw['referrer'] ?? ''));
        $hit['status'] = $this->httpStatus($raw['status'] ?? null);
        $hit['language'] = $this->clip((string) ($raw['language'] ?? ''), 16);
        $site = $this->clip((string) ($raw['site'] ?? ''), 64);
        if ($site !== '') {
            $hit['site'] = $site;
        }
        return $this->withBrowserFacts($hit, $raw);
    }

    /**
     * The initial server hit for the prepared HTML response.
     * Consent stays off this hit. The visitor cookie is copied only when the
     * browser already sent it with this request. The id is minted later, on
     * the client hit, so the first page of a visit has none.
     *
     * @param string $requestId Id shared with the page script
     * @return array<string, mixed>|null
     */
    public function requestPage(string $requestId): ?array
    {
        $request = Craft::$app->getRequest();
        $site = $this->resolveSite();
        $settings = $site !== null ? $this->settingsFor($site) : null;
        if ($site === null || $settings === null || !$settings->capturePageview || $this->resolvedIngestKey($site, $settings) === '' ||
            !self::isId($requestId) || !$request instanceof Request || !$this->shouldCapturePage($request)
        ) {
            return null;
        }
        $headers = $request->getHeaders();
        $hit = [
            'kind' => 'page',
            'page_id' => $requestId,
            'request_id' => $requestId,
            'url' => $this->clip((string) $request->getAbsoluteUrl(), 4096),
            'title' => '',
            'referrer' => $this->referrerUrl((string) $request->getHeaders()->get('Referer', '')),
            'status' => Craft::$app->getResponse()->statusCode ?: 200,
            'language' => Craft::$app->getSites()->getCurrentSite()->language,
            'scroll_percent' => 0,
            'engaged_ms' => 0,
            'occurred_at' => (int) round(microtime(true) * 1000),
            'is_internal' => $this->isInternal(),
            'capture' => 'server',
            'client' => $this->clientBlock($settings, $site),
            'sec_fetch_site' => $this->clip((string) $headers->get('Sec-Fetch-Site', ''), 32),
            'sec_fetch_mode' => $this->clip((string) $headers->get('Sec-Fetch-Mode', ''), 32),
            'sec_fetch_dest' => $this->clip((string) $headers->get('Sec-Fetch-Dest', ''), 32),
            'purpose' => $this->clip((string) ($headers->get('Sec-Purpose', '') ?: $headers->get('Purpose', '')), 64),
        ];
        return $this->stampSite($hit, $site);
    }

    /**
     * Copies measured engagement and Web Vitals onto the hit.
     *
     * @param array<string, mixed> $hit Hit being built
     * @param array<string, mixed> $raw Browser payload
     * @return void
     */
    private function attachMeasured(array &$hit, array $raw): void
    {
        if (($raw['webdriver'] ?? false) === true) {
            $hit['webdriver'] = true;
        }
        foreach (['lcp_ms' => 600000, 'inp_ms' => 600000] as $name => $max) {
            if (!array_key_exists($name, $raw) || $raw[$name] === '' || $raw[$name] === null) {
                continue;
            }
            $value = $this->boundedInt($raw[$name], 0, $max);
            if ($value === false) {
                $hit['__invalid'] = true;
                return;
            }
            if ($value !== null) {
                $hit[$name] = $value;
            }
        }
        if (!array_key_exists('cls', $raw) || $raw['cls'] === '' || $raw['cls'] === null) {
            return;
        }
        if (!is_numeric($raw['cls'])) {
            $hit['__invalid'] = true;
            return;
        }
        $cls = round((float) $raw['cls'], 3);
        if ($cls < 0 || $cls > 10) {
            $hit['__invalid'] = true;
            return;
        }
        $hit['cls'] = $cls;
    }

    /**
     * Builds an event hit from the browser payload.
     *
     * @param array<string, mixed> $raw Browser payload
     * @return array<string, mixed>|null
     */
    private function eventHit(array $raw): ?array
    {
        $type = (string) ($raw['type'] ?? '');
        if (!in_array($type, $this->eventTypes(), true)) {
            return null;
        }
        $eventId = $this->idOrNull(isset($raw['event_id']) ? (string) $raw['event_id'] : null);
        if ($eventId === null) {
            return null;
        }
        $name = $this->clip((string) ($raw['event_name'] ?? $raw['name'] ?? ''), 64);
        if ($type === 'event' && $name === '') {
            return null;
        }
        $props = $raw['props'] ?? [];
        if (!is_array($props) || array_is_list($props)) {
            $props = [];
        }
        $url = $this->browserPageUrl($raw);
        if ($url === null) {
            return null;
        }
        $hit = [
            'kind' => 'event',
            'event_id' => $eventId,
            'type' => $type,
            'props' => $props === [] ? new \stdClass() : $props,
        ];
        if ($url !== '') {
            $hit['url'] = $url;
        }
        if ($name !== '' && $name !== $type) {
            $hit['event_name'] = $name;
        }
        $pageId = $this->idOrNull(isset($raw['page_id']) && is_string($raw['page_id']) ? $raw['page_id'] : null);
        if ($pageId !== null) {
            $hit['page_id'] = $pageId;
        }
        $conversion = $this->clip((string) ($raw['conversion_key'] ?? ''), 64);
        if ($conversion !== '') {
            $hit['conversion_key'] = $conversion;
        }
        if (isset($raw['value']) && is_numeric($raw['value']) && is_finite((float) $raw['value'])) {
            $hit['value'] = (float) $raw['value'];
        }
        $currency = strtoupper($this->clip((string) ($raw['currency'] ?? ''), 3));
        if (preg_match('/^[A-Z]{3}$/', $currency) === 1) {
            $hit['currency'] = $currency;
        }
        $transaction = $this->clip((string) ($raw['transaction_id'] ?? ''), 128);
        if ($transaction !== '') {
            $hit['transaction_id'] = $transaction;
        }
        if (is_array($raw['user'] ?? null)) {
            $user = $this->userBlock($raw['user']);
            if ($user !== []) {
                $hit['user'] = $user;
            }
        }
        return $this->withBrowserFacts($hit, $raw);
    }

    /**
     * Copies screen, viewport, and timezone from the browser payload.
     *
     * @param array<string, mixed> $hit Hit being built
     * @param array<string, mixed> $raw Browser payload
     * @return array<string, mixed>
     */
    private function withBrowserFacts(array $hit, array $raw): array
    {
        foreach (['screen' => 16, 'viewport' => 16, 'timezone' => 64] as $key => $max) {
            if (!isset($raw[$key]) || !is_string($raw[$key])) {
                continue;
            }
            $value = $this->clip($raw[$key], $max);
            if ($value !== '') {
                $hit[$key] = $value;
            }
        }
        $consent = is_array($raw['consent'] ?? null) ? $this->normalizeConsent($raw['consent']) : $this->cookieConsent();
        if ($consent !== null) {
            $hit['consent'] = $consent;
        }
        if (isset($raw['age_ms']) && is_numeric($raw['age_ms'])) {
            $age = (int) $raw['age_ms'];
            if ($age >= 0 && $age <= 30 * 86400 * 1000) {
                $hit['age_ms'] = $age;
            }
        }
        return $hit;
    }

    /**
     * Adds the time, the capture source, and the client block.
     *
     * @param array<string, mixed> $hit Hit being built
     * @param string $capture `server` or `browser`
     * @return array<string, mixed>|null Null when this site has no key
     */
    private function decorate(array $hit, string $capture, ?Site $site = null, ?SiteSettings $settings = null): ?array
    {
        $site ??= $this->resolveSite();
        if ($site === null) {
            return null;
        }
        $settings ??= $this->settingsFor($site);
        if ($this->resolvedIngestKey($site, $settings) === '') {
            return null;
        }
        $now = (int) round(microtime(true) * 1000);
        $age = $hit['age_ms'] ?? null;
        unset($hit['age_ms']);
        $hit['occurred_at'] = is_int($age) ? max(0, $now - $age) : $now;
        $hit['is_internal'] = $this->isInternal();
        $hit['capture'] = $capture === 'server' ? 'server' : 'browser';
        $hit['client'] = $this->clientBlock($settings, $site);
        if (!isset($hit['consent'])) {
            $consent = $this->cookieConsent();
            if ($consent !== null) {
                $hit['consent'] = $consent;
            }
        }
        $hit = $this->applyConsentOverrides($hit, $settings);
        if (isset($hit['props']) && $hit['props'] === []) {
            $hit['props'] = new \stdClass();
        }
        return $this->stampSite($hit, $site);
    }

    /**
     * Marks the row with the site that must send it. The outbox strips `_local` before the POST.
     *
     * @param array<string, mixed> $hit
     * @return array<string, mixed>
     */
    private function stampSite(array $hit, Site $site): array
    {
        $local = is_array($hit['_local'] ?? null) ? $hit['_local'] : [];
        $local['site'] = strtolower($site->uid);
        $hit['_local'] = $local;
        return $hit;
    }

    /**
     * IP, user agent, language, and the visitor cookie already on this request.
     * A cookie added to the response in this same request is not included.
     *
     * @return array<string, mixed>
     */
    private function clientBlock(SiteSettings $settings, ?Site $site = null): array
    {
        $request = Craft::$app->getRequest();
        $cookies = [];
        $visitor = $this->cookieValue($this->cookieName($settings, $site), 128, $settings, $site);
        if ($visitor !== '') {
            $cookies['nb_vid'] = $visitor;
        }
        $block = [
            'ip' => $this->clip((string) $request->getUserIP(), 45),
            'user_agent' => $this->clip((string) $request->getUserAgent(), 512),
            'accept_language' => $this->clip((string) $request->getHeaders()->get('Accept-Language', ''), 255),
        ];
        if ($cookies !== []) {
            $block['cookies'] = $cookies;
        }
        return $block;
    }

    /**
     * Reads one cookie from the incoming request.
     * The visitor cookie is set by this plugin and validated by Craft.
     * `nb_consent` is written by the browser script, so Craft cannot validate it.
     *
     * @param string $name Cookie name
     * @param int $max Maximum length
     * @return string Empty when the cookie is missing or not usable
     */
    private function cookieValue(string $name, int $max, ?SiteSettings $settings = null, ?Site $site = null): string
    {
        $visitorName = $settings !== null ? $this->cookieName($settings, $site) : $this->visitorCookieName();
        if ($name === $visitorName) {
            $value = (string) Craft::$app->getRequest()->getCookies()->getValue($name, '');
        } else {
            $value = isset($_COOKIE[$name]) && is_string($_COOKIE[$name]) ? $_COOKIE[$name] : '';
        }
        if ($value === '' || strlen($value) > $max || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            return '';
        }
        return $value;
    }

    /**
     * Last banner decision from the `nb_consent` cookie, or null when there is none.
     * A server hit such as a Formie submit carries it, so it does not arrive without consent.
     *
     * @return array<string, mixed>|null
     */
    public function cookieConsent(): ?array
    {
        $raw = $this->cookieValue($this->consentCookieName(), 4096);
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode(rawurldecode($raw), true);
        if (!is_array($decoded)) {
            return null;
        }
        $consent = $this->normalizeConsent($decoded);
        if (!isset($consent['source'])) {
            $consent['source'] = 'cookie';
        }
        return $consent;
    }

    /**
     * Signal for nerditbetter's own analysis: the `nerditbetter` vendor, else `analytics_storage`.
     *
     * @param array<string, mixed>|null $consent
     */
    public function analyticsOf(?array $consent): string
    {
        if ($consent === null) {
            return 'unset';
        }
        $vendor = $consent['vendors']['nerditbetter'] ?? null;
        if ($vendor === 'granted' || $vendor === 'denied') {
            return $vendor;
        }
        $signal = $consent['analytics_storage'] ?? 'unset';
        return in_array($signal, ['granted', 'denied'], true) ? $signal : 'unset';
    }

    /**
     * Analytics state of this request when no hit names one: forced, or the consent cookie.
     */
    public function requestAnalytics(): string
    {
        $override = $this->signalOverride('analytics_storage');
        if ($override !== null) {
            return $override;
        }
        return $this->analyticsOf($this->cookieConsent());
    }

    /**
     * Replaces the signals an editor forced. Other signals stay as the hit reported them.
     *
     * @param array<string, mixed> $hit
     * @return array<string, mixed>
     */
    private function applyConsentOverrides(array $hit, SiteSettings $settings): array
    {
        $overrides = $settings->consentOverrides();
        if ($overrides === []) {
            return $hit;
        }
        $consent = is_array($hit['consent'] ?? null) ? $hit['consent'] : [];
        foreach ($overrides as $key => $value) {
            $consent[$key] = $value;
        }
        if (!isset($consent['source']) || !is_string($consent['source']) || $consent['source'] === '') {
            $consent['source'] = 'settings';
        }
        $hit['consent'] = $consent;
        return $hit;
    }

    /**
     * Event types the ingest accepts.
     *
     * @return list<string>
     */
    private function eventTypes(): array
    {
        return [
            'event',
            'identify',
            'consent',
            'form_start',
            'form_submit',
            'click',
            'phone_click',
            'email_click',
            'file_download',
            'outbound_click',
            'site_search',
            'video_start',
            'video_progress',
            'video_complete',
            'sign_up',
            'sign_in',
            'purchase',
        ];
    }

    private function shouldCapturePage(Request $request): bool
    {
        if (!$request->getIsGet() || $request->getIsCpRequest() || $request->getIsActionRequest() || $request->getIsAjax() || $request->getIsPreview() || $request->getIsLivePreview()) {
            return false;
        }
        $purpose = strtolower((string) $request->getHeaders()->get('Sec-Purpose', $request->getHeaders()->get('Purpose', '')));
        if (str_contains($purpose, 'prefetch')) {
            return false;
        }
        $path = $request->getPathInfo();
        if (str_starts_with($path, 'cpresources') || str_starts_with($path, 'actions/')) {
            return false;
        }
        return true;
    }

    private function isInternal(): bool
    {
        $user = Craft::$app->getUser()->getIdentity();
        return $user !== null && ($user->admin || $user->can('accessCp'));
    }

    /**
     * Keeps the four consent signals and drops anything else.
     *
     * @param array<string, mixed> $raw Consent payload
     * @return array<string, mixed>
     */
    private function normalizeConsent(array $raw): array
    {
        $consent = [];
        foreach (['analytics_storage', 'ad_storage', 'ad_user_data', 'ad_personalization'] as $key) {
            $value = $raw[$key] ?? 'unset';
            $consent[$key] = in_array($value, ['granted', 'denied', 'unset'], true) ? $value : 'unset';
        }
        if (isset($raw['source']) && is_string($raw['source'])) {
            $source = $this->clip($raw['source'], 64);
            if ($source !== '') {
                $consent['source'] = $source;
            }
        }
        if (isset($raw['version']) && is_numeric($raw['version'])) {
            $version = (int) $raw['version'];
            if ($version >= 0) {
                $consent['version'] = $version;
            }
        }
        $vendors = $this->normalizeVendors($raw['vendors'] ?? null);
        if ($vendors !== []) {
            $consent['vendors'] = $vendors;
        }
        return $consent;
    }

    /**
     * Same rules as the ingest: at most 32 keys of lowercase letters, digits, or `_`.
     * `unset` and anything else is dropped.
     *
     * @return array<string, string>
     */
    private function normalizeVendors(mixed $raw): array
    {
        if (!is_array($raw) || array_is_list($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $key => $value) {
            if (count($out) >= 32) {
                break;
            }
            if (!is_string($key) || preg_match('/^[a-z0-9_]{1,32}$/', $key) !== 1) {
                continue;
            }
            if ($value === 'granted' || $value === 'denied') {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    private function setCookie(string $name, string $value, int $seconds): void
    {
        $site = $this->resolveSite();
        $secure = Craft::$app->getRequest()->getIsSecureConnection();
        Craft::$app->getResponse()->getCookies()->add(new Cookie([
            'name' => $name,
            'value' => $value,
            'expire' => time() + $seconds,
            'httpOnly' => true,
            'secure' => $secure,
            'sameSite' => Cookie::SAME_SITE_LAX,
            'path' => $site !== null ? $this->basePath($site) : '/',
        ]));
    }

    /**
     * Missing and blank become null. A value outside the range is false.
     */
    private function boundedInt(mixed $value, int $min, int $max): int|false|null
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            if (!is_float($value) || floor($value) !== $value) {
                return false;
            }
        }
        $number = (int) $value;
        if ($number < $min || $number > $max) {
            return false;
        }
        return $number;
    }

    private function httpStatus(mixed $value): int
    {
        $status = is_numeric($value) ? (int) $value : 0;
        if ($status < 100 || $status > 599) {
            return 200;
        }
        return $status;
    }

    /**
     * An http(s) referrer, including other sites.
     */
    private function referrerUrl(string $url): string
    {
        $url = $this->clip($url, 2048);
        if ($url === '') {
            return '';
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
            return '';
        }
        return $url;
    }

    /**
     * Page URL from a browser hit.
     * An empty string means the hit named no URL. Null means the URL is not on this site
     * and the hit must not be forwarded without it.
     *
     * @param array<string, mixed> $raw Browser payload
     * @return string|null
     */
    private function browserPageUrl(array $raw): ?string
    {
        if (!isset($raw['url']) || !is_string($raw['url']) || $raw['url'] === '') {
            return '';
        }
        $url = $this->sameHostUrl($this->clip($raw['url'], 4096));
        return $url === '' ? null : $url;
    }

    /**
     * Origin of the current web request, used as the page URL of a server event.
     * The ingest allow-list sees this host. A console request has none.
     */
    private function requestOriginUrl(): string
    {
        $request = Craft::$app->getRequest();
        if (!$request instanceof Request) {
            return '';
        }
        $host = strtolower(rtrim(trim((string) $request->getHostName()), '.'));
        if ($host === '' || preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            return '';
        }
        return ($request->getIsSecure() ? 'https' : 'http') . '://' . $host . '/';
    }

    /**
     * Keeps a URL on a host that belongs to the current site.
     */
    private function sameHostUrl(string $url): string
    {
        if ($url === '') {
            return '';
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || !$this->hostAllowed($host)) {
            return '';
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
            return '';
        }
        $site = $this->resolveSite();
        if ($site !== null && !$this->urlMatchesSite($url, $site)) {
            return '';
        }
        return $url;
    }

    /**
     * Whether this URL belongs to this site, not to another site on the same host.
     */
    private function urlMatchesSite(string $url, Site $site): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }
        $path = $this->normalizedPath(parse_url($url, PHP_URL_PATH));
        $best = $this->bestSiteFor($host, $path, false, $site);
        if ($best === null) {
            $request = Craft::$app->getRequest();
            $requestHost = $request instanceof Request ? (string) $request->getHostName() : '';
            if ($requestHost !== '' && strcasecmp($host, $requestHost) === 0) {
                $best = $this->bestSiteFor($host, $path, true, $site);
            }
        }
        return $best !== null && $best->id === $site->id;
    }

    /**
     * Longest site base path that contains this path.
     * Hosts that do not match are skipped unless `$ignoreHost` is set.
     * An equal-length match prefers `$prefer`.
     */
    private function bestSiteFor(string $host, string $path, bool $ignoreHost, ?Site $prefer = null): ?Site
    {
        $best = null;
        $bestLength = -1;
        foreach (Craft::$app->getSites()->getAllSites() as $candidate) {
            if (!$ignoreHost) {
                $candidateHost = $this->siteHost($candidate);
                if ($candidateHost !== '' && strcasecmp($candidateHost, $host) !== 0) {
                    continue;
                }
            }
            $base = $this->basePath($candidate);
            if ($base !== '/' && !str_starts_with($path, $base)) {
                continue;
            }
            $length = strlen($base);
            if ($length > $bestLength || ($prefer !== null && $length === $bestLength && $candidate->id === $prefer->id)) {
                $best = $candidate;
                $bestLength = $length;
            }
        }
        return $best;
    }

    private function siteHost(Site $site): string
    {
        $host = parse_url((string) $site->getBaseUrl(), PHP_URL_HOST);
        return is_string($host) ? strtolower($host) : '';
    }

    private function normalizedPath(mixed $path): string
    {
        $path = is_string($path) ? '/' . trim($path, '/') : '/';
        return $path === '/' ? '/' : $path . '/';
    }

    /**
     * Whether another site on this host uses the same cookie name and a path that overlaps.
     */
    private function cookieNameCollides(Site $site, string $name): bool
    {
        $host = $this->siteHost($site);
        $path = $this->basePath($site);
        if ($host === '') {
            return false;
        }
        foreach (Craft::$app->getSites()->getAllSites() as $other) {
            if ($other->id === $site->id || $this->siteHost($other) !== $host || !$this->pathsOverlap($path, $this->basePath($other))) {
                continue;
            }
            if (strcasecmp($this->configuredCookieName($this->settingsFor($other)), $name) === 0) {
                return true;
            }
        }
        return false;
    }

    private function configuredCookieName(SiteSettings $settings): string
    {
        $name = trim($settings->visitorCookie);
        if (preg_match(Settings::VISITOR_COOKIE_PATTERN, $name) !== 1) {
            return Settings::DEFAULT_VISITOR_COOKIE;
        }
        return $name;
    }

    private function hasOverlappingSite(Site $site): bool
    {
        $host = $this->siteHost($site);
        $path = $this->basePath($site);
        if ($host === '') {
            return false;
        }
        foreach (Craft::$app->getSites()->getAllSites() as $other) {
            if ($other->id !== $site->id && $this->siteHost($other) === $host && $this->pathsOverlap($path, $this->basePath($other))) {
                return true;
            }
        }
        return false;
    }

    private function pathsOverlap(string $left, string $right): bool
    {
        return $left === $right || str_starts_with($left, $right) || str_starts_with($right, $left);
    }

    private function suffixedCookieName(string $name, string $handle): string
    {
        $suffix = '_' . $handle;
        $combined = $name . $suffix;
        if (strlen($combined) <= 64 && preg_match(Settings::VISITOR_COOKIE_PATTERN, $combined) === 1) {
            return $combined;
        }
        $room = 64 - strlen($suffix);
        if ($room >= 1) {
            $combined = substr($name, 0, $room) . $suffix;
            if (preg_match(Settings::VISITOR_COOKIE_PATTERN, $combined) === 1) {
                return $combined;
            }
        }
        $trimmed = substr($handle, 0, 64);
        return preg_match(Settings::VISITOR_COOKIE_PATTERN, $trimmed) === 1 ? $trimmed : Settings::DEFAULT_VISITOR_COOKIE;
    }

    /**
     * Whether this host belongs to the current site.
     * The request host is accepted as well, so a site base URL that uses an alias still matches.
     */
    public function hostAllowed(string $host): bool
    {
        if ($host === '') {
            return false;
        }
        $site = $this->resolveSite();
        if ($site !== null) {
            $siteHost = parse_url((string) $site->getBaseUrl(), PHP_URL_HOST);
            if (is_string($siteHost) && $siteHost !== '' && strcasecmp($host, $siteHost) === 0) {
                return true;
            }
        }
        $request = Craft::$app->getRequest();
        $requestHost = $request instanceof Request ? (string) $request->getHostName() : '';
        return $requestHost !== '' && strcasecmp($host, $requestHost) === 0;
    }

    private function envValue(string $name): string
    {
        return trim((string) (App::env($name) ?: ''));
    }

    private function isHttpUrl(string $url): bool
    {
        if ($url === '') {
            return false;
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($scheme) && in_array(strtolower($scheme), ['http', 'https'], true)
            && is_string($host) && $host !== '';
    }

    /**
     * Event name for a form: the title, then the handle.
     */
    private function formEventName(object $form): string
    {
        $title = $this->clip((string) ($form->title ?? ''), 64);
        if ($title !== '') {
            return $title;
        }
        return $this->clip((string) ($form->handle ?? ''), 64);
    }

    /**
     * Twelve lowercase letters or digits. Same shape as `newTrackingId` in the app.
     *
     * @return string
     */
    public static function newId(): string
    {
        $alphabet = '0123456789abcdefghijklmnopqrstuvwxyz';
        $id = '';
        for ($i = 0; $i < 12; $i++) {
            $id .= $alphabet[random_int(0, 35)];
        }
        return $id;
    }

    /**
     * Whether the value is a twelve-character tracking id.
     *
     * @param string $value Candidate id
     * @return bool
     */
    public static function isId(string $value): bool
    {
        return preg_match('/^[0-9a-z]{12}$/', strtolower(trim($value))) === 1;
    }

    private function idOrNull(?string $value): ?string
    {
        if ($value === null || $value === '' || !self::isId($value)) {
            return null;
        }
        return strtolower(trim($value));
    }

    /**
     * Unique Formie field handles for the shared contact mapping.
     *
     * @return list<array{label: string, value: string}>
     */
    public function formFieldChoices(): array
    {
        if (!class_exists(\verbb\formie\elements\Form::class)) {
            return [];
        }
        $forms = \verbb\formie\elements\Form::find()->status(null)->orderBy('title asc')->all();
        /** @var array<string, array<string, true>> $labelsByHandle */
        $labelsByHandle = [];
        foreach ($forms as $form) {
            if (!is_object($form)) {
                continue;
            }
            foreach ($this->formFields($form) as $field) {
                if (!isset($field->handle)) {
                    continue;
                }
                $fieldHandle = Settings::fieldHandle((string) $field->handle);
                if ($fieldHandle === '') {
                    continue;
                }
                $type = substr(strrchr($field::class, '\\') ?: '', 1);
                if (in_array($type, ['Html', 'Heading', 'Section', 'Summary', 'Password', 'Payment', 'Signature'], true)) {
                    continue;
                }
                $label = trim((string) ($field->label ?? ''));
                if (!isset($labelsByHandle[$fieldHandle])) {
                    $labelsByHandle[$fieldHandle] = [];
                }
                if ($label !== '' && strcasecmp($label, $fieldHandle) !== 0) {
                    $labelsByHandle[$fieldHandle][$label] = true;
                }
            }
        }
        $options = [];
        foreach ($labelsByHandle as $handle => $labels) {
            $names = array_keys($labels);
            $text = $names === [] ? $handle : implode(' / ', $names) . ' (' . $handle . ')';
            $options[] = ['label' => $text, 'value' => $handle];
        }
        usort($options, static fn(array $a, array $b): int => strcasecmp($a['label'], $b['label']));
        return $options;
    }

    /**
     * Keeps the contact fields the ingest accepts.
     *
     * @param array<string, mixed> $raw Contact payload
     * @return array<string, mixed>
     */
    private function userBlock(array $raw): array
    {
        $limits = [
            'email' => 320,
            'phone' => 32,
            'first_name' => 255,
            'last_name' => 255,
            'company' => 255,
            'job_title' => 255,
            'city' => 128,
            'postal_code' => 16,
            'region' => 128,
            'external_id' => 128,
        ];
        $user = [];
        foreach ($limits as $key => $max) {
            if (!isset($raw[$key]) || !is_string($raw[$key])) {
                continue;
            }
            $value = $this->clip($raw[$key], $max);
            if ($value !== '') {
                $user[$key] = $value;
            }
        }
        if (isset($raw['country']) && is_string($raw['country'])) {
            $country = strtoupper(trim($raw['country']));
            if (preg_match('/^[A-Z]{2}$/', $country) === 1) {
                $user['country'] = $country;
            }
        }
        if (isset($raw['traits']) && is_array($raw['traits']) && !array_is_list($raw['traits'])) {
            $user['traits'] = $raw['traits'];
        }
        return $user;
    }

    /**
     * Contact details this submission may send, and the form fields they came from.
     * A role set to omit is left out. Every form field that is not one of these roles stays out.
     * Company, job title, place, and country come only from an explicit handle. Country is an ISO-2 code.
     *
     * @return array{user: array<string, string>, fields: array<string, mixed>}
     */
    private function formContact(object $submission, object $form, SiteSettings $settings): array
    {
        $empty = ['user' => [], 'fields' => []];
        if (!method_exists($submission, 'getFieldValue')) {
            return $empty;
        }
        $mapped = $this->mappedFormUser($submission, $form, $settings->getFormUserFields());
        $user = $mapped['user'];
        $origins = $mapped['origins'];
        foreach ($this->formFields($form) as $field) {
            if (!isset($field->handle)) {
                continue;
            }
            $handle = Settings::fieldHandle((string) $field->handle);
            if ($handle === '' || $handle === Settings::FORM_FIELD_OMIT) {
                continue;
            }
            $value = $submission->getFieldValue((string) $field->handle);
            $class = $field::class;
            if (str_ends_with($class, '\\Email')) {
                $email = $this->clip(is_string($value) ? $value : '', 320);
                if ($email !== '' && !$mapped['email'] && !isset($user['email'])) {
                    $user['email'] = $email;
                    $origins['email'] = $handle;
                }
            } elseif (str_ends_with($class, '\\Phone')) {
                $phone = $this->clip($this->phoneString($value), 32);
                if ($phone !== '' && !$mapped['phone'] && !isset($user['phone'])) {
                    $user['phone'] = $phone;
                    $origins['phone'] = $handle;
                }
            } elseif (str_ends_with($class, '\\Name')) {
                $name = $this->personName($value);
                if ($name['first'] !== '' && !$mapped['firstName'] && !isset($user['first_name'])) {
                    $user['first_name'] = $this->clip($name['first'], 255);
                    $origins['first_name'] = $handle;
                }
                if ($name['last'] !== '' && !$mapped['lastName'] && !isset($user['last_name'])) {
                    $user['last_name'] = $this->clip($name['last'], 255);
                    $origins['last_name'] = $handle;
                }
                if ($name['first'] === '' && $name['last'] === '' && $name['full'] !== '' && !$mapped['firstName'] && !isset($user['first_name'])) {
                    $user['first_name'] = $this->clip($name['full'], 255);
                    $origins['first_name'] = $handle;
                }
            }
        }
        return [
            'user' => $user,
            'fields' => $this->contactFields($user, $origins, $mapped['classes']),
        ];
    }

    /**
     * Values from the fields chosen in the plugin settings.
     * An empty choice detects the first matching field. Any chosen handle or omit does not.
     *
     * @param array{email: string, phone: string, firstName: string, lastName: string, company: string, jobTitle: string, city: string, postalCode: string, region: string, country: string} $map
     * @return array{user: array<string, string>, origins: array<string, string>, classes: array<string, string>, email: bool, phone: bool, firstName: bool, lastName: bool}
     */
    private function mappedFormUser(object $submission, object $form, array $map): array
    {
        $present = [];
        foreach ($this->formFields($form) as $field) {
            if (!isset($field->handle)) {
                continue;
            }
            $handle = Settings::fieldHandle((string) $field->handle);
            if ($handle === '' || $handle === Settings::FORM_FIELD_OMIT) {
                continue;
            }
            $present[$handle] = $field::class;
        }
        $user = [];
        $origins = [];
        $emailChoice = (string) ($map['email'] ?? '');
        $phoneChoice = (string) ($map['phone'] ?? '');
        $firstChoice = (string) ($map['firstName'] ?? '');
        $lastChoice = (string) ($map['lastName'] ?? '');
        $emailHandle = $this->mappedHandle($present, $emailChoice);
        $phoneHandle = $this->mappedHandle($present, $phoneChoice);
        $firstHandle = $this->mappedHandle($present, $firstChoice);
        $lastHandle = $this->mappedHandle($present, $lastChoice);
        $companyHandle = $this->mappedHandle($present, (string) ($map['company'] ?? ''));
        if ($emailHandle !== '') {
            $email = $this->clip($this->scalarField($submission, $emailHandle), 320);
            if ($email !== '') {
                $user['email'] = $email;
                $origins['email'] = $emailHandle;
            }
        }
        if ($phoneHandle !== '') {
            $phone = $this->clip($this->phoneString($this->fieldValue($submission, $phoneHandle)), 32);
            if ($phone !== '') {
                $user['phone'] = $phone;
                $origins['phone'] = $phoneHandle;
            }
        }
        if ($firstHandle !== '') {
            $first = $this->clip($this->namePart($submission, $firstHandle, 'first'), 255);
            if ($first !== '') {
                $user['first_name'] = $first;
                $origins['first_name'] = $firstHandle;
            }
        }
        if ($lastHandle !== '') {
            $last = $this->clip($this->namePart($submission, $lastHandle, 'last'), 255);
            if ($last !== '') {
                $user['last_name'] = $last;
                $origins['last_name'] = $lastHandle;
            }
        }
        if ($companyHandle !== '') {
            $company = $this->clip($this->scalarField($submission, $companyHandle), 255);
            if ($company !== '') {
                $user['company'] = $company;
                $origins['company'] = $companyHandle;
            }
        }
        $this->putMapped($user, $origins, $submission, $present, (string) ($map['jobTitle'] ?? ''), 'job_title', 255);
        $this->putMapped($user, $origins, $submission, $present, (string) ($map['city'] ?? ''), 'city', 128);
        $this->putMapped($user, $origins, $submission, $present, (string) ($map['postalCode'] ?? ''), 'postal_code', 16);
        $this->putMapped($user, $origins, $submission, $present, (string) ($map['region'] ?? ''), 'region', 128);
        $countryHandle = $this->mappedHandle($present, (string) ($map['country'] ?? ''));
        if ($countryHandle !== '') {
            $country = strtoupper(trim($this->scalarField($submission, $countryHandle)));
            if (preg_match('/^[A-Z]{2}$/', $country) === 1) {
                $user['country'] = $country;
                $origins['country'] = $countryHandle;
            }
        }
        return [
            'user' => $user,
            'origins' => $origins,
            'classes' => $present,
            'email' => $emailChoice !== '',
            'phone' => $phoneChoice !== '',
            'firstName' => $firstChoice !== '',
            'lastName' => $lastChoice !== '',
        ];
    }

    /**
     * Form values that were actually accepted, keyed by the Formie handle they came from.
     * A Name field keeps only the parts that were allowed.
     *
     * @param array<string, string> $user
     * @param array<string, string> $origins User key to form handle.
     * @param array<string, string> $classes Handle to field class.
     * @return array<string, mixed>
     */
    private function contactFields(array $user, array $origins, array $classes): array
    {
        $fields = [];
        foreach ($origins as $key => $handle) {
            if ($handle === '' || !isset($user[$key]) || $user[$key] === '') {
                continue;
            }
            $class = $classes[$handle] ?? '';
            if (str_ends_with($class, '\\Name') && ($key === 'first_name' || $key === 'last_name')) {
                if (!isset($fields[$handle]) || !is_array($fields[$handle])) {
                    $fields[$handle] = [];
                }
                $fields[$handle][$key === 'first_name' ? 'firstName' : 'lastName'] = $user[$key];
                continue;
            }
            $fields[$handle] = $user[$key];
        }
        return $fields;
    }

    /**
     * A chosen handle that exists on this form, or an empty string.
     * Omit, automatic, and secret fields do not resolve here.
     *
     * @param array<string, string> $present Handle to field class.
     */
    private function mappedHandle(array $present, string $choice): string
    {
        if ($choice === '' || $choice === Settings::FORM_FIELD_OMIT || !isset($present[$choice])) {
            return '';
        }
        if ($this->blocksFieldClass($present[$choice])) {
            return '';
        }
        return $choice;
    }

    private function blocksFieldClass(string $class): bool
    {
        return str_ends_with($class, '\\Password')
            || str_ends_with($class, '\\Payment')
            || str_ends_with($class, '\\Signature');
    }

    /**
     * Writes one mapped contact field when the form has a value for it.
     *
     * @param array<string, string> $user Contact values
     * @param array<string, string> $origins Field handle that supplied each value
     * @param array<string, string> $present Handle to field class
     * @param object $submission Formie submission element
     * @param string $handle Chosen field handle
     * @param string $key Contact role
     * @param int $max Maximum length
     * @return void
     */
    private function putMapped(array &$user, array &$origins, object $submission, array $present, string $handle, string $key, int $max): void
    {
        $handle = $this->mappedHandle($present, $handle);
        if ($handle === '') {
            return;
        }
        $value = $this->clip($this->scalarField($submission, $handle), $max);
        if ($value !== '') {
            $user[$key] = $value;
            $origins[$key] = $handle;
        }
    }

    private function scalarField(object $submission, string $handle): string
    {
        $value = $this->fieldValue($submission, $handle);
        return is_string($value) ? trim($value) : '';
    }

    /**
     * Text for a mapped name. A plain text field is used as a whole. A Name field contributes one part.
     */
    private function namePart(object $submission, string $handle, string $part): string
    {
        $value = $this->fieldValue($submission, $handle);
        if (is_string($value)) {
            return trim($value);
        }
        $name = $this->personName($value);
        if ($part === 'first') {
            return $name['first'] !== '' ? $name['first'] : $name['full'];
        }
        return $name['last'];
    }

    private function fieldValue(object $submission, string $handle): mixed
    {
        try {
            return $submission->getFieldValue($handle);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Custom fields of a form, without groups and repeaters.
     *
     * @param object $form Formie form element
     * @return list<object>
     */
    private function formFields(object $form): array
    {
        $fields = [];
        if (method_exists($form, 'getFieldsRecursively')) {
            $fields = $form->getFieldsRecursively();
        } elseif (method_exists($form, 'getCustomFields')) {
            $custom = $form->getCustomFields();
            $fields = is_array($custom) ? $custom : [];
        }
        if (!is_array($fields)) {
            return [];
        }
        $out = [];
        foreach ($fields as $field) {
            if (!is_object($field)) {
                continue;
            }
            $class = $field::class;
            if (str_ends_with($class, '\\Group') || str_ends_with($class, '\\Repeater')) {
                continue;
            }
            $out[] = $field;
        }
        return $out;
    }

    private function phoneString(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }
        if (is_object($value) && method_exists($value, '__toString')) {
            return trim((string) $value);
        }
        return '';
    }

    /**
     * First name, last name, and the full name from a Formie Name field.
     *
     * @param mixed $value Field value
     * @return array{first: string, last: string, full: string}
     */
    private function personName(mixed $value): array
    {
        if (is_object($value) && method_exists($value, 'toArray')) {
            $asArray = $value->toArray();
            if (is_array($asArray)) {
                $value = $asArray;
            }
        }
        $first = '';
        $last = '';
        $full = '';
        if (is_array($value)) {
            $first = trim((string) ($value['firstName'] ?? ''));
            $last = trim((string) ($value['lastName'] ?? ''));
            $full = trim((string) ($value['name'] ?? ''));
        }
        return ['first' => $first, 'last' => $last, 'full' => $full];
    }

    private function clip(string $value, int $max): string
    {
        $clean = preg_replace('/[\x00-\x1f\x7f]/', '', trim($value));
        $clean = is_string($clean) ? $clean : '';
        if (mb_strlen($clean) > $max) {
            return mb_substr($clean, 0, $max);
        }
        return $clean;
    }
}
