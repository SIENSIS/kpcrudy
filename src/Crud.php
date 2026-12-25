<?php

declare(strict_types=1);

namespace Kpcrudy;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Events\Events;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Filters\CSRF;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Model;
use CodeIgniter\Router\RouteCollection;
use Kpcrudy\Concerns\ImportsCsv;
use Kpcrudy\Config\Kpcrudy as KpcrudyConfig;
use Kpcrudy\Exceptions\CrudCapturedException;
use Kpcrudy\Storage\UploadHandler;
use Kpcrudy\Storage\UploadRejectedException;
use RuntimeException;
use Throwable;

/**
 * Generador de CRUD automàtic per a CodeIgniter 4.
 *
 * Ús bàsic dins d'un controlador:
 *
 *     $crud = new \Kpcrudy\Crud();
 *     $crud->setTable('clients')->setSubject('Client', 'Clients');
 *     return $crud->render();
 *
 * Les operacions es resolen a partir de la URL:
 *     base               llistat
 *     base/trash         paperera
 *     base/add           formulari d'alta
 *     base/edit/{id}     formulari d'edició
 *     base/show/{id}     fitxa de detall
 *     base/export        exportació CSV (GET)
 *     base/delete/{id}, base/restore/{id}, base/purge/{id},
 *     base/emptytrash, base/bulk (POST)
 */
class Crud
{
    use ImportsCsv;

    /**
     * Operacions que reben un identificador: base/{operació}/{id}
     */
    public const ID_OPERATIONS = ['edit', 'show', 'delete', 'restore', 'purge'];

    /**
     * Operacions sense identificador: base/{operació}
     */
    public const OPERATIONS = ['add', 'trash', 'export', 'import', 'bulk', 'emptytrash', 'lookup'];

    /**
     * Permisos que en pressuposen d'altres perquè tinguin sentit a la interfície
     * (p. ex. editar sense veure el llistat). El CRUD no els aplica: són per al
     * projecte, p. ex. per completar els permisos en concedir-los (vegeu impliedPermissions()).
     */
    public const IMPLIED_PERMISSIONS = [
        'add'     => ['list'],
        'edit'    => ['list', 'show'],
        'delete'  => ['list'],
        'export'  => ['list'],
        'import'  => ['list', 'add'],
        'trash'   => ['list'],
        'restore' => ['trash'],
        'purge'   => ['trash'],
        'search'  => ['list'],
        'filters' => ['list'],
        'bulk'    => ['list'],
    ];

    /**
     * Tipus de camp que es mostren com a desplegable.
     */
    protected const SELECT_TYPES = ['relation', 'relation_nn', 'enum', 'select', 'boolean', 'multiselect'];

    protected KpcrudyConfig $config;
    protected IncomingRequest $request;
    protected ?BaseConnection $db = null;
    protected ?Model $model       = null;
    protected ?string $table      = null;
    protected ?string $primaryKey = null;
    protected ?string $subject    = null;
    protected ?string $subjectPlural = null;

    /** @var list<string>|null */
    protected ?array $columns = null;

    /** @var list<string>|null */
    protected ?array $addFields = null;

    /** @var list<string>|null */
    protected ?array $editFields = null;

    /** @var list<string>|null */
    protected ?array $showFields = null;

    /** @var list<string>|null */
    protected ?array $searchFields = null;

    /** @var list<string>|null */
    protected ?array $filterFields = null;

    /**
     * Taula en arbre (tree()): camp pare, ordre entre germans, columna sagnada i profunditat màxima.
     *
     * @var array{parent: string, order: string|null, label: string|null, maxDepth: int}|null
     */
    protected ?array $tree = null;

    /**
     * Prioritat de les columnes en pantalles petites (columnPriority()): columna => 1..4.
     *
     * @var array<string, int>
     */
    protected array $columnPriority = [];

    /**
     * Accions de fila en un menú "⋯" (rowActionsMenu()): null = mai, 0 = sempre,
     * N = quan n'hi ha més de N.
     */
    protected ?int $actionsMenu = null;

    /**
     * Files com a targetes en pantalles estretes (mobileCards()).
     */
    protected bool $mobileCards = false;

    /**
     * Llistat amb AJAX (ajaxList()): cerca, filtres, ordre i paginació sense recarregar la pàgina.
     */
    protected bool $ajaxList;

    /**
     * @var array{live: bool, minChars: int, delay: int}
     */
    protected array $ajaxOptions = ['live' => false, 'minChars' => 2, 'delay' => 400];

    /**
     * Parts del llistat que demana la petició actual (capçalera X-Kpcrudy-Part): 'results',
     * 'filters'; buit = la pàgina sencera.
     *
     * @var list<string>
     */
    protected array $ajaxParts = [];

    /**
     * Si les opcions dels filtres que surten de la base de dades es deixen per quan s'obri el
     * panell: només es consulta el valor triat.
     */
    protected bool $deferOptions = false;

    /**
     * Text dels valors dels filtres de relació ja validats sense carregar totes les opcions
     * del desplegable (validFilters()).
     *
     * @var array<string, string>
     */
    protected array $checkedFilters = [];

    /**
     * Si l'exportació CSV porta una columna per idioma dels camps traduïts (exportTranslations()).
     */
    protected bool $exportAllLocales = false;

    /**
     * Condicions pròpies del cercador (searchCallback()).
     *
     * @var list<Closure>
     */
    protected array $searchCallbacks = [];

    /**
     * Filtres propis (addFilter()): clau => definició.
     *
     * @var array<string, array{label: string, type: string, options: array<string, string>|Closure|null, apply: Closure}>
     */
    protected array $customFilters = [];

    /** @var list<string>|null */
    protected ?array $exportColumns = null;

    /** @var list<string> */
    protected array $unsortable = [];

    /** @var array<string, string> */
    protected array $labels = [];

    /** @var array<string, array{type: string, options: array<string, mixed>}> */
    protected array $types = [];

    /** Zona horària de visualització dels camps `datetime` (setTimezone()); null: la de la configuració. */
    protected ?string $timezone = null;

    /** @var array<string, list<string>> */
    protected array $rules = [];

    /** @var list<string> */
    protected array $required = [];

    /** @var list<string> */
    protected array $readonly = [];

    /**
     * Camps ocults a tot arreu (hideFields()).
     *
     * @var list<string>
     */
    protected array $hidden = [];

    /**
     * Decisions del resolutor sense registre, per operació (es repeteixen molt en una pàgina).
     *
     * @var array<string, bool|null>
     */
    protected array $resolverCache = [];

    /** @var array<string, mixed> */
    protected array $defaults = [];

    /** @var array<string, string> */
    protected array $help = [];

    /** @var array<string, array<string, mixed>> */
    protected array $relations = [];

    /** @var array<string, array<string, mixed>> */
    protected array $relationsNN = [];

    /**
     * Traduccions en una taula filla (setTranslations()).
     *
     * @var array<string, mixed>|null
     */
    protected ?array $translations = null;

    /**
     * Traduccions enviades amb el formulari que s'està desant: [locale => [camp => valor]].
     *
     * @var array<string, array<string, string>>
     */
    protected array $postedTranslations = [];

    /** @var array<string, Closure> */
    protected array $columnCallbacks = [];

    /** @var array<string, Closure> */
    protected array $fieldCallbacks = [];

    /** @var array<string, Closure> */
    protected array $exportCallbacks = [];

    /** @var array<string, Closure> */
    protected array $hooks = [];

    /** @var list<array<string, mixed>> */
    protected array $actions = [];

    /** @var list<array<string, mixed>> */
    protected array $headerActions = [];

    /** @var array<string, array<string, mixed>> */
    protected array $bulkActions = [];

    /**
     * Operacions pròpies (addOperation()): clau => definició.
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $operations = [];

    /**
     * requireSignature('*'): també les operacions pròpies, encara que s'afegeixin després.
     */
    protected bool $signAll = false;

    /** @var array<string, bool|Closure> */
    protected array $permissions = [];

    /**
     * Identificador del CRUD per al resolutor de permisos (per defecte, la taula).
     */
    protected ?string $resource = null;

    /**
     * Resolutor de permisos d'aquest CRUD: null = el de la configuració.
     */
    protected PermissionResolver|Closure|null $resolver = null;

    protected bool $resolverResolved = false;

    /** @var array<string, mixed> */
    protected array $where = [];

    /**
     * Condicions pròpies de where(Closure): fn (BaseBuilder $builder, Crud $crud): mixed
     *
     * @var list<Closure>
     */
    protected array $whereCallbacks = [];

    /**
     * Com s'anomena un registre als resultats d'una acció en bloc (recordLabel()):
     * un nom de columna o fn (array $row): string; null = automàtic.
     */
    protected Closure|string|null $recordLabel = null;

    protected ?bool $softDeletes   = null;
    protected string $deletedField = 'deleted_at';
    protected ?string $createdField = null;
    protected ?string $updatedField = null;

    protected int $perPage;

    /** @var list<int> */
    protected array $perPageOptions;

    /** @var array{0: string, 1: string}|null */
    protected ?array $defaultOrder = null;

    protected ?string $baseUrl = null;
    protected ?string $backUrl = null;
    protected bool $maskIds;
    protected ?string $maskContext = null;
    protected ?IdMasker $masker    = null;

    /**
     * Operacions que només s'obren amb una URL signada (requireSignature()).
     *
     * @var list<string>
     */
    protected array $signedOperations = [];

    /**
     * Durada (segons) dels enllaços que el CRUD signa quan la petició actual no
     * és signada; null = no caduquen.
     */
    protected ?int $signTtl = null;

    /**
     * Caducitat dels enllaços que signa el CRUD en aquesta petició: la de la
     * URL signada amb què s'ha entrat (així navegar no allarga la validesa).
     */
    protected ?int $signExpires = null;

    protected bool $signatureChecked = false;

    /**
     * Si en aquesta petició el CRUD pot signar els enllaços que genera. Només ho
     * fa si s'hi ha entrat amb una URL signada d'un llistat, o per una operació
     * de $signFrom: compartir una fitxa no dona accés al llistat, i una petició
     * sense signatura no aconsegueix mai enllaços signats.
     */
    protected bool $signAllowed = false;

    /**
     * Operacions que, obertes sense signatura, poden repartir enllaços signats.
     *
     * @var list<string>
     */
    protected array $signFrom = [];
    protected ?UrlSigner $signer      = null;

    /**
     * Si ja s'han comprovat les rutes dels CRUD en aquesta petició (checkRoutes()).
     */
    protected static bool $routesChecked = false;

    /**
     * Les operacions pròpies que routes() accepta a l'opció 'without'.
     */
    /**
     * Com a molt, tantes línies de detall al resultat d'una acció en bloc (després, "i N més").
     */
    protected const MAX_BULK_DETAILS = 50;

    protected const ROUTE_OPERATIONS = ['add', 'export', 'import', 'bulk', 'trash', 'emptytrash', 'restore', 'purge', 'edit', 'show', 'delete'];

    /**
     * Si render() ha d'aturar-se i lliurar el CRUD a Crud::capture().
     */
    protected static bool $capturing = false;
    protected string $theme;
    protected string|false $layout;
    protected ?string $layoutSection;
    protected bool $showTitle;

    /** @var array<string, mixed> */
    protected array $layoutData = [];

    /**
     * Títol de la pàgina que s'ha generat (getTitle()).
     */
    protected ?string $pageTitle = null;

    /**
     * Estructura de la taula: nom de camp => metadades.
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $meta = [];

    protected bool $booted = false;

    /** @var array<string, array<string, string>> */
    protected array $optionsCache = [];

    public function __construct(?KpcrudyConfig $config = null)
    {
        $config ??= config('Kpcrudy');

        $this->config         = $config instanceof KpcrudyConfig ? $config : new KpcrudyConfig();
        $this->request        = static::webRequest(service('request'));
        $this->perPage        = $this->config->perPage;
        $this->perPageOptions = $this->config->perPageOptions;
        $this->theme          = $this->config->theme;
        $this->layout         = $this->config->layout;
        $this->layoutSection  = $this->config->layoutSection;
        $this->showTitle      = $this->config->showTitle;
        $this->maskIds        = $this->config->maskIds;

        $this->ajaxList($this->config->ajaxList, $this->config->ajaxOptions);

        helper('url');
    }

    /**
     * Petició amb què treballa el CRUD (per defecte, la del servei 'request').
     * Útil en proves o per construir un CRUD des d'una ordre de spark.
     */
    public function setRequest(IncomingRequest $request): static
    {
        $this->request = $request;

        return $this;
    }

    /**
     * La petició web actual, o una petició GET buida quan no n'hi ha (spark, cues,
     * tasques programades): així un CRUD es pot construir i descriure des de la CLI.
     */
    protected static function webRequest(mixed $request): IncomingRequest
    {
        if ($request instanceof IncomingRequest) {
            return $request;
        }

        $request = \Config\Services::incomingrequest(null, false);
        $request->setMethod('GET');

        return $request;
    }

    // ------------------------------------------------------------------
    // Configuració: origen de dades
    // ------------------------------------------------------------------

    /**
     * Treballa directament amb una taula (es crea un model dinàmic).
     */
    public function setTable(string $table): static
    {
        $this->table = $table;

        return $this;
    }

    /**
     * Treballa amb un model de CodeIgniter (instància o nom de classe).
     * Es reaprofiten la seva validació, timestamps, soft deletes i callbacks.
     */
    public function setModel(Model|string $model): static
    {
        if (is_string($model)) {
            $instance = model($model, false);

            if (! $instance instanceof Model) {
                throw new RuntimeException(lang('Kpcrudy.exceptions.modelNotFound', [$model]));
            }

            $model = $instance;
        }

        $this->model = $model;

        return $this;
    }

    /**
     * Connexió o grup de base de dades (només en mode taula).
     */
    public function setDatabase(BaseConnection|string $db): static
    {
        $this->db = is_string($db) ? db_connect($db) : $db;

        return $this;
    }

    public function setPrimaryKey(string $primaryKey): static
    {
        $this->primaryKey = $primaryKey;

        return $this;
    }

    public function setSubject(string $singular, ?string $plural = null): static
    {
        $this->subject       = $singular;
        $this->subjectPlural = $plural ?? $singular;

        return $this;
    }

    /**
     * Activa o desactiva la paperera (mode taula). Per defecte s'activa
     * sola si la taula té un camp 'deleted_at'. En mode model, mana el model.
     */
    public function softDeletes(bool $enabled = true, string $field = 'deleted_at'): static
    {
        $this->softDeletes  = $enabled;
        $this->deletedField = $field;

        return $this;
    }

    /**
     * Restringeix els registres que gestiona el CRUD (llistat, edició, esborrat...).
     * Accepta els mateixos formats que el where() del Query Builder.
     *
     * Una closure fn (BaseBuilder $builder, Crud $crud) afegeix condicions pròpies (OR,
     * subconsultes...) a totes les consultes del CRUD, dins d'un grup entre parèntesis perquè
     * un OR no en pugui sortir. Els registres desats també l'han de complir (si no, es desfà).
     *
     * @param array<string, mixed>|Closure|string $field
     */
    public function where(array|Closure|string $field, mixed $value = null): static
    {
        if ($field instanceof Closure) {
            $this->whereCallbacks[] = $field;

            return $this;
        }

        if (is_array($field)) {
            $this->where = array_merge($this->where, $field);
        } else {
            $this->where[$field] = $value;
        }

        return $this;
    }

    // ------------------------------------------------------------------
    // Configuració: columnes i camps
    // ------------------------------------------------------------------

    /**
     * Columnes del llistat (i de l'exportació, si no se'n configuren d'altres).
     *
     * @param list<string> $columns
     */
    public function columns(array $columns): static
    {
        $this->columns = array_values($columns);

        return $this;
    }

    /**
     * Camps dels formularis d'alta i d'edició.
     *
     * @param list<string> $fields
     */
    public function fields(array $fields): static
    {
        $this->addFields  = array_values($fields);
        $this->editFields = array_values($fields);

        return $this;
    }

    /**
     * @param list<string> $fields
     */
    public function addFields(array $fields): static
    {
        $this->addFields = array_values($fields);

        return $this;
    }

    /**
     * @param list<string> $fields
     */
    public function editFields(array $fields): static
    {
        $this->editFields = array_values($fields);

        return $this;
    }

    /**
     * Camps de la fitxa de detall.
     *
     * @param list<string> $fields
     */
    public function showFields(array $fields): static
    {
        $this->showFields = array_values($fields);

        return $this;
    }

    /**
     * Camps on busca el cercador general.
     *
     * @param list<string> $fields
     */
    public function searchFields(array $fields): static
    {
        $this->searchFields = array_values($fields);

        return $this;
    }

    /**
     * Camps amb filtre. Per defecte: les columnes de tipus relació, enum,
     * select i booleà.
     *
     * @param list<string> $fields
     */
    public function filters(array $fields): static
    {
        $this->filterFields = array_values($fields);

        return $this;
    }

    /**
     * Com es nomena un registre a les línies de resultat d'esborrar, restaurar o
     * eliminar en bloc (els que no s'han pogut fer, amb el motiu): una columna
     * ('title') o fn (array $row): string. Per defecte, la columna 'label' de tree(),
     * o bé title, name o label si hi són, o bé #id.
     */
    public function recordLabel(Closure|string $label): static
    {
        $this->recordLabel = $label;

        return $this;
    }

    /**
     * Taula autoreferenciada (p. ex. pàgines amb pàgina pare): el llistat es mostra
     * en ordre d'arbre (cada registre sota el seu pare) amb la columna principal
     * sagnada, mentre no hi hagi cerca, filtres ni ordenació per columna. En desar,
     * es refusa un pare que crearia un cicle (el mateix registre o un descendent).
     * Si $parentField és també una relació (setRelation) a la mateixa taula, el
     * desplegable mostra les opcions en ordre d'arbre.
     *
     * Opcions: 'order' (camp que ordena els germans; per defecte la clau primària),
     * 'label' (columna sagnada; per defecte la primera), 'maxDepth' (per defecte 20).
     *
     * @param array<string, mixed> $options
     */
    public function tree(string $parentField, array $options = []): static
    {
        $this->tree = [
            'parent'   => $parentField,
            'order'    => isset($options['order']) ? (string) $options['order'] : null,
            'label'    => isset($options['label']) ? (string) $options['label'] : null,
            'maxDepth' => max(1, (int) ($options['maxDepth'] ?? 20)),
        ];

        return $this;
    }

    /**
     * Ordre d'arbre d'un conjunt de registres: [id => nivell], cada fill després del seu
     * pare i els germans per l'ordre de tree(). Els registres amb un pare que no és al
     * conjunt (o sense pare) són arrels.
     *
     * @param list<array{id: string, parent: string|null}> $nodes Ja ordenats entre germans
     *
     * @return array<string, int>
     */
    protected function treeOrder(array $nodes): array
    {
        $ids      = array_flip(array_column($nodes, 'id'));
        $children = [];
        $roots    = [];

        foreach ($nodes as $node) {
            $parent = $node['parent'];

            if ($parent === null || $parent === '' || ! isset($ids[$parent]) || $parent === $node['id']) {
                $roots[] = $node['id'];
            } else {
                $children[$parent][] = $node['id'];
            }
        }

        $order = [];
        $max   = $this->tree['maxDepth'] ?? 20;
        $walk  = static function (string $id, int $level) use (&$walk, &$order, $children, $max): void {
            if (isset($order[$id])) {
                return;
            }

            $order[$id] = $level;

            foreach ($children[$id] ?? [] as $child) {
                $walk($child, min($level + 1, $max));
            }
        };

        foreach ($roots as $root) {
            $walk($root, 0);
        }

        // Registres en un cicle (dades antigues): al final, com a arrels
        foreach ($nodes as $node) {
            $order[$node['id']] ??= 0;
        }

        return $order;
    }

    /**
     * Si el llistat es mostra en ordre d'arbre: tree() sense cerca, filtres ni ordenació.
     *
     * @param array<string, mixed> $state
     */
    protected function treeActive(array $state): bool
    {
        return $this->tree !== null && isset($this->meta[$this->tree['parent']])
            && $state['q'] === '' && $state['sort'] === '' && $this->cleanFilters($state['f']) === [];
    }

    /**
     * Opcions del camp pare en ordre d'arbre, amb "— " per nivell.
     *
     * @param array<string, string> $options
     *
     * @return array<string, string>
     */
    protected function treeOptions(array $options): array
    {
        if ($options === []) {
            return $options;
        }

        $field = $this->tree['parent'];
        $rows  = $this->db->table($this->table)->select("{$this->primaryKey} AS kp_id, {$field} AS kp_parent")
            ->whereIn($this->primaryKey, array_map('strval', array_keys($options)))->get()->getResultArray();
        $parents = array_column($rows, 'kp_parent', 'kp_id');
        $nodes   = [];

        foreach (array_keys($options) as $id) {
            $parent  = $parents[$id] ?? null;
            $nodes[] = ['id' => (string) $id, 'parent' => $parent === null ? null : (string) $parent];
        }

        $result = [];

        foreach ($this->treeOrder($nodes) as $id => $level) {
            $result[(string) $id] = str_repeat('— ', $level) . $options[$id];
        }

        return $result;
    }

    /**
     * Ordre d'arbre de tots els registres del llistat (dins l'abast): [id => nivell]. Null si n'hi
     * ha més de Config\Kpcrudy::$treeMaxRows: el llistat surt sense l'arbre.
     *
     * @return array<string, int>|null
     */
    protected function treeIds(bool $trash): ?array
    {
        $field   = $this->tree['parent'];
        $builder = $this->baseBuilder($trash)->select("{$this->table}.{$this->primaryKey} AS kp_id, {$this->table}.{$field} AS kp_parent");
        $sort    = $this->tree['order'] !== null && isset($this->meta[$this->tree['order']]) ? $this->tree['order'] : $this->primaryKey;
        $builder->orderBy("{$this->table}.{$sort}", 'asc')->orderBy("{$this->table}.{$this->primaryKey}", 'asc');

        $max  = $this->config->treeMaxRows;
        $rows = $builder->get($max > 0 ? $max + 1 : null)->getResultArray();

        if ($max > 0 && count($rows) > $max) {
            log_message('warning', '[kpcrudy] "{table}" has more than {max} rows: its list is shown without the tree (Config\Kpcrudy::$treeMaxRows).', ['table' => $this->table, 'max' => $max]);

            return null;
        }

        $nodes = array_map(static fn (array $row): array => [
            'id'     => (string) $row['kp_id'],
            'parent' => $row['kp_parent'] === null ? null : (string) $row['kp_parent'],
        ], $rows);

        return $this->treeOrder($nodes);
    }

    /**
     * Comprova que $parent no faci un cicle amb $id (el mateix registre o un descendent).
     */
    protected function treeCycle(string $id, mixed $parent): bool
    {
        if ($parent === null || $parent === '' || ! is_scalar($parent)) {
            return false;
        }

        $current = (string) $parent;
        $field   = $this->tree['parent'];

        for ($i = 0; $i <= $this->tree['maxDepth'] + 1 && $current !== ''; $i++) {
            if ($current === $id) {
                return true;
            }

            $row     = $this->db->table($this->table)->select($field)->where($this->primaryKey, $current)->get(1)->getRowArray();
            $current = $row === null || $row[$field] === null ? '' : (string) $row[$field];
        }

        return false;
    }

    /**
     * Quines columnes s'amaguen primer en pantalles petites: columna => prioritat.
     *  1 = sempre visible (per defecte), 2 = s'amaga per sota de 576 px,
     *  3 = per sota de 768 px, 4 = per sota de 992 px.
     * Funciona amb tots els temes (classes kp-p2...kp-p4 del CSS de kpcrudy).
     *
     * @param array<string, int> $priorities
     */
    public function columnPriority(array $priorities): static
    {
        foreach ($priorities as $column => $priority) {
            $this->columnPriority[(string) $column] = max(1, min(4, (int) $priority));
        }

        return $this;
    }

    /**
     * Mostra les accions de cada fila en un menú desplegable "⋯" (sense JavaScript,
     * amb <details>): true = sempre, un número = només quan n'hi ha més d'aquests,
     * false = mai (per defecte). La fitxa continua mostrant els botons.
     */
    public function rowActionsMenu(bool|int $when = true): static
    {
        $this->actionsMenu = $when === false ? null : ($when === true ? 0 : max(0, $when));

        return $this;
    }

    /**
     * En pantalles estretes (< 576 px), cada fila del llistat es mostra com una
     * targeta amb "Etiqueta: valor" en lloc d'una taula que cal desplaçar.
     */
    public function mobileCards(bool $enabled = true): static
    {
        $this->mobileCards = $enabled;

        return $this;
    }

    /**
     * Llistat i paperera amb AJAX: la cerca, els filtres, l'ordre, la paginació i els registres
     * per pàgina només canvien la taula, sense tornar a generar la pàgina (layout, opcions dels
     * filtres, recompte de la paperera). La URL del navegador també canvia. Les opcions dels
     * filtres que surten de la base de dades es carreguen en obrir el panell de filtres.
     * Sense JavaScript, o si una petició falla, es navega com sempre.
     *
     * Opcions (la resta, de Config\Kpcrudy::$ajaxOptions):
     *  - live:     cerca mentre s'escriu, a més d'amb Enter o el botó (false);
     *  - minChars: amb live, caràcters mínims per cercar (2);
     *  - delay:    amb live, mil·lisegons sense escriure abans de cercar (400).
     *
     * @param array{live?: bool, minChars?: int, delay?: int} $options
     */
    public function ajaxList(bool $enabled = true, array $options = []): static
    {
        $options += $this->ajaxOptions;

        $this->ajaxList    = $enabled;
        $this->ajaxOptions = [
            'live'     => (bool) $options['live'],
            'minChars' => max(1, (int) $options['minChars']),
            'delay'    => max(0, (int) $options['delay']),
        ];

        return $this;
    }

    /**
     * Exporta els camps traduïts (setTranslations()) amb una columna per idioma,
     * "Títol (Català)", "Títol (English)"..., en lloc de només l'idioma del llistat.
     * Amb la importació activada, el fitxer exportat es pot tornar a importar tal qual.
     */
    public function exportTranslations(bool $allLocales = true): static
    {
        $this->exportAllLocales = $allLocales;

        return $this;
    }

    /**
     * Afegeix condicions pròpies al cercador general, dins el mateix grup OR que
     * els camps de searchFields(): fn (BaseBuilder $builder, string $text, Crud $crud): void.
     * Serveix per cercar en altres taules amb una subconsulta, per exemple:
     *
     *     $crud->searchCallback(fn (BaseBuilder $b, string $text) => $b->orWhereIn('users.id',
     *         fn (BaseBuilder $q) => $q->select('user_id')->from('auth_identities')->like('secret', $text)));
     *
     * Els valors s'han de passar al Query Builder (mai concatenats a l'SQL).
     */
    public function searchCallback(Closure $callback): static
    {
        $this->searchCallbacks[] = $callback;

        return $this;
    }

