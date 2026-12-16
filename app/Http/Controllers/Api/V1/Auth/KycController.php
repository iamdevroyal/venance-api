<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Domains\IdentityAccess\Models\KycCase;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class KycController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('customer');

        $cases = KycCase::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->get(['id', 'target_tier', 'status', 'review_notes', 'reviewed_at', 'created_at']);

        return response()->json([
            'kyc_tier' => $user->kyc_tier,
            'cases' => $cases,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'target_tier' => ['required', 'integer', Rule::in([1, 2, 3])],
            'id_type' => ['required', Rule::in(['bvn', 'nin'])],
            'id_number' => ['required', 'digits:11'],
            'date_of_birth' => ['nullable', 'date'],
        ]);

        /** @var User $user */
        $user = $request->user('customer');

        $case = DB::transaction(function () use ($user, $validated): KycCase {
            $profile = $user->profile;
            if ($profile !== null) {
                $hashCol = $validated['id_type'] === 'bvn' ? 'bvn_hash' : 'nin_hash';
                $profile->{$hashCol} = Hash::make($validated['id_number']);
                if (isset($validated['date_of_birth'])) {
                    $profile->date_of_birth = $validated['date_of_birth'];
                }
                $profile->save();
            }

            return KycCase::query()->create([
                'user_id' => $user->id,
                'target_tier' => (int) $validated['target_tier'],
                'status' => 'pending',
                'submitted_payload_encrypted' => json_encode([
                    'id_type' => $validated['id_type'],
                    'id_last4' => substr($validated['id_number'], -4),
                ], JSON_THROW_ON_ERROR),
            ]);
        });

        return response()->json([
            'kyc_case' => [
                'id' => $case->id,
                'target_tier' => $case->target_tier,
                'status' => $case->status,
            ],
        ], Response::HTTP_CREATED);
    }
}
