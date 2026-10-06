<?php

namespace App\Http\Controllers\Api;

use App\Enums\AdminAction;
use App\Enums\Locale;
use App\Http\Controllers\Controller;
use App\Http\Resources\LegalDocumentResource;
use App\Models\LegalDocument;
use App\Support\AdminAudit;
use App\Support\LegalContent;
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

    /** The bundled default for one slug/locale (an unsaved, structured model). */
    private function defaultDocument(string $slug, string $locale): ?LegalDocument
    {
        $dir = database_path('seeders/legal');
        $html = @file_get_contents("$dir/{$slug}.{$locale}.html");
        if ($html === false) {
            return null;
        }
        $titles = json_decode((string) @file_get_contents("$dir/titles.json"), true) ?: [];
        $parsed = LegalContent::parse(trim((string) $html));

        return new LegalDocument([
            'slug' => $slug,
            'locale' => $locale,
            'title' => $titles[$slug][$locale] ?? ucfirst($slug),
            'intro' => $parsed['intro'],
            'sections' => $parsed['sections'],
            'body' => LegalContent::assemble($parsed['intro'], $parsed['sections']),
        ]);
    }

    /**
     * Admin: save all three locales of one document. Each locale is a structured
     * {title, intro, sections[{heading, body}]}; intro + every section body are
     * HTML-sanitized, and the flat rendered `body` is derived from them.
     */
    public function adminUpdate(Request $request, string $slug): AnonymousResourceCollection
    {
        abort_unless(in_array($slug, self::SLUGS, true), 404);

        $locales = Locale::values();

        $rules = ['documents' => ['required', 'array']];
        foreach ($locales as $loc) {
            $rules["documents.$loc"] = ['required', 'array'];
            $rules["documents.$loc.title"] = ['required', 'string', 'max:200'];
            $rules["documents.$loc.intro"] = ['nullable', 'string', 'max:20000'];
            $rules["documents.$loc.sections"] = ['present', 'array'];
            $rules["documents.$loc.sections.*.heading"] = ['nullable', 'string', 'max:300'];
            $rules["documents.$loc.sections.*.body"] = ['nullable', 'string', 'max:30000'];
        }
        $data = $request->validate($rules);

        foreach ($locales as $loc) {
            $doc = $data['documents'][$loc];

            $intro = isset($doc['intro']) && trim($doc['intro']) !== ''
                ? Purifier::clean($doc['intro'], self::PURIFIER)
                : null;

            $sections = array_values(array_filter(array_map(fn ($s) => [
                'heading' => trim((string) ($s['heading'] ?? '')),
                'body' => Purifier::clean((string) ($s['body'] ?? ''), self::PURIFIER),
            ], $doc['sections'] ?? []), fn ($s) => $s['heading'] !== '' || trim(strip_tags($s['body'])) !== ''));

            LegalDocument::updateOrCreate(
                ['slug' => $slug, 'locale' => $loc],
                [
                    'title' => $doc['title'],
                    'intro' => $intro,
                    'sections' => $sections,
                    'body' => LegalContent::assemble($intro, $sections),
                ],
            );
        }

        AdminAudit::record($request->user(), AdminAction::LegalUpdated, AdminAudit::LEGAL, null, $slug, ['slug' => $slug]);

        return LegalDocumentResource::collection(
            LegalDocument::query()->where('slug', $slug)->orderBy('locale')->get()
        );
    }
}
