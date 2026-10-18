<?php

namespace Database\Seeders;

use App\Enums\ApprovalState;
use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Equipment;
use App\Models\Farm;
use App\Models\JobOffer;
use App\Models\OperatorInvite;
use App\Models\OperatorProfile;
use App\Models\OwnerProfile;
use App\Models\Payment;
use App\Models\Review;
use App\Models\User;
use App\Support\BookingConversation;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * Demo tractor side (FLOWS.md "Traktor işi"), on top of DemoDataSeeder's
 * members:
 *  - Üzv 3 and Üzv 1: approved owners with priced tractors near Şəki;
 *  - Üzv 4 (501000004 / password): an approved operator;
 *  - one owner and one operator waiting for an admin;
 *  - Üzv 2's tractor jobs in every stage, from open with offers to settled
 *    with a refund, plus one from last year for planning.
 *
 * Dates are relative to today. Safe to re-run: accounts are updated in place
 * and the jobs are only made once.
 *
 *   php artisan db:seed --class=TractorDemoSeeder
 */
class TractorDemoSeeder extends Seeder
{
    private Carbon $today;

    /** @var array<string, int> */
    private array $cat;

    public function run(): void
    {
        $farmer = User::where('email', 'uzv2@fermachi.test')->first();
        $owner = User::where('email', 'uzv3@fermachi.test')->first();
        $owner2 = User::where('email', 'uzv1@fermachi.test')->first();
        $farm = $farmer ? Farm::where('user_id', $farmer->id)->first() : null;
        if (! $farmer || ! $owner || ! $owner2 || ! $farm) {
            $this->command?->warn('TractorDemoSeeder needs DemoDataSeeder first.');

            return;
        }
        $this->today = Carbon::now('Asia/Baku')->startOfDay();
        $this->cat = Category::pluck('id', 'slug')->all();
        $tractorType = $this->cat['tractor'];

        // ---- Owners and their tractors (near Üzv 2's farm in Şəki).
        $this->approveOwner($owner, 'Üzv 3 Aqro MMC', '1401234567');
        $this->approveOwner($owner2, 'Mavi Nəhəng MMC', '1407654321');
        $jd = Equipment::where('user_id', $owner->id)->where('name', 'John Deere 6155M')->first()
            ?? Equipment::create(['user_id' => $owner->id, 'category_id' => $tractorType, 'name' => 'John Deere 6155M']);
        $jd->update([
            'make' => 'John Deere', 'model' => '6155M', 'year' => 2019, 'horsepower' => 155, 'plate_number' => '10-AA-155',
            'base_lat' => 41.2000, 'base_lng' => 47.1500, 'service_radius_km' => 60, 'ha_per_day' => 25,
        ]);
        // Demo photos from public/seed, so offers and job screens show faces
        // and tractors (E · Tarla is photo-led).
        $seed = fn (string $file) => rtrim((string) config('app.url'), '/').'/seed/'.$file;
        $jd->update(['photos' => [$seed('tractor-1.jpg')]]);
        $owner->update(['avatar_url' => $owner->avatar_url ?? $seed('service-2.jpg')]);
        $this->works($jd, ['primary-ploughing' => [64, 25], 'second-ploughing' => [52, 25], 'harrow' => [30, 35], 'cultivation' => [22, 40]]);
        $mtz = Equipment::firstOrCreate(
            ['user_id' => $owner2->id, 'name' => 'MTZ Belarus 1221'],
            ['category_id' => $tractorType],
        );
        $mtz->update([
            'make' => 'MTZ', 'model' => 'Belarus 1221', 'year' => 2016, 'horsepower' => 130, 'plate_number' => '10-BB-221',
            'base_lat' => 41.0500, 'base_lng' => 47.3000, 'service_radius_km' => 50, 'ha_per_day' => 20,
        ]);
        $mtz->update(['photos' => [$seed('tractor-2.jpg')]]);
        $this->works($mtz, ['primary-ploughing' => [62, 20], 'chisel' => [20, 30]]);
        $owner2->forceFill(['tractor_strikes' => 1])->save();

        // ---- Operators: one approved, one waiting; and an owner waiting.
        $operator = $this->member('uzv4@fermachi.test', '+994501000004', 'Üzv 4', ['is_farmer' => false]);
        $operator->update(['avatar_url' => $operator->avatar_url ?? $seed('tractor-2.jpg')]);
        $operator->forceFill(['is_operator' => true, 'operator_status' => ApprovalState::Approved, 'operator_reviewed_at' => now()])->save();
        $this->operatorProfile($operator, 7, 'AZ-440011', 41.1800, 47.1900);
        $applicant = $this->member('operator-namized@fermachi.test', '+994501000005', 'Namizəd Operator', ['is_farmer' => false]);
        $applicant->forceFill(['is_operator' => true, 'operator_status' => ApprovalState::Pending])->save();
        $this->operatorProfile($applicant, 3, 'AZ-550022', 41.1000, 47.1000);
        $ownerApplicant = $this->member('sahib-namized@fermachi.test', '+994501000006', 'Namizəd Sahib', []);
        // The common case: a villager with one tractor who drives it, applying
        // as a person (FIN) with the licence on the same form.
        $ownerApplicant->forceFill([
            'is_tractor_owner' => true, 'owner_status' => ApprovalState::Pending,
            'is_operator' => true, 'operator_status' => ApprovalState::Pending,
        ])->save();
        OwnerProfile::updateOrCreate(['user_id' => $ownerApplicant->id], ['kind' => OwnerProfile::PERSON, 'fin' => '5HK2L7P', 'drives_self' => true]);
        $this->operatorProfile($ownerApplicant, 12, 'AZ-660033', 40.9800, 47.8500);

        if (Booking::where('kind', BookingKind::TractorJob->value)->where('customer_id', $farmer->id)->exists()) {
            $this->command?->info('Tractor demo jobs already there.');

            return;
        }

        $base = fn (string $work, float $ha, int $from, int $to, array $extra = []) => $this->job($farmer, $farm, $work, $ha, $from, $to, $extra);

        // Open, two offers to compare.
        $open = $base('primary-ploughing', 12.5, 20, 34, ['price_min_per_ha' => 57, 'price_max_per_ha' => 77]);
        $this->offer($open, $owner, $jd, 64, 22, 23, 'Səhər 7-də başlayırıq');
        $this->offer($open, $owner2, $mtz, 62, 25, 26);
        // Open, nobody yet.
        $base('cultivation', 8, 40, 50, ['price_min_per_ha' => 18, 'price_max_per_ha' => 26]);

        // Won, no operator yet: an invite is out.
        $needs = $this->won($base('second-ploughing', 12.5, 10, 20), $owner, $jd, 52, 14, 15);
        OperatorInvite::create([
            'booking_id' => $needs->id, 'owner_id' => $owner->id, 'operator_id' => $operator->id,
            'rate_per_ha' => 7, 'status' => OperatorInvite::PENDING, 'expires_at' => now()->addHours(40),
        ]);
        // Operator set, waiting for the farmer to pay.
        $this->hire($this->won($base('harrow', 10, 8, 16), $owner, $jd, 30, 10, 10), $operator, 6);
        // Paid and ready.
        $ready = $this->hire($this->won($base('primary-ploughing', 12.5, 1, 6), $owner, $jd, 64, 2, 3), $operator, 8);
        $this->pay($ready, PaymentStatus::Held);
        // In progress on Üzv 1's tractor.
        $going = $this->hire($this->won($base('primary-ploughing', 15, -2, 3), $owner2, $mtz, 62, -1, 1), $operator, 8);
        $this->pay($going, PaymentStatus::Held);
        $going->update(['status' => BookingStatus::InProgress->value, 'started_at' => $this->day(-1)->setTime(8, 0)]);
        // Done by the owner (driving himself), waiting for the farmer.
        $done = $this->won($base('cultivation', 10, -5, -1), $owner, $jd, 22, -3, -2);
        $done->update(['operator_id' => $owner->id, 'operator_rate_per_ha' => 0, 'operator_assigned_at' => $this->day(-10)]);
        $this->pay($done, PaymentStatus::Held);
        $done->update(['status' => BookingStatus::InProgress->value, 'started_at' => $this->day(-3)->setTime(8, 0), 'actual_hectares' => 9.5, 'provider_done_at' => $this->day(-2)->setTime(18, 0)]);
        // Settled: 11 of 12.5 ha worked, the rest refunded, both rated.
        $settled = $this->hire($this->won($base('primary-ploughing', 12.5, -25, -15), $owner, $jd, 64, -20, -19), $operator, 8);
        $settled->update(['actual_hectares' => 11]);
        $this->pay($settled, PaymentStatus::Completed);
        $settled->update([
            'status' => BookingStatus::Completed->value, 'final_price' => 704, 'started_at' => $this->day(-20)->setTime(8, 0),
            'provider_done_at' => $this->day(-19)->setTime(18, 0), 'customer_done_at' => $this->day(-18), 'completed_at' => $this->day(-18),
        ]);
        $this->review($settled, $farmer, $owner, 5, 'customer_to_provider', 'Vaxtında gəldilər, iş təmiz oldu.');
        $this->review($settled, $farmer, $operator, 5, 'customer_to_operator', 'Təcrübəli sürücü.');
        // Cancelled: not paid in time.
        $lapsed = $this->hire($this->won($base('harrow', 6, -8, -2), $owner, $jd, 30, -6, -6), $operator, 6);
        $lapsed->update(['status' => BookingStatus::Cancelled->value, 'cancelled_at' => $this->day(-7), 'cancellation_reason' => 'unfunded']);
        // Last year, for planning.
        $past = $this->hire($this->won($base('primary-ploughing', 20, -362, -350), $owner, $jd, 60, -360, -359), $operator, 8);
        $past->update(['actual_hectares' => 20]);
        $this->pay($past, PaymentStatus::Completed);
        $past->update(['status' => BookingStatus::Completed->value, 'final_price' => 1200, 'completed_at' => $this->day(-358)]);

        foreach ([$owner, $operator] as $u) {
            $u->forceFill([
                'rating_avg' => round((float) Review::where('reviewee_id', $u->id)->avg('rating'), 2),
                'rating_count' => Review::where('reviewee_id', $u->id)->count(),
            ])->save();
        }
        $this->command?->info('Tractor demo jobs made.');
    }

