<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domains\BlockchainGateway\Exceptions\ChainMismatchException;
use App\Domains\BlockchainGateway\Services\VeryChainRpcClient;
use App\Domains\BlockchainGateway\Services\VeryScanClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VeryChainAndVeryScanGatewayTest extends TestCase
{
    public function test_rpc_client_rejects_chain_id_mismatch(): void
    {
        Http::fake([
            'https://rpc.verylabs.io*' => Http::response([
                'jsonrpc' => '2.0',
                'id' => 1,
                'result' => '0x1', // Wrong chain (Ethereum mainnet instead of VeryChain 0x1205)
            ], 200),
        ]);

        $client = new VeryChainRpcClient();

        $this->expectException(ChainMismatchException::class);
        $client->assertChainId();
    }

    public function test_rpc_client_falls_back_on_primary_failure_and_reads_balance(): void
    {
        config()->set('verychain.fallback_rpc_url', 'https://fallback.rpc.example');

        Http::fake([
            'https://rpc.verylabs.io*' => Http::response(['error' => 'upstream'], 503),
            'https://fallback.rpc.example*' => function (Request $request) {
                $method = $request->data()['method'] ?? '';
                $result = match ($method) {
                    'eth_chainId' => '0x1205',
                    'eth_getBalance' => '0xde0b6b3a7640000', // 1 VERY
                    'eth_blockNumber' => '0x6560bb',
                    default => null,
                };

                return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result], 200);
            },
        ]);

        $client = new VeryChainRpcClient();
        $res = $client->getNativeBalance('0xAbCdEf0123456789aBcDeF0123456789AbCdEf01');

        $this->assertSame('1000000000000000000', $res->balance->toWei());
        $this->assertSame(6643899, $res->blockNumber);
        $this->assertSame('https://fallback.rpc.example', $res->provider);
    }

    public function test_veryscan_client_surfaces_stale_flag_on_balancemulti_and_parses_v2_tx(): void
    {
        Http::fake([
            'https://www.veryscan.io/api?*' => Http::response([
                'status' => '1',
                'message' => 'OK',
                'result' => [
                    [
                        'account' => '0xf8c058006918f9a85669c7d27bdefdc8e616e2cf',
                        'balance' => '5000000000000000000',
                        'stale' => true,
                    ],
                ],
            ], 200),
            'https://www.veryscan.io/api/v2/transactions/*' => Http::response([
                'hash' => '0x7ec6226d23f63e6d3b7074b04a05432df4d85f59cf2eba1d9e12b06307516f84',
                'status' => 'ok',
                'result' => 'success',
                'confirmations' => 18,
                'value' => '2000000000000000000',
            ], 200),
        ]);

        $scan = new VeryScanClient();
        $balances = $scan->getMultiBalances(['0xF8C058006918F9A85669C7D27BDEFDC8E616E2CF']);
        $tx = $scan->getTransactionInfo('0x7ec6226d23f63e6d3b7074b04a05432df4d85f59cf2eba1d9e12b06307516f84');

        $this->assertCount(1, $balances);
        $this->assertTrue($balances[0]['stale']);
        $this->assertSame('5000000000000000000', $balances[0]['balance']);
        $this->assertSame('success', $tx['result'] ?? null);
        $this->assertSame(18, $tx['confirmations'] ?? null);
    }
}
