<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\IdentityAccess\Enums\StaffRole;
use App\Domains\IdentityAccess\Models\StaffUser;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class BootstrapStaffCommand extends Command
{
    protected $signature = 'venance:staff-bootstrap
        {email : Staff email address}
        {--name=Venance Admin : Display name}
        {--role=super_admin : Staff role (support_agent, dispute_officer, compliance_officer, finance_operator, risk_officer, admin, super_admin)}
        {--password= : Initial password (generated if omitted)}
        {--enable-mfa : Generate and enable Base32 TOTP MFA secret immediately}';

    protected $description = 'Create or update a staff user and optionally enroll TOTP MFA for production bootstrap.';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $roleValue = strtolower(trim((string) $this->option('role')));
        $role = StaffRole::tryFrom($roleValue);

        if ($role === null) {
            $this->error("Invalid staff role: {$roleValue}");

            return self::FAILURE;
        }

        $password = (string) ($this->option('password') ?: Str::password(16));
        $staff = StaffUser::query()->where('email', $email)->first();

        if ($staff === null) {
            $staff = new StaffUser();
            $staff->email = $email;
        }

        $staff->name = trim((string) $this->option('name'));
        $staff->role = $role;
        $staff->is_active = true;
        if ($this->option('password') !== null || ! $staff->exists) {
            $staff->password = $password;
        }

        $otpauthUri = null;
        if ($this->option('enable-mfa')) {
            $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
            $secret = '';
            for ($i = 0; $i < 32; $i++) {
                $secret .= $alphabet[random_int(0, 31)];
            }
            $staff->totp_secret = $secret;
            $staff->totp_enabled_at = now();
            $issuer = rawurlencode('Venance Admin');
            $account = rawurlencode($email);
            $otpauthUri = "otpauth://totp/{$issuer}:{$account}?secret={$secret}&issuer={$issuer}&digits=6&period=30";
        }

        $staff->save();

        $this->info("Staff account ready: {$staff->email} ({$staff->role->value})");
        if (! $this->option('password') && $staff->wasRecentlyCreated) {
            $this->line("Generated password: {$password}");
        }
        if ($otpauthUri !== null) {
            $this->line("TOTP Secret: {$staff->totp_secret}");
            $this->line("OTPAuth URI: {$otpauthUri}");
        }

        return self::SUCCESS;
    }
}
