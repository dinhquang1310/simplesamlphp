<?php

declare(strict_types=1);

namespace SimpleSAML\Module\litelms\Auth\Source;

use JsonException;
use SimpleSAML\Auth\State;
use SimpleSAML\Auth\Source;
use SimpleSAML\Configuration;
use SimpleSAML\Error;
use SimpleSAML\Logger;
use SimpleSAML\Session;
use SimpleSAML\Utils;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

use function array_key_exists;
use function array_values;
use function bin2hex;
use function filter_var;
use function hash;
use function hash_hmac;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function parse_url;
use function preg_match;
use function random_bytes;
use function str_starts_with;
use function strlen;
use function time;
use function trim;

/**
 * Authenticates a user by consuming the one-time ticket placed in the pending
 * SSO context by the litelms/start endpoint.
 */
class Ticket extends Source
{
    public const string PENDING_CONTEXT_TYPE = 'litelms:pending-sso-context';

    public const string PENDING_CONTEXT_ID = 'current';

    public const int DEFAULT_PENDING_CONTEXT_TTL = 60;

    /** @var array<string, mixed> */
    private array $ticketConfig;


    /**
     * @param array $info
     * @param array $config
     */
    public function __construct(array $info, array &$config)
    {
        parent::__construct($info, $config);
        $this->ticketConfig = self::validateConfiguration($config);
    }


    /**
     * Load the configuration used by the start endpoint. Keeping this lookup
     * here makes the endpoint and auth source share one server-side registry.
     *
     * @return array<string, mixed>
     */
    public static function getStartConfiguration(): array
    {
        $config = Configuration::getConfig('authsources.php')->getArray('litelms-ticket');
        unset($config[0]);

        return self::validateConfiguration($config);
    }


    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function validateConfiguration(array $config): array
    {
        $audience = $config['audience'] ?? null;
        $bookstackUrl = $config['bookstack_url'] ?? null;
        $ttl = $config['pending_context_ttl'] ?? self::DEFAULT_PENDING_CONTEXT_TTL;
        $instances = $config['instances'] ?? null;

        if (!is_string($audience) || trim($audience) === '') {
            throw new Error\Exception('LiteLMS SSO configuration is invalid.');
        }

        self::validateHttpsUrl($bookstackUrl);

        if (!is_int($ttl) || $ttl < 1 || $ttl > 300) {
            throw new Error\Exception('LiteLMS SSO configuration is invalid.');
        }

        if (!is_array($instances) || $instances === []) {
            throw new Error\Exception('LiteLMS SSO configuration is invalid.');
        }

        foreach ($instances as $source => $instance) {
            if (!is_string($source) || !self::isValidSource($source) || !is_array($instance)) {
                throw new Error\Exception('LiteLMS SSO configuration is invalid.');
            }

            self::validateInstance($instance);
        }

        return $config;
    }


