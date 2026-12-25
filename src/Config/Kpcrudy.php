<?php

declare(strict_types=1);

namespace Kpcrudy\Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Configuració global de Kpcrudy.
 *
 * Per canviar-la des del projecte crea app/Config/Kpcrudy.php amb una classe
 * Config\Kpcrudy que estengui aquesta.
 */
class Kpcrudy extends BaseConfig
{
    /**
     * Tema per defecte: 'bootstrap5', 'w3css', 'tailwind' o un de $themes.
     */
    public string $theme = 'bootstrap5';

    /**
     * Temes addicionals: nom => directori amb les plantilles, o bé
     * nom => ['path' => directori, 'parent' => tema pare].
     * Les plantilles que no existeixin en un tema es carreguen del pare i,
     * al final, de 'bootstrap5'.
     *
     * Exemples:
     *     'admin'  => APPPATH . 'Views/kpcrudy/admin'
     *     'w3teal' => ['path' => APPPATH . 'Views/kpcrudy/w3teal', 'parent' => 'w3css']
     *
     * @var array<string, string|array{path: string, parent?: string}>
     */
    public array $themes = [];

    /**
     * Layout que embolcalla el CRUD:
     *  - 'default': pàgina HTML completa del tema (layout.php)
     *  - false:     només el fragment HTML del CRUD
     *  - qualsevol altre valor: nom d'una vista de CodeIgniter que rebrà
     *    les variables $kpcrudy (HTML del CRUD) i $title, més les de
     *    Crud::setLayoutData().
     */
    public string|false $layout = 'default';

    /**
     * Amb un layout del projecte que fa servir seccions ($this->renderSection()),
     * nom de la secció on va el CRUD (p. ex. 'content'). Aleshores $layout és la
     * vista que s'estén amb $this->extend(). null = el layout rep $kpcrudy.
     */
    public ?string $layoutSection = null;

    /**
     * Si el CRUD mostra el seu títol (<h1>). Posa-ho a false si el layout del
     * projecte ja mostra el títol de la pàgina (el rep a $title o amb Crud::getTitle()).
     */
    public bool $showTitle = true;

    /**
     * Missatges del CRUD (desat, esborrat, error...) a les claus de sessió del
     * projecte en lloc del bloc d'avisos propi: tipus => clau de flashdata.
     * Tipus: success, danger, warning, info. Exemple, amb els noms habituals de
     * CodeIgniter: ['success' => 'message', 'danger' => 'error', 'warning' => 'warning'].
     * Els tipus que no hi siguin es continuen mostrant dins el CRUD. La clau 'details'
     * rep les línies de detall (list<string>) d'una acció en bloc a mitges.
     *
     * @var array<string, string>
     */
    public array $flashKeys = [];

    /**
     * Si els missatges d'error de desar o esborrar porten el text de l'excepció (que
     * sempre va al registre d'errors): null = només fora de producció, false = mai
     * (cap detall intern a la pantalla), true = sempre.
     */
    public ?bool $errorDetails = null;

    public int $perPage = 25;

    /**
     * @var list<int>
     */
    public array $perPageOptions = [10, 25, 50, 100];

    /**
     * Llistats amb AJAX a tots els CRUD: la cerca, els filtres, l'ordre i la paginació només
     * canvien la taula, i les opcions dels filtres que surten de la base de dades es carreguen
     * en obrir el panell. Un CRUD ho pot canviar amb ajaxList().
     */
    public bool $ajaxList = false;

    /**
     * Opcions per defecte d'ajaxList(): 'live' (cerca mentre s'escriu, a més d'amb Enter o el
     * botó), 'minChars' (caràcters mínims) i 'delay' (mil·lisegons sense escriure).
     *
     * @var array{live?: bool, minChars?: int, delay?: int}
     */
    public array $ajaxOptions = ['live' => false, 'minChars' => 2, 'delay' => 400];

    public string $dateFormat     = 'd/m/Y';
    public string $datetimeFormat = 'd/m/Y H:i';

