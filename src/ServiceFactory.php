<?php

declare(strict_types=1);

namespace DomainSolutions;

use DomainSolutions\Alert\AlertEngine;
use DomainSolutions\Alert\AlertRepository;
use DomainSolutions\Alert\EmailRenderer;
use DomainSolutions\Alert\MailerFactory;
use DomainSolutions\Alert\MailerInterface;
use DomainSolutions\Api\ApiAuth;
use DomainSolutions\Api\ApiKeyRepository;
use DomainSolutions\Api\ApiRateLimiter;
use DomainSolutions\Api\ApiRouter;
use DomainSolutions\Ddns\DdnsRepository;
use DomainSolutions\Ddns\DdnsService;
use DomainSolutions\Dns\AwsCredentialsRepository;
use DomainSolutions\Http\CurlHttpClient;
use DomainSolutions\Http\HttpClientInterface;
use DomainSolutions\Registrar\RegistrarPool;
use DomainSolutions\Registrar\RegistrarRepository;
use DomainSolutions\Registrar\RegistrarSyncQueue;
use DomainSolutions\Registrar\RegistrarSyncService;
use DomainSolutions\Registrar\NicBrRegistrar;
use DomainSolutions\Security\RateLimiter;
use DomainSolutions\Tools\RdapClient;
use DomainSolutions\Tools\Toolbox;

final class ServiceFactory
{
    private ?DdnsRepository $ddnsRepository = null;
    private ?AwsCredentialsRepository $credentials = null;
    private ?RateLimiter $rateLimiter = null;
    private ?DdnsService $ddns = null;
    private ?RegistrarRepository $registrars = null;
    private ?RegistrarPool $registrarPool = null;
    private ?RegistrarSyncQueue $registrarSyncQueue = null;
    private ?RegistrarSyncService $registrarSync = null;
    private ?AlertEngine $alerts = null;
    private ?HttpClientInterface $http = null;
    private ?RdapClient $rdap = null;
    private ?Toolbox $toolbox = null;
    private ?ApiKeyRepository $apiKeys = null;
    private ?ApiRateLimiter $apiLimiter = null;
    private ?ApiAuth $apiAuth = null;
    private ?ApiRouter $apiRouter = null;

    public function __construct(private App $app)
    {
    }

    public function ddnsRepository(): DdnsRepository
    {
        return $this->ddnsRepository ??= new DdnsRepository($this->app->db, $this->app->clock);
    }

    public function credentials(): AwsCredentialsRepository
    {
        return $this->credentials ??= new AwsCredentialsRepository($this->app->db);
    }

    public function rateLimiter(): RateLimiter
    {
        return $this->rateLimiter ??= new RateLimiter($this->app->db, $this->app->clock);
    }

    public function ddns(): DdnsService
    {
        return $this->ddns ??= new DdnsService($this->ddnsRepository(), $this->credentials(), $this->rateLimiter());
    }

    public function registrars(): RegistrarRepository
    {
        return $this->registrars ??= new RegistrarRepository($this->app->db, $this->app->clock);
    }

    public function registrarPool(): RegistrarPool
    {
        return $this->registrarPool ??= new RegistrarPool(
            null,
            $this->credentials(),
            $this->registrars(),
            $this->app->settings->int(
                'registrar_rdap_delay_seconds',
                NicBrRegistrar::DEFAULT_LOOKUP_DELAY_SECONDS
            ),
            $this->httpClient(),
            $this->rdapClient()
        );
    }

    public function nicBr(): NicBrRegistrar
    {
        $registrar = $this->registrarPool()->get(NicBrRegistrar::PROVIDER);
        if (!$registrar instanceof NicBrRegistrar) {
            throw new \RuntimeException('The Registro.br registrar is not available.');
        }

        return $registrar;
    }

    public function registrarSync(): RegistrarSyncService
    {
        return $this->registrarSync ??= new RegistrarSyncService(
            $this->registrars(),
            $this->registrarPool(),
            $this->app->root,
            $this->app->settings,
            $this->app->clock,
            $this->registrarSyncQueue()
        );
    }

    public function registrarSyncQueue(): RegistrarSyncQueue
    {
        return $this->registrarSyncQueue ??= new RegistrarSyncQueue(
            $this->app->db,
            $this->app->clock,
            $this->app->root
        );
    }

    public function alertRepository(): AlertRepository
    {
        return new AlertRepository($this->app->db, $this->app->clock);
    }

    public function httpClient(): HttpClientInterface
    {
        return $this->http ??= new CurlHttpClient();
    }

    public function rdapClient(): RdapClient
    {
        return $this->rdap ??= new RdapClient(
            $this->httpClient(),
            max(1, $this->app->settings->int('rdap_max_concurrency', RdapClient::DEFAULT_MAX_CONCURRENCY)),
            max(0, $this->app->settings->int('rdap_queue_wait_ms', RdapClient::DEFAULT_QUEUE_WAIT_MS)),
            max(0, $this->app->settings->int('rdap_cache_ttl_seconds', RdapClient::DEFAULT_CACHE_TTL_SECONDS)),
            max(1, $this->app->settings->int('rdap_timeout_seconds', RdapClient::DEFAULT_TIMEOUT_SECONDS))
        );
    }

    public function toolbox(): Toolbox
    {
        return $this->toolbox ??= Toolbox::default($this->httpClient(), $this->rdapClient());
    }

    public function apiKeys(): ApiKeyRepository
    {
        return $this->apiKeys ??= new ApiKeyRepository($this->app->db, $this->app->clock);
    }

    public function apiRateLimiter(): ApiRateLimiter
    {
        return $this->apiLimiter ??= new ApiRateLimiter($this->app->db, $this->app->clock);
    }

    public function apiAuth(): ApiAuth
    {
        return $this->apiAuth ??= new ApiAuth($this->apiKeys(), $this->apiRateLimiter(), $this->app->settings);
    }

    public function apiRouter(): ApiRouter
    {
        return $this->apiRouter ??= new ApiRouter(
            $this->apiAuth(),
            $this->apiRateLimiter(),
            $this->apiKeys(),
            $this->registrars(),
            $this->ddnsRepository(),
            $this->alertRepository(),
            $this->toolbox(),
            $this->app->settings,
            APP_VERSION
        );
    }

    public function mailer(): MailerInterface
    {
        return MailerFactory::make($this->app->settings);
    }

    public function alerts(): AlertEngine
    {
        return $this->alerts ??= new AlertEngine(
            $this->alertRepository(),
            $this->registrars(),
            $this->ddnsRepository(),
            $this->app->settings,
            $this->mailer(),
            new EmailRenderer($this->app->translator, APP_URL),
            $this->app->translator,
            $this->app->clock
        );
    }
}
