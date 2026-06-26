<?php

namespace App\Http\Controllers\Api;

use App\Enums\Locale;
use App\Http\Controllers\Controller;
use App\Http\Resources\LegalDocumentResource;
use App\Models\LegalDocument;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Mews\Purifier\Facades\Purifier;

/**
 * @group Legal documents
 *
 * Privacy Policy + Terms of Service. `show` is public (rendered on /privacy and
 * /terms); the admin endpoints require the `admin` role and edit the per-locale
 * HTML, which is sanitized server-side before it is stored.
 */
class LegalController extends Controller
{
    /** Editable document slugs. */
    private const SLUGS = ['terms', 'privacy'];

    /**
     * Allow-list for the rich-text body. Anything else (script tags, event
     * handlers, styles, iframes…) is stripped by HTMLPurifier on save.
     */
    private const PURIFIER = [
        'HTML.Allowed' => 'p,br,strong,b,em,i,u,s,h2,h3,h4,ul,ol,li,a[href|title|target|rel],blockquote,code,pre,hr',
        'Attr.AllowedFrameTargets' => ['_blank'],
        'AutoFormat.RemoveEmpty' => true,
    ];

    /** Public: the three locale rows for one document. */
    public function show(string $slug): AnonymousResourceCollection
    {
        abort_unless(in_array($slug, self::SLUGS, true), 404);

        return LegalDocumentResource::collection(
            LegalDocument::query()->where('slug', $slug)->orderBy('locale')->get()
        );
    }

    /** Admin: every document × locale, for the editor. Missing rows fall back to
     *  the bundled default content (database/seeders/legal/) so the editor is
     *  always pre-filled with the current text even before the seeder has run. */
    public function adminIndex(): AnonymousResourceCollection
    {
        $byKey = LegalDocument::query()->get()->keyBy(fn ($d) => "$d->slug:$d->locale");

        $docs = collect();
        foreach (self::SLUGS as $slug) {
            foreach (Locale::values() as $loc) {
                $doc = $byKey["$slug:$loc"] ?? $this->defaultDocument($slug, $loc);
                if ($doc) {
                    $docs->push($doc);
                }
            }
        }

        return LegalDocumentResource::collection($docs);
    }

    /** The bundled default for one slug/locale (an unsaved model), or null. */
    private function defaultDocument(string $slug, string $locale): ?LegalDocument
    {
        $dir = database_path('seeders/legal');
        $body = @file_get_contents("$dir/{$slug}.{$locale}.html");
        if ($body === false) {
            return null;
        }
        $titles = json_decode((string) @file_get_contents("$dir/titles.json"), true) ?: [];

        return new LegalDocument([
            'slug' => $slug,
            'locale' => $locale,
            'title' => $titles[$slug][$locale] ?? ucfirst($slug),
            'body' => trim((string) $body),
        ]);
    }

    /** Admin: save all three locales of one document (HTML sanitized). */
    public function adminUpdate(Request $request, string $slug): AnonymousResourceCollection
    {
        abort_unless(in_array($slug, self::SLUGS, true), 404);

        $locales = Locale::values();

        $rules = ['documents' => ['required', 'array']];
        foreach ($locales as $loc) {
            $rules["documents.$loc"] = ['required', 'array'];
            $rules["documents.$loc.title"] = ['required', 'string', 'max:200'];
            $rules["documents.$loc.body"] = ['required', 'string', 'max:60000'];
        }
        $data = $request->validate($rules);

        foreach ($locales as $loc) {
            LegalDocument::updateOrCreate(
                ['slug' => $slug, 'locale' => $loc],
                [
                    'title' => $data['documents'][$loc]['title'],
                    'body' => Purifier::clean($data['documents'][$loc]['body'], self::PURIFIER),
                ],
            );
        }

        return LegalDocumentResource::collection(
            LegalDocument::query()->where('slug', $slug)->orderBy('locale')->get()
        );
    }
}