    public static function isValidSource(string $source): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $source) === 1;
    }


    public static function isValidTicket(string $ticket): bool
    {
        // Tickets travel in a query parameter, so require an opaque URL-safe value.
        return strlen($ticket) >= 8
            && strlen($ticket) <= 2048
            && preg_match('/^[A-Za-z0-9._~-]+$/', $ticket) === 1;
    }


    /**
     * @param array &$state
     */
    public function authenticate(array &$state): void
    {
        Logger::info('LiteLMS SSO authentication started.');

        $session = Session::getSessionFromRequest();
        $pending = $session->getData(self::PENDING_CONTEXT_TYPE, self::PENDING_CONTEXT_ID, false);

        // Delete before making a network request: a ticket context is single-use,
        // including when the consume request times out or otherwise fails.
        $session->deleteData(self::PENDING_CONTEXT_TYPE, self::PENDING_CONTEXT_ID);

        if (!is_array($pending)) {
            Logger::warning('LiteLMS SSO authentication failed: missing pending context.');
            throw new Error\Exception('No valid LMS SSO request is pending.');
        }

        $source = $pending['source'] ?? null;
        $ticket = $pending['ticket'] ?? null;
        $createdAt = $pending['created_at'] ?? null;
        $now = time();
        $ttl = $this->ticketConfig['pending_context_ttl'];

        if (
            !is_string($source)
            || !is_string($ticket)
            || !is_int($createdAt)
            || !self::isValidSource($source)
            || !self::isValidTicket($ticket)
            || $createdAt > $now
            || ($now - $createdAt) > $ttl
        ) {
            Logger::warning('LiteLMS SSO authentication failed: expired or invalid pending context.');
            throw new Error\Exception('The LMS SSO request has expired or is invalid.');
        }

        $instances = $this->ticketConfig['instances'];
        if (!is_array($instances) || !array_key_exists($source, $instances) || !is_array($instances[$source])) {
            Logger::warning('LiteLMS SSO authentication failed: unknown source.');
            throw new Error\Exception('The LMS SSO source is not available.');
        }

        Logger::info('LiteLMS SSO source selected: ' . $source . '.');
        $data = $this->consumeTicket($source, $ticket, $instances[$source]);
        $this->validateIdentity($source, $data);

        $attributes = [
            'uid' => [$data['external_uid']],
            'email' => [$data['email']],
            'displayName' => [$data['displayName']],
            'groups' => array_values($data['groups']),
            'deployment_id' => [$data['deployment_id']],
        ];

        if (isset($data['current_role']) && is_string($data['current_role']) && trim($data['current_role']) !== '') {
            $attributes['current_role'] = [$data['current_role']];
        }

        $state['Attributes'] = $attributes;
    }


    /**
     * A new LMS start request must not silently reuse an existing IdP session.
     * IdP::postAuth() reads attributes from the session, so persist the newly
     * authenticated identity after consuming the fresh pending context.
     *
     * @param array &$state
     */
    public function reauthenticate(array &$state): void
    {
        $this->authenticate($state);

        $session = Session::getSessionFromRequest();
        $session->doLogin($this->authId, State::getPersistentAuthData($state));
    }


    /**
     * @param array<string, mixed> $instance
     * @return array<string, mixed>
     */
    private function consumeTicket(string $source, string $ticket, array $instance): array
    {
        $payload = [
            'ticket' => $ticket,
            'audience' => $this->ticketConfig['audience'],
        ];

        try {
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            Logger::error('LiteLMS SSO consume request could not be encoded.');
            throw new Error\Exception('LMS SSO authentication failed(225).');
        }

        $consumeUrl = $instance['consume_url'];
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $path = parse_url($consumeUrl, PHP_URL_PATH) ?: '/';
        $canonical = implode("\n", [
            'POST',
            $path,
            $timestamp,
            $nonce,
            hash('sha256', $body),
        ]);
        $signature = hash_hmac('sha256', $canonical, $instance['shared_secret']);

        Logger::warning('LiteLMS SSO consume request sent for source ' . $source . '.');
        Logger::warning(
            'LiteLMS SSO consume request sent for source ' .
            $source .
            '. Signature: ' .
            $signature .
            ". path: $path"
        );
        try {
            $client = (new Utils\HTTP())->createHttpClient([
                'timeout' => 5,
                'max_duration' => 5,
                'verify_peer' => true,
                'verify_host' => true,
            ]);
            $response = $client->request('POST', $consumeUrl, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'X-SSO-Client' => $instance['client_id'],
                    'X-SSO-Timestamp' => $timestamp,
                    'X-SSO-Nonce' => $nonce,
                    'X-SSO-Signature' => $signature,
                ],
                'body' => $body,
            ]);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            Logger::warning('LiteLMS SSO consume request failed for source ' . $source . '.');
            Logger::warning(
                        'LiteLMS SSO consume request failed for source ' .
                        $source .
                        '. Error: ' .
                        $e->getMessage()
                    );
            throw new Error\Exception('LMS SSO authentication failed(262). '.$e->getMessage());
        }

        if ($status < 200 || $status >= 300) {
            Logger::warning('LiteLMS SSO consume request was rejected for source ' . $source . ' (HTTP ' . $status . ').');
            throw new Error\Exception('LMS SSO authentication failed(267).');
        }

        try {
            $responsePayload = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            Logger::warning('LiteLMS SSO consume response was not valid JSON for source ' . $source . '.');
            throw new Error\Exception('LMS SSO authentication failed(274).');
        }

        if (
            !is_array($responsePayload)
            || ($responsePayload['status'] ?? null) !== 'success'
            || !isset($responsePayload['data'])
            || !is_array($responsePayload['data'])
        ) {
            Logger::warning('LiteLMS SSO consume response was invalid for source ' . $source . '.');
            throw new Error\Exception('LMS SSO authentication failed(284).');
        }

        Logger::info('LiteLMS SSO consume request succeeded for source ' . $source . '.');
        return $responsePayload['data'];
    }


    /**
     * @param array<string, mixed> $data
     */
    private function validateIdentity(string $source, array $data): void
    {
        $requiredStringFields = ['external_uid', 'email', 'displayName', 'deployment_id'];
        foreach ($requiredStringFields as $field) {
            if (!isset($data[$field]) || !is_string($data[$field]) || trim($data[$field]) === '') {
                Logger::warning('LiteLMS SSO received an invalid identity payload for source ' . $source . '.');
                throw new Error\Exception('LMS SSO authentication failed(301).');
            }
        }

        if (
            filter_var($data['email'], FILTER_VALIDATE_EMAIL) === false
            || $data['deployment_id'] !== $source
            || !str_starts_with($data['external_uid'], $source . ':')
            || !isset($data['groups'])
            || !is_array($data['groups'])
        ) {
            Logger::warning('LiteLMS SSO received an invalid identity payload for source ' . $source . '.');
            throw new Error\Exception('LMS SSO authentication failed(313).');
        }

        foreach ($data['groups'] as $group) {
            if (!is_string($group) || trim($group) === '') {
                Logger::warning('LiteLMS SSO received an invalid identity payload for source ' . $source . '.');
                throw new Error\Exception('LMS SSO authentication failed(319).');
            }
        }
    }


    /** @param mixed $url */
    private static function validateHttpsUrl(mixed $url): void
    {
        if (!is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new Error\Exception('LiteLMS SSO configuration is invalid.');
        }

        $parts = parse_url($url);
        if (
            !is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || !isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            throw new Error\Exception('LiteLMS SSO configuration is invalid.');
        }
    }


    /** @param array<string, mixed> $instance */
    private static function validateInstance(array $instance): void
    {
        self::validateHttpsUrl($instance['consume_url'] ?? null);

        if (
            !isset($instance['client_id'])
            || !is_string($instance['client_id'])
            || trim($instance['client_id']) === ''
            || !isset($instance['shared_secret'])
            || !is_string($instance['shared_secret'])
            || $instance['shared_secret'] === ''
        ) {
            throw new Error\Exception('LiteLMS SSO configuration is invalid.');
        }
    }
}
