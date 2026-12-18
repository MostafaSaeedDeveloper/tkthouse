<?php

namespace App\Services\Account;

use App\Models\AccountDeletionRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Carries out an approved deletion: erases what is only needed while the account exists, anonymises personal data
 * on records that must be kept, and redacts the customer's identifiers from retained text and JSON.
 *
 * MUST run inside the caller's database transaction (AccountDeletionWorkflow::complete): any failure rolls back
 * everything. Uses plain queries on purpose: no model events, observers, activity logging or e-mails are triggered
 * on orders, tickets or payments. The data matrix is AccountDeletionAnalyzer::matrix().
 */
class AccountDeletionProcessor
{
    public const DELETED_DOMAIN = 'deleted.invalid';

    /** @return array<string, int|string> counts per category, stored on the request as its result */
    public function process(AccountDeletionRequest $request, array $scope): array
    {
        $user = $scope['user'];
        $redactor = new PersonalDataRedactor($this->identifiers($scope));
        $result = [];
        $now = now();

        // 1. The login account: anonymised, deactivated, unusable. The row stays because orders reference it.
        if ($user) {
            $tag = $user->id.'-'.Str::lower(Str::random(8));
            DB::table('users')->where('id', $user->id)->update([
                'name' => 'Deleted customer',
                'username' => 'deleted-'.$tag,
                'email' => 'deleted-'.$tag.'@'.self::DELETED_DOMAIN,
                'phone' => null,
                'password' => bcrypt(Str::random(64)),
                'remember_token' => null,
                'email_verified_at' => null,
                'passwordless_since' => null,
                'profile_image' => null,
                'last_login_ip' => null,
                'affiliate_code' => null,
                'affiliate_target_url' => null,
                'is_active' => false,
                'updated_at' => $now,
            ]);
            $result['account'] = 'anonymised';
            $result['profile_image'] = (string) ($user->profile_image ?? '');

            $result['app_tokens_deleted'] = DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $user->id)->delete();
            $result['devices_deleted'] = DB::table('mobile_devices')->where('user_id', $user->id)->delete();
            DB::table('mobile_notification_preferences')->where('user_id', $user->id)->delete();
            DB::table('mobile_push_deliveries')->where('user_id', $user->id)->delete();
            DB::table('mobile_checkout_requests')->where('user_id', $user->id)->delete();
            if (DB::getSchemaBuilder()->hasTable('sessions')) {
                $result['web_sessions_deleted'] = DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            DB::table('notifications')->where('notifiable_type', User::class)->where('notifiable_id', $user->id)->delete();
            DB::table('model_has_roles')->where('model_type', User::class)->where('model_id', $user->id)->delete();
            DB::table('model_has_permissions')->where('model_type', User::class)->where('model_id', $user->id)->delete();
        }
        if ($scope['emails'] !== []) {
            DB::table('password_reset_tokens')->whereIn(DB::raw('LOWER(email)'), $scope['emails'])->delete();
        }

        // 2. Buyer records (shared by e-mail): kept for the orders, without contact details.
        foreach ($scope['customer_ids'] as $customerId) {
            DB::table('customers')->where('id', $customerId)->update([
                'first_name' => 'Deleted', 'last_name' => 'customer',
                'email' => 'deleted-c'.$customerId.'@'.self::DELETED_DOMAIN, 'phone' => null, 'address' => null, 'updated_at' => $now,
            ]);
        }
        $result['customers_anonymised'] = count($scope['customer_ids']);

        // 3. Ticket holders: on the customer's orders, and the customer as holder elsewhere (events are over: see blockers).
        $holder = ['holder_name' => 'Deleted', 'holder_email' => 'deleted@'.self::DELETED_DOMAIN, 'holder_phone' => null];
        $items = array_merge($scope['item_ids'], $scope['holder_elsewhere']['items']);
        $tickets = array_merge($scope['ticket_ids'], $scope['holder_elsewhere']['tickets']);
        $issued = array_merge($scope['issued_ticket_ids'], $scope['holder_elsewhere']['issued']);
        foreach (array_chunk($items, 500) as $ids) {
            DB::table('order_items')->whereIn('id', $ids)->update($holder + ['holder_gender' => null, 'holder_social_profile' => null, 'updated_at' => $now]);
        }
        foreach (array_chunk($tickets, 500) as $ids) {
            DB::table('tickets')->whereIn('id', $ids)->update($holder + ['holder_gender' => null, 'updated_at' => $now]);
        }
        foreach (array_chunk($issued, 500) as $ids) {
            DB::table('issued_tickets')->whereIn('id', $ids)->update($holder + ['updated_at' => $now]);
        }
        $result['holders_anonymised'] = count($items) + count($tickets) + count($issued);

        // 4. Retained financial, door and audit records: identifiers redacted from text and JSON.
        $result['records_redacted'] = $this->redactRetained($scope, $redactor, $tickets);

        // 5. This and earlier deletion requests by the same person: e-mail kept only masked (+ hash), text redacted.
        $this->minimiseRequests($request, $redactor);
        $result['orders_retained'] = count($scope['order_ids']);
        $result['payments_retained'] = count($scope['attempt_ids']);

        return $result;
    }