    /**
     * Zona horària en què es mostren i s'editen els camps `datetime` (p. ex. 'Europe/Madrid'):
     * llistat, fitxa, formulari, filtres, exportació i importació CSV. Els valors es desen a la
     * base de dades en `$storageTimezone`. null: sense conversió (es mostren tal com es desen).
     * Un CRUD el pot canviar amb setTimezone(); un camp, amb l'opció 'timezone' => false.
     */
    public ?string $timezone = null;

    /**
     * Zona horària dels valors `datetime` desats a la base de dades. null: la de PHP
     * (date_default_timezone_get(), a CodeIgniter Config\App::$appTimezone, normalment 'UTC').
     */
    public ?string $storageTimezone = null;

    /**
     * Nombre màxim de caràcters dels textos al llistat (0 = sense límit).
     */
    public int $listTruncate = 60;

    /**
     * Dedueix regles de validació a partir de l'estructura de la taula
     * (NOT NULL => required, VARCHAR(n) => max_length[n], tipus...).
     */
    public bool $inferRules = true;

    public string $csvDelimiter = ';';
    public bool $csvBom         = true;

    /**
     * Nombre màxim de files d'una exportació CSV (0 = sense límit). Si el
     * llistat filtrat en té més, es demana a l'usuari que el filtri.
     */
    public int $exportMaxRows = 100000;

    /**
     * Registres que es miren com a màxim cada vegada que es buida la paperera: si n'hi ha més, es
     * diu i es pot tornar a buidar.
     */
    public int $emptyTrashMaxRows = 1000;

    /**
     * Registres d'un llistat amb tree(): amb més, surt sense l'arbre (0 = sense límit). L'arbre es
     * calcula amb l'id i el pare de tots.
     */
    public int $treeMaxRows = 5000;

    /**
     * Avisa si algú altre ha canviat el registre mentre s'editava. Necessita el camp ocult
     * _kp_record del formulari (un tema propi sense ell no ho comprova).
     */
    public bool $detectChanges = true;

    /**
     * Verifica el token CSRF de les peticions POST del CRUD quan el filtre
     * 'csrf' de CodeIgniter no està actiu per a la ruta. Desactiva-ho només
     * si el projecte protegeix les peticions d'una altra manera.
     */
    public bool $csrfProtection = true;

    /**
     * Classe que decideix els permisos de tots els CRUD (ha d'implementar
     * Kpcrudy\PermissionResolver). Rep el recurs (setResource(), per defecte la
     * taula), l'operació i el registre. null = cap resolutor: només compten
     * les regles de setPermission() de cada CRUD.
     *
     * @var class-string<\Kpcrudy\PermissionResolver>|null
     */
    public ?string $permissionResolver = null;

    /**
     * Què passa amb una operació sobre la qual ni el resolutor ni setPermission()
     * diuen res: false (per defecte) la permet; true la denega. Amb true, cada
     * CRUD o el resolutor ha de permetre explícitament el que es pot fer.
     */
    public bool $denyByDefault = false;

    /**
     * En desenvolupament, comprova que cap ruta del projecte xoqui amb les de
     * Crud::routes() (vegeu Crud::checkRoutes()). Desactiva-ho només si tens una
     * ruta que substitueix una operació del CRUD a propòsit.
     */
    public bool $checkRoutes = true;

    /**
     * Emmascara els identificadors de les URL de tots els CRUD (edit/Xk3f9...
     * en lloc d'edit/5). Cada CRUD ho pot canviar amb maskIds().
     */
    public bool $maskIds = false;

    /**
     * Clau per emmascarar els identificadors. Si és buida es fa servir la
     * d'encriptació de CodeIgniter (encryption.key) i, si tampoc n'hi ha, una
     * clau aleatòria desada a writable/kpcrudy/mask.key. Si canvia, canvien
     * tots els codis (els enllaços antics deixen de funcionar).
     */
    public string $maskKey = '';

    /**
     * Classe que emmascara els identificadors (ha d'implementar Kpcrudy\IdMasker).
     *
     * @var class-string<\Kpcrudy\IdMasker>
     */
    public string $idMasker = \Kpcrudy\DefaultIdMasker::class;

