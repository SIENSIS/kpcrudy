<?php

declare(strict_types=1);

namespace Kpcrudy\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Kpcrudy\Crud;

/**
 * Esborra els fitxers de les importacions CSV abandonades. Per a una tasca programada:
 *
 *     php spark kpcrudy:cleanup
 */
class Cleanup extends BaseCommand
{
    protected $group       = 'Kpcrudy';
    protected $name        = 'kpcrudy:cleanup';
    protected $description = 'Deletes the files of the CSV imports abandoned more than an hour ago.';
    protected $usage       = 'kpcrudy:cleanup';

    public function run(array $params)
    {
        CLI::write(Crud::purgeImportFiles() . ' files deleted.');

        return EXIT_SUCCESS;
    }
}