    /** Masks the e-mail on every request of this person and redacts their free text and review notes. */
    private function minimiseRequests(AccountDeletionRequest $request, PersonalDataRedactor $redactor): void
    {
        $requests = AccountDeletionRequest::query()
            ->where(fn ($q) => $q->where('id', $request->id)
                ->when($request->user_id, fn ($q) => $q->orWhere('user_id', $request->user_id))
                ->when($request->email_hash, fn ($q) => $q->orWhere('email_hash', $request->email_hash)))
            ->get();
        foreach ($requests as $r) {
            DB::table('account_deletion_requests')->where('id', $r->id)->update([
                'email' => $r->maskedEmail(),
                'reason' => $redactor->text($r->reason),
                'decision_note' => $redactor->text($r->decision_note),
                'hold_reason' => $redactor->text($r->hold_reason),
            ]);
            foreach (DB::table('account_deletion_request_events')->where('account_deletion_request_id', $r->id)->get(['id', 'note', 'meta']) as $e) {
                DB::table('account_deletion_request_events')->where('id', $e->id)->update([
                    'note' => $redactor->text($e->note),
                    'meta' => $e->meta === null ? null : json_encode($redactor->value(json_decode($e->meta, true)), JSON_UNESCAPED_UNICODE),
                ]);
            }
        }
    }

    private function redactRetained(array $scope, PersonalDataRedactor $redactor, array $ticketIds): int
    {
        if ($redactor->isEmpty()) {
            return 0;
        }
        $orders = $scope['order_ids'];
        $count = 0;
        $count += $this->redactColumns('orders', $orders, ['invoice_snapshot'], $redactor);
        $count += $this->redactColumns('payment_attempts', $scope['attempt_ids'], ['meta', 'routing_snapshot', 'failure_reason'], $redactor);
        $count += $this->redactWhere('payment_refunds', 'order_id', $orders, ['meta', 'reason', 'internal_notes', 'effects_note', 'failure_reason'], $redactor);
        $count += $this->redactWhere('webhook_events', 'order_id', $orders, ['payload', 'error'], $redactor);
        $count += $this->redactWhere('webhook_events', 'payment_attempt_id', $scope['attempt_ids'], ['payload', 'error'], $redactor);
        $count += $this->redactWhere('external_transactions', 'matched_attempt_id', $scope['attempt_ids'], ['customer_label', 'snapshot'], $redactor);
        $count += $this->redactWhere('checkout_routings', 'consumed_order_id', $orders, ['snapshot'], $redactor);
        $count += $this->redactWhere('order_assignments', 'order_id', $orders, ['reason', 'meta'], $redactor);
        $count += $this->redactWhere('scan_logs', 'ticket_id', $ticketIds, ['payload'], $redactor);

        // Audit history about the customer, their orders and tickets.
        $subjects = [[User::class, $scope['user'] ? [$scope['user']->id] : []], [\App\Models\Order::class, $orders],
            [\App\Models\Customer::class, $scope['customer_ids']], [\App\Models\Ticket::class, $ticketIds]];
        foreach ($subjects as [$type, $ids]) {
            foreach (array_chunk($ids, 500) as $chunk) {
                $rows = DB::table('activity_log')->where('subject_type', $type)->whereIn('subject_id', $chunk)->get(['id', 'description', 'properties']);
                $count += $this->redactRows('activity_log', $rows, ['description', 'properties'], $redactor);
            }
        }

        // Staff bell notifications that mention these orders ("New order · <customer name>").
        foreach (array_chunk($orders, 200) as $chunk) {
            $rows = DB::table('notifications')->where(function ($q) use ($chunk) {
                foreach ($chunk as $id) {
                    $q->orWhere('data', 'like', '%/orders/'.$id.'"%')->orWhere('data', 'like', '%\/orders\/'.$id.'"%');
                }
            })->get(['id', 'data']);
            $count += $this->redactRows('notifications', $rows, ['data'], $redactor);
        }

        return $count;
    }

