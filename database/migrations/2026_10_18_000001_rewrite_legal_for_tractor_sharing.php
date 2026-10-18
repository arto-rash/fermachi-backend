<?php

use App\Models\LegalDocument;
use App\Support\LegalContent;
use Illuminate\Database\Migrations\Migration;

/**
 * Fermachi became a tractor-sharing app (FLOWS.md "Marketplace (disabled)"):
 * the Terms of Service and the Privacy Policy described a marketplace of
 * listings, buyers and sellers, cash payments and Expo push. Replace both
 * documents, in every locale, with the bundled tractor-sharing text
 * (database/seeders/legal/). A whole rewrite, not a string replace: on
 * 18 Oct 2026 the live rows still matched the July bundle (no admin edits
 * to keep). Runs on deploy, since the seeder never rewrites existing rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        $dir = database_path('seeders/legal');
        $titles = json_decode((string) file_get_contents("$dir/titles.json"), true);

        foreach (['terms', 'privacy'] as $slug) {
            foreach (['az', 'en', 'ru'] as $locale) {
                // Only rows that exist: a fresh install gets this text from the
                // seeder (or the admin editor's bundled fallback) anyway.
                $doc = LegalDocument::query()->where('slug', $slug)->where('locale', $locale)->first();
                if (! $doc) {
                    continue;
                }
                $parsed = LegalContent::parse(trim((string) file_get_contents("$dir/{$slug}.{$locale}.html")));
                $doc->update([
                    'title' => $titles[$slug][$locale],
                    'intro' => $parsed['intro'],
                    'sections' => $parsed['sections'],
                    'body' => LegalContent::assemble($parsed['intro'], $parsed['sections']),
                ]);
            }
        }
    }

    public function down(): void
    {
        // One-way content change; the marketplace wording is in git history
        // (database/seeders/legal/ before this migration).
    }
};
