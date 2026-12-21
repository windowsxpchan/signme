<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCA\SignMe\BackgroundJob\DeliverWebhook;
use OCA\SignMe\Db\Store;
use OCP\BackgroundJob\IJobList;
use OCP\Http\Client\IClientService;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;

/**
 * Per-user webhooks for their own envelopes. Each delivery is a JSON POST signed with
 * HMAC-SHA256 (header X-SignMe-Signature: sha256=<hex>), sent from a background job and
 * retried up to 3 times. Nextcloud's HTTP client refuses local network addresses unless
 * the admin allows them ("allow_local_remote_servers").
 */
class WebhookService
{
    public const EVENTS = ['envelope.sent', 'recipient.signed', 'recipient.reassigned', 'envelope.completed', 'envelope.declined', 'envelope.voided', 'envelope.expired'];
    public const MAX_HOOKS = 10;
    public const MAX_ATTEMPTS = 3;

    public function __construct(
        private Store $store,
        private ICrypto $crypto,
        private IJobList $jobs,
        private IClientService $http,
        private Serializer $serializer,
        private LoggerInterface $logger,
    ) {
    }

    public function list(string $uid): array
    {
        return array_map(fn($h) => [
            'id' => (int) $h['id'],
            'url' => (string) $h['url'],
            'events' => self::events($h),
            'createdAt' => $h['created_at'],
            'lastAt' => $h['last_at'] ?: null,
            'lastStatus' => $h['last_status'] !== null ? (int) $h['last_status'] : null,
            'lastError' => $h['last_error'] ?: null,
        ], $this->store->webhooks($uid));
    }

    /**
     * @return array{0:array,1:string} the webhook and its signing secret, shown once
     * @throws \DomainException
     */
    public function create(string $uid, string $url, array $events): array
    {
        $url = trim($url);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (strlen($url) > 500 || !filter_var($url, FILTER_VALIDATE_URL) || !in_array($scheme, ['https', 'http'], true)) {
            throw new \DomainException(L::t('Enter a valid http:// or https:// address.'));
        }
        $events = array_values(array_intersect(self::EVENTS, array_map('strval', $events)));
        if (!$events) {
            throw new \DomainException(L::t('Choose at least one event.'));
        }
        if (count($this->store->webhooks($uid)) >= self::MAX_HOOKS) {
            throw new \DomainException(L::t('You can have up to %s webhooks.', [self::MAX_HOOKS]));
        }
        $secret = 'whsec_' . bin2hex(random_bytes(24));
        $id = $this->store->insert(Store::W, [
            'owner_uid' => $uid, 'url' => $url, 'secret' => $this->crypto->encrypt($secret),
            'events' => json_encode($events), 'created_at' => Util::now(),
        ]);
        return [$this->store->webhook($id), $secret];
    }

    public function owned(string $uid, int $id): ?array
    {
        $h = $this->store->webhook($id);
        return $h && $h['owner_uid'] === $uid ? $h : null;
    }

    public function delete(array $hook): void
    {
        $this->store->deleteWebhook((int) $hook['id']);
    }

    /** Queues an event for every webhook of the envelope's owner that wants it. */
    public function dispatch(array $env, string $event, array $extra = []): void
    {
        try {
            $hooks = array_filter($this->store->webhooks((string) $env['owner_uid']), fn($h) => in_array($event, self::events($h), true));
            if (!$hooks) {
                return;
            }
            $payload = $this->payload($event, $this->serializer->envelope($env), $extra);
            foreach ($hooks as $h) {
                $this->jobs->add(DeliverWebhook::class, ['hook' => (int) $h['id'], 'payload' => $payload, 'attempt' => 1]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('SignMe: could not queue webhook', ['exception' => $e, 'app' => 'signme']);
        }
    }

    private function payload(string $event, array $envelope, array $extra): string
    {
        foreach (['reason', 'previous'] as $k) {
            if (isset($extra[$k]) && is_string($extra[$k])) {
                $extra[$k] = mb_substr($extra[$k], 0, 500);
            }
        }
        return (string) json_encode(['event' => $event, 'deliveryId' => Util::randomId(12), 'createdAt' => Util::now(), 'envelope' => $envelope] + $extra,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Sends a "ping" right away and returns the HTTP status, for the Test button. */
    public function test(array $hook): int
    {
        return $this->deliver($hook, $this->payload('ping', ['id' => null, 'title' => 'SignMe webhook test'], []));
    }

    /** Background job entry point. */
    public function deliverJob(array $arg): void
    {
        $hook = $this->store->webhook((int) ($arg['hook'] ?? 0));
        if (!$hook) {
            return;
        }
        $status = $this->deliver($hook, (string) ($arg['payload'] ?? '{}'));
        $attempt = (int) ($arg['attempt'] ?? 1);
        if (($status < 200 || $status >= 300) && $attempt < self::MAX_ATTEMPTS) {
            $this->jobs->add(DeliverWebhook::class, ['hook' => (int) $hook['id'], 'payload' => $arg['payload'], 'attempt' => $attempt + 1]);
        }
    }

    private function deliver(array $hook, string $body): int
    {
        $event = (string) (json_decode($body, true)['event'] ?? '');
        $sig = hash_hmac('sha256', $body, $this->crypto->decrypt((string) $hook['secret']));
        $status = 0;
        $error = null;
        try {
            $res = $this->http->newClient()->post((string) $hook['url'], [
                'body' => $body,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'SignMe-Webhook/1',
                    'X-SignMe-Event' => $event,
                    'X-SignMe-Signature' => 'sha256=' . $sig,
                ],
                'timeout' => 10,
                'http_errors' => false,
            ]);
            $status = $res->getStatusCode();
            if ($status < 200 || $status >= 300) {
                $error = 'HTTP ' . $status;
            }
        } catch (\Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 300);
        }
        $this->store->update(Store::W, (int) $hook['id'], ['last_at' => Util::now(), 'last_status' => $status, 'last_error' => $error]);
        return $status;
    }

    private static function events(array $h): array
    {
        $e = json_decode((string) $h['events'], true);
        return is_array($e) ? $e : [];
    }
}
