<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

use Aws\Exception\AwsException;
use Aws\Route53Domains\Route53DomainsClient;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use DomainSolutions\Dns\AwsCredentialsRepository;
use DomainSolutions\Http\HttpClientInterface;
use DomainSolutions\Support\Env;

/**
 * Reads the domain portfolio from AWS Route 53 Domains (the registrar service),
 * not from Route 53 hosted zones.
 *
 * `ListDomains` returns only DomainName, Expiry, AutoRenew and TransferLock,
 * so nameservers and provider status text stay unavailable instead of being
 * guessed. Route 53 Domains is a global service: the client always signs for
 * `us-east-1`, while the credentials themselves are account-wide.
 */
final class AwsRoute53DomainsRegistrar extends AbstractRegistrar
{
    private const PAGE_SIZE = 100;
    private const MAX_PAGES = 100;
    private const REGION = 'us-east-1';

    private ?Route53DomainsClient $client = null;
    private ?string $accountLabel = null;

    public function __construct(
        HttpClientInterface $http,
        private ?AwsCredentialsRepository $credentials = null,
        ?Route53DomainsClient $client = null
    ) {
        parent::__construct($http);
        $this->client = $client;
    }

    public function id(): string
    {
        return 'aws';
    }

    public function account(): string
    {
        if ($this->accountLabel !== null) {
            return $this->accountLabel;
        }

        $key = $this->accessKeyId();
        if ($key === '') {
            return $this->accountLabel = 'default';
        }

        $length = strlen($key);

        return $this->accountLabel = $length <= 8
            ? str_repeat('*', $length)
            : substr($key, 0, 4) . '...' . substr($key, -4);
    }

    public function capabilities(): RegistrarCapabilities
    {
        // ListDomains returns expiry, auto-renew and transfer lock; no
        // nameservers or status text, so status is derived from the expiry.
        return new RegistrarCapabilities(true, true, true, true, false, true);
    }

    public function configured(): bool
    {
        if ($this->client !== null || $this->explicitCredentials() !== null) {
            return true;
        }

        if ($this->useStoredCredentials() && $this->credentials !== null) {
            try {
                if ($this->credentials->hasCredentials()) {
                    return true;
                }
            } catch (\Throwable) {
                // Fall through to the default chain flag below.
            }
        }

        return $this->useDefaultCredentials();
    }

    public function fetchDomains(): array
    {
        if (!$this->configured()) {
            throw new RegistrarException('AWS Route 53 Domains credentials are not configured.');
        }

        $domains = [];
        $marker = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $args = ['MaxItems' => self::PAGE_SIZE];
            if ($marker !== null) {
                $args['Marker'] = $marker;
            }

            try {
                $result = $this->client()->listDomains($args);
            } catch (AwsException $e) {
                throw new RegistrarException($this->safeError($e));
            } catch (\Throwable $e) {
                throw new RegistrarException('AWS Route 53 Domains could not load credentials: ' . $e->getMessage());
            }

            $items = $result['Domains'] ?? null;
            if (!is_array($items)) {
                break;
            }

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $name = $item['DomainName'] ?? null;
                if (!is_string($name) || trim($name) === '') {
                    continue;
                }
                $domains[] = $this->domain(strtolower(trim($name)), $item);
            }

            $marker = $result['NextPageMarker'] ?? null;
            if (!is_string($marker) || $marker === '') {
                break;
            }
        }

        return $domains;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function domain(string $name, array $item): RegistrarDomain
    {
        $expires = $this->expiry($item['Expiry'] ?? null);
        $autoRenew = is_bool($item['AutoRenew'] ?? null) ? $item['AutoRenew'] : null;
        $locked = is_bool($item['TransferLock'] ?? null) ? $item['TransferLock'] : null;

        return new RegistrarDomain(
            $this->id(),
            $this->account(),
            $name,
            null,
            DomainStatus::fromProvider('active', $expires),
            null,
            [],
            null,
            $expires,
            null,
            $autoRenew,
            $locked,
            []
        );
    }

    private function client(): Route53DomainsClient
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $config = [
            'version' => 'latest',
            'region' => self::REGION,
        ];

        $explicit = $this->explicitCredentials();
        if ($explicit !== null) {
            $config['credentials'] = $explicit;
        } elseif ($this->useStoredCredentials() && $this->credentials !== null) {
            $stored = $this->credentials->get();
            if ($stored === null) {
                throw new RegistrarException('AWS Route 53 Domains is enabled but no AWS credentials are stored.');
            }
            $config['credentials'] = [
                'key' => $stored['access_key_id'],
                'secret' => $stored['secret_access_key'],
            ];
        } elseif (!$this->useDefaultCredentials()) {
            throw new RegistrarException('AWS Route 53 Domains credentials are not configured.');
        }

        return $this->client = new Route53DomainsClient($config);
    }

    /**
     * @return array{key: string, secret: string, token?: string}|null
     */
    private function explicitCredentials(): ?array
    {
        $key = trim((string) Env::get('AWS_REGISTRAR_ACCESS_KEY_ID', ''));
        $secret = trim((string) Env::get('AWS_REGISTRAR_SECRET_ACCESS_KEY', ''));
        if ($key === '' || $secret === '') {
            return null;
        }

        $credentials = ['key' => $key, 'secret' => $secret];
        $token = trim((string) Env::get('AWS_REGISTRAR_SESSION_TOKEN', ''));
        if ($token !== '') {
            $credentials['token'] = $token;
        }

        return $credentials;
    }

    private function useStoredCredentials(): bool
    {
        return Env::bool('AWS_REGISTRAR_USE_DDNS_CREDENTIALS', false);
    }

    private function useDefaultCredentials(): bool
    {
        return Env::bool('AWS_REGISTRAR_USE_DEFAULT_CREDENTIALS', false);
    }

    private function accessKeyId(): string
    {
        $explicit = $this->explicitCredentials();
        if ($explicit !== null) {
            return $explicit['key'];
        }

        if ($this->useStoredCredentials() && $this->credentials !== null) {
            try {
                $stored = $this->credentials->get();

                return $stored['access_key_id'] ?? '';
            } catch (\Throwable) {
                return '';
            }
        }

        return '';
    }

    private function expiry(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'));
        }
        if (is_int($value) || is_float($value)) {
            return (new DateTimeImmutable('@' . (int) $value))->setTimezone(new DateTimeZone('UTC'));
        }
        if (is_string($value) && trim($value) !== '') {
            try {
                return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'));
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    private function safeError(AwsException $e): string
    {
        $message = trim($e->getAwsErrorMessage() ?: $e->getMessage());
        $message = preg_replace('/\b(AKIA|ASIA)[0-9A-Z]{12,}\b/', '[redacted]', $message) ?? $message;
        $message = mb_substr($message !== '' ? $message : 'request failed', 0, 300);
        $code = (string) $e->getAwsErrorCode();

        if ($code === 'SignatureDoesNotMatch') {
            return 'AWS Route 53 Domains rejected the signature: AWS_REGISTRAR_SECRET_ACCESS_KEY'
                . ' does not match AWS_REGISTRAR_ACCESS_KEY_ID.';
        }

        if (in_array($code, ['AccessDenied', 'AccessDeniedException', 'InvalidClientTokenId', 'UnrecognizedClientException'], true)) {
            return 'AWS Route 53 Domains rejected the request (' . $code . '): ' . $message
                . ' The IAM principal needs route53domains:ListDomains.';
        }

        return 'AWS Route 53 Domains: ' . $message;
    }
}
