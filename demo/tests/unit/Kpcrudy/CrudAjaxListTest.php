<?php

namespace Tests\Kpcrudy;

use CodeIgniter\Config\Services;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\Query;
use CodeIgniter\Events\Events;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\App;
use Kpcrudy\Config\Kpcrudy as KpcrudyConfig;
use Kpcrudy\Crud;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * ajaxList(): fragments of the list, deferred filter options and the total
 * without JOINs.
 *
 * @internal
 */
final class CrudAjaxListTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = false;

    /** @var list<string> */
    private static array $queries = [];

    private static bool $listening = false;

    protected function setUp(): void
    {
        parent::setUp();

        $forge = \Config\Database::forge($this->DBGroup);

        foreach (['ka_titles', 'ka_items', 'ka_cats'] as $table) {
            $forge->dropTable($table, true);
        }

        $forge->addField([
            'id'   => ['type' => 'INTEGER', 'auto_increment' => true],
            'name' => ['type' => 'VARCHAR', 'constraint' => 50],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('ka_cats');

        $forge->addField([
            'id'         => ['type' => 'INTEGER', 'auto_increment' => true],
            'name'       => ['type' => 'VARCHAR', 'constraint' => 50],
            'cat_id'     => ['type' => 'INTEGER', 'null' => true],
            'price'      => ['type' => 'INTEGER', 'null' => true],
            'deleted_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('ka_items');

        $forge->addField([
            'id'      => ['type' => 'INTEGER', 'auto_increment' => true],
            'item_id' => ['type' => 'INTEGER'],
            'locale'  => ['type' => 'VARCHAR', 'constraint' => 5],
            'title'   => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('ka_titles');

        $this->db->table('ka_cats')->insertBatch([['name' => 'Castles'], ['name' => 'Caves'], ['name' => 'Churches']]);
        $this->db->table('ka_items')->insertBatch([
            ['name' => 'Alpha', 'cat_id' => 1, 'price' => 10, 'deleted_at' => null],
            ['name' => 'Beta', 'cat_id' => 2, 'price' => 20, 'deleted_at' => null],
            ['name' => 'Gamma', 'cat_id' => 1, 'price' => 30, 'deleted_at' => null],
            ['name' => 'Castle road', 'cat_id' => null, 'price' => 40, 'deleted_at' => null],
            ['name' => 'Old', 'cat_id' => 1, 'price' => 50, 'deleted_at' => '2026-01-01 00:00:00'],
        ]);
        $this->db->table('ka_titles')->insertBatch([
            ['item_id' => 1, 'locale' => 'en', 'title' => 'First'],
            ['item_id' => 2, 'locale' => 'en', 'title' => 'Second'],
        ]);

        if (! self::$listening) {
            Events::on('DBQuery', static function (Query $query): void {
                self::$queries[] = $query->getQuery();
            });
            self::$listening = true;
        }

        self::$queries = [];
    }

    /**
     * @param array<string, mixed> $get
     */
    private function crud(array $get = [], ?string $part = null, string $path = 'items', ?KpcrudyConfig $config = null): Crud
    {
        $app     = config(App::class);
        $request = new IncomingRequest($app, new SiteURI($app, $path), null, new UserAgent());
        $request->setMethod('GET');
        $request->setGlobal('get', $get);
        $_GET = $get;

        if ($part !== null) {
            $request->setHeader('X-Kpcrudy-Part', $part);
        }

        Services::injectMock('request', $request);
        Services::resetSingle('response');

        $config ??= new KpcrudyConfig();
        $config->checkRoutes = false;

        return (new Crud($config))->setTable('ka_items')->setSubject('item', 'Items')
            ->columns(['name', 'cat_id', 'price'])
            ->setRelation('cat_id', 'ka_cats', 'name')
            ->filters(['cat_id', 'price']);
    }

    /**
     * @return array<string, mixed>
     */
    private function state(string $html): array
    {
        $this->assertSame(1, preg_match('/data-kp-fragment="([^"]*)"/', $html, $m));

        return json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true, 512, JSON_THROW_ON_ERROR);
    }

    private function total(string $html): int
    {
        $this->assertSame(1, preg_match('/Records \d+ to \d+ of (\d+)\s*</', $html, $m), $html);

        return (int) $m[1];
    }

    public function testDisabledByDefault(): void
    {
        $html = $this->crud(['q' => 'Alpha'], 'results')->render();

        $this->assertStringContainsString('<html', $html, 'The header does nothing without ajaxList()');
        $this->assertStringNotContainsString('data-kp-ajax="', $html);
        $this->assertStringContainsString('>Churches</option>', $html);
        $this->assertNull($this->crud()->describe()['ajaxList']);
    }

    public function testFragmentHasOnlyTheResults(): void
    {
        $html = $this->crud(['q' => 'Alpha', 'sort' => 'name', 'f' => ['cat_id' => '1']], 'results')->ajaxList()->render();

        $this->assertStringNotContainsString('<html', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<select class="form-select form-select-sm" id="kp-f', $html);
        $this->assertStringContainsString('Alpha', $html);
        $this->assertStringNotContainsString('Gamma', $html);
        $this->assertStringContainsString('no-store', service('response')->getHeaderLine('Cache-Control'));

        $state = $this->state($html);
        $this->assertSame('Alpha', $state['q']);
        $this->assertSame(1, $state['filtersActive']);
        $this->assertContains(['f[cat_id]', '1'], $state['searchHidden']);
        $this->assertContains(['q', 'Alpha'], $state['filterHidden']);
        $this->assertStringContainsString('q=Alpha', $state['export']);
        $this->assertStringContainsString(urlencode('f[cat_id]') . '=1', $state['export']);
        $this->assertStringNotContainsString('cat_id%5D', $state['reset']);

        // The state is remembered, to go back to it after editing
        $this->assertSame(['q' => 'Alpha', 'sort' => 'name', 'dir' => 'asc', 'f' => ['cat_id' => '1']], session('kpcrudy_' . md5(rtrim(site_url('items'), '/')))['query']);
    }

    public function testFragmentDoesNotLoadTheOptionsNorCountTheTrash(): void
    {
        $this->crud(['f' => ['cat_id' => '1']], 'results')->ajaxList()->render();

        foreach (self::$queries as $sql) {
            $this->assertStringNotContainsString('IS NOT NULL', $sql);

            if (str_contains($sql, 'FROM "db_ka_cats"') || str_contains($sql, 'FROM `db_ka_cats`')) {
                $this->assertStringContainsString('WHERE', $sql, 'Only the chosen value');
            }
        }
    }

    public function testOptionsAreDeferredUntilThePanelIsOpened(): void
    {
        $page = $this->crud()->ajaxList()->render();
        $this->assertStringContainsString('data-kp-deferred', explode('<form method="post"', explode('</script>', $page)[1])[0]);
        $this->assertStringNotContainsString('>Churches</option>', $page);
        $this->assertStringContainsString('kp_filters', $page, 'Link for browsers without JavaScript');

        $active = $this->crud(['f' => ['cat_id' => '2']])->ajaxList()->render();
        $this->assertMatchesRegularExpression('/<option value="2" selected>Caves</', $active);
        $this->assertStringNotContainsString('>Churches</option>', $active);
        $this->assertSame(1, $this->total($active));

        self::$queries = [];
        $panel         = $this->crud([], 'filters')->ajaxList()->render();
        $this->assertStringContainsString('>Churches</option>', $panel);
        $this->assertStringNotContainsString('Alpha', $panel);
        $this->assertSame([], array_filter(self::$queries, static fn (string $sql): bool => str_starts_with($sql, 'SELECT') && str_contains($sql, 'ka_items')), 'The records are not queried');

        $this->assertStringContainsString('>Churches</option>', $this->crud(['kp_filters' => '1'])->ajaxList()->render());
    }

    public function testClosureOptionsOfAddFilterAreDeferred(): void
    {
        $calls = 0;
        $build = fn (array $get, ?string $part = null): string => $this->crud($get, $part)
            ->unsetTrash()
            ->addFilter('kind', 'Kind', static fn (BaseBuilder $b, string $v) => $b->where('price >', $v), [
                'options' => static function () use (&$calls): array {
                    $calls++;

                    return ['25' => 'Expensive'];
                },
            ])->ajaxList()->render();

        $this->assertStringNotContainsString('Expensive', $build([]));
        $this->assertSame(0, $calls);
        $this->assertStringContainsString('Expensive', $build([], 'filters'));
        $this->assertSame(3, $this->total($build(['f' => ['kind' => '25']], 'results')) + 1);
        $this->assertSame(4, $this->total($build(['f' => ['kind' => 'wrong']], 'results')), 'Unknown values are ignored');
    }

    public function testInvalidFilterValueIsIgnoredAsInTheFullPage(): void
    {
        foreach ([null, 'results'] as $part) {
            $this->assertSame(4, $this->total($this->crud(['f' => ['cat_id' => '99']], $part)->ajaxList()->render()));
        }
    }

    public function testThePermissionsAreTheSame(): void
    {
        $this->expectException(PageNotFoundException::class);
        $this->crud([], 'results')->ajaxList()->setPermission('list', false)->render();
    }

    public function testSignedListsNeedTheSignatureAndKeepIt(): void
    {
        $config          = new KpcrudyConfig();
        $config->maskKey = str_repeat('k', 32);
        $url             = $this->crud([], null, 'items', $config)->requireSignature('*', 3600)->signedUrl('list');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $signature);

        $html  = $this->crud($signature + ['q' => 'Alpha'], 'results', 'items', $config)->requireSignature('*', 3600)->ajaxList()->render();
        $state = $this->state($html);
        $this->assertSame(1, $this->total($html));
        $this->assertContains('kp_sig', array_column($state['searchHidden'], 0));
        $this->assertStringContainsString('kp_sig=', $state['export']);

        $this->expectException(PageNotFoundException::class);
        $this->crud(['q' => 'Alpha'], 'results', 'items', $config)->requireSignature('*', 3600)->ajaxList()->render();
    }

    public function testAThemeWithItsOwnOldListTemplateKeepsLoadingPages(): void
    {
        $dir = sys_get_temp_dir() . '/kp-old-theme-' . uniqid();
        mkdir($dir);
        file_put_contents($dir . '/list.php', '<div class="kpcrudy">OLD <?= count($filters[0]["options"]) ?> <?= count($rows) ?> <?= $pagination["total"] ?></div>');

        try {
            $config         = new KpcrudyConfig();
            $config->themes = ['old' => $dir];
            $html           = $this->crud([], 'results', 'items', $config)->setTheme('old')->setLayout(false)->ajaxList()->render();
            $this->assertStringContainsString('OLD 3 4 4', $html, 'Whole template, with every option');
        } finally {
            unlink($dir . '/list.php');
            rmdir($dir);
        }
    }

    public function testFilteredHeaderActionsFollowTheList(): void
    {
        $actions = static fn (Crud $crud): Crud => $crud->ajaxList()
            ->addHeaderAction('Report', 'items/report?kind=short#top', ['filtered' => true])
            ->addHeaderAction('Closure', static fn (): string => '/items/closure', ['filtered' => true])
            ->addHeaderAction('Hidden', 'items/hidden', ['filtered' => true, 'visible' => static fn (): bool => false])
            ->addHeaderAction('Plain', 'items/plain');
        $get   = ['q' => 'a', 'f' => ['cat_id' => '1'], 'sort' => 'name', 'dir' => 'desc', 'page' => '1', 'per_page' => '10'];
        $query = 'q=a&sort=name&dir=desc&f%5Bcat_id%5D=1';

        $html  = $actions($this->crud($get))->render();
        $state = $this->state($actions($this->crud($get, 'results'))->render());

        $this->assertStringContainsString('items/report?kind=short&' . $query . '#top', html_entity_decode($html, ENT_QUOTES | ENT_HTML5));
        $this->assertMatchesRegularExpression('#href="[^"]*items(/|&\#x2F;)plain"#', $html);
        $this->assertCount(2, $state['actions']);
        $this->assertStringEndsWith('items/report?kind=short&' . $query . '#top', $state['actions'][0]);
        $this->assertSame('/items/closure?' . $query, $state['actions'][1]);

        // Without conditions the URL is as it was given; the trash has no header actions of its own
        $this->assertSame('/items/closure', $this->state($actions($this->crud([], 'results'))->render())['actions'][1]);
        $this->assertSame([], $this->state($actions($this->crud($get, 'results', 'items/trash'))->render())['actions']);
    }

    public function testOptionsFromTheConfigAndTheCrud(): void
    {
        $config              = new KpcrudyConfig();
        $config->ajaxList    = true;
        $config->ajaxOptions = ['live' => true];

        $this->assertSame(['live' => true, 'minChars' => 2, 'delay' => 400], $this->crud([], null, 'items', $config)->describe()['ajaxList']);
        $this->assertSame(['live' => true, 'minChars' => 3, 'delay' => 400], $this->crud([], null, 'items', $config)->ajaxList(true, ['minChars' => 3])->describe()['ajaxList']);
        $this->assertNull($this->crud([], null, 'items', $config)->ajaxList(false)->describe()['ajaxList']);
        $this->assertFalse($this->crud()->ajaxList()->describe()['ajaxList']['live']);
    }

    #[DataProvider('themes')]
    public function testEveryThemeHasTheMarks(string $theme): void
    {
        $page = $this->crud()->setTheme($theme)->ajaxList()->render();
        $this->assertMatchesRegularExpression('/<div class="kpcrudy" data-kp-ajax="/', $page);
        $this->assertMatchesRegularExpression('/<div data-kp-filters data-kp-deferred>/', $page);
        $this->assertMatchesRegularExpression('/data-kp-filter-count hidden>0</', $page);
        $this->assertStringContainsString('<div data-kp-results>', $this->crud([], 'results')->setTheme($theme)->ajaxList()->render());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function themes(): array
    {
        return ['bootstrap5' => ['bootstrap5'], 'w3css' => ['w3css'], 'tailwind' => ['tailwind']];
    }

    public function testInvalidUtf8InTheSearchDoesNotBreakTheList(): void
    {
        $this->state($this->crud(['q' => "\xff"], 'results')->ajaxList()->render());
    }

    // ------------------------------------------------------------------
    // Total without JOINs (every CRUD)
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $get
     */
    #[DataProvider('counts')]
    public function testTotalJoinsOnlyWhenNeeded(array $get, bool $join, int $total, ?\Closure $setup = null): void
    {
        $crud = $this->crud($get)->setLayout(false)->unsetTrash();

        if ($setup !== null) {
            $setup($crud);
        }

        $html   = $crud->render();
        $counts = array_values(array_filter(self::$queries, static fn (string $sql): bool => stripos($sql, 'COUNT(') !== false));

        $this->assertCount(1, $counts);
        $this->assertSame($join, stripos($counts[0], 'JOIN') !== false, $counts[0]);
        $this->assertSame($total, $this->total($html));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool, 2: int, 3?: \Closure}>
     */
    public static function counts(): array
    {
        $titles = static fn (Crud $c) => $c->setTranslations('ka_titles', 'item_id', 'locale', ['title'], ['en' => 'English'])->columns(['name', 'title'])->filters(['title']);

        return [
            'no conditions'          => [[], false, 4],
            'filters'                => [['f' => ['cat_id' => '1', 'price' => ['from' => '20']]], false, 1],
            'where on the table'     => [[], false, 2, static fn (Crud $c) => $c->where('price >=', 30)],
            'where on a relation'    => [[], true, 2, static fn (Crud $c) => $c->where('kr_cat_id.name', 'Castles')],
            'where closure'          => [[], true, 2, static fn (Crud $c) => $c->where(static fn (BaseBuilder $b) => $b->where('ka_items.cat_id', 1))],
            'search in a relation'   => [['q' => 'Castle'], true, 3],
            'search in own columns'  => [['q' => 'Castle'], false, 1, static fn (Crud $c) => $c->searchFields(['name'])],
            'searchCallback'         => [['q' => 'Castle'], true, 3, static fn (Crud $c) => $c->searchFields(['name'])->searchCallback(static fn (BaseBuilder $b) => $b->orWhere('kr_cat_id.name', 'Castles'))],
            'own filter'             => [['f' => ['x' => 'Castles']], true, 2, static fn (Crud $c) => $c->addFilter('x', 'X', static fn (BaseBuilder $b, string $v) => $b->where('kr_cat_id.name', $v))],
            'translations'           => [[], false, 4, $titles],
            'filter on a translation' => [['f' => ['title' => 'First']], true, 1, $titles],
        ];
    }
}
