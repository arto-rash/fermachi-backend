<?php

namespace App\Http\Controllers\Api;

use App\Enums\AdminAction;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\AdminAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Settings
 *
 * The public contact block (phone, email, socials), admin-editable at
 * /admin/settings and read by every client. DB-backed via the settings table;
 * mirrors how legal documents are managed.
 */
class SiteSettingsController extends Controller
{
    /** Platforms the clients know how to render an icon + link for. */
    private const SOCIAL_PLATFORMS = [
        'instagram', 'facebook', 'whatsapp', 'telegram',
        'tiktok', 'youtube', 'linkedin', 'x', 'website',
    ];

    /** Sensible defaults so the block is never empty before it's edited. */
    private const DEFAULTS = [
        'phone' => '+994 99 302 25 77',
        'email' => 'support@fermachi.com',
        'whatsapp' => '+994 99 302 25 77',
        'address' => 'Bakı, Azərbaycan',
        'socials' => [],
        // Our account for tractor-job bank transfers, shown to farmers.
        'bank_name' => null,
        'bank_iban' => null,
        'bank_recipient' => null,
        'bank_voen' => null,
    ];

    private const BANK_FIELDS = ['bank_name', 'bank_iban', 'bank_recipient', 'bank_voen'];

    /** @return array{bank_name: ?string, bank_iban: ?string, bank_recipient: ?string, bank_voen: ?string} */
    public static function bankDetails(): array
    {
        $contact = (array) Setting::getValue('contact', []);

        return collect(self::BANK_FIELDS)->mapWithKeys(fn ($k) => [$k => $contact[$k] ?? null])->all();
    }

    /** Public: the contact block for the support/contact screens. */
    public function contact(): JsonResponse
    {
        return response()->json(['data' => $this->currentContact()]);
    }

    /** Admin: same shape, for the editor. */
    public function adminContact(): JsonResponse
    {
        return response()->json(['data' => $this->currentContact()]);
    }

    /** Admin: save the contact block. Empty strings clear a field. */
    public function updateContact(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email:rfc', 'max:160'],
            'whatsapp' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:200'],
            'socials' => ['present', 'array', 'max:20'],
            'socials.*.platform' => ['required', 'in:'.implode(',', self::SOCIAL_PLATFORMS)],
            // Nullable, not required: a row the admin added but left blank is a
            // no-op (filtered out below), not a validation error. TrimStrings
            // has already emptied a whitespace-only URL by the time we see it.
            'socials.*.url' => ['nullable', 'string', 'max:300'],
            // Bank details: left out = kept as they are.
            'bank_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'bank_iban' => ['sometimes', 'nullable', 'string', 'max:42'],
            'bank_recipient' => ['sometimes', 'nullable', 'string', 'max:160'],
            'bank_voen' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);
        $before = $this->currentContact();

        $contact = [
            'phone' => $this->clean($data['phone'] ?? null),
            'email' => $this->clean($data['email'] ?? null),
            'whatsapp' => $this->clean($data['whatsapp'] ?? null),
            'address' => $this->clean($data['address'] ?? null),
            // Drop rows with a blank URL so "add a row then leave it empty" is a
            // no-op rather than a broken link on every client.
            'socials' => array_values(array_filter(
                array_map(fn ($s) => [
                    'platform' => $s['platform'],
                    'url' => $this->normalizeUrl($s['url'] ?? ''),
                ], $data['socials']),
                fn ($s) => $s['url'] !== '',
            )),
        ];
        foreach (self::BANK_FIELDS as $k) {
            $v = array_key_exists($k, $data) ? $this->clean($data[$k]) : ($before[$k] ?? null);
            // An IBAN is read and typed in groups; store it without spaces.
            $contact[$k] = $k === 'bank_iban' && $v !== null ? strtoupper(preg_replace('/\s+/', '', $v)) : $v;
        }

        Setting::putValue('contact', $contact);

        $changed = array_values(array_filter(array_keys($contact), fn ($k) => ($before[$k] ?? null) != $contact[$k]));
        if ($changed !== []) {
            AdminAudit::record($request->user(), AdminAction::SettingsContactUpdated, AdminAudit::SETTINGS, null, 'contact', [
                'fields' => $changed,
            ]);
        }

        return response()->json(['data' => $contact]);
    }

    /** @return array<string, mixed> */
    private function currentContact(): array
    {
        return array_merge(self::DEFAULTS, (array) Setting::getValue('contact', []));
    }

    private function clean(?string $v): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : $v;
    }

    /** Accept a bare handle/domain and make it a real URL clients can open. */
    private function normalizeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }

        return 'https://'.ltrim($url, '/');
    }
}
