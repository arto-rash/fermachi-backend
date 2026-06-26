<?php

namespace Database\Seeders;

use App\Models\LegalDocument;
use App\Support\LegalContent;
use Illuminate\Database\Seeder;

/**
 * Seeds the initial Privacy Policy + Terms of Service (per locale) from the
 * bundled HTML in database/seeders/legal/. Uses firstOrCreate so re-seeding
 * never overwrites edits an admin has made through the editor.
 */
class LegalDocumentSeeder extends Seeder
{
    public function run(): void
    {
        $dir = database_path('seeders/legal');
        $titles = json_decode((string) file_get_contents("$dir/titles.json"), true);

        foreach (['privacy', 'terms'] as $slug) {
            foreach (['az', 'en', 'ru'] as $locale) {
                $parsed = LegalContent::parse(trim((string) file_get_contents("$dir/{$slug}.{$locale}.html")));
                LegalDocument::firstOrCreate(
                    ['slug' => $slug, 'locale' => $locale],
                    [
                        'title' => $titles[$slug][$locale],
                        'intro' => $parsed['intro'],
                        'sections' => $parsed['sections'],
                        'body' => LegalContent::assemble($parsed['intro'], $parsed['sections']),
                    ],
                );
            }
        }
    }
}
