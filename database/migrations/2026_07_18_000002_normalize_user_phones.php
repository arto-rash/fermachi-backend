<?php

use App\Support\AzPhone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Canonicalize existing users.phone to E.164.
 *
 * Accounts created under the email regime stored the phone in whatever shape
 * the member typed ("+994 103120665" with a space, "0103120665", ...). The
 * phone-first switch backfilled phone_verified_at but left those values as-is,
 * so login (which normalizes the input and matched exactly) could not find
 * them. This one-off pass fixes the stored data; the login lookup is also
 * hardened to compare digit-only forms as a backstop.
 */
return new class extends Migration
{
    public function up(): void
    {
        $taken = []; // normalized -> id, to avoid creating a duplicate.
        foreach (DB::table('users')->whereNotNull('phone')->get(['id', 'phone']) as $row) {
            $norm = AzPhone::normalize($row->phone);
            // Leave unparseable numbers alone rather than guess or null them out.
            if ($norm === null) {
                $taken[$this->digits($row->phone)] = $row->id;

                continue;
            }
            // A different row already holds this canonical number: don't collide
            // with the unique index. Leave the later one for a human to resolve.
            $key = $this->digits($norm);
            if (isset($taken[$key])) {
                continue;
            }
            $taken[$key] = $row->id;

            if ($norm !== $row->phone) {
                DB::table('users')->where('id', $row->id)->update(['phone' => $norm]);
            }
        }
    }

    private function digits(string $v): string
    {
        return preg_replace('/\D/', '', $v) ?? '';
    }

    public function down(): void
    {
        // Normalization is not reversible (the original formatting is lost), and
        // the canonical form is strictly better, so this is a no-op.
    }
};
