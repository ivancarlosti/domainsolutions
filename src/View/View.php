<?php

declare(strict_types=1);

namespace DomainSolutions\View;

use DomainSolutions\Auth\AuthConfig;
use DomainSolutions\Auth\Session;
use DomainSolutions\I18n\Translator;
use DomainSolutions\Security\Security;
use DomainSolutions\Theme\Theme;

final class View
{
    public function __construct(
        private Translator $translator,
        private Theme $theme,
        private string $active = '',
        private string $appName = APP_NAME,
        private string $version = APP_VERSION
    ) {
    }

    public function t(string $key, array $replace = []): string
    {
        return $this->translator->t($key, $replace);
    }

    public function e(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function translator(): Translator
    {
        return $this->translator;
    }

    public function theme(): Theme
    {
        return $this->theme;
    }

    public function head(string $title, string $bodyClass = ''): void
    {
        $lang = $this->translator->htmlLang();
        $dir = $this->translator->dir();
        $theme = $this->theme->dataTheme();
        echo '<!DOCTYPE html><html lang="' . $this->e($lang) . '" dir="' . $this->e($dir) . '" data-theme="' . $this->e($theme) . '">';
        echo '<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">';
        echo '<meta name="color-scheme" content="light dark">';
        echo '<meta name="theme-color" content="#0f172a">';
        echo '<title>' . $this->e($title . ' · ' . $this->appName) . '</title>';
        echo '<link rel="icon" href="assets/favicon.svg" type="image/svg+xml">';
        echo '<link rel="stylesheet" href="style.css?v=' . $this->e($this->version) . '">';
        echo '</head><body class="' . $this->e($bodyClass) . '">';
    }

    public function nav(string $active, ?array $user = null): void
    {
        $links = [
            'dashboard' => ['dashboard.php', 'nav.dashboard'],
            'ddns' => ['manage_ddns.php', 'nav.ddns'],
            'aws' => ['manage_aws.php', 'nav.aws'],
            'registrars' => ['registrars.php', 'nav.registrars'],
            'tools' => ['tools.php', 'nav.tools'],
            'alerts' => ['alerts.php', 'nav.alerts'],
            'users' => ['manage_users.php', 'nav.users'],
            'logs' => ['view_logs.php', 'nav.logs'],
            'settings' => ['settings.php', 'nav.settings'],
            'api' => ['manage_api.php', 'nav.api'],
        ];
        ?>
        <header class="topbar">
            <a class="brand" href="dashboard.php">
                <img src="assets/logo.svg" alt="" width="32" height="32">
                <span class="brand-text"><strong><?= $this->e($this->appName) ?></strong><small><?= $this->e($this->t('app.tagline')) ?></small></span>
            </a>
            <div class="topbar-actions">
                <details class="dropdown">
                    <summary class="btn btn-ghost btn-sm" aria-label="<?= $this->e($this->t('lang.label')) ?>">
                        <?= $this->e(strtoupper(explode('-', $this->translator->locale())[0])) ?>
                    </summary>
                    <div class="dropdown-menu">
                        <?php foreach (Translator::SUPPORTED as $code => $meta): ?>
                            <a href="<?= $this->e($this->localeUrl($code)) ?>" hreflang="<?= $this->e($code) ?>" lang="<?= $this->e($code) ?>" class="<?= $code === $this->translator->locale() ? 'active' : '' ?>">
                                <?= $this->e($meta['label']) ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </details>
                <div class="theme-switch" role="group" aria-label="<?= $this->e($this->t('theme.label')) ?>">
                    <?php foreach (['system', 'light', 'dark'] as $option): ?>
                        <a href="<?= $this->e($this->themeUrl($option)) ?>" class="theme-dot <?= $this->theme->current() === $option ? 'active' : '' ?>"
                           aria-pressed="<?= $this->theme->current() === $option ? 'true' : 'false' ?>"
                           title="<?= $this->e($this->t('theme.' . $option)) ?>">
                            <span aria-hidden="true"><?= $option === 'system' ? '◐' : ($option === 'light' ? '☀' : '☾') ?></span>
                            <span class="sr-only"><?= $this->e($this->t('theme.' . $option)) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
                <?php if ($user !== null): ?>
                    <span class="user-chip" title="<?= $this->e($user['username']) ?>"><?= $this->e($user['username']) ?></span>
                    <?php if (!AuthConfig::isOpen()): ?>
                        <form method="post" action="index.php" class="inline-form">
                            <?= $this->csrfField() ?>
                            <input type="hidden" name="logout" value="1">
                            <button type="submit" class="btn btn-ghost btn-sm"><?= $this->e($this->t('nav.logout')) ?></button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </header>
        <nav class="mainnav" aria-label="<?= $this->e($this->t('nav.primary')) ?>">
            <?php foreach ($links as $key => [$href, $label]): ?>
                <a href="<?= $this->e($href) ?>" class="<?= $active === $key ? 'active' : '' ?>" <?= $active === $key ? 'aria-current="page"' : '' ?>>
                    <?= $this->e($this->t($label)) ?>
                </a>
            <?php endforeach; ?>
        </nav>
        <?php
    }

    public function footer(): void
    {
        ?>
        <footer class="site-footer">
            <span><?= $this->e($this->appName) ?> v<?= $this->e($this->version) ?></span>
            <span><?= $this->e($this->t('footer.built_for')) ?></span>
        </footer>
        <script src="app.js?v=<?= $this->e($this->version) ?>" defer></script>
        </body></html>
        <?php
    }

    public function flashes(): void
    {
        foreach ($_SESSION['flash'] ?? [] as $flash) {
            if (is_array($flash) && isset($flash['message'])) {
                $this->alert((string) ($flash['type'] ?? 'info'), (string) $flash['message']);
            }
        }
        unset($_SESSION['flash']);
    }

    public function alert(string $type, string $message): void
    {
        $allowed = ['success', 'error', 'warning', 'info'];
        $type = in_array($type, $allowed, true) ? $type : 'info';
        echo '<div class="alert alert-' . $this->e($type) . '" role="' . ($type === 'error' ? 'alert' : 'status') . '">' . $this->e($message) . '</div>';
    }

    public function pageHeader(string $title, string $subtitle = '', string $actionsHtml = ''): void
    {
        ?>
        <div class="page-header">
            <div>
                <h1><?= $this->e($title) ?></h1>
                <?php if ($subtitle !== ''): ?><p class="muted"><?= $this->e($subtitle) ?></p><?php endif; ?>
            </div>
            <?php if ($actionsHtml !== ''): ?><div class="page-actions"><?= $actionsHtml ?></div><?php endif; ?>
        </div>
        <?php
    }

    public function csrfField(): string
    {
        return '<input type="hidden" name="csrf" value="' . $this->e(Session::csrfToken()) . '">';
    }

    public function badge(string $label, string $tone = 'neutral'): string
    {
        return '<span class="badge badge-' . $this->e($tone) . '">' . $this->e($label) . '</span>';
    }

    public function statusBadge(?string $status): string
    {
        $status = $status ?: 'unknown';
        $tones = [
            'active' => 'success',
            'expired' => 'danger',
            'expiring' => 'warning',
            'pending' => 'info',
            'transferring' => 'info',
            'redemption' => 'warning',
            'quarantine' => 'warning',
            'deleted' => 'danger',
            'unknown' => 'neutral',
        ];
        $key = 'registrars.status_' . $status;
        $label = $this->translator->has($key) ? $this->t($key) : $status;

        return $this->badge($label, $tones[$status] ?? 'neutral');
    }

    public function providerName(string $provider): string
    {
        $key = 'registrar.provider.' . strtolower($provider);

        return $this->translator->has($key) ? $this->t($key) : ucfirst($provider);
    }

    public function formatDate(mixed $value, bool $withTime = true): string
    {
        return $this->translator->formatDate($value, $withTime);
    }

    /**
     * Human-readable duration for a sync job, e.g. "2.4 s".
     */
    public function formatDuration(int $milliseconds): string
    {
        if ($milliseconds < 1000) {
            return $milliseconds . ' ms';
        }

        return number_format($milliseconds / 1000, 1, '.', '') . ' s';
    }

    public function registrarJobTone(?array $job): string
    {
        return match (is_array($job) ? (string) ($job['status'] ?? '') : '') {
            'pending', 'running' => 'info',
            'success' => 'success',
            'failed' => 'error',
            'skipped' => 'neutral',
            default => 'neutral',
        };
    }

    public function registrarJobLabel(?array $job): string
    {
        if (!is_array($job)) {
            return '';
        }

        return match ((string) ($job['status'] ?? '')) {
            'pending' => $this->t('registrars.sync_job_pending'),
            'running' => $this->t('registrars.sync_job_running'),
            'success' => $this->t('registrars.sync_job_success', [
                'count' => (int) ($job['domain_count'] ?? 0),
                'duration' => $this->formatDuration((int) ($job['duration_ms'] ?? 0)),
            ]),
            'failed' => $this->t('registrars.sync_job_failed'),
            'skipped' => $this->t('registrars.sync_job_skipped'),
            default => '',
        };
    }

    /**
     * Banner text for the live sync status region.
     *
     * @param list<array<string, mixed>> $activeJobs
     * @param list<array<string, mixed>> $recentJobs
     * @return array{tone: string, text: string}|null
     */
    public function registrarSyncBanner(array $activeJobs, array $recentJobs): ?array
    {
        if ($activeJobs !== []) {
            return [
                'tone' => 'info',
                'text' => $this->t('registrars.sync_banner_running', ['count' => count($activeJobs)]),
            ];
        }

        $summary = ['ok' => 0, 'failed' => 0, 'skipped' => 0];
        foreach ($recentJobs as $job) {
            $status = (string) ($job['status'] ?? '');
            if ($status === 'success') {
                $summary['ok']++;
            } elseif ($status === 'failed') {
                $summary['failed']++;
            } elseif ($status === 'skipped') {
                $summary['skipped']++;
            }
        }
        if ($summary['ok'] + $summary['failed'] + $summary['skipped'] === 0) {
            return null;
        }

        return [
            'tone' => $summary['failed'] > 0 ? 'error' : ($summary['ok'] > 0 ? 'success' : 'info'),
            'text' => $this->t('registrars.sync_banner_done', $summary),
        ];
    }

    public function emptyState(string $title, string $message = ''): void
    {
        ?>
        <div class="empty-state">
            <div class="empty-icon" aria-hidden="true">◇</div>
            <h2><?= $this->e($title) ?></h2>
            <?php if ($message !== ''): ?><p class="muted"><?= $this->e($message) ?></p><?php endif; ?>
        </div>
        <?php
    }

    public function pagination(int $page, int $pages, array $query = []): void
    {
        if ($pages <= 1) {
            return;
        }
        $link = static function (int $target) use ($query): string {
            $params = array_merge($query, ['page' => $target]);

            return '?' . http_build_query($params);
        };
        ?>
        <nav class="pagination" aria-label="<?= $this->e($this->t('common.pagination')) ?>">
            <?php if ($page > 1): ?><a class="btn btn-sm" href="<?= $this->e($link($page - 1)) ?>"><?= $this->e($this->t('common.previous')) ?></a><?php endif; ?>
            <span><?= $this->e($this->t('common.page_of', ['page' => $page, 'pages' => $pages])) ?></span>
            <?php if ($page < $pages): ?><a class="btn btn-sm" href="<?= $this->e($link($page + 1)) ?>"><?= $this->e($this->t('common.next')) ?></a><?php endif; ?>
        </nav>
        <?php
    }

    public function localeUrl(string $locale): string
    {
        $query = $_GET;
        $query['lang'] = $locale;

        return $this->selfUrl($query);
    }

    public function themeUrl(string $theme): string
    {
        $query = $_GET;
        $query['theme'] = $theme;

        return $this->selfUrl($query);
    }

    public function absoluteUrl(string $path = ''): string
    {
        if (APP_URL !== '') {
            return APP_URL . '/' . ltrim($path, '/');
        }

        $scheme = Security::isHttps() ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';

        return $scheme . '://' . $host . '/' . ltrim($path, '/');
    }

    /**
     * @param array<string, mixed> $query
     */
    private function selfUrl(array $query): string
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? 'index.php', PHP_URL_PATH) ?: 'index.php';

        return $path . ($query !== [] ? '?' . http_build_query($query) : '');
    }
}

