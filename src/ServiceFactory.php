<?php

declare(strict_types=1);

namespace DomainSolutions;

use DomainSolutions\Alert\AlertEngine;
use DomainSolutions\Alert\AlertRepository;
use DomainSolutions\Alert\EmailRenderer;
use DomainSolutions\Alert\MailerFactory;
use DomainSolutions\Alert\MailerInterface;
use DomainSolutions\Ddns\DdnsRepository;
use DomainSolutions\Ddns\DdnsService;
use DomainSolutions\Dns\AwsCredentialsRepository;
use DomainSolutions\Registrar\RegistrarPool;
use DomainSolutions\Registrar\RegistrarRepository;
use DomainSolutions\Registrar\RegistrarSyncService;
use DomainSolutions\Security\RateLimiter;

final class ServiceFactory
{
    private ?DdnsRepository $ddnsRepository = null;
    private ?AwsCredentialsRepository $credentials = null;
    private ?RateLimiter $rateLimiter = null;
    private ?DdnsService $ddns = null;
    private ?RegistrarRepository $registrars = null;
    private ?RegistrarSyncService $registrarSync = null;
    private ?AlertEngine $alerts = null;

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

    public function registrarSync(): RegistrarSyncService
    {
        return $this->registrarSync ??= new RegistrarSyncService(
            $this->registrars(),
            new RegistrarPool(null, $this->credentials()),
            $this->app->root
        );
    }

    public function alertRepository(): AlertRepository
    {
        return new AlertRepository($this->app->db, $this->app->clock);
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