    private function day(int $offset): Carbon
    {
        return $this->today->copy()->addDays($offset);
    }

    private function member(string $email, string $phone, string $name, array $attrs): User
    {
        $u = User::where('email', $email)->first() ?? User::factory()->create($attrs + [
            'email' => $email, 'phone' => $phone, 'name' => $name, 'password' => Hash::make('password'),
            'phone_verified_at' => now(), 'email_verified_at' => now(),
            'home_lat' => 41.19, 'home_lng' => 47.17, 'region' => 'Şəki', 'country' => 'az',
        ]);
        if (! $u->hasRole(UserRole::Member->value)) {
            $u->assignRole(UserRole::Member->value);
        }

        return $u;
    }

    private function approveOwner(User $u, string $company, string $voen): void
    {
        $u->forceFill(['is_tractor_owner' => true, 'owner_status' => ApprovalState::Approved, 'owner_reviewed_at' => now()])->save();
        OwnerProfile::firstOrCreate(['user_id' => $u->id], [
            'kind' => OwnerProfile::COMPANY, 'business_name' => $company, 'voen' => $voen, 'drives_self' => false,
        ]);
    }

    private function operatorProfile(User $u, int $years, string $licence, float $lat, float $lng): void
    {
        $p = OperatorProfile::updateOrCreate(['user_id' => $u->id], [
            'experience_years' => $years, 'licence_number' => $licence,
            'licence_photo_url' => 'https://picsum.photos/seed/'.$licence.'/600/380',
            'home_lat' => $lat, 'home_lng' => $lng, 'radius_km' => 50, 'is_available' => true, 'min_rate_per_ha' => 6,
        ]);
        $p->machineTypes()->syncWithoutDetaching([$this->cat['tractor']]);
    }

