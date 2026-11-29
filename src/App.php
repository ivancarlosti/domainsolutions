<?php

declare(strict_types=1);

namespace DomainSolutions;

use DomainSolutions\Db\Database;
use DomainSolutions\Db\Migrator;
use DomainSolutions\I18n\Translator;
use DomainSolutions\Settings\SettingsRepository;
use DomainSolutions\Support\Clock;
use DomainSolutions\Theme\Theme;

final class App
{
    public Database $db;
    public SettingsRepository $settings;
    public Translator $translator;
    public Theme $theme;
    public Clock $clock;
    public string $root;

    private function __construct(string $root)
    {
        $this->root = $root;
        $this->db = new Database(DB_SERVER, DB_USERNAME, DB_PASSWORD, DB_NAME);
        if (DS_AUTO_MIGRATE) {
            (new Migrator($this->db, $root . '/migrations'))->run();
        }
        $this->settings = new SettingsRepository($this->db);
        if ($this->db->tableExists('settings')) {
            $this->settings->ensureDefaults();
        }

        $defaultLocale = (string) ($this->settings->get('default_locale', 'en-US') ?? 'en-US');
        $defaultTheme = (string) ($this->settings->get('default_theme', 'system') ?? 'system');
        $locale = Translator::negotiate(
            isset($_GET['lang']) && is_string($_GET['lang']) ? $_GET['lang'] : null,
            $_COOKIE[Theme::LOCALE_COOKIE] ?? null,
            $defaultLocale,
            $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null
        );
        $this->translator = new Translator($locale, $root . '/locales');
        $this->theme = new Theme($defaultTheme, isset($_COOKIE[Theme::COOKIE]) ? (string) $_COOKIE[Theme::COOKIE] : null);
        $this->clock = new Clock();
    }

    public static function boot(string $root): self
    {
        return new self($root);
    }
}
