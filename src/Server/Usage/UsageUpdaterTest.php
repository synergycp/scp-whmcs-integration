<?php

namespace Scp\Whmcs\Server\Usage;

use PHPUnit\Framework\Attributes\DataProvider;

use Scp\Api\ApiQuery;
use Scp\Api\ApiResponse;
use Scp\Server\Server;
use Scp\Server\ServerRepository;
use Scp\Support\Collection;
use Scp\Whmcs\Api;
use Scp\Whmcs\Database\Database;
use Scp\Whmcs\LogFactory;
use Mockery;
use Scp\Whmcs\Server\Inventory\InventorySynchronizer;
use stdClass;

class UsageUpdaterTest
    extends \TestCase
{
    public function setUp(): void
    {
        $this->updater = new UsageUpdater(
            $this->api = Mockery::mock(Api::class),
            $this->database = Mockery::mock(Database::class),
            $this->log = Mockery::mock(LogFactory::class),
            $this->format = Mockery::mock(UsageFormatter::class),
            $servers = Mockery::mock(ServerRepository::class),
            $inventory = Mockery::mock(InventorySynchronizer::class)
        );

        $inventory->shouldReceive('sync');
        $this->response = Mockery::mock(ApiResponse::class);
        $this->query = Mockery::mock(ApiQuery::class);
        $servers
            ->shouldReceive('query')
            ->once()
            ->andReturn($this->query)
        ;
        $this->query
            ->shouldReceive('where')
            ->withArgs(['billing_integration', 'me'])
            ->andReturn($this->query)
        ;
    }

    public function testRunAndLogErrorsReportsAnyFailure()
    {
        $this->moduleProducts([5]);
        $this->query->shouldReceive('chunk')->andThrow(new \RuntimeException('database unavailable'));
        $this->log
            ->shouldReceive('activity')
            ->once()
            ->with('SynergyCP: Error running usage update: %s', 'database unavailable')
        ;

        $this->assertFalse($this->updater->runAndLogErrors());
    }

    #[DataProvider('dataStatus')]
    public function testRun($isActive, $expectedStatus)
    {
        $this->moduleProducts([5]);
        $this->moduleServices([2], [5], [2]);

        $query = Mockery::mock(Illuminate\Database\Query\Builder::class);
        $this->hosting[] = $query;
        $query->shouldReceive('where')->with('id', 2)->andReturnSelf();
        $query->shouldReceive('whereNotIn')->with('domainstatus', ['Terminated'])->andReturnSelf();
        $query->shouldReceive('whereIn')->with('domainstatus', ['Active', 'Suspended'])->andReturnSelf();
        $query
            ->shouldReceive('update')
            ->with(['bwusage' => 1000, 'bwlimit' => 800])
            ->once()
        ;
        $query
            ->shouldReceive('update')
            ->with(['domainstatus' => $expectedStatus])
            ->once()
        ;

        $this->serversReturned([$this->server(2, $isActive)]);
        $this->log
            ->shouldReceive('activity')
            ->once()
            ->with('SynergyCP: Completed usage update')
        ;

        $this->assertTrue($this->updater->run());
    }

    /**
     * A server whose billing ID matches a service on another module's product,
     * or no service at all, must not be written to.
     */
    public function testRunSkipsServicesThatAreNotOnAModuleProduct()
    {
        $this->moduleProducts([5]);
        // Service 2 is ours; 3886 exists only on another product, so the
        // lookup limited to module products does not return it.
        $this->moduleServices([2, 3886, 9000], [5], [2]);

        $query = Mockery::mock(Illuminate\Database\Query\Builder::class);
        $this->hosting[] = $query;
        $query->shouldReceive('where')->with('id', 2)->andReturnSelf();
        $query->shouldReceive('whereNotIn')->andReturnSelf();
        $query->shouldReceive('whereIn')->andReturnSelf();
        $query->shouldReceive('update')->with(['bwusage' => 1000, 'bwlimit' => 800])->once();
        $query->shouldReceive('update')->with(['domainstatus' => 'Active'])->once();

        $this->serversReturned([
            $this->server(2, true),
            $this->server(3886, true),
            $this->server(9000, false),
            $this->server(null, true),
        ]);
        $this->log
            ->shouldReceive('activity')
            ->once()
            ->with(
                'SynergyCP: Usage update skipped %d server(s) whose billing ID does not match a SynergyCP service in this WHMCS',
                2
            )
        ;
        $this->log->shouldReceive('activity')->once()->with('SynergyCP: Completed usage update');

        $this->assertTrue($this->updater->run());
    }

    public function testRunWritesNothingWhenNoProductUsesTheModule()
    {
        $this->moduleProducts([]);
        // No tblhosting expectations: any service lookup or update fails the test.
        $this->serversReturned([$this->server(2, true)]);
        $this->log->shouldReceive('activity')->once()->with(Mockery::pattern('/skipped/'), 1);
        $this->log->shouldReceive('activity')->once()->with('SynergyCP: Completed usage update');

        $this->assertTrue($this->updater->run());
    }

    /**
     * Queue of query builders returned for tblhosting, in call order.
     */
    private $hosting = [];

    private function moduleProducts(array $ids)
    {
        $products = Mockery::mock(Illuminate\Database\Query\Builder::class);
        $products->shouldReceive('where')->with('servertype', 'synergycp')->once()->andReturnSelf();
        $products->shouldReceive('get')->with(['id'])->once()->andReturn($this->rows($ids));
        $this->database->shouldReceive('table')->with('tblproducts')->once()->andReturn($products);
        $this->database
            ->shouldReceive('table')
            ->with('tblhosting')
            ->andReturnUsing(function () {
                $this->assertNotEmpty($this->hosting, 'Unexpected tblhosting query');

                return count($this->hosting) > 1 ? array_shift($this->hosting) : $this->hosting[0];
            })
        ;
    }

    private function moduleServices(array $billingIds, array $productIds, array $found)
    {
        $lookup = Mockery::mock(Illuminate\Database\Query\Builder::class);
        $lookup->shouldReceive('whereIn')->with('id', $billingIds)->once()->andReturnSelf();
        $lookup->shouldReceive('whereIn')->with('packageid', $productIds)->once()->andReturnSelf();
        $lookup->shouldReceive('get')->with(['id'])->once()->andReturn($this->rows($found));
        $this->hosting[] = $lookup;
    }

    private function rows(array $ids)
    {
        return array_map(function ($id) {
            $row = new stdClass();
            $row->id = $id;

            return $row;
        }, $ids);
    }

    private function server($billingId, $isActive)
    {
        $server = Mockery::mock(Server::class);
        $billing = new stdClass();
        $billing->id = $billingId;
        $usage = new stdClass();
        $usage->used = 600 * 1000;
        $usage->max = 5000 * 1000;
        $access = new stdClass();
        $access->is_active = $isActive;
        $server->shouldReceive('getAttribute')->with('billing')->andReturn($billing);
        $server->shouldReceive('getAttribute')->with('usage')->andReturn($usage);
        $server->shouldReceive('getAttribute')->with('access')->andReturn($access);
        $this->format->shouldReceive('bitsToMB')->with($usage->used, 3)->andReturn(1000);
        $this->format->shouldReceive('bitsToMB')->with($usage->max, 3)->andReturn(800);

        return $server;
    }

    private function serversReturned(array $items)
    {
        $this->query
            ->shouldReceive('chunk')
            ->once()
            ->andReturnUsing(function ($_, $callback) use ($items) {
                $callback(new Collection($items));
            })
        ;
    }

    public static function dataStatus()
    {
        return [
            'active access' => [true, 'Active'],
            'inactive access' => [false, 'Suspended'],
        ];
    }
}
