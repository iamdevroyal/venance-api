<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\WalletRegistry\Models\BlockchainNetwork;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class EscrowConfigurationSeeder extends Seeder
{
    public function run(): void
    {
        $network = BlockchainNetwork::query()
            ->where('chain_id', (int) config('verychain.chain_id', 4613))
            ->first();

        if ($network === null) {
            return;
        }

        $address = strtolower((string) config('venance.escrow.shared_address'));

        DB::table('escrow_wallet_configuration')->updateOrInsert(
            ['address' => $address],
            [
                'network_id' => $network->id,
                'label' => 'Venance Shared P2P Escrow Wallet',
                'max_liability_wei' => (string) config('venance.escrow.max_liability_wei', '100000000000000000000000'),
                'current_open_liability_wei' => '0',
                'high_value_threshold_wei' => (string) config('venance.escrow.high_value_threshold_wei', '5000000000000000000000'),
                'is_active' => true,
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
    }
}
