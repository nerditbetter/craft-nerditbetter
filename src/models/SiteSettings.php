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

namespace nerditbetter\craft\models;

use Craft;
use craft\base\Model;

/**
 * Tracking settings for one Craft site.
 *
 * @author Markus Antoni
 */
class SiteSettings extends Model
{
    /** Empty means the installation default from `config/nerditbetter.php`. */
    public string $ingestUrl = '';

    /** Enables the website script, collect endpoint, and visitor cookie handling. */
    public bool $active = true;

    /** Includes page views, engagement, Web Vitals (if enabled), and session replay. */
    public bool $capturePageview = true;

    public bool $captureFormieSubmit = true;

    /** Loads the field Web Vitals script after the page has loaded. Off until a site turns it on. */
    public bool $captureWebVitals = false;

    /** First-party cookie that identifies the visitor across sessions. */
    public string $visitorCookie = Settings::DEFAULT_VISITOR_COOKIE;

    /**
     * Per-signal override. `banner` keeps the page consent mode.
     * `granted` or `denied` replaces that one signal on every hit.
     */
    public string $analyticsStorage = 'banner';

    public string $adStorage = 'banner';

    public string $adUserData = 'banner';

    public string $adPersonalization = 'banner';

    /**
     * Formie field handles that may be sent with a form submit.
     *
     * @var array{email: string, phone: string, firstName: string, lastName: string, company: string, jobTitle: string, city: string, postalCode: string, region: string, country: string}
     */
    private array $formUserFields;

    private string $ingestKey = '';

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();
        if (!isset($this->formUserFields)) {
            $this->formUserFields = Settings::defaultFormUserFields();
        }
    }

    /**
     * @inheritdoc
     */
    public function attributes(): array
    {
        return array_merge(parent::attributes(), ['ingestKey', 'formUserFields']);
    }

    /**
     * @inheritdoc
     * @param array<int, string> $fields
     * @param array<int, string> $expand
     * @param bool $recursive
     * @return array<string, mixed>
     */
    public function toArray(array $fields = [], array $expand = [], $recursive = true): array
    {
        unset($fields, $expand, $recursive);
        return [
            'ingestKey' => $this->ingestKey,
            'ingestUrl' => $this->ingestUrl,
            'active' => $this->active,
            'capturePageview' => $this->capturePageview,
            'captureFormieSubmit' => $this->captureFormieSubmit,
            'captureWebVitals' => $this->captureWebVitals,
            'visitorCookie' => $this->visitorCookie,
            'analyticsStorage' => $this->analyticsStorage,
            'adStorage' => $this->adStorage,
            'adUserData' => $this->adUserData,
            'adPersonalization' => $this->adPersonalization,
            'formUserFields' => $this->getFormUserFields(),
        ];
    }

    /**
     * @return array{email: string, phone: string, firstName: string, lastName: string, company: string, jobTitle: string, city: string, postalCode: string, region: string, country: string}
     */
    public function getFormUserFields(): array
    {
        return $this->formUserFields;
    }

    /**
     * @param mixed $value Person field handles
     */
    public function setFormUserFields(mixed $value): void
    {
        $empty = Settings::defaultFormUserFields();
        if (!is_array($value)) {
            $this->formUserFields = $empty;
            return;
        }
        $out = $empty;
        foreach (array_keys($empty) as $role) {
            $out[$role] = Settings::fieldHandle((string) ($value[$role] ?? $empty[$role]));
        }
        $this->formUserFields = $out;
    }

    public function getIngestKey(): string
    {
        return $this->ingestKey;
    }

    /**
     * An empty value clears the stored key.
     */
    public function setIngestKey(string $value): void
    {
        $this->ingestKey = trim($value);
    }

    public function setIngestUrl(string $value): void
    {
        $this->ingestUrl = rtrim(trim($value), '/');
    }

    public function setActive(mixed $value): void
    {
        $this->active = self::toBool($value);
    }

    public function setCapturePageview(mixed $value): void
    {
        $this->capturePageview = self::toBool($value);
    }

    public function setCaptureFormieSubmit(mixed $value): void
    {
        $this->captureFormieSubmit = self::toBool($value);
    }

    public function setCaptureWebVitals(mixed $value): void
    {
        $this->captureWebVitals = self::toBool($value);
    }

    public function setVisitorCookie(string $value): void
    {
        $this->visitorCookie = trim($value);
    }

    /**
     * Signals forced on every hit. `banner` is omitted.
     *
     * @return array<string, string>
     */
    public function consentOverrides(): array
    {
        $out = [];
        foreach ([
            'analytics_storage' => $this->analyticsStorage,
            'ad_storage' => $this->adStorage,
            'ad_user_data' => $this->adUserData,
            'ad_personalization' => $this->adPersonalization,
        ] as $signal => $choice) {
            if ($choice === 'granted' || $choice === 'denied') {
                $out[$signal] = $choice;
            }
        }
        return $out;
    }

    /**
     * @inheritdoc
     */
    public function rules(): array
    {
        return [
            [['ingestKey'], 'string', 'max' => 128],
            [['ingestUrl'], 'string', 'max' => 2048],
            [['ingestUrl'], 'validateIngestUrl'],
            [['active', 'capturePageview', 'captureFormieSubmit', 'captureWebVitals'], 'boolean'],
            [['formUserFields'], 'safe'],
            [['visitorCookie'], 'default', 'value' => Settings::DEFAULT_VISITOR_COOKIE],
            [['visitorCookie'], 'required'],
            [['visitorCookie'], 'match', 'pattern' => Settings::VISITOR_COOKIE_PATTERN],
            [
                ['analyticsStorage', 'adStorage', 'adUserData', 'adPersonalization'],
                'in',
                'range' => ['banner', 'granted', 'denied'],
            ],
        ];
    }

    /**
     * Empty is the installation default. Any other value needs an http(s) host.
     *
     * @param string $attribute Attribute name Yii passes in
     * @param mixed $params Unused validator params
     */
    public function validateIngestUrl(string $attribute, mixed $params = null): void
    {
        unset($params);
        if ($this->ingestUrl === '') {
            return;
        }
        $scheme = parse_url($this->ingestUrl, PHP_URL_SCHEME);
        $host = parse_url($this->ingestUrl, PHP_URL_HOST);
        if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true) || !is_string($host) || $host === '') {
            $this->addError($attribute, Craft::t('nerditbetter', 'The ingest URL must start with http:// or https://.'));
        }
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true);
        }
        return false;
    }
}
