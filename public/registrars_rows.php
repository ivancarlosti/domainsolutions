<?php

declare(strict_types=1);

require __DIR__ . '/auth.php';

use DomainSolutions\ServiceFactory;

$factory = new ServiceFactory($app);
$repository = $factory->registrars();

$filters = [
    'provider' => trim((string) ($_GET['provider'] ?? '')),
    'status' => trim((string) ($_GET['status'] ?? '')),
    'days' => max(0, (int) ($_GET['days'] ?? 0)),
    'search' => trim((string) ($_GET['search'] ?? '')),
];
[$sort, $dir] = $repository->normalizeSort(
    (string) ($_GET['sort'] ?? ''),
    (string) ($_GET['dir'] ?? 'asc')
);

$perPage = 50;
$page = max(1, (int) ($_GET['page'] ?? 1));
$data = $repository->paginate($filters, $page, $perPage, true, $sort, $dir);
$total = (int) $data['total'];
$rows = $data['rows'];
$now = $app->clock->now();

ob_start();
if ($rows !== []) {
    require $app->root . '/src/View/partials/registrar-rows.php';
}
$html = (string) ob_get_clean();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode([
    'ok' => true,
    'html' => $html,
    'page' => $page,
    'per_page' => $perPage,
    'total' => $total,
    'has_more' => $page * $perPage < $total,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
