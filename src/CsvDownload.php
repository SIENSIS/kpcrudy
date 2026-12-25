<?php

declare(strict_types=1);

namespace Kpcrudy;

use CodeIgniter\HTTP\DownloadResponse;
use RuntimeException;

/**
 * Descàrrega CSV des d'un fitxer temporal, que s'envia per trossos i s'esborra al final: una
 * exportació gran no passa mai sencera per la memòria.
 */
class CsvDownload extends DownloadResponse
{
    private readonly string $file;

    public function __construct(string $filename)
    {
        parent::__construct($filename, false);

        $file = tempnam(sys_get_temp_dir(), 'kpcrudy-csv-');

        if ($file === false) {
            throw new RuntimeException(lang('Kpcrudy.exceptions.cannotCreateDir', [sys_get_temp_dir()]));
        }

        $this->file = $file;
        $this->setFilePath($file);
        $this->setContentType('text/csv', 'UTF-8');
        $this->setHeader('X-Content-Type-Options', 'nosniff');
        // Ja d'entrada: CodeIgniter no la posa fins que envia la resposta, i un filtre la pot voler llegir
        $this->setHeader('Content-Disposition', 'attachment; filename="' . addslashes($filename) . '"');
    }

    /**
     * @return resource
     */
    public function open()
    {
        $handle = fopen($this->file, 'wb');

        return $handle !== false ? $handle : throw new RuntimeException(lang('Kpcrudy.exceptions.cannotCreateDir', [$this->file]));
    }

    /**
     * El contingut, per als filtres i les proves. En enviar la resposta no es fa servir.
     */
    public function getBody(): string
    {
        return (string) file_get_contents($this->file);
    }

    public function __destruct()
    {
        if (is_file($this->file)) {
            @unlink($this->file);
        }
    }
}
