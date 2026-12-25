<?php

namespace Tests\Kpcrudy;

use CodeIgniter\Config\Services;
use CodeIgniter\Controller;
use CodeIgniter\HTTP\CLIRequest;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\StreamFilterTrait;
use Config\App;
use Kpcrudy\Config\Kpcrudy as KpcrudyConfig;
use Kpcrudy\Crud;
use Kpcrudy\Renderer;
use Kpcrudy\Storage\UploadHandler;
use Kpcrudy\Storage\UploadRejectedException;

/**
 * Features added in 1.1: custom search and filters, capture()/describe(), CLI
 * requests, kpcrudy:make options in $params, translation fallbacks, translated
 * CSV import/export, upload handlers, external assets, responsive lists, AJAX
 * relations and trees.
 *
 * @internal
 */
final class CrudExtensionsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use StreamFilterTrait;

    protected $migrate = false;

    protected function setUp(): void
    {
        parent::setUp();

        $forge = \Config\Database::forge($this->DBGroup);

        foreach (['kx_item_translations', 'kx_notes', 'kx_items', 'kx_categories'] as $table) {
            $forge->dropTable($table, true);
        }

        $forge->addField([
            'id'   => ['type' => 'INTEGER', 'unsigned' => true, 'auto_increment' => true],
            'name' => ['type' => 'VARCHAR', 'constraint' => 50],
            'kind' => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('kx_categories');

        $forge->addField([
            'id'          => ['type' => 'INTEGER', 'unsigned' => true, 'auto_increment' => true],
            'name'        => ['type' => 'VARCHAR', 'constraint' => 50],
            'category_id' => ['type' => 'INTEGER', 'null' => true],
            'parent_id'   => ['type' => 'INTEGER', 'null' => true],
            'position'    => ['type' => 'INTEGER', 'null' => true],
            'photo'       => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('kx_items');

        $forge->addField([
            'id'      => ['type' => 'INTEGER', 'unsigned' => true, 'auto_increment' => true],
            'item_id' => ['type' => 'INTEGER'],
            'text'    => ['type' => 'VARCHAR', 'constraint' => 100],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('kx_notes');

        $forge->addField([
            'id'      => ['type' => 'INTEGER', 'unsigned' => true, 'auto_increment' => true],
            'item_id' => ['type' => 'INTEGER', 'unsigned' => true],
            'locale'  => ['type' => 'VARCHAR', 'constraint' => 5],
            'title'   => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('kx_item_translations');

        $db = $this->db;
        $db->table('kx_categories')->insertBatch([
            ['name' => 'Castles', 'kind' => 'public'],
            ['name' => 'Caves', 'kind' => 'public'],
            ['name' => 'Secret', 'kind' => 'private'],
        ]);
        $db->table('kx_items')->insertBatch([
            ['name' => 'Alpha', 'category_id' => 1, 'parent_id' => null, 'position' => 2],
            ['name' => 'Beta', 'category_id' => 2, 'parent_id' => null, 'position' => 1],
            ['name' => 'Gamma', 'category_id' => 1, 'parent_id' => 2, 'position' => 1],
            ['name' => 'Delta', 'category_id' => null, 'parent_id' => 3, 'position' => 1],
        ]);
        $db->table('kx_notes')->insert(['item_id' => 1, 'text' => 'needle in the note']);
        $db->table('kx_item_translations')->insertBatch([
            ['item_id' => 1, 'locale' => 'ca', 'title' => 'Títol A'],
            ['item_id' => 1, 'locale' => 'en', 'title' => 'Title A'],
            ['item_id' => 2, 'locale' => 'ca', 'title' => 'Només català'],
        ]);

        MemoryUploads::$stored  = [];
        MemoryUploads::$deleted = [];
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $get
     */
    private function crud(string $path = 'items', string $method = 'GET', array $post = [], array $get = [], ?KpcrudyConfig $config = null, array $files = []): Crud
    {
        $app     = config(App::class);
        $request = new FakeFilesRequest($app, new SiteURI($app, $path), null, new UserAgent());
        $request->fakeFiles = $files;
        $request->setMethod($method);
        $request->setGlobal('post', $post);
        $request->setGlobal('get', $get);
        $_GET  = $get;
        $_POST = $post;
        Services::injectMock('request', $request);

        $config ??= new KpcrudyConfig();
        $config->layout         = false;
        $config->csrfProtection = false;
        $config->checkRoutes    = false;
        $config->flashKeys      = ['success' => 'ok', 'danger' => 'ko', 'warning' => 'ko'];

        return (new Crud($config))->setTable('kx_items')->setSubject('item', 'Items');
    }

    // ------------------------------------------------------------------
    // Custom search and filters
    // ------------------------------------------------------------------

    public function testSearchCallbackSearchesAnotherTable(): void
    {
        $note = static fn (\CodeIgniter\Database\BaseBuilder $b, string $text) => $b->orWhereIn(
            'kx_items.id',
            static fn (\CodeIgniter\Database\BaseBuilder $q) => $q->select('item_id')->from('kx_notes')->like('text', $text),
        );

        $html = $this->crud('items', 'GET', [], ['q' => 'needle'])->columns(['name'])->searchCallback($note)->render();
        $this->assertStringContainsString('Alpha', $html);
        $this->assertStringNotContainsString('Beta', $html);

        // Columns are still searched in the same OR group
        $html = $this->crud('items', 'GET', [], ['q' => 'Gam'])->columns(['name'])->searchCallback($note)->render();
        $this->assertStringContainsString('Gamma', $html);
        $this->assertStringNotContainsString('Alpha', $html);

        // Only callbacks: the search box is still shown
        $html = $this->crud()->columns(['name'])->searchFields([])->searchCallback($note)->render();
        $this->assertStringContainsString('name="q"', $html);
    }

    public function testAddFilterAppliesOnlyItsOptions(): void
    {
        $byKind = static fn (\CodeIgniter\Database\BaseBuilder $b, string $value) => $b->whereIn(
            'kx_items.category_id',
            static fn (\CodeIgniter\Database\BaseBuilder $q) => $q->select('id')->from('kx_categories')->where('kind', $value),
        );
        $filtered = fn (array $get): string => $this->crud('items', 'GET', [], $get)
            ->columns(['name'])
            ->filters([])
            ->addFilter('kind', 'Kind', $byKind, ['options' => ['public' => 'Public', 'private' => 'Private']])
            ->addFilter('note', 'Note', static fn ($b, string $value) => $b->whereIn('kx_items.id', static fn ($q) => $q->select('item_id')->from('kx_notes')->like('text', $value)))
            ->render();

        $html = $filtered(['f' => ['kind' => 'public']]);
        $this->assertStringContainsString('Gamma', $html);
        $this->assertStringNotContainsString('Delta', $html, 'no category: not public');
        $this->assertStringContainsString('name="f[kind]"', $html);

        // A value that is not an option is ignored (everything is listed)
        $this->assertStringContainsString('Delta', $filtered(['f' => ['kind' => "x' OR 1=1"]]));

        // Text filter
        $html = $filtered(['f' => ['note' => 'needle']]);
        $this->assertStringContainsString('Alpha', $html);
        $this->assertStringNotContainsString('Beta', $html);
    }

    public function testBothFieldsOfARangeFilterHaveAnAccessibleName(): void
    {
        foreach (['bootstrap5', 'tailwind', 'w3css'] as $theme) {
            $html = $this->crud()->setTheme($theme)->columns(['name'])->filters(['position'])->displayAs('position', 'Place "A"')->render();

            $dom  = new \DOMDocument();
            @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
            $names = [];

            foreach ($dom->getElementsByTagName('input') as $input) {
                $names[$input->getAttribute('name')] = $input->getAttribute('aria-label');
            }

            $this->assertSame('Place "A": ' . lang('Kpcrudy.from'), $names['f[position][from]'] ?? null, $theme);
            $this->assertSame('Place "A": ' . lang('Kpcrudy.to'), $names['f[position][to]'] ?? null, $theme);
        }
    }

    public function testFilterKeysAreValidated(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->crud()->addFilter('Bad Key', 'x', static fn () => null);
    }

    // ------------------------------------------------------------------
    // 1.3: where(Closure) and 'attrs' of translated fields
    // ------------------------------------------------------------------

    /**
     * Items of the category "Caves" (2) or named Alpha, and only those at position 1: Beta.
     * Alpha is at position 2, so it is visible only if the closure's OR escapes its brackets.
     */
    private function scoped(Crud $crud): Crud
    {
        return $crud->columns(['name'])->fields(['name', 'category_id'])
            ->where('position', 1)
            ->where(static fn (\CodeIgniter\Database\BaseBuilder $b) => $b
                ->whereIn('kx_items.category_id', static fn (\CodeIgniter\Database\BaseBuilder $q) => $q->select('id')->from('kx_categories')->where('name', 'Caves'))
                ->orWhere('kx_items.name', 'Alpha'));
    }

    public function testWhereClosureLimitsTheListAndKeepsItsOrInBrackets(): void
    {
        $html = $this->scoped($this->crud())->render();

        $this->assertStringContainsString('Beta', $html);
        $this->assertStringNotContainsString('Alpha', $html, 'the OR stays inside its brackets');
        $this->assertStringNotContainsString('Gamma', $html);
        $this->assertStringNotContainsString('Delta', $html);

        // Search and export see the same scope
        $this->assertStringNotContainsString('Gamma', $this->scoped($this->crud('items', 'GET', [], ['q' => 'Gam']))->render());
        $csv = (string) $this->scoped($this->crud('items/export'))->render()->getBody();
        $this->assertStringContainsString('Beta', $csv);
        $this->assertStringNotContainsString('Gamma', $csv);
    }

    public function testWhereClosureProtectsShowEditDeleteAndBulkActions(): void
    {
        // Gamma (3) is outside the scope: forged requests change nothing
        $this->assertStringNotContainsString('Gamma', (string) $this->scoped($this->crud('items/show/3'))->render()->getBody());
        $this->scoped($this->crud('items/edit/3', 'POST', ['name' => 'Changed', 'category_id' => '2']))->render();
        $this->scoped($this->crud('items/delete/3', 'POST'))->render();
        $this->scoped($this->crud('items/bulk', 'POST', ['action' => 'delete', 'ids' => ['2', '3']]))->render();

        $this->assertSame('Gamma', $this->db->table('kx_items')->where('id', 3)->get()->getRow()->name);
        $this->assertSame(0, $this->db->table('kx_items')->where('id', 2)->countAllResults(), 'Beta (in scope) was deleted by the bulk action');
    }

    public function testASavedRecordMustStayInsideTheClosureScope(): void
    {
        // Moving Beta to "Castles" would take it out of the scope: the change is rolled back
        $this->scoped($this->crud('items/edit/2', 'POST', ['name' => 'Beta', 'category_id' => '1']))->render();
        $this->assertSame('2', (string) $this->db->table('kx_items')->where('id', 2)->get()->getRow()->category_id);

        $this->scoped($this->crud('items/edit/2', 'POST', ['name' => 'Beta 2', 'category_id' => '2']))->render();
        $this->assertSame('Beta 2', $this->db->table('kx_items')->where('id', 2)->get()->getRow()->name);
    }

    public function testAWhereClosureThatAddsNothingIsIgnored(): void
    {
        $crud = $this->crud()->columns(['name'])->where(static fn (\CodeIgniter\Database\BaseBuilder $b) => null);
        $html = $crud->render();

        foreach (['Alpha', 'Beta', 'Gamma', 'Delta'] as $name) {
            $this->assertStringContainsString($name, $html);
        }

        $this->assertSame(1, $this->crud()->where(static fn ($b) => null)->describe()['whereCallbacks']);
    }

    public function testAttrsOfTranslatedFields(): void
    {
        $form = $this->translated($this->crud('items/add'), ['attrs' => ['title' => ['data-component' => 'app/editor', 'class' => 'ignored', 'name' => 'ignored']]])->render();

        foreach (['en', 'ca'] as $locale) {
            $this->assertMatchesRegularExpression('/<input[^>]*id="kp-tr-' . $locale . '-title"[^>]*class="form-control"[^>]*data-component="app&#x2F;editor"/', $form, "the {$locale} input keeps its attributes and gets the new one");
        }

        $this->assertStringNotContainsString('ignored', $form, 'attrs never replace the library\'s own attributes');

        // A closure receives the locale (and the field)
        $form = $this->translated($this->crud('items/add'), ['attrs' => ['title' => static fn (string $locale, string $field): array => ['data-source' => $field . '-' . $locale]]])->render();
        $this->assertStringContainsString('data-source="title-ca"', $form);
        $this->assertStringContainsString('data-source="title-en"', $form);
    }

    // ------------------------------------------------------------------
    // capture(), describe(), CLI request
    // ------------------------------------------------------------------

    public function testCaptureStopsBeforeAnyOperation(): void
    {
        $crud = Crud::capture(fn () => $this->crud('items/delete/1', 'POST')->setResource('items')->addOperation('archive', static fn () => null)->render());

        $this->assertInstanceOf(Crud::class, $crud);
        $this->assertSame(1, $this->db->table('kx_items')->where('id', 1)->countAllResults(), 'nothing was deleted');

        $description = $crud->describe();
        $this->assertSame('items', $description['resource']);
        $this->assertSame('kx_items', $description['table']);
        $this->assertContains('archive', $description['permissions']);
        $this->assertArrayHasKey('archive', $description['customOperations']);
        $this->assertContains('name', $description['columns']);
        $this->assertSame('relation', $this->crud()->setRelation('category_id', 'kx_categories', 'name')->describe()['types']['category_id']);

        $this->assertNull(Crud::capture(static fn () => null), 'render() never called');

        // After capture() render() works again
        $this->assertIsString($this->crud()->render());
    }

    public function testCaptureControllerRunsAnAction(): void
    {
        $this->crud(); // injects a request
        $crud = Crud::captureController('\\' . CapturedItems::class . '::index');

        $this->assertInstanceOf(Crud::class, $crud);
        $this->assertSame('captured-items', $crud->getResource());
    }

    public function testACrudCanBeBuiltWithACliRequest(): void
    {
        Services::injectMock('request', new CLIRequest(new App()));

        $crud = (new Crud())->setTable('kx_items');

        $this->assertContains('list', $crud->permissionCatalogue());
        $this->assertSame('kx_items', $crud->describe()['table']);
    }

    public function testMakeCrudReadsOptionsFromParams(): void
    {
        // The tests database has a prefix: the command lists the tables with it
        $table = in_array('kx_items', $this->db->listTables(), true) ? 'kx_items' : $this->db->DBPrefix . 'kx_items';
        command("kpcrudy:make {$table} --route admin/kx --controller Admin/Kx --dry-run");
        $output = $this->getStreamFilterBuffer();

        $this->assertStringContainsString("'admin/kx'", $output);
        $this->assertStringContainsString('Controllers\\Admin', $output);
    }

    // ------------------------------------------------------------------
    // Translations: fallbacks, CSV import and export
    // ------------------------------------------------------------------

    private function translated(Crud $crud, array $options = []): Crud
    {
        return $crud->columns(['name', 'title'])->fields(['name', 'title'])
            ->setTranslations('kx_item_translations', 'item_id', 'locale', ['title'], ['en' => 'English', 'ca' => 'Català'], $options + ['listLocale' => 'en']);
    }

    public function testFallbackLocaleFillsMissingTranslations(): void
    {
        $plain = $this->translated($this->crud())->render();
        $this->assertStringContainsString('Title A', $plain);
        $this->assertStringNotContainsString('Només català', $plain);

        $html = $this->translated($this->crud(), ['fallbacks' => ['ca']])->render();
        $this->assertStringContainsString('Title A', $html, 'the list locale wins');
        $this->assertStringNotContainsString('Títol A', $html);
        $this->assertStringContainsString('Només català', $html, 'the fallback fills the gap');

        // Search and sort use the same value
        $found = $this->translated($this->crud('items', 'GET', [], ['q' => 'català']), ['fallbacks' => ['en' => ['ca']]])->render();
        $this->assertStringContainsString('Beta', $found);
        $this->assertStringNotContainsString('Alpha', $found);
        $this->assertStringNotContainsString('Alpha', $this->translated($this->crud('items', 'GET', [], ['q' => 'Títol']), ['fallbacks' => ['ca']])->render(), 'a hidden fallback does not match');

        $sorted = $this->translated($this->crud('items', 'GET', [], ['sort' => 'title', 'dir' => 'asc']), ['fallbacks' => ['ca']])->render();
        $this->assertLessThan(strpos($sorted, 'Title A'), strpos($sorted, 'Només català'));
    }

    public function testTranslatedFieldsAreImportedAndExportedPerLocale(): void
    {
        $crud = new TestableCrud($this->configForTests());
        $this->crud(); // request
        $crud->setTable('kx_items')->fields(['name', 'title'])->enableImport()
            ->setTranslations('kx_item_translations', 'item_id', 'locale', ['title'], ['en' => 'English', 'ca' => 'Català'], ['rules' => ['title' => 'required|max_length[80]']]);

        $file = tempnam(sys_get_temp_dir(), 'kx');
        file_put_contents($file, "name,title:en,Title (Català)\nOmega,Hello,Hola\nSigma,,Només\n");
        $result = $crud->import($file);

        $this->assertSame(1, $result['created'], 'Sigma has no English title (required locale)');
        $omega  = $this->db->table('kx_items')->where('name', 'Omega')->get()->getRow()->id;
        $titles = array_column($this->db->table('kx_item_translations')->where('item_id', $omega)->get()->getResultArray(), 'title', 'locale');
        $this->assertEqualsCanonicalizing(['ca' => 'Hola', 'en' => 'Hello'], $titles);

        // Export with one column per locale
        $csv = (string) $this->crud('items/export')->columns(['name', 'title'])
            ->setTranslations('kx_item_translations', 'item_id', 'locale', ['title'], ['en' => 'English', 'ca' => 'Català'])
            ->exportTranslations()->render()->getBody();
        $this->assertStringContainsString('"Title (English)";"Title (Català)"', $csv);
        $this->assertStringContainsString('"Omega";"Hello";"Hola"', $csv);
    }

    public function testTranslationFiltersRunBeforeValidationAndStorage(): void
    {
        $filter = static fn (string $value, string $locale): string => trim(strip_tags($value)) . ($locale === 'ca' ? ' (ca)' : '');
        $hooked = null;

        $response = $this->translated($this->crud('items/edit/1', 'POST', [
            'name'  => 'Alpha',
            'kp_tr' => ['en' => ['title' => '<script>x</script><b>Clean</b>'], 'ca' => ['title' => 'Net']],
        ]), ['filters' => ['title' => $filter], 'rules' => ['title' => 'required|max_length[80]']])->render();

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $titles = array_column($this->db->table('kx_item_translations')->where('item_id', 1)->get()->getResultArray(), 'title', 'locale');
        $this->assertSame(['ca' => 'Net (ca)', 'en' => 'xClean'], ['ca' => $titles['ca'], 'en' => $titles['en']]);

        // postedTranslations() in a hook sees the filtered values
        $crud = $this->translated($this->crud('items/edit/2', 'POST', ['name' => 'Beta', 'kp_tr' => ['en' => ['title' => '<i>B</i>'], 'ca' => ['title' => '']]]), ['filters' => ['title' => $filter]]);
        $crud->beforeUpdate(function (array $data) use ($crud, &$hooked): array {
            $hooked = $crud->postedTranslations();

            return $data;
        })->render();
        $this->assertSame(['en' => ['title' => 'B'], 'ca' => ['title' => '']], $hooked, 'empty values are not filtered');

        // A filter that empties a required language fails validation; the form shows the filtered value
        $html = $this->translated($this->crud('items/edit/1', 'POST', ['name' => 'Alpha', 'kp_tr' => ['en' => ['title' => '<script></script>'], 'ca' => ['title' => 'Ok<br>']]]), [
            'filters' => ['title' => static fn (string $value): string => strip_tags(preg_replace('#<script>.*?</script>#s', '', $value) ?? '')],
            'rules'   => ['title' => 'required'],
        ])->render();
        $this->assertIsString($html);
        $this->assertStringContainsString('value="Ok"', $html);
        $this->assertSame('xClean', $this->db->table('kx_item_translations')->where(['item_id' => 1, 'locale' => 'en'])->get()->getRow()->title, 'not saved');
    }

    public function testTranslationFiltersRunOnTheCsvImport(): void
    {
        $crud = new TestableCrud($this->configForTests());
        $this->crud(); // request
        $crud->setTable('kx_items')->fields(['name', 'title'])->enableImport()
            ->setTranslations('kx_item_translations', 'item_id', 'locale', ['title'], ['en' => 'English', 'ca' => 'Català'], [
                'required' => ['en'],
                'filters'  => ['title' => static fn (string $value, string $locale): string => strtoupper(strip_tags($value)) . ":{$locale}"],
            ]);

        $file = tempnam(sys_get_temp_dir(), 'kx');
        file_put_contents($file, "name,title:en,title:ca\nOmega,<b>hello</b>,\n");
        $result = $crud->import($file);

        $this->assertSame(1, $result['created'], json_encode($result['errors']));
        $omega  = $this->db->table('kx_items')->where('name', 'Omega')->get()->getRow()->id;
        $titles = array_column($this->db->table('kx_item_translations')->where('item_id', $omega)->get()->getResultArray(), 'title', 'locale');
        $this->assertSame(['en' => 'HELLO:en'], $titles, 'the empty Catalan column stays empty (removed)');
    }

    public function testTranslationFiltersMustBeClosuresOfTranslatedFields(): void
    {
        foreach ([['name' => static fn (string $v): string => $v], ['title' => 'strtoupper']] as $filters) {
            try {
                $this->translated($this->crud(), ['filters' => $filters]);
                $this->fail('no exception');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('setTranslations()', $e->getMessage());
            }
        }

        $this->assertSame(['title'], $this->translated($this->crud(), ['filters' => ['title' => static fn (string $v): string => $v]])->describe()['translations']['filters']);
    }

    // ------------------------------------------------------------------
    // Upload handlers
    // ------------------------------------------------------------------

    public function testUploadHandlerStoresServesAndDeletes(): void
    {
        $png  = tempnam(sys_get_temp_dir(), 'kx');
        $data = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        file_put_contents($png, $data);
        $file = new TestUploadedFile($png, 'me.png', 'image/png', strlen((string) $data), UPLOAD_ERR_OK);

        $config                = $this->configForTests();
        $config->uploadHandler = MemoryUploads::class;

        $response = $this->crud('items/edit/1', 'POST', ['name' => 'Alpha'], [], $config, ['photo' => $file])->fields(['name', 'photo'])->fieldType('photo', 'image')->render();

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('mem/photo/1', $this->db->table('kx_items')->where('id', 1)->get()->getRow()->photo);
        $this->assertSame([['photo', 'edit', 'kx_items']], MemoryUploads::$stored);

        $html = $this->crud('items', 'GET', [], [], $config)->columns(['name', 'photo'])->fieldType('photo', 'image')->render();
        $this->assertStringContainsString('https://cdn.example.com/mem/photo/1', html_entity_decode($html));

        $this->crud('items/delete/1', 'POST', [], [], $config)->fieldType('photo', 'image')->render();
        $this->assertSame(['mem/photo/1'], MemoryUploads::$deleted);
    }

    public function testUploadHandlerCanRejectAFile(): void
    {
        $png  = tempnam(sys_get_temp_dir(), 'kx');
        $data = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        file_put_contents($png, $data);
        $file = new TestUploadedFile($png, 'me.png', 'image/png', strlen((string) $data), UPLOAD_ERR_OK);

        $html = $this->crud('items/edit/2', 'POST', ['name' => 'Beta'], [], null, ['photo' => $file])->fields(['name', 'photo'])
            ->fieldType('photo', 'image', ['handler' => new MemoryUploads(reject: true)])->render();

        $this->assertIsString($html);
        $this->assertStringContainsString('Too big for the bucket', $html);
        $this->assertNull($this->db->table('kx_items')->where('id', 2)->get()->getRow()->photo);
    }

    // ------------------------------------------------------------------
    // Assets, responsive lists
    // ------------------------------------------------------------------

    public function testAssetsInlineOrExternal(): void
    {
        $inline = (new Renderer([], new KpcrudyConfig()))->asset('kpcrudy.js');
        $this->assertStringStartsWith('<script', $inline);
        $this->assertStringContainsString('kpcrudyReady', $inline);

        $config             = new KpcrudyConfig();
        $config->assetsMode = 'external';
        $config->assetsUrl  = '/static/kpcrudy';
        $renderer           = new Renderer([], $config);

        $this->assertMatchesRegularExpression('#^<script[^>]* src="/static/kpcrudy/kpcrudy\.js\?v=[0-9a-f]{10}" defer></script>$#', html_entity_decode($renderer->asset('kpcrudy.js')));
        $this->assertMatchesRegularExpression('#^<link rel="stylesheet"[^>]* href="/static/kpcrudy/kpcrudy\.css\?v=[0-9a-f]{10}">$#', html_entity_decode($renderer->asset('kpcrudy.css')));

        $html = $this->crud('items', 'GET', [], [], $config)->columns(['name'])->render();
        $this->assertStringNotContainsString('kpcrudyReady', $html, 'no inline code');
        $this->assertStringContainsString('/static/kpcrudy/kpcrudy.js', html_entity_decode($html));

        $dir = sys_get_temp_dir() . '/kx-assets-' . bin2hex(random_bytes(3));
        command('kpcrudy:publish assets --path ' . $dir);
        $this->assertFileExists($dir . '/kpcrudy.js');
        $this->assertFileExists($dir . '/kpcrudy-tailwind.css');
    }

    public function testResponsiveListOptions(): void
    {
        $html = $this->crud()->columns(['name', 'position'])
            ->columnPriority(['position' => 3])
            ->rowActionsMenu()
            ->mobileCards()
            ->render();

        $this->assertMatchesRegularExpression('#<th scope="col" class="kp-p3">#', $html);
        $this->assertStringContainsString('data-label="Position"', $html);
        $this->assertStringContainsString('kp-cards', $html);
        $this->assertStringContainsString('<details class="kp-menu">', $html);

        // Only when there are more than N actions (show, edit, delete = 3)
        $this->assertStringNotContainsString('<details class="kp-menu">', $this->crud()->rowActionsMenu(3)->render());
        $this->assertStringContainsString('<details class="kp-menu">', $this->crud()->rowActionsMenu(2)->render());
    }

    // ------------------------------------------------------------------
    // AJAX relations
    // ------------------------------------------------------------------

    private function lookup(Crud $crud): Crud
    {
        return $crud->fields(['name', 'category_id'])->filters(['category_id'])
            ->setRelation('category_id', 'kx_categories', 'name', ['ajax' => true, 'minChars' => 2, 'where' => ['kind' => 'public']]);
    }

    public function testLookupSearchesTheRelation(): void
    {
        $response = $this->lookup($this->crud('items/lookup', 'GET', [], ['field' => 'category_id', 'q' => 'ca']))->render();

        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertSame(['results' => [['id' => '1', 'text' => 'Castles'], ['id' => '2', 'text' => 'Caves']]], json_decode((string) $response->getBody(), true));

        // Too short, outside the relation's where
        $short = $this->lookup($this->crud('items/lookup', 'GET', [], ['field' => 'category_id', 'q' => 'c']))->render();
        $this->assertSame(['results' => []], json_decode((string) $short->getBody(), true));
        $secret = $this->lookup($this->crud('items/lookup', 'GET', [], ['field' => 'category_id', 'q' => 'Secret']))->render();
        $this->assertSame(['results' => []], json_decode((string) $secret->getBody(), true));
    }

    public function testLookupNeedsAFormOrFilterTheUserCanUse(): void
    {
        $this->expectException(\CodeIgniter\Exceptions\PageNotFoundException::class);
        $this->crud('items/lookup', 'GET', [], ['field' => 'category_id', 'q' => 'ca'])
            ->setRelation('category_id', 'kx_categories', 'name', ['ajax' => true])
            ->fields(['name', 'category_id'])->filters([])
            ->unsetAdd()->unsetEdit()
            ->render();
    }

    public function testLookupFieldsAreRenderedAndValidated(): void
    {
        $form = $this->lookup($this->crud('items/edit/1'))->render();
        $this->assertStringContainsString('data-kp-lookup=', $form);
        $this->assertStringContainsString('value="Castles"', $form, 'the current text');
        $this->assertStringNotContainsString('>Caves<', $form, 'no list of every option');

        // A value outside the relation (where) is refused
        $this->lookup($this->crud('items/edit/1', 'POST', ['name' => 'Alpha', 'category_id' => '3']))->render();
        $this->assertSame('1', (string) $this->db->table('kx_items')->where('id', 1)->get()->getRow()->category_id);

        $this->lookup($this->crud('items/edit/1', 'POST', ['name' => 'Alpha', 'category_id' => '2']))->render();
        $this->assertSame('2', (string) $this->db->table('kx_items')->where('id', 1)->get()->getRow()->category_id);

        // Filter
        $list = $this->lookup($this->crud('items', 'GET', [], ['f' => ['category_id' => '2']]))->columns(['name'])->render();
        $this->assertStringContainsString('Alpha', $list);
        $this->assertStringNotContainsString('Gamma', $list);
    }

    // ------------------------------------------------------------------
    // AJAX N-N relations (1.4)
    // ------------------------------------------------------------------

    /**
     * Junction kx_links: each row links an item to a category OR to a note (the other
     * column null), so that two N-N fields share one table.
     */
    private function links(): void
    {
        $forge = \Config\Database::forge($this->DBGroup);
        $forge->dropTable('kx_links', true);
        $forge->addField([
            'id'          => ['type' => 'INTEGER', 'unsigned' => true, 'auto_increment' => true],
            'item_id'     => ['type' => 'INTEGER'],
            'category_id' => ['type' => 'INTEGER', 'null' => true],
            'note_id'     => ['type' => 'INTEGER', 'null' => true],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('kx_links');

        $this->db->table('kx_categories')->insert(['name' => 'Cabins', 'kind' => 'public']); // 4
        $this->db->table('kx_links')->insertBatch([
            ['item_id' => 1, 'category_id' => 1, 'note_id' => null],
            ['item_id' => 1, 'category_id' => 3, 'note_id' => null], // Secret: outside the where
            ['item_id' => 1, 'category_id' => null, 'note_id' => 1],
        ]);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function nn(Crud $crud, array $extra = []): Crud
    {
        return $crud->fields(['name', 'cats', 'notes'])->filters(['cats'])->columns(['name', 'cats'])
            ->setRelationNN('cats', 'kx_links', 'kx_categories', 'item_id', 'category_id', 'name', $extra + ['ajax' => true, 'minChars' => 2, 'where' => ['kind' => 'public']])
            ->setRelationNN('notes', 'kx_links', 'kx_notes', 'item_id', 'note_id', 'text', ['ajax' => true]);
    }

    /**
     * @return list<string>
     */
    private function linkedCategories(int $item): array
    {
        $ids = array_column($this->db->table('kx_links')->where('item_id', $item)->where('category_id IS NOT NULL')->orderBy('category_id')->get()->getResultArray(), 'category_id');

        return array_map('strval', $ids);
    }

    public function testNnLookupFormShowsOnlyTheChosenValues(): void
    {
        $this->links();
        $form = html_entity_decode((string) $this->nn($this->crud('items/edit/1'))->render(), ENT_QUOTES | ENT_HTML5);

        $this->assertStringContainsString('data-kp-multiple="cats[]"', $form);
        $this->assertMatchesRegularExpression('/class="kp-lookup-chip" data-id="1">\s*<span>Castles<\/span>/', $form);
        $this->assertStringContainsString('<input type="hidden" name="cats[]" value="1">', $form);
        $this->assertStringNotContainsString('Caves', $form, 'no list of every option');
        $this->assertStringNotContainsString('Secret', $form, 'a link outside the where is not shown');
        $this->assertStringNotContainsString('<select', substr($form, (int) strpos($form, 'cats')), 'no multiple select');
        $this->assertTrue($this->nn($this->crud())->describe()['relations']['cats']['ajax']);
    }

    public function testNnLookupSearchesWithTheWhereAndExcludesChosenValues(): void
    {
        $this->links();
        $json = fn (array $get): array => json_decode((string) $this->nn($this->crud('items/lookup', 'GET', [], $get))->render()->getBody(), true);

        $this->assertSame([['id' => '4', 'text' => 'Cabins'], ['id' => '1', 'text' => 'Castles'], ['id' => '2', 'text' => 'Caves']], $json(['field' => 'cats', 'q' => 'ca'])['results']);
        $this->assertSame([['id' => '4', 'text' => 'Cabins'], ['id' => '2', 'text' => 'Caves']], $json(['field' => 'cats', 'q' => 'ca', 'exclude' => ['1']])['results']);
        $this->assertSame([], $json(['field' => 'cats', 'q' => 'Secret'])['results'], 'outside the where');
        $this->assertSame([], $json(['field' => 'cats', 'q' => 'c'])['results'], 'minChars');
        $limited = $this->nn($this->crud('items/lookup', 'GET', [], ['field' => 'cats', 'q' => 'ca']), ['limit' => 1])->render();
        $this->assertSame([['id' => '4', 'text' => 'Cabins']], json_decode((string) $limited->getBody(), true)['results'], 'limit');
    }

    public function testNnLookupIsRefusedWithoutAFormOrFilterAndWithoutAjax(): void
    {
        $this->links();

        foreach ([
            fn (): mixed => $this->nn($this->crud('items/lookup', 'GET', [], ['field' => 'cats', 'q' => 'ca']))->filters([])->unsetAdd()->unsetEdit()->render(),
            fn (): mixed => $this->nn($this->crud('items/lookup', 'GET', [], ['field' => 'cats', 'q' => 'ca']), ['ajax' => false])->render(),
            fn (): mixed => $this->nn($this->crud('items/lookup', 'GET', [], ['field' => 'cats', 'q' => 'ca']))->hideFields(['cats'])->filters([])->render(),
        ] as $i => $call) {
            try {
                $call();
                $this->fail("case {$i}: no 404");
            } catch (\CodeIgniter\Exceptions\PageNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testNnLookupSavingChecksTheValuesAndKeepsOtherLinks(): void
    {
        $this->links();

        // Unknown, outside the where, not numeric: a field error, nothing changes
        foreach (['99', '3', 'x'] as $bad) {
            $html = $this->nn($this->crud('items/edit/1', 'POST', ['name' => 'Alpha', 'cats' => ['2', $bad], 'notes' => ['1']]))->render();
            $this->assertIsString($html, $bad);
            $this->assertStringContainsString('is not valid', $html, $bad);
            $this->assertSame(['1', '3'], $this->linkedCategories(1), $bad);
        }

        // Valid: Castles replaced by Caves and Cabins; Secret (outside the where) and the note are kept
        $this->assertInstanceOf(RedirectResponse::class, $this->nn($this->crud('items/edit/1', 'POST', ['name' => 'Alpha', 'cats' => ['2', '4'], 'notes' => ['1']]))->render());
        $this->assertSame(['2', '3', '4'], $this->linkedCategories(1));
        $this->assertSame(1, $this->db->table('kx_links')->where('item_id', 1)->where('note_id', 1)->countAllResults(), 'the other N-N field is untouched');

        // Removing every value keeps the links outside the where
        $this->nn($this->crud('items/edit/1', 'POST', ['name' => 'Alpha', 'notes' => ['1']]))->render();
        $this->assertSame(['3'], $this->linkedCategories(1));

        // max
        $html = $this->nn($this->crud('items/edit/1', 'POST', ['name' => 'Alpha', 'cats' => ['1', '2', '4'], 'notes' => ['1']]), ['max' => 2])->render();
        $this->assertIsString($html);
        $this->assertStringContainsString('at most 2 values', $html);
        $this->assertSame(['3'], $this->linkedCategories(1));

        // A new record
        $this->nn($this->crud('items/add', 'POST', ['name' => 'Omega', 'cats' => ['4']]))->render();
        $omega = (int) $this->db->table('kx_items')->where('name', 'Omega')->get()->getRow()->id;
        $this->assertSame(['4'], $this->linkedCategories($omega));
    }

    public function testNnLookupFiltersAndImports(): void
    {
        $this->links();

        $list = $this->nn($this->crud('items', 'GET', [], ['f' => ['cats' => '1']]))->render();
        $this->assertStringContainsString('Alpha', $list);
        $this->assertStringNotContainsString('Gamma', $list);
        $this->assertStringContainsString('data-kp-lookup=', $list, 'the filter is a search box');

        $crud = new TestableCrud($this->configForTests());
        $this->crud(); // request
        $this->nn($crud->setTable('kx_items'))->enableImport(['fields' => ['name', 'cats']]);
        $file = tempnam(sys_get_temp_dir(), 'kx');
        file_put_contents($file, "name,cats\nSigma,\"caves, 4\"\nTau,Secret\nUpsilon,Nowhere\n");
        $result = $crud->import($file);

        $this->assertSame(1, $result['created'], json_encode($result['errors']));
        $sigma = (int) $this->db->table('kx_items')->where('name', 'Sigma')->get()->getRow()->id;
        $this->assertSame(['2', '4'], $this->linkedCategories($sigma), 'by text (any case) and by id');
        $this->assertSame([3, 4], array_column($result['errors'], 'line'), 'outside the where, unknown');
    }

    // ------------------------------------------------------------------
    // Trees
    // ------------------------------------------------------------------

    public function testTreeOrderIndentationAndCycles(): void
    {
        $tree = static fn (Crud $crud): Crud => $crud->columns(['name'])->fields(['name', 'parent_id'])
            ->setRelation('parent_id', 'kx_items', 'name')
            ->tree('parent_id', ['order' => 'position']);

        $html = $tree($this->crud())->render();
        $positions = array_map(static fn (string $name): int|false => strpos($html, $name), ['Beta', 'Gamma', 'Delta', 'Alpha']);
        $this->assertSame($positions, array_values(array_filter($positions)), 'all shown');
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'Beta, its child Gamma, its grandchild Delta, then Alpha');
        $this->assertSame(3, substr_count($html, 'class="kp-tree-pad"'), 'Gamma 1 + Delta 2');

        // The parent options are in tree order
        $form = $tree($this->crud('items/add'))->render();
        $this->assertStringContainsString('— — Delta', $form);

        // Beta cannot hang from its grandchild Delta, nor from itself
        $tree($this->crud('items/edit/2', 'POST', ['name' => 'Beta', 'parent_id' => '4']))->render();
        $tree($this->crud('items/edit/2', 'POST', ['name' => 'Beta', 'parent_id' => '2']))->render();
        $this->assertNull($this->db->table('kx_items')->where('id', 2)->get()->getRow()->parent_id);

        // Searching shows a flat list
        $this->assertSame(0, substr_count($tree($this->crud('items', 'GET', [], ['q' => 'Delta']))->render(), 'class="kp-tree-pad"'));
    }

    public function testTheCsvImportRefusesParentsThatMakeACycle(): void
    {
        $crud = new TestableCrud($this->configForTests());
        $this->crud(); // request
        $crud->setTable('kx_items')->fields(['id', 'name', 'parent_id'])->columns(['name'])
            ->tree('parent_id')->enableImport(['key' => 'id']);

        // Beta (2) under its grandchild Delta (4); Alpha (1) under itself; Gamma (3) under Alpha: allowed.
        // Then two rows of the same file that close a cycle: Alpha under Gamma (Gamma is now under Alpha).
        $file = tempnam(sys_get_temp_dir(), 'kx');
        file_put_contents($file, "id,name,parent_id\n2,Beta,4\n1,Alpha,1\n3,Gamma,1\n1,Alpha,3\n");
        $result = $crud->import($file, 'upsert');

        $this->assertSame(1, $result['updated'], 'Only Gamma moved: ' . json_encode($result['errors']));
        $this->assertSame(3, $result['skipped']);
        $this->assertSame([2, 3, 5], array_column($result['errors'], 'line'));
        $this->assertStringContainsString('parent', strtolower(json_encode($result['errors'][0]['errors'], JSON_UNESCAPED_UNICODE) ?: ''));

        $parents = array_column($this->db->table('kx_items')->select('id, parent_id')->get()->getResultArray(), 'parent_id', 'id');
        $this->assertNull($parents[2], 'Beta untouched');
        $this->assertNull($parents[1], 'Alpha untouched');
        $this->assertSame(1, (int) $parents[3], 'Gamma moved under Alpha');
    }

    private function configForTests(): KpcrudyConfig
    {
        $config                 = new KpcrudyConfig();
        $config->layout         = false;
        $config->csrfProtection = false;
        $config->checkRoutes    = false;

        return $config;
    }
}

/**
 * Upload handler that keeps the files in memory.
 */
final class MemoryUploads implements UploadHandler
{
    /** @var list<array{0: string, 1: string, 2: string}> */
    public static array $stored = [];

    /** @var list<string> */
    public static array $deleted = [];

    public function __construct(private readonly bool $reject = false)
    {
    }

    public function store(UploadedFile $file, string $field, array $context): string
    {
        if ($this->reject) {
            throw new UploadRejectedException('Too big for the bucket');
        }

        self::$stored[] = [$field, $context['operation'], $context['table']];

        return 'mem/' . $field . '/' . ($context['record']['id'] ?? 'new');
    }

    public function delete(string $stored, string $field, array $context): void
    {
        self::$deleted[] = $stored;
    }

    public function url(string $stored, string $field, array $context): ?string
    {
        return 'https://cdn.example.com/' . $stored;
    }
}

/**
 * Exposes the CSV import without the upload/confirm screens.
 */
final class TestableCrud extends Crud
{
    /**
     * @return array<string, mixed>
     */
    public function import(string $path, string $mode = 'insert'): array
    {
        $this->boot();

        return $this->runImport($path, $mode, 'skip');
    }
}

/**
 * A controller whose action builds and renders a CRUD.
 */
final class CapturedItems extends Controller
{
    public function index(): ResponseInterface|string
    {
        $config         = new KpcrudyConfig();
        $config->layout = false;

        return (new Crud($config))->setTable('kx_items')->setResource('captured-items')->render();
    }
}

/**
 * A request whose uploaded files are given by the test.
 */
final class FakeFilesRequest extends IncomingRequest
{
    /** @var array<string, UploadedFile> */
    public array $fakeFiles = [];

    public function getFile(string $fileID)
    {
        return $this->fakeFiles[$fileID] ?? null;
    }
}

/**
 * An uploaded file that is valid outside a real HTTP upload (is_uploaded_file()).
 */
final class TestUploadedFile extends UploadedFile
{
    public function isValid(): bool
    {
        return true;
    }
}
