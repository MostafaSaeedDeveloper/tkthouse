<?php

namespace App\Services\Account;

use App\Models\AccountDeletionRequest;
use App\Models\MobileDevice;
use App\Models\User;
use App\Services\Mobile\MobileTokenIssuer;
use Illuminate\Support\Facades\Log;

/**
 * Records a customer's account deletion request (from the app or from the public web page that Google Play requires).
 * Nothing is erased automatically: orders, invoices and tickets are financial records, so staff process the request
 * under the retention policy (docs/mobile/12 §4). The customer's app sessions end at once and push stops.
 */
class AccountDeletionService
{
    public function request(User $user, string $source, ?string $reason = null): AccountDeletionRequest
    {
        $deletion = AccountDeletionRequest::query()->firstOrCreate(
            ['user_id' => $user->id, 'status' => 'pending'],
            ['email' => $user->email, 'reason' => $reason, 'source' => $source],
        );

        MobileDevice::query()->where('user_id', $user->id)->whereNull('invalidated_at')->update(['invalidated_at' => now()]);
        $user->tokens()->where('name', 'like', MobileTokenIssuer::NAME_PREFIX.'%')->delete();
        Log::notice('Account deletion requested.', ['user_id' => $user->id, 'request_id' => $deletion->id, 'source' => $source]);

        return $deletion;
    }
}
