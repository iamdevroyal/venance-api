<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\WalletRegistry\Models\BlockchainNetwork;
use Illuminate\Database\Seeder;

class BlockchainNetworkSeeder extends Seeder
{
    public function run(): void
    {
        BlockchainNetwork::query()->updateOrCreate(
            ['chain_id' => (int) config('verychain.chain_id', 4613)],
            [
                'code' => 'verychain',
                'name' => (string) config('verychain.network_name', 'Verychain'),
                'native_symbol' => (string) config('verychain.native_symbol', 'VERY'),
                'native_decimals' => (int) config('verychain.native_decimals', 18),
                'rpc_url' => (string) config('verychain.rpc_url', 'https://rpc.verylabs.io'),
                'explorer_url' => (string) config('verychain.veryscan_base_url', 'https://www.veryscan.io'),
                'is_active' => true,
            ],
        );
    }
}
