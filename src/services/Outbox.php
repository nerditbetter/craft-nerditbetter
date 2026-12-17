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
use craft\db\Query;
use craft\helpers\Db;
use DateTime;
use DateTimeZone;
use nerditbetter\craft\Plugin;
use Throwable;
use yii\db\Expression;

/**
 * Local event log. A web request only stores the row.
 * A separate process sends pending rows in batches, oldest first within each site.
 * Sent and rejected rows are kept, newest 200 per site.
 *
 * @author Markus Antoni
 */
class Outbox extends Component
{
    public const TABLE = '{{%nerditbetter_tracking_events}}';

    private const BATCH = 100;
    private const HISTORY = 200;
    private const CAP = 20000;
    private const MAX_BODY = 262144;
    private const MAX_STORED_RESPONSE = 60000;
    private const MAX_RETRY_WAIT = 86400;

    /** This request stored a row that still has to leave the site. */
    private bool $queued = false;

    /**
     * Appends one hit. Page updates share the page id, so the id is not unique.
     * Browser hits past the cap are dropped. A server hit, such as a form, is kept.
     *
     * @param array<string, mixed> $hit Collect payload
     * @return bool Whether the row was stored
     */
    public function push(array $hit): bool
    {
        if (!$this->tableExists()) {
            Craft::warning('Tracking event table is missing. Install the nerditbetter plugin.', __METHOD__);
            return false;
        }
        $kind = (string) ($hit['kind'] ?? '');
        $hitId = $kind === 'page' ? (string) ($hit['page_id'] ?? '') : (string) ($hit['event_id'] ?? '');
        if (!Capture::isId($hitId)) {
            return false;
        }
        $siteUid = '';
        if (isset($hit['_local']['site']) && is_string($hit['_local']['site'])) {
            $siteUid = strtolower($hit['_local']['site']);
        }
        if ($siteUid === '') {
            return false;
        }
        $hit['_local']['site'] = $siteUid;
        $serverEvent = ($hit['capture'] ?? '') === 'server' && $kind === 'event';
        if (!$serverEvent && $this->pendingCount($siteUid) >= self::CAP) {
            $this->queued = true;
            return false;
        }
        $encoded = json_encode($hit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            return false;
        }
        $now = Db::prepareDateForDb(new DateTime('now', new DateTimeZone('UTC')));
        Craft::$app->getDb()->createCommand()->insert(self::TABLE, [
            'eventId' => $hitId,
            'body' => $encoded,
            'status' => 'pending',
            'attempts' => 0,
            'dateCreated' => $now,
            'dateUpdated' => $now,
        ])->execute();
        $this->queued = true;
        return true;
    }

    /**
     * Sets the visitor cookie from a ready ingest instruction.
     * Hit ids from this request win. Otherwise the newest unfinished
     * instruction for this IP and browser, from the last 30 minutes, is used
     * when it is the only visitor id waiting. An existing cookie is left as it is.
     *
     * @param list<string> $hitIds Hit ids from this request
     * @return void
     */
    public function attachVisitorCookie(array $hitIds): void
    {
        if (!$this->tableExists() || !$this->hasInstructionColumn()) {
            return;
        }
        $capture = Plugin::getInstance()->getCapture();
        if ($capture->resolveSite() === null) {
            return;
        }
        $existing = trim((string) Craft::$app->getRequest()->getCookies()->getValue($capture->visitorCookieName(), ''));
        if ($existing !== '') {
            return;
        }
        foreach ($hitIds as $hitId) {
            if ($this->claimInstruction((string) $hitId) !== []) {
                return;
            }
        }
        $eventId = $this->matchingVisitorInstruction();
        if ($eventId !== null) {
            $this->claimInstruction($eventId);
        }
    }

    /**
     * Applies a stored cookie instruction for this hit and marks it done.
     * The browser confirms the cookie by sending it on a later request.
     *
     * @param string $hitId Hit id the browser just confirmed
     * @return list<array<string, mixed>>
     */
    public function claimInstruction(string $hitId): array
    {
        $site = Plugin::getInstance()->getCapture()->resolveSite();
        if ($site === null || !Capture::isId($hitId) || !$this->tableExists() || !$this->hasInstructionColumn()) {
            return [];
        }
        $row = (new Query())
            ->from(self::TABLE)
            ->where(['eventId' => strtolower($hitId), 'instructionDone' => false])
            ->andWhere(['not', ['instruction' => null]])
            ->andWhere($this->siteCondition($site->uid))
            ->orderBy(['id' => SORT_DESC])
            ->one();
        if (!is_array($row)) {
            return [];
        }
        $list = json_decode((string) ($row['instruction'] ?? ''), true);
        if (!is_array($list)) {
            return [];
        }
        $cookies = [];
        foreach ($list as $item) {
            if (!is_array($item) || ($item['type'] ?? '') !== 'cookie') {
                continue;
            }
            $value = (string) ($item['value'] ?? '');
            $maxAge = (int) ($item['maxAge'] ?? 0);
            if ($value === '' || $maxAge <= 0) {
                continue;
            }
            $cookies[] = [
                'type' => 'cookie',
                'id' => (string) ($item['id'] ?? ''),
                'value' => $value,
                'maxAge' => $maxAge,
            ];
        }
        if ($cookies === []) {
            return [];
        }
        $cookie = $cookies[array_key_last($cookies)];
        Plugin::getInstance()->getCapture()->setVisitorCookie($cookie['value'], $cookie['maxAge']);
        Craft::$app->getDb()->createCommand()->update(self::TABLE, [
            'instructionDone' => true,
            'dateUpdated' => Db::prepareDateForDb(new DateTime('now', new DateTimeZone('UTC'))),
        ], ['id' => $row['id']])->execute();
        return $cookies;
    }