    /** @param array<string, array{0: float, 1: float}> $works slug => [₼/ha, ha/day] */
    private function works(Equipment $e, array $works): void
    {
        $e->functions()->syncWithoutDetaching(collect($works)->mapWithKeys(fn ($v, $slug) => [
            $this->cat[$slug] => ['price_per_ha' => $v[0], 'ha_per_day' => $v[1]],
        ])->all());
    }

    private function job(User $farmer, Farm $farm, string $work, float $ha, int $from, int $to, array $extra): Booking
    {
        $start = $this->day($from);

        return Booking::create($extra + [
            'kind' => BookingKind::TractorJob->value,
            'customer_id' => $farmer->id,
            'category_id' => $this->cat[$work],
            'farm_id' => $farm->id,
            'status' => BookingStatus::Pending->value,
            'requested_at' => $start->copy()->subDays(14),
            'scheduled_for' => $start->copy()->setTime(8, 0)->utc(),
            'location_lat' => $farm->latitude,
            'location_lng' => $farm->longitude,
            'location_address' => $farm->name,
            'estimated_hectares' => $ha,
            'window_start' => $start->toDateString(),
            'window_end' => $this->day($to)->toDateString(),
            'price_min_per_ha' => $extra['price_min_per_ha'] ?? null,
            'price_max_per_ha' => $extra['price_max_per_ha'] ?? null,
            'currency' => 'AZN',
        ]);
    }