    /**
     * Noms de camp (o parts del nom separades per "_") que es consideren
     * secrets: no surten per defecte al llistat, la fitxa, la cerca,
     * l'exportació ni els formularis. Es poden mostrar indicant-los explícitament.
     *
     * @var list<string>
     */
    public array $sensitiveFields = [
        'password', 'passwd', 'pass', 'pwd', 'contrasenya', 'contrasena',
        'secret', 'token', 'salt', 'hash', 'apikey', 'otp', 'totp', '2fa',
    ];

    /**
     * Límits per defecte de la importació CSV (enableImport()).
     */
    public int $importMaxRows = 1000;
    public int $importMaxSize = 2048;

    /**
     * Directori i URL base per als fitxers pujats. A cada camp s'hi afegeix
     * una subcarpeta amb el nom de la taula, si no s'indica 'path' al camp.
     */
    public string $uploadPath = FCPATH . 'uploads';
    public string $uploadUrl  = 'uploads';

    /**
     * Com s'inclouen el CSS i el JavaScript de kpcrudy (src/Assets/):
     *  - 'inline'   dins de blocs <style>/<script> amb el nonce de la CSP (per defecte);
     *  - 'external' com a fitxers enllaçats des de $assetsUrl, sense cap codi en línia.
     *    Copia'ls amb "php spark kpcrudy:publish assets" (a $assetsPath) a cada versió nova.
     */
    public string $assetsMode = 'inline';

    /**
     * URL dels fitxers publicats (relativa a base_url() o absoluta) i directori on
     * els copia "php spark kpcrudy:publish assets".
     */
    public string $assetsUrl  = 'assets/kpcrudy';
    public string $assetsPath = FCPATH . 'assets/kpcrudy';

    /**
     * Gestor dels fitxers pujats per a tots els CRUD (Kpcrudy\Storage\UploadHandler):
     * el nom d'una classe o una instància. null = kpcrudy els desa a $uploadPath.
     * Un camp en pot fer servir un altre: fieldType('photo', 'image', ['handler' => ...]).
     *
     * @var class-string<\Kpcrudy\Storage\UploadHandler>|\Kpcrudy\Storage\UploadHandler|null
     */
    public string|object|null $uploadHandler = null;

    /**
     * Mida màxima per defecte dels fitxers pujats, en KB.
     */
    public int $uploadMaxSize = 2048;

    /**
     * Extensions permeses per defecte als camps 'upload'.
     *
     * @var list<string>
     */
    public array $uploadAllowed = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'txt', 'csv', 'zip',
        'doc', 'docx', 'xls', 'xlsx', 'odt', 'ods', 'odp', 'ppt', 'pptx',
    ];

    /**
     * Extensions permeses per defecte als camps 'image'.
     *
     * @var list<string>
     */
    public array $imageAllowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /**
     * Recursos CDN que carrega el layout per defecte.
     */
    public string $bootstrapCss = 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css';
    public string $bootstrapJs  = 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js';
    public string $iconsCss     = 'https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css';

    /**
     * Fitxers dels temes w3css i tailwind. $tailwindCss buit: el "Play CDN" de Tailwind, que genera
     * el CSS al navegador i només és per provar; en producció, compila el CSS i posa'n la URL.
     */
    public string $w3Css       = 'https://cdn.jsdelivr.net/npm/w3-css@4.1.0/w3.css';
    public string $tailwindCss = '';

    /**
     * Resum (Subresource Integrity) dels fitxers d'altres servidors: el navegador refusa el que no
     * hi coincideix. Si canvies una de les URL d'aquí dalt, afegeix-hi el seu.
     *
     * @var array<string, string> URL => resum
     */
    public array $integrity = [
        'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css' => 'sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH',
        'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js' => 'sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz',
        'https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css' => 'sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+',
        'https://cdn.jsdelivr.net/npm/w3-css@4.1.0/w3.css' => 'sha384-ulJRlCv+wLM3GCuC2UMiWfLyFgXNFWwhCmrkV2tkbU3wcKPW8t9SKRaJdPKBU+Nd',
    ];
}
