<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$applied = (new \DomainSolutions\Db\Migrator($db, $root . '/migrations'))->run();
if ($applied === []) {
    fwrite(STDOUT, "Database is up to date.\n");
    exit(0);
}

foreach ($applied as $version) {
    fwrite(STDOUT, "Applied {$version}\n");
}