    /**
     * Filtre propi al panell de filtres: fn (BaseBuilder $builder, string $value, Crud $crud): void
     * aplica la condició (llistat, exportació...). Opcions:
     * - 'options': [valor => etiqueta] (o una Closure que les retorna) per a un desplegable;
     *   només s'accepten aquests valors.
     * - 'type': 'select' (per defecte si hi ha opcions) o 'text'.
     */
    public function addFilter(string $key, string $label, Closure $apply, array $options = []): static
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
            throw new RuntimeException(lang('Kpcrudy.exceptions.invalidFilterKey', [$key]));
        }

        $choices = $options['options'] ?? null;
        $type    = $options['type'] ?? ($choices !== null ? 'select' : 'text');

        if (! in_array($type, ['select', 'text'], true)) {
            throw new RuntimeException(lang('Kpcrudy.exceptions.invalidFilterType', [$key, (string) $type]));
        }

        $this->customFilters[$key] = [
            'label'   => $label,
            'type'    => $type,
            'options' => is_array($choices) || $choices instanceof Closure ? $choices : null,
            'apply'   => $apply,
        ];

        return $this;
    }

    /**
     * Opcions d'un filtre propi de tipus desplegable.
     *
     * @return array<string, string>
     */
    protected function customFilterOptions(string $key): array
    {
        $options = $this->customFilters[$key]['options'] ?? null;

        if ($options instanceof Closure) {
            $options = $options($this);
            $this->customFilters[$key]['options'] = is_array($options) ? $options : [];
        }

        $result = [];

        foreach (is_array($options) ? $options : [] as $value => $label) {
            $result[(string) $value] = (string) $label;
        }

        return $result;
    }

    /**
     * @param list<string> $columns
     */
    public function exportColumns(array $columns): static
    {
        $this->exportColumns = array_values($columns);

        return $this;
    }

    /**
     * Columnes que no es poden ordenar.
     *
     * @param list<string> $columns
     */
    public function unsortable(array $columns): static
    {
        $this->unsortable = array_values($columns);

        return $this;
    }

    /**
     * Etiqueta d'un camp, o array camp => etiqueta.
     *
     * @param array<string, string>|string $field
     */
    public function displayAs(array|string $field, ?string $label = null): static
    {
        if (is_array($field)) {
            $this->labels = array_merge($this->labels, $field);
        } else {
            $this->labels[$field] = (string) $label;
        }

        return $this;
    }

    /**
     * Força el tipus d'un camp.
     *
     * Tipus: text, textarea, number, decimal, email, url, password, date,
     * datetime, time, color, boolean, enum, select, multiselect, hidden,
     * readonly, upload, image.
     *
     * Opcions habituals:
     *  - select/enum:  ['options' => [valor => etiqueta]]
     *  - multiselect:  ['options' => [valor => etiqueta], 'storage' => 'json' (per defecte) o 'csv']:
     *                  diversos valors en una sola columna (llista JSON o separats per comes)
     *  - hidden:       ['value' => valor] (es desa sempre aquest valor)
     *  - password:     ['hash' => true]
     *  - upload/image: ['path' => ..., 'url' => ..., 'allowed' => [...], 'maxSize' => KB,
     *                   'subdir' => 'any/{camp}' o fn (array $data, ?array $record): string]
     *  - qualsevol:    ['attrs' => [atribut => valor]] per a l'input
     *
     * @param array<string, mixed> $options
     */
    public function fieldType(string $field, string $type, array $options = []): static
    {
        $this->types[$field] = ['type' => $type, 'options' => $options];
        unset($this->optionsCache[$field]);

        return $this;
    }

    /**
     * Regles de validació de CodeIgniter per a un camp, o array camp => regles.
     * Es pot fer servir {id} per referir-se a l'identificador en edició
     * (p. ex. is_unique[clients.email,id,{id}]).
     *
     * @param array<string, list<string>|string>|string $field
     * @param list<string>|string|null                  $rules
     */
    public function setRules(array|string $field, array|string|null $rules = null): static
    {
        $map = is_array($field) ? $field : [$field => $rules ?? []];

        foreach ($map as $name => $fieldRules) {
            $this->rules[$name] = is_array($fieldRules) ? array_values($fieldRules) : explode('|', $fieldRules);
        }

        return $this;
    }

    /**
     * @param list<string> $fields
     */
    public function requiredFields(array $fields): static
    {
        $this->required = array_values(array_unique(array_merge($this->required, $fields)));

        return $this;
    }

    /**
     * Amaga camps de tot arreu: llistat, fitxa, formularis, cerca, filtres,
     * ordenació, exportació i importació. Encara que arribin per POST o en un
     * CSV, no es desen. Té prioritat sobre columns(), fields(), showFields()...,
     * de manera que es pot decidir després de configurar el CRUD, p. ex. segons
     * un permís:
     *
     *     if (! auth()->user()->can('staff.salary')) {
     *         $crud->hideFields(['salary', 'bank_account']);
     *     }
     *
     * Serveix per a camps de la taula, columnes virtuals, relacions N-N i camps traduïts.
     *
     * @param list<string> $fields
     */
    public function hideFields(array $fields): static
    {
        $this->hidden = array_values(array_unique(array_merge($this->hidden, $fields)));

        return $this;
    }

    /**
     * @param list<string> $fields
     *
     * @return list<string>
     */
    protected function withoutHidden(array $fields): array
    {
        return $this->hidden === [] ? $fields : array_values(array_diff($fields, $this->hidden));
    }

    /**
     * Camps que es mostren però no es poden modificar en edició.
     *
     * @param list<string> $fields
     */
    public function readonlyFields(array $fields): static
    {
        $this->readonly = array_values(array_unique(array_merge($this->readonly, $fields)));

        return $this;
    }

    /**
     * Valor inicial d'un camp al formulari d'alta.
     */
    public function setDefault(string $field, mixed $value): static
    {
        $this->defaults[$field] = $value;

        return $this;
    }

    /**
     * Zona horària en què aquest CRUD mostra i edita els camps `datetime` (p. ex.
     * 'Europe/Madrid'; null: la de la configuració, `$timezone`). Els valors es continuen desant
     * en `$storageTimezone`. Un nom no vàlid llança una excepció.
     */
    public function setTimezone(?string $timezone): static
    {
        if ($timezone !== null) {
            new DateTimeZone($timezone);
        }

        $this->timezone = $timezone;

        return $this;
    }

    /**
     * Text d'ajuda que es mostra sota el camp al formulari.
     */
    public function setHelp(string $field, string $text): static
    {
        $this->help[$field] = $text;

        return $this;
    }

    // ------------------------------------------------------------------
    // Configuració: relacions
    // ------------------------------------------------------------------

    /**
     * Relació 1-N: el camp $field (clau forana) apunta a $table.
     *
     * $display pot ser un camp ('name') o una plantilla ('{surname}, {name}').
     *
     * Opcions: 'pk' (clau de la taula relacionada, per defecte 'id'),
     *          'where' (array de condicions), 'order' (ordre de les opcions).
     *
     * @param array<string, mixed> $options
     */
    public function setRelation(string $field, string $table, string $display, array $options = []): static
    {
        $this->relations[$field] = [
            'table'   => $table,
            'display' => $display,
            'fields'  => $this->templateFields($display),
            'pk'      => $options['pk'] ?? 'id',
            'where'   => $options['where'] ?? [],
            'order'   => $options['order'] ?? null,
            // Cerca AJAX en lloc d'un desplegable amb tots els registres
            'ajax'     => (bool) ($options['ajax'] ?? false),
            'minChars' => max(0, (int) ($options['minChars'] ?? 2)),
            'limit'    => max(1, min(100, (int) ($options['limit'] ?? 20))),
        ];
        unset($this->optionsCache[$field]);

        return $this;
    }

    /**
     * Relació N-N a través d'una taula intermèdia. $name és el nom del camp
     * virtual que podràs posar a columns(), fields(), filters()...
     *
     * @param string               $junction   Taula intermèdia
     * @param string               $otherTable Taula relacionada
     * @param string               $thisKey    Camp de la intermèdia que apunta a aquesta taula
     * @param string               $otherKey   Camp de la intermèdia que apunta a la relacionada
     * @param string               $display    Camp o plantilla a mostrar de la relacionada
     * @param array<string, mixed> $options    'pk', 'where', 'order' (com setRelation); 'ajax', 'minChars',
     *                                         'limit' (cerca AJAX, com setRelation) i 'max' (nombre màxim de valors)
     */
    public function setRelationNN(
        string $name,
        string $junction,
        string $otherTable,
        string $thisKey,
        string $otherKey,
        string $display,
        array $options = [],
    ): static {
        $this->relationsNN[$name] = [
            'junction' => $junction,
            'table'    => $otherTable,
            'thisKey'  => $thisKey,
            'otherKey' => $otherKey,
            'display'  => $display,
            'fields'   => $this->templateFields($display),
            'pk'       => $options['pk'] ?? 'id',
            'where'    => $options['where'] ?? [],
            'order'    => $options['order'] ?? null,
            // Cerca AJAX (des de la 1.4): un quadre de cerca amb els valors triats en lloc
            // d'un desplegable amb tots els registres
            'ajax'     => (bool) ($options['ajax'] ?? false),
            'minChars' => max(0, (int) ($options['minChars'] ?? 2)),
            'limit'    => max(1, min(100, (int) ($options['limit'] ?? 20))),
            'max'      => isset($options['max']) ? max(1, (int) $options['max']) : null,
        ];
        unset($this->optionsCache[$name]);

        return $this;
    }

    /**
     * Camps traduïbles desats en una taula filla, una fila per idioma
     * (p. ex. news + news_translations amb news_id, locale, title, body).
     * Els camps es fan servir com qualsevol altre a columns(), fields(),
     * showFields(), searchFields(), displayAs()...: el formulari els mostra
     * en una pestanya per idioma.
     *
     * @param string                            $table       Taula de traduccions
     * @param string                            $foreignKey  Camp de la taula de traduccions que apunta a aquesta
     * @param string                            $localeField Camp amb el codi d'idioma
     * @param list<string>                      $fields      Camps traduïbles (de la taula de traduccions)
     * @param array<string, string>|list<string> $locales    Idiomes: ['ca', 'en'] o ['ca' => 'Català', 'en' => 'English']
     * @param array<string, mixed>              $options     'required' (idiomes obligatoris; per defecte el primer),
     *                                                       'rules' (camp => regles), 'types' (camp => 'text'|'textarea'),
     *                                                       'listLocale' (idioma del llistat, la cerca i l'exportació;
     *                                                       per defecte el de la petició si hi és, si no el primer),
     *                                                       'fallbacks' (idiomes de reserva quan un registre no té
     *                                                       traducció a l'idioma del llistat: ['ca'] per a tots, o
     *                                                       ['es' => ['ca'], 'en' => ['es', 'ca'], '*' => ['ca']])
     *                                                       'attrs' (camp => atributs HTML de l'input de cada idioma:
     *                                                       un array, o fn (string $locale, string $field): array).
     */
    public function setTranslations(string $table, string $foreignKey, string $localeField, array $fields, array $locales, array $options = []): static
    {
        $map = [];

        foreach ($locales as $code => $label) {
            is_int($code) ? $map[(string) $label] = strtoupper((string) $label) : $map[(string) $code] = (string) $label;
        }

        if ($map === [] || $fields === []) {
            throw new RuntimeException(lang('Kpcrudy.exceptions.translationsEmpty'));
        }

        // Filtres (des de la 1.4): fn (string $value, string $locale): string, abans de validar
        $filters = (array) ($options['filters'] ?? []);

        foreach ($filters as $field => $filter) {
            if (! in_array($field, $fields, true) || ! $filter instanceof Closure) {
                throw new RuntimeException(lang('Kpcrudy.exceptions.translationFilter', [(string) $field]));
            }
        }

        $this->translations = [
            'table'      => $table,
            'fk'         => $foreignKey,
            'locale'     => $localeField,
            'fields'     => array_values($fields),
            'locales'    => $map,
            'required'   => array_values(array_intersect(array_keys($map), (array) ($options['required'] ?? [array_key_first($map)]))),
            'rules'      => (array) ($options['rules'] ?? []),
            'types'      => (array) ($options['types'] ?? []),
            'listLocale' => $options['listLocale'] ?? null,
            'fallbacks'  => (array) ($options['fallbacks'] ?? []),
            'attrs'      => (array) ($options['attrs'] ?? []),
            'filters'    => $filters,
            'meta'       => null,
        ];

        return $this;
    }

    /**
     * Traduccions enviades amb el formulari que s'està desant ([locale => [camp => valor]]),
     * p. ex. per consultar-les des d'un hook beforeInsert o beforeUpdate.
     *
     * @return array<string, array<string, string>>
     */
    public function postedTranslations(): array
    {
        return $this->postedTranslations;
    }

    // ------------------------------------------------------------------
    // Configuració: callbacks i hooks
    // ------------------------------------------------------------------

    /**
     * Personalitza com es mostra una columna (llistat i fitxa).
     * fn (mixed $value, array $row): string  -> HTML (cal escapar-lo tu)
     * També serveix per crear columnes virtuals que no existeixen a la taula.
     */
    public function callbackColumn(string $column, Closure $callback): static
    {
        $this->columnCallbacks[$column] = $callback;

        return $this;
    }

    /**
     * Personalitza l'input d'un camp del formulari.
     * fn (mixed $value, ?array $row, array $field): string  -> HTML
     * L'input ha de fer servir name="{nom del camp}".
     */
    public function callbackField(string $field, Closure $callback): static
    {
        $this->fieldCallbacks[$field] = $callback;

        return $this;
    }

    /**
     * Valor d'una columna a l'exportació CSV.
     * fn (mixed $value, array $row): string
     */
    public function callbackExport(string $column, Closure $callback): static
    {
        $this->exportCallbacks[$column] = $callback;

        return $this;
    }

    /**
     * fn (array $data): array|string|false|null
     * Retorna les dades modificades, null per deixar-les igual,
     * un string amb un missatge d'error o false per cancel·lar.
     */
    public function beforeInsert(Closure $callback): static
    {
        return $this->setHook('beforeInsert', $callback);
    }

    /**
     * fn (string $id, array $data): void
     */
    public function afterInsert(Closure $callback): static
    {
        return $this->setHook('afterInsert', $callback);
    }

    /**
     * fn (array $data, string $id, array $old): array|string|false|null
     */
    public function beforeUpdate(Closure $callback): static
    {
        return $this->setHook('beforeUpdate', $callback);
    }

    /**
     * fn (string $id, array $data, array $old): void
     */
    public function afterUpdate(Closure $callback): static
    {
        return $this->setHook('afterUpdate', $callback);
    }

    /**
     * fn (string $id, array $row, bool $purge): string|false|null
     */
    public function beforeDelete(Closure $callback): static
    {
        return $this->setHook('beforeDelete', $callback);
    }

    /**
     * fn (string $id, array $row, bool $purge): void
     *
     * S'executa dins la transacció del registre: una excepció la desfà (el registre
     * no s'esborra) i el resultat en bloc el mostra com a no fet.
     */
    public function afterDelete(Closure $callback): static
    {
        return $this->setHook('afterDelete', $callback);
    }

    /**
     * fn (string $id, array $row): void
     *
     * S'executa dins la transacció del registre, com afterDelete().
     */
    public function afterRestore(Closure $callback): static
    {
        return $this->setHook('afterRestore', $callback);
    }

    /**
     * Després de qualsevol escriptura que fa el CRUD (alta, edició, esborrat,
     * restauració, també des de les accions massives i la importació CSV), p. ex.
     * per buidar una memòria cau o desar un registre d'auditoria.
     *
     * fn (string $operation, string $id, array $data, ?array $old): void
     *  - $operation: 'insert', 'update', 'delete' (a la paperera o definitiu) o 'restore'
     *  - $data:      els valors desats (buit a 'delete' i 'restore')
     *  - $old:       el registre abans del canvi (null a 'insert')
     *
     * S'executa després dels hooks after* específics.
     */
    public function afterWrite(Closure $callback): static
    {
        return $this->setHook('afterWrite', $callback);
    }

    /**
     * Quan l'escriptura ja és definitiva: per avisar algú, cridar un altre servei o fer servir una
     * altra connexió. Els altres hooks after* s'executen dins de la transacció: si un falla, el
     * canvi no es desa.
     *
     * fn (string $operation, string $id, array $data, ?array $old): void (com afterWrite())
     */
    public function afterCommit(Closure $callback): static
    {
        return $this->setHook('afterCommit', $callback);
    }

    protected function setHook(string $name, Closure $callback): static
    {
        $this->hooks[$name] = $callback;

        return $this;
    }

    // ------------------------------------------------------------------
    // Configuració: accions
    // ------------------------------------------------------------------

    /**
     * Afegeix un enllaç a cada fila del llistat (i a la fitxa).
     *
     * $url pot contenir {id} i {nom_de_camp}, o ser fn (array $row): string.
     * Les URL relatives es passen per site_url().
     *
     * Opcions: 'icon' (p. ex. 'bi bi-receipt'), 'class' (p. ex. 'btn-outline-info'),
     *          'target', 'confirm' (missatge), 'visible' (fn (array $row): bool),
     *          'method' ('get' o 'post'; amb 'post' s'envia un formulari amb el token CSRF),
     *          'permission' (operació o permís que l'usuari ha de tenir sobre el registre,
     *          p. ex. 'edit' o 'duplicate'; es comprova com les operacions del CRUD).
     *
     * El botó només enllaça: si la URL porta a una ruta pròpia, aquella ruta ha de
     * comprovar els permisos pel seu compte. Amb addOperation() la comprovació la fa el CRUD.
     *
     * @param array<string, mixed> $options
     */
    public function addAction(string $label, Closure|string $url, array $options = []): static
    {
        $this->actions[] = $this->normalizeAction($label, $url, $options);

        return $this;
    }

    /**
     * Afegeix un botó a la capçalera del llistat. $url també pot ser fn (): string, que es
     * calcula en mostrar el llistat.
     *
     * Opcions: les d'addAction() i 'filtered' (true: la URL porta la cerca, els filtres i
     * l'ordre actuals, també quan canvien amb ajaxList()).
     *
     * @param array<string, mixed> $options
     */
    public function addHeaderAction(string $label, Closure|string $url, array $options = []): static
    {
        $this->headerActions[] = $this->normalizeAction($label, $url, $options);

        return $this;
    }

    /**
     * Acció massiva sobre els registres seleccionats.
     * fn (list<string> $ids, Crud $crud): string|ResponseInterface|null
     * Si retorna un string es mostra com a missatge.
     *
     * Opcions: 'confirm' (missatge), 'trash' (true per oferir-la a la paperera),
     *          'permission' (operació o permís necessari, p. ex. 'edit'). Amb 'permission'
     *          l'acció només es mostra si l'usuari el té, i el callback només rep els
     *          registres sobre els quals el té (es comprova registre a registre).
     *          Sense 'permission', l'acció és per a qualsevol usuari que pugui fer accions
     *          massives ('bulk'): el callback ha de comprovar el que calgui.
     *
     * @param array<string, mixed> $options
     */
    public function addBulkAction(string $key, string $label, Closure $callback, array $options = []): static
    {
        $this->bulkActions[$key] = [
            'label'      => $label,
            'callback'   => $callback,
            'confirm'    => $options['confirm'] ?? null,
            'trash'      => (bool) ($options['trash'] ?? false),
            'permission' => $options['permission'] ?? null,
        ];

        return $this;
    }

    /**
     * Operació pròpia servida per la mateixa ruta del CRUD: base/{clau}/{id}
     * (sobre un registre) o base/{clau} (general). El CRUD hi aplica el mateix
     * que a les seves operacions: CSRF, ids emmascarats, where(), permisos,
     * signatures i redirecció al llistat amb el missatge.
     *
     * fn (?string $id, ?array $row, Crud $crud): ResponseInterface|string|false|null
     *  - $id i $row: l'id real i el registre (null a les operacions sense registre)
     *  - retorna una resposta (redirecció, descàrrega, $crud->page(...)), un missatge
     *    d'èxit (string), false per cancel·lar o null (missatge genèric). Per tornar
     *    al llistat amb un error: return $crud->backToList('danger', 'Missatge')
     *
     * Opcions:
     *  - 'row'        true (per defecte): necessita un registre; false: operació general
     *  - 'method'     'post' (per defecte) o 'get'
     *  - 'permission' operació o permís que es comprova (per defecte, la clau). Es pot
     *                 decidir amb setPermission('clau', ...) o amb el resolutor de permisos
     *  - 'visible'    fn (?array $row): bool; si retorna false el botó no surt i l'operació es denega
     *  - 'trash'      true: opera sobre registres de la paperera (només amb 'row')
     *  - 'button'     false per no afegir-hi botó (p. ex. si s'hi arriba des d'un enllaç propi)
     *  - 'label', 'icon', 'class', 'confirm', 'target': com a addAction()
     *
     * @param array<string, mixed> $options
     */
    public function addOperation(string $key, Closure $callback, array $options = []): static
    {
        if (! preg_match('/^[a-z][a-z0-9_-]*$/', $key) || $key === 'list'
            || in_array($key, [...self::ID_OPERATIONS, ...self::OPERATIONS], true)) {
            throw new RuntimeException(lang('Kpcrudy.exceptions.invalidOperation', [$key]));
        }

        $operation = [
            'callback'   => $callback,
            'row'        => (bool) ($options['row'] ?? true),
            'method'     => strtolower($options['method'] ?? 'post') === 'get' ? 'get' : 'post',
            'permission' => (string) ($options['permission'] ?? $key),
            'visible'    => $options['visible'] ?? null,
            'trash'      => (bool) ($options['trash'] ?? false),
        ];

        $this->operations[$key] = $operation;

        if ($options['button'] ?? true) {
            $action = $this->normalizeAction(
                (string) ($options['label'] ?? ucfirst(str_replace(['_', '-'], ' ', $key))),
                $operation['row']
                    ? fn (array $row): string => $this->url($key, (string) $row[$this->primaryKey])
                    : fn (): string => $this->url($key),
                ['method' => $operation['method'], 'permission' => $operation['permission']] + $options,
            );
            $action['operation'] = $key;
            $action['trash']     = $operation['trash'];

            if ($operation['row']) {
                $this->actions[] = $action;
            } else {
                $this->headerActions[] = $action;
            }
        }

        return $this;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    protected function normalizeAction(string $label, Closure|string $url, array $options): array
    {
        return [
            'label'      => $label,
            'url'        => $url,
            'icon'       => $options['icon'] ?? null,
            'class'      => $options['class'] ?? 'btn-outline-secondary',
            'target'     => $options['target'] ?? null,
            'confirm'    => $options['confirm'] ?? null,
            'visible'    => $options['visible'] ?? null,
            'method'     => strtolower($options['method'] ?? 'get') === 'post' ? 'post' : 'get',
            'permission' => $options['permission'] ?? null,
            'filtered'   => (bool) ($options['filtered'] ?? false),
        ];
    }

    // ------------------------------------------------------------------
    // Configuració: permisos
    // ------------------------------------------------------------------

    /**
     * Permet o denega una operació: list, add, edit, show, delete, export,
     * import, trash, restore, purge, search, filters, bulk.
     *
     * Amb una closure fn (?array $row, string $operation): bool es pot decidir
     * registre a registre ($row és null quan no hi ha cap registre concret).
     */
    public function setPermission(string $operation, bool|Closure $allowed): static
    {
        $this->permissions[$operation] = $allowed;

        return $this;
    }

    /**
     * Nom del CRUD per al resolutor de permisos (p. ex. 'events' o 'blog.posts').
     * Per defecte és el nom de la taula.
     */
    public function setResource(string $resource): static
    {
        $this->resource      = $resource;
        $this->resolverCache = [];

        return $this;
    }

    public function getResource(): string
    {
        return $this->resource ?? (string) $this->getTable();
    }

    /**
     * Resolutor de permisos per a aquest CRUD, en lloc del de la configuració
     * (Config\Kpcrudy::$permissionResolver). Accepta una instància de
     * PermissionResolver o una closure amb la mateixa signatura:
     * fn (string $resource, string $operation, ?array $row, Crud $crud): ?bool
     */
    public function setPermissionResolver(PermissionResolver|Closure|null $resolver): static
    {
        $this->resolver         = $resolver;
        $this->resolverResolved = true;
        $this->resolverCache    = [];

        return $this;
    }

    /**
     * Si l'usuari pot fer una operació (o una acció amb l'opció 'permission'),
     * en general o sobre un registre concret. Combina el resolutor de permisos,
     * setPermission() i Config\Kpcrudy::$denyByDefault, com fa el CRUD.
     *
     * @param array<string, mixed>|null $row
     */
    public function isAllowed(string $operation, ?array $row = null): bool
    {
        return $this->can($operation, $row);
    }

    /**
     * Operacions per les quals aquest CRUD pot preguntar als permisos: les
     * pròpies del CRUD que té actives (sense paperera si la taula no en té,
     * sense importació si no s'ha activat, sense les desactivades amb
     * setPermission(..., false) o unset*()), les operacions pròpies
     * (addOperation()) i el 'permission' de les accions i accions massives.
     *
     * Serveix per generar o comprovar un catàleg de permisos, p. ex. que cada
     * operació tingui un permís declarat (vegeu "Permisos centralitzats" a la documentació).
     *
     * @return list<string>
     */
    public function permissionCatalogue(): array
    {
        $this->boot();

        $builtin = ['list', 'show', 'add', 'edit', 'delete', 'export', 'search', 'filters', 'bulk'];

        if ($this->softDeletes) {
            array_push($builtin, 'trash', 'restore', 'purge');
        }

        if ($this->import !== null) {
            $builtin[] = 'import';
        }

        $builtin = array_filter($builtin, fn (string $operation): bool => ($this->permissions[$operation] ?? null) !== false);
        $custom  = array_column($this->operations, 'permission');

        foreach ([...$this->actions, ...$this->headerActions, ...array_values($this->bulkActions)] as $action) {
            if (is_string($action['permission'] ?? null) && $action['permission'] !== '') {
                $custom[] = $action['permission'];
            }
        }

        return array_values(array_unique([...$builtin, ...$custom]));
    }

    /**
     * Executa $build (p. ex. l'acció d'un controlador que construeix un CRUD i en
     * crida render()) i retorna el CRUD construït sense executar cap operació:
     * render() s'atura abans de llegir la URL, de comprovar el CSRF o de tocar dades.
     * Retorna null si $build acaba sense cridar render().
     *
     *     $crud = Crud::capture(fn () => (new \App\Controllers\Clients())->index());
     *     $crud?->describe();
     *
     * Serveix per a eines (comprovar catàlegs de permisos, generar documentació,
     * proves) i funciona també des de spark (vegeu captureController()).
     */
    public static function capture(Closure $build): ?self
    {
        $previous          = static::$capturing;
        static::$capturing = true;

        try {
            $build();
        } catch (CrudCapturedException $e) {
            return $e->crud;
        } finally {
            static::$capturing = $previous;
        }

        return null;
    }

    /**
     * Com capture(), però a partir d'un handler de ruta ('\App\Controllers\Clients::index'
     * o 'Clients::index' amb $arguments): crea el controlador, en crida initController()
     * amb una petició web (una GET buida des de la CLI) i executa el mètode.
     *
     * @param list<mixed> $arguments
     */
    public static function captureController(string $handler, array $arguments = [], ?IncomingRequest $request = null): ?self
    {
        [$class, $method] = array_pad(explode('::', ltrim($handler, '\\'), 2), 2, 'index');

        if (! class_exists($class) || ! method_exists($class, $method)) {
            throw new RuntimeException(lang('Kpcrudy.exceptions.handlerNotFound', [$handler]));
        }

        $request ??= static::webRequest(service('request'));
        $previous = service('request');
        \Config\Services::injectMock('request', $request);

        try {
            return static::capture(static function () use ($class, $method, $arguments, $request): void {
                $controller = new $class();

                if (method_exists($controller, 'initController')) {
                    $controller->initController($request, service('response'), service('logger'));
                }

                $controller->{$method}(...$arguments);
            });
        } finally {
            \Config\Services::injectMock('request', $previous);
        }
    }

    /**
     * Descripció del CRUD tal com està configurat, sense executar cap operació
     * ni llegir la URL: recurs, taula, operacions i permisos, camps, columnes,
     * cerca, filtres, relacions, traduccions, accions... (vegeu la documentació).
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        $this->boot();

        $operations = [];

        foreach ($this->operations as $key => $operation) {
            $operations[$key] = [
                'row'        => (bool) $operation['row'],
                'method'     => (string) $operation['method'],
                'permission' => (string) $operation['permission'],
                'label'      => (string) ($operation['label'] ?? $key),
            ];
        }

        $builtin = array_values(array_filter(
            ['list', 'show', 'add', 'edit', 'delete', 'export', 'search', 'filters', 'bulk', ...($this->softDeletes ? ['trash', 'restore', 'purge'] : []), ...($this->import !== null ? ['import'] : [])],
            fn (string $operation): bool => ($this->permissions[$operation] ?? null) !== false,
        ));

        $relations = [];

        foreach ($this->relations as $field => $relation) {
            $relations[$field] = ['type' => '1-N', 'table' => $relation['table'], 'display' => $relation['display'] ?? null, 'ajax' => (bool) ($relation['ajax'] ?? false)];
        }

        foreach ($this->relationsNN as $name => $relation) {
            $relations[$name] = ['type' => 'N-N', 'table' => $relation['table'], 'display' => $relation['display'], 'junction' => $relation['junction'], 'ajax' => (bool) ($relation['ajax'] ?? false)];
        }

        return [
            'resource'         => $this->getResource(),
            'table'            => $this->table,
            'primaryKey'       => $this->primaryKey,
            'subject'          => $this->subject,
            'subjectPlural'    => $this->subjectPlural,
            'softDeletes'      => (bool) $this->softDeletes,
            'maskIds'          => $this->maskIds,
            'operations'       => $builtin,
            'customOperations' => $operations,
            'permissions'      => $this->permissionCatalogue(),
            'columns'          => $this->columnList(),
            'addFields'        => $this->addFieldList(),
            'editFields'       => $this->editFieldList(),
            'showFields'       => $this->showFieldList(),
            'searchFields'     => $this->searchFieldList(),
            'searchCallbacks'  => count($this->searchCallbacks),
            'whereCallbacks'   => count($this->whereCallbacks),
            'filters'          => [...$this->filterFieldList(), ...array_keys($this->customFilters)],
            'exportColumns'    => $this->exportColumns ?? $this->columnList(),
            'hiddenFields'     => $this->hidden,
            'types'            => $this->describeTypes(),
            'relations'        => $relations,
            'translations'     => $this->translations === null ? null : ['table' => $this->translations['table'], 'fields' => $this->translations['fields'], 'locales' => $this->translations['locales'], 'filters' => array_keys($this->translations['filters'])],
            'tree'             => $this->tree,
            'ajaxList'         => $this->ajaxList ? $this->ajaxOptions : null,
            'actions'          => array_map(static fn (array $a): array => ['label' => $a['label'], 'method' => $a['method'], 'permission' => $a['permission']], $this->actions),
            'bulkActions'      => array_map(static fn (array $a): array => ['label' => $a['label'] ?? '', 'permission' => $a['permission'] ?? null], $this->bulkActions),
            'signedOperations' => $this->signAll ? ['*'] : $this->signedOperations,
        ];
    }

    /**
     * Tipus de cada camp de la taula i dels camps virtuals que surten a llistes o formularis.
     *
     * @return array<string, string>
     */
    protected function describeTypes(): array
    {
        $names = array_unique([...array_keys($this->meta), ...$this->columnList(), ...$this->addFieldList(), ...$this->editFieldList()]);
        $types = [];

        foreach ($names as $name) {
            $types[$name] = $this->typeOf($name);
        }

        return $types;
    }

    /**
     * Completa una llista de permisos amb els que pressuposen (IMPLIED_PERMISSIONS),
     * p. ex. ['edit'] => ['edit', 'list', 'show']. Per a les pantalles on es concedeixen permisos.
     *
     * @param list<string> $operations
     *
     * @return list<string>
     */
    public static function impliedPermissions(array $operations): array
    {
        $result  = [];
        $pending = array_values($operations);

        while ($pending !== []) {
            $operation = array_shift($pending);

            if (in_array($operation, $result, true)) {
                continue;
            }

            $result[] = $operation;
            $pending  = [...$pending, ...(self::IMPLIED_PERMISSIONS[$operation] ?? [])];
        }

        return $result;
    }

    public function unsetAdd(): static
    {
        return $this->setPermission('add', false);
    }

    public function unsetEdit(): static
    {
        return $this->setPermission('edit', false);
    }

    public function unsetDelete(): static
    {
        return $this->setPermission('delete', false);
    }

    public function unsetShow(): static
    {
        return $this->setPermission('show', false);
    }

    public function unsetExport(): static
    {
        return $this->setPermission('export', false);
    }

    public function unsetTrash(): static
    {
        return $this->setPermission('trash', false);
    }

    public function unsetPurge(): static
    {
        return $this->setPermission('purge', false);
    }

    public function unsetSearch(): static
    {
        return $this->setPermission('search', false);
    }

    public function unsetFilters(): static
    {
        return $this->setPermission('filters', false);
    }

    public function unsetBulk(): static
    {
        return $this->setPermission('bulk', false);
    }

    /**
     * Només consulta: sense alta, edició, esborrat, restauració ni buidatge
     * de la paperera.
     */
    public function readOnly(): static
    {
        return $this->unsetAdd()->unsetEdit()->unsetDelete()->unsetPurge()->setPermission('restore', false);
    }

    // ------------------------------------------------------------------
    // Configuració: presentació
    // ------------------------------------------------------------------

    /**
     * @param list<int>|null $options
     */
    public function setPerPage(int $perPage, ?array $options = null): static
    {
        $this->perPage = max(1, $perPage);

        if ($options !== null) {
            $this->perPageOptions = array_values($options);
        }

        return $this;
    }

    public function defaultOrder(string $field, string $direction = 'asc'): static
    {
        $this->defaultOrder = [$field, strtolower($direction) === 'desc' ? 'desc' : 'asc'];

        return $this;
    }

    /**
     * URL base del CRUD. Normalment es dedueix sola de la URL actual.
     */
    public function setBaseUrl(string $url): static
    {
        $this->baseUrl = rtrim($url, '/');

        return $this;
    }

    /**
     * URL on es torna després de desar, esborrar o cancel·lar. Per defecte
     * és el llistat amb l'estat que l'usuari hi havia deixat.
     */
    public function setBackUrl(string $url): static
    {
        $this->backUrl = $url;

        return $this;
    }

    public function setTheme(string $theme): static
    {
        $this->theme = $theme;

        return $this;
    }

    /**
     * 'default', false o el nom d'una vista de CodeIgniter (vegeu Config\Kpcrudy::$layout).
     *
     * $section: si la vista és un layout amb seccions ($this->renderSection()), la
     * secció on va el CRUD (p. ex. 'content'); vegeu Config\Kpcrudy::$layoutSection.
     */
    public function setLayout(string|false $layout, ?string $section = null): static
    {
        $this->layout = $layout;

        if (func_num_args() > 1) {
            $this->layoutSection = $section;
        }

        return $this;
    }

    /**
     * Variables que rep el layout del projecte a més de $kpcrudy i $title
     * (menú, usuari, miges de pa...). Es poden cridar diverses vegades.
     *
     * @param array<string, mixed> $data
     */
    public function setLayoutData(array $data): static
    {
        $this->layoutData = array_merge($this->layoutData, $data);

        return $this;
    }

    /**
     * Mostra o amaga el títol (<h1>) del CRUD, p. ex. si el layout ja el mostra.
     */
    public function showTitle(bool $show = true): static
    {
        $this->showTitle = $show;

        return $this;
    }

    /**
     * Títol de la pàgina generada per render() (p. ex. "Nou: client"), per
     * posar-lo al layout del projecte; null abans de render().
     */
    public function getTitle(): ?string
    {
        return $this->pageTitle;
    }

    /**
     * Registra les dues rutes que necessita un CRUD:
     *
     *     Crud::routes($routes, 'admin/clients', 'Admin::clients', ['as' => 'clients']);
     *
     * El nom ('as') només el porta la ruta base: CodeIgniter no registra una
     * segona ruta amb un nom que ja existeix, i les URL de les operacions
     * (add, edit/5...) quedarien sense ruta. route_to('clients') dona la base.
     *
     * L'opció 'without' diu quines URL pròpies NO ofereix aquest CRUD, perquè
     * checkRoutes() no avisi d'una ruta del projecte que les fa servir (p. ex. una
     * pantalla d'importació pròpia a "admin/clients/import" quan el CRUD no crida
     * enableImport()). Valors: add, export, import, bulk, trash (també emptytrash,
     * restore i purge), edit, show, delete.
     *
     *     Crud::routes($routes, 'admin/clients', 'Admin::clients', ['without' => ['import']]);
     *     $routes->get('admin/clients/import', 'ClientImport::index'); // abans o després
     *
     * @param array<string, mixed> $options Opcions de ruta (filter, as, without...)
     */
    public static function routes(RouteCollection $routes, string $path, string $handler, array $options = []): void
    {
        $path = trim($path, '/');

        // La ruta pot tenir paràmetres (p. ex. "clients/(:num)/notes"): els segments
        // de l'operació són el grup següent
        $next = preg_match_all('/\((?!\?)/', $path) + 1;

        $without = array_values(array_unique(array_map('strval', (array) ($options['without'] ?? []))));
        unset($options['without']);

        foreach ($without as $operation) {
            if (! in_array($operation, static::ROUTE_OPERATIONS, true)) {
                throw new RuntimeException(lang('Kpcrudy.exceptions.unknownRouteOperation', [$operation, implode(', ', static::ROUTE_OPERATIONS)]));
            }
        }

        // La marca 'kpcrudy' permet trobar aquestes rutes a checkRoutes(); 'kpcrudyWithout', les URL que no ofereix
        $options['kpcrudy'] = true;

        if ($without !== []) {
            $options['kpcrudyWithout'] = $without;
        }

        $routes->match(['GET', 'POST'], $path, $handler, $options);

        unset($options['as']);
        $routes->match(['GET', 'POST'], $path . '/(:any)', $handler . '/$' . $next, $options);
    }

    /**
     * Les URL d'exemple que ofereix un CRUD segons l'opció 'without' de routes().
     *
     * @param list<string> $samples
     *
     * @return list<string>
     */
    protected static function offeredSamples(array $samples, mixed $without): array
    {
        $without = is_array($without) ? array_map('strval', $without) : [];

        if (in_array('trash', $without, true)) {
            $without = [...$without, 'emptytrash', 'restore', 'purge'];
        }

        return array_values(array_filter($samples, static fn (string $sample): bool => ! in_array(explode('/', $sample)[0], $without, true)));
    }

    /**
     * En desenvolupament, avisa (amb una excepció) de les rutes que xoquen amb
     * les d'un CRUD:
     *  - definides DESPRÉS de Crud::routes() amb el mateix prefix: no s'hi arriba
     *    mai, perquè "prefix/(:any)" les captura abans;
     *  - definides ABANS que capturen URL del CRUD (add, edit/5...): el CRUD
     *    deixa de funcionar per a aquestes URL.
     * Una ruta pròpia (p. ex. per a un enllaç públic) ha d'anar amb un altre prefix.
     */
    public static function checkRoutes(): void
    {
        if (static::$routesChecked) {
            return;
        }

        static::$routesChecked = true;
        $collection            = service('routes');
        $all                   = ['add', 'trash', 'export', 'import', 'bulk', 'emptytrash', 'edit/1', 'show/1', 'delete/1', 'restore/1', 'purge/1'];

        // CodeIgniter 4.4 desa els verbs en minúscules; a partir de la 4.5, en majúscules
        foreach (['GET', 'POST', 'get', 'post'] as $verb) {
            $keys = array_map('strval', array_keys($collection->getRoutes($verb)));
            $own  = array_values(array_filter($keys, static fn (string $key): bool => ! empty($collection->getRoutesOptions($key, $verb)['kpcrudy'])));

            foreach ($own as $key) {
                // Si "prefix/(:any)" ja existia, CodeIgniter ignora la del CRUD
                if (! str_ends_with($key, '/(.*)')) {
                    if (in_array($key . '/(.*)', $keys, true) && ! in_array($key . '/(.*)', $own, true)) {
                        throw new RuntimeException(lang('Kpcrudy.exceptions.routeReplaced', [$verb, $key]));
                    }

                    continue;
                }

                $base     = substr($key, 0, -5);
                $position = array_search($key, $keys, true);
                $samples  = static::offeredSamples($all, $collection->getRoutesOptions($key, $verb)['kpcrudyWithout'] ?? []);

                foreach ($keys as $index => $other) {
                    if (in_array($other, $own, true)) {
                        // Un altre CRUD definit després dins d'aquest prefix (p. ex. "admin" i "admin/users")
                        if ($index > $position && $other !== $key && str_starts_with($other, $base . '/')) {
                            throw new RuntimeException(lang('Kpcrudy.exceptions.crudShadowed', [$other, $key]));
                        }

                        continue;
                    }

                    // Una ruta posterior amb el mateix prefix no s'executarà mai
                    if ($index > $position && str_starts_with($other, $base . '/')) {
                        throw new RuntimeException(lang('Kpcrudy.exceptions.routeShadowed', [$verb, $other, $key]));
                    }

                    // Una ruta anterior que captura URL del CRUD
                    if ($index < $position && ! str_contains($base, '(')) {
                        foreach ($samples as $sample) {
                            if (@preg_match('#^' . $other . '$#u', $base . '/' . $sample) === 1) {
                                throw new RuntimeException(lang('Kpcrudy.exceptions.routeCaptures', [$verb, $other, $base . '/' . $sample, $base, explode('/', $sample)[0]]));
                            }
                        }
                    }
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // Identificadors emmascarats
    // ------------------------------------------------------------------

    /**
     * Emmascara els identificadors de les URL del CRUD: edit/Xk3f9Qa... en lloc
     * d'edit/5. Els hooks, els permisos i els callbacks continuen rebent l'id real.
     *
     * $context: per defecte, el nom de la taula (el mateix id dona codis diferents
     * a cada taula). Cal fer servir el mateix context per desfer el codi fora del CRUD.
     * $masker: una instància o classe de Kpcrudy\IdMasker (per defecte, Config::$idMasker).
     */
    public function maskIds(bool $enabled = true, ?string $context = null, IdMasker|string|null $masker = null): static
    {
        $this->maskIds     = $enabled;
        $this->maskContext = $context;

        if ($masker !== null) {
            $this->masker = is_string($masker) ? new $masker($this->config) : $masker;
        }

        return $this;
    }

    /**
     * Id tal com surt a les URL d'aquest CRUD: emmascarat si maskIds() és actiu.
     */
    public function encodeId(int|string $id): string
    {
        return $this->maskIds ? $this->masker()->encode((string) $id, $this->maskContextName()) : (string) $id;
    }

    /**
     * Id real a partir del que surt a les URL, o null si el codi no és vàlid.
     */
    public function decodeId(string $value): ?string
    {
        return $this->maskIds ? $this->masker()->decode($value, $this->maskContextName()) : $value;
    }

    /**
     * Emmascara un id fora d'un CRUD (p. ex. per fer un enllaç públic). El
     * context ha de ser el mateix que el del CRUD: per defecte, el nom de la taula.
     */
    public static function maskId(int|string $id, string $context, ?KpcrudyConfig $config = null): string
    {
        return static::defaultMasker($config)->encode((string) $id, $context);
    }

    /**
     * Id real d'un codi fet amb maskId() o per un CRUD, o null si no és vàlid.
     */
    public static function unmaskId(string $code, string $context, ?KpcrudyConfig $config = null): ?string
    {
        return static::defaultMasker($config)->decode($code, $context);
    }

    /**
     * Id real a partir del valor d'una URL pròpia (p. ex. una ruta amb (:segment)
     * que rep {kp_id}), tant si els ids estan emmascarats com si no: amb
     * emmascarament desfà el codi; sense, retorna el valor tal qual. Null si no és vàlid.
     *
     * $masked: null = segons Config::$maskIds; true/false si el CRUD ho decideix amb maskIds().
     */
    public static function idFromUrl(string $value, string $context, ?bool $masked = null, ?KpcrudyConfig $config = null): ?string
    {
        $config = static::resolveConfig($config);

        if ($masked ?? $config->maskIds) {
            return static::unmaskId($value, $context, $config);
        }

        return $value === '' ? null : $value;
    }

    /**
     * Valor que va a la URL per a un id real: el codi si els ids estan
     * emmascarats, l'id tal qual si no. És el que posa {kp_id} a les accions.
     *
     * $masked: null = segons Config::$maskIds; true/false si el CRUD ho decideix amb maskIds().
     */
    public static function idForUrl(int|string $id, string $context, ?bool $masked = null, ?KpcrudyConfig $config = null): string
    {
        $config = static::resolveConfig($config);

        return ($masked ?? $config->maskIds) ? static::maskId($id, $context, $config) : (string) $id;
    }

    protected static function defaultMasker(?KpcrudyConfig $config): IdMasker
    {
        $config = static::resolveConfig($config);
        $class  = $config->idMasker;
        $masker = new $class($config);

        if (! $masker instanceof IdMasker) {
            throw new RuntimeException(lang('Kpcrudy.exceptions.invalidMasker', [$class]));
        }

        return $masker;
    }

    protected function masker(): IdMasker
    {
        return $this->masker ??= static::defaultMasker($this->config);
    }

    protected function maskContextName(): string
    {
        if ($this->maskContext === null) {
            $this->boot();
        }

        return $this->maskContext ?? $this->table;
    }

    // ------------------------------------------------------------------
    // URL signades
    // ------------------------------------------------------------------

    /**
     * Les operacions indicades només s'obren amb una URL signada (p. ex. per
     * compartir una consulta sense haver d'iniciar sessió). Els enllaços que
     * genera el CRUD (paginació, fitxes, exportació...) se signen sols i
     * caduquen quan caduca la URL amb què s'ha entrat.
     *
     * La signatura cobreix el camí (operació i id), no els paràmetres (?q=,
     * ?page=, ?f[]...): el que l'usuari pot veure ho ha de limitar where().
     *
     * $operations: '*' (totes, el valor per defecte i el més segur) o una llista
     *              ('list', 'show', 'export'...). Les que no hi són queden obertes:
     *              protegeix-les amb un filtre d'autenticació o amb unset*().
     * $ttl:        durada, en segons, dels enllaços que signen les operacions de $signFrom; null = no caduquen.
     * $signFrom:   operacions que NO necessiten signatura i que reparteixen enllaços
     *              signats (p. ex. ['list'] per a un llistat intern, protegit amb login,
     *              que dona enllaços signats a les fitxes). Per defecte, cap.
     *
     * @param list<string>|string $operations
     * @param list<string>|string $signFrom
     */
    public function requireSignature(array|string $operations = '*', ?int $ttl = null, array|string $signFrom = []): static
    {
        $all = ['list', ...self::ID_OPERATIONS, ...self::OPERATIONS, ...array_keys($this->operations)];

        $this->signAll = $operations === '*';
        $operations    = $operations === '*' ? $all : array_values((array) $operations);
        $signFrom   = array_values((array) $signFrom);

        // Un nom mal escrit deixaria l'operació oberta sense avisar
        foreach ([...$operations, ...$signFrom] as $operation) {
            if (! in_array($operation, $all, true)) {
                throw new RuntimeException(lang('Kpcrudy.exceptions.unknownOperation', [$operation, implode(', ', $all)]));
            }
        }

        if (array_intersect($operations, $signFrom) !== []) {
            throw new RuntimeException(lang('Kpcrudy.exceptions.signAndSignFrom'));
        }

        $this->signedOperations = $operations;
        $this->signFrom         = $signFrom;
        $this->signTtl          = $ttl;

        return $this;
    }

    /**
     * URL signada d'una operació d'aquest CRUD, per compartir-la (correu,
     * missatge...). L'id és el real (s'emmascara si cal). $ttl en segons; null = no caduca.
     *
     * @param array<string, mixed> $query
     */
    public function signedUrl(string $operation = 'list', int|string|null $id = null, ?int $ttl = 86400, array $query = []): string
    {
        $url = $this->withQuery($this->rawUrl($operation, $id === null ? null : (string) $id), $query);

        return $this->signer()->sign($url, $ttl === null ? null : time() + $ttl, false);
    }

    /**
     * Si una petició sense signatura arriba a una operació que no la necessita,
     * el CRUD no signa res, excepte per a les operacions de $signFrom.
     */
    protected function canSign(): bool
    {
        // Abans de render() (p. ex. url() al controlador) qui demana l'enllaç és el desenvolupador
        return ! $this->signatureChecked || $this->signAllowed;
    }

    /**
     * Signa qualsevol URL (absoluta o relativa al projecte), p. ex. d'una ruta
     * pròpia. Per defecte la signatura cobreix també els paràmetres, que no es
     * poden canviar. $ttl en segons; null = no caduca.
     */
    public static function signUrl(string $url, ?int $ttl = 3600, bool $lockQuery = true, ?KpcrudyConfig $config = null): string
    {
        if (! preg_match('#^([a-z][a-z0-9+.-]*:|/)#i', $url)) {
            $url = site_url($url);
        }

        return (new UrlSigner(static::resolveConfig($config)))->sign($url, $ttl === null ? null : time() + $ttl, $lockQuery);
    }

    /**
     * Estat de la signatura de la petició: 'valid', 'missing', 'invalid' o 'expired'
     * (constants de Kpcrudy\UrlSigner). Per a controladors propis: només accepta
     * les URL signades amb signUrl() o signedUrl(), mai les que signa un CRUD navegant.
     */
    public static function checkSignature(?IncomingRequest $request = null, bool $allowFreeQuery = false, ?KpcrudyConfig $config = null): string
    {
        return (new UrlSigner(static::resolveConfig($config)))->check($request ?? service('request'), $allowFreeQuery);
    }

    public static function hasValidSignature(?IncomingRequest $request = null, bool $allowFreeQuery = false, ?KpcrudyConfig $config = null): bool
    {
        return static::checkSignature($request, $allowFreeQuery, $config) === UrlSigner::VALID;
    }

    protected function signer(): UrlSigner
    {
        return $this->signer ??= new UrlSigner($this->config);
    }

    protected function signatureRequired(string $operation): bool
    {
        return in_array($operation, $this->signedOperations, true) || ($this->signAll && isset($this->operations[$operation]));
    }

    /**
     * Atura la petició si l'operació necessita signatura i no en té una de vàlida.
     * També fixa la caducitat dels enllaços que se signaran en aquesta petició.
     */
    protected function verifySignature(string $operation): void
    {
        if ($this->signedOperations === []) {
            return;
        }

        $this->signatureChecked = true;
        $status                 = $this->signer()->check($this->request, true, ['', 'crud', 'crud-trash']);
        $matched                = $this->signer()->matched();

        // Exportar la paperera demana una signatura feta des de la paperera (o una URL signada sencera)
        if ($status === UrlSigner::VALID && $operation === 'export' && $this->request->getGet('trash') && $this->signatureRequired('trash')
            && $matched['scope'] !== 'crud-trash' && $matched['mode'] !== 'full') {
            $status = UrlSigner::INVALID;
        }

        if ($status === UrlSigner::VALID) {
            $this->signExpires = $this->signer()->expires($this->request);
            $this->signAllowed = in_array($operation, ['list', 'trash'], true);
        } elseif ($this->signatureRequired($operation)) {
            $this->reportDenied($operation, null, $status === UrlSigner::EXPIRED ? 'expired' : 'signature');

            throw PageNotFoundException::forPageNotFound(lang($status === UrlSigner::EXPIRED ? 'Kpcrudy.linkExpired' : 'Kpcrudy.linkInvalid'));
        } else {
            $this->signExpires = $this->signTtl === null ? null : time() + $this->signTtl;
            $this->signAllowed = in_array($operation, $this->signFrom, true);
        }
    }

    protected function signIfRequired(string $url, string $operation, string $scope = 'crud'): string
    {
        if (! $this->signatureRequired($operation) || ! $this->canSign()) {
            return $url;
        }

        $expires = $this->signatureChecked ? $this->signExpires : ($this->signTtl === null ? null : time() + $this->signTtl);

        return $this->signer()->sign($url, $expires, false, $scope);
    }

    /**
     * kp_exp i kp_sig d'una operació sense id, per als camps ocults dels formularis GET.
     *
     * @return array<string, string>
     */
    protected function signatureParams(string $operation): array
    {
        if (! $this->signatureRequired($operation)) {
            return [];
        }

        parse_str((string) parse_url($this->signIfRequired($this->rawUrl($operation), $operation), PHP_URL_QUERY), $params);

        return array_intersect_key($params, array_flip(UrlSigner::PARAMS));
    }

    protected static function resolveConfig(?KpcrudyConfig $config): KpcrudyConfig
    {
        $config ??= config('Kpcrudy');

        return $config instanceof KpcrudyConfig ? $config : new KpcrudyConfig();
    }

    // ------------------------------------------------------------------
    // Accés públic per a callbacks
    // ------------------------------------------------------------------

    public function getModel(): Model
    {
        $this->boot();

        return $this->model;
    }

    public function getTable(): string
    {
        $this->boot();

        return $this->table;
    }

    public function getPrimaryKey(): string
    {
        $this->boot();

        return $this->primaryKey;
    }

    public function getBaseUrl(): string
    {
        $this->boot();

        if ($this->baseUrl === null) {
            $this->resolveOperation();
        }

        return $this->baseUrl;
    }

    // ------------------------------------------------------------------
    // Execució
    // ------------------------------------------------------------------

    /**
     * Executa l'operació que correspon a la URL actual i en retorna el
     * resultat: HTML o una resposta (redirecció, descàrrega...).
     */
    public function render(): ResponseInterface|string
    {
        if (static::$capturing) {
            // Crud::capture(): es lliura el CRUD sense executar cap operació
            throw new CrudCapturedException($this);
        }

        if (ENVIRONMENT === 'development' && $this->config->checkRoutes) {
            static::checkRoutes();
        }

        $this->boot();
        [$operation, $id] = $this->resolveOperation();

        if (ENVIRONMENT === 'development' && ! $this->config->denyByDefault && $this->config->permissionResolver === null && ! $this->resolverResolved && $this->permissions === []) {
            log_message('warning', '[kpcrudy] "{resource}" has no permissions: whoever reaches the route can do everything. Use a permission resolver, setPermission() or $denyByDefault.', ['resource' => $this->getResource()]);
        }

        // Amb els identificadors emmascarats, un codi que no és vàlid no coincideix amb cap registre
        if ($id !== null) {
            $id = $this->decodeId($id) ?? '';
        }

        if ($this->isPost()) {
            $this->verifyCsrf();
        }

        $this->verifySignature($operation);

        if (isset($this->operations[$operation])) {
            return $this->customOperation($operation, $id);
        }

        return match ($operation) {
            'list'       => $this->listOperation(false),
            'trash'      => $this->listOperation(true),
            'add'        => $this->formOperation(null),
            'edit'       => $this->formOperation($id),
            'show'       => $this->showOperation($id),
            'delete'     => $this->deleteOperation($id),
            'restore'    => $this->restoreOperation($id),
            'purge'      => $this->purgeOperation($id),
            'emptytrash' => $this->emptyTrashOperation(),
            'lookup'     => $this->lookupOperation(),
            'export'     => $this->exportOperation(),
            'import'     => $this->importOperation(),
            default      => throw PageNotFoundException::forPageNotFound(),
            'bulk'       => $this->bulkOperation(),
        };
    }

    /**
     * Comprova el token CSRF si el filtre 'csrf' de CodeIgniter no ho ha fet
     * ja: el filtre treu el token de la petició i una segona verificació fallaria.
     */
    protected function verifyCsrf(): void
    {
        if (! $this->config->csrfProtection) {
            return;
        }

        $filters = service('filters');
        $aliases = config('Filters')->aliases ?? [];
        $names   = method_exists($filters, 'getFiltersClass')
            ? array_map(static fn ($entry): string => is_array($entry) ? (string) $entry[0] : (string) $entry, $filters->getFiltersClass()['before'] ?? [])
            : [];

        foreach ($filters->getFilters()['before'] ?? [] as $name) {
            $name = explode(':', (string) $name, 2)[0];
            array_push($names, ...(array) ($aliases[$name] ?? $name));
        }

        foreach ($names as $class) {
            if (is_a($class, CSRF::class, true)) {
                return;
            }
        }

        // Llança una SecurityException (error 403) si el token no és vàlid
        service('security')->verify($this->request);
    }

    protected function boot(): void
    {
        if ($this->booted) {
            return;
        }

        if ($this->model === null && $this->table === null) {
            throw new RuntimeException(lang('Kpcrudy.exceptions.missingSource'));
        }

        if ($this->model !== null) {
            $model = $this->model;

            $this->table ??= $model->table;
            $this->primaryKey ??= $model->primaryKey;
            $this->db           = $model->db;
            $this->softDeletes  = (bool) $model->useSoftDeletes;
            $this->deletedField = $model->deletedField;

            if ($model->useTimestamps) {
                $this->createdField = $model->createdField ?: null;
                $this->updatedField = $model->updatedField ?: null;
            }

            $this->loadMeta();
        } else {
            $this->db ??= db_connect();
            $this->loadMeta();

            if ($this->primaryKey === null) {
                foreach ($this->meta as $name => $meta) {
                    if ($meta['primary']) {
                        $this->primaryKey = $name;
                        break;
                    }
                }
            }

            $this->softDeletes ??= isset($this->meta[$this->deletedField]);

            if ($this->softDeletes && ! isset($this->meta[$this->deletedField])) {
                throw new RuntimeException(lang('Kpcrudy.exceptions.missingDeletedField', [$this->table, $this->deletedField]));
            }

            $this->createdField = isset($this->meta['created_at']) ? 'created_at' : null;
            $this->updatedField = isset($this->meta['updated_at']) ? 'updated_at' : null;
        }

        $this->primaryKey ??= 'id';

        if ($this->model === null) {
            $this->model = new DynamicModel([
                'table'          => $this->table,
                'primaryKey'     => $this->primaryKey,
                'allowedFields'  => array_keys($this->meta),
                'useSoftDeletes' => $this->softDeletes,
                'deletedField'   => $this->deletedField,
                'useTimestamps'  => $this->createdField !== null || $this->updatedField !== null,
                'createdField'   => $this->createdField ?? '',
                'updatedField'   => $this->updatedField ?? '',
                'returnType'     => 'array',
            ], $this->db);
        }

        $this->subject ??= ucfirst(str_replace('_', ' ', $this->table));
        $this->subjectPlural ??= $this->subject;

        if (! in_array($this->perPage, $this->perPageOptions, true)) {
            $this->perPageOptions[] = $this->perPage;
            sort($this->perPageOptions);
        }

        $this->booted = true;
    }

    /**
     * El valor per defecte d'una columna tal com el dona getFieldData(), sense la sintaxi SQL que
     * hi deixen alguns controladors: SQLite torna el literal (`'text'`, `''`, `NULL`) i PostgreSQL
     * hi afegeix el tipus (`'text'::character varying`). MySQL ja el dona net. Les expressions
     * (`CURRENT_TIMESTAMP`, `now()`, números) es deixen tal com són.
     */
    protected static function schemaDefault(mixed $default): mixed
    {
        if (! is_string($default)) {
            return $default;
        }

        $value = trim($default);

        if (strcasecmp($value, 'NULL') === 0 || preg_match('/^NULL::[\w\s]+$/i', $value) === 1) {
            return null;
        }

        if (preg_match("/^'((?:[^']|'')*)'(?:::[\w\s\[\]]+)?$/s", $value, $m) === 1) {
            return str_replace("''", "'", $m[1]);
        }

        return $default;
    }

    protected function loadMeta(): void
    {
        if (! $this->db->tableExists($this->table)) {
            throw new RuntimeException(lang('Kpcrudy.exceptions.tableNotFound', [$this->table]));
        }

        foreach ($this->db->getFieldData($this->table) as $field) {
            $this->meta[$field->name] = [
                'type'       => strtolower((string) ($field->type ?? '')),
                'max_length' => isset($field->max_length) ? (int) $field->max_length : null,
                'nullable'   => (bool) ($field->nullable ?? true),
                'default'    => static::schemaDefault($field->default ?? null),
                'primary'    => ! empty($field->primary_key),
                'enum'       => null,
            ];
        }

        // MySQL no informa dels valors dels ENUM a getFieldData()
        if ($this->db->DBDriver === 'MySQLi') {
            $sql = 'SHOW COLUMNS FROM ' . $this->db->escapeIdentifiers($this->db->prefixTable($this->table));

            foreach ($this->db->query($sql)->getResultArray() as $column) {
                if (isset($this->meta[$column['Field']]) && preg_match('/^enum\((.*)\)$/i', (string) $column['Type'], $m)) {
                    $this->meta[$column['Field']]['enum'] = str_getcsv($m[1], ',', "'", '');
                }
            }
        }
    }

    /**
     * Dedueix l'operació i l'identificador dels darrers segments de la URL.
     *
     * @return array{0: string, 1: string|null}
     */
    protected function resolveOperation(): array
    {
        // getPath() ja està descodificat: els segments no s'han de tornar a descodificar
        $path = trim($this->request->getPath(), '/');
        $base = $this->routeBase($path);

        if ($base !== null) {
            // Amb una ruta de Crud::routes() la base és coneguda: després només hi pot haver
            // "operació" o "operació/id". Qualsevol altra cosa és una pàgina que no existeix.
            $rest     = trim(substr($path, strlen($base)), '/');
            $segments = $rest === '' ? [] : explode('/', $rest);

            [$operation, $id] = match (true) {
                $segments === []                                                        => ['list', null],
                count($segments) === 1 && in_array($segments[0], self::OPERATIONS, true)  => [$segments[0], null],
                count($segments) === 2 && in_array($segments[0], self::ID_OPERATIONS, true) => [$segments[0], $segments[1]],
                count($segments) === 1 && $this->isOperation($segments[0], false)        => [$segments[0], null],
                count($segments) === 2 && $this->isOperation($segments[0], true)         => [$segments[0], $segments[1]],
                default                                                                 => throw PageNotFoundException::forPageNotFound(),
            };

            $this->baseUrl ??= rtrim(site_url($base), '/');

            return [$operation, $id];
        }

        // Rutes definides a mà: es dedueix dels darrers segments
        $segments = $path === '' ? [] : explode('/', $path);
        $count    = count($segments);

        $operation = 'list';
        $id        = null;

        if ($count >= 2 && (in_array($segments[$count - 2], self::ID_OPERATIONS, true) || $this->isOperation($segments[$count - 2], true))) {
            $operation = $segments[$count - 2];
            $id        = $segments[$count - 1];
            $segments  = array_slice($segments, 0, $count - 2);
        } elseif ($count >= 1 && (in_array($segments[$count - 1], self::OPERATIONS, true) || $this->isOperation($segments[$count - 1], false))) {
            $operation = $segments[$count - 1];
            $segments  = array_slice($segments, 0, $count - 1);
        }

        $this->baseUrl ??= rtrim(site_url(implode('/', $segments)), '/');

        return [$operation, $id];
    }

    /**
     * Si $key és una operació pròpia (addOperation()) amb registre ($row) o sense.
     */
    protected function isOperation(string $key, bool $row): bool
    {
        return isset($this->operations[$key]) && $this->operations[$key]['row'] === $row;
    }

    /**
     * Part de la URL que correspon a la base del CRUD, si la petició ha entrat per
     * una ruta de Crud::routes(); null si la ruta s'ha definit d'una altra manera.
     */
    protected function routeBase(string $path): ?string
    {
        $router = service('router');

        if (! method_exists($router, 'getMatchedRoute') || ! method_exists($router, 'getMatchedRouteOptions')) {
            return null;
        }

        $matched = $router->getMatchedRoute();
        $options = $router->getMatchedRouteOptions();

        if (! is_array($matched) || ! is_string($matched[0] ?? null) || empty($options['kpcrudy'])) {
            return null;
        }

        $key   = trim($matched[0], '/');
        $regex = str_replace('{locale}', '[^/]+', str_ends_with($key, '/(.*)') ? substr($key, 0, -5) : $key);

        return @preg_match('#^' . $regex . '(?=/|$)#u', $path, $m) === 1 ? $m[0] : null;
    }

    // ------------------------------------------------------------------
    // Operacions
    // ------------------------------------------------------------------

    protected function listOperation(bool $trash): string
    {
        if (! $this->can('list') || ($trash && ! $this->can('trash'))) {
            throw PageNotFoundException::forPageNotFound(lang('Kpcrudy.notAllowed'));
        }

        $ajax            = $this->ajaxSupported();
        $this->ajaxParts = $ajax ? $this->requestedParts() : [];

        // Totes les opcions només es carreguen quan es demanen (o sense JavaScript, amb kp_filters)
        $forced             = (bool) $this->request->getGet('kp_filters');
        $this->deferOptions = $ajax && ! $forced && $this->ajaxParts !== ['filters'];

        $state = $this->readState();

        if ($this->ajaxParts === ['filters']) {
            // Només el panell de filtres: no cal consultar els registres
            return $this->fragment($trash, $state);
        }

        // Abans de construir la consulta del llistat: una altra consulta en perdria els àlies
        $total = $this->countWithoutJoins($trash, $state);
        // L'ordre d'arbre es calcula abans de construir la consulta del llistat
        $tree    = $this->treeActive($state) ? $this->treeIds($trash) : null;
        $builder = $this->selectBuilder($trash);
        $this->applySearchAndFilters($builder, $state);

        $total ??= $builder->countAllResults(false);
        $pages  = max(1, (int) ceil($total / $state['per_page']));
        $page   = $state['page'] = min($state['page'], $pages);
        $offset = ($page - 1) * $state['per_page'];

        // Es recorda l'estat per tornar-hi després d'editar, esborrar...
        session()->set($this->stateKey(), ['query' => $this->stateQuery($state), 'trash' => $trash]);

        if ($tree !== null) {
            // Ordre d'arbre: calculat sobre tots els registres (només id i pare); es pagina en PHP
            $order = $tree;
            $pageIds = array_map('strval', array_slice(array_keys($order), $offset, $state['per_page']));
            $rows    = [];

            if ($pageIds !== []) {
                $found = [];

                foreach ($builder->whereIn("{$this->table}.{$this->primaryKey}", $pageIds)->get()->getResultArray() as $row) {
                    $found[(string) $row[$this->primaryKey]] = $row + ['__kp_level' => $order[(string) $row[$this->primaryKey]]];
                }

                foreach ($pageIds as $id) {
                    if (isset($found[$id])) {
                        $rows[] = $found[$id];
                    }
                }
            }

            $rows = $this->attachNN($rows);
        } else {
            $this->applyOrder($builder, $state);
            $rows = $this->attachNN($builder->limit($state['per_page'], $offset)->get()->getResultArray());
        }

        $sortable = $this->sortableColumns();
        $columns  = [];

        foreach ($this->columnList() as $name) {
            $sorted    = $state['sort'] === $name ? $state['dir'] : null;
            $columns[] = [
                'name'     => $name,
                'label'    => $this->label($name),
                // Classe de prioritat (columnPriority()): kp-p2...kp-p4 s'amaguen en pantalles petites
                'class'    => ($this->columnPriority[$name] ?? 1) > 1 ? 'kp-p' . $this->columnPriority[$name] : '',
                'sortable' => in_array($name, $sortable, true),
                'sorted'   => $sorted,
                'url'      => $this->listUrl($trash, $this->stateQuery($state, [
                    'sort' => $name,
                    'dir'  => $sorted === 'asc' ? 'desc' : 'asc',
                    'page' => 1,
                ])),
            ];
        }

        $items = [];

        foreach ($rows as $row) {
            $cells = [];

            foreach ($this->columnList() as $name) {
                $cells[$name] = $this->renderValue($name, $row, 'list');
            }

            // Arbre: la columna principal es sagna segons el nivell
            if (($row['__kp_level'] ?? 0) > 0) {
                $label         = $this->tree['label'] ?? ($this->columnList()[0] ?? null);
                $cells[$label] = str_repeat('<span class="kp-tree-pad"></span>', (int) $row['__kp_level'])
                    . '<i class="bi bi-arrow-return-right kp-tree-mark" aria-hidden="true"></i> ' . ($cells[$label] ?? '');
            }

            $actions = $this->rowActions($row, $trash, 'list');
            $items[] = [
                'id'      => $this->encodeId((string) $row[$this->primaryKey]),
                'cells'   => $cells,
                'actions' => $actions,
                // Accions en un menú "⋯" (rowActionsMenu())
                'menu'    => $this->actionsMenu !== null && count($actions) > $this->actionsMenu,
                'level'   => $row['__kp_level'] ?? 0,
            ];
        }

        $results = [
            'mobileCards' => $this->mobileCards,
            'columns'     => $columns,
            'rows'        => $items,
            'bulkActions' => $this->bulkActionList($trash),
            'pagination'  => [
                'total' => $total,
                'page'  => $page,
                'pages' => $pages,
                'from'  => $total === 0 ? 0 : $offset + 1,
                'to'    => $offset + count($rows),
                'links' => $this->paginationLinks($page, $pages, fn (int $p): string => $this->listUrl($trash, $this->stateQuery($state, ['page' => $p]))),
            ],
        ];

        if ($this->ajaxParts !== []) {
            return $this->fragment($trash, $state, $results);
        }

        $trashCount = (! $trash && $this->can('trash')) ? $this->baseBuilder(true)->countAllResults() : 0;
        $title      = $trash ? lang('Kpcrudy.trashTitle', [$this->subjectPlural]) : $this->subjectPlural;

        return $this->output('list', $results + $this->filterPanel($trash, $state) + [
            'trash'          => $trash,
            'state'          => $state,
            'listUrl'        => $this->listUrl($trash),
            'bulkUrl'        => $this->url('bulk'),
            // Els formularis GET no envien els paràmetres de l'action: la signatura va en camps ocults
            'searchHidden'   => $this->searchHidden($trash, $state),
            'filtersOpen'    => $forced,
            // Dades per al JavaScript i, sense JavaScript, enllaç amb el panell de filtres sencer
            'ajax'           => $ajax ? $this->ajaxState($trash, $state) + $this->ajaxOptions : null,
            'filtersUrl'     => $this->hasDeferredFilters() ? $this->listUrl($trash, $this->stateQuery($state) + ['kp_filters' => 1]) : null,
            'canSearch'      => $this->can('search') && ($this->searchFieldList() !== [] || $this->searchCallbacks !== []),
            'perPageOptions' => $this->perPageOptions,
            'headerActions'  => $this->headerActionList($trash, $state, $trashCount),
        ], $title);
    }

    /**
     * Si el llistat funciona amb AJAX: ajaxList() i una plantilla list.php amb les marques
     * data-kp-ajax. Un tema propi amb una còpia antiga de list.php continua navegant com sempre.
     */
    protected function ajaxSupported(): bool
    {
        return $this->ajaxList
            && str_contains((string) file_get_contents($this->renderer()->locate('list')), 'data-kp-ajax');
    }

    /**
     * Parts del llistat que demana el JavaScript (capçalera X-Kpcrudy-Part).
     *
     * @return list<string>
     */
    protected function requestedParts(): array
    {
        $parts = array_map('trim', explode(',', $this->request->getHeaderLine('X-Kpcrudy-Part')));

        return array_values(array_intersect(['results', 'filters'], $parts));
    }

    /**
     * Resposta a una petició AJAX del llistat: només l'HTML de les parts demanades, sense
     * layout, i l'estat del llistat per actualitzar els enllaços i els formularis de la pàgina.
     *
     * @param array<string, mixed>      $state
     * @param array<string, mixed>|null $results
     */
    protected function fragment(bool $trash, array $state, ?array $results = null): string
    {
        // La mateixa URL torna la pàgina sencera sense la capçalera: no s'ha de desar enlloc
        service('response')->setHeader('Cache-Control', 'no-store')->setHeader('Vary', 'X-Kpcrudy-Part');

        $ajax = $this->ajaxState($trash, $state);

        if ($results !== null) {
            $ajax['status'] = lang('Kpcrudy.showing', [$results['pagination']['from'], $results['pagination']['to'], $results['pagination']['total']]);
        }

        return $this->renderer()->render('fragment', [
            'ajax'     => $ajax,
            'results'  => $results,
            'panel'    => in_array('filters', $this->ajaxParts, true) ? $this->filterPanel($trash, $state) + ['listUrl' => $this->listUrl($trash)] : null,
            'deferred' => $this->hasDeferredFilters(),
        ]);
    }

    /**
     * El que el JavaScript del llistat ha d'actualitzar fora de la taula.
     *
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    protected function ajaxState(bool $trash, array $state): array
    {
        $query = $this->stateQuery($state);

        return [
            'q'             => $state['q'],
            'perPage'       => $state['per_page'],
            'filtersActive' => count($query['f'] ?? []),
            'searchHidden'  => $this->hiddenPairs($this->searchHidden($trash, $state)),
            'filterHidden'  => $this->hiddenPairs($this->filterHidden($trash, $state)),
            'reset'         => $this->filtersReset($trash, $state),
            'export'        => $this->can('export') ? $this->exportUrl($trash, $state) : null,
            'actions'       => $trash ? [] : array_column($this->ownHeaderActions($state, true), 'url'),
        ];
    }

    /**
     * Paràmetres (fins i tot niats) com a parelles [nom, valor] de camps de formulari.
     *
     * @param array<array-key, mixed> $values
     *
     * @return list<array{0: string, 1: string}>
     */
    protected function hiddenPairs(array $values, string $prefix = ''): array
    {
        $pairs = [];

        foreach ($values as $key => $value) {
            $name  = $prefix === '' ? (string) $key : $prefix . '[' . $key . ']';
            $pairs = [...$pairs, ...(is_array($value) ? $this->hiddenPairs($value, $name) : [[$name, (string) $value]])];
        }

        return $pairs;
    }

    /**
     * Camps ocults del formulari de cerca: la resta de l'estat i, si cal, la signatura.
     *
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    protected function searchHidden(bool $trash, array $state): array
    {
        return $this->stateQuery($state, ['q' => '', 'page' => 1, 'per_page' => null]) + $this->signatureParams($trash ? 'trash' : 'list');
    }

    /**
     * Camps ocults del formulari de filtres.
     *
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    protected function filterHidden(bool $trash, array $state): array
    {
        return array_intersect_key($this->stateQuery($state), array_flip(['q', 'per_page', 'sort', 'dir'])) + $this->signatureParams($trash ? 'trash' : 'list');
    }

    /**
     * @param array<string, mixed> $state
     */
    protected function filtersReset(bool $trash, array $state): string
    {
        return $this->listUrl($trash, $this->stateQuery($state, ['f' => [], 'page' => 1]));
    }

    /**
     * Dades de la plantilla partials/filters.
     *
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    protected function filterPanel(bool $trash, array $state): array
    {
        return [
            'filters'       => $this->can('filters') ? $this->filterData($state) : [],
            'filterHidden'  => $this->filterHidden($trash, $state),
            'filtersActive' => count($this->stateQuery($state)['f'] ?? []),
            'filtersReset'  => $this->filtersReset($trash, $state),
        ];
    }

    /**
     * Si les opcions d'un filtre surten de la base de dades (relació en un desplegable) o
     * d'una Closure (addFilter()), i no val la pena carregar-les fins que s'obre el panell.
     */
    protected function isCostlyFilter(string $name): bool
    {
        if (isset($this->customFilters[$name])) {
            return $this->customFilters[$name]['type'] === 'select' && $this->customFilters[$name]['options'] instanceof Closure;
        }

        return $this->isRelationSelect($name);
    }

    protected function hasDeferredFilters(): bool
    {
        if (! $this->deferOptions || ! $this->can('filters')) {
            return false;
        }

        foreach ([...$this->filterFieldList(), ...array_keys($this->customFilters)] as $name) {
            if ($this->isCostlyFilter($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Si un camp és una relació que es mostra en un desplegable amb tots els registres.
     */
    protected function isRelationSelect(string $name): bool
    {
        return (isset($this->relations[$name]) || isset($this->relationsNN[$name]))
            && ! $this->isLookup($name) && in_array($this->typeOf($name), ['relation', 'relation_nn'], true);
    }

    /**
     * Total del llistat sense els JOIN de les relacions i les traduccions, que no canvien el
     * nombre de registres. null si alguna condició els pot fer servir (cerca en una relació o
     * una traducció, condicions pròpies): aleshores es compta sobre la consulta sencera.
     *
     * @param array<string, mixed> $state
     */
    protected function countWithoutJoins(bool $trash, array $state): ?int
    {
        if (($this->relations === [] && $this->translations === null) || $this->whereCallbacks !== []) {
            return null;
        }

        foreach (array_keys($this->where) as $key) {
            // Només "camp" o "camp operador" de la taula: res d'SQL lliure ni d'altres taules
            if (! is_string($key) || preg_match('/^\s*(\w+)\s*(?:[<>=!]+)?\s*$/', $key, $m) !== 1 || ! isset($this->meta[$m[1]])) {
                return null;
            }
        }

        if ($state['q'] !== '' && $this->can('search')) {
            if ($this->searchCallbacks !== []) {
                return null;
            }

            foreach ($this->searchFieldList() as $name) {
                if (isset($this->relations[$name]) || $this->isTranslated($name)) {
                    return null;
                }
            }
        }

        foreach (array_keys($this->cleanFilters($state['f'])) as $name) {
            if (isset($this->customFilters[$name]) || $this->isTranslated((string) $name)) {
                return null;
            }
        }

        $builder = $this->baseBuilder($trash);
        $this->applySearchAndFilters($builder, $state);

        return $builder->countAllResults();
    }

    protected function formOperation(?string $id): ResponseInterface|string
    {
        $mode   = $id === null ? 'add' : 'edit';
        $record = null;

        if ($mode === 'edit') {
            $record = $this->findRecord($id);

            if ($record === null) {
                return $this->redirectToList('danger', lang('Kpcrudy.notFound'));
            }

            // A partir d'aquí, l'identificador real (no el text de la URL)
            $id = (string) $record[$this->primaryKey];
        }

        if (! $this->can($mode, $record)) {
            return $this->denied($mode, $record);
        }

        $fields    = $mode === 'add' ? $this->addFieldList() : $this->editFieldList();
        $values    = $mode === 'add' ? $this->defaultValues($fields) : $this->recordValues($record, $fields);
        $errors    = [];
        $formError = null;

        if ($this->isPost()) {
            $result = $this->save($mode, $id, $record, $fields);

            if ($result instanceof ResponseInterface) {
                return $result;
            }

            [$values, $errors, $formError] = $result;
        }

        $title = lang($mode === 'add' ? 'Kpcrudy.addTitle' : 'Kpcrudy.editTitle', [$this->subject]);

        return $this->output('form', [
            'mode'      => $mode,
            'id'        => $id === null ? null : $this->encodeId($id),
            'action'    => $mode === 'add' ? $this->url('add') : $this->url('edit', $id),
            'backUrl'   => $this->backUrl(),
            'fields'    => $this->formFields($fields, $values, $errors, $mode, $record),
            'multipart' => $this->hasUploads($fields),
            'errors'    => $errors,
            'formError' => $formError,
            'version'   => $record === null ? null : $this->recordVersion($record, $fields),
        ], $title);
    }

    protected function showOperation(?string $id): ResponseInterface|string
    {
        $record = $this->findDisplayRecord((string) $id);

        if ($record === null) {
            return $this->redirectToList('danger', lang('Kpcrudy.notFound'));
        }

        if (! $this->can('show', $record)) {
            return $this->denied('show', $record);
        }

        $items = [];

        foreach ($this->showFieldList() as $name) {
            $items[] = [
                'name'  => $name,
                'label' => $this->label($name),
                'html'  => $this->renderValue($name, $record, 'show'),
            ];
        }

        return $this->output('show', [
            'id'      => $this->encodeId((string) $record[$this->primaryKey]),
            'items'   => $items,
            'actions' => $this->rowActions($record, false, 'show'),
            // Amb l'enllaç signat d'una sola fitxa no es pot tornar a un llistat que també demana signatura
            'backUrl' => ! $this->canSign() && $this->signatureRequired('list') ? '' : $this->backUrl(),
        ], lang('Kpcrudy.showTitle', [$this->subject]));
    }

    protected function deleteOperation(?string $id): ResponseInterface
    {
        if (! $this->isPost()) {
            return $this->redirectToList('danger', lang('Kpcrudy.invalidRequest'));
        }

        $record = $this->findRecord((string) $id);

        if ($record === null) {
            return $this->redirectToList('danger', lang('Kpcrudy.notFound'));
        }

        if (! $this->can('delete', $record)) {
            return $this->denied('delete', $record);
        }

        $result = $this->deleteRecord((string) $record[$this->primaryKey], $record, false);

        if ($result !== true) {
            return $this->redirectToList('danger', $result);
        }

        return $this->redirectToList('success', lang($this->softDeletes ? 'Kpcrudy.trashed' : 'Kpcrudy.deleted', [$this->subject]));
    }

    protected function restoreOperation(?string $id): ResponseInterface
    {
        if (! $this->isPost()) {
            return $this->redirectToList('danger', lang('Kpcrudy.invalidRequest'));
        }

        $record = $this->findRecord((string) $id, true);

        if ($record === null) {
            return $this->redirectToList('danger', lang('Kpcrudy.notFound'));
        }

        if (! $this->can('restore', $record)) {
            return $this->denied('restore', $record);
        }

        $result = $this->restoreRecord((string) $record[$this->primaryKey], $record);

        if ($result !== true) {
            return $this->redirectToList('danger', $result);
        }

        return $this->redirectToList('success', lang('Kpcrudy.restored', [$this->subject]));
    }

    protected function purgeOperation(?string $id): ResponseInterface
    {
        if (! $this->isPost()) {
            return $this->redirectToList('danger', lang('Kpcrudy.invalidRequest'));
        }

        $record = $this->findRecord((string) $id, true);

        if ($record === null) {
            return $this->redirectToList('danger', lang('Kpcrudy.notFound'));
        }

        if (! $this->can('purge', $record)) {
            return $this->denied('purge', $record);
        }

        $result = $this->deleteRecord((string) $record[$this->primaryKey], $record, true);

        if ($result !== true) {
            return $this->redirectToList('danger', $result);
        }

        return $this->redirectToList('success', lang('Kpcrudy.purged', [$this->subject]));
    }

    protected function emptyTrashOperation(): ResponseInterface
    {
        if (! $this->isPost()) {
            return $this->redirectToList('danger', lang('Kpcrudy.invalidRequest'));
        }

        if (! $this->can('purge')) {
            return $this->denied('purge');
        }

        // Per blocs i amb un màxim per petició: una paperera molt gran no l'atura a mitges
        $limit = max(1, $this->config->emptyTrashMaxRows);
        $count = 0;
        $seen  = 0;
        $last  = null;

        do {
            $size    = min(200, $limit - $seen);
            $builder = $this->baseBuilder(true)->orderBy("{$this->table}.{$this->primaryKey}", 'asc');

            if ($last !== null) {
                $builder->where("{$this->table}.{$this->primaryKey} >", $last);
            }

            $rows = $builder->get($size)->getResultArray();

            foreach ($rows as $row) {
                $last = $row[$this->primaryKey];

                if ($this->can('purge', $row) && $this->deleteRecord((string) $last, $row, true) === true) {
                    $count++;
                }
            }

            $seen += count($rows);
        } while (count($rows) === $size && $seen < $limit);

        if ($seen >= $limit && $this->baseBuilder(true)->where("{$this->table}.{$this->primaryKey} >", $last)->countAllResults() > 0) {
            return $this->redirectToList('warning', lang('Kpcrudy.trashNotEmpty', [$count]));
        }

        return $this->redirectToList('success', lang('Kpcrudy.bulkDone', [$count]));
    }

    protected function exportOperation(): ResponseInterface
    {
        // Exportar és una altra manera de llegir el llistat
        if (! $this->can('export') || ! $this->can('list')) {
            return $this->denied('export');
        }

        $trash = (bool) $this->request->getGet('trash') && $this->can('trash');
        $ids   = $this->request->getGet('ids');

        // Exportació de la selecció: es fa per GET perquè la descàrrega no
        // recarrega la pàgina i un POST invalidaria el token CSRF del formulari
        if (is_array($ids)) {
            $ids = $this->scopedIds($ids, $trash);

            if ($ids === []) {
                return $this->redirectToList('warning', lang('Kpcrudy.noSelection'));
            }
        }

        return $this->exportResponse($trash, is_array($ids) ? $ids : null);
    }

    protected function bulkOperation(): ResponseInterface
    {
        if (! $this->isPost() || ! $this->can('bulk')) {
            return $this->denied('bulk');
        }

        $trash  = (bool) $this->request->getPost('trash') && $this->can('trash');
        $action = $this->request->getPost('action');
        $action = is_string($action) ? $action : '';
        $ids    = $this->scopedIds((array) $this->request->getPost('ids'), $trash);

        if (! array_key_exists($action, $this->bulkActionList($trash))) {
            return $this->redirectToList('danger', lang('Kpcrudy.invalidRequest'));
        }

        if ($ids === []) {
            return $this->redirectToList('warning', lang('Kpcrudy.noSelection'));
        }

        if ($action === 'export') {
            return $this->can('list') ? $this->exportResponse($trash, $ids) : $this->denied('bulk');
        }

        if (isset($this->bulkActions[$action])) {
            $permission = $this->bulkActions[$action]['permission'];

            // Amb 'permission', el callback només rep els registres sobre els quals es té
            if ($permission !== null) {
                $records = $this->findRecords($ids, $trash);
                $ids     = array_values(array_filter($ids, fn (string $id): bool => isset($records[$id]) && $this->can($permission, $records[$id])));

                if ($ids === []) {
                    return $this->denied('bulk');
                }
            }

            $result = ($this->bulkActions[$action]['callback'])($ids, $this);

            if ($result instanceof ResponseInterface) {
                return $result;
            }

            return $this->redirectToList('success', is_string($result) ? $result : lang('Kpcrudy.bulkDone', [count($ids)]));
        }

        $posted  = count(array_unique(array_filter(array_map(static fn ($id): string => is_scalar($id) ? (string) $id : '', (array) $this->request->getPost('ids')), static fn (string $id): bool => $id !== '')));
        $count   = 0;
        $details = [];

        $records = $this->findRecords($ids, $trash);

        // En un arbre, primer els fills (esborrar) o primer els pares (restaurar)
        foreach ($this->bulkOrder($ids, $action === 'restore') as $id) {
            $record = $records[$id] ?? null;

            if ($record === null) {
                $details[] = lang('Kpcrudy.bulkItem', [$this->labelOfRecord([], $id), lang('Kpcrudy.notFound')]);

                continue;
            }

            if (! $this->can($action, $record)) {
                $details[] = lang('Kpcrudy.bulkItem', [$this->labelOfRecord($record, $id), lang('Kpcrudy.notAllowed')]);

                continue;
            }

            $result = match ($action) {
                'delete'  => $this->deleteRecord($id, $record, false),
                'restore' => $this->restoreRecord($id, $record),
                default   => $this->deleteRecord($id, $record, true), // purge
            };

            if ($result === true) {
                $count++;
            } else {
                $details[] = lang('Kpcrudy.bulkItem', [$this->labelOfRecord($record, $id), $result]);
            }
        }

        // Seleccionats però fora de l'abast del CRUD (where(), paperera...): no s'anomenen
        if ($posted > count($ids)) {
            $details[] = lang('Kpcrudy.bulkOutOfScope', [$posted - count($ids)]);
        }

        $failed = max($posted, count($ids)) - $count;

        if ($failed === 0) {
            return $this->redirectToList('success', lang('Kpcrudy.bulkDone', [$count]));
        }

        if (count($details) > static::MAX_BULK_DETAILS) {
            $more    = count($details) - static::MAX_BULK_DETAILS;
            $details = [...array_slice($details, 0, static::MAX_BULK_DETAILS), lang('Kpcrudy.bulkMore', [$more])];
        }

        $this->flash($count === 0 ? 'danger' : 'warning', lang('Kpcrudy.bulkPartial', [$count, $failed]), $details);

        return redirect()->to($this->backUrl());
    }

    /**
     * Els identificadors d'una acció en bloc en l'ordre en què s'han de fer: en un arbre
     * (tree()), els més profunds primer per esborrar i eliminar, i els més superficials
     * primer per restaurar, perquè pares i fills triats alhora no s'encallin.
     *
     * @param list<string> $ids
     *
     * @return list<string>
     */
    protected function bulkOrder(array $ids, bool $parentsFirst): array
    {
        if ($this->tree === null || count($ids) < 2) {
            return $ids;
        }

        $parent = (string) $this->tree['parent'];
        $up     = [];

        // Només els triats i els seus avantpassats, nivell a nivell
        for ($pending = $ids; $pending !== []; $pending = array_values(array_diff(array_unique(array_filter(array_values($up), static fn (string $id): bool => $id !== '')), array_map('strval', array_keys($up))))) {
            $rows = [];

            foreach (array_chunk($pending, 500) as $chunk) {
                $rows = [...$rows, ...$this->db->table($this->table)->select($this->primaryKey . ', ' . $parent)->whereIn($this->primaryKey, $chunk)->get()->getResultArray()];
            }

            $up += array_fill_keys($pending, ''); // un pare que ja no existeix

            foreach ($rows as $row) {
                $up[(string) $row[$this->primaryKey]] = $row[$parent] === null ? '' : (string) $row[$parent];
            }
        }

        $depth = static function (string $id) use ($up): int {
            $seen = [];

            for ($level = 0; ($up[$id] ?? '') !== '' && ! isset($seen[$id]); $level++) {
                $seen[$id] = true;
                $id        = $up[$id];
            }

            return $level;
        };

        $position = array_flip($ids);
        usort($ids, static function (string $a, string $b) use ($depth, $parentsFirst, $position): int {
            $compare = $parentsFirst ? $depth($a) <=> $depth($b) : $depth($b) <=> $depth($a);

            return $compare !== 0 ? $compare : $position[$a] <=> $position[$b];
        });

        return $ids;
    }

    /**
     * El nom d'un registre a les línies de resultat (recordLabel()); amb els
     * identificadors emmascarats, mai l'id real.
     *
     * @param array<string, mixed> $record
     */
    protected function labelOfRecord(array $record, string $id): string
    {
        $label = '';

        if ($this->recordLabel instanceof Closure) {
            $label = $record === [] ? '' : (string) ($this->recordLabel)($record);
        } else {
            $columns = $this->recordLabel !== null ? [$this->recordLabel] : array_filter([$this->tree['label'] ?? null, 'title', 'name', 'label']);

            foreach ($columns as $column) {
                if (isset($record[$column]) && is_scalar($record[$column]) && trim((string) $record[$column]) !== '') {
                    $label = trim((string) $record[$column]);

                    break;
                }
            }
        }

        return $label !== '' ? $label : '#' . ($this->maskIds ? $this->encodeId($id) : $id);
    }

    /**
     * Executa una operació pròpia (addOperation()).
     */
    protected function customOperation(string $key, ?string $id): ResponseInterface
    {
        $operation = $this->operations[$key];

        if ($operation['method'] === 'post' && ! $this->isPost()) {
            return $this->redirectToList('danger', lang('Kpcrudy.invalidRequest'));
        }

        $record = null;

        if ($operation['row']) {
            $record = $this->findRecord((string) $id, $operation['trash']);

            if ($record === null) {
                return $this->redirectToList('danger', lang('Kpcrudy.notFound'));
            }

            // A partir d'aquí, l'identificador real
            $id = (string) $record[$this->primaryKey];
        }

        if (($operation['trash'] && ! $this->can('trash', $record))
            || ! $this->can($operation['permission'], $record)
            || ($operation['visible'] instanceof Closure && ! ($operation['visible'])($record))) {
            return $this->denied($operation['permission'], $record);
        }

        $result = ($operation['callback'])($operation['row'] ? $id : null, $record, $this);

        if ($result instanceof ResponseInterface) {
            return $result;
        }

        if ($result === false) {
            return $this->redirectToList('warning', lang('Kpcrudy.cancelled'));
        }

        return $this->redirectToList('success', is_string($result) && $result !== '' ? $result : lang('Kpcrudy.operationDone'));
    }

    /**
     * Torna al llistat (o a setBackUrl()) amb un missatge: success, danger,
     * warning o info. Per a les operacions pròpies que acaben amb un error.
     */
    /**
     * Cerca AJAX d'una relació amb 'ajax' => true (GET base/lookup?field=camp&q=text):
     * JSON {"results": [{"id": ..., "text": ...}]}. Només per a qui pot fer servir
     * el camp: al formulari d'alta (add), d'edició (edit) o als filtres (filters).
     * Aplica el 'where' de la relació i la limita a 'limit' resultats.
     */
    protected function lookupOperation(): ResponseInterface
    {
        $field = $this->request->getGet('field');
        $query = $this->request->getGet('q');
        $field = is_string($field) ? $field : '';
        $query = is_string($query) ? trim($query) : '';

        if ($this->isPost() || ! $this->isLookup($field) || ! $this->canUseLookup($field)) {
            $this->reportDenied('lookup');

            throw PageNotFoundException::forPageNotFound(lang('Kpcrudy.notAllowed'));
        }

        $relation = $this->lookupRelation($field);

        if ($relation === null || mb_strlen($query) < $relation['minChars']) {
            return service('response')->setJSON(['results' => []]);
        }

        $builder = $this->relationBuilder($field);
        $builder->groupStart();

        foreach ($relation['fields'] as $column) {
            $builder->orLike($column, $this->escapeLike($query), 'both', true, true);
        }

        $builder->groupEnd();

        // Camps N-N: es poden deixar fora els valors que ja s'han triat (exclude[]=id)
        $exclude = $this->request->getGet('exclude');

        if (is_array($exclude) && isset($this->relationsNN[$field])) {
            $exclude = array_values(array_filter(array_map(static fn ($id): string => is_scalar($id) ? (string) $id : '', $exclude), static fn (string $id): bool => $id !== ''));

            if ($exclude !== []) {
                $builder->whereNotIn($relation['pk'], array_slice($exclude, 0, 500));
            }
        }

        $results = [];

        foreach ($builder->limit($relation['limit'])->get()->getResultArray() as $row) {
            $results[] = ['id' => (string) $row['kp_value'], 'text' => $this->formatTemplate($relation['display'], $row)];
        }

        return service('response')->setJSON(['results' => $results]);
    }

    /**
     * Si un camp és una relació amb cerca AJAX: 1-N (setRelation(..., ['ajax' => true]))
     * o N-N (setRelationNN(..., ['ajax' => true]), des de la 1.4).
     */
    protected function isLookup(string $name): bool
    {
        return $this->lookupRelation($name) !== null;
    }

    /**
     * Si un camp és una relació N-N amb cerca AJAX.
     */
    protected function isLookupNN(string $name): bool
    {
        return isset($this->relationsNN[$name]) && $this->relationsNN[$name]['ajax'];
    }

    /**
     * La relació (1-N o N-N) d'un camp amb cerca AJAX, o null.
     *
     * @return array<string, mixed>|null
     */
    protected function lookupRelation(string $name): ?array
    {
        if (isset($this->relations[$name]) && $this->relations[$name]['ajax'] && isset($this->meta[$name])) {
            return $this->relations[$name];
        }

        return $this->isLookupNN($name) ? $this->relationsNN[$name] : null;
    }

    /**
     * Si l'usuari pot fer servir la cerca d'un camp: és al formulari que pot obrir o als filtres.
     */
    protected function canUseLookup(string $name): bool
    {
        if (in_array($name, $this->hidden, true)) {
            return false;
        }

        return (in_array($name, $this->addFieldList(), true) && $this->can('add'))
            || (in_array($name, $this->editFieldList(), true) && $this->can('edit'))
            || (in_array($name, $this->filterFieldList(), true) && $this->can('list') && $this->can('filters'));
    }

    /**
     * Consulta de la taula d'una relació (1-N o N-N) amb el seu 'where' i ordre.
     */
    protected function relationBuilder(string $name): BaseBuilder
    {
        $relation = $this->relations[$name] ?? $this->relationsNN[$name];
        $builder  = $this->db->table($relation['table'])->select($relation['pk'] . ' AS kp_value');

        foreach ($relation['fields'] as $column) {
            $builder->select($column);
        }

        if ($relation['where'] !== []) {
            $builder->where($relation['where']);
        }

        return $builder->orderBy($relation['order'] ?? $relation['fields'][0]);
    }

    /**
     * Text d'un valor d'una relació 1-N, o null si no existeix o queda fora del 'where'
     * de la relació (serveix també per validar els valors de les relacions AJAX).
     */
    protected function relationText(string $name, mixed $value): ?string
    {
        if ($value === null || $value === '' || ! is_scalar($value)) {
            return null;
        }

        $relation = $this->relations[$name] ?? $this->relationsNN[$name];
        $row      = $this->relationBuilder($name)->where($relation['pk'], (string) $value)->get(1)->getRowArray();

        return $row === null ? null : $this->formatTemplate($relation['display'], $row);
    }

    /**
     * Textos de diversos valors d'una relació, amb una sola consulta: [id => text], en
     * l'ordre de la relació. Els que no existeixen o queden fora del 'where' no hi són
     * (serveix també per validar els valors dels camps N-N amb cerca AJAX).
     *
     * @param list<mixed> $values
     *
     * @return array<string, string>
     */
    protected function relationTexts(string $name, array $values): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($value): string => is_scalar($value) ? (string) $value : '', $values),
            static fn (string $id): bool => $id !== '',
        )));

        if ($ids === []) {
            return [];
        }

        $relation = $this->relations[$name] ?? $this->relationsNN[$name];
        $texts    = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->relationBuilder($name)->whereIn($relation['pk'], $chunk)->get()->getResultArray() as $row) {
                $texts[(string) $row['kp_value']] = $this->formatTemplate($relation['display'], $row);
            }
        }

        return $texts;
    }

    /**
     * Dades del giny de cerca d'un camp AJAX (formulari o filtre). Amb $multiple (camps
     * N-N al formulari), 'items' són els valors triats amb el seu text.
     *
     * @return array{url: string, minChars: int, text: string, multiple: bool, items: list<array{id: string, text: string}>, max: int|null}
     */
    protected function lookupData(string $name, mixed $value, bool $multiple = false): array
    {
        $relation = $this->lookupRelation($name) ?? $this->relations[$name];
        $items    = [];

        if ($multiple) {
            foreach ($this->relationTexts($name, (array) $value) as $id => $text) {
                $items[] = ['id' => (string) $id, 'text' => $text];
            }
        }

        return [
            'url'      => $this->withQuery($this->url('lookup'), ['field' => $name]),
            'minChars' => $relation['minChars'],
            'text'     => $multiple || is_array($value) ? '' : (string) $this->relationText($name, $value),
            'multiple' => $multiple,
            'items'    => $items,
            'max'      => $multiple ? ($relation['max'] ?? null) : null,
        ];
    }

    public function backToList(string $type, string $text): ResponseInterface
    {
        return $this->redirectToList($type, $text);
    }

    /**
     * Mostra un HTML propi amb el mateix layout que les pàgines del CRUD (p. ex.
     * el resultat d'una operació pròpia que no és una redirecció):
     *
     *     return service('response')->setBody($crud->page($html, 'Report'));
     */
    public function page(string $html, string $title): string
    {
        $this->pageTitle = $title;

        return $this->wrap($html, $title);
    }

    // ------------------------------------------------------------------
    // Desar, esborrar i restaurar
    // ------------------------------------------------------------------

    /**
     * Valida i desa el formulari. Retorna una redirecció si tot ha anat bé
     * o [valors, errors, errorGeneral] per tornar a mostrar el formulari.
     *
     * @param list<string> $fields
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>, 2: string|null}|ResponseInterface
     */
    protected function save(string $mode, ?string $id, ?array $record, array $fields): array|ResponseInterface
    {
        $scope                                         = $this->scopeValues();
        [$input, $data, $nn, $files, $stored, $errors] = $this->readPosted($mode, $fields, $scope);

        // Els camps de l'abast (where) sempre tenen el valor de l'abast
        $data = array_merge($data, $scope);

        // Valors a mostrar si cal tornar a pintar el formulari (les dates, en la zona de desar:
        // el formulari les torna a convertir)
        $values = array_merge($record ?? [], $input, $stored);

        foreach (array_keys($files) as $name) {
            $values[$name] = $record[$name] ?? null;
        }

        $errors = $this->validatePosted($mode, $id, $record, $input, $data, $files, $errors);

        // Traduccions: es validen per idioma i es desen a la transacció
        $translatedFields         = array_values(array_filter($fields, fn (string $name): bool => $this->isTranslated($name) && $this->isEditable($name, $mode)));
        $this->postedTranslations = [];

        if ($translatedFields !== []) {
            $this->postedTranslations = $this->readPostedTranslations($translatedFields);
            $values['__tr']           = $this->postedTranslations;
            $errors += $this->validateTranslations($this->postedTranslations, $translatedFields);
        }

        if ($errors !== []) {
            return [$values, $errors, lang('Kpcrudy.validationErrors')];
        }

        // Algú altre l'ha canviat mentre s'editava: es diu, i en tornar a desar mana qui desa
        if ($record !== null && $this->changedMeanwhile($record, $fields)) {
            return [$values, [], lang('Kpcrudy.changedMeanwhile')];
        }

        // El registre, tal com quedaria, ha de continuar sent editable per l'usuari
        if ($mode === 'edit' && ! $this->can('edit', array_merge($record ?? [], $data))) {
            $this->reportDenied('edit', $record);

            return [$values, [], lang('Kpcrudy.notAllowed')];
        }

        // Hooks previs
        $hook = $mode === 'add'
            ? $this->callHook('beforeInsert', $data)
            : $this->callHook('beforeUpdate', $data, (string) $id, $record);

        if ($hook === false || is_string($hook)) {
            return [$values, [], is_string($hook) ? $hook : lang('Kpcrudy.cancelled')];
        }

        if (is_array($hook)) {
            $data = array_merge($hook, $scope);
        }

        $moved    = [];
        $obsolete = [];

        try {
            [$data, $rejected] = $this->storeFiles($files, $mode, $data, $record, $moved, $obsolete);

            if ($rejected !== []) {
                $this->deleteFiles($moved);

                return [$values, $rejected, lang('Kpcrudy.validationErrors')];
            }

            // Fals si la validació del model falla (no s'ha escrit res)
            if (! $this->transaction(fn (): bool => $this->writeRecord($mode, $id, $record, $data, $nn, $translatedFields))) {
                $this->deleteFiles($moved);

                return [$values, $this->model->errors(), lang('Kpcrudy.validationErrors')];
            }
        } catch (Throwable $e) {
            $this->deleteFiles($moved);

            return [$values, [], $this->errorMessage($e)];
        }

        $this->deleteFiles($obsolete);
        $this->callHook('afterCommit', $mode === 'add' ? 'insert' : 'update', (string) $id, $data, $record);
        $this->flash('success', lang($mode === 'add' ? 'Kpcrudy.created' : 'Kpcrudy.updated', [$this->subject]));

        return redirect()->to(match ($this->request->getPost('_kp_after')) {
            'continue' => $this->url('edit', $id),
            'new'      => $this->url('add'),
            default    => $this->backUrl(),
        });
    }

    /**
     * Valors enviats amb el formulari.
     *
     * @param list<string>         $fields
     * @param array<string, mixed> $scope
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, list<string>>, 3: array<string, mixed>, 4: array<string, mixed>, 5: array<string, string>}
     *                                                                                                                                                                          [el que ha escrit l'usuari, el que es desa, relacions N-N, fitxers, dates en la zona de desar, errors]
     */
    protected function readPosted(string $mode, array $fields, array $scope): array
    {
        $input = $data = $nn = $files = $stored = $errors = [];

        foreach ($fields as $name) {
            if (! $this->isEditable($name, $mode) || array_key_exists($name, $scope) || $this->isTranslated($name)) {
                continue;
            }

            $type    = $this->typeOf($name);
            $options = $this->types[$name]['options'] ?? [];

            if ($type === 'relation_nn') {
                [$input[$name], $error] = $this->readPostedNN($name);
                $nn[$name]              = $input[$name];
                $errors += $error === null ? [] : [$name => $error];
            } elseif ($type === 'multiselect') {
                $posted       = array_map('strval', array_filter((array) $this->request->getPost($name), 'is_scalar'));
                $valid        = array_map('strval', array_keys($this->optionsFor($name)));
                $input[$name] = array_values(array_intersect(array_unique($posted), $valid));
                $data[$name]  = $this->encodeMulti($name, $input[$name]);
            } elseif ($type === 'upload' || $type === 'image') {
                $files[$name] = $this->request->getFile($name);
            } elseif ($type === 'boolean') {
                $input[$name] = $data[$name] = $this->request->getPost($name) ? 1 : 0;
            } elseif ($type === 'hidden' && array_key_exists('value', $options)) {
                $data[$name] = $options['value'];
            } else {
                $value = $this->request->getPost($name);
                $value = is_array($value) ? implode(',', array_filter($value, 'is_scalar')) : (string) ($value ?? '');

                if ($type === 'datetime' && $value !== '') {
                    $value = str_replace('T', ' ', $value);
                    $value .= strlen($value) === 16 ? ':00' : '';
                }

                $input[$name] = $value;

                if ($type === 'datetime' && $value !== '') {
                    // Es valida el que ha escrit l'usuari, però es desa en la zona de desar
                    $data[$name] = $stored[$name] = $this->toStorageTime($name, $value);
                } elseif ($type !== 'password') {
                    $data[$name] = ($value === '' && $this->isNullable($name)) ? null : $value;
                } elseif ($value !== '') {
                    $data[$name] = ($options['hash'] ?? true) ? password_hash($value, PASSWORD_DEFAULT) : $value;
                }
            }
        }

        return [$input, $data, $nn, $files, $stored, $errors];
    }

    /**
     * Valors triats d'una relació N-N.
     *
     * @return array{0: list<string>, 1: string|null} [valors, error]
     */
    protected function readPostedNN(string $name): array
    {
        $posted = array_unique(array_map(static fn ($value): string => is_scalar($value) ? (string) $value : '', (array) $this->request->getPost($name)));
        $posted = array_values(array_filter($posted, static fn (string $value): bool => $value !== ''));
        $error  = null;

        if ($this->isLookupNN($name)) {
            // Cerca AJAX: no es carrega la taula sencera; un valor que no existeix o
            // queda fora del 'where' és un error del camp (no es descarta en silenci)
            $valid = array_map('strval', array_keys($this->relationTexts($name, $posted)));
            $error = array_diff($posted, $valid) !== [] ? lang('Kpcrudy.invalidOption', [$this->label($name)]) : null;
        } else {
            $valid = array_map('strval', array_keys($this->optionsFor($name)));
        }

        $values = array_values(array_intersect($posted, $valid));
        $max    = $this->relationsNN[$name]['max'] ?? null;

        return [$values, $max !== null && count($values) > $max ? lang('Kpcrudy.tooManyValues', [$this->label($name), $max]) : $error];
    }

    /**
     * Errors dels camps del formulari: regles, opcions, arbre i fitxers.
     *
     * @param array<string, mixed>|null $record
     * @param array<string, mixed>      $input
     * @param array<string, mixed>      $data
     * @param array<string, mixed>      $files
     * @param array<string, string>     $known errors que ja s'han trobat
     *
     * @return array<string, string>
     */
    protected function validatePosted(string $mode, ?string $id, ?array $record, array $input, array $data, array $files, array $known): array
    {
        $errors     = [];
        $validation = service('validation', null, false);
        $rules      = [];

        foreach (array_keys($input) as $name) {
            $fieldRules = $this->fieldRules($name, $mode, $id);

            if ($fieldRules !== []) {
                $rules[$name] = ['label' => $this->label($name), 'rules' => $fieldRules];
            }
        }

        if ($rules !== [] && ! $validation->setRules($rules)->run($input)) {
            $errors = $validation->getErrors();
        }

        $errors += $known;

        foreach ($input as $name => $value) {
            $type = $this->typeOf($name);

            if (! isset($errors[$name]) && in_array($type, ['relation', 'enum', 'select'], true) && $value !== '' && $value !== null
                && ($this->isLookup($name) ? $this->relationText($name, $value) === null : ! array_key_exists((string) $value, $this->optionsFor($name)))) {
                $errors[$name] = lang('Kpcrudy.invalidOption', [$this->label($name)]);
            }
        }

        // Arbre: el pare no pot ser el mateix registre ni un dels seus descendents
        if ($this->tree !== null && $mode === 'edit' && $id !== null && array_key_exists($this->tree['parent'], $data)
            && ! isset($errors[$this->tree['parent']]) && $this->treeCycle((string) $id, $data[$this->tree['parent']])) {
            $errors[$this->tree['parent']] = lang('Kpcrudy.treeCycle', [$this->label($this->tree['parent'])]);
        }

        foreach ($files as $name => $file) {
            $error = $this->checkUpload($name, $file, $mode, $record);

            if ($error !== null) {
                $errors[$name] = $error;
            }
        }

        return $errors;
    }

    /**
     * Desa els fitxers enviats. $moved i $obsolete (els nous i els que se substitueixen) s'omplen a
     * mesura que es fan, perquè qui crida els pugui desfer si alguna cosa falla.
     *
     * @param array<string, mixed>                              $files
     * @param array<string, mixed>                              $data
     * @param array<string, mixed>|null                         $record
     * @param list<array{0: string, 1: string}|string>          $moved
     * @param list<array{0: string, 1: string}|string|null> $obsolete
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>} [dades, fitxers refusats pel gestor]
     */
    protected function storeFiles(array $files, string $mode, array $data, ?array $record, array &$moved, array &$obsolete): array
    {
        foreach ($files as $name => $file) {
            $dir     = $this->uploadDir($name);
            $handler = $this->uploadHandler($name);

            if ($file !== null && $file->isValid() && ! $file->hasMoved()) {
                if ($handler !== null) {
                    // Un gestor propi decideix on va el fitxer i què es desa a la columna
                    try {
                        $data[$name] = $handler->store($file, $name, $this->uploadContext($name, $mode, $data, $record));
                    } catch (UploadRejectedException $e) {
                        return [$data, [$name => $e->getMessage()]];
                    }

                    $moved[] = [$name, $data[$name]];
                } else {
                    // El camp desa la ruta relativa al directori base: "subcarpeta/nom.ext"
                    $relative = ltrim($this->uploadSubdir($name, $data, $record) . '/' . $file->getRandomName(), '/');
                    $file->move(dirname($dir . '/' . $relative), basename($relative));
                    $moved[]     = $dir . DIRECTORY_SEPARATOR . $relative;
                    $data[$name] = $relative;
                }
            } elseif ($this->request->getPost($name . '__remove')) {
                $data[$name] = null;
            } else {
                continue;
            }

            if (! empty($record[$name])) {
                $obsolete[] = $handler !== null ? [$name, (string) $record[$name]] : $this->uploadFilePath($name, (string) $record[$name]);
            }
        }

        return [$data, []];
    }

    /**
     * Escriu el registre, les relacions N-N i les traduccions, i executa els hooks afterInsert o
     * afterUpdate i afterWrite, tot dins de la transacció. Fals si la validació del model falla.
     *
     * @param array<string, mixed>|null   $record
     * @param array<string, mixed>        $data
     * @param array<string, list<string>> $nn
     * @param list<string>                $translatedFields
     */
    protected function writeRecord(string $mode, ?string &$id, ?array $record, array $data, array $nn, array $translatedFields): bool
    {
        if ($mode === 'add') {
            $result = $this->model->insert($data, true);

            if ($result === false) {
                return false;
            }

            $id = (string) (is_int($result) && $result > 0 ? $result : ($data[$this->primaryKey] ?? $this->db->insertID()));
        } elseif ($data !== [] && ! $this->model->update($id, $this->withKeyForRules($data, (string) $id))) {
            return false;
        }

        $this->syncNN((string) $id, $nn);

        if ($translatedFields !== []) {
            $this->syncTranslations((string) $id, $this->postedTranslations, $translatedFields);
        }

        $this->assertInScope((string) $id);

        if ($mode === 'add') {
            $this->callHook('afterInsert', (string) $id, $data);
        } else {
            $this->callHook('afterUpdate', (string) $id, $data, $record);
        }

        return true;
    }

    /**
     * Resum dels valors del registre que mostra el formulari d'edició (camp ocult _kp_record), amb
     * una clau de la sessió: d'un valor que el formulari mostra tapat no se'n pot endevinar res.
     *
     * @param array<string, mixed> $record
     * @param list<string>         $fields
     */
    protected function recordVersion(array $record, array $fields): string
    {
        $shown = [];

        foreach ($fields as $name) {
            if (array_key_exists($name, $record) && $this->typeOf($name) !== 'password') {
                $shown[$name] = $record[$name] === null ? null : (string) $record[$name];
            }
        }

        ksort($shown);
        $key = session()->get('_kpcrudy_version_key');

        if (! is_string($key)) {
            $key = bin2hex(random_bytes(32));
            session()->set('_kpcrudy_version_key', $key);
        }

        return substr(hash_hmac('sha256', (string) json_encode($shown, JSON_PARTIAL_OUTPUT_ON_ERROR), $key), 0, 32);
    }

    /**
     * El registre ha canviat des que es va obrir el formulari. Una plantilla sense el camp
     * _kp_record no ho comprova.
     *
     * @param array<string, mixed> $record
     * @param list<string>         $fields
     */
    protected function changedMeanwhile(array $record, array $fields): bool
    {
        $version = $this->request->getPost('_kp_record');

        return $this->config->detectChanges && is_string($version) && $version !== '' && ! hash_equals($this->recordVersion($record, $fields), $version);
    }

    /**
     * Si el model té una regla per a la clau primària (necessària per fer
     * servir {id} a les seves regles), hi afegeix l'identificador.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    protected function withKeyForRules(array $data, string $id): array
    {
        $rules = $this->model->getValidationRules();

        return isset($rules[$this->primaryKey]) ? $data + [$this->primaryKey => $id] : $data;
    }

    /**
     * Executa $work dins d'una transacció. Qualsevol error de base de dades
     * llança una excepció i desfà els canvis.
     */
    protected function transaction(Closure $work): mixed
    {
        $this->db->transException(true);
        $this->db->transBegin();

        try {
            $result = $work();

            if ($this->db->transStatus() === false) {
                throw new RuntimeException($this->db->error()['message'] ?? lang('Kpcrudy.saveError'));
            }

            $this->db->transCommit();

            return $result;
        } catch (Throwable $e) {
            while ($this->db->transDepth > 0) {
                $this->db->transRollback();
            }

            // Sense això, CodeIgniter desfaria en silenci les transaccions següents de la petició
            $this->db->resetTransStatus();

            throw $e;
        } finally {
            $this->db->transException(false);
        }
    }

    /**
     * @param array<string, mixed> $record
     */
    protected function deleteRecord(string $id, array $record, bool $purge): string|true
    {
        $hard = $purge || ! $this->softDeletes;
        $hook = $this->callHook('beforeDelete', $id, $record, $hard);

        if ($hook === false || is_string($hook)) {
            return is_string($hook) ? $hook : lang('Kpcrudy.cancelled');
        }

        // Una transacció per registre, amb el hook afterDelete a dins: si falla, el
        // registre es queda com estava. Els fitxers s'esborren després de confirmar-la.
        try {
            $this->transaction(function () use ($id, $record, $hard): void {
                if ($hard) {
                    foreach ($this->relationsNN as $relation) {
                        $this->db->table($relation['junction'])->where($relation['thisKey'], $id)->delete();
                    }

                    if ($this->translations !== null) {
                        $this->db->table($this->translations['table'])->where($this->translations['fk'], $id)->delete();
                    }
                }

                if ($this->model->delete($id, $hard) === false) {
                    throw new RuntimeException(lang('Kpcrudy.saveError'));
                }

                $this->callHook('afterDelete', $id, $record, $hard);
            });
        } catch (Throwable $e) {
            return $this->errorMessage($e);
        }

        $this->callHook('afterCommit', 'delete', $id, [], $record);

        if ($hard) {
            foreach (array_keys($this->types) as $name) {
                if ($this->isUpload($name) && ! empty($record[$name]) && ($this->types[$name]['options']['deleteFiles'] ?? true)) {
                    $this->deleteFiles([$this->uploadHandler($name) !== null ? [$name, (string) $record[$name]] : $this->uploadFilePath($name, (string) $record[$name])]);
                }
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $record
     */
    protected function restoreRecord(string $id, array $record): string|true
    {
        try {
            $this->transaction(function () use ($id, $record): void {
                $this->db->table($this->table)
                    ->where($this->primaryKey, $id)
                    ->update([$this->deletedField => null]);

                $this->callHook('afterRestore', $id, $record);
            });
        } catch (Throwable $e) {
            return $this->errorMessage($e);
        }

        $this->callHook('afterCommit', 'restore', $id, [], $record);

        return true;
    }

    /**
     * @param array<string, list<string>> $values
     */
    protected function syncNN(string $id, array $values): void
    {
        foreach ($values as $name => $ids) {
            $relation = $this->relationsNN[$name];
            $junction = $this->db->table($relation['junction']);
            // Amb cerca AJAX no es carrega la taula sencera: les opcions que l'usuari podia
            // triar són, d'entre les ja vinculades i les enviades, les que compleixen el 'where'
            $allowed = $relation['ajax']
                ? array_map('strval', array_keys($this->relationTexts($name, array_merge($this->selectedNN($id, $name), $ids))))
                : array_map('strval', array_keys($this->optionsFor($name)));

            // Només es reescriuen els vincles que l'usuari podia triar: els que
            // queden fora de les opcions (p. ex. per un 'where' de la relació) es mantenen
            if ($allowed !== []) {
                $junction->where($relation['thisKey'], $id)->whereIn($relation['otherKey'], $allowed)->delete();
            }

            $ids = array_values(array_intersect($ids, $allowed));

            if ($ids !== []) {
                $junction->insertBatch(array_map(
                    static fn (string $other): array => [$relation['thisKey'] => $id, $relation['otherKey'] => $other],
                    $ids,
                ));
            }
        }
    }

    protected function callHook(string $name, mixed ...$args): mixed
    {
        $result = isset($this->hooks[$name]) ? ($this->hooks[$name])(...$args) : null;

        // afterWrite: un sol punt per a totes les escriptures
        if (isset($this->hooks['afterWrite'])) {
            $write = match ($name) {
                'afterInsert'  => ['insert', (string) $args[0], (array) $args[1], null],
                'afterUpdate'  => ['update', (string) $args[0], (array) $args[1], $args[2] ?? null],
                'afterDelete'  => ['delete', (string) $args[0], [], $args[1] ?? null],
                'afterRestore' => ['restore', (string) $args[0], [], $args[1] ?? null],
                default        => null,
            };

            if ($write !== null) {
                ($this->hooks['afterWrite'])(...$write);
            }
        }

        return $result;
    }

    protected function errorMessage(Throwable $e): string
    {
        log_message('error', '[kpcrudy] {resource}: {class}: {message} in {file}:{line}', [
            'resource' => $this->getResource(), 'class' => $e::class, 'message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine(),
        ]);

        // Config\Kpcrudy::$errorDetails: null = el text de l'excepció només fora de producció
        $details = $this->config->errorDetails ?? ENVIRONMENT !== 'production';

        return $details ? lang('Kpcrudy.saveError') . ' ' . $e->getMessage() : lang('Kpcrudy.saveError');
    }

    // ------------------------------------------------------------------
    // Fitxers
    // ------------------------------------------------------------------

    protected function isUpload(string $name): bool
    {
        return in_array($this->typeOf($name), ['upload', 'image'], true);
    }

    /**
     * @param list<string> $fields
     */
    protected function hasUploads(array $fields): bool
    {
        foreach ($fields as $name) {
            if ($this->isUpload($name)) {
                return true;
            }
        }

        return false;
    }

    protected function uploadDir(string $name): string
    {
        $path = $this->types[$name]['options']['path'] ?? $this->config->uploadPath . DIRECTORY_SEPARATOR . $this->table;

        return rtrim($path, '/\\');
    }

    protected function uploadUrl(string $name, string $file, string $operation = 'show'): ?string
    {
        $handler = $this->uploadHandler($name);

        if ($handler !== null) {
            return $handler->url($file, $name, $this->uploadContext($name, $operation, [], null));
        }

        $url = $this->types[$name]['options']['url'] ?? base_url(trim($this->config->uploadUrl, '/') . '/' . $this->table);

        return rtrim($url, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $file)));
    }

    /**
     * Subcarpeta on es desa un fitxer nou, segons l'opció 'subdir' del camp:
     * un string (pot contenir {camp}) o fn (array $data, ?array $record): string.
     * Només s'admeten lletres, números, guions i barres; mai "..".
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $record
     */
    protected function uploadSubdir(string $name, array $data, ?array $record): string
    {
        $subdir = $this->types[$name]['options']['subdir'] ?? '';

        if ($subdir instanceof Closure) {
            $subdir = (string) $subdir($data, $record);
        } else {
            $values = array_merge($record ?? [], $data);
            $subdir = preg_replace_callback('/\{(\w+)\}/', static fn (array $m): string => (string) ($values[$m[1]] ?? ''), (string) $subdir);
        }

        $segments = array_filter(
            explode('/', str_replace('\\', '/', $subdir)),
            static fn (string $segment): bool => $segment !== '' && $segment !== '.' && $segment !== '..',
        );

        return implode('/', array_map(static fn (string $segment): string => preg_replace('/[^A-Za-z0-9_-]/', '-', $segment), $segments));
    }

    /**
     * @param array<string, mixed>|null $record
     */
    protected function checkUpload(string $name, ?UploadedFile $file, string $mode, ?array $record): ?string
    {
        $options  = $this->types[$name]['options'] ?? [];
        $required = in_array('required', $this->fieldRules($name, $mode, null), true);
        $label    = $this->label($name);

        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
            $current = $record[$name] ?? null;
            $removed = (bool) $this->request->getPost($name . '__remove');

            return ($required && ($current === null || $current === '' || $removed))
                ? lang('Kpcrudy.uploadRequired', [$label])
                : null;
        }

        if (! $file->isValid()) {
            return $file->getErrorString();
        }

        $isImage = $this->typeOf($name) === 'image';
        $allowed = $options['allowed'] ?? ($isImage ? $this->config->imageAllowed : $this->config->uploadAllowed);
        $allowed = array_map('strtolower', is_array($allowed) ? $allowed : explode(',', $allowed));
        $ext     = strtolower((string) ($file->guessExtension() ?: $file->getClientExtension()));

        if (! in_array($ext, $allowed, true) || ! in_array(strtolower($file->getClientExtension()), $allowed, true)) {
            return lang('Kpcrudy.uploadType', [$label, implode(', ', $allowed)]);
        }

        if ($isImage && ! str_starts_with((string) $file->getMimeType(), 'image/')) {
            return lang('Kpcrudy.uploadType', [$label, implode(', ', $allowed)]);
        }

        $maxSize = (int) ($options['maxSize'] ?? $this->config->uploadMaxSize);

        if (($file->getSize() / 1024) > $maxSize) {
            return lang('Kpcrudy.uploadSize', [$label, $maxSize]);
        }

        return null;
    }

    /**
     * Ruta absoluta d'un fitxer desat en un camp, o null si no existeix o
     * queda fora del directori del camp (p. ex. un valor amb "../").
     */
    protected function uploadFilePath(string $name, string $relative): ?string
    {
        $dir  = realpath($this->uploadDir($name));
        $path = realpath($this->uploadDir($name) . DIRECTORY_SEPARATOR . $relative);

        if ($dir === false || $path === false || ! str_starts_with($path, $dir . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $path;
    }

    /**
     * Esborra fitxers: rutes absolutes (sense gestor) o parells [camp, valor desat]
     * que esborra l'UploadHandler del camp.
     *
     * @param list<string|array{0: string, 1: string}|null> $files
     */
    protected function deleteFiles(array $files): void
    {
        foreach ($files as $file) {
            if (is_array($file)) {
                [$name, $stored] = $file;
                $this->uploadHandler($name)?->delete($stored, $name, $this->uploadContext($name, 'delete', [], null));

                continue;
            }

            if ($file !== null && is_file($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * Gestor dels fitxers d'un camp: l'opció 'handler' del camp o Config::$uploadHandler.
     */
    protected function uploadHandler(string $name): ?UploadHandler
    {
        $handler = $this->types[$name]['options']['handler'] ?? $this->config->uploadHandler;

        if ($handler === null || $handler === '') {
            return null;
        }

        if (is_string($handler)) {
            $handler = new $handler();
            // Una sola instància per camp i CRUD
            if (isset($this->types[$name])) {
                $this->types[$name]['options']['handler'] = $handler;
            }
        }

        if (! $handler instanceof UploadHandler) {
            throw new RuntimeException(lang('Kpcrudy.exceptions.invalidUploadHandler', [$name]));
        }

        return $handler;
    }

    /**
     * Context que reben els mètodes de l'UploadHandler.
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $record
     *
     * @return array<string, mixed>
     */
    protected function uploadContext(string $name, string $operation, array $data, ?array $record): array
    {
        $options = $this->types[$name]['options'] ?? [];
        unset($options['handler']);

        return [
            'crud'      => $this,
            'resource'  => $this->getResource(),
            'table'     => $this->table,
            'field'     => $name,
            'type'      => $this->typeOf($name),
            'options'   => $options,
            'operation' => $operation,
            'data'      => $data,
            'record'    => $record,
        ];
    }

    // ------------------------------------------------------------------
    // Consultes
    // ------------------------------------------------------------------

    /**
     * Consulta base amb l'abast del CRUD. $trash: false = actius,
     * true = a la paperera, null = tots.
     */
    protected function baseBuilder(?bool $trash): BaseBuilder
    {
        $table   = $this->table;
        $builder = $this->db->table($table);

        foreach ($this->where as $key => $value) {
            if (is_int($key)) {
                $builder->where($value);

                continue;
            }

            // Es qualifica amb la taula ("camp >=" => "taula.camp >=") per evitar ambigüitats amb els JOIN
            $key = trim($key);
            $builder->where(preg_match('/^(\w+)/', $key, $m) && isset($this->meta[$m[1]]) && ! str_contains($key, '.') ? "{$table}.{$key}" : $key, $value);
        }

        // Condicions pròpies (where(Closure)): entre parèntesis, perquè un OR no n'escapi.
        // Una closure que no afegeix res no deixa un grup buit "()" (SQL no vàlid).
        $conditions = static fn (BaseBuilder $builder): int => (fn (): int => count($this->QBWhere))->call($builder);

        foreach ($this->whereCallbacks as $callback) {
            $before = $conditions($builder);
            $builder->groupStart();
            $callback($builder, $this);

            if ($conditions($builder) === $before + 1) {
                (function (): void {
                    array_pop($this->QBWhere);
                    $this->QBWhereGroupStarted = false;
                    $this->QBWhereGroupCount--;
                })->call($builder);

                continue;
            }

            $builder->groupEnd();
        }

        if ($this->softDeletes && $trash !== null) {
            if ($trash) {
                $builder->where("{$table}.{$this->deletedField} IS NOT NULL");
            } else {
                $builder->where("{$table}.{$this->deletedField}", null);
            }
        }

        return $builder;
    }

    /**
     * Condicions d'igualtat simples de where() (camp => valor): els registres
     * nous o editats les han de complir, així que es desen sempre amb aquest valor.
     *
     * @return array<string, mixed>
     */
    protected function scopeValues(): array
    {
        $values = [];

        foreach ($this->where as $key => $value) {
            if (is_int($key) || ! (is_scalar($value) || $value === null)
                || ! preg_match('/^(?:(\w+)\.)?(\w+)$/', trim($key), $m)
                || ($m[1] !== '' && $m[1] !== $this->table)
                || ! isset($this->meta[$m[2]])) {
                continue;
            }

            $values[$m[2]] = $value;
        }

        return $values;
    }

    /**
     * Comprova que un registre acabat de desar continua dins l'abast del
     * CRUD; si no, llança una excepció perquè es desfaci la transacció.
     */
    protected function assertInScope(string $id): void
    {
        if ($this->where === [] && $this->whereCallbacks === []) {
            return;
        }

        if ($this->baseBuilder(false)->where("{$this->table}.{$this->primaryKey}", $id)->countAllResults() === 0) {
            throw new RuntimeException(lang('Kpcrudy.notAllowed'));
        }
    }

    /**
     * Consulta amb els camps de les relacions 1-N afegits.
     */
    protected function selectBuilder(?bool $trash): BaseBuilder
    {
        $builder = $this->baseBuilder($trash);
        $builder->select("{$this->table}.*");

        foreach ($this->relations as $field => $relation) {
            if (! isset($this->meta[$field])) {
                continue;
            }

            $alias = 'kr_' . $field;
            $builder->join(
                "{$relation['table']} {$alias}",
                "{$alias}.{$relation['pk']} = {$this->table}.{$field}",
                'left',
            );

            foreach ($relation['fields'] as $relatedField) {
                $builder->select("{$alias}.{$relatedField} AS {$alias}__{$relatedField}");
            }
        }

        // Traduccions de l'idioma del llistat (alias kt) i dels idiomes de reserva (kt1, kt2...)
        if ($this->translations !== null) {
            $tr      = $this->translations;
            $aliases = $this->translationAliases();

            foreach ($this->localeChain() as $i => $locale) {
                $alias = $aliases[$i];
                $builder->join(
                    "{$tr['table']} {$alias}",
                    "{$alias}.{$tr['fk']} = {$this->table}.{$this->primaryKey} AND {$alias}.{$tr['locale']} = " . $this->db->escape($locale),
                    'left',
                );
            }

            foreach ($tr['fields'] as $field) {
                count($aliases) === 1
                    ? $builder->select("kt.{$field} AS kt__{$field}")
                    : $builder->select($this->translatedExpression($field) . " AS kt__{$field}", false);
            }
        }

        return $builder;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function findRecord(string $id, bool $trash = false): ?array
    {
        if (! $this->isValidId($id)) {
            return null;
        }

        return $this->baseBuilder($trash)
            ->where("{$this->table}.{$this->primaryKey}", $id)
            ->get()
            ->getRowArray();
    }

    /**
     * Registres de l'abast amb una consulta cada 500: id => registre.
     *
     * @param list<string> $ids
     *
     * @return array<array-key, array<string, mixed>>
     */
    protected function findRecords(array $ids, bool $trash = false): array
    {
        $found = [];

        foreach (array_chunk(array_filter($ids, $this->isValidId(...)), 500) as $chunk) {
            $found += array_column($this->baseBuilder($trash)->whereIn("{$this->table}.{$this->primaryKey}", $chunk)->get()->getResultArray(), null, $this->primaryKey);
        }

        return $found;
    }

    /**
     * Registre amb les relacions resoltes, per mostrar-lo.
     *
     * @return array<string, mixed>|null
     */
    protected function findDisplayRecord(string $id): ?array
    {
        if (! $this->isValidId($id)) {
            return null;
        }

        $row = $this->selectBuilder(false)
            ->where("{$this->table}.{$this->primaryKey}", $id)
            ->get()
            ->getRowArray();

        return $row === null ? null : $this->attachTranslations($this->attachNN([$row]))[0];
    }

    /**
     * Filtra els identificadors rebuts i deixa només els que existeixen
     * dins l'abast del CRUD.
     *
     * @param array<mixed> $ids
     *
     * @return list<string>
     */
    protected function scopedIds(array $ids, bool $trash): array
    {
        // Els identificadors arriben del formulari tal com es mostren (emmascarats o no)
        $ids = array_map(fn ($id) => is_scalar($id) ? ($this->decodeId((string) $id) ?? '') : '', $ids);

        $ids = array_values(array_unique(array_filter(
            array_map('strval', array_filter($ids, 'is_scalar')),
            fn (string $id): bool => $id !== '' && $this->isValidId($id),
        )));

        if ($ids === []) {
            return [];
        }

        $rows = $this->baseBuilder($trash)
            ->select("{$this->table}.{$this->primaryKey} AS kp_id")
            ->whereIn("{$this->table}.{$this->primaryKey}", $ids)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): string => (string) $row['kp_id'], $rows);
    }

    /**
     * @param array<string, mixed> $state
     */
    protected function applySearchAndFilters(BaseBuilder $builder, array $state): void
    {
        $table = $this->table;

        if ($state['q'] !== '' && $this->can('search')) {
            $targets = [];

            foreach ($this->searchFieldList() as $name) {
                if (isset($this->relations[$name])) {
                    foreach ($this->relations[$name]['fields'] as $relatedField) {
                        $targets[] = "kr_{$name}.{$relatedField}";
                    }
                } elseif ($this->isTranslated($name)) {
                    $targets[] = ['translated' => $name];
                } elseif (isset($this->meta[$name])) {
                    $targets[] = "{$table}.{$name}";
                }
            }

            if ($targets !== [] || $this->searchCallbacks !== []) {
                $builder->groupStart();

                foreach ($targets as $target) {
                    is_array($target)
                        ? $this->likeTranslated($builder, $target['translated'], $this->escapeLike($state['q']), true)
                        : $builder->orLike($target, $this->escapeLike($state['q']), 'both', true);
                }

                // Condicions pròpies (searchCallback()): dins el mateix grup OR
                foreach ($this->searchCallbacks as $callback) {
                    $callback($builder, $state['q'], $this);
                }

                $builder->groupEnd();
            }
        }

        if (! $this->can('filters')) {
            return;
        }

        foreach ($state['f'] as $name => $value) {
            if (isset($this->customFilters[$name])) {
                $filter = $this->customFilters[$name];

                if (! is_scalar($value) || trim((string) $value) === '') {
                    continue;
                }

                $value = trim((string) $value);

                // Els desplegables propis només admeten les seves opcions (validades a readState())
                if ($filter['type'] === 'select' && ! array_key_exists($value, $this->customFilterOptions($name))) {
                    continue;
                }

                $filter['apply']($builder, $value, $this);

                continue;
            }

            $kind   = $this->filterKind($name);
            $column = $this->isTranslated($name) ? "kt.{$name}" : "{$table}.{$name}";

            if ($kind === 'range') {
                if (! is_array($value)) {
                    continue;
                }

                $from = is_scalar($value['from'] ?? null) ? trim((string) $value['from']) : '';
                $to   = is_scalar($value['to'] ?? null) ? trim((string) $value['to']) : '';

                // Valors que no són números o dates fallarien en alguns motors de base de dades
                $type  = $this->typeOf($name);
                $valid = static fn (string $v): bool => in_array($type, ['number', 'decimal'], true) ? is_numeric($v) : (bool) preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $v);
                $from  = $valid($from) ? $from : '';
                $to    = $valid($to) ? $to : '';

                if ($type === 'datetime') {
                    // Els límits s'escriuen en la zona de visualització (un dia sencer si només hi ha data)
                    $from = $from === '' ? '' : $this->toStorageTime($name, strlen($from) === 10 ? $from . ' 00:00:00' : $from);
                    $to   = $to === '' ? '' : $this->toStorageTime($name, strlen($to) === 10 ? $to . ' 23:59:59' : $to);
                }

                if ($from !== '') {
                    $builder->where("{$column} >=", $from);
                }

                if ($to !== '') {
                    $builder->where("{$column} <=", $to);
                }

                continue;
            }

            if (is_array($value) || $value === null || $value === '') {
                continue;
            }

            // Els desplegables només admeten les seves opcions (les relacions AJAX ja s'han validat a readState())
            if ($kind === 'select' && ! $this->isLookup($name) && ! isset($this->checkedFilters[$name]) && ! array_key_exists((string) $value, $this->optionsFor($name))) {
                continue;
            }

            if (isset($this->relationsNN[$name])) {
                $relation = $this->relationsNN[$name];
                $builder->whereIn(
                    "{$table}.{$this->primaryKey}",
                    static fn (BaseBuilder $sub): BaseBuilder => $sub->select($relation['thisKey'])
                        ->from($relation['junction'])
                        ->where($relation['otherKey'], $value),
                );
            } elseif ($this->typeOf($name) === 'multiselect') {
                $this->whereMultiContains($builder, $name, $column, (string) $value);
            } elseif ($kind === 'select') {
                $builder->where($column, $value);
            } elseif ($this->isTranslated($name)) {
                $this->likeTranslated($builder, $name, $this->escapeLike((string) $value), false);
            } else {
                $builder->like($column, $this->escapeLike((string) $value), 'both', true);
            }
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    protected function applyOrder(BaseBuilder $builder, array $state): void
    {
        [$sort, $dir] = $state['sort'] !== ''
            ? [$state['sort'], $state['dir']]
            : ($this->defaultOrder ?? [$this->primaryKey, 'asc']);

        if (isset($this->relations[$sort])) {
            $builder->orderBy("kr_{$sort}.{$this->relations[$sort]['fields'][0]}", $dir);
        } elseif ($this->isTranslated($sort)) {
            $builder->orderBy($this->translatedExpression($sort), $dir, false);
        } elseif (isset($this->meta[$sort])) {
            $builder->orderBy("{$this->table}.{$sort}", $dir);
        }

        if ($sort !== $this->primaryKey) {
            $builder->orderBy("{$this->table}.{$this->primaryKey}", 'asc');
        }
    }

    /**
     * Afegeix a cada fila els valors de les relacions N-N a $row['__nn'][nom].
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    protected function attachNN(array $rows): array
    {
        if ($rows === [] || $this->relationsNN === []) {
            return $rows;
        }

        $ids = array_map(fn (array $row): string => (string) $row[$this->primaryKey], $rows);

        foreach ($this->relationsNN as $name => $relation) {
            $builder = $this->db->table("{$relation['junction']} j")
                ->select("j.{$relation['thisKey']} AS kp_owner")
                ->join("{$relation['table']} o", "o.{$relation['pk']} = j.{$relation['otherKey']}")
                ->whereIn("j.{$relation['thisKey']}", $ids)
                ->orderBy("o.{$relation['fields'][0]}");

            foreach ($relation['fields'] as $field) {
                $builder->select("o.{$field} AS kp_f_{$field}");
            }

            $map = [];

            foreach ($builder->get()->getResultArray() as $result) {
                $values = [];

                foreach ($relation['fields'] as $field) {
                    $values[$field] = $result['kp_f_' . $field];
                }

                $map[(string) $result['kp_owner']][] = $this->formatTemplate($relation['display'], $values);
            }

            foreach ($rows as $i => $row) {
                $rows[$i]['__nn'][$name] = $map[(string) $row[$this->primaryKey]] ?? [];
            }
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    protected function selectedNN(string $id, string $name): array
    {
        $relation = $this->relationsNN[$name];

        $rows = $this->db->table($relation['junction'])
            ->select($relation['otherKey'])
            ->where($relation['thisKey'], $id)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): string => (string) $row[$relation['otherKey']], $rows);
    }

    /**
     * Opcions d'un camp de tipus desplegable: valor => etiqueta.
     *
     * @return array<string, string>
     */
    protected function optionsFor(string $name): array
    {
        if (isset($this->optionsCache[$name])) {
            return $this->optionsCache[$name];
        }

        $type     = $this->typeOf($name);
        $relation = $this->relations[$name] ?? $this->relationsNN[$name] ?? null;
        $options  = [];

        if ($relation !== null && in_array($type, ['relation', 'relation_nn'], true)) {
            $builder = $this->db->table($relation['table'])->select($relation['pk'] . ' AS kp_value');

            foreach ($relation['fields'] as $field) {
                $builder->select($field);
            }

            if ($relation['where'] !== []) {
                $builder->where($relation['where']);
            }

            $builder->orderBy($relation['order'] ?? $relation['fields'][0]);

            foreach ($builder->get()->getResultArray() as $row) {
                $options[(string) $row['kp_value']] = $this->formatTemplate($relation['display'], $row);
            }

            if (ENVIRONMENT === 'development' && count($options) > 1000) {
                log_message('warning', '[kpcrudy] The field "{field}" loads {count} options in every form and filter: use the \'ajax\' option of its relation.', ['field' => $name, 'count' => count($options)]);
            }

            // Arbre: el camp pare a la mateixa taula mostra les opcions en ordre d'arbre
            if ($this->tree !== null && $name === $this->tree['parent'] && $relation['table'] === $this->table && $type === 'relation') {
                $options = $this->treeOptions($options);
            }
        } elseif ($type === 'boolean') {
            $options = ['1' => lang('Kpcrudy.yes'), '0' => lang('Kpcrudy.no')];
        } elseif (in_array($type, ['enum', 'select', 'multiselect'], true)) {
            $defined = $this->types[$name]['options']['options'] ?? null;

            if ($defined === null) {
                $values  = $this->meta[$name]['enum'] ?? [];
                $defined = array_combine($values, $values);
            }

            foreach ($defined as $value => $label) {
                $options[(string) $value] = (string) $label;
            }
        }

        return $this->optionsCache[$name] = $options;
    }

    // ------------------------------------------------------------------
    // Traduccions
    // ------------------------------------------------------------------

    protected function isTranslated(string $name): bool
    {
        return $this->translations !== null && in_array($name, $this->translations['fields'], true);
    }

    /**
     * Idioma de les traduccions al llistat, la cerca, l'ordenació i l'exportació.
     */
    protected function listLocale(): string
    {
        $locales = $this->translations['locales'] ?? [];
        $locale  = $this->translations['listLocale'] ?? null;

        if (is_string($locale) && isset($locales[$locale])) {
            return $locale;
        }

        $current = $this->request->getLocale();

        return isset($locales[$current]) ? $current : (string) array_key_first($locales);
    }

    /**
     * Idiomes que es consulten, per ordre, per mostrar un camp traduït al llistat:
     * l'idioma del llistat i els seus idiomes de reserva (opció 'fallbacks').
     *
     * @return list<string>
     */
    protected function localeChain(): array
    {
        $locales   = $this->translations['locales'] ?? [];
        $fallbacks = $this->translations['fallbacks'] ?? [];
        $first     = $this->listLocale();

        if (array_is_list($fallbacks)) {
            $extra = $fallbacks;
        } else {
            $extra = (array) ($fallbacks[$first] ?? ($fallbacks['*'] ?? []));
        }

        $chain = [$first];

        foreach ($extra as $locale) {
            if (is_string($locale) && isset($locales[$locale]) && ! in_array($locale, $chain, true)) {
                $chain[] = $locale;
            }
        }

        return $chain;
    }

    /**
     * Àlies de la taula de traduccions de cada idioma de localeChain(): kt, kt1, kt2...
     *
     * @return list<string>
     */
    protected function translationAliases(): array
    {
        return array_map(static fn (int $i): string => $i === 0 ? 'kt' : 'kt' . $i, array_keys($this->localeChain()));
    }

    /**
     * Expressió SQL del valor d'un camp traduït al llistat: el de l'idioma del
     * llistat o, si és buit, el del primer idioma de reserva que en tingui.
     * Els noms surten de la configuració (no de la petició).
     */
    protected function translatedExpression(string $field): string
    {
        $aliases = $this->translationAliases();

        if (count($aliases) === 1) {
            return "kt.{$field}";
        }

        return 'COALESCE(' . implode(', ', array_map(static fn (string $a): string => "NULLIF({$a}.{$field}, '')", $aliases)) . ')';
    }

    /**
     * Condició LIKE sobre un camp traduït respectant els idiomes de reserva: coincideix
     * el valor de l'idioma del llistat o, si és buit, el del primer idioma que en tingui.
     */
    protected function likeTranslated(BaseBuilder $builder, string $field, string $match, bool $or): void
    {
        $aliases = $this->translationAliases();

        if (count($aliases) === 1) {
            $or ? $builder->orLike("kt.{$field}", $match, 'both', true) : $builder->like("kt.{$field}", $match, 'both', true);

            return;
        }

        $or ? $builder->orGroupStart() : $builder->groupStart();

        foreach ($aliases as $i => $alias) {
            $builder->orGroupStart();

            // Els idiomes anteriors de la cadena no tenen valor
            foreach (array_slice($aliases, 0, $i) as $previous) {
                $builder->groupStart()->where("{$previous}.{$field}", null)->orWhere("{$previous}.{$field}", '')->groupEnd();
            }

            $builder->like("{$alias}.{$field}", $match, 'both', true)->groupEnd();
        }

        $builder->groupEnd();
    }

    /**
     * Estructura de la taula de traduccions (per deduir regles i tipus).
     *
     * @return array<string, array<string, mixed>>
     */
    protected function translationMeta(): array
    {
        if ($this->translations['meta'] === null) {
            $meta = [];

            foreach ($this->db->getFieldData($this->translations['table']) as $field) {
                $meta[$field->name] = [
                    'type'       => strtolower((string) ($field->type ?? '')),
                    'max_length' => isset($field->max_length) ? (int) $field->max_length : null,
                    'nullable'   => (bool) ($field->nullable ?? true),
                    'default'    => static::schemaDefault($field->default ?? null),
                ];
            }

            $this->translations['meta'] = $meta;
        }

        return $this->translations['meta'];
    }

    protected function translationType(string $field): string
    {
        $type = $this->translations['types'][$field] ?? null;

        if (in_array($type, ['text', 'textarea'], true)) {
            return $type;
        }

        return preg_match('/text|clob|json/', (string) ($this->translationMeta()[$field]['type'] ?? '')) ? 'textarea' : 'text';
    }

    /**
     * Traduccions de diversos registres: [id => [locale => [camp => valor]]].
     *
     * @param list<string> $ids
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    protected function loadTranslations(array $ids): array
    {
        if ($this->translations === null || $ids === []) {
            return [];
        }

        $tr   = $this->translations;
        $rows = $this->db->table($tr['table'])
            ->select([$tr['fk'], $tr['locale'], ...$tr['fields']])
            ->whereIn($tr['fk'], $ids)
            ->whereIn($tr['locale'], array_keys($tr['locales']))
            ->get()
            ->getResultArray();
        $map = [];

        foreach ($rows as $row) {
            $map[(string) $row[$tr['fk']]][(string) $row[$tr['locale']]] = array_intersect_key($row, array_flip($tr['fields']));
        }

        return $map;
    }

    /**
     * Afegeix a cada fila totes les traduccions a $row['__tr'][locale][camp].
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    protected function attachTranslations(array $rows): array
    {
        if ($this->translations === null || $rows === []) {
            return $rows;
        }

        $map = $this->loadTranslations(array_map(fn (array $row): string => (string) $row[$this->primaryKey], $rows));

        foreach ($rows as $i => $row) {
            $rows[$i]['__tr'] = $map[(string) $row[$this->primaryKey]] ?? [];
        }

        return $rows;
    }

    /**
     * Valor d'un camp traduït a la fitxa: tots els idiomes que en tenen.
     *
     * @param array<string, array<string, mixed>> $translations
     */
    protected function translationsHtml(string $name, array $translations): string
    {
        $html = '';

        foreach ($this->translations['locales'] as $locale => $label) {
            $value = trim((string) ($translations[$locale][$name] ?? ''));

            if ($value === '') {
                continue;
            }

            $text  = $this->translationType($name) === 'textarea' ? nl2br(esc($value)) : esc($value);
            $html .= '<div class="kp-translation"><span class="kp-locale badge text-bg-light border" title="' . esc($label, 'attr') . '">'
                . esc(strtoupper($locale)) . '</span> ' . $text . '</div>';
        }

        return $html;
    }

    /**
     * Element del formulari amb tots els camps traduïts (una pestanya per idioma).
     *
     * @param list<string>                         $fields
     * @param array<string, array<string, mixed>>  $values
     * @param array<string, string>                $errors
     *
     * @return array<string, mixed>
     */
    protected function translationsField(array $fields, array $values, array $errors, string $mode): array
    {
        $tabs = [];

        foreach ($this->translations['locales'] as $locale => $label) {
            $required = in_array($locale, $this->translations['required'], true);
            $inputs   = [];

            foreach ($fields as $name) {
                $key      = "kp_tr.{$locale}.{$name}";
                $rules    = $this->translationRules($name, $required);
                $inputs[] = [
                    'name'      => "kp_tr[{$locale}][{$name}]",
                    'id'        => 'kp-tr-' . $locale . '-' . $name,
                    'label'     => $this->label($name),
                    'type'      => $this->translationType($name),
                    'value'     => (string) ($values[$locale][$name] ?? ''),
                    'required'  => $required && in_array('required', $rules, true),
                    'error'     => $errors[$key] ?? null,
                    'help'      => $this->help[$name] ?? null,
                    'maxlength' => $this->translationType($name) === 'text' ? ($this->translationMeta()[$name]['max_length'] ?? null) : null,
                    'attrs'     => $this->translationAttrs($name, $locale),
                ];
            }

            $tabs[] = [
                'locale'   => $locale,
                'label'    => $label,
                'required' => $required,
                'hasError' => array_filter(array_column($inputs, 'error')) !== [],
                'inputs'   => $inputs,
            ];
        }

        return [
            'name'     => 'kp_tr',
            'label'    => lang('Kpcrudy.translations'),
            'type'     => 'translations',
            'tabs'     => $tabs,
            'value'    => null,
            'options'  => [],
            'required' => false,
            'error'    => null,
            'help'     => null,
            'attrs'    => [],
            'display'  => null,
            'file'     => null,
            'html'     => null,
        ] + ['maxlength' => null];
    }

    /**
     * Atributs HTML de l'input d'un camp traduït en un idioma: els de l'opció 'attrs' de
     * setTranslations() (un array o fn (string $locale, string $field): array) per sobre dels
     * d'un fieldType() del camp, si n'hi ha.
     *
     * @return array<string, mixed>
     */
    protected function translationAttrs(string $name, string $locale): array
    {
        $attrs = (array) ($this->types[$name]['options']['attrs'] ?? []);
        $own   = $this->translations['attrs'][$name] ?? [];

        if ($own instanceof Closure) {
            $own = $own($locale, $name);
        }

        return is_array($own) ? array_merge($attrs, $own) : $attrs;
    }

    /**
     * Regles d'un camp traduït: les de l'opció 'rules' o deduïdes de la taula.
     *
     * @return list<string>
     */
    protected function translationRules(string $name, bool $requiredLocale): array
    {
        $rules = $this->translations['rules'][$name] ?? null;

        if ($rules !== null) {
            $rules = is_array($rules) ? array_values($rules) : explode('|', (string) $rules);
        } else {
            $meta  = $this->translationMeta()[$name] ?? null;
            $rules = [];

            if ($this->config->inferRules && $meta !== null) {
                if (! $meta['nullable'] && $meta['default'] === null) {
                    $rules[] = 'required';
                }

                if ($meta['max_length'] && $this->translationType($name) === 'text') {
                    $rules[] = "max_length[{$meta['max_length']}]";
                }
            }
        }

        $rules = array_values(array_filter(array_map('trim', $rules), static fn (string $rule): bool => $rule !== ''));

        // Als idiomes opcionals res no és obligatori: només es valida el que s'ha omplert
        if (! $requiredLocale) {
            $rules = array_values(array_filter($rules, static fn (string $rule): bool => $rule !== 'required'));
        }

        if ($rules !== [] && ! in_array('required', $rules, true) && ! in_array('permit_empty', $rules, true)) {
            array_unshift($rules, 'permit_empty');
        }

        return $rules;
    }

    /**
     * @param list<string> $fields
     *
     * @return array<string, array<string, string>>
     */
    protected function readPostedTranslations(array $fields): array
    {
        $posted = $this->request->getPost('kp_tr');
        $posted = is_array($posted) ? $posted : [];
        $values = [];

        foreach (array_keys($this->translations['locales']) as $locale) {
            foreach ($fields as $name) {
                $value                   = $posted[$locale][$name] ?? '';
                $values[$locale][$name] = is_scalar($value) ? trim((string) $value) : '';
            }
        }

        return $this->filterTranslations($values);
    }

    /**
     * Aplica els filtres de setTranslations() ('filters') als valors no buits:
     * [locale => [camp => valor]] filtrat i sense espais als extrems.
     *
     * @param array<string, array<string, string>> $values
     *
     * @return array<string, array<string, string>>
     */
    protected function filterTranslations(array $values): array
    {
        foreach ($this->translations['filters'] ?? [] as $name => $filter) {
            foreach ($values as $locale => $fields) {
                if (isset($fields[$name]) && $fields[$name] !== '') {
                    $values[$locale][$name] = trim((string) $filter($fields[$name], (string) $locale));
                }
            }
        }

        return $values;
    }

    /**
     * Errors de validació de les traduccions, amb claus "kp_tr.locale.camp".
     *
     * @param array<string, array<string, string>> $values
     * @param list<string>                         $fields
     *
     * @return array<string, string>
     */
    protected function validateTranslations(array $values, array $fields): array
    {
        $rules = [];

        foreach ($this->translations['locales'] as $locale => $label) {
            $required = in_array($locale, $this->translations['required'], true);
            $filled   = implode('', $values[$locale] ?? []) !== '';

            // Un idioma opcional buit no es valida (no es desarà)
            if (! $required && ! $filled) {
                continue;
            }

            foreach ($fields as $name) {
                $fieldRules = $this->translationRules($name, $required);

                if ($fieldRules !== []) {
                    $rules["kp_tr.{$locale}.{$name}"] = ['label' => $this->label($name) . ' (' . $label . ')', 'rules' => $fieldRules];
                }
            }
        }

        if ($rules === []) {
            return [];
        }

        $validation = service('validation', null, false);

        return $validation->setRules($rules)->run(['kp_tr' => $values]) ? [] : $validation->getErrors();
    }

    /**
     * Desa les traduccions d'un registre: una fila per idioma omplert; els
     * idiomes opcionals que s'han deixat buits s'esborren.
     *
     * @param array<string, array<string, string>> $values
     * @param list<string>                         $fields
     */
    protected function syncTranslations(string $id, array $values, array $fields): void
    {
        $tr    = $this->translations;
        $table = $this->db->table($tr['table']);
        $meta  = $this->translationMeta();

        foreach (array_keys($tr['locales']) as $locale) {
            $row    = $values[$locale] ?? [];
            $filled = implode('', $row) !== '';
            $where  = [$tr['fk'] => $id, $tr['locale'] => $locale];
            $exists = $this->db->table($tr['table'])->where($where)->countAllResults() > 0;

            if (! $filled && ! in_array($locale, $tr['required'], true)) {
                if ($exists) {
                    $table->where($where)->delete();
                }

                continue;
            }

            $data = [];

            foreach ($fields as $name) {
                $value       = $row[$name] ?? '';
                $data[$name] = ($value === '' && ($meta[$name]['nullable'] ?? true)) ? null : $value;
            }

            if ($exists) {
                $table->where($where)->update($data);
            } else {
                $table->insert($where + $data);
            }
        }
    }

    /**
     * Valor que es desa d'un camp multiselect: llista JSON o text separat per comes.
     *
     * @param list<string> $values
     */
    protected function encodeMulti(string $name, array $values): ?string
    {
        if ($values === []) {
            return $this->isNullable($name) ? null : '';
        }

        return ($this->types[$name]['options']['storage'] ?? 'json') === 'csv'
            ? implode(',', $values)
            : json_encode(array_values($values), JSON_UNESCAPED_UNICODE);
    }

    /**
     * Valors d'un camp multiselect desat (JSON o separat per comes).
     *
     * @return list<string>
     */
    protected function decodeMulti(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_map('strval', $value));
        }

        $value = trim((string) $value);

        if ($value === '') {
            return [];
        }

        if (str_starts_with($value, '[')) {
            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                return array_values(array_map('strval', array_filter($decoded, 'is_scalar')));
            }
        }

        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== ''));
    }

    /**
     * Filtre d'un multiselect: registres que contenen el valor (amb LIKE, per
     * funcionar a qualsevol motor de base de dades).
     */
    protected function whereMultiContains(BaseBuilder $builder, string $name, string $column, string $value): void
    {
        $escaped = $this->escapeLike($value);

        if (($this->types[$name]['options']['storage'] ?? 'json') === 'csv') {
            $builder->groupStart()
                ->where($column, $value)
                ->orLike($column, $escaped . ',', 'after', true)
                ->orLike($column, ',' . $escaped, 'before', true)
                ->orLike($column, ',' . $escaped . ',', 'both', true)
                ->groupEnd();

            return;
        }

        // Dins el JSON, cada valor va entre cometes: ["a","b"]
        $builder->like($column, $this->escapeLike(json_encode($value, JSON_UNESCAPED_UNICODE)), 'both', true);
    }

    // ------------------------------------------------------------------
    // Camps: tipus, etiquetes i regles
    // ------------------------------------------------------------------

    protected function typeOf(string $name): string
    {
        if (isset($this->types[$name])) {
            return $this->types[$name]['type'];
        }

        if (isset($this->relations[$name])) {
            return 'relation';
        }

        if (isset($this->relationsNN[$name])) {
            return 'relation_nn';
        }

        if ($this->isTranslated($name)) {
            return 'translation';
        }

        $meta = $this->meta[$name] ?? null;

        if ($meta === null) {
            return 'virtual';
        }

        if ($meta['enum'] !== null) {
            return 'enum';
        }

        $type  = $meta['type'];
        $lower = strtolower($name);

        if (in_array($type, ['bool', 'boolean'], true) || ($type === 'tinyint' && $meta['max_length'] === 1)) {
            return 'boolean';
        }

        if (str_contains($type, 'int')) {
            return 'number';
        }

        if (preg_match('/decimal|numeric|float|double|real|money/', $type)) {
            return 'decimal';
        }

        if ($type === 'date') {
            return 'date';
        }

        if (str_contains($type, 'datetime') || str_contains($type, 'timestamp')) {
            return 'datetime';
        }

        if (str_starts_with($type, 'time')) {
            return 'time';
        }

        if (str_contains($lower, 'email')) {
            return 'email';
        }

        if (in_array($lower, ['password', 'contrasenya', 'contrasena'], true)) {
            return 'password';
        }

        if (in_array($lower, ['url', 'web', 'website'], true)) {
            return 'url';
        }

        if (preg_match('/text|clob|json/', $type)) {
            return 'textarea';
        }

        return 'text';
    }

    protected function label(string $name): string
    {
        if (isset($this->labels[$name])) {
            return $this->labels[$name];
        }

        if (isset($this->relations[$name]) && str_ends_with($name, '_id')) {
            $name = substr($name, 0, -3);
        }

        return ucfirst(str_replace('_', ' ', $name));
    }

    protected function isNullable(string $name): bool
    {
        return (bool) ($this->meta[$name]['nullable'] ?? true);
    }

    protected function isEditable(string $name, string $mode): bool
    {
        $type = $this->typeOf($name);

        if ($type === 'readonly' || ($mode === 'edit' && in_array($name, $this->readonly, true))) {
            return false;
        }

        // Un camp virtual només té sentit si té un input personalitzat que el desi
        return $type !== 'virtual';
    }

    /**
     * Regles de validació finals d'un camp.
     *
     * @return list<string>
     */
    protected function fieldRules(string $name, string $mode, ?string $id): array
    {
        $type  = $this->typeOf($name);
        $rules = $this->rules[$name] ?? [];
        $meta  = $this->meta[$name] ?? null;

        if (in_array($name, $this->required, true)) {
            $rules[] = 'required';
        }

        if ($this->config->inferRules && $meta !== null && ! isset($this->rules[$name])) {
            if (! $meta['nullable'] && $meta['default'] === null && ! $meta['primary']
                && ! in_array($type, ['boolean', 'upload', 'image', 'hidden', 'relation_nn'], true)) {
                $rules[] = 'required';
            }

            if ($meta['max_length'] && in_array($type, ['text', 'email', 'url'], true)) {
                $rules[] = "max_length[{$meta['max_length']}]";
            }

            $typeRule = match ($type) {
                'email'    => 'valid_email',
                'url'      => 'valid_url_strict[http,https]',
                'number'   => 'integer',
                'decimal'  => 'decimal',
                'date'     => 'valid_date[Y-m-d]',
                'datetime' => 'valid_date[Y-m-d H:i:s]',
                'time'     => 'regex_match[/^[0-2]\d:[0-5]\d(:[0-5]\d)?$/]',
                'color'    => 'regex_match[/^#[0-9a-fA-F]{6}$/]',
                default    => null,
            };

            if ($typeRule !== null) {
                $rules[] = $typeRule;
            }
        }

        if ($type === 'password' && $mode === 'edit') {
            $rules = array_filter($rules, static fn (string $rule): bool => $rule !== 'required');
        }

        $rules = array_values(array_unique(array_map(
            static fn (string $rule): string => str_replace('{id}', (string) $id, trim($rule)),
            array_filter($rules, static fn (string $rule): bool => trim($rule) !== ''),
        )));

        if ($rules !== [] && ! in_array('required', $rules, true) && ! in_array('permit_empty', $rules, true)) {
            array_unshift($rules, 'permit_empty');
        }

        return $rules;
    }

    // ------------------------------------------------------------------
    // Llistes de camps
    // ------------------------------------------------------------------

    /**
     * @return list<string>
     */
    protected function columnList(): array
    {
        return $this->withoutHidden($this->columns ?? array_values(array_merge(array_filter(
            array_keys($this->meta),
            // Amb maskIds() l'id real no es mostra per defecte (es veuria al costat del codi de la URL)
            fn (string $name): bool => ! $this->isDeletedField($name) && ! $this->isSensitive($name) && ! ($this->maskIds && $name === $this->primaryKey),
        ), $this->translations['fields'] ?? [])));
    }

    /**
     * @return list<string>
     */
    protected function defaultFormFields(): array
    {
        $exclude = [$this->primaryKey, $this->createdField, $this->updatedField, $this->softDeletes ? $this->deletedField : null];
        $fields  = array_filter(
            array_keys($this->meta),
            // Les contrasenyes sí que es poden canviar (es desen amb hash); la resta de camps secrets, no
            fn (string $name): bool => ! in_array($name, $exclude, true) && (! $this->isSensitive($name) || $this->typeOf($name) === 'password'),
        );

        return array_values(array_merge($fields, $this->translations['fields'] ?? [], array_keys($this->relationsNN)));
    }

    /**
     * @return list<string>
     */
    protected function addFieldList(): array
    {
        return $this->withoutHidden($this->addFields ?? $this->defaultFormFields());
    }

    /**
     * @return list<string>
     */
    protected function editFieldList(): array
    {
        return $this->withoutHidden($this->editFields ?? $this->defaultFormFields());
    }

    /**
     * @return list<string>
     */
    protected function showFieldList(): array
    {
        if ($this->showFields !== null) {
            return $this->withoutHidden($this->showFields);
        }

        $fields = array_filter(
            array_keys($this->meta),
            // Amb maskIds() l'id real no es mostra per defecte (es veuria al costat del codi de la URL)
            fn (string $name): bool => ! $this->isDeletedField($name) && ! $this->isSensitive($name) && ! ($this->maskIds && $name === $this->primaryKey),
        );

        return $this->withoutHidden(array_values(array_merge($fields, $this->translations['fields'] ?? [], array_keys($this->relationsNN))));
    }

    /**
     * @return list<string>
     */
    protected function searchFieldList(): array
    {
        return $this->withoutHidden($this->searchFields ?? array_values(array_filter(
            $this->columnList(),
            // Una columna amb callbackColumn pot amagar el valor real (p. ex. ****): no es cerca si no es demana
            fn (string $name): bool => (isset($this->meta[$name]) || isset($this->relations[$name]) || $this->isTranslated($name))
                && ! isset($this->columnCallbacks[$name]) && ! $this->isSensitive($name)
                && ! in_array($this->typeOf($name), ['boolean', 'upload', 'image', 'password', 'date', 'datetime', 'time', 'relation_nn', 'multiselect'], true),
        )));
    }

    /**
     * @return list<string>
     */
    protected function filterFieldList(): array
    {
        return $this->withoutHidden($this->filterFields ?? array_values(array_filter(
            $this->columnList(),
            fn (string $name): bool => in_array($this->typeOf($name), self::SELECT_TYPES, true),
        )));
    }

    /**
     * @return list<string>
     */
    protected function sortableColumns(): array
    {
        return array_values(array_filter(
            $this->columnList(),
            fn (string $name): bool => (isset($this->meta[$name]) || isset($this->relations[$name]) || $this->isTranslated($name))
                && ! in_array($name, $this->unsortable, true),
        ));
    }

    /**
     * Camp secret (contrasenyes, tokens...) segons Config\Kpcrudy::$sensitiveFields.
     */
    protected function isSensitive(string $name): bool
    {
        if ($this->typeOf($name) === 'password') {
            return true;
        }

        $lower = strtolower($name);

        if (in_array(str_replace('_', '', $lower), $this->config->sensitiveFields, true)) {
            return true;
        }

        return array_intersect(explode('_', $lower), $this->config->sensitiveFields) !== [];
    }

    protected function isDeletedField(string $name): bool
    {
        return $this->softDeletes && $name === $this->deletedField;
    }

    protected function filterKind(string $name): string
    {
        $type = $this->typeOf($name);

        if (in_array($type, self::SELECT_TYPES, true)) {
            return 'select';
        }

        return in_array($type, ['date', 'datetime', 'number', 'decimal'], true) ? 'range' : 'text';
    }

    // ------------------------------------------------------------------
    // Presentació de valors
    // ------------------------------------------------------------------

    /**
     * Valor d'un camp preparat per a un context: 'list' i 'show' (HTML) o 'export' (text).
     *
     * @param array<string, mixed> $row
     */
    protected function renderValue(string $name, array $row, string $context): string
    {
        $value = $row[$name] ?? null;

        if ($context === 'export' && isset($this->exportCallbacks[$name])) {
            return (string) ($this->exportCallbacks[$name])($value, $row);
        }

        if (isset($this->columnCallbacks[$name])) {
            $html = (string) ($this->columnCallbacks[$name])($value, $row);

            return $context === 'export' ? trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : $html;
        }

        // A la fitxa, un camp traduït es mostra en tots els idiomes
        if ($context === 'show' && $this->isTranslated($name) && isset($row['__tr'])) {
            return $this->translationsHtml($name, $row['__tr']);
        }

        $text = $this->displayText($name, $row);

        if ($context === 'export' || $text === '') {
            return $text;
        }

        switch ($this->typeOf($name)) {
            case 'boolean':
                // kp-badge, kp-yes i kp-no permeten donar-hi estil des de qualsevol tema
                return $value
                    ? '<span class="kp-badge kp-yes badge text-bg-success">' . esc($text) . '</span>'
                    : '<span class="kp-badge kp-no badge text-bg-secondary">' . esc($text) . '</span>';

            case 'image':
                $url = $this->uploadUrl($name, (string) $value, $context);

                if ($url === null) {
                    return esc(basename($text));
                }

                $url = esc($url, 'attr');

                return '<a href="' . $url . '" target="_blank"><img src="' . $url . '" alt="" class="img-thumbnail kp-thumb"></a>';

            case 'upload':
                $url = $this->uploadUrl($name, (string) $value, $context);

                return $url === null
                    ? '<i class="bi bi-paperclip"></i> ' . esc(basename($text))
                    : '<a href="' . esc($url, 'attr') . '" target="_blank"><i class="bi bi-paperclip"></i> ' . esc(basename($text)) . '</a>';

            case 'url':
                // Només es fa enllaç d'adreces http(s): mai javascript:, data:...
                if (! in_array($this->urlScheme($text), ['http', 'https'], true)) {
                    return esc($this->truncate($text, $context));
                }

                return '<a href="' . esc($text, 'attr') . '" target="_blank" rel="noopener noreferrer">' . esc($this->truncate($text, $context)) . '</a>';

            case 'email':
                return '<a href="mailto:' . esc($text, 'attr') . '">' . esc($text) . '</a>';

            case 'color':
                // El JavaScript del CRUD pinta el color (sense style="", per a la CSP): només hexadecimals
                if (! preg_match('/^#[0-9a-f]{3,8}$/i', $text)) {
                    return esc($text);
                }

                return '<span class="kp-swatch" data-kp-color="' . esc($text, 'attr') . '"></span> ' . esc($text);

            case 'textarea':
                return $context === 'show' ? nl2br(esc($text)) : esc($this->truncate($text, $context));

            default:
                return esc($this->truncate($text, $context));
        }
    }

    /**
     * Valor d'un camp com a text pla.
     *
     * @param array<string, mixed> $row
     */
    protected function displayText(string $name, array $row): string
    {
        $value = $row[$name] ?? null;

        switch ($this->typeOf($name)) {
            case 'relation':
                if ($value === null || $value === '') {
                    return '';
                }

                $relation = $this->relations[$name];
                $values   = [];

                foreach ($relation['fields'] as $field) {
                    $values[$field] = $row["kr_{$name}__{$field}"] ?? '';
                }

                $text = $this->formatTemplate($relation['display'], $values);

                return $text !== '' ? $text : (string) $value;

            case 'relation_nn':
                return implode(', ', $row['__nn'][$name] ?? []);

            case 'translation':
                if (isset($row['kt__' . $name])) {
                    return (string) $row['kt__' . $name];
                }

                // Fitxa: traduccions carregades; la primera de la cadena que tingui valor
                foreach ($this->localeChain() as $locale) {
                    $text = (string) ($row['__tr'][$locale][$name] ?? '');

                    if ($text !== '') {
                        return $text;
                    }
                }

                return '';

            case 'multiselect':
                $options = $this->optionsFor($name);

                return implode(', ', array_map(static fn (string $v): string => $options[$v] ?? $v, $this->decodeMulti($value)));

            case 'boolean':
                return $value === null || $value === '' ? '' : lang($value ? 'Kpcrudy.yes' : 'Kpcrudy.no');

            case 'enum':
            case 'select':
                return $value === null ? '' : ($this->optionsFor($name)[(string) $value] ?? (string) $value);

            case 'date':
                return $this->formatDate($value, $this->config->dateFormat);

            case 'datetime':
                return $this->formatDate(is_scalar($value) ? $this->toDisplayTime($name, (string) $value) : $value, $this->config->datetimeFormat);

            case 'password':
                return $value ? '••••••' : '';

            default:
                return (string) ($value ?? '');
        }
    }

    /**
     * Zona horària en què es mostra i s'edita un camp `datetime`, o null si no cal convertir
     * (sense zona configurada, la mateixa que la de desar o el camp amb 'timezone' => false).
     */
    protected function displayTimezone(string $name): ?DateTimeZone
    {
        if (($this->types[$name]['options']['timezone'] ?? null) === false) {
            return null;
        }

        $zone = $this->timezone ?? $this->config->timezone;

        if ($zone === null || $zone === '') {
            return null;
        }

        $display = new DateTimeZone($zone);

        return $display->getName() === $this->storageTimezone()->getName() ? null : $display;
    }

    protected function storageTimezone(): DateTimeZone
    {
        $zone = $this->config->storageTimezone;

        return new DateTimeZone($zone !== null && $zone !== '' ? $zone : date_default_timezone_get());
    }

    /**
     * Un valor `datetime` desat ("Y-m-d H:i:s", zona de desar) en la zona de visualització.
     * Els valors que no són dates es retornen tal qual.
     */
    protected function toDisplayTime(string $name, string $value): string
    {
        $zone = $this->displayTimezone($name);

        if ($zone === null || $value === '' || str_starts_with($value, '0000')) {
            return $value;
        }

        try {
            return (new DateTimeImmutable($value, $this->storageTimezone()))->setTimezone($zone)->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return $value;
        }
    }

    /**
     * Un valor `datetime` escrit per l'usuari (zona de visualització) en la zona de desar.
     */
    protected function toStorageTime(string $name, string $value): string
    {
        $zone = $this->displayTimezone($name);

        if ($zone === null || $value === '') {
            return $value;
        }

        try {
            return (new DateTimeImmutable($value, $zone))->setTimezone($this->storageTimezone())->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return $value;
        }
    }

    protected function formatDate(mixed $value, string $format): string
    {
        if ($value === null || $value === '' || str_starts_with((string) $value, '0000')) {
            return '';
        }

        $time = strtotime((string) $value);

        return $time === false ? (string) $value : date($format, $time);
    }

    protected function truncate(string $text, string $context): string
    {
        $max = $this->config->listTruncate;

        if ($context !== 'list' || $max <= 0 || mb_strlen($text) <= $max) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $max)) . '…';
    }

    /**
     * @return list<string>
     */
    protected function templateFields(string $display): array
    {
        if (! str_contains($display, '{')) {
            return [$display];
        }

        preg_match_all('/\{(\w+)\}/', $display, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @param array<string, mixed> $values
     */
    protected function formatTemplate(string $display, array $values): string
    {
        if (! str_contains($display, '{')) {
            return (string) ($values[$display] ?? '');
        }

        return trim(preg_replace_callback('/\{(\w+)\}/', static fn (array $m): string => (string) ($values[$m[1]] ?? ''), $display));
    }

    // ------------------------------------------------------------------
    // Dades per a les plantilles
    // ------------------------------------------------------------------

    /**
     * @param list<string> $fields
     *
     * @return array<string, mixed>
     */
    protected function defaultValues(array $fields): array
    {
        $values = [];

        foreach ($fields as $name) {
            if (array_key_exists($name, $this->defaults)) {
                $values[$name] = $this->defaults[$name];
            } elseif (isset($this->relationsNN[$name])) {
                $values[$name] = [];
            } elseif (isset($this->meta[$name]['default']) && ! preg_match('/^(current_timestamp|now)/i', (string) $this->meta[$name]['default'])) {
                $values[$name] = $this->meta[$name]['default'];
            }
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $record
     * @param list<string>         $fields
     *
     * @return array<string, mixed>
     */
    protected function recordValues(array $record, array $fields): array
    {
        $values = $record;
        $id     = (string) $record[$this->primaryKey];

        foreach ($fields as $name) {
            if (isset($this->relationsNN[$name])) {
                $values[$name] = $this->selectedNN($id, $name);
            }
        }

        if ($this->translations !== null) {
            $values['__tr'] = $this->loadTranslations([$id])[$id] ?? [];
        }

        return $values;
    }

    /**
     * @param list<string>          $fields
     * @param array<string, mixed>  $values
     * @param array<string, string> $errors
     * @param array<string, mixed>|null $record
     *
     * @return list<array<string, mixed>>
     */
    protected function formFields(array $fields, array $values, array $errors, string $mode, ?array $record): array
    {
        $items   = [];
        $display = null;
        $scope   = $this->scopeValues();

        $translated = array_values(array_filter($fields, $this->isTranslated(...)));

        foreach ($fields as $name) {
            $type    = $this->typeOf($name);
            $options = $this->types[$name]['options'] ?? [];

            // Tots els camps traduïts van junts (pestanyes per idioma), al lloc del primer
            if ($type === 'translation') {
                if ($name === $translated[0]) {
                    $items[] = $this->translationsField($translated, $values['__tr'] ?? [], $errors, $mode);
                }

                continue;
            }

            if (($type === 'hidden' && array_key_exists('value', $options)) || ($type === 'virtual' && ! isset($this->fieldCallbacks[$name]))
                || array_key_exists($name, $scope)) {
                continue;
            }

            $value    = $values[$name] ?? null;
            $readonly = $type === 'readonly' || ($mode === 'edit' && in_array($name, $this->readonly, true));
            $item     = [
                'name'      => $name,
                'label'     => $this->label($name),
                'type'      => $readonly ? 'readonly' : $type,
                'value'     => $this->formValue($type, $type === 'datetime' && is_scalar($value) ? $this->toDisplayTime($name, (string) $value) : $value),
                'options'   => in_array($type, self::SELECT_TYPES, true) && ! $this->isLookup($name) ? $this->optionsFor($name) : [],
                // Relacions AJAX: un camp de cerca en lloc d'un desplegable
                'lookup'    => $this->isLookup($name) && ! $readonly ? $this->lookupData($name, $value, $this->isLookupNN($name)) : null,
                'required'  => in_array('required', $this->fieldRules($name, $mode, null), true),
                'error'     => $errors[$name] ?? null,
                'help'      => $this->help[$name] ?? ($type === 'password' && $mode === 'edit' ? lang('Kpcrudy.passwordKeep') : null),
                'attrs'     => $options['attrs'] ?? [],
                'maxlength' => in_array($type, ['text', 'email', 'url'], true) ? ($this->meta[$name]['max_length'] ?? null) : null,
                'display'   => null,
                'file'      => null,
                'html'      => null,
            ];

            if ($readonly) {
                if ($record !== null) {
                    $display ??= $this->findDisplayRecord((string) $record[$this->primaryKey]) ?? $record;
                }

                $item['display'] = $this->renderValue($name, $display ?? $values, 'show');
            }

            if (in_array($type, ['upload', 'image'], true) && is_string($value) && $value !== '') {
                $item['file'] = [
                    'name'    => basename($value),
                    'url'     => $this->uploadUrl($name, $value, 'form'),
                    'isImage' => $type === 'image',
                ];
            }

            if (isset($this->fieldCallbacks[$name])) {
                $item['html'] = (string) ($this->fieldCallbacks[$name])($value, $record, $item);
            }

            $items[] = $item;
        }

        return $items;
    }

    protected function formValue(string $type, mixed $value): mixed
    {
        if ($type === 'multiselect') {
            return is_array($value) ? array_map('strval', $value) : $this->decodeMulti($value);
        }

        if ($value === null || is_array($value)) {
            return $value;
        }

        $value = (string) $value;

        return match ($type) {
            'datetime' => $value === '' ? '' : str_replace(' ', 'T', substr($value, 0, 16)),
            'date'     => substr($value, 0, 10),
            'password' => '',
            default    => $value,
        };
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return list<array<string, mixed>>
     */
    protected function filterData(array $state): array
    {
        $filters = [];
        // Opcions que es carregaran en obrir el panell (ajaxList())
        $deferred = fn (string $name): bool => $this->deferOptions && $this->isCostlyFilter($name);

        foreach ($this->filterFieldList() as $name) {
            $kind  = $this->filterKind($name);
            $type  = $this->typeOf($name);
            $value = $state['f'][$name] ?? ($kind === 'range' ? [] : '');

            $filters[] = [
                'name'    => $name,
                'label'   => $this->label($name),
                'kind'    => $kind,
                'input'   => match ($type) {
                    'date', 'datetime' => 'date',
                    'number', 'decimal' => 'number',
                    default => 'text',
                },
                'options' => match (true) {
                    $kind !== 'select' || $this->isLookup($name) => [],
                    $deferred($name)                             => isset($this->checkedFilters[$name]) ? [(string) $value => $this->checkedFilters[$name]] : [],
                    default                                      => $this->optionsFor($name),
                },
                'lookup'  => $this->isLookup($name) ? $this->lookupData($name, $state['f'][$name] ?? null) : null,
                'value'   => $kind === 'range'
                    ? ['from' => is_scalar($value['from'] ?? null) ? (string) $value['from'] : '', 'to' => is_scalar($value['to'] ?? null) ? (string) $value['to'] : '']
                    : (is_array($value) ? '' : (string) $value),
            ];
        }

        foreach ($this->customFilters as $key => $filter) {
            $value = $state['f'][$key] ?? '';

            $filters[] = [
                'name'    => $key,
                'label'   => $filter['label'],
                'kind'    => $filter['type'],
                'input'   => 'text',
                'options' => $filter['type'] === 'select' && ! $deferred($key) ? $this->customFilterOptions($key) : [],
                'value'   => is_scalar($value) ? (string) $value : '',
            ];
        }

        return $filters;
    }

    /**
     * Accions d'un registre (llistat o fitxa).
     *
     * @param array<string, mixed> $row
     *
     * @return list<array<string, mixed>>
     */
    protected function rowActions(array $row, bool $trash, string $context): array
    {
        $id      = (string) $row[$this->primaryKey];
        $actions = [];

        if ($trash) {
            if ($this->can('restore', $row)) {
                $actions[] = $this->builtinAction('restore', $this->url('restore', $id), 'bi bi-arrow-counterclockwise', 'btn-outline-success', 'post');
            }

            if ($this->can('purge', $row)) {
                $actions[] = $this->builtinAction('purge', $this->url('purge', $id), 'bi bi-x-octagon', 'btn-outline-danger', 'post', lang('Kpcrudy.confirmPurge'));
            }

            return [...$actions, ...$this->customActions($row, true)];
        }

        if ($context === 'list' && $this->can('show', $row)) {
            $actions[] = $this->builtinAction('show', $this->url('show', $id), 'bi bi-eye', 'btn-outline-primary');
        }

        if ($this->can('edit', $row)) {
            $actions[] = $this->builtinAction('edit', $this->url('edit', $id), 'bi bi-pencil', 'btn-outline-primary');
        }

        $actions = [...$actions, ...$this->customActions($row, false)];

        if ($this->can('delete', $row)) {
            $actions[] = $this->builtinAction(
                'delete',
                $this->url('delete', $id),
                'bi bi-trash',
                'btn-outline-danger',
                'post',
                lang($this->softDeletes ? 'Kpcrudy.confirmTrash' : 'Kpcrudy.confirmDelete'),
            );
        }

        return $actions;
    }

    /**
     * Accions de addAction() i addOperation() visibles en un registre.
     *
     * @param array<string, mixed> $row
     *
     * @return list<array<string, mixed>>
     */
    protected function customActions(array $row, bool $trash): array
    {
        $actions = [];

        foreach ($this->actions as $action) {
            if (($action['trash'] ?? false) !== $trash) {
                continue;
            }

            if ($action['visible'] instanceof Closure && ! ($action['visible'])($row)) {
                continue;
            }

            if ($action['permission'] !== null && ! $this->can($action['permission'], $row)) {
                continue;
            }

            $action['url'] = $this->actionUrl($action['url'], $row);
            $actions[]     = $action;
        }

        return $actions;
    }

    /**
     * @return array<string, mixed>
     */
    protected function builtinAction(string $key, string $url, string $icon, string $class, string $method = 'get', ?string $confirm = null): array
    {
        return [
            'key'     => $key,
            'label'   => lang('Kpcrudy.' . $key),
            'url'     => $url,
            'icon'    => $icon,
            'class'   => $class,
            'method'  => $method,
            'confirm' => $confirm,
            'target'  => null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function actionUrl(Closure|string $url, array $row): string
    {
        if ($url instanceof Closure) {
            return $this->safeUrl((string) $url($row));
        }

        $url = preg_replace_callback('/\{(\w+)\}/', function (array $m) use ($row): string {
            $value = match ($m[1]) {
                'id'    => $row[$this->primaryKey],
                'kp_id' => (string) $row[$this->primaryKey] === '' ? '' : $this->encodeId((string) $row[$this->primaryKey]),
                default => $row[$m[1]] ?? '',
            };

            return rawurlencode((string) $value);
        }, $url);

        return preg_match('#^([a-z][a-z0-9+.-]*:|//|/|\#)#i', $url) ? $url : site_url($url);
    }

    /**
     * Esquema d'una URL ("http", "javascript"...) en minúscules, o '' si és relativa.
     * Els navegadors ignoren els espais i caràcters de control: també s'ignoren aquí.
     */
    protected function urlScheme(string $url): string
    {
        $url = preg_replace('/[\x00-\x20\x7f]+/', '', $url);

        return preg_match('/^([a-z][a-z0-9+.-]*):/i', $url, $m) ? strtolower($m[1]) : '';
    }

    /**
     * Deixa passar URL relatives, http(s), mailto i tel; la resta (javascript:...) es canvia per "#".
     */
    protected function safeUrl(string $url): string
    {
        return in_array($this->urlScheme($url), ['', 'http', 'https', 'mailto', 'tel'], true) ? $url : '#';
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return list<array<string, mixed>>
     */
    protected function headerActionList(bool $trash, array $state, int $trashCount): array
    {
        $actions = [];

        if ($trash) {
            $actions[] = $this->builtinAction('backToList', $this->listUrl(false), 'bi bi-arrow-left', 'btn-outline-secondary');

            if ($this->can('purge')) {
                $actions[] = $this->builtinAction('emptyTrash', $this->url('emptytrash'), 'bi bi-trash3', 'btn-outline-danger', 'post', lang('Kpcrudy.confirmEmptyTrash'));
            }
        } else {
            if ($this->can('add')) {
                $actions[] = $this->builtinAction('add', $this->url('add'), 'bi bi-plus-lg', 'btn-primary');
            }

            $actions = [...$actions, ...$this->ownHeaderActions($state)];

            if ($this->can('trash')) {
                $action          = $this->builtinAction('trash', $this->url('trash'), 'bi bi-trash', 'btn-outline-secondary');
                $action['badge'] = $trashCount;
                $actions[]       = $action;
            }
        }

        if ($this->can('export')) {
            $actions[] = $this->builtinAction('export', $this->exportUrl($trash, $state), 'bi bi-filetype-csv', 'btn-outline-success');
        }

        if (! $trash && $this->importAllowed()) {
            $actions[] = $this->builtinAction('import', $this->url('import'), 'bi bi-upload', 'btn-outline-success');
        }

        return $actions;
    }

    /**
     * Botons de capçalera propis que pot veure l'usuari (addHeaderAction() i addOperation() amb
     * 'row' => false), amb la URL calculada.
     *
     * @param array<string, mixed> $state
     *
     * @return list<array<string, mixed>>
     */
    protected function ownHeaderActions(array $state, bool $onlyFiltered = false): array
    {
        $actions = [];

        foreach ($this->headerActions as $action) {
            if ($onlyFiltered && ! $action['filtered']) {
                continue;
            }

            if ($action['visible'] instanceof Closure && ! ($action['visible'])(null)) {
                continue;
            }

            if ($action['permission'] !== null && ! $this->can($action['permission'])) {
                continue;
            }

            $action['url'] = $this->actionUrl($action['url'], [$this->primaryKey => '']);

            if ($action['filtered']) {
                [$url, $anchor] = explode('#', $action['url'], 2) + [1 => null];
                $action['url']  = $this->withQuery($url, $this->stateQuery($state, ['page' => null, 'per_page' => null])) . ($anchor === null ? '' : '#' . $anchor);
            }

            $actions[] = $action;
        }

        return $actions;
    }

    /**
     * URL d'exportació del llistat amb la cerca, els filtres i l'ordre actuals.
     *
     * @param array<string, mixed> $state
     */
    protected function exportUrl(bool $trash, array $state): string
    {
        $query = $this->stateQuery($state, ['page' => null]);

        if ($trash) {
            $query['trash'] = 1;
        }

        // L'exportació de la paperera es signa amb un abast propi: un enllaç d'exportació
        // del llistat no serveix per exportar la paperera
        $export = $trash ? $this->signIfRequired($this->rawUrl('export'), 'export', 'crud-trash') : $this->url('export');

        return $this->withQuery($export, $query);
    }

    /**
     * Accions massives disponibles: clau => [label, confirm].
     *
     * @return array<string, array{label: string, confirm: string|null, url: string|null}>
     */
    protected function bulkActionList(bool $trash): array
    {
        if (! $this->can('bulk')) {
            return [];
        }

        $list = [];

        if ($trash) {
            if ($this->can('restore')) {
                $list['restore'] = ['label' => lang('Kpcrudy.restore'), 'confirm' => null, 'url' => null];
            }

            if ($this->can('purge')) {
                $list['purge'] = ['label' => lang('Kpcrudy.purge'), 'confirm' => lang('Kpcrudy.confirmBulk'), 'url' => null];
            }
        } elseif ($this->can('delete')) {
            $list['delete'] = ['label' => lang('Kpcrudy.delete'), 'confirm' => lang('Kpcrudy.confirmBulk'), 'url' => null];
        }

        if ($this->can('export')) {
            $list['export'] = [
                'label'   => lang('Kpcrudy.exportSelected'),
                'confirm' => null,
                'url'     => $trash ? $this->signIfRequired($this->rawUrl('export'), 'export', 'crud-trash') : $this->url('export'),
            ];
        }

        foreach ($this->bulkActions as $key => $action) {
            if ($action['trash'] === $trash && ($action['permission'] === null || $this->can($action['permission']))) {
                $list[$key] = ['label' => $action['label'], 'confirm' => $action['confirm'], 'url' => null];
            }
        }

        return $list;
    }

    /**
     * @param Closure(int): string $url
     *
     * @return list<array{label: string, url: string|null, active: bool}>
     */
    protected function paginationLinks(int $page, int $pages, Closure $url): array
    {
        if ($pages <= 1) {
            return [];
        }

        $link  = static fn (string $label, ?string $href, bool $active = false): array => ['label' => $label, 'url' => $href, 'active' => $active];
        $start = max(1, $page - 2);
        $end   = min($pages, $page + 2);
        $links = [$link('&laquo;', $page > 1 ? $url($page - 1) : null)];

        if ($start > 1) {
            $links[] = $link('1', $url(1));

            if ($start > 2) {
                $links[] = $link('&hellip;', null);
            }
        }

        for ($i = $start; $i <= $end; $i++) {
            $links[] = $link((string) $i, $url($i), $i === $page);
        }

        if ($end < $pages) {
            if ($end < $pages - 1) {
                $links[] = $link('&hellip;', null);
            }

            $links[] = $link((string) $pages, $url($pages));
        }

        $links[] = $link('&raquo;', $page < $pages ? $url($page + 1) : null);

        return $links;
    }

    // ------------------------------------------------------------------
    // Estat del llistat i URL
    // ------------------------------------------------------------------

    /**
     * @return array{page: int, per_page: int, q: string, sort: string, dir: string, f: array<string, mixed>}
     */
    protected function readState(): array
    {
        $get     = $this->request->getGet();
        $perPage = (int) ($get['per_page'] ?? $this->perPage);
        $sort    = is_string($get['sort'] ?? null) ? $get['sort'] : '';
        $filters = is_array($get['f'] ?? null) ? $get['f'] : [];

        return [
            'page'     => max(1, (int) ($get['page'] ?? 1)),
            'per_page' => in_array($perPage, $this->perPageOptions, true) ? $perPage : $this->perPage,
            'q'        => is_string($get['q'] ?? null) ? trim($get['q']) : '',
            'sort'     => in_array($sort, $this->sortableColumns(), true) ? $sort : '',
            'dir'      => ($get['dir'] ?? '') === 'desc' ? 'desc' : 'asc',
            'f'        => $this->validFilters(array_intersect_key($filters, array_flip([...$this->filterFieldList(), ...array_keys($this->customFilters)]))),
        ];
    }

    /**
     * Treu els valors dels filtres que necessiten una consulta per validar-se (relacions
     * AJAX, filtres propis amb opcions d'una Closure). Es fa aquí, abans de construir la
     * consulta del llistat: una altra consulta a mig construir-la en perdria els àlies.
     *
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    protected function validFilters(array $filters): array
    {
        foreach ($filters as $name => $value) {
            if (! is_scalar($value) || (string) $value === '') {
                continue;
            }

            if (isset($this->customFilters[$name]) && $this->customFilters[$name]['type'] === 'select'
                && ! array_key_exists(trim((string) $value), $this->customFilterOptions($name))) {
                unset($filters[$name]);
            } elseif ($this->isLookup($name) && $this->relationText($name, $value) === null) {
                unset($filters[$name]);
            } elseif ($this->deferOptions && $this->isRelationSelect($name)) {
                $text = $this->relationText($name, $value);

                if ($text === null) {
                    unset($filters[$name]);
                } else {
                    $this->checkedFilters[$name] = $text;
                }
            }
        }

        return $filters;
    }

    /**
     * Converteix l'estat en paràmetres d'URL, sense els valors per defecte.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    protected function stateQuery(array $state, array $override = []): array
    {
        $state = array_merge($state, $override);
        $query = [];

        if (! empty($state['page']) && (int) $state['page'] > 1) {
            $query['page'] = (int) $state['page'];
        }

        if (! empty($state['per_page']) && (int) $state['per_page'] !== $this->perPage) {
            $query['per_page'] = (int) $state['per_page'];
        }

        if (($state['q'] ?? '') !== '') {
            $query['q'] = $state['q'];
        }

        if (($state['sort'] ?? '') !== '') {
            $query['sort'] = $state['sort'];
            $query['dir']  = $state['dir'];
        }

        $filters = $this->cleanFilters($state['f'] ?? []);

        if ($filters !== []) {
            $query['f'] = $filters;
        }

        return $query;
    }

    /**
     * @param array<array-key, mixed> $filters
     *
     * @return array<array-key, mixed>
     */
    protected function cleanFilters(array $filters): array
    {
        foreach ($filters as $key => $value) {
            if (is_array($value)) {
                $value = $this->cleanFilters($value);
            }

            if ($value === '' || $value === null || $value === []) {
                unset($filters[$key]);
            } else {
                $filters[$key] = $value;
            }
        }

        return $filters;
    }

    protected function stateKey(): string
    {
        return 'kpcrudy_' . md5((string) $this->baseUrl);
    }

    /**
     * URL d'una operació del CRUD amb l'id real (s'emmascara i se signa si cal).
     */
    public function url(string $operation, ?string $id = null): string
    {
        return $this->signIfRequired($this->rawUrl($operation, $id), $operation);
    }

    protected function rawUrl(string $operation, ?string $id = null): string
    {
        if ($this->baseUrl === null) {
            $this->resolveOperation();
        }

        if ($operation === 'list') {
            return (string) $this->baseUrl;
        }

        return $this->baseUrl . '/' . $operation . ($id !== null ? '/' . rawurlencode($this->encodeId($id)) : '');
    }

    /**
     * @param array<string, mixed> $query
     */
    protected function listUrl(bool $trash, array $query = []): string
    {
        return $this->withQuery($trash ? $this->url('trash') : $this->signIfRequired((string) $this->baseUrl, 'list'), $query);
    }

    /**
     * @param array<string, mixed> $query
     */
    protected function withQuery(string $url, array $query): string
    {
        $string = http_build_query($query);

        if ($string === '') {
            return $url;
        }

        // La URL pot portar ja la signatura (?kp_exp=...&kp_sig=...)
        return $url . (str_contains($url, '?') ? '&' : '?') . $string;
    }

    /**
     * Operació refusada per permisos: se'n fa un esdeveniment i es torna al llistat.
     *
     * @param array<string, mixed>|null $record
     */
    protected function denied(string $operation, ?array $record = null): ResponseInterface
    {
        $this->reportDenied($operation, $record);

        return $this->redirectToList('danger', lang('Kpcrudy.notAllowed'));
    }

    /**
     * Esdeveniment 'kpcrudy.denied': resource, operation, record_id (o null) i reason ('permission',
     * 'signature' o 'expired'), perquè l'aplicació el pugui desar al seu registre de seguretat.
     *
     * @param array<string, mixed>|null $record
     */
    protected function reportDenied(string $operation, ?array $record = null, string $reason = 'permission'): void
    {
        $id = $record[$this->primaryKey] ?? null;

        Events::trigger('kpcrudy.denied', [
            'resource'  => $this->getResource(),
            'operation' => $operation,
            'record_id' => $id === null ? null : (string) $id,
            'reason'    => $reason,
        ]);
    }

    /**
     * URL del llistat tal com l'havia deixat l'usuari (pàgina, filtres...).
     */
    protected function backUrl(): string
    {
        if ($this->backUrl !== null) {
            return $this->backUrl;
        }

        $saved = session()->get($this->stateKey());

        if (! is_array($saved)) {
            return $this->listUrl(false);
        }

        return $this->listUrl((bool) ($saved['trash'] ?? false) && $this->can('trash'), (array) ($saved['query'] ?? []));
    }

    protected function redirectToList(string $type, string $text): ResponseInterface
    {
        // Si el llistat necessita signatura i aquesta petició no en pot donar, redirigir-hi
        // portaria a "enllaç no vàlid": es mostra el missatge directament
        if ($this->backUrl === null && $this->signatureRequired('list') && ! $this->canSign()) {
            throw PageNotFoundException::forPageNotFound($text);
        }

        $this->flash($type, $text);

        return redirect()->to($this->backUrl());
    }

    /**
     * Missatge per a la pàgina següent: al bloc d'avisos del CRUD o, si el tipus
     * és a Config\Kpcrudy::$flashKeys, a la clau de sessió del projecte. $details:
     * línies de detall (p. ex. els registres d'una acció en bloc que no s'han fet),
     * a la clau 'details' de flashKeys o, si no n'hi ha, sota el missatge del CRUD.
     *
     * @param list<string> $details
     */
    protected function flash(string $type, string $text, array $details = []): void
    {
        $key = $this->config->flashKeys[$type] ?? null;

        if (is_string($key) && $key !== '') {
            session()->setFlashdata($key, $text);

            // Les línies de detall, a la clau 'details' de flashKeys si n'hi ha
            $detailsKey = $this->config->flashKeys['details'] ?? null;

            if ($details !== [] && is_string($detailsKey) && $detailsKey !== '') {
                session()->setFlashdata($detailsKey, $details);

                return;
            }

            if ($details === []) {
                return;
            }
        }

        session()->setFlashdata($this->stateKey() . '_flash', ['type' => $type, 'text' => is_string($key) && $key !== '' ? '' : $text, 'details' => $details]);
    }

    // ------------------------------------------------------------------
    // Utilitats
    // ------------------------------------------------------------------

    protected function can(string $operation, ?array $row = null): bool
    {
        if (in_array($operation, ['trash', 'restore', 'purge'], true)) {
            if (! $this->softDeletes) {
                return false;
            }

            if ($operation !== 'trash' && ! $this->can('trash', $row)) {
                return false;
            }
        }

        // El resolutor de permisos té l'última paraula si denega
        $resolved = $this->resolvePermission($operation, $row);

        if ($resolved === false) {
            return false;
        }

        $rule = $this->permissions[$operation] ?? null;

        if ($rule !== null) {
            return $rule instanceof Closure ? (bool) $rule($row, $operation) : $rule;
        }

        return $resolved ?? ! $this->config->denyByDefault;
    }

    /**
     * Opinió del resolutor de permisos: true, false o null (no n'hi ha o no opina).
     *
     * @param array<string, mixed>|null $row
     */
    protected function resolvePermission(string $operation, ?array $row): ?bool
    {
        if (! $this->resolverResolved) {
            $this->resolverResolved = true;
            $class                  = $this->config->permissionResolver;

            if ($class !== null && $class !== '') {
                $resolver = new $class();

                if (! $resolver instanceof PermissionResolver) {
                    throw new RuntimeException(lang('Kpcrudy.exceptions.invalidResolver', [$class]));
                }

                $this->resolver = $resolver;
            }
        }

        if ($this->resolver === null) {
            return null;
        }

        // Sense registre, la resposta no canvia dins de la mateixa petició: es desa
        if ($row === null && array_key_exists($operation, $this->resolverCache)) {
            return $this->resolverCache[$operation];
        }

        $result = $this->resolver instanceof PermissionResolver
            ? $this->resolver->allows($this->getResource(), $operation, $row, $this)
            : ($this->resolver)($this->getResource(), $operation, $row, $this);
        $result = $result === null ? null : (bool) $result;

        if ($row === null) {
            $this->resolverCache[$operation] = $result;
        }

        return $result;
    }

    /**
     * Un identificador que no pot ser una clau primària vàlida (p. ex. "5abc"
     * per a una clau numèrica) no ha de coincidir amb cap registre.
     */
    protected function isValidId(string $id): bool
    {
        if ($id === '' || strlen($id) > 255) {
            return false;
        }

        $type = (string) ($this->meta[$this->primaryKey]['type'] ?? '');

        return ! str_contains($type, 'int') || (bool) preg_match('/^-?\d+$/', $id);
    }

    /**
     * Escapa els comodins de LIKE (% i _) perquè la cerca sigui literal.
     */
    protected function escapeLike(string $value): string
    {
        $char = $this->db->likeEscapeChar;

        return str_replace([$char, '%', '_'], [$char . $char, $char . '%', $char . '_'], $value);
    }

    protected function isPost(): bool
    {
        return strtolower($this->request->getMethod()) === 'post';
    }

    protected function exportResponse(bool $trash, ?array $ids): ResponseInterface
    {
        $state   = $this->readState();
        $max     = $this->config->exportMaxRows;
        $total   = $ids === null && $max > 0 ? $this->countWithoutJoins($trash, $state) : null;
        $builder = $this->selectBuilder($trash);

        if ($ids === null) {
            $this->applySearchAndFilters($builder, $state);
        } else {
            $builder->whereIn("{$this->table}.{$this->primaryKey}", $ids);
        }

        if ($max > 0 && ($total ?? $builder->countAllResults(false)) > $max) {
            return $this->redirectToList('warning', lang('Kpcrudy.exportTooMany', [$max]));
        }

        $this->applyOrder($builder, $state);

        $columns   = $this->withoutHidden($this->exportColumns ?? $this->columnList());
        $delimiter = $this->config->csvDelimiter;
        $download  = new CsvDownload((url_title($this->subjectPlural, '-', true) ?: 'export') . '-' . date('Ymd-His') . '.csv');
        $handle    = $download->open();

        if ($this->config->csvBom) {
            fwrite($handle, "\xEF\xBB\xBF");
        }

        // Amb exportTranslations(), cada camp traduït es converteix en una columna per idioma
        $allLocales = $this->exportAllLocales && $this->translations !== null;
        $headers    = [];

        foreach ($columns as $name) {
            if ($allLocales && $this->isTranslated($name)) {
                foreach ($this->translations['locales'] as $localeLabel) {
                    $headers[] = $this->label($name) . ' (' . $localeLabel . ')';
                }
            } else {
                $headers[] = $this->label($name);
            }
        }

        fwrite($handle, $this->csvLine(array_map($this->csvSafe(...), $headers), $delimiter));

        // Es llegeix per blocs per no tenir tot el resultat a la memòria. Les consultes de
        // cada bloc (N-N, traduccions) esborren els àlies de la connexió: es restauren
        // abans de llegir el bloc següent (bases de dades amb prefix de taules)
        $aliases = (array) $this->db->aliasedTables;

        for ($offset = 0; ($chunk = $builder->get(500, $offset, false)->getResultArray()) !== []; $offset += 500) {
            $chunk = $this->attachNN($chunk);

            foreach ($allLocales ? $this->attachTranslations($chunk) : $chunk as $row) {
                $line = [];

                foreach ($columns as $name) {
                    if ($allLocales && $this->isTranslated($name)) {
                        foreach (array_keys($this->translations['locales']) as $locale) {
                            $line[] = $this->csvSafe((string) ($row['__tr'][$locale][$name] ?? ''));
                        }

                        continue;
                    }

                    $line[] = $this->csvSafe($this->renderValue($name, $row, 'export'));
                }

                fwrite($handle, $this->csvLine($line, $delimiter));
            }

            $this->db->setAliasedTables($aliases);
        }

        fclose($handle);

        return $download;
    }

    /**
     * Línia CSV amb totes les cel·les entre cometes: un full de càlcul que talla per un altre
     * separador no en pot treure una fórmula del mig d'un text.
     *
     * @param list<string> $cells
     */
    protected function csvLine(array $cells, string $delimiter): string
    {
        return implode($delimiter, array_map(static fn (string $cell): string => '"' . str_replace('"', '""', $cell) . '"', $cells)) . "\n";
    }

    /**
     * Evita que el full de càlcul interpreti un valor com una fórmula: hi
     * afegeix un apòstrof si comença (encara que sigui després d'espais)
     * per =, +, -, @ (també en amplada completa) o per un tabulador o salt de línia.
     */
    protected function csvSafe(string $value): string
    {
        if ($value === '' || is_numeric($value)) {
            return $value;
        }

        $first = mb_substr(ltrim($value, ' '), 0, 1);

        return in_array($first, ['=', '+', '-', '@', '＝', '＋', '－', '＠', "\t", "\r", "\n"], true) ? "'" . $value : $value;
    }

    protected function renderer(): Renderer
    {
        // Temes inclosos a la llibreria; els de la configuració poden substituir w3css i tailwind
        $themes = array_merge(
            ['w3css' => __DIR__ . '/Views/w3css', 'tailwind' => __DIR__ . '/Views/tailwind'],
            $this->config->themes,
            ['bootstrap5' => __DIR__ . '/Views/bootstrap5'],
        );

        // Cadena de temes: el tema, el seu pare (si en té) i, al final, bootstrap5.
        // Un tema és un directori o ['path' => directori, 'parent' => nom del tema pare].
        $paths = [];
        $name  = $this->theme;
        $seen  = [];

        while (! isset($seen[$name])) {
            if (! isset($themes[$name])) {
                throw new RuntimeException(lang('Kpcrudy.exceptions.themeNotFound', [$name]));
            }

            $seen[$name] = true;
            $entry       = $themes[$name];
            $paths[]     = is_array($entry) ? $entry['path'] : $entry;
            $name        = is_array($entry) ? ($entry['parent'] ?? 'bootstrap5') : 'bootstrap5';
        }

        $paths[] = $themes['bootstrap5'];

        return new Renderer(array_values(array_unique($paths)), $this->config);
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function output(string $view, array $data, string $title): string
    {
        $this->pageTitle = $title;

        $html = $this->renderer()->render($view, $data + [
            'title'         => $title,
            'showTitle'     => $this->showTitle,
            'subject'       => $this->subject,
            'subjectPlural' => $this->subjectPlural,
            'flash'         => session()->getFlashdata($this->stateKey() . '_flash'),
        ]);

        return $this->wrap($html, $title);
    }

    /**
     * Embolcalla el fragment amb el layout configurat.
     */
    protected function wrap(string $html, string $title): string
    {
        if ($this->layout === false) {
            return $html;
        }

        if ($this->layout === 'default') {
            return $this->renderer()->render('layout', ['title' => $title, 'content' => $html, 'config' => $this->config]);
        }

        $data = ['kpcrudy' => $html] + $this->layoutData + ['title' => $title];

        // Layout amb seccions: una vista intermèdia l'estén i posa el CRUD a la secció
        if ($this->layoutSection !== null && $this->layoutSection !== '') {
            return view('Kpcrudy\Views\section', $data + [
                'kpcrudyLayout'  => $this->layout,
                'kpcrudySection' => $this->layoutSection,
            ]);
        }

        return view($this->layout, $data);
    }
}
