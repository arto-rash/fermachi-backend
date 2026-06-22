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

    /** Admin: every document × locale, for the editor. */
    public function adminIndex(): AnonymousResourceCollection
    {
        return LegalDocumentResource::collection(
            LegalDocument::query()->orderBy('slug')->orderBy('locale')->get()
        );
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
