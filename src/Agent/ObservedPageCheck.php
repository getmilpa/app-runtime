<?php

/**
 * This file is part of milpa/app-runtime — the agent runtime a Milpa app installs, not copies.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

/**
 * Closure-holding defect checks over served page receipts observed in the house.
 *
 * @internal
 */
final class ObservedPageCheck
{
    /**
     * Why a judged page does not list what its screen had to, or null when it does: at least one public row, every
     * public row shown, and none that is not public (decisions/0576).
     *
     * @param array<string, mixed> $content the `content` of a `served` receipt
     */
    public static function doesNotList(array $content, string $subject, int $seq): ?string
    {
        $entity = \is_string($content['entity'] ?? null) ? $content['entity'] : 'its entity';
        $public = \is_int($content['public'] ?? null) ? $content['public'] : 0;
        $shown = \is_int($content['shown'] ?? null) ? $content['shown'] : 0;
        $leaked = \is_int($content['leaked'] ?? null) ? $content['leaked'] : 0;

        $saw = "the house observed «{$subject}» served";
        $screen = \is_string($content['screen'] ?? null) ? "«{$content['screen']}»" : 'its screen';

        return match (true) {
            ($content['declares'] ?? null) === 'no rows' => "{$saw} with nothing to read (seq {$seq}): {$screen} binds no entity's rows and "
                . 'declares none — bind it to an entity with make what=page (the entity needs PUBLIC_WHEN)',
            $public < 1 => "{$saw} with nothing to read (seq {$seq}): its screen lists {$entity} and no public row exists — leave rows with entity:seed",
            $shown < $public => "{$saw} showing {$shown} of {$public} public rows of {$entity} (seq {$seq})",
            $leaked > 0 => "{$saw} showing {$leaked} row" . ($leaked === 1 ? '' : 's') . " of {$entity} that is not public (seq {$seq})",
            default => null,
        };
    }

    /**
     * Why a served HTML page violates strict CSP inline enforcement, unique HTML IDs, or unique ARIA landmarks —
     * or null when no closure-holding HTML violation is present.
     *
     * Inline styles/scripts without a blocking `Content-Security-Policy` header remain advisory only and return null.
     *
     * @param array<string, mixed> $entry a `served` house route observation receipt
     */
    public static function htmlViolation(array $entry, string $subject, int $seq): ?string
    {
        $html = HtmlObservation::normalize($entry['html'] ?? null);
        if ($html === null) {
            return null;
        }

        $issues = [];
        if ($html['inline_styles'] > 0 && $html['csp_blocks_inline_styles']) {
            $n = $html['inline_styles'];
            $issues[] = "{$n} inline " . ($n === 1 ? 'style' : 'styles')
                . ' blocked by Content-Security-Policy (move styles to an external stylesheet or add a matching nonce)';
        }
        if ($html['inline_scripts'] > 0 && $html['csp_blocks_inline_scripts']) {
            $n = $html['inline_scripts'];
            $issues[] = "{$n} inline " . ($n === 1 ? 'script' : 'scripts')
                . ' blocked by Content-Security-Policy (move scripts to an external file or add a matching nonce)';
        }
        if ($html['duplicate_ids'] > 0) {
            $n = $html['duplicate_ids'];
            $samples = HtmlObservation::formatSamples($html['duplicate_id_samples'] ?? [], $n, quoted: true);
            $issues[] = "{$n} duplicate HTML " . ($n === 1 ? 'id' : 'ids') . $samples . ' (give each element a unique id)';
        }
        if ($html['duplicate_landmarks'] > 0) {
            $n = $html['duplicate_landmarks'];
            $samples = HtmlObservation::formatSamples($html['duplicate_landmark_samples'] ?? [], $n, quoted: false);
            $issues[] = "{$n} duplicate ARIA " . ($n === 1 ? 'landmark' : 'landmarks') . $samples
                . ' (add distinct aria-label or aria-labelledby names)';
        }

        if ($issues === []) {
            return null;
        }

        return "the house observed «{$subject}» served with HTML violations (seq {$seq}): " . implode('; ', $issues);
    }
}
