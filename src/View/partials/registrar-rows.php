<?php

declare(strict_types=1);

/**
 * Rendered registrar table rows. Shared by the initial page render and the
 * scroll loader (public/registrars_rows.php) so both produce identical markup.
 *
 * @var \DomainSolutions\View\View $view
 * @var list<array<string, mixed>> $rows
 * @var DateTimeImmutable $now
 */

foreach ($rows as $domain):
    $expires = null;
    if (!empty($domain['expires_at'])) {
        try {
            $expires = new DateTimeImmutable((string) $domain['expires_at'], new DateTimeZone('UTC'));
        } catch (Throwable) {
            $expires = null;
        }
    }
    $daysLeft = $expires !== null ? (int) floor(($expires->getTimestamp() - $now->getTimestamp()) / 86400) : null;
    $nameservers = !empty($domain['nameservers']) ? array_filter(explode(',', (string) $domain['nameservers'])) : [];
    $isPresent = (int) ($domain['is_present'] ?? 1) === 1;
    $isManual = (string) ($domain['provider'] ?? '') === \DomainSolutions\Registrar\NicBrRegistrar::PROVIDER;
    ?>
    <tr class="<?= $isPresent ? '' : 'row-danger' ?>">
        <td><?= $view->e($view->providerName((string) $domain['provider'])) ?></td>
        <td>
            <strong class="mono"><?= $view->e($domain['domain']) ?></strong>
            <?php if ($isManual && !empty($domain['expected_handle'])): ?><div class="muted small"><?= $view->e($view->t('registrars.manual_expected', ['handle' => (string) $domain['expected_handle']])) ?></div><?php endif; ?>
            <?php if (!empty($domain['provider_status'])): ?><div class="muted small" title="<?= $view->e($domain['registry_statuses'] ?? '') ?>"><?= $view->e(mb_substr((string) $domain['provider_status'], 0, 80)) ?></div><?php endif; ?>
        </td>
        <td><?= $isPresent ? $view->statusBadge((string) $domain['status']) : $view->badge($view->t('registrars.missing'), 'danger') ?></td>
        <td><?= $expires !== null ? $view->e($view->formatDate($expires, false)) : '—' ?></td>
        <td>
            <?php if ($daysLeft === null): ?>—<?php elseif ($daysLeft < 0): ?><?= $view->badge($view->t('registrars.status_expired'), 'danger') ?><?php else: ?><span class="<?= $daysLeft <= 7 ? 'text-danger' : ($daysLeft <= 30 ? 'text-warning' : '') ?>"><?= $view->e((string) $daysLeft) ?></span><?php endif; ?>
        </td>
        <td><?= $domain['auto_renew'] === null ? '—' : $view->badge((int) $domain['auto_renew'] === 1 ? $view->t('common.yes') : $view->t('common.no'), (int) $domain['auto_renew'] === 1 ? 'success' : 'warning') ?></td>
        <td><?= $domain['locked'] === null ? '—' : $view->badge((int) $domain['locked'] === 1 ? $view->t('common.yes') : $view->t('common.no'), (int) $domain['locked'] === 1 ? 'success' : 'neutral') ?></td>
        <td class="small"><?= $nameservers === [] ? '—' : $view->e(implode(', ', array_slice($nameservers, 0, 2)) . (count($nameservers) > 2 ? ' +' . (count($nameservers) - 2) : '')) ?></td>
        <td><?= $view->e($view->formatDate($domain['last_seen_at'] ?? null, false)) ?></td>
        <td class="text-end">
            <?php if (!$isPresent): ?>
                <form method="post" action="registrars.php" class="inline-form">
                    <?= $view->csrfField() ?>
                    <input type="hidden" name="domain_id" value="<?= (int) ($domain['id'] ?? 0) ?>">
                    <button type="submit" name="delete_missing" value="1" class="btn btn-sm btn-danger" title="<?= $view->e($view->t('registrars.delete')) ?>" aria-label="<?= $view->e($view->t('registrars.delete')) ?>">
                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v5"/><path d="M14 11v5"/></svg>
                    </button>
                </form>
            <?php else: ?>
                <span class="muted">—</span>
            <?php endif; ?>
        </td>
    </tr>
<?php endforeach;
