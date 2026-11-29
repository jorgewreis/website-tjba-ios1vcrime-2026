<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2).'/scripts/migrate-processo-djen-vinculo.php';

$cases = [
    [['GRANT ALL PRIVILEGES ON `vara_prod`.* TO `app`@`localhost`'], 'vara_prod', true],
    [['GRANT CREATE, ALTER ON `vara_prod`.* TO `app`@`localhost`'], 'vara_prod', true],
    [['GRANT CREATE ON `vara_prod`.* TO `app`@`localhost`'], 'vara_prod', false],
    [['GRANT CREATE, ALTER ON `other_db`.* TO `app`@`localhost`'], 'vara_prod', false],
    [['GRANT `djen_migration_role` TO `app`@`localhost`'], 'vara_prod', false],
    [[
        'GRANT CREATE, ALTER ON *.* TO `app`@`localhost`',
        'REVOKE CREATE ON `vara_prod`.* FROM `app`@`localhost`',
    ], 'vara_prod', false],
    [[
        'GRANT ALL PRIVILEGES ON *.* TO `app`@`localhost`',
        'REVOKE CREATE ON `vara_prod`.* FROM `app`@`localhost`',
    ], 'vara_prod', false],
    [[
        'GRANT ALL PRIVILEGES ON `vara_prod`.* TO `app`@`localhost`',
        'REVOKE CREATE ON `other_db`.* FROM `app`@`localhost`',
    ], 'vara_prod', true],
];
foreach ($cases as [$grants, $database, $expected]) {
    if (djenGrantsAllowSchemaDdl($grants, $database) !== $expected) {
        fwrite(STDERR, "Djen privilege guard mismatch\n");
        exit(1);
    }
}
echo "DJEN migration privilege guard: PASS\n";
