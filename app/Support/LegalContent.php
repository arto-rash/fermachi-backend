<?php

namespace App\Support;

/**
 * Converts between a legal document's structured form (an optional intro
 * paragraph + an ordered list of {heading, body} points) and the flat HTML
 * `body` that the public /privacy & /terms pages render. Points are auto-numbered
 * when assembled, so headings are stored without their "1. " prefix.
 */
class LegalContent
{
    /**
     * Parse rendered HTML into {intro, sections}. Everything before the first
     * <h2> is the intro; each <h2> starts a new point.
     *
     * @return array{intro: ?string, sections: array<int, array{heading: string, body: string}>}
     */
    public static function parse(string $html): array
    {
        $parts = preg_split('/<h2[^>]*>(.*?)<\/h2>/is', trim($html), -1, PREG_SPLIT_DELIM_CAPTURE);

        $intro = trim((string) ($parts[0] ?? ''));
        $sections = [];
        for ($i = 1; $i < count($parts); $i += 2) {
            // Strip a leading "12. " so points can be auto-numbered on render.
            $heading = preg_replace('/^\s*\d+\.\s*/', '', trim(strip_tags((string) ($parts[$i] ?? ''))));
            $sections[] = [
                'heading' => (string) $heading,
                'body' => trim((string) ($parts[$i + 1] ?? '')),
            ];
        }

        return ['intro' => $intro !== '' ? $intro : null, 'sections' => $sections];
    }

    /**
     * Assemble {intro, sections} back into rendered, auto-numbered HTML.
     *
     * @param  array<int, array{heading?: string, body?: string}>  $sections
     */
    public static function assemble(?string $intro, array $sections): string
    {
        $out = $intro ? trim($intro) : '';

        $n = 1;
        foreach ($sections as $s) {
            $heading = trim((string) ($s['heading'] ?? ''));
            $body = trim((string) ($s['body'] ?? ''));
            if ($heading === '' && $body === '') {
                continue;
            }
            $out .= '<h2>'.$n.'. '.e($heading).'</h2>'.$body;
            $n++;
        }

        return $out;
    }
}
