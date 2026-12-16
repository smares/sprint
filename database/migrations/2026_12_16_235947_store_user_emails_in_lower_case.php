<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Addresses are stored in lower case from now on (User::normalizeEmail()), so that "Max@Firma.de" and "max@firma.de"
     * are one person. Two accounts whose addresses differ only in case would become one address: then nothing is changed
     * and the migration stops with their addresses, for an administrator to merge them first.
     */
    public function up(): void
    {
        $duplicates = DB::table('users')
            ->selectRaw('lower(email) as address')
            ->groupByRaw('lower(email)')
            ->havingRaw('count(*) > 1')
            ->pluck('address');

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException('These addresses belong to more than one account, written differently: '.$duplicates->implode(', ').'. Merge the accounts, then migrate again.');
        }

        DB::table('users')->whereRaw('email <> lower(trim(email))')->update(['email' => DB::raw('lower(trim(email))')]);
        DB::table('users')->whereNotNull('pending_email')->whereRaw('pending_email <> lower(trim(pending_email))')->update(['pending_email' => DB::raw('lower(trim(pending_email))')]);
    }

    /**
     * The original spelling is not kept, and lower case works the same: nothing to undo.
     */
    public function down(): void {}
};
