<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * One-time consolidation: the old code created one conversation per booking,
     * so two people who transacted several times ended up with several separate
     * chat boxes. Merge them into a single thread per user-pair (keeping the
     * oldest), moving all messages and re-pointing every booking at the keeper,
     * so the whole history between two users lives in one place.
     */
    public function up(): void
    {
        // Originating-booking principal pair, used to group threads even when an
        // old thread also had an operator participant.
        $bookings = DB::table('bookings')
            ->select('id', 'customer_id', 'provider_id')
            ->get()
            ->keyBy('id');

        $signatureFor = function ($conversation) use ($bookings): ?string {
            $ids = [];
            if ($conversation->booking_id && isset($bookings[$conversation->booking_id])) {
                $b = $bookings[$conversation->booking_id];
                $ids = [$b->customer_id, $b->provider_id];
            } else {
                $ids = DB::table('conversation_participants')
                    ->where('conversation_id', $conversation->id)
                    ->pluck('user_id')
                    ->all();
            }
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            sort($ids);

            return $ids ? implode('-', $ids) : null;
        };

        $keepers = [];   // signature => keeper conversation id
        $pairOf = [];    // keeper id => principal user ids

        foreach (DB::table('conversations')->orderBy('id')->get() as $conversation) {
            $sig = $signatureFor($conversation);
            if ($sig === null) {
                continue;
            }

            if (! isset($keepers[$sig])) {
                $keepers[$sig] = $conversation->id;
                $pairOf[$conversation->id] = array_map('intval', explode('-', $sig));
                continue;
            }

            $keeper = $keepers[$sig];
            DB::table('messages')->where('conversation_id', $conversation->id)->update(['conversation_id' => $keeper]);
            DB::table('bookings')->where('conversation_id', $conversation->id)->update(['conversation_id' => $keeper]);
            DB::table('conversation_participants')->where('conversation_id', $conversation->id)->delete();
            DB::table('conversations')->where('id', $conversation->id)->delete();
        }

        // Keepers should hold exactly their principal pair, so future bookings
        // between the same two users reuse the thread (matches ensureConversation).
        foreach ($pairOf as $keeperId => $ids) {
            if (count($ids) < 2) {
                continue;
            }
            DB::table('conversation_participants')
                ->where('conversation_id', $keeperId)
                ->whereNotIn('user_id', $ids)
                ->delete();
            foreach ($ids as $uid) {
                $exists = DB::table('conversation_participants')
                    ->where('conversation_id', $keeperId)
                    ->where('user_id', $uid)
                    ->exists();
                if (! $exists) {
                    DB::table('conversation_participants')->insert([
                        'conversation_id' => $keeperId,
                        'user_id' => $uid,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }

        DB::statement(
            'UPDATE conversations SET last_message_at = '
            .'(SELECT MAX(created_at) FROM messages WHERE messages.conversation_id = conversations.id) '
            .'WHERE EXISTS (SELECT 1 FROM messages WHERE messages.conversation_id = conversations.id)'
        );
    }

    public function down(): void
    {
        // Irreversible data consolidation.
    }
};