    /**
     * Newest unfinished visitor instruction for this IP and browser.
     * Two different visitor ids in the window are left alone.
     */
    private function matchingVisitorInstruction(): ?string
    {
        $request = Craft::$app->getRequest();
        if (!method_exists($request, 'getUserIP') || !method_exists($request, 'getUserAgent')) {
            return null;
        }
        $site = Plugin::getInstance()->getCapture()->resolveSite();
        $ip = $this->clientToken((string) $request->getUserIP(), 45);
        $agent = $this->clientToken((string) $request->getUserAgent(), 512);
        if ($site === null || $ip === '' || $agent === '') {
            return null;
        }
        $since = Db::prepareDateForDb(new DateTime('-30 minutes', new DateTimeZone('UTC')));
        $rows = (new Query())
            ->select(['eventId', 'body', 'instruction'])
            ->from(self::TABLE)
            ->where(['instructionDone' => false])
            ->andWhere(['not', ['instruction' => null]])
            ->andWhere(['>=', 'dateUpdated', $since])
            ->andWhere($this->siteCondition($site->uid))
            ->orderBy(['id' => SORT_DESC])
            ->limit(40)
            ->all();

        $chosen = null;
        $value = null;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $body = json_decode((string) ($row['body'] ?? ''), true);
            $client = is_array($body) ? ($body['client'] ?? null) : null;
            if (!is_array($client)) {
                continue;
            }
            if ((string) ($client['ip'] ?? '') !== $ip || (string) ($client['user_agent'] ?? '') !== $agent) {
                continue;
            }
            $cookie = $this->instructionCookieValue((string) ($row['instruction'] ?? ''));
            $eventId = (string) ($row['eventId'] ?? '');
            if ($cookie === '' || !Capture::isId($eventId)) {
                continue;
            }
            if ($value === null) {
                $value = $cookie;
                $chosen = $eventId;
                continue;
            }
            if ($cookie !== $value) {
                return null;
            }
        }
        return $chosen;
    }

    private function instructionCookieValue(string $json): string
    {
        $list = json_decode($json, true);
        if (!is_array($list)) {
            return '';
        }
        $value = '';
        foreach ($list as $item) {
            if (!is_array($item) || ($item['type'] ?? '') !== 'cookie') {
                continue;
            }
            $candidate = (string) ($item['value'] ?? '');
            if ($candidate !== '') {
                $value = $candidate;
            }
        }
        return $value;
    }

    private function clientToken(string $value, int $max): string
    {
        $clean = preg_replace('/[\x00-\x1f\x7f]/', '', trim($value));
        $clean = is_string($clean) ? $clean : '';
        if (mb_strlen($clean) > $max) {
            return mb_substr($clean, 0, $max);
        }
        return $clean;
    }

    private function pendingCount(string $siteUid): int
    {
        return (int) (new Query())
            ->from(self::TABLE)
            ->where(['status' => 'pending'])
            ->andWhere($this->siteCondition($siteUid))
            ->count();
    }

    private function hasInstructionColumn(): bool
    {
        $schema = Craft::$app->getDb()->getTableSchema(self::TABLE, true);
        return $schema !== null && isset($schema->columns['instruction']);
    }


    /**
     * Starts the worker for a replay-cache refresh or new events ready to send.
     * A later request starts it again once a deferred row is ready.
     *
     * @param bool $refreshReplay Whether a page needs the replay cache refreshed
     * @return void
     */
    public function sendLater(bool $refreshReplay = false): void
    {
        if (!function_exists('exec') || (!$refreshReplay && (!$this->queued || !$this->hasDueHead()))) {
            return;
        }
        // A running sender drains batches until the table is quiet, including this row.
        $handle = $this->openLock();
        if ($handle === null) {
            return;
        }
        $this->releaseFlushLock($handle);

        $php = $this->phpBinary();
        $craft = Craft::getAlias('@root/craft');
        if (!is_string($craft) || !is_file($craft)) {
            Craft::warning('Tracking flush command is missing.', __METHOD__);
            return;
        }
        $flush = escapeshellarg($php) . ' ' . escapeshellarg($craft) . ' nerditbetter/outbox/flush';
        $log = Craft::$app->getPath()->getStoragePath() . DIRECTORY_SEPARATOR . 'nerditbetter' . DIRECTORY_SEPARATOR . 'flush.log';
        $output = [];
        $exitCode = 0;
        exec($this->detachedCommand($flush, $log), $output, $exitCode);
        if ($exitCode !== 0) {
            Craft::warning('Tracking flush did not start: ' . trim(implode("\n", $output)), __METHOD__);
        }
    }

    /**
     * Shell line that leaves the flush running after this request ends.
     * `setsid` starts a new session. A host without it ignores SIGHUP and
     * backgrounds the process, which is the same detachment.
     * Stderr stays in the storage log because the process outlives this request.
     */
    private function detachedCommand(string $flush, string $log): string
    {
        $background = $flush . ' >> ' . escapeshellarg($log) . ' 2>&1 < /dev/null &';
        if (is_executable('/usr/bin/setsid') || is_executable('/bin/setsid')) {
            return 'setsid ' . $background;
        }
        return 'sh -c ' . escapeshellarg('trap "" HUP; ' . $background);
    }

    /**
     * Lock held for the whole delivery. Null when another sender already holds it.
     *
     * @return resource|null
     */
    public function acquireFlushLock()
    {
        return $this->openLock();
    }

    /**
     * Releases the delivery lock.
     *
     * @param resource $handle Lock handle from {@see acquireFlushLock()}
     * @return void
     */
    public function releaseFlushLock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /**
     * Sends one batch per site to that site's ingest.
     * A site whose oldest row is waiting does not hold the other sites back.
     *
     * @return bool Whether the worker should try the next batch without waiting
     */
    public function flush(): bool
    {
        if (!$this->tableExists()) {
            return false;
        }
        $capture = Plugin::getInstance()->getCapture();
        $sites = Craft::$app->getSites()->getAllSites();
        $uids = [];
        foreach ($sites as $site) {
            $uids[] = $site->uid;
        }
        $this->rejectOrphaned($uids);

        $again = false;
        foreach ($sites as $site) {
            $settings = $capture->settingsFor($site);
            $key = $capture->resolvedIngestKey($site, $settings);
            if ($key === '') {
                continue;
            }
            if ($this->flushSite($site->uid, $site->handle, $capture->resolvedIngestUrl($site, $settings), $key)) {
                $again = true;
            }
        }
        return $again;
    }

    /**
     * Sends the oldest due hits of one site. A waiting head leaves that site alone.
     *
     * @return bool Whether this site still has a due row
     */
    private function flushSite(string $siteUid, string $siteHandle, string $url, string $key): bool
    {
        $now = Db::prepareDateForDb(new DateTime('now', new DateTimeZone('UTC')));
        $rows = $this->siteRows($siteUid);
        if ($rows === [] || $this->waiting($rows[0], $now)) {
            return false;
        }

        $progress = false;
        $chosen = [];
        $size = strlen('{"hits":[]}');
        foreach ($rows as $row) {
            if ($this->waiting($row, $now)) {
                break;
            }
            // Keep objects as objects. An associative decode turns {} into [] and the ingest rejects it.
            $decoded = json_decode((string) $row['body']);
            if (!$decoded instanceof \stdClass) {
                $this->finishRow((int) $row['id'], 'rejected', 0, 'invalid', null, null);
                $progress = true;
                continue;
            }
            unset($decoded->_local);
            $json = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($json)) {
                $this->finishRow((int) $row['id'], 'rejected', 0, 'invalid', null, null);
                $progress = true;
                continue;
            }
            $bytes = strlen($json) + ($chosen === [] ? 0 : 1);
            if ($size + $bytes > self::MAX_BODY) {
                if ($chosen === []) {
                    $this->finishRow((int) $row['id'], 'rejected', 413, 'payload_too_large', null, null);
                    $progress = true;
                    continue;
                }
                break;
            }
            $size += $bytes;
            $chosen[] = ['row' => $row, 'json' => $json];
        }
        if ($chosen === []) {
            if ($progress) {
                $this->prune();
            }
            return $progress && $this->siteHasDue($siteUid);
        }
        if (!$this->deliver($siteHandle, $url, $key, $chosen)) {
            return false;
        }
        return $this->siteHasDue($siteUid);
    }

    /**
     * Sends an ordered prefix of the batch. A payload rejection bisects that prefix
     * until it succeeds or identifies a single bad row. The next flush handles the tail.
     *
     * @param list<array{row: array<string, mixed>, json: string}> $chosen
     */
    private function deliver(string $handle, string $url, string $key, array $chosen): bool
    {
        while (true) {
            $rows = array_column($chosen, 'row');
            $ids = array_column($rows, 'id');
            $attempts = (int) $rows[0]['attempts'];
            try {
                $response = Craft::createGuzzleClient(['timeout' => 10, 'http_errors' => false])
                    ->post($url . '/v1/collect', [
                        'headers' => [
                            'Authorization' => 'Bearer ' . $key,
                            'Content-Type' => 'application/json',
                        ],
                        'allow_redirects' => false,
                        'body' => '{"hits":[' . implode(',', array_column($chosen, 'json')) . ']}',
                    ]);
            } catch (Throwable $e) {
                $this->defer($ids, $this->retryWait('', $attempts));
                Craft::warning('Tracking ingest unreachable for ' . $handle . ': ' . $e->getMessage(), __METHOD__);
                return false;
            }

            $status = $response->getStatusCode();
            $raw = (string) $response->getBody();
            $answer = json_decode($raw, true);
            $storedResponse = mb_strcut(mb_scrub($raw, 'UTF-8'), 0, self::MAX_STORED_RESPONSE, 'UTF-8');
            if ($status === 202 && is_array($answer) && $this->applyCollectResponse($chosen, $answer, $storedResponse)) {
                $this->prune();
                return true;
            }

            $payloadRejected = $status === 413 || (in_array($status, [400, 422], true) &&
                is_array($answer) && ($answer['error'] ?? null) !== 'invalid_json'
            );
            if ($payloadRejected && count($chosen) > 1) {
                $chosen = array_slice($chosen, 0, intdiv(count($chosen), 2));
                continue;
            }
            if ($payloadRejected) {
                $reason = $status === 413 ? 'payload_too_large' : 'invalid';
                $this->finishRow((int) $ids[0], 'rejected', $status, $reason, $storedResponse, null);
                $this->prune();
                return true;
            }

            // Auth, routing, and protocol errors need operator attention. Keep
            // valid hits queued and pause until the endpoint can be tried again.
            $transient = in_array($status, [408, 425, 429], true) || $status >= 500;
            $wait = $this->retryWait($response->getHeaderLine('Retry-After'), $attempts);
            $this->defer($ids, $transient ? $wait : max(300, $wait), $status, $storedResponse);
            Craft::warning('Tracking ingest did not confirm delivery for ' . $handle . ' (HTTP ' . $status . ').', __METHOD__);
            return false;
        }
    }

    private function retryWait(string $retryAfter, int $attempts): int
    {
        $retryAfter = trim($retryAfter);
        if (ctype_digit($retryAfter)) {
            return max(1, min(self::MAX_RETRY_WAIT, (int) $retryAfter));
        }
        if ($retryAfter !== '' && ($date = strtotime($retryAfter)) !== false && $date > time()) {
            return min(self::MAX_RETRY_WAIT, $date - time());
        }
        return 30 * (2 ** max(0, min(5, $attempts)));
    }

    private function hasDueHead(): bool
    {
        if (!$this->tableExists()) {
            return false;
        }
        $uids = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $uids[] = $site->uid;
            if ($this->siteHasDue($site->uid)) {
                return true;
            }
        }
        return $this->hasDueOrphan($uids);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function siteRows(string $siteUid): array
    {
        return (new Query())
            ->from(self::TABLE)
            ->where(['status' => 'pending'])
            ->andWhere($this->siteCondition($siteUid))
            ->orderBy(['id' => SORT_ASC])
            ->limit(self::BATCH)
            ->all();
    }

    private function siteHasDue(string $siteUid): bool
    {
        $row = (new Query())
            ->select(['availableAt'])
            ->from(self::TABLE)
            ->where(['status' => 'pending'])
            ->andWhere($this->siteCondition($siteUid))
            ->orderBy(['id' => SORT_ASC])
            ->one();
        if (!is_array($row)) {
            return false;
        }
        $now = Db::prepareDateForDb(new DateTime('now', new DateTimeZone('UTC')));
        return !$this->waiting($row, $now);
    }

    /**
     * @param list<string> $siteUids Site UIDs that still exist
     */
    private function hasDueOrphan(array $siteUids): bool
    {
        $query = (new Query())
            ->select(['availableAt'])
            ->from(self::TABLE)
            ->where(['status' => 'pending']);
        if ($siteUids !== []) {
            $query->andWhere($this->orphanCondition($siteUids));
        }
        $row = $query->orderBy(['id' => SORT_ASC])->one();
        if (!is_array($row)) {
            return false;
        }
        $now = Db::prepareDateForDb(new DateTime('now', new DateTimeZone('UTC')));
        return !$this->waiting($row, $now);
    }

    /**
     * Pending rows without a current site cannot be sent. They are closed so they do not accumulate.
     *
     * @param list<string> $siteUids
     */
    private function rejectOrphaned(array $siteUids): void
    {
        $query = (new Query())
            ->select(['id'])
            ->from(self::TABLE)
            ->where(['status' => 'pending']);
        if ($siteUids !== []) {
            $query->andWhere($this->orphanCondition($siteUids));
        }
        $ids = array_map(static fn(mixed $id): int => (int) $id, $query->column());
        if ($ids === []) {
            return;
        }
        $now = Db::prepareDateForDb(new DateTime('now', new DateTimeZone('UTC')));
        Craft::$app->getDb()->createCommand()->update(self::TABLE, [
            'status' => 'rejected',
            'reason' => 'invalid',
            'attempts' => new Expression('[[attempts]] + 1'),
            'availableAt' => null,
            'dateUpdated' => $now,
        ], ['id' => $ids])->execute();
        $this->prune();
    }

    private function siteCondition(string $siteUid): Expression
    {
        return new Expression($this->siteExtractSql() . ' = :nbSite', [':nbSite' => strtolower($siteUid)]);
    }

    /**
     * @param list<string> $siteUids
     */
    private function orphanCondition(array $siteUids): Expression
    {
        $params = [];
        $placeholders = [];
        foreach (array_values($siteUids) as $index => $siteUid) {
            $name = ':nbOrphan' . $index;
            $placeholders[] = $name;
            $params[$name] = strtolower($siteUid);
        }
        $extract = $this->siteExtractSql();
        return new Expression(
            '(' . $extract . ' IS NULL OR ' . $extract . ' NOT IN (' . implode(', ', $placeholders) . '))',
            $params,
        );
    }

    /**
     * SQL expression for `body._local.site`. MySQL reads JSON text. PostgreSQL casts the text column.
     */
    private function siteExtractSql(): string
    {
        if (Craft::$app->getDb()->getIsMysql()) {
            return 'JSON_UNQUOTE(JSON_EXTRACT([[body]], \'$._local.site\'))';
        }
        return "([[body]]::json #>> '{_local,site}')";
    }

    /**
     * Whether the row is still inside its retry wait.
     *
     * @param array<string, mixed> $row Stored event
     * @param string $now Current UTC timestamp
     * @return bool
     */
    private function waiting(array $row, string $now): bool
    {
        $available = (string) ($row['availableAt'] ?? '');
        return $available !== '' && $available > $now;
    }

    /**
     * Applies one ingest answer to the rows of this batch.
     *
     * @param list<array{row: array<string, mixed>, json: string}> $chosen Rows sent in this batch
     * @param array<string, mixed> $body Decoded ingest body
     * @param string $raw Raw ingest body
     * @return bool Whether the ingest confirmed at least one row
     */
    private function applyCollectResponse(array $chosen, array $body, string $raw): bool
    {
        $used = [];
        foreach (['accepted' => 'sent', 'rejected' => 'rejected', 'dropped' => 'dropped'] as $bucket => $status) {
            $items = $body[$bucket] ?? [];
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                if (is_string($item) && $item !== '') {
                    $item = ['id' => $item];
                }
                if (!is_array($item)) {
                    continue;
                }
                $hitId = (string) ($item['id'] ?? $item['event_id'] ?? '');
                if ($hitId === '') {
                    continue;
                }
                $index = null;
                foreach ($chosen as $candidate => $entry) {
                    if (isset($used[$candidate])) {
                        continue;
                    }
                    if ((string) ($entry['row']['eventId'] ?? '') === $hitId) {
                        $index = $candidate;
                        break;
                    }
                }
                if ($index === null) {
                    continue;
                }
                $used[$index] = true;
                $instruction = null;
                if ($status === 'sent' && is_array($item['instructions'] ?? null) && $item['instructions'] !== []) {
                    $encoded = json_encode($item['instructions'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $instruction = is_string($encoded) ? $encoded : null;
                }
                $reason = (string) ($item['reason'] ?? '');
                $this->finishRow((int) $chosen[$index]['row']['id'], $status, 202, $reason, $raw, $instruction);
            }
        }
        if ($used === []) {
            return false;
        }
        $left = [];
        foreach ($chosen as $index => $entry) {
            if (!isset($used[$index])) {
                $left[] = $entry['row']['id'];
            }
        }
        $this->defer($left, 30, 202, $raw);
        return true;
    }

    /**
     * Marks one row as finished and stores the ingest answer.
     *
     * @param int $id Row id
     * @param string $status Stored status
     * @param int $httpStatus HTTP status from the ingest, or zero when there is none
     * @param string $reason Machine reason
     * @param string|null $response Raw ingest body
     * @param string|null $instruction JSON instructions to keep until the browser confirms them
     * @return void
     */
    private function finishRow(int $id, string $status, int $httpStatus, string $reason, ?string $response, ?string $instruction): void
    {
        $now = Db::prepareDateForDb(new DateTime('now', new DateTimeZone('UTC')));
        $update = [
            'status' => $status,
            'httpStatus' => $httpStatus > 0 ? $httpStatus : null,
            'reason' => $reason !== '' ? $reason : null,
            'response' => $response,
            'attempts' => new Expression('[[attempts]] + 1'),
            'availableAt' => null,
            'dateUpdated' => $now,
        ];
        if ($instruction !== null && $this->hasInstructionColumn()) {
            $update['instruction'] = $instruction;
            $update['instructionDone'] = false;
        }
        Craft::$app->getDb()->createCommand()->update(self::TABLE, $update, ['id' => $id])->execute();
    }

    /**
     * @return resource|null
     */
    private function openLock()
    {
        $directory = Craft::$app->getPath()->getStoragePath() . DIRECTORY_SEPARATOR . 'nerditbetter';
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            return null;
        }
        $handle = fopen($directory . DIRECTORY_SEPARATOR . 'flush.lock', 'c');
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    /**
     * CLI binary for the background flush.
     * The FPM binary cannot run the console. The CLI beside it is the same
     * PHP version that serves the site. `/usr/bin/php` is only the fallback.
     */
    private function phpBinary(): string
    {
        $candidates = [];
        $binary = strtolower(PHP_BINARY);
        if (!str_contains($binary, 'fpm')) {
            $candidates[] = PHP_BINARY;
        } else {
            $candidates[] = dirname(PHP_BINARY, 2) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'php';
        }
        $candidates[] = '/usr/bin/php';
        $candidates[] = '/usr/local/bin/php';
        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_executable($candidate)) {
                return $candidate;
            }
        }
        return 'php';
    }

    /**
     * One stored event for the control panel, or null when the id is unknown.
     *
     * @param string $eventId Event id from the list
     * @return array<string, mixed>|null
     */
    public function detail(string $eventId): ?array
    {
        if (!$this->tableExists()) {
            return null;
        }
        $row = (new Query())
            ->from(self::TABLE)
            ->where(['eventId' => $eventId])
            ->orderBy(['id' => SORT_DESC])
            ->one();
        return is_array($row) ? $this->presentDetail($row) : null;
    }

    /**
     * One stored hit by its running number.
     *
     * @param int|string $rowId Local table id
     * @return array<string, mixed>|null
     */
    public function detailById(int|string $rowId): ?array
    {
        if (!$this->tableExists()) {
            return null;
        }
        $row = (new Query())->from(self::TABLE)->where(['id' => (int) $rowId])->one();
        return is_array($row) ? $this->presentDetail($row) : null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentDetail(array $row): array
    {

        $object = json_decode((string) ($row['body'] ?? ''));
        if (!$object instanceof \stdClass) {
            $object = new \stdClass();
        }
        $local = $object->_local ?? null;
        $siteUid = is_object($local) && isset($local->site) && is_string($local->site) ? strtolower($local->site) : '';
        unset($object->_local);
        $payload = json_decode(json_encode($object), true);
        $payload = is_array($payload) ? $payload : [];
        $nestedPage = is_array($payload['page'] ?? null) ? $payload['page'] : [];
        $page = $nestedPage !== [] ? $nestedPage : $payload;

        $parts = $this->eventParts($payload);
        $cookiesSet = $this->cookiesFromInstruction(
            (string) ($row['instruction'] ?? ''),
            Plugin::getInstance()->getCapture()->cookieNameForSite($siteUid),
        ) ?: $this->cookiesSet($local);
        $cookiesJson = $cookiesSet === []
            ? ''
            : json_encode($cookiesSet, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [
            'rowId' => (string) ($row['id'] ?? ''),
            'eventId' => (string) ($row['eventId'] ?? ''),
            'time' => $this->time((string) ($row['dateCreated'] ?? '')),
            'status' => (string) ($row['status'] ?? ''),
            'httpStatus' => $row['httpStatus'] === null || $row['httpStatus'] === '' ? '' : (string) $row['httpStatus'],
            'reason' => $this->answerStatus($row),
            'attempts' => (string) ($row['attempts'] ?? '0'),
            'typePhrase' => $parts['typePhrase'],
            'name' => $parts['name'],
            'site' => $this->siteName($siteUid),
            'siteUid' => $siteUid,
            'origin' => $this->originLabel($payload),
            'url' => (string) ($page['url'] ?? ''),
            'visitorId' => $this->cookieVisitorId($payload) ?: (string) ($payload['visitor_id'] ?? ''),
            'requestJson' => json_encode($object, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '',
            'responseJson' => $this->responseJson($row),
            'cookiesJson' => is_string($cookiesJson) ? $cookiesJson : '',
        ];
    }

    /**
     * How many of the newest events the control-panel list shows.
     *
     * @return int
     */
    public function historyLimit(): int
    {
        return self::HISTORY;
    }

    /**
     * Newest events for one site, whatever their status. At most {@see self::HISTORY}.
     *
     * @return list<array<string, string>>
     */
    public function events(string $siteUid): array
    {
        return $this->present($this->listRows(
            ['pending', 'sent', 'rejected', 'dropped'],
            ['dateUpdated' => SORT_DESC, 'id' => SORT_DESC],
            $siteUid,
        ));
    }

    /**
     * @param array<int, int|string> $ids
     */
    private function defer(array $ids, int $seconds, ?int $httpStatus = null, ?string $response = null): void
    {
        if ($ids === []) {
            return;
        }
        $when = Db::prepareDateForDb(new DateTime('+' . $seconds . ' seconds', new DateTimeZone('UTC')));
        $update = [
            'attempts' => new Expression('[[attempts]] + 1'),
            'availableAt' => $when,
            'dateUpdated' => Db::prepareDateForDb(new DateTime('now', new DateTimeZone('UTC'))),
        ];
        if ($httpStatus !== null) {
            $update['httpStatus'] = $httpStatus;
        }
        if ($response !== null) {
            $update['response'] = $response;
        }
        Craft::$app->getDb()->createCommand()->update(self::TABLE, $update, ['id' => $ids])->execute();
    }

    /**
     * Deletes the stored events of one site, including rows still waiting to be sent.
     */
    public function clear(string $siteUid): void
    {
        if (!$this->tableExists() || $siteUid === '') {
            return;
        }
        Craft::$app->getDb()->createCommand()->delete(self::TABLE, $this->siteCondition($siteUid))->execute();
    }

    private function prune(): void
    {
        $keep = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            foreach ($this->finishedIds($site->uid) as $id) {
                $keep[] = (int) $id;
            }
        }
        if ($this->hasInstructionColumn()) {
            $since = Db::prepareDateForDb(new DateTime('-10 minutes', new DateTimeZone('UTC')));
            $protect = (new Query())
                ->select(['id'])
                ->from(self::TABLE)
                ->where(['status' => ['sent', 'rejected', 'dropped'], 'instructionDone' => false])
                ->andWhere(['not', ['instruction' => null]])
                ->andWhere(['>=', 'dateUpdated', $since])
                ->column();
            foreach ($protect as $id) {
                $keep[] = (int) $id;
            }
        }
        $keep = array_values(array_unique($keep));
        $condition = ['status' => ['sent', 'rejected', 'dropped']];
        if ($keep !== []) {
            $condition = ['and', $condition, ['not in', 'id', $keep]];
        }
        Craft::$app->getDb()->createCommand()->delete(self::TABLE, $condition)->execute();
    }

    /**
     * @return list<int>
     */
    private function finishedIds(string $siteUid): array
    {
        return array_map(static fn(mixed $id): int => (int) $id, (new Query())
            ->select(['id'])
            ->from(self::TABLE)
            ->where(['status' => ['sent', 'rejected', 'dropped']])
            ->andWhere($this->siteCondition($siteUid))
            ->orderBy(['dateUpdated' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(self::HISTORY)
            ->column());
    }

    /**
     * @param string|array<int, string> $status
     * @param array<string, int> $order
     * @return list<array<string, mixed>>
     */
    private function listRows(string|array $status, array $order, string $siteUid): array
    {
        if (!$this->tableExists()) {
            return [];
        }
        return (new Query())
            ->from(self::TABLE)
            ->where(['status' => $status])
            ->andWhere($this->siteCondition($siteUid))
            ->orderBy($order)
            ->limit(self::HISTORY)
            ->all();
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, string>>
     */
    private function present(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $body = json_decode((string) ($row['body'] ?? ''), true);
            $body = is_array($body) ? $body : [];
            $parts = $this->eventParts($body);
            $page = (string) ($body['url'] ?? '');
            if ($page === '' && is_array($body['page'] ?? null)) {
                $page = (string) ($body['page']['url'] ?? '');
            }
            $path = parse_url($page, PHP_URL_PATH);
            $when = $this->dateParts((string) ($row['dateCreated'] ?? ''));
            $out[] = [
                'rowId' => (string) ($row['id'] ?? ''),
                'eventId' => (string) ($row['eventId'] ?? ''),
                'time' => $when['time'],
                'date' => $when['date'],
                'clock' => $when['clock'],
                'status' => (string) ($row['status'] ?? ''),
                'typePhrase' => $parts['typePhrase'],
                'name' => $parts['name'],
                'visitor' => $this->visitorLabel($body),
                'origin' => $this->originLabel($body),
                'site' => $this->siteName($this->siteUid($body)),
                'page' => is_string($path) && $path !== '' ? $path : $page,
                'attempts' => (string) ($row['attempts'] ?? '0'),
                'reason' => $this->answerStatus($row),
                'httpStatus' => $row['httpStatus'] === null || $row['httpStatus'] === '' ? '' : (string) $row['httpStatus'],
                'cookies' => $this->setsCookies($row, $body) ? '1' : '',
                'internal' => ($body['is_internal'] ?? false) === true ? '1' : '',
                'test' => ($body['is_test'] ?? false) === true ? '1' : '',
            ];
        }
        return $out;
    }

    /**
     * True when this row stored a cookie instruction or a local cookie to set.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $body
     */
    private function setsCookies(array $row, array $body): bool
    {
        $instruction = (string) ($row['instruction'] ?? '');
        if ($instruction !== '') {
            $list = json_decode($instruction, true);
            if (is_array($list)) {
                foreach ($list as $item) {
                    if (is_array($item) && ($item['type'] ?? '') === 'cookie') {
                        return true;
                    }
                }
            }
        }
        $local = $body['_local']['cookies'] ?? null;
        if (!is_array($local)) {
            return false;
        }
        foreach ($local as $cookie) {
            if (is_array($cookie)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Name, email, or the visitor id already carried on the hit.
     * The id is the signed cookie from the request that stored the hit.
     * A hit without one is Anonymous.
     *
     * @param array<string, mixed> $body Stored hit
     * @return string
     */
    private function visitorLabel(array $body): string
    {
        $user = is_array($body['user'] ?? null) ? $body['user'] : [];
        $name = trim((string) ($user['first_name'] ?? '') . ' ' . (string) ($user['last_name'] ?? ''));
        if ($name !== '') {
            return $name;
        }
        $email = trim((string) ($user['email'] ?? ''));
        if ($email !== '') {
            return $email;
        }
        $cookieId = $this->cookieVisitorId($body);
        if ($cookieId !== '') {
            return $cookieId;
        }
        $visitorId = trim((string) ($body['visitor_id'] ?? ''));
        if ($visitorId !== '') {
            return $visitorId;
        }
        return 'Anonymous';
    }

    /**
     * The id half of a signed `nb_vid`, without the signature.
     *
     * @param array<string, mixed> $body
     */
    private function cookieVisitorId(array $body): string
    {
        $cookies = is_array($body['client']['cookies'] ?? null) ? $body['client']['cookies'] : [];
        $value = trim((string) ($cookies['nb_vid'] ?? ''));
        if ($value === '' || !str_contains($value, '.')) {
            return '';
        }
        $id = explode('.', $value, 2)[0];
        return Capture::isId($id) ? $id : '';
    }

    /**
     * Type phrase and name for one stored hit.
     * A page update keeps the name `update`. Other names are the stored label.
     *
     * @param array<string, mixed> $body
     * @return array{typePhrase: string, name: string}
     */
    private function eventParts(array $body): array
    {
        $kind = (string) ($body['kind'] ?? '');
        if ($kind === 'page') {
            return [
                'typePhrase' => 'Page view',
                'name' => !empty($body['update']) ? 'update' : '',
            ];
        }
        return [
            'typePhrase' => $this->typePhrase((string) ($body['type'] ?? '')),
            'name' => (string) ($body['event_name'] ?? $body['name'] ?? ''),
        ];
    }

    /**
     * English source phrase for a stored event type.
     */
    private function typePhrase(string $type): string
    {
        return match ($type) {
            'event' => 'Custom event',
            'identify' => 'Identify',
            'consent' => 'Consent',
            'form_start' => 'Start of a form interaction',
            'form_submit' => 'Form submission',
            'click' => 'General click',
            'phone_click' => 'Click on a phone link',
            'email_click' => 'Click on an email link',
            'file_download' => 'Click on a download link',
            'outbound_click' => 'Click on an external link',
            'site_search' => 'Internal site search',
            'video_start' => 'Start of a video',
            'video_progress' => 'Playback progress of a video',
            'video_complete' => 'Video played to the end',
            'sign_up' => 'Sign-up',
            'sign_in' => 'Sign-in',
            'purchase' => 'Completed purchase',
            default => $type !== '' ? $type : 'Event',
        };
    }

    /**
     * Outcome nerditbetter reported for this event.
     * A per-event `detail` sentence wins over the short reason code.
     * Accepted events carry no reason text, so the list shows the bucket name.
     *
     * @param array<string, mixed> $row
     */
    private function answerStatus(array $row): string
    {
        return $this->translateAnswer($this->nameRejectedHost($this->answerText($row), $row));
    }

    /**
     * Translates a stored answer sentence for the control panel.
     * Host names stay in the sentence as a parameter.
     */
    private function translateAnswer(string $text): string
    {
        if ($text === '' || $text === 'accepted') {
            return $text;
        }
        if (preg_match('/^page host "([^"]+)" is not allowed$/', $text, $match) === 1) {
            return Craft::t('nerditbetter', 'Page host "{host}" is not allowed.', ['host' => $match[1]]);
        }
        if (preg_match('/^(.*); page host "([^"]+)" is not allowed$/', $text, $match) === 1) {
            return $this->translateAnswer($match[1]) . '; ' . Craft::t('nerditbetter', 'Page host "{host}" is not allowed.', ['host' => $match[2]]);
        }
        return Craft::t('nerditbetter', $text);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function answerText(array $row): string
    {
        $eventId = (string) ($row['eventId'] ?? '');
        $response = json_decode((string) ($row['response'] ?? ''), true);
        if (is_array($response)) {
            $detail = $this->responseDetail($response, $eventId);
            if ($detail !== '') {
                return $detail;
            }
            $error = $response['error'] ?? '';
            if (is_string($error) && $error !== '') {
                return $this->reasonText($error, $eventId);
            }
        }
        $reason = (string) ($row['reason'] ?? '');
        if ($reason !== '') {
            return $this->reasonText($reason, $eventId);
        }
        if (is_array($response) && $eventId !== '') {
            foreach ($response['accepted'] ?? [] as $id) {
                $acceptedId = is_array($id) ? (string) ($id['id'] ?? '') : (is_string($id) ? $id : '');
                if ($acceptedId !== '' && $acceptedId === $eventId) {
                    return 'accepted';
                }
            }
        }
        if ((string) ($row['status'] ?? '') === 'sent') {
            return 'accepted';
        }
        return '';
    }

    /**
     * Names the page host when the ingest rejected it and the sentence does not already.
     *
     * @param array<string, mixed> $row
     */
    private function nameRejectedHost(string $text, array $row): string
    {
        if ($text === '' || str_contains($text, 'page host "')) {
            return $text;
        }
        $reason = (string) ($row['reason'] ?? '');
        if ($reason !== 'invalid_host' && !str_contains($text, 'page host')) {
            return $text;
        }
        $host = $this->pageHost($row);
        if ($host === '') {
            return $text;
        }
        if ($text === 'page host is not allowed') {
            return 'page host "' . $host . '" is not allowed';
        }
        return $text . '; page host "' . $host . '" is not allowed';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function pageHost(array $row): string
    {
        $body = json_decode((string) ($row['body'] ?? ''), true);
        $url = is_array($body) ? (string) ($body['url'] ?? '') : '';
        if ($url === '' && is_array($body) && is_array($body['page'] ?? null)) {
            $url = (string) ($body['page']['url'] ?? '');
        }
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) ? strtolower($host) : '';
    }

    /**
     * Sentence from one event in a 202 body, or the envelope `detail` on a 400.
     *
     * @param array<string, mixed> $response
     */
    private function responseDetail(array $response, string $eventId): string
    {
        foreach (['rejected', 'dropped'] as $bucket) {
            $items = $response[$bucket] ?? null;
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                $itemId = is_array($item) ? (string) ($item['id'] ?? $item['event_id'] ?? '') : '';
                if (!is_array($item) || $itemId !== $eventId) {
                    continue;
                }
                $detail = $item['detail'] ?? '';
                if (is_string($detail) && $detail !== '') {
                    return $detail;
                }
            }
        }
        $top = $response['detail'] ?? '';
        return is_string($top) ? $top : '';
    }

    /**
     * English sentence for a reason code.
     */
    private function reasonText(string $reason, string $eventId): string
    {
        unset($eventId);
        return match ($reason) {
            'invalid' => 'hit shape was rejected',
            'invalid_host' => 'page host is not allowed',
            'too_old' => 'hit is older than 30 days',
            'bot' => 'request came from a known bot',
            'feature_off' => 'tracking is turned off',
            'no_consent' => 'analytics consent is missing and anonymous tracking is off',
            'anonymous_interaction' => 'anonymous interactions are turned off',
            'rate_limited' => 'too many hits from this address',
            'invalid_json' => 'body is not JSON',
            'payload_too_large' => 'body is too large',
            default => $reason,
        };
    }

    /**
     * Pretty-printed ingest body, or an empty string when this send predates storage.
     *
     * @param array<string, mixed> $row
     */
    private function responseJson(array $row): string
    {
        $raw = (string) ($row['response'] ?? '');
        if ($raw === '') {
            return '';
        }
        $decoded = json_decode($raw);
        if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
            return $raw;
        }
        $encoded = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($encoded) ? $encoded : $raw;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function siteUid(array $body): string
    {
        $local = $body['_local'] ?? null;
        if (!is_array($local)) {
            return '';
        }
        $uid = $local['site'] ?? '';
        return is_string($uid) ? strtolower($uid) : '';
    }

    private function siteName(string $siteUid): string
    {
        if ($siteUid === '') {
            return '';
        }
        $site = Craft::$app->getSites()->getSiteByUid($siteUid);
        return $site !== null ? $site->getName() : '';
    }

    /**
     * @param array<string, mixed> $event
     */
    private function originLabel(array $event): string
    {
        $origin = (string) ($event['origin'] ?? '');
        if ($origin === 'server' || $origin === 'client') {
            return $origin;
        }
        if (($event['capture'] ?? '') === 'server') {
            return 'server';
        }
        if (($event['capture'] ?? '') === 'browser') {
            return 'client';
        }
        return '';
    }

    /**
     * Cookie instructions stored on the row, shown as the cookie the action will set.
     *
     * @return list<array<string, mixed>>
     */
    private function cookiesFromInstruction(string $json, string $cookieName): array
    {
        if ($json === '') {
            return [];
        }
        $list = json_decode($json, true);
        if (!is_array($list)) {
            return [];
        }
        $request = Craft::$app->getRequest();
        $secure = $request instanceof \craft\web\Request && $request->getIsSecureConnection();
        $out = [];
        foreach ($list as $item) {
            if (!is_array($item) || ($item['type'] ?? '') !== 'cookie') {
                continue;
            }
            $out[] = [
                'name' => $cookieName,
                'value' => (string) ($item['value'] ?? ''),
                'maxAge' => (string) ($item['maxAge'] ?? ''),
                'httpOnly' => true,
                'secure' => $secure,
                'sameSite' => 'Lax',
                'path' => '/',
            ];
        }
        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cookiesSet(mixed $local): array
    {
        $cookies = is_object($local) ? ($local->cookies ?? null) : null;
        $decoded = json_decode(json_encode($cookies ?? []), true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $cookie) {
            if (!is_array($cookie)) {
                continue;
            }
            $out[] = [
                'name' => (string) ($cookie['name'] ?? ''),
                'value' => (string) ($cookie['value'] ?? ''),
                'maxAge' => (string) ($cookie['maxAge'] ?? ''),
                'httpOnly' => ($cookie['httpOnly'] ?? false) === true,
                'secure' => ($cookie['secure'] ?? false) === true,
                'sameSite' => (string) ($cookie['sameSite'] ?? ''),
                'path' => (string) ($cookie['path'] ?? ''),
            ];
        }
        return $out;
    }

    private function time(string $value): string
    {
        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return $value;
        }
        return Craft::$app->getFormatter()->asDatetime($timestamp, 'short');
    }

    /**
     * Date and clock for the list. The detail view keeps the combined datetime.
     *
     * @return array{time: string, date: string, clock: string}
     */
    private function dateParts(string $value): array
    {
        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return ['time' => $value, 'date' => $value, 'clock' => ''];
        }
        $formatter = Craft::$app->getFormatter();
        return [
            'time' => $formatter->asDatetime($timestamp, 'short'),
            'date' => $formatter->asDate($timestamp, 'short'),
            'clock' => $formatter->asTime($timestamp, 'short'),
        ];
    }

    private function tableExists(): bool
    {
        return Craft::$app->getDb()->getTableSchema(self::TABLE, true) !== null;
    }
}
