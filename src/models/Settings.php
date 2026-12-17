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
use craft\helpers\StringHelper;

/**
 * Plugin settings. Each Craft site keeps its own tracking settings.
 *
 * @author Markus Antoni
 */
class Settings extends Model
{
    public const DEFAULT_VISITOR_COOKIE = 'nerditbetter';

    /** Cookie names the browser will store. Letters, digits, underscore, hyphen. */
    public const VISITOR_COOKIE_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    /**
     * Sentinel stored when a role must not be sent.
     * An empty string still means automatic detection for email, phone, and name.
     */
    public const FORM_FIELD_OMIT = '-';

    /**
     * @var array<string, SiteSettings>
     */
    private array $sites = [];

    /**
     * Site UIDs present in the latest {@see setSites()} call.
     * Saving validates these and leaves every other site untouched.
     *
     * @var list<string>
     */
    private array $postedSiteUids = [];

    /**
     * Email is detected from the first email field. Every other role is omitted.
     *
     * @return array{email: string, phone: string, firstName: string, lastName: string, company: string, jobTitle: string, city: string, postalCode: string, region: string, country: string}
     */
    public static function defaultFormUserFields(): array
    {
        return [
            'email' => '',
            'phone' => self::FORM_FIELD_OMIT,
            'firstName' => self::FORM_FIELD_OMIT,
            'lastName' => self::FORM_FIELD_OMIT,
            'company' => self::FORM_FIELD_OMIT,
            'jobTitle' => self::FORM_FIELD_OMIT,
            'city' => self::FORM_FIELD_OMIT,
            'postalCode' => self::FORM_FIELD_OMIT,
            'region' => self::FORM_FIELD_OMIT,
            'country' => self::FORM_FIELD_OMIT,
        ];
    }

    /**
     * A Formie handle, the omit sentinel, or an empty string when the value is neither.
     * An empty string means automatic detection for email, phone, and name.
     */
    public static function fieldHandle(string $value): string
    {
        $handle = trim($value);
        if ($handle === self::FORM_FIELD_OMIT) {
            return self::FORM_FIELD_OMIT;
        }
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $handle) !== 1) {
            return '';
        }
        return $handle;
    }

    /**
     * @inheritdoc
     */
    public function attributes(): array
    {
        return ['sites'];
    }

    /**
     * Project config stores one plain array per site UID.
     *
     * @param array<int, string> $fields
     * @param array<int, string> $expand
     * @param bool $recursive
     * @return array<string, mixed>
     */
    public function toArray(array $fields = [], array $expand = [], $recursive = true): array
    {
        unset($expand, $recursive);
        if ($fields !== [] && !in_array('sites', $fields, true)) {
            return [];
        }
        $sites = [];
        foreach ($this->sites as $uid => $site) {
            $sites[$uid] = $site->toArray();
        }
        return ['sites' => $sites];
    }

    /**
     * @return array<string, SiteSettings>
     */
    public function getSites(): array
    {
        return $this->sites;
    }

    public function getSite(string $uid): ?SiteSettings
    {
        return $this->sites[strtolower($uid)] ?? null;
    }

    /**
     * Merges the posted sites into the map already loaded from the project config.
     * An empty ingest key clears the key for that site. Sites missing from the post stay as they are.
     *
     * @param mixed $value Posted sites, or the map stored in the project config
     */
    public function setSites(mixed $value): void
    {
        if (!is_array($value)) {
            $this->postedSiteUids = [];
            return;
        }
        $posted = [];
        foreach ($value as $uid => $row) {
            if (!is_string($uid) || !StringHelper::isUUID($uid)) {
                continue;
            }
            $uid = strtolower($uid);
            if (Craft::$app->getSites()->getSiteByUid($uid) === null) {
                continue;
            }
            $posted[] = $uid;
            $previous = $this->sites[$uid] ?? null;
            if ($row instanceof SiteSettings) {
                $this->sites[$uid] = $row;
                continue;
            }
            if (!is_array($row)) {
                continue;
            }
            $site = new SiteSettings();
            $site->setAttributes($row, false);
            if (!array_key_exists('ingestKey', $row) && $previous !== null) {
                $site->setIngestKey($previous->getIngestKey());
            }
            $this->sites[$uid] = $site;
        }
        $this->postedSiteUids = $posted;
    }

    /**
     * @inheritdoc
     */
    public function rules(): array
    {
        return [
            [['sites'], 'safe'],
            [['sites'], 'validateSites', 'skipOnEmpty' => false],
        ];
    }

    /**
     * @param string $attribute Attribute name Yii passes in
     * @param mixed $params Unused validator params
     */
    public function validateSites(string $attribute, mixed $params = null): void
    {
        unset($attribute, $params);
        foreach ($this->postedSiteUids as $uid) {
            $site = $this->sites[$uid] ?? null;
            if ($site === null || $site->validate()) {
                continue;
            }
            $craftSite = Craft::$app->getSites()->getSiteByUid($uid);
            $label = $craftSite !== null ? $craftSite->getName() : $uid;
            $this->addError('sites', Craft::t('nerditbetter', '"{site}" needs attention.', ['site' => $label]));
        }
    }
}
