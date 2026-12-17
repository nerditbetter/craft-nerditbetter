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
use craft\web\Controller;
use craft\web\Request;
use nerditbetter\craft\Plugin;
use yii\web\Response;

/**
 * Same-origin collect endpoint at `{siteBaseUrl}/actions/nerditbetter/pulse`.
 * The browser does not learn the ingest key, and a successful post has an empty body.
 * The visitor cookie is attached to this response or to a later page, never described in JSON.
 * Delivery to the ingest happens after the response.
 *
 * @author Markus Antoni
 */
class PulseController extends Controller
{
    /**
     * @var array|int|bool Anonymous actions. The collect endpoint is public.
     */
    protected array|int|bool $allowAnonymous = ['index'];

    /**
     * Turns off CSRF validation for the collect action.
     *
     * The browser post has no CSRF token. The action checks the site origin instead.
     *
     * @param \yii\base\Action $action The action to be executed
     * @return bool
     */
    public function beforeAction($action): bool
    {
        $this->enableCsrfValidation = false;
        return parent::beforeAction($action);
    }

    /**
     * Accepts one collect post from the site and stores it.
     *
     * The response body stays empty. The status is the only signal.
     *
     * @return Response
     */
    public function actionIndex(): Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();
        if (!$request instanceof Request || !$this->browserPostAllowed($request)) {
            return $this->blank(400);
        }

        $plugin = Plugin::getInstance();
        $capture = $plugin->getCapture();
        if (!$capture->websiteTrackingEnabled()) {
            return $this->blank(204);
        }

        $raw = (string) $request->getRawBody();
        if (strlen($raw) > 32 * 1024) {
            return $this->blank(413);
        }

        $body = json_decode($raw, true);
        if (!is_array($body) || !isset($body['hits']) || !is_array($body['hits']) || count($body['hits']) > 10) {
            return $this->blank(400);
        }

        $outbox = $plugin->getOutbox();
        $reportsDenial = false;
        $current = '';
        $hitIds = [];
        foreach ($body['hits'] as $hit) {
            if (!is_array($hit)) {
                continue;
            }
            $built = $capture->browserHit($hit);
            if ($built === null) {
                continue;
            }
            $analytics = is_array($built['consent'] ?? null) ? $capture->analyticsOf($built['consent']) : 'unset';
            if (!$outbox->push($built)) {
                continue;
            }
            $hitId = (string) ($built['page_id'] ?? $built['event_id'] ?? '');
            if ($hitId !== '') {
                $hitIds[] = $hitId;
            }
            if ($analytics === 'denied') {
                $reportsDenial = true;
            }
            if ($analytics !== 'unset') {
                $current = $analytics;
            }
        }
        if ($current === '') {
            $current = $capture->requestAnalytics();
        }

        // The cookie is set here only when the ingest has already answered.
        // Otherwise the next page response sets it. The body stays empty.
        if ($reportsDenial) {
            $capture->clearVisitorCookie();
        } elseif ($current === 'granted') {
            $outbox->attachVisitorCookie($hitIds);
        }

        return $this->blank(204);
    }

    /**
     * JSON from this site. A cross-site post is refused before it touches the buffer.
     *
     * @param Request $request Current web request
     * @return bool
     */
    private function browserPostAllowed(Request $request): bool
    {
        $type = strtolower((string) $request->getContentType());
        if (!str_contains($type, 'json')) {
            return false;
        }
        $fetch = strtolower((string) $request->getHeaders()->get('Sec-Fetch-Site', ''));
        if ($fetch !== '' && !in_array($fetch, ['same-origin', 'same-site', 'none'], true)) {
            return false;
        }
        $origin = (string) $request->getOrigin();
        if ($origin === '' || strtolower($origin) === 'null') {
            return $fetch === '' || $fetch === 'same-origin' || $fetch === 'none';
        }
        $host = parse_url($origin, PHP_URL_HOST);
        return is_string($host) && Plugin::getInstance()->getCapture()->hostAllowed($host);
    }

    /**
     * Empty response. A successful collect is 204 No Content.
     *
     * @param int $status HTTP status
     * @return Response
     */
    private function blank(int $status): Response
    {
        $response = Craft::$app->getResponse();
        $response->format = Response::FORMAT_RAW;
        $response->data = '';
        $response->content = '';
        $response->setStatusCode($status);
        $response->headers->set('Cache-Control', 'no-store');
        if ($status === 204) {
            $response->headers->remove('Content-Type');
            $response->headers->set('Content-Length', '0');
            // PHP otherwise adds its default text/html type to a header-less 204.
            ini_set('default_mimetype', '');
        }
        return $response;
    }
}