    private function redactColumns(string $table, array $ids, array $columns, PersonalDataRedactor $redactor): int
    {
        return $this->redactWhere($table, 'id', $ids, $columns, $redactor);
    }

    private function redactWhere(string $table, string $key, array $ids, array $columns, PersonalDataRedactor $redactor): int
    {
        if ($ids === [] || ! DB::getSchemaBuilder()->hasTable($table)) {
            return 0;
        }
        $columns = array_values(array_filter($columns, fn ($c) => DB::getSchemaBuilder()->hasColumn($table, $c)));
        if ($columns === []) {
            return 0;
        }
        $count = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = DB::table($table)->whereIn($key, $chunk)->get(array_merge(['id'], $columns));
            $count += $this->redactRows($table, $rows, $columns, $redactor);
        }

        return $count;
    }

    private function redactRows(string $table, iterable $rows, array $columns, PersonalDataRedactor $redactor): int
    {
        $count = 0;
        foreach ($rows as $row) {
            $changes = [];
            foreach ($columns as $column) {
                $raw = $row->{$column} ?? null;
                if (! is_string($raw) || $raw === '' || ! $redactor->contains($raw)) {
                    continue;
                }
                $decoded = json_decode($raw, true);
                $changes[$column] = is_array($decoded)
                    ? json_encode($redactor->value($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : $redactor->text($raw);
            }
            if ($changes !== []) {
                DB::table($table)->where('id', $row->id)->update($changes);
                $count++;
            }
        }

        return $count;
    }

    /** @return list<string> every name, e-mail and phone we know belongs to the customer (and the holders being anonymised). */
    public function identifiers(array $scope): array
    {
        $values = $scope['emails'];
        if ($u = $scope['user']) {
            array_push($values, $u->email, $u->phone, $u->username, $u->name, (string) $u->last_login_ip);
        }
        foreach (DB::table('customers')->whereIn('id', $scope['customer_ids'])->get(['first_name', 'last_name', 'email', 'phone', 'address']) as $c) {
            array_push($values, trim($c->first_name.' '.$c->last_name), $c->email, $c->phone, $c->address);
        }
        $holderRows = fn (string $t, array $ids) => $ids === [] ? collect() : DB::table($t)->whereIn('id', $ids)->get(['holder_name', 'holder_email', 'holder_phone']);
        foreach ([['order_items', array_merge($scope['item_ids'], $scope['holder_elsewhere']['items'])],
            ['tickets', array_merge($scope['ticket_ids'], $scope['holder_elsewhere']['tickets'])],
            ['issued_tickets', array_merge($scope['issued_ticket_ids'], $scope['holder_elsewhere']['issued'])]] as [$t, $ids]) {
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach ($holderRows($t, $chunk) as $h) {
                    array_push($values, $h->holder_name, $h->holder_email, $h->holder_phone);
                }
            }
        }

        // Generic placeholders and very common words are never treated as identifiers.
        $ignore = ['deleted', 'customer', 'guest', 'n/a', 'none', 'null', 'deleted customer'];

        return array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $values),
            fn ($v) => $v !== '' && ! in_array(mb_strtolower($v), $ignore, true) && ! str_ends_with(mb_strtolower($v), '@'.self::DELETED_DOMAIN))));
    }
}