    private function offer(Booking $job, User $owner, Equipment $tractor, float $price, int $from, int $to, ?string $note = null): JobOffer
    {
        return JobOffer::create([
            'booking_id' => $job->id, 'provider_id' => $owner->id, 'equipment_id' => $tractor->id,
            'price_per_ha' => $price, 'start_date' => $this->day($from)->toDateString(), 'end_date' => $this->day($to)->toDateString(),
            'note' => $note, 'status' => JobOffer::PENDING,
        ]);
    }

    /** The farmer accepted $owner's offer: the job takes its terms and a chat opens. */
    private function won(Booking $job, User $owner, Equipment $tractor, float $price, int $from, int $to): Booking
    {
        $offer = $this->offer($job, $owner, $tractor, $price, $from, $to);
        $offer->update(['status' => JobOffer::ACCEPTED, 'responded_at' => now()]);
        $start = $this->day($from);
        $job->update([
            'status' => BookingStatus::Accepted->value,
            'provider_id' => $owner->id,
            'accepted_offer_id' => $offer->id,
            'equipment_id' => $tractor->id,
            'price_per_ha' => $price,
            'start_date' => $start->toDateString(),
            'end_date' => $this->day($to)->toDateString(),
            'agreed_price' => round((float) $job->estimated_hectares * $price, 2),
            'price_agreed_at' => now(),
            'scheduled_for' => $start->copy()->setTime(8, 0)->utc(),
            'funding_due_at' => $start->copy()->subDays(3)->utc(),
        ]);
        BookingConversation::ensure($job);

        return $job->refresh();
    }

    private function hire(Booking $job, User $operator, float $rate): Booking
    {
        OperatorInvite::create([
            'booking_id' => $job->id, 'owner_id' => $job->provider_id, 'operator_id' => $operator->id,
            'rate_per_ha' => $rate, 'status' => OperatorInvite::ACCEPTED, 'expires_at' => now(), 'responded_at' => now(),
        ]);
        $job->update(['operator_id' => $operator->id, 'operator_rate_per_ha' => $rate, 'operator_assigned_at' => now()]);
        // The operator joins the job's chat, as accepting an invite does.
        BookingConversation::syncParticipants($job);

        return $job->refresh();
    }

    /** Escrow as funding would leave it (held), or as settlement does (completed, refund recorded). */
    private function pay(Booking $job, PaymentStatus $status): void
    {
        $paid = (float) $job->agreed_price;
        $billed = $status === PaymentStatus::Completed ? round($job->billedHectares() * (float) $job->price_per_ha, 2) : $paid;
        $commission = round($billed * $job->commissionRate(), 2);
        $operator = $job->operatorPay();
        Payment::create([
            'booking_id' => $job->id, 'payer_id' => $job->customer_id, 'payee_id' => $job->provider_id,
            'operator_id' => $operator > 0 ? $job->operator_id : null,
            'amount' => $paid, 'commission_amount' => $commission, 'operator_payout_amount' => $operator,
            'payout_amount' => round($billed - $commission - $operator, 2),
            'currency' => 'AZN', 'method' => 'card', 'provider' => 'stub', 'provider_reference' => 'stub_demo_'.$job->id,
            'status' => $status->value,
            'refunded_amount' => $paid > $billed ? round($paid - $billed, 2) : null,
            'refunded_at' => $paid > $billed ? now() : null,
            'processed_at' => $status === PaymentStatus::Completed ? now() : null,
        ]);
        if ($job->status === BookingStatus::Accepted) {
            $job->update(['status' => BookingStatus::Scheduled->value]);
        }
    }

    private function review(Booking $job, User $from, User $to, int $rating, string $direction, string $comment): void
    {
        Review::create([
            'booking_id' => $job->id, 'reviewer_id' => $from->id, 'reviewee_id' => $to->id,
            'rating' => $rating, 'comment' => $comment, 'direction' => $direction,
        ]);
    }
}
