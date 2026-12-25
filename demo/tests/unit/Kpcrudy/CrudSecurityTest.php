<?php

namespace Tests\Kpcrudy;

use CodeIgniter\Config\Services;
use CodeIgniter\Events\Events;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\Filters\CITestStreamFilter;
use CodeIgniter\Test\StreamFilterTrait;
use Config\App;
use Kpcrudy\Config\Kpcrudy as KpcrudyConfig;
use Kpcrudy\Crud;
use Kpcrudy\CsvDownload;
use Kpcrudy\Secret;
use RuntimeException;

/**
 * What the security review of 2026-12-25 corrected: hooks in the transaction, limits, CSV, forged
 * parameters, edits at the same time, refusals and the files of other servers.
 *
 * @internal
 */
final class CrudSecurityTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use StreamFilterTrait;

    protected $migrate = false;

    protected function setUp(): void
    {
        parent::setUp();
        $forge = \Config\Database::forge($this->DBGroup);
        $this->dropTables();
        $forge->addField([
            'id'         => ['type' => 'INTEGER', 'auto_increment' => true],
            'name'       => ['type' => 'VARCHAR', 'constraint' => 60],
            'parent_id'  => ['type' => 'INTEGER', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
            'deleted_at' => ['type' => 'DATETIME', 'null' => true],
        ])->addPrimaryKey('id')->createTable('ks_items');
        $forge->addField(['id' => ['type' => 'INTEGER', 'auto_increment' => true], 'item_id' => ['type' => 'INTEGER']])
            ->addPrimaryKey('id')->addForeignKey('item_id', 'ks_items', 'id')->createTable('ks_uses');
        $this->db->table('ks_items')->insertBatch([['name' => 'One', 'parent_id' => null], ['name' => 'Two', 'parent_id' => 1], ['name' => 'Three', 'parent_id' => 2]]);
        $this->db->query('PRAGMA foreign_keys = ON');
    }

    protected function tearDown(): void
    {
        Events::removeAllListeners('kpcrudy.denied');
        $this->dropTables();
        parent::tearDown();
    }

    private function dropTables(): void
    {
        $forge = \Config\Database::forge($this->DBGroup);
        $forge->dropTable('ks_uses', true);
        $forge->dropTable('ks_items', true);
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $get
     * @param array<string, mixed> $options
     */
    private function crud(string $path = 'items', array $post = [], array $get = [], array $options = []): Crud
    {
        $app     = config(App::class);
        $request = new IncomingRequest($app, new SiteURI($app, $path), null, new UserAgent());
        $request->setMethod($post === [] ? 'GET' : 'POST');
        $request->setGlobal('post', $post);
        $request->setGlobal('get', $get);
        $_GET  = $get;
        $_POST = $post;
        Services::injectMock('request', $request);

        $config = new KpcrudyConfig();

        foreach ($options + ['layout' => false, 'csrfProtection' => false, 'checkRoutes' => false, 'flashKeys' => ['success' => 'ok', 'danger' => 'ko', 'warning' => 'ko', 'details' => 'lines']] as $name => $value) {
            $config->{$name} = $value;
        }

        return (new Crud($config))->setTable('ks_items')->setSubject('item', 'Items')->columns(['name'])->fields(['name']);
    }

    private function rows(): int
    {
        return $this->db->table('ks_items')->countAllResults();
    }

    public function testAChangeIsNotSavedIfItsHookFails(): void
    {
        $fail = static function (): void {
            throw new RuntimeException('The log cannot be written');
        };
        $done = [];
        $note = static function (string $operation, string $id) use (&$done): void {
            $done[] = $operation . ' ' . $id;
        };

        $html = $this->crud('items/add', ['name' => 'New'])->afterInsert($fail)->afterCommit($note)->render();
        $this->assertIsString($html, 'the form again, with what was typed');
        $this->assertStringContainsString('value="New"', $html);
        $this->assertSame(3, $this->rows());

        $this->crud('items/edit/1', ['name' => 'Changed'])->afterWrite($fail)->afterCommit($note)->render();
        $this->assertSame('One', $this->db->table('ks_items')->where('id', 1)->get()->getRow()->name);
        $this->assertSame([], $done);

        // The failure does not spoil the next writes of the request, and afterCommit runs once they are final
        $inside = null;
        $this->crud('items/add', ['name' => 'New'])->afterInsert(function () use (&$inside): void {
            $inside = $this->db->transDepth;
        })->afterCommit(function (string $operation, string $id, array $data) use (&$done): void {
            $done[] = [$operation, $data['name'], $this->db->transDepth];
        })->render();
        $this->assertSame([4, 1, [['insert', 'New', 0]]], [$this->rows(), $inside, $done]);
    }

    public function testOneRecordInUseDoesNotStopTheOthers(): void
    {
        $this->db->table('ks_uses')->insert(['item_id' => 2]);
        $this->db->table('ks_items')->update(['deleted_at' => '2026-01-01 00:00:00'], 'id > 0');
        $this->crud('items/bulk', ['action' => 'purge', 'trash' => '1', 'ids' => ['1', '2', '3']])->render();

        $this->assertSame(['2'], array_map('strval', array_column($this->db->table('ks_items')->get()->getResultArray(), 'id')));
        $this->assertCount(1, session()->getFlashdata('lines'));
    }

    public function testTheTrashIsEmptiedInParts(): void
    {
        for ($i = 0; $i < 7; $i++) {
            $this->db->table('ks_items')->insert(['name' => 'Old ' . $i]);
        }

        $this->db->table('ks_items')->update(['deleted_at' => '2026-01-01 00:00:00'], 'id > 0');
        $this->db->table('ks_uses')->insert(['item_id' => 1]);

        $this->crud('items/emptytrash', ['x' => '1'], [], ['emptyTrashMaxRows' => 4])->render();
        $this->assertSame(7, $this->rows(), 'four looked at, and one is in use');
        $this->assertSame(lang('Kpcrudy.trashNotEmpty', [3]), session()->getFlashdata('ko'));
        $this->crud('items/emptytrash', ['x' => '1'])->render();
        $this->assertSame(1, $this->rows());
    }

    public function testABigTreeIsShownAsAList(): void
    {
        $tree = static fn (Crud $crud): string => $crud->tree('parent_id')->render();
        $this->assertStringContainsString('class="kp-tree-pad"', $tree($this->crud()));
        $flat = $tree($this->crud('items', [], [], ['treeMaxRows' => 2]));
        $this->assertStringNotContainsString('class="kp-tree-pad"', $flat);
        $this->assertStringContainsString('Three', $flat);
    }

    public function testAParentAndItsChildrenAreDeletedFromTheLast(): void
    {
        $order = [];
        $this->crud('items/bulk', ['action' => 'delete', 'ids' => ['1', '3', '2']])->tree('parent_id')->afterDelete(static function (string $id) use (&$order): void {
            $order[] = $id;
        })->render();
        $this->assertSame(['3', '2', '1'], $order);
    }

    public function testTheExportIsAFileWithEveryCellQuoted(): void
    {
        $this->db->table('ks_items')->insertBatch([['name' => 'y,=1+1'], ['name' => '=2+2'], ['name' => 'He said "no"']]);
        $response = $this->crud('items/export')->render();
        $this->assertInstanceOf(CsvDownload::class, $response);
        $csv = $response->getBody();
        $this->assertStringContainsString("\n\"y,=1+1\"\n\"'=2+2\"\n\"He said \"\"no\"\"\"\n", $csv);

        ob_start();
        $response->buildHeaders();
        $response->sendBody();
        $this->assertSame($csv, ob_get_clean());
        $this->assertStringContainsString('text/csv', $response->getHeaderLine('Content-Type'));
        $this->assertMatchesRegularExpression('/attachment; filename="items-\d{8}-\d{6}\.csv"/', $response->getHeaderLine('Content-Disposition'));

        $left = glob(sys_get_temp_dir() . '/kpcrudy-csv-*') ?: [];
        unset($response);
        $this->assertCount(count($left) - 1, glob(sys_get_temp_dir() . '/kpcrudy-csv-*') ?: [], 'the temporary file goes with the answer');
    }

    public function testArraysWhereATextIsExpected(): void
    {
        $this->assertInstanceOf(ResponseInterface::class, $this->crud('items/bulk', ['action' => ['delete'], 'ids' => ['1']])->render());
        $this->assertInstanceOf(ResponseInterface::class, $this->crud('items/add', ['name' => [['a'], 'b']])->render());
        $this->assertSame('b', $this->db->table('ks_items')->orderBy('id', 'desc')->get()->getRow()->name);

        $this->expectException(PageNotFoundException::class);
        $this->crud('items/lookup', [], ['field' => ['name'], 'q' => ['x']])->render();
    }

    public function testAChangeOfSomebodyElseIsNotOverwrittenInSilence(): void
    {
        $form = $this->crud('items/edit/1')->render();
        $this->assertSame(1, preg_match('/name="_kp_record" value="([a-f0-9]{32})"/', $form, $match));
        $this->db->table('ks_items')->where('id', 1)->update(['name' => 'Theirs']);

        $again = $this->crud('items/edit/1', ['name' => 'Mine', '_kp_record' => $match[1]])->render();
        $this->assertIsString($again);
        $this->assertStringContainsString(esc(lang('Kpcrudy.changedMeanwhile')), $again);
        $this->assertStringContainsString('value="Mine"', $again);
        $this->assertSame('Theirs', $this->db->table('ks_items')->where('id', 1)->get()->getRow()->name);

        // Saving again is a decision; a theme without the field, and the option off, do not check it
        preg_match('/name="_kp_record" value="([a-f0-9]{32})"/', $again, $second);
        $this->assertInstanceOf(ResponseInterface::class, $this->crud('items/edit/1', ['name' => 'Mine', '_kp_record' => $second[1]])->render());
        $this->assertInstanceOf(ResponseInterface::class, $this->crud('items/edit/1', ['name' => 'Two'])->render());
        $this->assertInstanceOf(ResponseInterface::class, $this->crud('items/edit/1', ['name' => 'Three', '_kp_record' => $match[1]], [], ['detectChanges' => false])->render());
    }

    public function testRefusalsAreAnnounced(): void
    {
        $denied = [];
        Events::on('kpcrudy.denied', static function (array $event) use (&$denied): void {
            $denied[] = $event;
        });
        $this->crud('items/edit/1')->setPermission('edit', false)->render();
        $this->crud('items/export')->setPermission('export', false)->render();

        $this->assertSame([
            ['resource' => 'ks_items', 'operation' => 'edit', 'record_id' => '1', 'reason' => 'permission'],
            ['resource' => 'ks_items', 'operation' => 'export', 'record_id' => null, 'reason' => 'permission'],
        ], $denied);
    }

    public function testFilesOfOtherServersHaveTheirHash(): void
    {
        foreach (['bootstrap5' => 3, 'w3css' => 2, 'tailwind' => 1] as $theme => $hashes) {
            $html = $this->crud('items', [], [], ['layout' => 'default', 'theme' => $theme])->render();
            $this->assertSame($hashes, substr_count($html, 'integrity="sha384-'), $theme);
        }

        $html = $this->crud('items', [], [], ['layout' => 'default', 'theme' => 'tailwind', 'tailwindCss' => '/css/app.css'])->render();
        $this->assertStringContainsString('href="' . esc('/css/app.css', 'attr') . '"', $html);
        $this->assertStringNotContainsString('cdn.tailwindcss.com', $html);
    }

    public function testAShortEncryptionKeyIsRefused(): void
    {
        $old                      = config('Encryption')->key;
        config('Encryption')->key = 'abc';

        try {
            $this->expectExceptionMessage('16 bytes');
            Secret::key(new KpcrudyConfig(), 'x');
        } finally {
            config('Encryption')->key = $old;
        }
    }

    public function testTheMaskAndCleanupCommands(): void
    {
        $code = Crud::maskId(42, 'ks_items');
        command('kpcrudy:maskid ks_items 42');
        $this->assertStringContainsString($code, $this->getStreamFilterBuffer());
        CITestStreamFilter::$buffer = '';
        command('kpcrudy:unmaskid ks_items ' . $code);
        $this->assertStringContainsString('42', $this->getStreamFilterBuffer());

        $dir = WRITEPATH . 'uploads/kpcrudy-import';
        is_dir($dir) || mkdir($dir, 0700, true);
        file_put_contents($dir . '/old.csv', 'x');
        file_put_contents($dir . '/new.csv', 'x');
        touch($dir . '/old.csv', time() - 7200);
        command('kpcrudy:cleanup');
        $this->assertFileDoesNotExist($dir . '/old.csv');
        $this->assertFileExists($dir . '/new.csv');
        unlink($dir . '/new.csv');
    }
}
